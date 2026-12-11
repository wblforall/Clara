<?php
/**
 * Membetulkan NILAI dokumen paket yang lahir dari perpanjangan rombongan.
 *
 * Masalahnya: dokumen semacam ini bersumber pada SATU transaksi, sedangkan
 * suratnya memuat beberapa lokasi. Tabel "Komponen Paket" menjumlahkan semua
 * lokasi, tetapi Rincian Pembayaran hanya memuat nilai transaksi sumbernya —
 * dua angka berbeda di satu surat, dan yang ditagih justru yang kecil.
 *
 * Contoh yang melahirkan skrip ini — SKP/EW/2026/253, PT. Efata Grasia
 * Indonesia, 4 titik GF ISLAND:
 *   Komponen Paket      Rp 66.080.000  (4 x Rp 16.520.000)
 *   Total Biaya Sewa    Rp 16.520.000  <- salah
 *   Grand Total         Rp 16.520.000  <- salah
 *
 * Sejak perbaikan di app/pages/skp.php, dokumen yang terbit SESUDAH ini sudah
 * membeku dengan nilai paket yang benar. Skrip ini hanya untuk surat yang
 * TERLANJUR terbit: salinan bekunya (snapshot_json) dihitung ulang, lengkap
 * dengan PPN, service charge, deposit, dan Grand Total-nya.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang diubah.
 *
 * Pakai:
 *   php scripts/betulkan_nilai_paket.php                 # periksa semua
 *   php scripts/betulkan_nilai_paket.php --doc=566       # periksa satu
 *   php scripts/betulkan_nilai_paket.php --doc=566 --terapkan
 *   php scripts/betulkan_nilai_paket.php --terapkan      # betulkan semua
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';
require_once $root . '/app/pages/skp.php';

$arg      = getopt('', ['doc:', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$docId    = (int) ($arg['doc'] ?? 0);

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$rp = fn(float $v): string => 'Rp ' . number_format($v, 0, ',', '.');

/* Hanya surat yang SUDAH terbit yang punya salinan beku; dokumen yang masih
   draft/submitted dibekukan nanti saat disetujui, dan sudah memakai kode yang
   diperbaiki. Dokumen tanpa penawaran saja — yang lahir dari penawaran sudah
   bernilai paket sejak awal. */
$sql = "SELECT id, skp_no, doc_type, status, property_id, transaction_id,
               total_amount, deposit_amount, deposit_paid, ppn_flag, ppn_bulat_bawah,
               sc_flag, sc_monthly, diskon_aktif, tarif_publish, snapshot_json
          FROM skp_documents
         WHERE status IN ('approved','signed')
           AND doc_type = 'skp'
           AND snapshot_json IS NOT NULL AND snapshot_json <> ''
           AND (offer_id IS NULL OR offer_id = 0)
           AND transaction_id IS NOT NULL AND transaction_id > 0
           AND deleted_at IS NULL";
if ($docId > 0) $sql .= ' AND id = ' . $docId;
$sql .= ' ORDER BY id';

$dokumen = $pdo->query($sql)->fetchAll();
if (!$dokumen) {
    echo $docId > 0
        ? "Dokumen $docId tidak ada, belum terbit, atau lahir dari Surat Penawaran — tidak ada yang diperiksa.\n"
        : "Tidak ada dokumen terbit yang bersumber langsung pada transaksi.\n";
    exit(0);
}

$perlu = 0;
$ubah  = 0;

foreach ($dokumen as $dok) {
    $id  = (int) $dok['id'];
    $pid = (int) $dok['property_id'];

    $jumlahPaket = _skp_nilai_rombongan($pdo, (int) $dok['transaction_id'], $pid);
    if ($jumlahPaket <= 0) continue;   // transaksinya memang berdiri sendiri

    $snap = json_decode((string) $dok['snapshot_json'], true);
    if (!is_array($snap) || !isset($snap['amounts']) || !is_array($snap['amounts'])) continue;

    $a       = $snap['amounts'];
    $listrik = (float) ($a['listrik'] ?? 0);
    $sewaLama = (float) ($a['sewa'] ?? 0);

    /* Selisih satu rupiah pun tidak dikejar: yang dicari adalah surat yang
       menagih satu lokasi dari beberapa lokasi. */
    if (abs($sewaLama - $jumlahPaket) < 1.0) continue;

    $perlu++;
    $nomor = ($dok['skp_no'] ?? '') ?: '(belum bernomor)';
    echo "\nDokumen $id — $nomor — status {$dok['status']}\n";
    echo "  nilai paket seharusnya : " . $rp($jumlahPaket) . "\n";
    echo "  tersimpan di surat     : " . $rp($sewaLama) . "\n";

    /* Dihitung ulang dengan fungsi yang sama dengan yang dipakai surat, supaya
       PPN, service charge, deposit, dan Grand Total-nya konsisten. Tarif,
       pengali, dan jumlah bulannya diambil dari salinan beku itu sendiri agar
       baris-baris lain di surat tidak ikut berubah. */
    $baru = _skp_amounts(
        $jumlahPaket + $listrik,
        (float) ($a['rate_m_day'] ?? 0),
        (float) ($a['deposit'] ?? 0),
        $listrik,
        !empty($a['deposit_paid']),
        !empty($a['kena_ppn']),
        (float) ($a['sc_bulanan'] ?? 0),
        (int) ($a['sc_bulan'] ?? 1),
        (float) ($a['tarif_publish'] ?? 0),
        !empty($a['publish_on']),
        0.0,
        !empty($dok['ppn_bulat_bawah'])
    );

    echo "  Total Biaya Sewa       : " . $rp((float) ($a['total'] ?? 0))
       . "  ->  " . $rp((float) $baru['total']) . "\n";
    if (!empty($a['kena_ppn'])) {
        echo "  Setelah PPN            : " . $rp((float) ($a['after_ppn'] ?? 0))
           . "  ->  " . $rp((float) $baru['after_ppn']) . "\n";
    }
    echo "  Grand Total            : " . $rp((float) ($a['grand_total'] ?? 0))
       . "  ->  " . $rp((float) $baru['grand_total']) . "\n";

    if (!$terapkan) continue;

    $snap['amounts'] = $baru;
    /* Baris "Biaya Sewa / Bulan" diturunkan dari tarif SATU lokasi, jadi ikut
       salah di surat yang sama. Diturunkan ulang dari nilai paketnya; dokumen
       terbit sebelum kunci ini ada tidak mencetak barisnya dan tidak disentuh. */
    if (array_key_exists('sewa_per_bulan', $snap)) {
        $perBulanLama = (float) $snap['sewa_per_bulan'];
        $snap['sewa_per_bulan'] = clara_sewa_sebulan(
            (string) ($snap['pricing_type'] ?? ''),
            0.0,
            (float) ($snap['area'] ?? 0),
            (float) $baru['sewa'],
            (string) ($snap['start_date'] ?? ''),
            (string) ($snap['end_date'] ?? '')
        );
        echo "  Biaya Sewa / Bulan     : " . $rp($perBulanLama)
           . "  ->  " . $rp((float) $snap['sewa_per_bulan']) . "\n";
    }
    $pdo->prepare('UPDATE skp_documents SET snapshot_json = ?, total_amount = ? WHERE id = ?')
        ->execute([json_encode($snap, JSON_UNESCAPED_UNICODE), $jumlahPaket, $id]);

    /* Dibaca ulang dari database — bukan dari variabel di memori — supaya yang
       dilaporkan benar-benar yang tersimpan. */
    $ul = $pdo->prepare('SELECT snapshot_json FROM skp_documents WHERE id = ?');
    $ul->execute([$id]);
    $cek = json_decode((string) $ul->fetchColumn(), true);
    echo "  TERSIMPAN — dibaca ulang: Grand Total "
       . $rp((float) ($cek['amounts']['grand_total'] ?? 0)) . "\n";
    $ubah++;
}

echo "\nDiperiksa " . count($dokumen) . " dokumen terbit; $perlu perlu dibetulkan.\n";
if (!$terapkan) {
    echo $perlu > 0 ? "Belum ada yang diubah; ulangi dengan --terapkan.\n" : "Tidak ada yang perlu diubah.\n";
} else {
    echo "$ubah dokumen dibetulkan. Buka suratnya lagi dengan Cmd+Shift+R.\n";
}
