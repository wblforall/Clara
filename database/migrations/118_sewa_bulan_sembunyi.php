<?php
/**
 * Memisahkan dua hal yang sempat jadi satu centang.
 *
 * Migrasi 116 membuat satu centang "sembunyikan baris yang tidak disepakati"
 * yang sekaligus mengerjakan TIGA hal: menghapus baris "Biaya Sewa / Bulan"
 * pada sewa borongan, menghapus "Jaminan Area Rp 0", dan menghapus Grand Total
 * yang mengulang baris di atasnya.
 *
 * Ternyata ketiganya tidak selalu diinginkan bersamaan. Pada SKP Relax Station
 * yang dikeluhkan, baris per bulan memang harus hilang (Rp 18.000.026 — hasil
 * bagi, bukan kesepakatan), tetapi Grand Total-nya justru harus TETAP tercetak.
 *
 * Jadi dipecah dua:
 *   sewa_bulan_sembunyi = 1  → baris "Biaya Sewa / Bulan" tidak dicetak
 *   rincian_ringkas     = 1  → "Jaminan Area Rp 0" dan Grand Total yang
 *                              mengulang baris di atasnya tidak dicetak
 *
 * Keterangan "(prorate N hari)" TIDAK lagi ikut dimatikan oleh keduanya —
 * itu dasar perhitungan yang memang ditanyakan client, dan menghilangkannya
 * tidak pernah diminta.
 *
 * Dokumen yang sudah terlanjur dicentang mendapat KEDUA nilainya, supaya surat
 * yang sudah diperiksa dan disetujui tidak berubah bentuk hari ini.
 */

$ada = $pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE 'sewa_bulan_sembunyi'")->fetchColumn();
if ($ada) {
    echo "     kolom sewa_bulan_sembunyi sudah ada\n";
} else {
    $pdo->exec("ALTER TABLE `skp_documents`
                ADD COLUMN `sewa_bulan_sembunyi` TINYINT(1) NOT NULL DEFAULT 0 AFTER `rincian_ringkas`");
    echo "     kolom sewa_bulan_sembunyi ditambahkan\n";

    $n = $pdo->exec("UPDATE `skp_documents` SET `sewa_bulan_sembunyi` = 1 WHERE `rincian_ringkas` = 1");
    echo "     $n dokumen yang sudah dicentang dibawa apa adanya\n";
}
