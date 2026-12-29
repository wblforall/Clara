<?php
/**
 * Memastikan income Desember 2026 sudah ikut PIC barunya.
 *
 * Tiap pengalihan menyebut bulan_mulai — batas sejak kapan income berpindah.
 * Skrip ini membandingkan batas itu dengan ISI tabel alokasi, baris demi
 * baris, lalu menyebut yang belum sesuai. Dibutuhkan karena alokasi bisa
 * tertinggal di luar jalur pengalihan: dokumennya ditandatangani ulang,
 * nominal bulanannya diubah, atau transaksinya diperpanjang setelah PIC-nya
 * berpindah — semuanya menulis ulang baris alokasi.
 *
 * Pakai:
 *   php scripts/periksa_income_desember.php              # hanya memeriksa
 *   php scripts/periksa_income_desember.php --perbaiki   # membetulkan
 *   php scripts/periksa_income_desember.php --bulan=2026-12
 *
 * Tanpa --bulan, seluruh bulan sejak batas tiap pengalihan diperiksa.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg      = getopt('', ['perbaiki', 'bulan:']);
$perbaiki = array_key_exists('perbaiki', $arg);
$bulan    = isset($arg['bulan']) ? trim((string) $arg['bulan']) : '';
if ($bulan !== '' && !preg_match('/^\d{4}-\d{2}$/', $bulan)) {
    fwrite(STDERR, "Format --bulan harus YYYY-MM, mis. --bulan=2026-12\n");
    exit(2);
}

$pdo = Database::connect();
if (!$pdo->query("SHOW TABLES LIKE 'pic_pengalihan'")->fetchColumn()) {
    fwrite(STDERR, "Tabel pic_pengalihan belum ada. Jalankan dulu: php db_migrate.php\n");
    exit(2);
}

$alih = $pdo->query('SELECT * FROM pic_pengalihan ORDER BY transaction_id, bulan_mulai, id')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
if (!$alih) { echo "Belum ada pengalihan PIC yang tercatat.\n"; exit(0); }

echo "================================================================\n";
echo 'PEMERIKSAAN INCOME SETELAH PENGALIHAN PIC — ' . count($alih) . " pengalihan\n";
if ($bulan !== '') echo "Dibatasi pada bulan $bulan\n";
echo "================================================================\n";

$baca = $pdo->prepare('SELECT period_key, pic_name, amount FROM transaction_allocations
                        WHERE transaction_id = ? AND period_key >= ?
                     ORDER BY period_key');
$nama = $pdo->prepare("SELECT COALESCE(c.brand_name, c.company_name, t.content_note)
                         FROM transactions t LEFT JOIN master_clients c ON c.id = t.client_id
                        WHERE t.id = ?");

$salah = []; $benar = 0; $kosong = 0;
foreach ($alih as $p) {
    $trx   = (int) $p['transaction_id'];
    $dari  = $bulan !== '' ? max($bulan, (string) $p['bulan_mulai']) : (string) $p['bulan_mulai'];
    $baca->execute([$trx, $dari]);
    $baris = $baca->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (!$baris) { $kosong++; continue; }

    foreach ($baris as $b) {
        if ($bulan !== '' && (string) $b['period_key'] !== $bulan) continue;
        if ((string) $b['pic_name'] === (string) $p['pic_baru']) { $benar++; continue; }
        $salah[] = [
            'trx' => $trx, 'bulan' => (string) $b['period_key'],
            'ada' => (string) ($b['pic_name'] ?? ''), 'harus' => (string) $p['pic_baru'],
            'lama' => (string) $p['pic_lama'], 'nilai' => (float) $b['amount'],
        ];
    }
}

$rp = fn($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
if ($salah) {
    echo "\nBELUM SESUAI — " . count($salah) . " baris income:\n";
    foreach ($salah as $s) {
        $nama->execute([$s['trx']]);
        printf("  #%-5d %-28s %s : tercatat '%s', seharusnya '%s' · %s\n",
               $s['trx'], mb_substr((string) ($nama->fetchColumn() ?: '-'), 0, 28),
               $s['bulan'], $s['ada'] !== '' ? $s['ada'] : '(kosong)', $s['harus'], $rp($s['nilai']));
    }
} else {
    echo "\nSemua baris income sejak batas pengalihan sudah atas nama PIC barunya.\n";
}
echo "\n----------------------------------------------------------------\n";
echo "Sudah sesuai   : $benar baris\n";
echo 'Belum sesuai   : ' . count($salah) . " baris\n";
echo "Tanpa alokasi  : $kosong pengalihan (dokumennya belum ditandatangani)\n";

if (!$salah) exit(0);
if (!$perbaiki) {
    echo "\nBelum ada yang diubah. Jalankan lagi dengan --perbaiki untuk membetulkan.\n";
    exit(0);
}

/* Yang dibetulkan HANYA baris yang masih atas nama PIC lama atau kosong.
   Nama lain berarti income itu sengaja dipindahkan ke orang ketiga — mis.
   lewat pembagian income per PIC — dan tidak boleh ditimpa diam-diam. */
$ubah = $pdo->prepare("UPDATE transaction_allocations SET pic_name = ?
                        WHERE transaction_id = ? AND period_key = ?
                          AND (pic_name = ? OR pic_name IS NULL OR pic_name = '')");
$n = 0; $lewat = [];
$pdo->beginTransaction();
try {
    foreach ($salah as $s) {
        if ($s['ada'] !== '' && $s['ada'] !== $s['lama']) {
            $lewat[] = "#{$s['trx']} {$s['bulan']} atas nama {$s['ada']}";
            continue;
        }
        $ubah->execute([$s['harus'], $s['trx'], $s['bulan'], $s['lama']]);
        $n += $ubah->rowCount();
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "\nGAGAL: " . $e->getMessage() . " — tidak ada perubahan disimpan.\n");
    exit(1);
}

echo "\nDIBETULKAN — $n baris income dipindahkan ke PIC barunya.\n";
if ($lewat) {
    echo 'Dilewati (atas nama orang lain, bukan PIC lama): ' . implode('; ', $lewat) . "\n";
}
