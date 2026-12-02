<?php
/**
 * Mengisi "Nama Event" — dan bila perlu membetulkan tanggal pemakaian — pada
 * Form Utilities yang SUDAH TERLANJUR disubmit dan sedang menunggu approval.
 *
 * Nama Event baru ada sejak kolomnya dibuat; dokumen yang diisi sebelumnya
 * tidak punya tempat untuk itu. Mengisinya lewat layar menuntut dokumennya
 * ditolak dulu supaya bisa diedit, lalu menempuh ulang seluruh persetujuannya
 * — padahal yang ditambahkan hanya satu baris keterangan di surat.
 *
 * Tanggal boleh ikut dibetulkan, TETAPI hanya bila jumlah harinya sama persis.
 * Harga item bersatuan "/Titik/Hari" dikalikan jumlah hari masa sewa, jadi
 * menggeser durasinya akan menggeser angka di Rincian Biaya tanpa ada yang
 * memeriksanya — dan dokumen ini sudah di meja manager.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang diubah.
 *
 * Pakai:
 *   php scripts/set_event_fu.php --doc=469
 *   php scripts/set_event_fu.php --doc=469 --event="Event BYD" --terapkan
 *   php scripts/set_event_fu.php --doc=478 --event="Event Gaikindo" \
 *       --mulai=2026-11-23 --akhir=2026-11-29 --terapkan
 *
 * --lokasi= : membetulkan "Lokasi Kegiatan" yang tercetak di surat. Isian itu
 *             terisi otomatis dari nama titik medianya, jadi dokumen yang
 *             memakai lebih dari satu jenis media (mis. T-Banner DAN test
 *             drive) hanya menyebut salah satunya.
 *   php scripts/set_event_fu.php --doc=469 --event="Event BYD" \
 *       --lokasi="T-Banner & Test Drive - PJU 1 A (Depan Dunkin Donuts)" --terapkan
 *
 * --total=  : membetulkan "Total Biaya Sewa". Kotak itu terisi otomatis dari
 *             tarif x periode penawaran dan langsung dianggap isian manual,
 *             jadi biaya item yang dicentang sesudahnya tidak pernah masuk ke
 *             sana — suratnya menyebut total yang lebih kecil dari rincian di
 *             atasnya. PPN, grand total, dan terbilang ikut dihitung ulang
 *             supaya tidak ada dua angka yang bertengkar.
 *   php scripts/set_event_fu.php --doc=470 --total=55200000 --terapkan
 *
 * --hari-media= : jumlah hari yang DITAGIH untuk item Media Promo. Baris yang
 *             menyimpan hitungan (tarif x titik x hari) dihitung ulang dengan
 *             jumlah hari ini. Dipakai saat masa pakainya digeser: harga per
 *             titik tetap, yang berubah berapa hari dihitungnya.
 *
 * --termasuk-surat : ikut memperbarui salinan beku (snapshot) yang dibaca saat
 *             mencetak. Tanpa ini dokumen yang sudah disetujui ditolak, karena
 *             mengubah datanya saja akan membuat surat dan sistem menyebut dua
 *             angka berbeda. Dengan ini keduanya diubah bersama-sama.
 *
 * --ikut-transaksi : nilai dan tanggal transaksi tertautnya ikut diubah, dan
 *             baris alokasi income-nya dibangun ulang. Tanpa ini income bulanan
 *             tetap memakai angka lama.
 *
 *   php scripts/set_event_fu.php --doc=478 --total=4050000 --hari-media=6 \
 *       --termasuk-surat --ikut-transaksi --terapkan
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

/** Tanggal gaya Indonesia — sama persis dengan skp_tgl() yang dipakai surat.
 *  Ditulis ulang di sini supaya skrip tidak perlu memuat berkas halaman. */
function sef_tgl(string $d): string
{
    $t = strtotime($d);
    if (!$t) return '';
    $bln = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return (int) date('j', $t) . ' ' . $bln[(int) date('n', $t)] . ' ' . date('Y', $t);
}

$arg      = getopt('', ['doc:', 'event:', 'lokasi:', 'mulai:', 'akhir:', 'total:',
                        'hari-media:', 'termasuk-surat', 'ikut-transaksi', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$docId    = (int) ($arg['doc'] ?? 0);
if ($docId <= 0) { fwrite(STDERR, "Sebutkan dokumennya: --doc=469\n"); exit(2); }

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$st = $pdo->prepare('SELECT id, skp_no, doc_type, status, start_date, end_date, total_amount,
                            deposit_amount, deposit_paid,
                            transaction_id, snapshot_json, detail_json
                       FROM skp_documents WHERE id = ?');
$st->execute([$docId]);
$doc = $st->fetch();
if (!$doc)                             { fwrite(STDERR, "Dokumen $docId tidak ada.\n"); exit(2); }
if (($doc['doc_type'] ?? '') !== 'fu') { fwrite(STDERR, "Dokumen $docId bukan Form Utilities.\n"); exit(2); }

$det = json_decode((string) $doc['detail_json'], true);
if (!is_array($det)) { fwrite(STDERR, "Dokumen $docId belum punya isian detail.\n"); exit(2); }

$hari = function (string $a, string $b): int {
    $ta = strtotime($a); $tb = strtotime($b);
    return ($ta && $tb && $tb >= $ta) ? (int) round(($tb - $ta) / 86400) + 1 : 0;
};
$hariLama = $hari((string) $doc['start_date'], (string) $doc['end_date']);

echo "\nFORM UTILITIES #{$doc['id']}  " . ($doc['skp_no'] ?: '(nomor belum terbit)')
   . "  status \"{$doc['status']}\"\n" . str_repeat('=', 74) . "\n";
printf("  Masa sewa   : %s s/d %s (%d hari)\n", $doc['start_date'], $doc['end_date'], $hariLama);
printf("  Lokasi      : %s\n", (string) ($det['lokasi_kegiatan'] ?? '-'));
printf("  Tgl di surat: %s\n", (string) ($det['tanggal_pemakaian'] ?? '-'));
printf("  Nama Event  : %s\n", trim((string) ($det['nama_event'] ?? '')) ?: '(belum diisi)');

/** Jumlah biaya item yang TERCETAK di surat: kelompok yang harganya
 *  disembunyikan tidak ikut, karena harga yang tidak tercetak di surat tidak
 *  boleh diam-diam menambah tagihan. */
$jumlahItem = static function (array $det): float {
    $sbn = (array) ($det['sembunyi_harga'] ?? []);
    $s   = 0.0;
    foreach (['utilities', 'media_promo', 'parkir'] as $g) {
        if (!empty($sbn[$g])) continue;
        foreach ((array) ($det[$g] ?? []) as $it) {
            // Daftar centang di surat mencetak harga tiap baris yang terisi,
            // tercentang atau tidak — jadi itulah yang dijumlahkan di sini.
            $s += (float) ($it['biaya'] ?? 0);
        }
    }
    return $s;
};
$rp  = static fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
$itm = $jumlahItem($det);

printf("  Nilai       : %s%s\n", $rp($doc['total_amount']),
    abs($itm - (float) $doc['total_amount']) > 0.9
        ? '   <-- jumlah harga item di surat ' . $rp($itm) : '');
printf("  PPN         : %s\n", $rp($det['ppn'] ?? 0));
printf("  Grand Total : %s\n\n", $rp($det['grand'] ?? 0));

// ── Dokumen yang SURATNYA sudah dibekukan tidak bisa dibetulkan dari sini ──
// Yang menentukan bukan ada-tidaknya snapshot, melainkan apakah surat yang
// dicetak membacanya: surat baru beralih ke snapshot setelah dokumennya
// berstatus approved/signed (lihat skp_surat() di app/pages/skp.php). Dokumen
// yang masih "submitted" dicetak dari data hidup — memaksanya lewat alur revisi
// berarti menolak memperbaiki hal yang sebetulnya masih bisa diperbaiki.
$beku = in_array((string) $doc['status'], ['approved', 'signed'], true)
     && trim((string) ($doc['snapshot_json'] ?? '')) !== '';
$ikutSurat = array_key_exists('termasuk-surat', $arg);
if ($beku && !$ikutSurat) {
    fwrite(STDERR, "BERHENTI: dokumen ini sudah disetujui — isinya dibekukan sebagai salinan\n"
                 . "(snapshot) yang dipakai saat mencetak. Mengubah datanya saja akan membuat\n"
                 . "surat dan sistem menyebut dua angka yang berbeda.\n\n"
                 . "  Lewat layar: ajukan \"Permintaan Revisi\" — dokumen terbuka kembali untuk diedit.\n"
                 . "  Lewat skrip: tambahkan --termasuk-surat supaya salinan bekunya ikut\n"
                 . "               diperbarui bersama-sama. Dokumen yang SUDAH DITEKEN client\n"
                 . "               tetap ditolak.\n");
    exit(2);
}
// Yang sudah diteken client tidak pernah boleh disentuh dari sini: surat itu
// sudah menjadi kesepakatan dua pihak, bukan lagi data internal.
if ($ikutSurat && (string) $doc['status'] === 'signed') {
    fwrite(STDERR, "BERHENTI: dokumen ini sudah DITANDATANGANI client. Isinya tidak boleh\n"
                 . "diubah sepihak. Ajukan penghapusan lalu terbitkan dokumen baru.\n");
    exit(2);
}
// ── Dari MANA surat mengambil "Total Biaya Sewa"? ──────────────────────────
// Dokumen mandiri (Gudang/Media) memakai kolomnya sendiri, TAPI begitu ia
// tertaut ke sebuah transaksi, nilai yang dicetak diambil dari transaksi itu
// (skp_form() di app/pages/skp.php: final_amount ?: total_calculated).
// Membetulkan total_amount pada dokumen seperti itu tidak mengubah apa pun di
// suratnya — persis keluhan "sudah dijalankan tapi masih segitu".
$trxId  = (int) ($doc['transaction_id'] ?? 0);
$trx    = null;
if ($trxId > 0) {
    $t = $pdo->prepare('SELECT id, final_amount, total_calculated, pic_name, start_date, end_date,
                               unit_rate, deleted_at
                          FROM transactions WHERE id = ?');
    $t->execute([$trxId]);
    $trx = $t->fetch() ?: null;
    if ($trx && $trx['deleted_at'] !== null) $trx = null;
}
$sumberTrx = $trx !== null;
if ($trx) {
    printf("  Transaksi   : #%d  %s  (PIC %s)  %s s/d %s\n", (int) $trx['id'],
        $rp((float) ($trx['final_amount'] ?: $trx['total_calculated'])),
        (string) ($trx['pic_name'] ?? '-'), (string) $trx['start_date'], (string) $trx['end_date']);
}
echo "  Nilai yang dicetak di surat diambil dari kolom dokumen (total_amount).\n";
if ($sumberTrx) {
    echo array_key_exists('ikut-transaksi', $arg)
        ? "  Nilai TRANSAKSI ikut diubah (--ikut-transaksi) — income bulanannya mengikuti.\n"
        : "  Nilai TRANSAKSI tidak ikut berubah — itu catatan income yang punya\n"
        . "  jejaknya sendiri. Periksa sendiri bila income-nya memang harus bergeser.\n";
}
echo "\n";

$event  = array_key_exists('event', $arg) ? trim((string) $arg['event']) : null;
$lokasi = array_key_exists('lokasi', $arg) ? trim((string) $arg['lokasi']) : null;
$total  = null;
if (array_key_exists('total', $arg)) {
    $angka = preg_replace('/[^0-9]/', '', (string) $arg['total']);
    if ($angka === '') { fwrite(STDERR, "--total harus berupa angka, mis. --total=55200000\n"); exit(2); }
    $total = (float) $angka;
}
$hariMedia = null;
if (array_key_exists('hari-media', $arg)) {
    $hariMedia = (int) preg_replace('/[^0-9]/', '', (string) $arg['hari-media']);
    if ($hariMedia <= 0) { fwrite(STDERR, "--hari-media harus angka hari, mis. --hari-media=6\n"); exit(2); }
}

/**
 * Hitungan per item Media Promo: "Rp 135.000 x 5 titik x N hari".
 *
 * Surat memakai dua sumber, berurutan — dan ini mengikuti aturan yang sama
 * persis (lihat skp_fu_surat() di app/pages/skp_modules.php):
 *
 *   1. Kolom Hitungan yang sudah DIISI pada baris PERTAMA item itu.
 *   2. Kalau kosong, diturunkan: satu item yang dipasang di beberapa titik
 *      tersimpan sebagai beberapa baris bersatuan "/Titik/Hari" dengan nominal
 *      yang sama — jadi tarifnya nominal itu, titiknya jumlah barisnya, dan
 *      harinya masa sewa dokumen.
 *
 * Yang dikembalikan: satu entri per item, menyebut baris mana yang memegang
 * hitungannya. Hanya baris itulah yang dibaca surat, jadi hanya baris itu yang
 * perlu ditulisi.
 */
$hitunganMedia = static function (array $det, int $hariDok): array {
    $kelompok = [];
    foreach ((array) ($det['media_promo'] ?? []) as $i => $it) {
        if (empty($it['checked']) && (float) ($it['biaya'] ?? 0) <= 0) continue;
        $nm = trim((string) ($it['ket'] ?? '')) !== '' ? (string) $it['ket'] : (string) ($it['nama'] ?? '');
        $kelompok[mb_strtolower($nm)][$i] = $it;
    }
    $out = [];
    foreach ($kelompok as $baris) {
        $idx   = array_key_first($baris);
        $awal  = $baris[$idx];
        $tarif = (float) ($awal['tarif'] ?? 0);
        $titik = (int) ($awal['titik'] ?? 0);
        $hari  = (int) ($awal['hari'] ?? 0);
        $asal  = 'tersimpan';
        if ($tarif <= 0 || $titik <= 0 || $hari <= 0) {
            // Diturunkan — hanya bila SELURUH barisnya "/Titik/Hari" bernominal sama.
            $satu = null; $sah = $hariDok > 0;
            foreach ($baris as $r) {
                $sat = strtolower(preg_replace('/\s+/', '', (string) ($r['satuan'] ?? '')));
                $nil = (float) ($r['biaya'] ?? 0);
                if ($sat !== '/titik/hari' || $nil <= 0) { $sah = false; break; }
                if ($satu === null) $satu = $nil;
                elseif (abs($satu - $nil) > 0.009) { $sah = false; break; }
            }
            if (!$sah) continue;
            $tarif = (float) $satu; $titik = count($baris); $hari = $hariDok;
            $asal  = 'diturunkan';
        }
        $out[] = ['idx' => $idx, 'lain' => array_slice(array_keys($baris), 1),
                  'nama' => trim((string) ($awal['ket'] ?? '')) !== '' ? (string) $awal['ket'] : (string) ($awal['nama'] ?? ''),
                  'tarif' => $tarif, 'titik' => $titik, 'hari' => $hari, 'asal' => $asal];
    }
    return $out;
};

$mulai = isset($arg['mulai']) ? trim((string) $arg['mulai']) : '';
$akhir = isset($arg['akhir']) ? trim((string) $arg['akhir']) : '';
$ubahTgl = $mulai !== '' || $akhir !== '';

if ($event === null && $lokasi === null && $total === null && $hariMedia === null && !$ubahTgl) {
    echo "  Sebutkan yang mau diisi, mis.:\n";
    echo "    php scripts/set_event_fu.php --doc=$docId --event=\"Event BYD\"\n\n";
    exit(0);
}

if ($ubahTgl) {
    foreach (['--mulai' => $mulai, '--akhir' => $akhir] as $nm => $v) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || strtotime($v) === false) {
            fwrite(STDERR, "$nm harus berbentuk YYYY-MM-DD.\n"); exit(2);
        }
    }
    $hariBaru = $hari($mulai, $akhir);
    if ($hariBaru <= 0) { fwrite(STDERR, "Tanggal akhir mendahului tanggal mulai.\n"); exit(2); }
    // Gerbang ini ada karena harga bersatuan "/Titik/Hari" dikalikan jumlah
    // hari: menggeser durasinya menggeser Rincian Biaya tanpa ada yang
    // memeriksanya. Begitu nilainya DISEBUTKAN sendiri lewat --total, yang
    // ditakutkan itu tidak bisa terjadi — angkanya sudah ditentukan manusia.
    if ($hariBaru !== $hariLama && $total === null) {
        fwrite(STDERR, "BERHENTI: jumlah harinya berubah ($hariLama hari → $hariBaru hari).\n"
                     . "Harga item bersatuan \"/Titik/Hari\" dikalikan jumlah hari, jadi Rincian\n"
                     . "Biaya ikut bergeser tanpa diperiksa siapa pun.\n\n"
                     . "  Sebutkan nilai barunya dengan --total= supaya tidak ada angka yang\n"
                     . "  bergeser diam-diam, atau betulkan lewat alur revisi.\n");
        exit(2);
    }
    printf("  AKAN DIUBAH\n    Masa sewa : %s s/d %s  →  %s s/d %s  (%s)\n",
        $doc['start_date'], $doc['end_date'], $mulai, $akhir,
        $hariBaru === $hariLama ? "tetap $hariBaru hari" : "$hariLama hari → $hariBaru hari");
}
if (!$ubahTgl) echo "  AKAN DIUBAH\n";
if ($total !== null) {
    printf("    Nilai     : %s  ->  %s\n", $rp($doc['total_amount']), $rp($total));
    // PPN & grand total TIDAK ikut dihitung ulang: dokumen tanpa PPN memang
    // bernilai 0 di sana, dan angka yang diketik sendiri adalah keputusan
    // pengisinya. Yang diperiksa cuma satu — sesudah diubah, penjumlahan di
    // surat harus tetap nyambung. Kalau tidak, lebih baik berhenti daripada
    // mencetak dua angka yang bertengkar.
    $ppnLama   = (float) ($det['ppn'] ?? 0);
    $grandLama = (float) ($det['grand'] ?? 0);
    if ($grandLama > 0 && abs(($total + $ppnLama) - $grandLama) > 0.9) {
        fwrite(STDERR, "\nBERHENTI: penjumlahannya jadi tidak nyambung.\n"
            . "  " . $rp($total) . " + PPN " . $rp($ppnLama) . " = " . $rp($total + $ppnLama)
            . ", tapi Grand Total tersimpan " . $rp($grandLama) . ".\n"
            . "  Sebutkan nilai yang membuat ketiganya cocok, atau betulkan PPN &\n"
            . "  Grand Total-nya lewat formulir.\n\n");
        exit(2);
    }
    printf("    PPN       : %s (tetap)\n    Grand Tot.: %s (tetap)\n",
        $rp($ppnLama), $rp($grandLama));
    if (abs($itm - $total) > 0.9) {
        printf("    Catatan   : jumlah harga item di surat %s — nilai barunya beda %s.\n",
            $rp($itm), $rp(abs($itm - $total)));
    }
}
if ($hariMedia !== null) {
    $brs = $hitunganMedia($det, $ubahTgl ? $hari($mulai, $akhir) : $hariLama);
    if (!$brs) {
        fwrite(STDERR, "\nBERHENTI: tidak ada baris Media Promo yang menyimpan hitungan\n"
            . "  (tarif x titik x hari). Tidak ada yang bisa dihitung ulang dengan --hari-media.\n\n");
        exit(2);
    }
    $jmlBaru = 0.0;
    foreach ($brs as $it) {
        $lamaN = $it['tarif'] * $it['titik'] * $it['hari'];
        $baruN = $it['tarif'] * $it['titik'] * $hariMedia;
        $jmlBaru += $baruN;
        printf("    %-10s: %s x %d titik x %d hari = %s  →  x %d hari = %s%s\n",
            mb_substr($it['nama'], 0, 10), $rp($it['tarif']), $it['titik'], $it['hari'],
            $rp($lamaN), $hariMedia, $rp($baruN),
            $it['asal'] === 'diturunkan' ? '   (hitungan baru ditulis ke formulir)' : '');
    }
    // Satu item boleh punya beberapa baris — satu per titik pemasangan. Baris
    // pertama biasanya memuat seluruh titiknya sekaligus, sisanya pengulangan
    // tampilan. Karena itu jumlah seluruh baris BUKAN ukuran yang benar; yang
    // dicari apakah ada baris yang nilainya sama dengan --total.
    if ($total !== null) {
        $cocok = null;
        foreach ($brs as $it) {
            if (abs($it['tarif'] * $it['titik'] * $hariMedia - $total) < 0.9) { $cocok = $it['nama']; break; }
        }
        if ($cocok !== null) {
            printf("    Cocok     : hitungan \"%s\" sama dengan --total %s.\n", $cocok, $rp($total));
        } elseif (abs($jmlBaru - $total) < 0.9) {
            printf("    Cocok     : jumlah seluruh baris Media sama dengan --total %s.\n", $rp($total));
        } else {
            printf("    Catatan   : tidak ada baris Media yang persis %s. Periksa sendiri — bisa\n"
                 . "                jadi benar, bila dokumen ini juga memuat utilities atau parkir.\n",
                $rp($total));
        }
    }
}
if ($lokasi !== null) printf("    Lokasi    : \"%s\"  →  \"%s\"\n", (string) ($det['lokasi_kegiatan'] ?? ''), $lokasi);
if ($event !== null)  printf("    Nama Event: %s\n", $event !== '' ? '"' . $event . '"' : '(dikosongkan)');

$ikutTrx = array_key_exists('ikut-transaksi', $arg);
if ($ikutTrx && !$trx) {
    fwrite(STDERR, "BERHENTI: --ikut-transaksi diminta, tetapi dokumen ini tidak tertaut\n"
                 . "  ke transaksi mana pun (atau transaksinya sudah dihapus).\n");
    exit(2);
}
if ($beku) {
    printf("    Surat     : salinan beku (snapshot) ikut diperbarui, jadi surat dan\n"
         . "                sistem tetap menyebut angka yang sama.\n");
}
if ($ikutTrx) {
    $trxLama = (float) ($trx['final_amount'] ?: $trx['total_calculated']);
    printf("    Transaksi : #%d  %s  →  %s\n", (int) $trx['id'], $rp($trxLama),
        $rp($total !== null ? $total : $trxLama));
    if ($ubahTgl) printf("                %s s/d %s  →  %s s/d %s\n",
        (string) $trx['start_date'], (string) $trx['end_date'], $mulai, $akhir);
    $cek = $pdo->prepare('SELECT COUNT(*) FROM transaction_allocations WHERE transaction_id = ?');
    $cek->execute([(int) $trx['id']]);
    $nAlok = (int) $cek->fetchColumn();
    printf("                baris income bulanan: %s\n", $nAlok > 0
        ? "$nAlok baris dibangun ulang"
        : "belum ada (dokumen belum diteken client) — terbentuk saat diteken");
} elseif ($trx) {
    printf("    Transaksi : #%d TIDAK ikut berubah. Income bulanan tetap memakai angka\n"
         . "                lama — tambahkan --ikut-transaksi bila memang harus bergeser.\n",
        (int) $trx['id']);
}
echo "\n";

if (!$terapkan) {
    echo "  SIMULASI — belum ada yang diubah. Tambahkan --terapkan untuk menyimpan.\n\n";
    exit(1);
}

if ($event !== null)  $det['nama_event'] = mb_substr($event, 0, 160);
if ($lokasi !== null) $det['lokasi_kegiatan'] = mb_substr($lokasi, 0, 190);
if ($ubahTgl) {
    // Tanggal yang TERCETAK disusun ulang dengan pembentuk yang sama dengan
    // formulirnya, supaya surat dan sistem tidak pernah menyebut dua tanggal.
    $det['tanggal_pemakaian'] = sef_tgl($mulai) . ' – ' . sef_tgl($akhir);
}

if ($hariMedia !== null) {
    foreach ($hitunganMedia($det, $ubahTgl ? $hari($mulai, $akhir) : $hariLama) as $it) {
        // Surat hanya membaca baris PERTAMA tiap item. Baris titik lainnya
        // dikosongkan hitungannya supaya tidak ada angka kedua yang tertinggal
        // dan terbaca sebagai perhitungan yang berbeda.
        $det['media_promo'][$it['idx']]['tarif'] = $it['tarif'];
        $det['media_promo'][$it['idx']]['titik'] = $it['titik'];
        $det['media_promo'][$it['idx']]['hari']  = $hariMedia;
        foreach ($it['lain'] as $j) {
            $det['media_promo'][$j]['tarif'] = '';
            $det['media_promo'][$j]['titik'] = '';
            $det['media_promo'][$j]['hari']  = '';
        }
    }
}

$sql = 'UPDATE skp_documents SET detail_json = :dj';
$par = [':dj' => json_encode($det, JSON_UNESCAPED_UNICODE), ':id' => $docId];
if ($ubahTgl) { $sql .= ', start_date = :m, end_date = :a'; $par[':m'] = $mulai; $par[':a'] = $akhir; }
if ($total !== null) { $sql .= ', total_amount = :tt'; $par[':tt'] = $total; }
// Salinan beku ikut digeser dengan SELISIH yang sama, bukan ditulis ulang dari
// nol: hubungan antar angkanya (sewa → total → setelah PPN → grand total) sudah
// terbentuk saat dokumen disetujui, dan hubungan itulah yang harus dipertahankan.
$snapBaru = null;
if ($beku) {
    $snap = json_decode((string) $doc['snapshot_json'], true);
    if (!is_array($snap)) {
        fwrite(STDERR, "BERHENTI: salinan beku dokumen ini tidak terbaca. Tidak ada yang diubah.\n");
        exit(2);
    }
    // Salinan beku menyimpan TEMBUSAN isian detailnya sendiri, dan surat
    // mencetak dari tembusan itu — bukan dari detail_json yang hidup. Tanpa
    // baris ini, tanggal & rincian item di surat tetap yang lama walaupun
    // sistem sudah menyebut yang baru. Digabung, bukan ditimpa, supaya kunci
    // yang hanya ada di salinan beku tidak ikut hilang.
    $snap['detail'] = array_merge((array) ($snap['detail'] ?? []), $det);
    if ($ubahTgl) {
        $snap['start_date'] = $mulai;
        $snap['end_date']   = $akhir;
        $snap['days']       = $hari($mulai, $akhir);
    }
    if ($total !== null) {
        $selisih = $total - (float) $doc['total_amount'];
        foreach (['sewa', 'total', 'after_ppn', 'grand_total'] as $k) {
            if (isset($snap['amounts'][$k])) {
                $snap['amounts'][$k] = (float) $snap['amounts'][$k] + $selisih;
            }
        }
    }
    $snapBaru = json_encode($snap, JSON_UNESCAPED_UNICODE);
    $sql .= ', snapshot_json = :sn';
    $par[':sn'] = $snapBaru;
}

$sql .= ' WHERE id = :id';
$pdo->prepare($sql)->execute($par);

if ($ikutTrx) {
    $tsql = 'UPDATE transactions SET updated_at = NOW()';
    $tpar = [':id' => (int) $trx['id']];
    if ($total !== null) {
        $tsql .= ', total_calculated = :tc, override_amount = :ov, final_amount = :fa';
        $tpar[':tc'] = $total; $tpar[':ov'] = $total; $tpar[':fa'] = $total;
    }
    if ($ubahTgl) {
        $tsql .= ', start_date = :m, end_date = :a, period_key = :pk';
        $tpar[':m'] = $mulai; $tpar[':a'] = $akhir; $tpar[':pk'] = substr($mulai, 0, 7);
    }
    $pdo->prepare($tsql . ' WHERE id = :id')->execute($tpar);

    // Baris income bulanan dibangun ulang HANYA bila sudah ada. Transaksi yang
    // dokumennya belum diteken client memang belum punya baris apa pun, dan
    // membuatkannya di sini sama saja dengan mengakui income lebih awal.
    $cek->execute([(int) $trx['id']]);
    if ((int) $cek->fetchColumn() > 0) {
        require_once $root . '/app/AllocationService.php';
        $tb = $pdo->prepare('SELECT * FROM transactions WHERE id = ?');
        $tb->execute([(int) $trx['id']]);
        AllocationService::saveAllocations($pdo, (int) $trx['id'], (array) $tb->fetch());
    }
    audit($pdo, 'update', 'transactions', (string) $trx['id'],
        array_filter(['final_amount' => $total, 'start_date' => $ubahTgl ? $mulai : null,
                      'end_date' => $ubahTgl ? $akhir : null], fn($v) => $v !== null),
        ['final_amount' => $trx['final_amount'], 'start_date' => $trx['start_date'],
         'end_date' => $trx['end_date']], 'transactions');
}

audit($pdo, 'update', 'skp_documents', (string) $docId,
    array_filter(['nama_event' => $event, 'lokasi_kegiatan' => $lokasi, 'start_date' => $ubahTgl ? $mulai : null,
                  'end_date' => $ubahTgl ? $akhir : null, 'total_amount' => $total], fn($v) => $v !== null),
    ['start_date' => $doc['start_date'], 'end_date' => $doc['end_date'], 'total_amount' => $doc['total_amount'],
     'nama_event' => (string) (json_decode((string) $doc['detail_json'], true)['nama_event'] ?? '')], 'skp');

// Dibaca ULANG dari basis data — yang dilaporkan hasil akhirnya, bukan niatnya.
$st->execute([$docId]);
$u  = $st->fetch();
$ud = json_decode((string) $u['detail_json'], true);
printf("  TERSIMPAN — dibaca ulang:\n    Lokasi      : %s\n    Masa sewa   : %s s/d %s\n    Tgl di surat: %s\n    Nama Event  : %s\n",
    (string) ($ud['lokasi_kegiatan'] ?? '-'),
    $u['start_date'], $u['end_date'],
    (string) ($ud['tanggal_pemakaian'] ?? '-'),
    trim((string) ($ud['nama_event'] ?? '')) ?: '(kosong)');
printf("    Total Sewa  : %s\n    PPN         : %s\n    Grand Total : %s\n",
    $rp($u['total_amount']), $rp($ud['ppn'] ?? 0), $rp($ud['grand'] ?? 0));
if ($hariMedia !== null) {
    foreach ($hitunganMedia($ud, (int) $hari((string) $u['start_date'], (string) $u['end_date'])) as $it) {
        printf("    %-12s: %s x %d titik x %d hari = %s\n", mb_substr($it['nama'], 0, 12),
            $rp($it['tarif']), $it['titik'], $it['hari'], $rp($it['tarif'] * $it['titik'] * $it['hari']));
    }
}
if ($beku) {
    $us = json_decode((string) $u['snapshot_json'], true);
    printf("    Di surat    : %s s/d %s (%s hari) — %s\n",
        (string) ($us['start_date'] ?? '?'), (string) ($us['end_date'] ?? '?'),
        (string) ($us['days'] ?? '?'), $rp($us['amounts']['grand_total'] ?? 0));
}
if ($ikutTrx) {
    $tb2 = $pdo->prepare('SELECT start_date, end_date, final_amount, period_key FROM transactions WHERE id = ?');
    $tb2->execute([(int) $trx['id']]);
    $tu = $tb2->fetch();
    printf("    Transaksi   : #%d  %s  %s s/d %s  (periode %s)\n", (int) $trx['id'],
        $rp($tu['final_amount']), (string) $tu['start_date'], (string) $tu['end_date'],
        (string) $tu['period_key']);
}
echo "  Buka pratinjau suratnya untuk memastikan.\n\n";
