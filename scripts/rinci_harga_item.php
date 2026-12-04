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

if ($docId <= 0) {
    fwrite(STDERR, "Pakai: --doc=578 --item=\"T Banner\" --nilai=135000 [--satuan=\"/Titik/Hari\"] [--bagian=media_promo]\n");
    fwrite(STDERR, "Tanpa --item, isi dokumennya ditampilkan lebih dulu.\n");
    exit(2);
}
/* --item atau --nilai yang belum disebut bukan kesalahan: dokumennya ditampilkan
   apa adanya dulu. Nama item di layar tidak selalu sama persis dengan yang
   tersimpan ("T Banner" vs "T-Banner"), dan menebaknya dari surat PDF
   membuang waktu yang tidak perlu. */
$lihatSaja = ($item === '' || $nilai < 0);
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
echo $lihatSaja
    ? "  (hanya melihat isi dokumen)\n\n"
    : "  Bagian $bagian, item \"$item\" -> " . $rp($nilai)
      . ($satuan !== null ? " $satuan" : ' (satuan tidak diubah)') . "\n\n";

/** Mengubah daftar baris; mengembalikan [daftar baru, jumlah baris tersentuh]. */
/* "T Banner", "T-Banner", "t banner" — satu barang yang sama. Dicocokkan
   setelah spasi, tanda hubung, dan titik dibuang, supaya ejaan di layar tidak
   perlu ditebak huruf per huruf. */
$kunci = fn(string $v): string => strtolower(preg_replace('/[^a-z0-9]+/i', '', $v));

$ubah = function (array $baris) use ($item, $nilai, $satuan, $rp, $kunci): array {
    $n = 0;
    foreach ($baris as $i => $b) {
        if ($kunci(trim((string) ($b['nama'] ?? ''))) !== $kunci($item)) continue;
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

/* Daftar isi bagian itu, dikelompokkan per nama item — ini yang dibaca orang
   untuk tahu nama persisnya dan berapa titik yang terisi. */
$daftar = function (array $baris) use ($rp): void {
    $blok = [];
    foreach ($baris as $b) {
        $nama = trim((string) ($b['nama'] ?? ''));
        if ($nama === '') continue;
        $blok[$nama][] = $b;
    }
    if (!$blok) { echo "    (bagian ini kosong)\n"; return; }
    foreach ($blok as $nama => $rows) {
        $isi = [];
        foreach ($rows as $b) {
            $isi[] = (is_numeric($b['biaya'] ?? '') && (float) $b['biaya'] > 0)
                ? $rp($b['biaya']) . ' ' . trim((string) ($b['satuan'] ?? '')) : '—';
        }
        printf("    %-20s %d titik : %s\n", mb_substr($nama, 0, 20), count($rows), implode('  |  ', $isi));
    }
};

$sentuh = 0;

$detail   = json_decode((string) ($dok['detail_json'] ?? ''), true);
$snapAwal = json_decode((string) ($dok['snapshot_json'] ?? ''), true);
if ($lihatSaja) {
    foreach (['utilities', 'media_promo', 'parkir'] as $bg) {
        $isiDoc  = is_array($detail) && is_array($detail[$bg] ?? null) ? $detail[$bg] : null;
        $isiSnap = is_array($snapAwal['detail'][$bg] ?? null) ? $snapAwal['detail'][$bg] : null;
        $isi = $isiSnap ?? $isiDoc;
        if ($isi === null) continue;
        echo "  $bg:\n";
        $daftar($isi);
    }
    echo "\nSebutkan --item dan --nilai untuk mengubahnya, mis.\n"
       . "  php scripts/rinci_harga_item.php --doc=$docId --item=\"T Banner\" --nilai=135000 --satuan=\"/Titik/Hari\"\n";
    exit(0);
}

if (is_array($detail) && isset($detail[$bagian]) && is_array($detail[$bagian])) {
    echo "  isi dokumen:\n";
    [$detail[$bagian], $n] = $ubah($detail[$bagian]);
    $sentuh += $n;
    if ($n === 0) echo "    (tidak ada baris bernama \"$item\")\n";
}

/* Surat yang sudah disetujui dicetak dari salinan bekunya — harus ikut diubah,
   kalau tidak kolomnya berubah tapi suratnya tetap sama. */
$snap = $snapAwal;
$adaSnap = is_array($snap) && isset($snap['detail'][$bagian]) && is_array($snap['detail'][$bagian]);
if ($adaSnap) {
    echo "  salinan beku surat:\n";
    [$snap['detail'][$bagian], $n] = $ubah($snap['detail'][$bagian]);
    $sentuh += $n;
    if ($n === 0) echo "    (tidak ada baris bernama \"$item\")\n";
}

if ($sentuh === 0) {
    echo "\nTidak ada baris bernama \"$item\" di bagian $bagian.\n"
       . "Jalankan tanpa --item untuk melihat nama yang benar-benar tersimpan.\n";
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
