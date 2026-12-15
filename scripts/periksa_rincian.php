<?php
/**
 * Memeriksa kenapa contoh surat sebuah PENAWARAN masih berbentuk Ringkas,
 * padahal kontraknya panjang dan seharusnya Per bulan.
 *
 * Tidak mengubah apa pun. Yang diperiksa, berurutan:
 *   1. berkas yang TERPASANG di server sudah memuat aturan barunya
 *   2. masa sewa penawaran -> jumlah bulan
 *   3. bentuk rincian yang akan dipakai contoh suratnya
 *   4. apakah PHP masih menyajikan berkas versi lama dari ingatannya (opcache)
 *
 * Pakai:
 *   php scripts/periksa_rincian.php --offer=209
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';
require_once $root . '/app/AllocationService.php';

$arg     = getopt('', ['offer:']);
$offerId = (int) ($arg['offer'] ?? 0);
if ($offerId <= 0) { fwrite(STDERR, "Sebutkan penawarannya: --offer=209\n"); exit(2); }

$pdo = Database::connect();

echo str_repeat('=', 64), "\n";
echo "PEMERIKSAAN BENTUK RINCIAN — penawaran $offerId\n";
echo str_repeat('=', 64), "\n\n";

/* 1 — berkas di server ------------------------------------------------- */
$berkas  = $root . '/app/pages/skp.php';
$isi     = (string) file_get_contents($berkas);
$adaBaru = str_contains($isi, '$gayaTersimpan');
echo "1. Berkas terpasang (app/pages/skp.php)\n";
echo "   Aturan baru            : " . ($adaBaru ? 'ADA' : 'BELUM ADA — jalankan: git pull') . "\n";
echo "   Terakhir berubah       : " . date('Y-m-d H:i:s', (int) filemtime($berkas)) . "\n\n";

/* 2 — masa sewa penawaran ---------------------------------------------- */
$st = $pdo->prepare('SELECT id, offer_no, pricing_type, start_date, end_date, contract_months
                     FROM offers WHERE id = ? LIMIT 1');
$st->execute([$offerId]);
$o = $st->fetch(PDO::FETCH_ASSOC);
if (!$o) { echo "Penawaran $offerId tidak ditemukan.\n"; exit(1); }

try {
    $bulan = (int) AllocationService::totalCalculated([
        'pricing_type' => 'monthly', 'unit_rate' => 1, 'quantity' => 1, 'slots' => 1,
        'area_sqm' => 0, 'start_date' => $o['start_date'], 'end_date' => $o['end_date'],
        'contract_months' => null,
    ]);
} catch (Throwable $e) { $bulan = 1; }
$bulan = max(1, $bulan);

echo "2. Penawaran\n";
echo "   Nomor                  : " . ($o['offer_no'] ?: '(belum bernomor)') . "\n";
echo "   Cara harga             : " . (string) $o['pricing_type'] . "\n";
echo "   Masa sewa              : {$o['start_date']} s/d {$o['end_date']}\n";
echo "   Jumlah bulan           : $bulan\n\n";

/* 3 — dokumen SKP yang sudah ada --------------------------------------- */
$st = $pdo->prepare("SELECT id, skp_no, status, rincian_gaya, dp_periode
                     FROM skp_documents
                     WHERE offer_id = ? AND deleted_at IS NULL
                     ORDER BY id DESC LIMIT 1");
$st->execute([$offerId]);
$doc = $st->fetch(PDO::FETCH_ASSOC);

echo "3. Dokumen SKP dari penawaran ini\n";
if (!$doc) {
    echo "   Belum ada — contoh suratnya memakai bawaan.\n\n";
    $gaya = $bulan >= 2 ? 'bulanan' : 'ringkas';
    $asal = 'bawaan (kontrak ' . $bulan . ' bulan)';
} else {
    $tersimpan = (string) ($doc['rincian_gaya'] ?? '');
    echo "   Dokumen                : {$doc['id']} — " . ($doc['skp_no'] ?: '(belum bernomor)')
       . " — {$doc['status']}\n";
    echo "   Bentuk tersimpan       : " . ($tersimpan === '' ? '(belum pernah dipilih)' : $tersimpan) . "\n\n";
    if ($tersimpan !== '') { $gaya = $tersimpan === 'bulanan' ? 'bulanan' : 'ringkas'; $asal = 'pilihan tersimpan'; }
    else { $gaya = $bulan >= 2 ? 'bulanan' : 'ringkas'; $asal = 'bawaan (kontrak ' . $bulan . ' bulan)'; }
}

echo "4. Bentuk yang dipakai contoh surat\n";
echo "   Hasil                  : " . strtoupper($gaya) . " — $asal\n\n";

/* 5 — ingatan PHP (opcache) -------------------------------------------- */
echo "5. Ingatan PHP di server (opcache)\n";
if (!function_exists('opcache_get_status')) {
    echo "   Tidak aktif pada php-cli — tidak bisa dibaca dari sini.\n";
} else {
    $s = @opcache_get_status(false);
    echo "   Aktif                  : " . (($s && !empty($s['opcache_enabled'])) ? 'YA' : 'tidak') . "\n";
}
echo "   Catatan: php-cli dan PHP yang melayani browser punya ingatan SENDIRI-\n";
echo "   sendiri. Kalau butir 1 menyebut ADA dan butir 4 menyebut BULANAN tapi\n";
echo "   suratnya di browser masih Ringkas, berarti PHP yang melayani browser\n";
echo "   masih memakai salinan lama. Di cPanel: Select PHP Version -> Options\n";
echo "   -> Save (tanpa mengubah apa pun) akan memaksanya memuat ulang.\n\n";

echo str_repeat('-', 64), "\n";
if ($adaBaru && $gaya === 'bulanan') {
    echo "Kode & data sudah benar. Sisanya soal muat ulang di sisi server.\n";
} elseif (!$adaBaru) {
    echo "Berkasnya belum diperbarui. Jalankan: git pull\n";
} else {
    echo "Dokumennya sudah pernah memilih bentuk Ringkas. Ubah di formulir SKP,\n";
    echo "bagian Rincian Pembayaran -> Bentuk Rincian -> Per bulan.\n";
}
