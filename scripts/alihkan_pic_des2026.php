<?php
/**
 * Menerapkan empat Formulir Pengalihan PIC Client (Desember 2026).
 *
 *   1. Evan & Alfa   — Pentacity, 8 Des 2026   : 12 transaksi milik Shinta
 *   2. Muslimin      — e-Walk, 28 Des 2026     :  1 transaksi milik Zulfikar
 *   3. Sita          — e-Walk, 8 Des 2026      :  5 transaksi milik Zulfikar
 *   4. Shinta        — e-Walk, 8 Des 2026      : 14 transaksi milik Zulfikar
 *   5. Shinta        — e-Walk, 8 Des 2026      :  1 transaksi milik Hanisah
 *
 * Yang berpindah hanya PEMEGANG kontraknya (transactions.pic_name) sehingga
 * PIC barunya bisa membuka & memperpanjang. Income bulan-bulan yang sudah
 * lewat TETAP atas nama PIC lama; yang berpindah hanya sejak bulan_mulai.
 *
 * Batasnya DESEMBER 2026: kontrak yang berjalan atau diperpanjang di bulan
 * itu sudah dikerjakan PIC barunya, jadi income Desember ikut berpindah.
 * November dan sebelumnya tetap milik PIC lama.
 *
 * Pengalihan yang TERLANJUR disimpan dengan batas lain dibetulkan sendiri
 * saat skrip ini dijalankan lagi — lihat bagian "Membetulkan batas bulan".
 * Lihat app/pages/pic_pengalihan.php dan migrasi 120.
 *
 * Pakai:
 *   php scripts/alihkan_pic_des2026.php                  # hanya memeriksa
 *   php scripts/alihkan_pic_des2026.php --terapkan       # menyimpan
 *   php scripts/alihkan_pic_des2026.php --form=1         # satu formulir saja
 *   php scripts/alihkan_pic_des2026.php --kecuali=2144,2149
 *   php scripts/alihkan_pic_des2026.php --nonaktifkan=Zulfikar --terapkan
 *
 * Idempoten: transaksi yang PIC-nya sudah sesuai formulir dilewati.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg      = getopt('', ['terapkan', 'form:', 'kecuali:', 'nonaktifkan:', 'tanpa-seri']);
$terapkan = array_key_exists('terapkan', $arg);
$hanya    = isset($arg['form']) ? (int) $arg['form'] : 0;
$pensiun  = isset($arg['nonaktifkan']) ? trim((string) $arg['nonaktifkan']) : '';
$tanpaSeri = array_key_exists('tanpa-seri', $arg);
$kecuali  = isset($arg['kecuali'])
    ? array_map('intval', array_filter(explode(',', (string) $arg['kecuali'])))
    : [];

/* property_id: 1 = e-Walk, 2 = Pentacity. */
$FORMULIR = [
    1 => [
        'judul' => 'Evan & Alfa — Pentacity', 'pid' => 2, 'lama' => 'Shinta',
        'tanggal' => '2026-12-08', 'bulan' => '2026-12',
        'baris' => [
            2144 => 'Evan', 2149 => 'Evan', 2399 => 'Evan', 2398 => 'Evan',
            2397 => 'Evan', 2147 => 'Evan', 2392 => 'Evan', 2101 => 'Evan',
            1728 => 'Alfa', 2148 => 'Alfa', 2358 => 'Alfa', 2357 => 'Alfa',
        ],
    ],
    2 => [
        'judul' => 'Muslimin — e-Walk', 'pid' => 1, 'lama' => 'Zulfikar',
        'tanggal' => '2026-12-28', 'bulan' => '2026-12',
        'baris' => [2304 => 'Muslimin'],
    ],
    3 => [
        'judul' => 'Sita — e-Walk', 'pid' => 1, 'lama' => 'Zulfikar',
        'tanggal' => '2026-12-08', 'bulan' => '2026-12',
        'baris' => [2275 => 'Sita', 2341 => 'Sita', 2277 => 'Sita', 2305 => 'Sita', 2295 => 'Sita'],
    ],
    /* #2466 Surya Gadget tertulis di formulir Shinta sebagai milik Zulfikar,
       padahal di sistem sudah berpindah ke Hanisah lebih dulu. Dipisah sebagai
       formulir tersendiri karena PIC LAMA-nya memang berbeda — kalau
       dipaksakan masuk formulir 4, skripnya menolaknya terus. */
    5 => [
        'judul' => 'Shinta — e-Walk (dari Hanisah)', 'pid' => 1, 'lama' => 'Hanisah',
        'tanggal' => '2026-12-08', 'bulan' => '2026-12',
        'baris' => [2466 => 'Shinta'],
    ],
    4 => [
        'judul' => 'Shinta — e-Walk', 'pid' => 1, 'lama' => 'Zulfikar',
        'tanggal' => '2026-12-08', 'bulan' => '2026-12',
        'baris' => [
            2272 => 'Shinta', 2273 => 'Shinta', 2311 => 'Shinta', 2268 => 'Shinta',
            2263 => 'Shinta', 2371 => 'Shinta', 2278 => 'Shinta', 2175 => 'Shinta',
            2279 => 'Shinta', 2280 => 'Shinta', 2303 => 'Shinta', 2306 => 'Shinta',
            531  => 'Shinta', 542  => 'Shinta',
        ],
    ],
];

$pdo = Database::connect();
if (!$pdo->query("SHOW TABLES LIKE 'pic_pengalihan'")->fetchColumn()) {
    fwrite(STDERR, "Tabel pic_pengalihan belum ada. Jalankan dulu: php db_migrate.php\n");
    exit(2);
}

$amb = $pdo->prepare(
    "SELECT t.id, t.property_id, t.pic_name, t.start_date, t.end_date, t.final_amount,
            COALESCE(c.brand_name, c.company_name, t.content_note) AS client,
            (SELECT COUNT(*) FROM transaction_pic_splits s WHERE s.transaction_id = t.id) AS dibagi,
            (SELECT COUNT(*) FROM pic_pengalihan p WHERE p.transaction_id = t.id) AS pernah
       FROM transactions t
       LEFT JOIN master_clients c ON c.id = t.client_id
      WHERE t.id = ? AND t.deleted_at IS NULL"
);
$ubahTrx = $pdo->prepare('UPDATE transactions SET pic_name = ? WHERE id = ?');
$ubahAlo = $pdo->prepare("UPDATE transaction_allocations SET pic_name = ?
                           WHERE transaction_id = ? AND period_key >= ?
                             AND (pic_name = ? OR pic_name IS NULL OR pic_name = '')");
$catat = $pdo->prepare('INSERT INTO pic_pengalihan
    (property_id, transaction_id, pic_lama, pic_baru, tanggal, bulan_mulai, alasan, created_by)
    VALUES (?,?,?,?,?,?,?,?)');

$rp = fn($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');

/* ── Baris SEUDARA (satu kontrak, banyak transaksi) ─────────────────────────
   Kontrak Gudang & sewa recurring disimpan SATU TRANSAKSI PER BULAN. Formulir
   kertas hanya menyebut satu nomor, sehingga pengalihan yang menurut nomor itu
   "berhasil" tetap meninggalkan bulan-bulan lain atas nama PIC lama — persis
   yang terlihat pada YOSHINOYA dan URBAN & CO.

   Jadi tiap nomor di formulir ikut membawa baris saudaranya: client dan unit
   yang sama, masih dipegang PIC lama, dan berakhir pada atau sesudah bulan
   batas. Bulan yang sudah lewat tidak disentuh — income-nya memang milik PIC
   lama, dan di struktur ini ia memang tersimpan sebagai transaksi tersendiri. */
$seri = $pdo->prepare(
    "SELECT lain.id
       FROM transactions induk
       JOIN transactions lain
         ON lain.property_id = induk.property_id
        AND lain.client_id   = induk.client_id
        AND lain.master_code = induk.master_code
        AND lain.deleted_at IS NULL
      WHERE induk.id = ? AND induk.deleted_at IS NULL
        AND lain.pic_name = ? AND lain.end_date >= ?
        AND lain.id <> induk.id"
);
$siap = []; $masalah = []; $sudah = 0; $betulkan = [];

/* Lebarkan daftar tiap formulir dengan baris saudaranya. Dilakukan sekali di
   sini supaya pemeriksaan, pembetulan batas, dan penerapan memakai daftar yang
   sama persis. */
if (!$tanpaSeri) {
    foreach ($FORMULIR as $no => $f) {
        $awal = $f['bulan'] . '-01';
        $tambah = [];
        foreach ($f['baris'] as $id => $picBaru) {
            if (in_array($id, $kecuali, true)) continue;
            $seri->execute([$id, $f['lama'], $awal]);
            foreach ($seri->fetchAll(PDO::FETCH_COLUMN) ?: [] as $lain) {
                $lain = (int) $lain;
                if (!isset($f['baris'][$lain])) $tambah[$lain] = $picBaru;
            }
        }
        if ($tambah) {
            $FORMULIR[$no]['baris'] = $f['baris'] + $tambah;
            $FORMULIR[$no]['seri']  = array_keys($tambah);
        }
    }
}

/* ── Membetulkan batas bulan ────────────────────────────────────────────────
   Pengalihan yang sudah tersimpan dengan bulan_mulai lain (mis. 2027-01,
   dipakai sebelum diputuskan bahwa Desember ikut PIC baru) dibetulkan di
   sini, bukan dibiarkan. Alokasi bulan-bulan di antara kedua batas itu ikut
   dipindahkan — ke PIC baru bila batasnya dimajukan, dikembalikan ke PIC lama
   bila dimundurkan. Dijalankan berkali-kali tidak menambah apa pun: begitu
   batasnya sudah sama, tidak ada yang tersisa untuk dibetulkan. */
$cekAlih = $pdo->prepare('SELECT id, bulan_mulai FROM pic_pengalihan
                           WHERE transaction_id = ? AND pic_lama = ? AND pic_baru = ?
                        ORDER BY id DESC LIMIT 1');
foreach ($FORMULIR as $no => $f) {
    if ($hanya && $hanya !== $no) continue;
    foreach ($f['baris'] as $id => $picBaru) {
        if (in_array($id, $kecuali, true)) continue;
        $cekAlih->execute([$id, $f['lama'], $picBaru]);
        $ada = $cekAlih->fetch(PDO::FETCH_ASSOC);
        if (!$ada || (string) $ada['bulan_mulai'] === $f['bulan']) continue;
        $betulkan[] = [$id, (int) $ada['id'], (string) $ada['bulan_mulai'], $f, $picBaru];
    }
}
if ($betulkan) {
    echo "\n================================================================\n";
    echo 'BATAS BULAN YANG PERLU DIBETULKAN — ' . count($betulkan) . " pengalihan\n";
    echo "================================================================\n";
    foreach ($betulkan as [$id, , $lamaBulan, $f, $picBaru]) {
        printf("  #%-5d %s → %-9s income pindah: %s  →  %s\n",
               $id, $f['lama'], $picBaru, $lamaBulan, $f['bulan']);
    }
    if ($terapkan) {
        $ubahBatas = $pdo->prepare('UPDATE pic_pengalihan SET bulan_mulai = ? WHERE id = ?');
        $keBaru = $pdo->prepare("UPDATE transaction_allocations SET pic_name = ?
                                  WHERE transaction_id = ? AND period_key >= ? AND period_key < ?
                                    AND (pic_name = ? OR pic_name IS NULL OR pic_name = '')");
        $keLama = $pdo->prepare("UPDATE transaction_allocations SET pic_name = ?
                                  WHERE transaction_id = ? AND period_key >= ? AND period_key < ?
                                    AND pic_name = ?");
        $pdo->beginTransaction();
        try {
            foreach ($betulkan as [$id, $rowId, $lamaBulan, $f, $picBaru]) {
                if ($f['bulan'] < $lamaBulan) {
                    // Batas dimajukan: bulan di antaranya kini milik PIC baru.
                    $keBaru->execute([$picBaru, $id, $f['bulan'], $lamaBulan, $f['lama']]);
                } else {
                    // Batas dimundurkan: kembalikan ke PIC lama.
                    $keLama->execute([$f['lama'], $id, $lamaBulan, $f['bulan'], $picBaru]);
                }
                $ubahBatas->execute([$f['bulan'], $rowId]);
            }
            $pdo->commit();
            echo "\nBatasnya sudah dibetulkan — income " . count($betulkan) . " transaksi ikut dipindahkan.\n";
        } catch (Throwable $e) {
            $pdo->rollBack();
            fwrite(STDERR, "\nGAGAL membetulkan batas: " . $e->getMessage() . " — tidak ada yang disimpan.\n");
            exit(1);
        }
    }
}

foreach ($FORMULIR as $no => $f) {
    if ($hanya && $hanya !== $no) continue;
    echo "\n================================================================\n";
    echo "FORMULIR $no — {$f['judul']} · {$f['tanggal']} · income pindah sejak {$f['bulan']}\n";
    echo "PIC lama: {$f['lama']}\n";
    echo "================================================================\n";

    foreach ($f['baris'] as $id => $picBaru) {
        if (in_array($id, $kecuali, true)) {
            printf("  #%-5d DILEWATI atas permintaan (--kecuali)\n", $id);
            continue;
        }
        $amb->execute([$id]);
        $t = $amb->fetch(PDO::FETCH_ASSOC);

        if (!$t) {
            printf("  #%-5d TIDAK ADA / sudah dihapus\n", $id);
            $masalah[] = "#$id tidak ada";
            continue;
        }
        $nama = mb_substr((string) ($t['client'] ?? '-'), 0, 32);
        if ((string) $t['pic_name'] === $picBaru) {
            printf("  #%-5d %-32s sudah atas nama %s — dilewati\n", $id, $nama, $picBaru);
            $sudah++;
            continue;
        }
        if ((int) $t['property_id'] !== $f['pid']) {
            printf("  #%-5d %-32s ADA DI PROPERTI LAIN (%d, formulir menyebut %d)\n",
                   $id, $nama, (int) $t['property_id'], $f['pid']);
            $masalah[] = "#$id beda properti";
            continue;
        }
        if ((string) $t['pic_name'] !== $f['lama']) {
            printf("  #%-5d %-32s PIC-nya sekarang '%s', bukan '%s'\n",
                   $id, $nama, (string) $t['pic_name'], $f['lama']);
            $masalah[] = "#$id PIC tidak cocok ({$t['pic_name']})";
            continue;
        }
        if ((int) $t['dibagi'] > 0) {
            printf("  #%-5d %-32s INCOME DIBAGI ke beberapa PIC — tidak dialihkan\n", $id, $nama);
            $masalah[] = "#$id income dibagi";
            continue;
        }
        $tandaSeri = in_array($id, (array) ($f['seri'] ?? []), true) ? ' · seri' : '';
        printf("  #%-5d %-32s %s → %-9s %s s/d %s · %s%s%s\n", $id, $nama, $f['lama'], $picBaru,
               (string) $t['start_date'], (string) $t['end_date'], $rp($t['final_amount']),
               $tandaSeri, (int) $t['pernah'] > 0 ? ' · pernah dialihkan' : '');
        $siap[] = [$id, $f, $picBaru];
    }
}

echo "\n----------------------------------------------------------------\n";
echo 'Siap dialihkan : ' . count($siap) . " transaksi\n";
echo "Sudah sesuai   : $sudah\n";
echo 'Perlu diperiksa: ' . count($masalah) . ($masalah ? ' — ' . implode('; ', $masalah) : '') . "\n";

if (!$terapkan) {
    echo "\nBelum ada yang diubah. Jalankan lagi dengan --terapkan untuk menyimpan.\n";
    exit(0);
}
if (!$siap) { echo "\nTidak ada yang perlu diubah.\n"; exit(0); }

$pdo->beginTransaction();
try {
    foreach ($siap as [$id, $f, $picBaru]) {
        $ubahTrx->execute([$picBaru, $id]);
        $ubahAlo->execute([$picBaru, $id, $f['bulan'], $f['lama']]);
        $catat->execute([$f['pid'], $id, $f['lama'], $picBaru, $f['tanggal'], $f['bulan'],
                         'Formulir Pengalihan PIC Client ' . $f['tanggal'], 'skrip alihkan_pic_des2026']);
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "\nGAGAL: " . $e->getMessage() . " — tidak ada perubahan disimpan.\n");
    exit(1);
}

echo "\nTERSIMPAN — " . count($siap) . " transaksi dialihkan.\n";
echo "Income sebelum bulan yang tertulis tetap atas nama PIC lama.\n";
echo "Riwayatnya bisa dibuka di menu Tim Sales → Pengalihan PIC.\n";

/* Menonaktifkan PIC yang sudah keluar: namanya hilang dari pilihan PIC di
   seluruh aplikasi, tetapi barisnya TIDAK dihapus — income bulan-bulan lampau
   masih memakai namanya, dan laporan lama harus tetap bisa menyebutnya. */
if ($pensiun !== '') {
    $sisa = $pdo->prepare("SELECT COUNT(*) FROM transactions
                            WHERE deleted_at IS NULL AND pic_name = ?");
    $sisa->execute([$pensiun]);
    $n = (int) $sisa->fetchColumn();
    if ($n > 0) {
        echo "\n$pensiun MASIH memegang $n transaksi — belum dinonaktifkan.\n";
        echo "Alihkan dulu sisanya lewat menu Tim Sales → Pengalihan PIC.\n";
    } else {
        $pdo->prepare("UPDATE master_pic SET status = 'inactive' WHERE name = ?")->execute([$pensiun]);
        echo "\n$pensiun dinonaktifkan: namanya tidak muncul lagi di pilihan PIC.\n";
        echo "Barisnya tetap ada supaya income & laporan bulan lampau masih menyebut namanya.\n";
    }
}
