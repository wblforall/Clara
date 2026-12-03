<?php
/**
 * Pilihan per dokumen: sembunyikan baris rincian yang tidak disepakati.
 *
 * Datang dari SKP Pameran PT. MDS Retailing (Matahari) — sewa BORONGAN
 * Rp 200.000.000 untuk 35 hari. Suratnya tercetak begini:
 *
 *     a. Nilai Kontrak (lump sum)            Rp 200.000.000
 *     b. Biaya Sewa / Bulan                  Rp 177.142.857   <- tidak pernah ada
 *     c. Total Biaya Sewa (prorate 35 hari)  Rp 200.000.000
 *     d. PPN 12%                              Rp 22.000.000
 *     e. Total Biaya Sewa Setelah PPN        Rp 222.000.000
 *     B. Jaminan Area (Security Deposit)              Rp 0    <- tidak ada deposit
 *     C. Grand Total Biaya Area              Rp 222.000.000   <- sama dgn (e)
 *
 * Baris b diturunkan sendiri oleh sistem (nilai borongan dibagi lama sewa).
 * Angka itu tidak ada di kesepakatan mana pun dan tidak bisa dicocokkan client
 * dengan apa pun; "prorate 35 hari" pun menyiratkan hitungan harian yang tidak
 * dipakai. Baris B dan C hanya mengulang: nol, dan angka yang sama persis
 * dengan baris di atasnya — yang terakhir ini dibaca sebagai dua tagihan.
 *
 * TIDAK diberlakukan ke semua surat. Banyak kontrak memang punya harga per
 * bulan yang disepakati, deposit yang ditagih, dan Grand Total yang benar-
 * benar menjumlahkan. Jadi ini CENTANG per dokumen, mati sebagai bawaan:
 *
 *   rincian_ringkas = 0  → bentuk lama, apa adanya (bawaan semua dokumen)
 *   rincian_ringkas = 1  → baris di atas tidak dicetak bila memang kosong
 *                          atau mengulang; huruf bagiannya ikut dirapikan
 *
 * Tidak ada nominal yang berubah — hanya baris mana yang tercetak.
 */

$ada = $pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE 'rincian_ringkas'")->fetchColumn();
if ($ada) {
    echo "     kolom rincian_ringkas sudah ada\n";
} else {
    $pdo->exec("ALTER TABLE `skp_documents`
                ADD COLUMN `rincian_ringkas` TINYINT(1) NOT NULL DEFAULT 0 AFTER `dp_periode`");
    echo "     kolom rincian_ringkas ditambahkan\n";
}
