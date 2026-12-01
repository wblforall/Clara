<?php
/**
 * Membaca isian sebuah dokumen SKP/SKS/FU apa adanya — tidak mengubah apa pun.
 *
 * Dipakai saat suratnya tidak mencetak baris yang diharapkan. Yang menentukan
 * bentuk Rincian Pembayaran Sewa bukan nilai akhirnya, melainkan JENIS HARGA
 * (pricing_type), ada-tidaknya tarif, dan penanda prorata — ketiganya tidak
 * kelihatan di surat, jadi tanpa ini orang hanya bisa menebak.
 *
 * Pakai:
 *   php scripts/cek_skp.php --doc=499
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg   = getopt('', ['doc:']);
$docId = (int) ($arg['doc'] ?? 0);
if ($docId <= 0) { fwrite(STDERR, "Sebutkan dokumennya: --doc=499\n"); exit(2); }

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$rp = static fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
$yn = static fn($v) => !empty($v) ? 'ya' : 'tidak';

$st = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ?');
$st->execute([$docId]);
$doc = $st->fetch();
if (!$doc) { fwrite(STDERR, "Dokumen $docId tidak ada.\n"); exit(2); }

echo "\nDOKUMEN #{$doc['id']}  " . ($doc['skp_no'] ?: '(nomor belum terbit)')
   . "  jenis \"{$doc['doc_type']}\"  status \"{$doc['status']}\"\n" . str_repeat('=', 74) . "\n";
printf("  Masa sewa       : %s s/d %s\n", $doc['start_date'], $doc['end_date']);
printf("  Unit            : %s\n", (string) ($doc['master_code'] ?: '-'));
printf("  Nilai dokumen   : %s\n", $rp($doc['total_amount']));
printf("  Tarif dokumen   : %s\n", $rp($doc['unit_rate']));
printf("  Prorata kalender: %s\n", $yn($doc['prorata_kalender']));
printf("  PIC             : %s\n", (string) ($doc['pic_name'] ?: '-'));
printf("  Snapshot        : %s\n", trim((string) $doc['snapshot_json']) !== '' ? 'ADA (surat dicetak dari sini)' : 'belum ada (surat dicetak dari data hidup)');

// ── Sumbernya: penawaran atau transaksi ────────────────────────────────────
$src = null; $asal = '';
if (!empty($doc['offer_id'])) {
    $q = $pdo->prepare('SELECT id, offer_no, pricing_type, unit_rate, area_sqm, slots, quantity,
                               start_date, end_date, contract_months, total_calculated, override_amount,
                               prorata_kalender, electricity_flag, electricity_amount, electricity_monthly
                          FROM offers WHERE id = ?');
    $q->execute([(int) $doc['offer_id']]);
    $src = $q->fetch(); $asal = 'Surat Penawaran #' . $doc['offer_id'];
} elseif (!empty($doc['transaction_id'])) {
    $q = $pdo->prepare('SELECT id, pricing_type, unit_rate, area_sqm, slots, quantity,
                               start_date, end_date, contract_months, total_calculated, final_amount,
                               prorata_kalender
                          FROM transactions WHERE id = ?');
    $q->execute([(int) $doc['transaction_id']]);
    $src = $q->fetch(); $asal = 'Transaksi #' . $doc['transaction_id'];
}

echo "\n  SUMBER: " . ($asal ?: 'mandiri (tidak lewat penawaran/transaksi)') . "\n";
if ($src) {
    foreach ($src as $k => $v) {
        if ($k === 'id') continue;
        $tampil = is_numeric($v) && preg_match('/amount|rate|calculated/', $k) ? $rp($v) : (string) ($v ?? '-');
        printf("    %-20s: %s\n", $k, $tampil === '' ? '-' : $tampil);
    }
}

// ── Inilah yang menentukan bentuk rincian di surat ─────────────────────────
$pt    = (string) ($src['pricing_type'] ?? '');
$mulai = (string) ($src['start_date'] ?? $doc['start_date']);
$akhir = (string) ($src['end_date']   ?? $doc['end_date']);
$tarif = (float) ($src['unit_rate'] ?? $doc['unit_rate']);
$luas  = (float) ($src['area_sqm'] ?? 0);
$sewa  = (float) ($src['override_amount'] ?? 0) ?: (float) ($src['final_amount'] ?? 0)
       ?: (float) ($src['total_calculated'] ?? 0) ?: (float) $doc['total_amount'];

$faktor = function_exists('clara_bulan_prorata') ? clara_bulan_prorata($mulai, $akhir) : 0.0;

echo "\n  YANG MENENTUKAN BENTUK RINCIAN DI SURAT\n" . str_repeat('-', 74) . "\n";
printf("    Jenis harga (pricing_type) : %s\n", $pt !== '' ? $pt : '(kosong)');
printf("    Tarif tersimpan            : %s%s\n", $rp($tarif), $tarif <= 0 ? '   <-- kosong' : '');
printf("    Faktor prorata (bulan)     : %s\n", $faktor > 0 ? number_format($faktor, 6, ',', '.') : '0');

$bulanan = in_array($pt, ['monthly', 'monthly_area'], true);
if (!function_exists('clara_sewa_sebulan')) {
    echo "\n    PERHATIAN: kode terbaru BELUM terpasang di server ini — fungsi\n"
       . "    clara_sewa_sebulan() tidak ada. Jalankan \"git pull\" lebih dulu.\n";
} elseif (!$bulanan) {
    printf("\n    Baris \"Biaya Sewa / Bulan\" TIDAK dicetak karena jenis harganya \"%s\",\n", $pt !== '' ? $pt : '(kosong)');
    echo   "    bukan bulanan. Harga sebulan tidak diturunkan dari kontrak harian —\n"
       . "    angkanya akan jadi karangan.\n";
    if ($faktor > 0 && $sewa > 0) {
        printf("    (Seandainya dihargai bulanan, sebulan penuhnya %s.)\n", $rp(round($sewa / $faktor)));
    }
    echo   "    Perbaikannya di formulir: ubah Dasar Harga Sewa jadi \"Per bulan\",\n"
       . "    isi tarifnya, lalu centang prorata bulan kalender.\n";
} else {
    $sebulan = clara_sewa_sebulan($pt, $tarif, $luas, $sewa, $mulai, $akhir);
    $hari    = clara_prorata_hari($pt, $mulai, $akhir);
    printf("\n    Biaya Sewa / Bulan yang akan dicetak : %s\n", $sebulan > 0 ? $rp($sebulan) : '(tidak dicetak)');
    printf("    Keterangan prorata                   : %s\n", $hari > 0 ? "prorate $hari hari" : '(tidak ada — masa sewa bulan bulat)');
    if (trim((string) $doc['snapshot_json']) !== '') {
        $snap = json_decode((string) $doc['snapshot_json'], true) ?: [];
        printf("    Di snapshot: sewa_per_bulan=%s  prorata_hari=%s\n",
            array_key_exists('sewa_per_bulan', $snap) ? $rp($snap['sewa_per_bulan']) : '(tidak ada)',
            array_key_exists('prorata_hari', $snap) ? (string) $snap['prorata_hari'] : '(tidak ada)');
        echo "    Surat dicetak dari snapshot — kunci yang \"(tidak ada)\" berarti dokumen\n"
           . "    ini terbit sebelum baris itu dibuat, dan cetak ulangnya memang tidak berubah.\n";
    }
}
echo "\n";
