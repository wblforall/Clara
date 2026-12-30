<?php
/**
 * Mencadangkan seluruh isi database CLARA ke satu berkas .sql.gz.
 *
 * Mencadangkan hanya MEMBACA, tidak ada data yang berubah. Berkasnya berisi
 * data client, jadi ditaruh di luar folder web dan hanya bisa dibaca pemilik
 * akunnya. Setelah ditulis, berkasnya dibaca ulang sampai habis dan jumlah
 * barisnya dicocokkan dengan database. Berkas yang tidak lolos tidak disimpan,
 * supaya cadangan yang rusak tidak pernah dikira bisa dipakai.
 *
 * Sengaja tidak memakai mysqldump: di hosting bersama program itu belum tentu
 * ada atau boleh dijalankan, sedangkan koneksi yang dipakai di sini sama dengan
 * koneksi aplikasinya.
 *
 * Pakai:
 *   php scripts/cadangkan_db.php                       # mencadangkan
 *   php scripts/cadangkan_db.php --ke=/folder/lain     # folder tujuan lain
 *   php scripts/cadangkan_db.php --pulihkan=/berkas    # mengembalikan isi database
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';

date_default_timezone_set('Asia/Makassar');   // jam Balikpapan, supaya nama berkasnya sesuai jam di dinding

const TANDA_SELESAI = '-- SELESAI ';

function gagal(string $pesan): never
{
    fwrite(STDERR, "\nGAGAL: $pesan\n");
    exit(1);
}

function angka(int $n): string { return number_format($n, 0, ',', '.'); }

function ukuran(string $berkas): string
{
    $b = (int) filesize($berkas);
    return $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
}

/** Folder tujuan: sejajar public_html, bukan di dalamnya. */
function folder_cadangan(string $root, ?string $minta): string
{
    $web    = strpos($root . '/', '/public_html/');
    $folder = $minta ?? ($web !== false ? substr($root, 0, $web) : dirname($root)) . '/cadangan-clara';
    if (!is_dir($folder) && !@mkdir($folder, 0700, true)) gagal("folder $folder tidak bisa dibuat.");
    $nyata = (string) realpath($folder);
    // Isinya data client. Di dalam folder web, siapa pun yang menebak namanya bisa mengunduhnya.
    if (str_contains($nyata . '/', '/public_html/') || str_starts_with($nyata . '/', $root . '/')) {
        gagal("folder $nyata ada di dalam folder web. Pilih folder lain dengan --ke=");
    }
    if (!is_writable($nyata)) gagal("folder $nyata tidak bisa ditulisi.");
    return $nyata;
}

/** Menulis satu cadangan lalu memeriksanya. Kembali: [berkas, tabel, baris]. */
function cadangkan(PDO $pdo, string $folder, string $db, string $akhiran = ''): array
{
    $berkas    = $folder . '/clara_' . date('Y-m-d_His') . $akhiran . '.sql.gz';
    $sementara = $berkas . '.belum-selesai';
    umask(0077);
    $gz = @gzopen($sementara, 'wb6') ?: gagal("berkas $sementara tidak bisa dibuat.");
    $tulis = function (string $isi) use ($gz, $sementara): void {
        if (gzwrite($gz, $isi) !== strlen($isi)) { gzclose($gz); @unlink($sementara); gagal('berkas tidak bisa ditulis sampai habis. Ruang penyimpanannya mungkin penuh.'); }
    };

    // Satu potret untuk semua tabel, jadi data yang masuk di tengah jalan tidak
    // membuat tabel yang satu lebih baru daripada tabel yang lain.
    $pdo->exec("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO', time_zone='+00:00'");
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

    $tabel = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    if (!$tabel) gagal('database-nya tidak berisi tabel.');

    $tulis("-- Cadangan database CLARA ($db), " . date('Y-m-d H:i:s') . "\n"
         . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET TIME_ZONE='+00:00';\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");

    // Namanya berganti di PHP 8.4, dan yang lama memunculkan peringatan di PHP baru.
    $tampung = class_exists('Pdo\Mysql') ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    $jumlah = 0;
    foreach ($tabel as $t) {
        $nama  = '`' . str_replace('`', '``', $t) . '`';
        $kolom = $pdo->query("SHOW FULL COLUMNS FROM $nama")->fetchAll(PDO::FETCH_ASSOC);
        $pilih = $daftar = $biner = [];
        foreach ($kolom as $k) {
            if (stripos((string) $k['Extra'], 'GENERATED') !== false) continue;   // dihitung sendiri oleh database
            $c = '`' . str_replace('`', '``', $k['Field']) . '`';
            $b = (bool) preg_match('/^(binary|varbinary|bit|(tiny|medium|long)?blob|geometry|point|polygon)/i', (string) $k['Type']);
            $daftar[] = $c; $biner[] = $b; $pilih[] = $b ? "HEX($c)" : $c;
        }
        $buat = $pdo->query("SHOW CREATE TABLE $nama")->fetch(PDO::FETCH_NUM)[1];
        $ada  = (int) $pdo->query("SELECT COUNT(*) FROM $nama")->fetchColumn();
        $tulis("\nDROP TABLE IF EXISTS $nama;\n$buat;\n");

        // Dibaca baris demi baris, supaya tabel besar tidak memenuhi memori.
        $pdo->setAttribute($tampung, false);
        $st = $pdo->query('SELECT ' . implode(',', $pilih) . " FROM $nama");
        $n = 0; $panjang = 0;
        while ($r = $st->fetch(PDO::FETCH_NUM)) {
            foreach ($r as $i => $v) {
                $r[$i] = $v === null ? 'NULL' : ($biner[$i] ? ($v === '' ? "''" : '0x' . $v) : (is_int($v) ? (string) $v : $pdo->quote((string) $v)));
            }
            $baris = '(' . implode(',', $r) . ')';
            if ($panjang === 0 || $panjang + strlen($baris) > 700000) {
                $tulis(($panjang ? ";\n" : '') . "INSERT INTO $nama (" . implode(',', $daftar) . ") VALUES\n" . $baris);
                $panjang = strlen($baris);
            } else {
                $tulis(",\n" . $baris);
                $panjang += strlen($baris);
            }
            $n++;
        }
        $st->closeCursor();
        $pdo->setAttribute($tampung, true);
        if ($panjang) $tulis(";\n");
        if ($n !== $ada) { gzclose($gz); @unlink($sementara); gagal("tabel $t terbaca $n dari $ada baris."); }
        $jumlah += $n;
    }
    $pdo->exec('COMMIT');
    $tulis("\nSET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n" . TANDA_SELESAI . count($tabel) . ' tabel ' . $jumlah . " baris\n");
    if (!gzclose($gz)) { @unlink($sementara); gagal('berkas tidak tertutup dengan benar. Ruang penyimpanannya mungkin penuh.'); }

    [$t2, $b2, $utuh] = baca_ulang($sementara);
    if (!$utuh || $t2 !== count($tabel) || $b2 !== $jumlah) { @unlink($sementara); gagal("hasil baca ulang tidak cocok ($t2 tabel, $b2 baris)."); }
    if (!rename($sementara, $berkas)) gagal('berkas tidak bisa diberi nama akhir.');

    // Yang tidak ikut harus disebut, bukan didiamkan.
    $lain = (int) $pdo->query("SELECT (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()) + (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()) + (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE())")->fetchColumn();
    if ($lain) echo "PERHATIAN: ada $lain view, trigger, atau prosedur di database ini yang TIDAK ikut tercadang.\n";
    return [$berkas, count($tabel), $jumlah];
}

/** Membaca berkas sampai habis. Kembali: [jumlah tabel, jumlah baris, tanda selesainya ada]. */
function baca_ulang(string $berkas): array
{
    $gz = @gzopen($berkas, 'rb') ?: gagal("berkas $berkas tidak bisa dibuka.");
    $tabel = $baris = 0; $akhir = '';
    while (($s = gzgets($gz)) !== false) {
        if ($s[0] === '(') $baris++;
        elseif (str_starts_with($s, 'CREATE TABLE ')) $tabel++;
        if (trim($s) !== '') $akhir = $s;
    }
    gzclose($gz);
    return [$tabel, $baris, $akhir === TANDA_SELESAI . "$tabel tabel $baris baris\n"];
}

/** Menjalankan isi berkas, satu perintah tiap kali. */
function pulihkan(PDO $pdo, string $berkas): int
{
    $gz = gzopen($berkas, 'rb'); $sql = ''; $n = 0;
    while (($s = gzgets($gz)) !== false) {
        if ($sql === '' && (trim($s) === '' || str_starts_with($s, '--'))) continue;
        $sql .= $s;
        // Baris baru di dalam data selalu tertulis \n, jadi titik koma di ujung
        // baris hanya ada di akhir perintah.
        if (str_ends_with($s, ";\n")) { $pdo->exec($sql); $sql = ''; $n++; }
    }
    gzclose($gz);
    return $n;
}

$arg = getopt('', ['ke:', 'pulihkan:']);
$cfg = require $root . '/app/config.php';
$db  = (string) $cfg['db_database'];
try {
    $pdo = Database::connect();
    echo "================================================================\n";

    if (isset($arg['pulihkan'])) {
        $asal = (string) $arg['pulihkan'];
        if (!is_file($asal)) gagal("berkas $asal tidak ada.");
        [$t, $b, $utuh] = baca_ulang($asal);
        if (!$utuh) gagal('berkas ini tidak utuh, jadi tidak dipakai. Database tidak diubah.');
        echo "MENGEMBALIKAN DATABASE $db\n================================================================\n"
           . "Dari berkas : $asal\nIsinya      : " . angka($t) . ' tabel, ' . angka($b) . " baris\n\n"
           . "Semua perubahan di CLARA SETELAH cadangan itu dibuat akan hilang.\n"
           . "Keadaan sekarang dicadangkan dulu sebelum diganti.\n\nKetik PULIHKAN lalu Enter untuk melanjutkan: ";
        if (trim((string) fgets(STDIN)) !== 'PULIHKAN') { echo "\nDibatalkan. Database tidak diubah.\n"; exit(0); }
        [$jaga] = cadangkan($pdo, folder_cadangan($root, $arg['ke'] ?? null), $db, '_sebelum-dipulihkan');
        echo "\nKeadaan sebelumnya : $jaga\n";
        pulihkan($pdo, $asal);
        echo "SELESAI. Isi database sudah kembali seperti di cadangan itu.\n";
        exit(0);
    }

    echo "MENCADANGKAN DATABASE $db\n================================================================\n";
    [$berkas, $t, $b] = cadangkan($pdo, folder_cadangan($root, $arg['ke'] ?? null), $db);
    echo "BERHASIL\n"
       . "Berkas    : $berkas\n"
       . 'Ukuran    : ' . ukuran($berkas) . "\n"
       . 'Isi       : ' . angka($t) . ' tabel, ' . angka($b) . " baris\n"
       . "Diperiksa : dibaca ulang sampai habis, jumlah barisnya cocok\n\n"
       . "Data di CLARA tidak diubah. Berkas unggahan (KTP, bukti bayar) tidak ikut di sini.\n"
       . "Berkas ini berisi data client, jadi jangan dikirim lewat chat.\n\n"
       . "Kalau suatu saat perlu dikembalikan:\n  php scripts/cadangkan_db.php --pulihkan=$berkas\n";
} catch (Throwable $e) {
    gagal($e->getMessage());
}
