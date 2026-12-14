<?php
/**
 * Jadwal Pembayaran pada bentuk rincian RINGKAS.
 *
 * Jadwal pembayaran (periode pertama & terakhir dibayar di muka, sisanya per
 * bulan) selama ini hanya tercetak pada bentuk "Per bulan". Kontrak tahunan
 * yang suratnya memakai bentuk ringkas — mis. SKP CV. Tumbuh Sukses Bahagia,
 * 24/12/2026 s.d 23/12/2027 — tidak punya tempat untuk menyebut kapan dan
 * berapa yang dibayar pertama kali, sehingga ditulis tangan di luar sistem.
 *
 * Centangnya BERDIRI SENDIRI, tidak menumpang "Periode Dibayar di Muka".
 * Angka periode itu tersimpan pada SEMUA dokumen, termasuk yang bentuknya
 * ringkas (pilihannya ikut terkirim walau kotaknya disembunyikan). Kalau
 * jadwalnya dicetak hanya berdasarkan angka itu, ratusan surat ringkas yang
 * sudah terbit akan mendadak menumbuhkan satu bagian baru begitu dicetak
 * ulang — padahal yang sudah diserahkan ke client tidak memuatnya.
 *
 * Bawaannya 0: tidak ada satu surat lama pun yang berubah.
 */

$ada = $pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE 'jadwal_bayar'")->fetchColumn();
if ($ada) {
    echo "     kolom jadwal_bayar sudah ada\n";
} else {
    $pdo->exec("ALTER TABLE `skp_documents`
                ADD COLUMN `jadwal_bayar` TINYINT(1) NOT NULL DEFAULT 0 AFTER `dp_periode`");
    echo "     kolom jadwal_bayar ditambahkan (bawaan 0 — surat lama tidak berubah)\n";
}
