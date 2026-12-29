<?php
/**
 * Pengalihan PIC Client — jejak pindah tangan antar sales.
 *
 * Susunan PIC Casual Leasing berubah (Zulfikar keluar, Shinta pindah dari
 * Pentacity ke e-Walk) dan kontrak yang sedang berjalan harus berpindah
 * tangan. Selama ini satu-satunya cara adalah mengetik ulang nama PIC di
 * transaksinya — dan itu MENGHAPUS jejaknya: tidak ada yang tahu kontrak itu
 * dulu dipegang siapa, sementara income bulan-bulan lampau ikut berpindah
 * sehingga pencapaian orang bergeser surut sampai awal kontrak.
 *
 * Tabel ini mencatat tiap pengalihan, dan yang terpenting kolom bulan_mulai:
 * income SEBELUM bulan itu tetap milik PIC lama, sejak bulan itu jadi milik
 * PIC baru. Lihat AllocationService::picPeriode() — alokasi yang dihitung
 * ulang pun tetap menghormati batas ini.
 */

$ada = $pdo->query("SHOW TABLES LIKE 'pic_pengalihan'")->fetchColumn();
if ($ada) {
    echo "     tabel pic_pengalihan sudah ada\n";
} else {
    $pdo->exec("CREATE TABLE `pic_pengalihan` (
        `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `property_id`    TINYINT UNSIGNED NOT NULL DEFAULT 1,
        `transaction_id` INT UNSIGNED NOT NULL,
        `pic_lama`       VARCHAR(120) NOT NULL,
        `pic_baru`       VARCHAR(120) NOT NULL,
        `tanggal`        DATE NOT NULL,
        `bulan_mulai`    VARCHAR(7) NOT NULL,
        `alasan`         VARCHAR(255) NULL,
        `created_by`     VARCHAR(120) NULL,
        `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_trx` (`property_id`, `transaction_id`),
        KEY `idx_lama` (`pic_lama`),
        KEY `idx_baru` (`pic_baru`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "     tabel pic_pengalihan dibuat\n";
}
