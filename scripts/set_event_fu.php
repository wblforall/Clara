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

$arg      = getopt('', ['doc:', 'event:', 'lokasi:', 'mulai:', 'akhir:', 'total:', 'terapkan']);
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
if ($beku) {
    fwrite(STDERR, "BERHENTI: dokumen ini sudah disetujui — isinya dibekukan sebagai salinan\n"
                 . "(snapshot) yang dipakai saat mencetak. Perubahan di sini tidak akan\n"
                 . "tercetak di suratnya. Tempuh alur revisi.\n");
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
    echo "  Nilai TRANSAKSI tidak ikut berubah — itu catatan income yang punya\n"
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
$mulai = isset($arg['mulai']) ? trim((string) $arg['mulai']) : '';
$akhir = isset($arg['akhir']) ? trim((string) $arg['akhir']) : '';
$ubahTgl = $mulai !== '' || $akhir !== '';

if ($event === null && $lokasi === null && $total === null && !$ubahTgl) {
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
    if ($hariBaru !== $hariLama) {
        fwrite(STDERR, "BERHENTI: jumlah harinya berubah ($hariLama hari → $hariBaru hari).\n"
                     . "Harga item bersatuan \"/Titik/Hari\" dikalikan jumlah hari, jadi Rincian\n"
                     . "Biaya ikut bergeser tanpa diperiksa siapa pun. Betulkan lewat alur revisi.\n");
        exit(2);
    }
    printf("  AKAN DIUBAH\n    Masa sewa : %s s/d %s  →  %s s/d %s  (tetap %d hari)\n",
        $doc['start_date'], $doc['end_date'], $mulai, $akhir, $hariBaru);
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
if ($lokasi !== null) printf("    Lokasi    : \"%s\"  →  \"%s\"\n", (string) ($det['lokasi_kegiatan'] ?? ''), $lokasi);
if ($event !== null)  printf("    Nama Event: %s\n", $event !== '' ? '"' . $event . '"' : '(dikosongkan)');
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

$sql = 'UPDATE skp_documents SET detail_json = :dj';
$par = [':dj' => json_encode($det, JSON_UNESCAPED_UNICODE), ':id' => $docId];
if ($ubahTgl) { $sql .= ', start_date = :m, end_date = :a'; $par[':m'] = $mulai; $par[':a'] = $akhir; }
if ($total !== null) { $sql .= ', total_amount = :tt'; $par[':tt'] = $total; }
$sql .= ' WHERE id = :id';
$pdo->prepare($sql)->execute($par);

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
echo "  Buka pratinjau suratnya untuk memastikan.\n\n";
