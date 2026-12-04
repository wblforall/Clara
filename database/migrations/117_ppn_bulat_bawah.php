<?php
/**
 * Pilihan per dokumen: PPN dibulatkan KE BAWAH.
 *
 * Datang dari SKP Pameran Photobox Bonjour (Yohanes Iman), sewa Rp 6.677.415:
 *
 *   PPN = 6.677.415 x 11/12 x 12% = 734.515,65
 *
 * CLARA membulatkan ke angka terdekat → 734.516, sehingga totalnya tercetak
 * Rp 7.411.931. Penyewanya menghitung dengan pembulatan KE BAWAH → 734.515,
 * total Rp 7.411.930. Selisihnya satu rupiah, tetapi yang ditransfer memang
 * angka penyewa, dan nota yang tidak cocok satu rupiah tetap harus dijelaskan.
 *
 * TIDAK diberlakukan ke semua dokumen: kebiasaan pembulatan berbeda antar
 * penyewa, dan mengubahnya menyeluruh akan menggeser angka di dokumen yang
 * sudah disepakati dengan angka sekarang. Jadi dipilih per dokumen, mati
 * sebagai bawaan:
 *
 *   ppn_bulat_bawah = 0  → dibulatkan ke angka terdekat (bawaan, seperti dulu)
 *   ppn_bulat_bawah = 1  → dibulatkan ke bawah
 *
 * Berlaku untuk PPN sewa, PPN listrik, dan PPN service charge pada dokumen itu,
 * termasuk perkiraan tagihan di layar Pembayaran — supaya surat, layar, dan
 * tagihan tidak pernah menyebut tiga angka berbeda.
 */

$ada = $pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE 'ppn_bulat_bawah'")->fetchColumn();
if ($ada) {
    echo "     kolom ppn_bulat_bawah sudah ada\n";
} else {
    $pdo->exec("ALTER TABLE `skp_documents`
                ADD COLUMN `ppn_bulat_bawah` TINYINT(1) NOT NULL DEFAULT 0 AFTER `ppn_flag`");
    echo "     kolom ppn_bulat_bawah ditambahkan\n";
}
