<?php
/**
 * Mengatur baris mana yang dicetak di Rincian Pembayaran SATU surat.
 *
 * Dua saklar, masing-masing berdiri sendiri — sengaja TIDAK jadi satu, karena
 * dua surat pertama yang memakainya butuh yang satu tanpa yang lain:
 *
 *   --sewa-bulan=sembunyi
 *       Menghapus baris "Biaya Sewa / Bulan" pada sewa BORONGAN. Angkanya
 *       diturunkan sendiri oleh sistem (nilai borongan dibagi lama sewa):
 *       Rp 11.032.274 untuk 19 hari tercetak "Rp 18.000.026 / bulan", angka
 *       yang tidak ada di kesepakatan mana pun. Keterangan "(prorate N hari)"
 *       TIDAK ikut hilang — itu dasar perhitungan yang memang ditanya client.
 *
 *   --baris-ulangan=sembunyi
 *       Menghapus "Jaminan Area Rp 0" (memang tidak ada depositnya) dan Grand
 *       Total yang nilainya sama persis dengan baris tepat di atasnya. Grand
 *       Total yang benar-benar menjumlahkan deposit atau service charge tetap
 *       dicetak.
 *
 * Nilainya: sembunyi | tampil. Saklar yang tidak disebut tidak diubah.
 * HANYA dokumen di --doc yang disentuh. Tanpa --terapkan tidak ada yang berubah.
 *
 * Pakai:
 *   php scripts/ringkas_rincian_surat.php --doc=577
 *   php scripts/ringkas_rincian_surat.php --doc=577 --sewa-bulan=sembunyi --terapkan
 *   php scripts/ringkas_rincian_surat.php --doc=577 --baris-ulangan=tampil --terapkan
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg      = getopt('', ['doc:', 'sewa-bulan:', 'baris-ulangan:', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$docId    = (int) ($arg['doc'] ?? 0);

if ($docId <= 0) {
    fwrite(STDERR, "Sebutkan dokumennya: --doc=577\n");
    exit(2);
}

/** 'sembunyi' => 1, 'tampil' => 0, tidak disebut => null (tidak diubah). */
$baca = function (?string $v, string $nama): ?int {
    if ($v === null) return null;
    $v = strtolower(trim($v));
    if (in_array($v, ['sembunyi', 'hilang', 'off', '0'], true)) return 1;
    if (in_array($v, ['tampil', 'ada', 'on', '1'], true))       return 0;
    fwrite(STDERR, "Nilai --$nama harus 'sembunyi' atau 'tampil', bukan '$v'.\n");
    exit(2);
};
$mauSewaBulan = $baca($arg['sewa-bulan']    ?? null, 'sewa-bulan');
$mauUlangan   = $baca($arg['baris-ulangan'] ?? null, 'baris-ulangan');

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/* Kolomnya dibuat di sini juga kalau migrasi 116/118 belum sempat dijalankan,
   supaya satu perintah ini cukup. */
$KOLOM = [
    'rincian_ringkas'     => "ADD COLUMN `rincian_ringkas` TINYINT(1) NOT NULL DEFAULT 0 AFTER `dp_periode`",
    'sewa_bulan_sembunyi' => "ADD COLUMN `sewa_bulan_sembunyi` TINYINT(1) NOT NULL DEFAULT 0 AFTER `rincian_ringkas`",
];
foreach ($KOLOM as $nama => $sql) {
    if ($pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE " . $pdo->quote($nama))->fetchColumn()) continue;
    if (!$terapkan) { echo "Kolom $nama belum ada — akan ditambahkan.\n"; continue; }
    $pdo->exec("ALTER TABLE `skp_documents` $sql");
    echo "Kolom $nama ditambahkan.\n";
}

$st = $pdo->prepare('SELECT id, skp_no, doc_type, status, snapshot_json,
                            rincian_ringkas, sewa_bulan_sembunyi
                       FROM skp_documents WHERE id = ? LIMIT 1');
$st->execute([$docId]);
$dok = $st->fetch();

if (!$dok) {
    fwrite(STDERR, "Dokumen $docId tidak ditemukan.\n");
    exit(1);
}

$kini = [
    'sewa_bulan_sembunyi' => (int) $dok['sewa_bulan_sembunyi'],
    'rincian_ringkas'     => (int) $dok['rincian_ringkas'],
];
$nanti = [
    'sewa_bulan_sembunyi' => $mauSewaBulan ?? $kini['sewa_bulan_sembunyi'],
    'rincian_ringkas'     => $mauUlangan   ?? $kini['rincian_ringkas'],
];
$kata = fn(int $v): string => $v ? 'sembunyi' : 'tampil';

$nomor = ($dok['skp_no'] ?? '') ?: '(belum bernomor)';
echo "Dokumen $docId — $nomor — status {$dok['status']}\n\n";
printf("  %-34s %-10s -> %s\n", 'Baris "Biaya Sewa / Bulan"',
       $kata($kini['sewa_bulan_sembunyi']), $kata($nanti['sewa_bulan_sembunyi']));
printf("  %-34s %-10s -> %s\n", 'Jaminan Rp 0 & Grand Total ulangan',
       $kata($kini['rincian_ringkas']), $kata($nanti['rincian_ringkas']));

if ($nanti === $kini) {
    echo "\nTidak ada yang berubah — sebutkan --sewa-bulan= atau --baris-ulangan=.\n";
    exit(0);
}

$snap = json_decode((string) ($dok['snapshot_json'] ?? ''), true);
$adaSnap = is_array($snap) && $snap;
if ($adaSnap) echo "\n  salinan beku surat ikut disesuaikan\n";
if ((string) $dok['status'] === 'signed') {
    echo "\n  PERHATIAN: surat ini SUDAH DITANDATANGANI client. Bentuk cetaknya\n"
       . "  akan berubah (baris bertambah/berkurang), walau tidak ada nominal yang berubah.\n";
}

if (!$terapkan) {
    echo "\nBelum ada yang diubah; ulangi dengan --terapkan.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    if ($adaSnap) {
        $snap['rincian_ringkas']     = $nanti['rincian_ringkas'];
        $snap['sewa_bulan_sembunyi'] = $nanti['sewa_bulan_sembunyi'];
        $pdo->prepare('UPDATE skp_documents SET rincian_ringkas = ?, sewa_bulan_sembunyi = ?, snapshot_json = ? WHERE id = ?')
            ->execute([$nanti['rincian_ringkas'], $nanti['sewa_bulan_sembunyi'],
                       json_encode($snap, JSON_UNESCAPED_UNICODE), $docId]);
    } else {
        $pdo->prepare('UPDATE skp_documents SET rincian_ringkas = ?, sewa_bulan_sembunyi = ? WHERE id = ?')
            ->execute([$nanti['rincian_ringkas'], $nanti['sewa_bulan_sembunyi'], $docId]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'GAGAL: ' . $e->getMessage() . "\n");
    exit(1);
}

$ulang = $pdo->prepare('SELECT rincian_ringkas, sewa_bulan_sembunyi FROM skp_documents WHERE id = ?');
$ulang->execute([$docId]);
$cek = $ulang->fetch();

echo "\nTERSIMPAN — dibaca ulang: Biaya Sewa / Bulan = " . $kata((int) $cek['sewa_bulan_sembunyi'])
   . ", baris ulangan = " . $kata((int) $cek['rincian_ringkas']) . "\n";
echo "Selesai — 1 surat disesuaikan. Buka suratnya dengan Cmd+Shift+R.\n";
