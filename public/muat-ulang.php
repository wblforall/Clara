<?php
/**
 * Memaksa PHP melupakan salinan berkas lama (opcache), tanpa menunggu
 * restart dari cPanel.
 *
 * Kenapa ada: `git pull` mengganti berkas di disk, tetapi PHP yang melayani
 * browser menyimpan hasil kompilasinya di ingatan. Pada server yang
 * opcache.validate_timestamps-nya mati, berkas baru TIDAK pernah dibaca
 * ulang — aplikasi tetap berjalan dengan kode lama sampai PHP dimuat ulang,
 * dan dari luar kelihatan seolah perbaikannya tidak pernah terpasang.
 * Berkas statis (CSS/gambar) tidak lewat ingatan ini, jadi yang berubah cuma
 * tampilannya — itu yang paling membingungkan saat menelusuri.
 *
 * Harus dibuka lewat BROWSER, bukan php-cli: php-cli punya ingatan sendiri,
 * mengosongkannya di sana tidak berpengaruh apa pun pada yang dipakai browser.
 *
 * Hanya untuk Super Admin yang sedang masuk. Tidak mengubah data apa pun.
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/helpers.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    /* Simpanan sesi harus SAMA PERSIS dengan yang dipakai public/index.php,
       kalau tidak halaman ini membuka sesi kosong dan selalu menolak. */
    $sessionPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'clara-sessions';
    if (is_dir($sessionPath) && is_writable($sessionPath)) {
        ini_set('session.save_path', $sessionPath);
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'samesite' => 'Lax',
    ]);
    session_name('CLARA');
    session_start();
}

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (empty($_SESSION['user'])) {
    http_response_code(403);
    echo "Belum masuk. Buka CLARA dan masuk dulu, lalu muat halaman ini lagi.\n";
    exit;
}
if (($_SESSION['user']['role'] ?? '') !== 'superadmin') {
    http_response_code(403);
    echo "Halaman ini hanya untuk Super Admin.\n";
    exit;
}

echo "MUAT ULANG KODE CLARA\n";
echo str_repeat('=', 48), "\n\n";

$skp = dirname(__DIR__) . '/app/pages/skp.php';
echo "Berkas di disk  : app/pages/skp.php\n";
echo "Terakhir berubah: " . date('Y-m-d H:i:s', (int) filemtime($skp)) . "\n\n";

clearstatcache(true);

if (!function_exists('opcache_reset')) {
    echo "opcache tidak terpasang pada PHP ini.\n";
    echo "Berarti kode lama TIDAK datang dari sini — laporkan ini apa adanya.\n";
    exit;
}

$sebelum = @opcache_get_status(false);
if (!$sebelum || empty($sebelum['opcache_enabled'])) {
    echo "opcache terpasang tetapi sedang MATI untuk browser.\n";
    echo "Berarti kode lama TIDAK datang dari sini — laporkan ini apa adanya.\n";
    exit;
}

$jumlah = (int) ($sebelum['opcache_statistics']['num_cached_scripts'] ?? 0);
echo "Berkas yang tersimpan di ingatan sebelum dibersihkan: $jumlah\n";

$ok = @opcache_reset();
clearstatcache(true);

/* Angka "tersimpan" tidak langsung turun: opcache menjadwalkan pembersihan,
   lalu benar-benar mengosongkan ingatannya saat permintaan berikutnya masuk.
   Jadi yang dilaporkan di sini perintahnya diterima atau tidak, bukan
   hitungan berkasnya. */
echo "\n";
echo $ok ? "BERHASIL — ingatan kode dibersihkan.\n"
         : "GAGAL — opcache menolak dibersihkan.\n";
echo "\nTutup tab surat yang lama, lalu buka suratnya dari awal.\n";
