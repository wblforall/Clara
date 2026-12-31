<?php
/**
 * Harga bertahap sewa Gudang: harga per bulan yang berganti menurut tahun
 * kontraknya, misalnya diskon 20% di Tahun 1-2 lalu 10% di Tahun 3-5.
 *
 * Isiannya tersimpan di detail_json dokumennya (kunci 'tahap'). Tabel di surat,
 * nilai dokumen, jadwal harga transaksi, dan income tiap bulan semuanya turun
 * dari skp_tahap_hitung(). Formulirnya menghitung hal yang sama di layar lewat
 * form-baru-skp.js, jadi rumusnya harus diubah berpasangan.
 */
require_once dirname(__DIR__) . '/AllocationService.php';

function skp_tahap_aktif($detail): bool
{
    return is_array($detail) && !empty($detail['tahap']['aktif']);
}

/** Isian tahap dari kiriman formulir, atau null kalau saklarnya mati. */
function skp_tahap_dari_post(): ?array
{
    if (!post('tahap_aktif')) return null;
    $persen = static function ($v): float {
        $v = (float) str_replace(',', '.', (string) preg_replace('/[^0-9,.]/', '', (string) $v));
        return round(min(100.0, max(0.0, $v)), 2);
    };
    $daftar = [];
    foreach ((array) ($_POST['tahap'] ?? []) as $t) {
        if (!is_array($t)) continue;
        $dasar = (string) ($t['dasar'] ?? '');
        $daftar[] = [
            'sampai' => max(0, min(600, (int) ($t['sampai'] ?? 0))),
            'dasar'  => in_array($dasar, ['m2', 'bulan'], true) ? $dasar : 'diskon',
            'diskon' => $persen($t['diskon'] ?? ''),
            'm2'     => (float) parse_rupiah((string) ($t['m2'] ?? '0')),
            'bulan'  => (float) parse_rupiah((string) ($t['bulan'] ?? '0')),
        ];
    }
    $catat = trim((string) post('tahap_catat_mulai', ''));
    return [
        'aktif'          => 1,
        'daftar'         => $daftar,
        'deposit_persen' => $persen(post('tahap_deposit_persen', '')),
        'catat_mulai'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', $catat) ? $catat : '',
    ];
}

/** Tanggal sewa dari kiriman formulir: dokumen mandiri (s_) atau dari transaksi (p_). */
function skp_tahap_tanggal_post(): array
{
    $isi = static fn(string $k): string => trim((string) (post('s_' . $k, '') ?: post('p_' . $k, '')));
    return [$isi('start_date'), $isi('end_date')];
}

/** Hitungan tahap dari kiriman formulir gudang, atau null kalau saklarnya mati. */
function skp_tahap_kiriman(): ?array
{
    return post('tahap_aktif') ? skp_tahap_hitung(skp_detail_from_post('sks'), ...skp_tahap_tanggal_post()) : null;
}

/** Deposit dari kiriman formulir: persen dari total sewa bertahap kalau diisi, selain itu nominalnya. */
function skp_deposit_dari_post(): float
{
    $h = skp_tahap_kiriman();
    $persen = $h ? (float) (skp_tahap_dari_post()['deposit_persen'] ?? 0) : 0.0;
    return $persen > 0 && $h['total'] > 0 ? round($h['total'] * $persen / 100) : (float) post('deposit_raw', 0);
}

/** Siklus sewa sebulan-sebulan [[mulai, selesai], ...], sama dengan yang dipakai alokasi income. */
function skp_tahap_siklus(string $mulai, string $selesai): array
{
    if ($mulai === '' || $selesai === '' || $selesai < $mulai) return [];
    try {
        $s = AllocationService::monthlyCycleAllocations(new DateTimeImmutable($mulai), new DateTimeImmutable($selesai), 0.0, 'cycle_start');
    } catch (Throwable $e) {
        return [];
    }
    return array_map(static fn($x) => [(string) $x['allocation_start'], (string) $x['allocation_end']], $s);
}

/** "Tahun 1-2", "Tahun 3", atau "Bulan 13-18" kalau batasnya tidak genap setahun. */
function skp_tahap_label(int $dari, int $sampai): string
{
    if (($dari - 1) % 12 === 0 && $sampai % 12 === 0) {
        $a = intdiv($dari - 1, 12) + 1;
        $b = intdiv($sampai, 12);
        return 'Tahun ' . ($a === $b ? $a : $a . '-' . $b);
    }
    return 'Bulan ' . ($dari === $sampai ? $dari : $dari . '-' . $sampai);
}

/** 60 bulan → "5 tahun", 18 bulan → "18 bulan". */
function skp_tahap_lama(int $bulan): string
{
    return $bulan > 0 && $bulan % 12 === 0 ? intdiv($bulan, 12) . ' tahun' : $bulan . ' bulan';
}

/**
 * Hitungan lengkap, atau null kalau dokumennya tidak bertahap. 'galat' berisi
 * yang harus dibetulkan sebelum dokumennya boleh dikirim.
 */
function skp_tahap_hitung($detail, string $mulai, string $selesai): ?array
{
    if (!skp_tahap_aktif($detail)) return null;
    $siklus = skp_tahap_siklus($mulai, $selesai);
    $bulan  = count($siklus);
    $galat  = [];

    if (!$bulan) {
        $galat[] = 'tanggal sewa belum diisi';
    } else {
        // Tiap tahap berisi bulan utuh. Ekor yang tidak genap sebulan tidak
        // punya harga yang disepakati, jadi ditolak, bukan dikira-kira.
        // Mulai tanggal 31 dan bulan akhirnya tidak punya tanggal itu: hari
        // terakhir bulannya sama sahnya dengan sehari sebelumnya.
        $awal  = new DateTimeImmutable($mulai);
        $batas = clara_tambah_bulan($awal, $bulan);
        $boleh = [$batas->modify('-1 day')->format('Y-m-d')];
        if ((int) $batas->format('j') < (int) $awal->format('j')) array_unshift($boleh, $batas->format('Y-m-d'));
        if (!in_array($selesai, $boleh, true)) $galat[] = 'masa sewanya harus genap per bulan, misalnya selesai ' . skp_tgl($boleh[0]);
    }

    $gudang = [];
    foreach ((array) ($detail['rows'] ?? []) as $i => $r) {
        if (is_array($r) && ((float) ($r['luas'] ?? 0) > 0 || trim((string) ($r['lokasi'] ?? '')) !== '')) $gudang[$i] = $r;
    }
    if (!$gudang) $galat[] = 'gudangnya belum diisi';

    // Beberapa gudang dalam satu surat memakai diskon yang sama, karena harga
    // per m² dan luas tiap gudangnya bisa berbeda.
    $banyak = count($gudang) > 1;
    $daftar = array_values((array) ($detail['tahap']['daftar'] ?? []));
    if (!$daftar) $galat[] = 'tahap harganya belum diisi';

    $out = [];
    $total = 0.0;
    $dari = 1;
    $n = count($daftar);
    foreach ($daftar as $i => $t) {
        $sampai = $i === $n - 1 ? $bulan : min($bulan, (int) ($t['sampai'] ?? 0));
        if (!$bulan) break;
        if ($sampai < $dari) {
            $galat[] = 'masa tahap ' . ($i + 1) . ' tidak cocok dengan lama sewanya';
            continue;
        }
        $dasar = $banyak ? 'diskon' : (string) ($t['dasar'] ?? 'diskon');
        $rinci = [];
        $sebulan = 0.0;
        $kosong = false;
        foreach ($gudang as $g => $r) {
            $luas    = (float) ($r['luas'] ?? 0);
            $publish = (float) ($r['harga_m2'] ?? 0);
            if ($dasar === 'bulan') {
                // Harga paket per bulan: tidak ada tarif per m² yang disepakati.
                $diskon = null;
                $m2     = 0.0;
                $nilai  = round((float) ($t['bulan'] ?? 0));
            } elseif ($dasar === 'm2') {
                $m2     = round((float) ($t['m2'] ?? 0));
                $diskon = $publish > 0 && $m2 < $publish ? round((1 - $m2 / $publish) * 100, 2) : 0.0;
                $nilai  = round($luas * $m2);
            } else {
                $diskon = (float) ($t['diskon'] ?? 0);
                $m2     = round($publish * (100 - $diskon) / 100);
                $nilai  = round($luas * $m2);
            }
            if ($nilai <= 0) $kosong = true;
            $rinci[$g] = ['diskon' => $diskon, 'm2' => $m2, 'bulan' => $nilai];
            $sebulan  += $nilai;
        }
        if ($kosong || !$rinci) $galat[] = 'harga ' . skp_tahap_label($dari, $sampai) . ' masih kosong';
        $jml    = $sampai - $dari + 1;
        $total += $jml * $sebulan;
        $out[]  = [
            'dari' => $dari, 'sampai' => $sampai, 'jumlah' => $jml, 'label' => skp_tahap_label($dari, $sampai),
            'mulai' => $siklus[$dari - 1][0], 'selesai' => $siklus[$sampai - 1][1],
            'dasar' => $dasar, 'rinci' => $rinci, 'sebulan' => $sebulan,
        ];
        $dari = $sampai + 1;
    }

    return [
        'tahap'  => $out,
        'bulan'  => $bulan,
        'lama'   => skp_tahap_lama($bulan),
        'total'  => $total,
        'siklus' => $siklus,
        'galat'  => array_values(array_unique($galat)),
    ];
}

/**
 * Bagian kontrak yang menjadi transaksi dan income: seluruhnya, atau mulai dari
 * $catatMulai kalau bulan-bulan awalnya sudah tercatat di transaksi lain.
 * Suratnya sendiri tetap menyebut masa sewa yang utuh.
 */
function skp_tahap_catat(array $h, string $catatMulai): array
{
    $awal  = $h['siklus'][0][0] ?? '';
    $mulai = $awal;
    foreach ($h['siklus'] as $s) {
        if ($catatMulai !== '' && $s[0] <= $catatMulai) $mulai = $s[0];
    }
    $steps = [];
    $total = 0.0;
    $bulan = 0;
    foreach ($h['tahap'] as $t) {
        $jml  = 0;
        $dari = '';
        for ($i = $t['dari'] - 1; $i < $t['sampai']; $i++) {
            if ($h['siklus'][$i][0] < $mulai) continue;
            $jml++;
            if ($dari === '') $dari = $h['siklus'][$i][0];
        }
        if (!$jml) continue;
        $steps[] = ['from' => $dari, 'amount' => (float) $t['sebulan'], 'label' => $t['label']];
        $total  += $jml * $t['sebulan'];
        $bulan  += $jml;
    }
    $akhir = $h['siklus'] ? $h['siklus'][count($h['siklus']) - 1][1] : '';
    return [
        'mulai' => $mulai, 'selesai' => $akhir, 'bulan' => $bulan, 'total' => $total,
        'tarif' => (float) ($steps[0]['amount'] ?? 0), 'steps' => $steps, 'sebagian' => $mulai !== $awal,
    ];
}

/** Income per bulan dari bagian yang dicatat: [period_key => nominal]. */
function skp_tahap_akui(array $catat, string $cr): array
{
    if (!$catat['steps'] || $catat['selesai'] === '') return [];
    $alok = AllocationService::terapkanTahap(
        AllocationService::monthlyCycleAllocations(
            new DateTimeImmutable($catat['mulai']), new DateTimeImmutable($catat['selesai']),
            0.0, $cr === 'cycle_end' ? 'cycle_end' : 'cycle_start'
        ),
        $catat['steps']
    );
    $out = [];
    foreach ($alok as $a) $out[$a['period_key']] = ($out[$a['period_key']] ?? 0) + (float) $a['amount'];
    ksort($out);
    return $out;
}

/**
 * Samakan rincian gudang dengan hitungan tahapnya: harga per bulan memakai tahap
 * pertama, total memakai seluruh tahap, dan tiap tahap menyimpan hasil hitungnya.
 */
function skp_tahap_terapkan(array $detail, array $h): array
{
    if (!$h['tahap']) return $detail;
    $daftar = array_values((array) ($detail['tahap']['daftar'] ?? []));
    foreach ($h['tahap'][0]['rinci'] as $g => $r) {
        $jumlah = 0.0;
        foreach ($h['tahap'] as $t) $jumlah += $t['jumlah'] * (float) $t['rinci'][$g]['bulan'];
        $detail['rows'][$g]['harga_bulan'] = $r['bulan'];
        $detail['rows'][$g]['total']       = $jumlah;
    }
    if (count($daftar) === count($h['tahap'])) {
        foreach ($h['tahap'] as $k => $t) {
            $r = reset($t['rinci']) ?: ['diskon' => 0.0, 'm2' => 0.0, 'bulan' => 0.0];
            $daftar[$k] = [
                'sampai' => $t['sampai'], 'dasar' => $t['dasar'],
                'diskon' => (float) ($r['diskon'] ?? 0), 'm2' => $r['m2'], 'bulan' => $r['bulan'],
            ];
        }
        $detail['tahap']['daftar'] = $daftar;
    }
    return $detail;
}

/**
 * Tempelkan hitungan tahap ke data sewa dokumen. Dokumen yang tidak bertahap
 * dikembalikan apa adanya.
 *
 * Tanggalnya dibaca dari dokumen, bukan dari transaksinya: transaksi boleh hanya
 * memuat sebagian masa sewa (lihat skp_tahap_catat()).
 */
function skp_tahap_sumber(array $src, ?array $skp): array
{
    if (!$skp) return $src;
    $detail = $skp['detail_json'] ?? null;
    if (!is_array($detail)) $detail = json_decode((string) $detail, true);
    if (!skp_tahap_aktif($detail)) return $src;

    $mulai   = trim((string) (($skp['start_date'] ?? '') ?: ($src['start_date'] ?? '')));
    $selesai = trim((string) (($skp['end_date'] ?? '') ?: ($src['end_date'] ?? '')));
    $h = skp_tahap_hitung($detail, $mulai, $selesai);
    $src['tahap'] = $h;
    $src['catat'] = skp_tahap_catat($h, (string) ($detail['tahap']['catat_mulai'] ?? ''));
    $src['start_date'] = $mulai;
    $src['end_date']   = $selesai;
    $src['pricing_type']     = 'monthly';
    $src['contract_months']  = $h['bulan'] ?: null;
    $src['unit_rate']        = (float) ($h['tahap'][0]['sebulan'] ?? 0);
    $src['total_calculated'] = $h['total'];
    $src['final_amount']     = $h['total'];
    $src['override_amount']  = null;
    $src['billing_method']   = 'spread';
    $src['recurring_flag']   = 1;
    $src['prorata_kalender'] = 0;
    return $src;
}

/**
 * Tabel harga surat gudang bertahap. Lokasi dan luas diulang di tiap tahap;
 * harga publish dan butir keterangannya satu untuk seluruh tahap gudang itu.
 *
 * Kolom yang tidak punya isi tidak dicetak: tanpa potongan tidak ada kolom
 * diskon, dan harga paket per bulan tidak punya harga per m².
 */
function skp_tahap_tabel(array $det, array $h, callable $judul): string
{
    $x  = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $rp = static fn(float $v): string => $v > 0
        ? '<td class="rp">Rp</td><td class="nom">' . number_format($v, 0, ',', '.') . '</td>'
        : '<td class="rp">&nbsp;</td><td class="nom">&nbsp;</td>';
    $adaDiskon = $adaM2 = false;
    foreach ($h['tahap'] as $t) {
        foreach ($t['rinci'] as $r) {
            if ((float) ($r['diskon'] ?? 0) > 0) $adaDiskon = true;
            if ((float) $r['m2'] > 0) $adaM2 = true;
        }
    }
    // kol-N = jumlah kolom tanpa keterangan; dipakai halaman client di layar HP.
    $o = '<table class="harga tahap kol-' . (5 + ($adaDiskon ? 2 : 0) + ($adaM2 ? 2 : 0)) . '"><tr>'
        . '<th style="width:26mm">' . $x($judul('kolom_lokasi', 'Lokasi')) . '</th>'
        . '<th style="width:15mm">' . $x($judul('kolom_luas', 'Luas')) . '</th>'
        . ($adaDiskon ? '<th style="width:19mm">Harga / m&sup2; / bulan</th><th style="width:14mm">DISKON</th>' : '')
        . ($adaM2 ? '<th colspan="2" style="width:21mm">' . ($adaDiskon ? 'Harga Sewa (setelah diskon)' : 'Harga / m&sup2; / bulan') . '</th>' : '')
        . '<th colspan="2" style="width:24mm">Total Biaya Sewa</th>'
        . '<th colspan="2">' . $x($judul('kolom_ket', 'Keterangan')) . '</th></tr>';
    $n = count($h['tahap']);
    foreach ($h['tahap'][0]['rinci'] ?? [] as $g => $_) {
        $r   = (array) ($det['rows'][$g] ?? []);
        $ket = '';
        foreach (preg_split('/\R/', (string) ($r['keterangan'] ?? '')) as $b) {
            if (trim($b) !== '') $ket .= '&bull; ' . $x(trim($b)) . '<br>';
        }
        foreach ($h['tahap'] as $k => $t) {
            $q  = $t['rinci'][$g];
            $o .= '<tr><td class="n">' . $x($r['lokasi'] ?? '') . '</td>'
                . '<td class="n">' . ((float) ($r['luas'] ?? 0) > 0 ? $x(skp_num($r['luas'])) . ' m&sup2;' : '&nbsp;') . '</td>';
            if ($adaDiskon) {
                if ($k === 0) $o .= '<td class="n" rowspan="' . $n . '">Rp ' . number_format((float) ($r['harga_m2'] ?? 0), 0, ',', '.') . '</td>';
                $o .= '<td class="n">' . ((float) ($q['diskon'] ?? 0) > 0 ? $x(angka($q['diskon'])) . '%' : '&nbsp;') . '</td>';
            }
            if ($adaM2) $o .= $rp((float) $q['m2']);
            $o .= $rp((float) $q['bulan']) . '<td class="n masa">' . $x($t['label']) . '</td>';
            if ($k === 0) $o .= '<td class="ket" rowspan="' . $n . '">' . ($ket ?: '&nbsp;') . '</td>';
            $o .= '</tr>';
        }
    }
    return $o . '</table>';
}

/** Tulis jadwal harga transaksi. Daftar kosong berarti jadwalnya dilepas. */
function skp_tahap_simpan(PDO $pdo, int $pid, int $trxId, array $steps): void
{
    if ($trxId <= 0) return;
    $pdo->prepare('DELETE FROM price_steps WHERE transaction_id = ?')->execute([$trxId]);
    if (!$steps) return;
    $ins = $pdo->prepare('INSERT INTO price_steps (property_id, transaction_id, effective_from, monthly_amount, label, created_by) VALUES (?,?,?,?,?,?)');
    foreach ($steps as $s) {
        $ins->execute([$pid, $trxId, $s['from'], $s['amount'], $s['label'], $_SESSION['user']['name'] ?? '']);
    }
}

/**
 * Transaksi lain milik client dan gudang yang sama yang bulannya beririsan
 * dengan $mulai s/d $selesai, atau null kalau tidak ada. Transaksi milik
 * dokumennya sendiri ($trxId, $skpId) tidak dihitung.
 *
 * Kontrak gudang lama disimpan satu transaksi per bulan. Surat lima tahun yang
 * terbit di tengah jalan karena itu bisa menghitung bulan yang sama dua kali.
 */
function skp_tahap_tercatat(PDO $pdo, int $pid, int $clientId, string $kode, string $mulai, string $selesai, int $trxId = 0, int $skpId = 0): ?array
{
    if ($clientId <= 0 || $kode === '' || $mulai === '' || $selesai === '') return null;
    $st = $pdo->prepare("SELECT COUNT(*) n, MIN(t.start_date) mulai, MAX(t.end_date) selesai
                           FROM transactions t
                          WHERE t.property_id = ? AND t.module = 'gudang' AND t.client_id = ? AND t.master_code = ?
                            AND t.start_date <= ? AND t.end_date >= ? AND t.id <> ?
                            AND NOT EXISTS (SELECT 1 FROM skp_documents s WHERE s.id = ? AND (s.transaction_id = t.id OR s.id = t.skp_id))
                            AND " . transaksi_sah_sql('t'));
    $st->execute([$pid, $clientId, $kode, $selesai, $mulai, $trxId, $skpId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r && (int) $r['n'] > 0
        ? ['n' => (int) $r['n'], 'mulai' => (string) $r['mulai'], 'selesai' => (string) $r['selesai']]
        : null;
}

/** Yang menghalangi dokumen bertahap dikirim atau disetujui, atau '' kalau aman. */
function skp_tahap_halangan(PDO $pdo, int $pid, array $src, int $clientId, int $trxId, int $skpId): string
{
    if (!empty($src['tahap']['galat'])) return 'Harga bertahap: ' . implode(', ', $src['tahap']['galat']);
    $c = $src['catat'];
    $lain = skp_tahap_tercatat($pdo, $pid, $clientId, (string) $src['master_code'], $c['mulai'], $c['selesai'], $trxId, $skpId);
    return $lain ? 'Sewa ' . skp_tgl($lain['mulai']) . ' s/d ' . skp_tgl($lain['selesai']) . ' untuk client dan gudang yang sama sudah tercatat di '
        . $lain['n'] . ' transaksi lain. Pilih "Income dicatat mulai" sesudah tanggal itu supaya tidak terhitung dua kali' : '';
}
