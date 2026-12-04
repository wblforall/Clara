<?php
/**
 * Menyalakan "PPN dibulatkan ke bawah" pada SATU dokumen.
 *
 * Dipakai untuk penyewa yang menghitung PPN-nya dengan membuang angka di
 * belakang koma, sehingga notanya berbeda satu rupiah dari surat CLARA.
 * Contoh yang melahirkan skrip ini — SKP Pameran Photobox Bonjour
 * (Yohanes Iman), sewa Rp 6.677.415:
 *
 *   PPN = 6.677.415 x 11/12 x 12% = 734.515,65
 *       dibulatkan terdekat -> 734.516  -> total Rp 7.411.931   (bawaan CLARA)
 *       dibulatkan ke bawah -> 734.515  -> total Rp 7.411.930   (hitungan penyewa)
 *
 * HANYA dokumen yang disebut di --doc yang disentuh. Dokumen lain tetap
 * membulatkan ke angka terdekat. Kebalikannya: --matikan.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang diubah.
 *
 * Pakai:
 *   php scripts/ppn_bulat_bawah.php --doc=563
 *   php scripts/ppn_bulat_bawah.php --doc=563 --terapkan
 *   php scripts/ppn_bulat_bawah.php --doc=563 --matikan --terapkan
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
    fwrite(STDERR, "Sebutkan dokumennya: --doc=563\n");
    exit(2);
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/* Kolomnya dibuat di sini juga kalau migrasi 117 belum sempat dijalankan,
   supaya satu perintah ini cukup. */
$adaKolom = $pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE 'ppn_bulat_bawah'")->fetchColumn();
if (!$adaKolom) {
    if (!$terapkan) {
        echo "Kolom ppn_bulat_bawah belum ada — akan ditambahkan (migrasi 117).\n";
    } else {
        $pdo->exec("ALTER TABLE `skp_documents`
                    ADD COLUMN `ppn_bulat_bawah` TINYINT(1) NOT NULL DEFAULT 0 AFTER `ppn_flag`");
        echo "Kolom ppn_bulat_bawah ditambahkan.\n";
        $adaKolom = true;
    }
}

$st = $pdo->prepare('SELECT id, skp_no, doc_type, status, total_amount, ppn_flag, snapshot_json'
                  . ($adaKolom ? ', ppn_bulat_bawah' : '')
                  . ' FROM skp_documents WHERE id = ? LIMIT 1');
$st->execute([$docId]);
$dok = $st->fetch();

if (!$dok) {
    fwrite(STDERR, "Dokumen $docId tidak ditemukan.\n");
    exit(1);
}

$rp    = fn(float $v): string => 'Rp ' . number_format($v, 0, ',', '.');
$nomor = ($dok['skp_no'] ?? '') ?: '(belum bernomor)';

echo "Dokumen $docId — $nomor — status {$dok['status']}\n";
echo "  sekarang : " . (!empty($dok['ppn_bulat_bawah']) ? 'ke bawah (menyala)' : 'terdekat (mati)') . "\n";
echo "  menjadi  : " . ($nilai ? 'ke bawah (menyala)' : 'terdekat (mati)') . "\n";

/* Perkiraan dampaknya, dihitung dari nilai yang tersimpan di dokumen. Hanya
   untuk diperiksa mata; angka yang sebenarnya tercetak dihitung ulang oleh
   suratnya sendiri, lengkap dengan listrik dan service charge. */
$total = (float) ($dok['total_amount'] ?? 0);
if ($total > 0 && !empty($dok['ppn_flag'])) {
    $kasar = $total * 11 / 12 * 0.12;
    echo "\n  Nilai tersimpan {$rp($total)}\n";
    echo "    terdekat : PPN " . $rp(round($kasar)) . "  total " . $rp($total + round($kasar)) . "\n";
    echo "    ke bawah : PPN " . $rp(floor($kasar)) . "  total " . $rp($total + floor($kasar)) . "\n";
}

/* Surat yang sudah disetujui dicetak dari salinan bekunya. Angka di salinan itu
   sudah terlanjur dibulatkan saat disetujui, jadi kolomnya saja tidak cukup —
   dikatakan terus terang daripada diam-diam tidak berubah. */
$snap = json_decode((string) ($dok['snapshot_json'] ?? ''), true);
if (is_array($snap) && $snap) {
    echo "\n  PERHATIAN: surat ini sudah punya salinan beku. Angkanya dibekukan saat\n"
       . "  disetujui, jadi cetakannya TIDAK berubah oleh perintah ini. Dokumen harus\n"
       . "  direvisi dan disetujui ulang supaya angkanya ikut.\n";
}

if (!$terapkan) {
    echo "\nBelum ada yang diubah; ulangi dengan --terapkan.\n";
    exit(0);
}

$pdo->prepare('UPDATE skp_documents SET ppn_bulat_bawah = ? WHERE id = ?')->execute([$nilai, $docId]);

$ulang = $pdo->prepare('SELECT ppn_bulat_bawah FROM skp_documents WHERE id = ?');
$ulang->execute([$docId]);

echo "\nTERSIMPAN — dibaca ulang: kolom = " . (int) $ulang->fetchColumn() . "\n";
echo "Selesai — 1 dokumen disesuaikan. Buka suratnya dengan Cmd+Shift+R.\n";
