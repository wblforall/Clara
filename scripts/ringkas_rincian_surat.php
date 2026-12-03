<?php
/**
 * Menyalakan "sembunyikan baris yang tidak disepakati" pada SATU surat.
 *
 * Dipakai untuk surat yang rincian pembayarannya memuat baris yang tidak pernah
 * ada di kesepakatan. Contoh yang melahirkan skrip ini — SKP Pameran
 * PT. MDS Retailing (Matahari), sewa BORONGAN Rp 200.000.000 untuk 35 hari:
 *
 *     b. Biaya Sewa / Bulan                  Rp 177.142.857   <- diturunkan sendiri
 *     c. Total Biaya Sewa (prorate 35 hari)                   <- borongan tidak diprorata
 *     B. Jaminan Area (Security Deposit)              Rp 0    <- tidak ada depositnya
 *     C. Grand Total Biaya Area              Rp 222.000.000   <- sama dengan baris (e)
 *
 * HANYA dokumen yang disebut di --doc yang disentuh. Tidak ada surat lain yang
 * ikut berubah, dan tidak ada satu nominal pun yang diubah — yang berubah hanya
 * baris mana yang tercetak. Kebalikannya: --matikan.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang diubah.
 *
 * Pakai:
 *   php scripts/ringkas_rincian_surat.php --doc=560
 *   php scripts/ringkas_rincian_surat.php --doc=560 --terapkan
 *   php scripts/ringkas_rincian_surat.php --doc=560 --matikan --terapkan
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg      = getopt('', ['doc:', 'matikan', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$nilai    = array_key_exists('matikan', $arg) ? 0 : 1;
$docId    = (int) ($arg['doc'] ?? 0);

if ($docId <= 0) {
    fwrite(STDERR, "Sebutkan dokumennya: --doc=560\n");
    exit(2);
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/* Kolomnya dibuat di sini juga kalau migrasi 116 belum sempat dijalankan,
   supaya satu perintah ini cukup. */
$adaKolom = $pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE 'rincian_ringkas'")->fetchColumn();
if (!$adaKolom) {
    if (!$terapkan) {
        echo "Kolom rincian_ringkas belum ada — akan ditambahkan (migrasi 116).\n";
    } else {
        $pdo->exec("ALTER TABLE `skp_documents`
                    ADD COLUMN `rincian_ringkas` TINYINT(1) NOT NULL DEFAULT 0 AFTER `dp_periode`");
        echo "Kolom rincian_ringkas ditambahkan.\n";
        $adaKolom = true;
    }
}

$st = $pdo->prepare('SELECT id, skp_no, doc_type, status, snapshot_json'
                  . ($adaKolom ? ', rincian_ringkas' : '')
                  . ' FROM skp_documents WHERE id = ? LIMIT 1');
$st->execute([$docId]);
$dok = $st->fetch();

if (!$dok) {
    fwrite(STDERR, "Dokumen $docId tidak ditemukan.\n");
    exit(1);
}

$nomor = ($dok['skp_no'] ?? '') ?: '(belum bernomor)';
echo "Dokumen $docId — $nomor — status {$dok['status']}\n";
echo "  sekarang : " . (!empty($dok['rincian_ringkas']) ? 'ringkas (menyala)' : 'apa adanya (mati)') . "\n";
echo "  menjadi  : " . ($nilai ? 'ringkas (menyala)' : 'apa adanya (mati)') . "\n";

/* Surat yang sudah disetujui dicetak dari salinan bekunya, jadi centangnya
   harus ikut ditulis ke sana — kalau tidak, kolomnya berubah tapi suratnya
   tetap sama. */
$snap    = json_decode((string) ($dok['snapshot_json'] ?? ''), true);
$adaSnap = is_array($snap) && $snap;
if ($adaSnap) echo "  salinan beku surat ikut disesuaikan\n";

if (in_array((string) $dok['status'], ['signed'], true)) {
    echo "\n  PERHATIAN: surat ini SUDAH DITANDATANGANI client. Bentuk cetaknya\n"
       . "  akan berubah (baris berkurang), walau tidak ada nominal yang berubah.\n";
}

if (!$terapkan) {
    echo "\nBelum ada yang diubah; ulangi dengan --terapkan.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    if ($adaSnap) {
        $snap['rincian_ringkas'] = $nilai;
        $pdo->prepare('UPDATE skp_documents SET rincian_ringkas = ?, snapshot_json = ? WHERE id = ?')
            ->execute([$nilai, json_encode($snap, JSON_UNESCAPED_UNICODE), $docId]);
    } else {
        $pdo->prepare('UPDATE skp_documents SET rincian_ringkas = ? WHERE id = ?')
            ->execute([$nilai, $docId]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'GAGAL: ' . $e->getMessage() . "\n");
    exit(1);
}

// Dibaca ulang dari basis data, bukan dari apa yang baru saja dikirim.
$ulang = $pdo->prepare('SELECT rincian_ringkas, snapshot_json FROM skp_documents WHERE id = ?');
$ulang->execute([$docId]);
$cek  = $ulang->fetch();
$snapCek = json_decode((string) ($cek['snapshot_json'] ?? ''), true);

echo "\nTERSIMPAN — dibaca ulang: kolom = " . (int) $cek['rincian_ringkas'];
if (is_array($snapCek)) echo ", salinan beku = " . (int) ($snapCek['rincian_ringkas'] ?? 0);
echo "\nSelesai — 1 surat disesuaikan. Buka suratnya dengan Cmd+Shift+R.\n";
