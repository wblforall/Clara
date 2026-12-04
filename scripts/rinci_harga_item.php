<?php
/**
 * Menulis harga SATUAN pada tiap titik sebuah item di Form Utilities.
 *
 * Datang dari FU/EW/2026/234 (Event Gaikindo, PT. Efata Grasia Indonesia).
 * T Banner dipasang di 5 titik selama 6 hari seharga Rp 4.050.000, dan
 * nilainya diketik sebagai SATU angka di titik pertama:
 *
 *     ■ T Banner (5 titik)
 *     - PJU 1 A (Depan Dunkin Donuts)    Rp. 4.050.000   /Titik/Hari
 *     - PJU 1 A (Depan Dunkin Donuts)        —
 *     - PJU 1 A (Depan Dunkin Donuts)        —           (dst)
 *
 * Yang terbaca penyewa: satu titik berharga 4 juta per titik per hari, empat
 * titik lainnya gratis. Padahal tarifnya Rp 135.000 /titik/hari
 * (135.000 x 5 titik x 6 hari = 4.050.000).
 *
 * Skrip ini menulis tarif satuan itu ke SETIAP titik item tersebut, di dokumen
 * yang disebut saja. Yang berubah hanya angka pada baris item — NILAI YANG
 * DITAGIH di Rincian Biaya tidak disentuh sama sekali, karena jumlahnya memang
 * berdiri sendiri di sana.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang diubah.
 *
 * Pakai:
 *   php scripts/rinci_harga_item.php --doc=578 --item="T Banner" --nilai=135000
 *   php scripts/rinci_harga_item.php --doc=578 --item="T Banner" --nilai=135000 --terapkan
 *   ... --satuan="/Titik/Hari"      (bila satuannya juga mau diseragamkan)
 *   ... --bagian=utilities          (bawaan: media_promo; pilihan lain: parkir)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg      = getopt('', ['doc:', 'bagian:', 'item:', 'nilai:', 'satuan:', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$docId    = (int) ($arg['doc'] ?? 0);
$bagian   = trim((string) ($arg['bagian'] ?? 'media_promo'));
$item     = trim((string) ($arg['item'] ?? ''));
$nilai    = isset($arg['nilai']) ? (float) preg_replace('/[^0-9]/', '', (string) $arg['nilai']) : -1.0;
$satuan   = array_key_exists('satuan', $arg) ? trim((string) $arg['satuan']) : null;

if ($docId <= 0 || $item === '' || $nilai < 0) {
    fwrite(STDERR, "Pakai: --doc=578 --item=\"T Banner\" --nilai=135000 [--satuan=\"/Titik/Hari\"] [--bagian=media_promo]\n");
    exit(2);
}
if (!in_array($bagian, ['media_promo', 'utilities', 'parkir'], true)) {
    fwrite(STDERR, "Bagian harus media_promo, utilities, atau parkir.\n");
    exit(2);
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$st = $pdo->prepare('SELECT id, skp_no, doc_type, status, detail_json, snapshot_json
                       FROM skp_documents WHERE id = ? LIMIT 1');
$st->execute([$docId]);
$dok = $st->fetch();
if (!$dok) { fwrite(STDERR, "Dokumen $docId tidak ditemukan.\n"); exit(1); }

$rp    = fn($v) => 'Rp. ' . number_format((float) $v, 0, ',', '.');
$nomor = ($dok['skp_no'] ?? '') ?: '(belum bernomor)';
echo "Dokumen $docId — $nomor — status {$dok['status']}\n";
echo "  Bagian $bagian, item \"$item\" -> " . $rp($nilai)
   . ($satuan !== null ? " $satuan" : ' (satuan tidak diubah)') . "\n\n";

/** Mengubah daftar baris; mengembalikan [daftar baru, jumlah baris tersentuh]. */
$ubah = function (array $baris) use ($item, $nilai, $satuan, $rp): array {
    $n = 0;
    foreach ($baris as $i => $b) {
        if (strcasecmp(trim((string) ($b['nama'] ?? '')), $item) !== 0) continue;
        $lama = $b['biaya'] ?? '';
        $satLama = trim((string) ($b['satuan'] ?? ''));
        $baris[$i]['biaya'] = $nilai;
        if ($satuan !== null) $baris[$i]['satuan'] = $satuan;
        $lbl = trim((string) ($b['lokasi'] ?? '')) ?: ('titik ke-' . ($n + 1));
        printf("    %-34s %-16s -> %s %s\n", mb_substr($lbl, 0, 34),
               (is_numeric($lama) && (float) $lama > 0) ? $rp($lama) : '—',
               $rp($nilai), $satuan ?? $satLama);
        $n++;
    }
    return [$baris, $n];
};

$sentuh = 0;

$detail = json_decode((string) ($dok['detail_json'] ?? ''), true);
if (is_array($detail) && isset($detail[$bagian]) && is_array($detail[$bagian])) {
    echo "  isi dokumen:\n";
    [$detail[$bagian], $n] = $ubah($detail[$bagian]);
    $sentuh += $n;
    if ($n === 0) echo "    (tidak ada baris bernama \"$item\")\n";
}

/* Surat yang sudah disetujui dicetak dari salinan bekunya — harus ikut diubah,
   kalau tidak kolomnya berubah tapi suratnya tetap sama. */
$snap = json_decode((string) ($dok['snapshot_json'] ?? ''), true);
$adaSnap = is_array($snap) && isset($snap['detail'][$bagian]) && is_array($snap['detail'][$bagian]);
if ($adaSnap) {
    echo "  salinan beku surat:\n";
    [$snap['detail'][$bagian], $n] = $ubah($snap['detail'][$bagian]);
    $sentuh += $n;
    if ($n === 0) echo "    (tidak ada baris bernama \"$item\")\n";
}

if ($sentuh === 0) {
    echo "\nTidak ada yang cocok — periksa ejaan --item.\n";
    exit(1);
}

echo "\n  Nilai yang ditagih di Rincian Biaya TIDAK disentuh.\n";

if (!$terapkan) {
    echo "\nBelum ada yang diubah; ulangi dengan --terapkan.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $sql = 'UPDATE skp_documents SET detail_json = ?' . ($adaSnap ? ', snapshot_json = ?' : '') . ' WHERE id = ?';
    $par = [json_encode($detail, JSON_UNESCAPED_UNICODE)];
    if ($adaSnap) $par[] = json_encode($snap, JSON_UNESCAPED_UNICODE);
    $par[] = $docId;
    $pdo->prepare($sql)->execute($par);
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'GAGAL: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "\nTERSIMPAN — $sentuh baris disesuaikan. Buka suratnya dengan Cmd+Shift+R.\n";
