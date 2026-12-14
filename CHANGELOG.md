# CLARA — Release Note

**Program:** CLARA (Casual Leasing Achievement & Revenue Analytics)
**Pengembang:** IT Dept. PT. Wulandari Bangun Laksana Tbk.

| Peran | Nama |
|-------|------|
| Head Developer | Ahmad Affan Ridha |
| Developer | Mochamad Sa'adillah Effendi |
| Implementor | Riky Akbar |

---

## Penambahan — 14 Desember 2026

### Jadwal Pembayaran kini bisa dicetak pada bentuk rincian Ringkas

- Bagian **Jadwal Pembayaran** — kapan dan berapa yang dibayar di muka, lalu sisanya per bulan —
  selama ini hanya tercetak pada bentuk rincian *Per bulan*. Kontrak tahunan yang suratnya memakai
  bentuk *Ringkas* (mis. SKP CV. Tumbuh Sukses Bahagia, 24/12/2026 s.d 23/12/2027) tidak punya
  tempat untuk menyebutnya, sehingga ditulis tangan di luar sistem.
- Di formulir SKP ada centang baru **Cetak Jadwal Pembayaran**. Rentang tanggalnya dihitung dari
  masa sewa, jadi tidak bisa salah ketik: kontrak 24/12/2026 s.d 23/12/2027 menghasilkan
  *24 Des. 2026 s.d 23 Jan. 2027* untuk periode pertama dan *24 Nov. 2027 s.d 23 Des. 2027*
  untuk periode terakhir.
- Centangnya **berdiri sendiri**, tidak menumpang pilihan "Periode Dibayar di Muka". Angka itu
  tersimpan pada semua dokumen termasuk yang bentuknya ringkas, sehingga tanpa centang tersendiri
  ratusan surat ringkas yang sudah terbit akan menumbuhkan satu bagian baru saat dicetak ulang.
  Bawaannya mati — cetakan surat lama tidak berubah satu baris pun.
- Barisnya duduk di dalam poin **A. Biaya Sewa Area** sebagai butir biasa, satu baris per
  pembayaran, dengan rentang tanggalnya sebagai keterangan abu-abu di sebelah namanya —
  mis. *f. Pembayaran Sewa Bulan Pertama (24 Des. 2026 s.d 23 Jan. 2027) … Rp 26.400.000*. Nilainya sewa
  sebulan apa adanya; PPN tidak dipecah ulang per pembayaran karena sudah punya barisnya sendiri
  di atas. Bentuk *Per bulan* tetap merincinya seperti dulu, tidak berubah satu baris pun.
- Centang yang menyala sementara "Periode Dibayar di Muka" masih 0 dulu tidak mencetak apa pun
  dan tidak menjelaskan apa-apa. Sekarang dokumen seperti itu memakai 2 periode (pertama &
  terakhir), dan kotak di formulir menyebut angka yang sama dengan suratnya.
- `scripts/periksa_jadwal_bayar.php --doc=606` menyebutkan di langkah mana sebuah dokumen
  tertahan bila jadwalnya belum muncul, dan dengan `--nyalakan` bisa menyalakan centangnya
  langsung — berguna saat formulirnya terkunci karena dokumen sedang menunggu paraf.
- Migrasi **119** menambah kolom `jadwal_bayar`.

---

## Perbaikan — 11 Desember 2026

### Surat paket perpanjangan menagih satu lokasi dari beberapa lokasi

- Dokumen paket yang lahir dari perpanjangan rombongan bersumber pada SATU transaksi,
  sedangkan suratnya memuat beberapa lokasi. Tabel **Komponen Paket** menjumlahkan semua
  lokasi, tetapi **Total Biaya Sewa** dan **Grand Total Biaya Area** hanya memuat nilai
  transaksi sumbernya — dua angka berbeda di satu surat, dan yang ditagih justru yang kecil.
  Contoh: SKP/EW/2026/253 (PT. Efata Grasia Indonesia, 4 titik GF ISLAND) menyebut
  Rp 66.080.000 di tabel komponen tetapi menagih Rp 16.520.000.
- Formulir SKP sebenarnya sudah menjumlahkan seluruh rombongan; yang belum adalah jalur
  **penerbitan dokumen**, tempat angkanya dibekukan ke salinan beku. Akibatnya pemeriksa
  menyetujui angka yang benar, lalu surat terbit dengan angka yang lain.
- Baris **Biaya Sewa / Bulan** ikut dibetulkan: angkanya diturunkan dari tarif satu lokasi,
  sehingga menyebut sepersekian dari yang ditagih.
- Surat yang terlanjur terbit dibetulkan dengan `scripts/betulkan_nilai_paket.php`
  (tanpa `--terapkan` hanya memeriksa).

---

## Perbaikan — 8 Desember 2026

### Menambah titik baru di Master tidak lagi berujung "Fatal error"

- Menambah titik di Master Media (`?r=master_form&type=media`) gagal dengan layar `Fatal error`
  bila kotak Qty, Slot, atau Tarif dibiarkan kosong. Kotak kosong terkirim sebagai teks kosong,
  dan MySQL mode STRICT menolaknya untuk kolom angka (galat 1366). Master Exhibition dan Gudang
  kena hal yang sama lewat kolom Luas m².
- Nilai kosong kini dikembalikan ke bawaan kolomnya sebelum disimpan — Qty dan Slot jadi 1,
  Tarif jadi 0, kolom yang boleh kosong jadi NULL. Pembacaan tipenya langsung dari skema tabel,
  jadi kolom baru ikut terlindungi tanpa perlu didaftarkan lagi.
- Form tambah baru sekarang menampilkan bawaan itu sejak awal, jadi Qty dan Slot tidak lagi
  tampak kosong dan maksudnya jelas.
- Angka yang diketik dengan koma desimal (`2,5`) ikut dibaca. Yang benar-benar bukan angka
  ditolak dengan pesan yang menyebut nama kolomnya, bukan layar error.
- Potensi Bulanan dihitung setelah nilai-nilai itu dibakukan, jadi titik tanpa Qty tidak lagi
  tersimpan dengan potensi Rp 0 padahal tarifnya terisi.

### Layar "HTTP ERROR 500" yang kosong diganti pesan yang bisa dibaca

- Galat yang tak tertangani sebelumnya berakhir sebagai halaman putih tanpa keterangan apa pun —
  pemakai tidak tahu apa yang salah, dan IT tidak tahu harus melihat ke baris mana.
- Sekarang halamannya menjelaskan bahwa data yang dibuka tidak bisa diproses, menegaskan halaman
  lain tetap aman dipakai, dan menampilkan kode rujukan singkat.
- Kode yang sama dicatat di error log bersama jenis galat, berkas, nomor baris, rute, dan id yang
  dibuka — jadi satu laporan dari pemakai cukup untuk menemukan sumbernya.

### Dokumen bermasa sewa terbalik tidak lagi mematikan halamannya

- Form Utilities yang tersimpan dengan Tanggal Selesai mendahului Tanggal Mulai — mis. 28/11/26
  sampai 27/11/26 — membuat `?r=skp_form` berakhir `HTTP ERROR 500`. Perhitungan alokasi menolak
  masa sewa seperti itu dengan melempar galat, dan tidak ada yang menangkapnya.
- Akibatnya satu-satunya halaman yang bisa membetulkan tanggalnya justru yang mati, sehingga
  dokumennya tidak bisa diperbaiki maupun dilanjutkan sama sekali.
- Halamannya kini tetap terbuka dan memberi tahu terang-terangan bahwa masa sewanya terbalik,
  lengkap dengan kedua tanggalnya. Bila dokumennya sedang menunggu persetujuan, pesannya
  menyebutkan bahwa pemeriksa perlu menolaknya dulu agar kotak tanggalnya bisa diubah.
- Penyimpanan menolak masa sewa terbalik sejak awal, jadi dokumen seperti itu tidak lahir lagi.

### Daftar unit terpotong di layar pendek — satu orang lihat FF-014, yang lain mentok FF-009

- Daftar saran pada kotak Unit / Lokasi, Client, dan pencarian unit di Transaksi melayang dengan
  `position:fixed` dan selalu ditaruh tepat di bawah kotak ketik, tanpa memeriksa sisa ruang layar.
- Di layar pendek atau jendela yang tidak dimaksimalkan, bagian bawah daftarnya jatuh di luar
  jendela — tidak terlihat dan tidak bisa digulir, karena halaman di belakangnya tidak ikut
  bergerak. Daftarnya tampak berhenti di tengah, padahal datanya utuh.
- Terbukti dari pengukuran: pada jendela setinggi 620 px daftarnya mulai di titik 622 px — seluruh
  isinya di luar layar; pada 900 px ia melewati tepi bawah sejauh 76 px, memotong beberapa baris
  terakhir. Isi daftarnya sendiri sama persis untuk semua akun di properti yang sama — tidak ada
  penyaring per pengguna maupun per peran.
- Tinggi daftarnya kini dibatasi ruang yang benar-benar tersedia, dan pindah ke ATAS kotak ketik
  bila ruang di bawah terlalu sempit. Diuji pada jendela 900, 620, dan 480 px: tidak ada lagi
  bagian yang keluar layar, seluruh 38 unit terjangkau.
- Sebab kedua: daftarnya juga dipotong diam-diam di baris ke-80, padahal Pentacity punya 115 unit
  aktif. Membuka kotaknya tanpa mengetik tidak pernah menampilkan semuanya, dan satu-satunya cara
  memunculkan sisanya adalah menebak kata kunci — persis keluhan "harus ketik ff dulu baru muncul
  semua". Batasnya kini 400 untuk unit dan 200 untuk client, dan bila benar-benar terpotong
  daftarnya menyebutkan berapa yang belum tampil, bukan diam. Diuji: membuka kotak tanpa mengetik
  kini menampilkan seluruh 115 unit, termasuk 38 unit FF.

---

## Fitur & Perbaikan — 1 Desember 2026

### Surat SKP menyebut harga sebulan penuh di samping hasil prorata

- Kontrak bulanan yang diprorata hanya mencetak satu angka — hasil prorata-nya. Penyewa tidak punya
  cara memeriksa dari mana Rp 5.419.355 datang, dan surat kertas yang dipakai selama ini memang
  memuat dua baris: harga sewa sebulan, lalu hasil prorata untuk masa sewa yang sebenarnya.
- Barisnya kini tercetak, dan nilai sewanya diberi keterangan `(prorate 28 hari)`.
- Kotak tarif boleh dikosongkan — sales yang menyepakati harga borongan sering mengetik totalnya
  saja. Angka sebulan lalu diturunkan dari nilai sewanya dibagi faktor prorata, bukan dihilangkan.
- Dasar prorata ikut dibekukan ke snapshot. Dokumen yang terbit sebelum kunci ini ada dicetak ulang
  persis seperti saat diserahkan ke client.
- Pemicunya BUKAN label jenis harga. Banyak kontrak bulanan tersimpan sebagai `daily_area` karena
  harganya dinego borongan dan totalnya diketik langsung — barisnya ikut hilang padahal sewanya
  jelas berjalan bulanan. Sekarang yang menentukan masa sewanya sendiri: sewa yang panjangnya bukan
  bulan bulat dan tidak kurang dari setengah bulan. Pameran 5 hari tidak tersentuh — sewa sependek
  itu tidak punya harga bulanan, dan menurunkannya berarti mencetak angka karangan.
- Barisnya memakai bunyi surat kertas: `Biaya Sewa / Bulan` lalu `Biaya Sewa prorate 28 hari`.

### Biaya pengunduran jadwal pameran bisa diubah tanpa menyentuh kode

- Angka pada NOTE butir 1 SKP dan ketentuan Surat Penawaran ditulis langsung di dalam kalimatnya,
  di dua berkas berbeda. Menaikkannya berarti menunggu rilis kode — padahal itu angka kebijakan
  yang bisa berubah kapan saja dan yang menentukannya bukan orang yang menyentuh kode.
- Nilainya kini dibaca dari `settings.biaya_pengunduran`, bawaannya Rp 1.000.000 supaya basis data
  yang belum punya barisnya tetap mencetak kalimat yang sama.
- `scripts/set_biaya_pengunduran.php` menyetel nilainya sekaligus menyunting kalimat yang sama pada
  seluruh template Surat Penawaran — angkanya hidup di dua tempat yang berbeda sifatnya, dan
  mengubah satu saja membuat kedua surat bertengkar. Terbilangnya ikut ditulis ulang, nominal lain
  di kalimat yang sama tidak disentuh.


### Akun sales baru dibuat dengan menyalin setelan rekan yang sudah ada

- Satu akun sales menyentuh empat tabel — `users`, `user_properties`, `master_pic`,
  `user_permissions`. Satu saja terlewat, akibatnya baru ketahuan berhari-hari kemudian: namanya
  tidak muncul di pilihan PIC Surat Penawaran, atau dokumennya terbit tapi income-nya tidak masuk
  papan Achievement. Permintaannya pun selalu berbunyi sama — "buat persis seperti si anu".
- `scripts/tambah_sales.php` menyalin peran, status, properti, jabatan, kategori komisi, porsi
  target, penanda tampil di pilihan PIC & Achievement, dan izin tambahan dari akun contoh; yang
  baru hanya nama, email, nama lengkap, nomor WhatsApp, dan warna kalender.
- Menolak email yang sudah dipakai, dan menolak nama PIC yang sudah ada di properti yang sama —
  nama PIC adalah kunci pencocokan transaksi, dua baris bernama sama memecah income satu orang
  jadi dua. Tanpa `--terapkan` tidak ada satu baris pun yang ditulis.

---

## Fitur & Perbaikan — 30 November 2026

### Surat Form Utilities & Gudang memakai nilai yang tertulis di dokumennya

- Dokumen Form Utilities / Gudang yang tertaut ke sebuah transaksi mencetak nilai TRANSAKSI itu,
  bukan angka yang diketik di kotak *Total Biaya Sewa*. Akibatnya isian di formulirnya tidak
  pernah terpakai: diperbaiki berapa kali pun, suratnya tetap menyebut angka yang lama.
- Sekarang `total_amount` dokumen yang menang. Dokumen paket Gudang tidak berubah — nilainya
  memang sudah sama dengan jumlah komponennya.
- Daftar centang di surat mencetak harga tiap baris yang terisi, tercentang atau tidak. Semua
  penjumlahan kini memakai aturan yang sama, dan baris tersimpan yang punya harga ikut
  tercentang saat formulirnya dibuka — supaya tidak ada harga di surat yang tak masuk totalnya.
- `scripts/set_event_fu.php` tidak lagi menolak dokumen yang masih `submitted`: surat baru
  beralih ke salinan beku setelah disetujui, jadi dokumen yang menunggu paraf memang masih
  bisa dibetulkan. Yang ditolak kini hanya yang benar-benar beku.

### Total Biaya Sewa Form Utilities ikut biaya item yang dicentang

- Form Utilities media biasanya tidak punya tarif sewa area — yang ditagih hanya item yang
  dicentang. Hitungan otomatisnya berhenti saat tarif kosong, jadi biaya item tidak pernah
  sampai ke *Total Biaya Sewa*: kotaknya tetap berisi angka bawaan dari penawaran dan suratnya
  menyebut total yang lebih kecil dari rinciannya sendiri.
- Sekarang total itu terhitung dari jumlah biaya item walau tarif sewanya kosong, dan bila
  angkanya diketik sendiri lalu berbeda dari rinciannya, keterangannya berubah jadi peringatan
  kuning lengkap dengan tautan "pakai hitungan ini".
- `scripts/set_event_fu.php` mendapat `--total=` untuk membetulkan dokumen yang terlanjur
  disubmit. Nilai baru yang membuat *Total + PPN* tidak lagi sama dengan *Grand Total* ditolak.


### Komponen Penawaran Paket bisa dipecah tanpa membongkar dokumennya

- Komponen paket hidup di `offer_items`, dan dari situ menurun ke enam tempat: nilai &amp; luas penawaran,
  total dokumen, salinan beku (`snapshot_json`) yang dicetak jadi surat, transaksi tiap komponen,
  pembagian income per komponen, dan alokasi bulanannya. Mengubahnya dengan satu UPDATE di satu tabel
  membuat keenamnya saling bertentangan tanpa ada yang memberi tahu.
- `scripts/ubah_komponen_paket.php` menyentuh semuanya sekaligus dalam **satu transaksi database** —
  gagal di tengah berarti tidak ada yang tersimpan. Angkanya dihitung ulang memakai fungsi aplikasinya
  sendiri (`_skp_komponen_paket`, `_skp_amounts`), bukan rumus salinan, jadi hasilnya identik dengan
  kalau dokumennya disetujui ulang.
- Tanpa `--terapkan` ia hanya menampilkan tabel sebelum &amp; sesudah, beserta pergeseran nilai dan luas
  paketnya. Bila penawarannya **sudah diteken client**, ia memperingatkan bahwa surat akan menyebut
  angka yang berbeda dari yang ditandatangani.

## Fitur & Perbaikan — 25 November 2026

### Form Utilities bisa menyebut nama acaranya

- Satu penyewa bisa mengajukan beberapa Form Utilities untuk acara yang berbeda di bulan yang sama &mdash;
  dan tanpa nama acaranya surat-surat itu tidak bisa dibedakan satu sama lain, bahkan oleh penyewanya.
- Formulirnya dapat isian **Nama Event** (opsional), tepat di bawah *Tanggal Pemakaian*; begitu pula
  letaknya di surat. Dokumen yang tidak mengisinya tidak mendapat baris kosong &mdash; surat lama tidak
  berubah bentuk hanya karena kemampuan ini ada.
- Untuk dokumen yang **sudah terlanjur disubmit** dan sedang menunggu approval, namanya bisa dilengkapi
  tanpa menolak dokumennya: `php scripts/set_event_fu.php --doc=469 --event="Event BYD" --terapkan`.
  Skrip itu juga bisa membetulkan tanggal pemakaian &mdash; **hanya bila jumlah harinya sama persis**,
  karena harga item bersatuan */Titik/Hari* dikalikan jumlah hari dan menggeser durasinya akan menggeser
  Rincian Biaya tanpa diperiksa siapa pun. Dokumen yang sudah disetujui ditolak mentah: isinya sudah
  dibekukan sebagai snapshot, jadi perubahan di situ tidak akan tercetak.


### Kontrak recurring tidak lagi lenyap dari layar penagihan sejak bulan kedua

- **Tagihan & Pembayaran** menyaring bawaannya dengan *&ldquo;tanggal mulai di bulan ini&rdquo;*. Halaman itu menjawab
  satu pertanyaan &mdash; apa yang harus ditagih bulan ini &mdash; dan untuk kontrak recurring jawabannya
  **setiap bulan selama ia berjalan**, bukan hanya bulan pertamanya. Akibatnya kontrak 12 bulan hilang
  dari layar admin sejak bulan kedua: incomenya tetap dihitung di Dashboard, tagihannya tidak pernah
  terbit, dan tidak ada satu pun layar yang menyebutkannya.
- Dilaporkan sebagai *&ldquo;kontrak Arum punya Zulfikar tidak ada, padahal recurring&rdquo;*. Memang tidak ada:
  sewanya mulai 1 Oktober 2026, jadi di saringan November ia tersaring keluar. Di e-Walk saja ada
  **55 kontrak** yang berjalan di November tetapi mulai sebelum November, **49 di antaranya belum punya
  invoice**, senilai Rp 1.705.864.389.
- Ekspor **Laporan Income Marketing** memakai saringan yang sama persis, jadi berkas yang diserahkan ke
  Finance pun kurang baris &mdash; income yang diakui di Dashboard tidak pernah muncul di laporannya.
- Bawaannya diubah jadi **&ldquo;Kontrak yang berjalan di bulan ini (semua yang harus ditagih)&rdquo;**, sejalan
  dengan Monitoring dan Dashboard yang memang memakai dasar itu. Pilihan lama tetap ada sebagai
  *&ldquo;Hanya yang tanggal mulainya di bulan ini&rdquo;*.


### Income yang dibagi ke beberapa sales akhirnya jatuh ke orang yang benar

- Income sebuah kontrak bisa dibagi &mdash; Indomobil di MAIN ATRIUM Pentacity, Rp 200.000.000, terbagi
  **Shinta Rp 150.000.000 + Alfa Rp 50.000.000**. Pembagian itu tersimpan benar sejak awal, sebagai dua
  baris di `transaction_allocations`. Yang salah cara membacanya: beberapa layar menjumlahkan alokasi
  **per transaksi** lebih dulu, lalu menempelkan hasilnya ke `transactions.pic_name`. Jumlah totalnya
  tetap cocok, tetapi **pemiliknya salah** &mdash; satu nama kebagian semuanya, yang lain nol. Kesalahan
  jenis ini tidak pernah ketahuan dari angka total; hanya orangnya yang tahu bahwa jatahnya hilang.
- **Kalender Pameran** &mdash; kolom per PIC kini mengikuti baris alokasi: Alfa Rp 50.000.000, Shinta
  Rp 150.000.000. Saringan PIC juga dibetulkan: menyaring &ldquo;Alfa&rdquo; dulu membuat kontrak itu lenyap dari
  layarnya padahal ia kebagian. Rincian kalender menyebut semua yang kebagian, dan bila disaring per PIC
  nilai yang tampil adalah **porsi orang itu saja**.
- **Monitoring Transaksi** &mdash; kolom *Income diakui* pada papan &ldquo;Pencapaian per PIC&rdquo; dipecah ke pemilik
  aslinya. Jumlah berkas, giliran, dan tunggakan tetap milik PIC yang mengejar dokumennya; uangnya milik
  yang namanya menempel di baris alokasi, dan keduanya memang bisa berbeda orang. Kolom itu menjanjikan
  dasar yang sama dengan Dashboard dan Laporan PIC &mdash; sekarang benar-benar sama.
- **Simulasi Komisi** &mdash; tabel komisi referrer mengelompokkan dealing menurut PIC dokumen, sehingga
  referrer tercatat membantu orang yang keliru dan potongan 1% memotong komisi orang yang keliru pula.
- **Laporan Income Marketing (Excel)** &mdash; kolom PIC berisi satu nama saja. Kini menyebut tiap nama
  beserta porsinya: *&ldquo;Shinta 150.000.000 + Alfa 50.000.000&rdquo;*. Baris tidak dipecah, karena kolom uang di
  berkas itu nilai tagihan yang memang tidak terbagi.
- **Beranda mobile** &mdash; kartu *Transaksi Terbaru Kamu* memakai nilai utuh kontrak orang lain sekaligus
  menyembunyikan kontrak yang porsinya memang milik si PIC. Sekarang dibaca dari baris alokasinya, jadi
  tidak lagi bertengkar dengan ring achievement di layar yang sama.

### Kalender memperlihatkan pembagian income, bukan menyembunyikannya

- Kotak kontrak di Kalender Pameran dicat satu warna &mdash; warna PIC dokumennya. Kontrak Rp 200.000.000
  yang separuhnya milik orang lain karena itu terbaca sebagai milik satu orang, di layar yang justru
  paling sering dibuka tim. Sekarang kotak yang income-nya dibagi dicat **warna tiap pemiliknya**,
  dipotong miring, dan keterangan di bawah kalender menyebutkannya.
- Menyorot kotaknya menyebut porsinya: *&ldquo;income dibagi: Shinta Rp 150.000.000 &middot; Alfa Rp 50.000.000&rdquo;*.
  Mengkliknya membuka rincian **Income dibagi** &mdash; tiap nama, titik warnanya, dan nominalnya. Sebelumnya
  hanya tertulis daftar nama, yang tidak menjawab pertanyaan sebenarnya: siapa dapat berapa.
- Nama PIC di kepala kolom kanan dibuat benar-benar terbaca. Sebelumnya 9,5px di balik warna orangnya,
  cukup untuk terlewat &mdash; lalu orang bertanya kolom miliknya yang mana sambil menatap angkanya.

### Pembagian income tidak lagi hilang diam-diam saat nilai kontrak berubah

- `transaction_pic_splits` hanya dipakai bila jumlahnya **pas** dengan nilai kontrak &mdash; penjaga yang
  benar, karena nominal yang tidak pas akan bekerja sebagai rasio dan memberi porsi yang tidak diminta.
  Tetapi tidak ada satu pun tempat yang menyelaraskannya ketika nilai kontraknya bergeser. Akibatnya
  menekan **Simpan** di Edit Transaksi, atau menerapkan **jadwal harga bertahap**, membuat pembagiannya
  dianggap tidak pas lalu **dibuang** &mdash; dan seluruh income menempel ke PIC dokumen. Cukup selisih
  serupiah karena pembulatan.
- Dua pengaman baru di `AllocationService`: **`skalakanPembagian()`** menskalakan porsi tiap orang
  mengikuti nilai kontrak yang baru (sisa pembulatan ditaruh di porsi terbesar supaya jumlahnya kembali
  pas), dipakai sebelum alokasi dibangun ulang di Edit Transaksi; dan **`selaraskanPembagian()`**
  menyamakan pembagian dengan baris alokasi sesudah jadwal harga bertahap diterapkan. Salinan kode yang
  sudah ada di Special Price per bulan ikut dialihkan ke pembantu yang sama.

## Fitur & Perbaikan — 24 November 2026

### Rincian Biaya Form Utilities menunjukkan hitungannya, bukan hanya hasilnya

- Formulir kertasnya selalu menuliskan asal angkanya &mdash; *&ldquo;Total biaya t-banner Rp 135.000 x 5 titik
  x 7 hari = Rp 4.725.000&rdquo;*. Yang tercetak CLARA hanya satu angka jadi, karena memang hanya itu yang
  tersimpan: tiap item punya satu kotak **Biaya** dan satu keterangan satuan berupa tulisan bebas.
  Penyewa tidak punya cara memeriksa dari mana Rp 29.725.000 itu datang.
- Tiap item Utilities / Media Promo / Parkir sekarang punya kolom **Hitungan**: harga satuan &times; jumlah
  titik &times; jumlah hari. Mengisinya langsung mengisi kolom **Biaya** &mdash; dan angka yang diketik tangan
  tidak pernah ditimpa, jadi item berharga borongan cukup mengisi Biaya seperti dulu.
- **Rincian Biaya** pada surat kini memuat satu baris per item beserta hitungannya, persis seperti
  formulir kertas, sebelum *Total Biaya Sewa* dan *Grand Total*. Item yang ketiga angkanya kosong tetap
  tercetak seperti sebelumnya.
- Catatan kaki **&ldquo;*PPN 12% Sesuai PMK No. 131 Tahun 2024&hellip;&rdquo;** tidak lagi ikut tercetak pada dokumen
  yang memang **tanpa PPN**. Sebelumnya selalu muncul, dan penyewa membacanya sebagai pemberitahuan
  bahwa angkanya masih akan ditambah 12%.
- **Dokumen lama ikut dapat rinciannya tanpa diketik ulang.** Satu item yang dipasang di beberapa titik
  memang sudah tersimpan sebagai beberapa baris &mdash; lima baris T&nbsp;Banner, masing-masing
  Rp 135.000 bersatuan *&ldquo;/Titik/Hari&rdquo;*. Satuan itu tidak bermakna ganda, jadi jumlah titiknya diambil dari
  jumlah barisnya dan jumlah harinya dari masa sewa dokumen: tercetak
  *&ldquo;Rp. 135.000 &times; 5 titik &times; 7 hari = Rp. 4.725.000&rdquo;*.
- Satuan yang nominalnya sudah berupa total (mis. *&ldquo;/5 Titik/Hari&rdquo;* berisi Rp 25.000.000) **tidak ditebak**.
  Harga satuannya tidak tersimpan di mana pun, dan menebaknya berarti mencetak angka karangan di surat
  yang dipegang client &mdash; item seperti itu memerlukan kolom **Hitungan** diisi sekali.
- Baris **&ldquo;Biaya / Hari&rdquo;** tidak lagi dicetak di Rincian Biaya Form Utilities. Itu tarif kontrak, bukan
  bagian dari penjumlahan item &mdash; berdiri di atas daftar yang menjumlah sendiri, ia terbaca seperti
  biaya tambahan. Formulir kertasnya pun tidak memuatnya.
- Item yang titiknya **tidak dibedakan apa pun** &mdash; lokasi kosong, keterangan kosong, nominal &
  satuannya sama &mdash; tidak lagi dipecah menjadi daftar *&ldquo;Titik ke-1 &hellip; ke-5&rdquo;* yang bunyinya persis
  sama lima kali. Cukup satu baris: **Mobil (5 titik) &middot; Rp. 1.000.000 &middot; /Titik/Hari**. Item yang tiap
  titiknya punya lokasi sendiri tetap dirinci seperti sebelumnya.
- Untuk item borongan pada dokumen yang **sudah terlanjur disubmit**, hitungannya bisa dilengkapi tanpa
  menolak dokumennya: `php scripts/set_hitungan_fu.php --doc=469 --item=&quot;Mobil&quot; --tarif=1000000
  --titik=5 --hari=5`. Skrip itu **menolak** menyimpan bila harga &times; titik &times; hari tidak sama persis
  dengan nominal yang sudah tersimpan &mdash; yang ditambahkan hanya keterangan, bukan uang. Tanpa
  `--terapkan` ia hanya menampilkan daftar item dan keadaan hitungannya.

## Fitur & Perbaikan — 23 November 2026

### &ldquo;Income saya tidak masuk&rdquo; akhirnya dijawab di layar yang ditanyakan

- Sejak **8 Oktober 2026** income hanya diakui setelah **client menandatangani** dokumennya. Itu aturan yang
  disengaja. Yang tidak disengaja: transaksi yang belum diteken menghilang tanpa jejak &mdash; alokasi bulanannya
  tidak dibangun, jadi nilainya Rp 0 di Dashboard, Laporan PIC, dan papan Achievement, sementara barisnya ikut
  disaring keluar dari daftar modulnya.
- Halaman **Detail Alokasi** justru memperkuat salah paham itu. Ia tetap memperlihatkan nilai kontrak utuh, dan
  menulis *&ldquo;Belum dibagi &mdash; seluruh nilai tercatat atas nama [PIC]&rdquo;* &mdash; kalimat yang diambil dari PIC
  **transaksi**, bukan dari baris alokasi. Untuk transaksi yang belum punya satu pun baris alokasi, layar itu
  menyatakan nilainya tercatat atas nama seseorang padahal tidak tercatat di mana pun.
- Sekarang halaman itu berterus terang. Di paling atas &mdash; sebelum angka kontraknya sempat terbaca &mdash; muncul
  keterangan **&ldquo;Income transaksi ini belum masuk laporan mana pun&rdquo;** beserta sebabnya yang sebenarnya:
  dokumennya belum dibuat, masih draft, menunggu approval, sudah disetujui tetapi belum diteken client, atau
  ditolak. Lengkap dengan tombol langsung ke dokumennya.
- Kalimat pembagian income ikut dibetulkan: yang disebut sekarang nama yang benar-benar menempel di baris
  alokasinya, dan bila belum ada barisnya ia berkata apa adanya &mdash; *belum tercatat atas nama siapa pun*.
- Daftar modul sudah lebih dulu punya spanduk *&ldquo;N transaksi &middot; Rp X belum masuk laporan mana pun&rdquo;*
  beserta tautan **lihat daftarnya**; keduanya kini bercerita hal yang sama.

### Breakdown Bulanan menyebut bulan mana yang income-nya sudah terhitung

- Tidak adanya peringatan bukan jawaban. Sales yang bertanya *&ldquo;income saya sudah masuk belum?&rdquo;* masih
  harus pergi ke Laporan PIC untuk memastikan, dan kontrak 12 bulan senilai Rp 201 juta terbaca seolah
  seluruhnya sudah jadi achievement bulan ini.
- **Detail Alokasi** kini membuka dengan jawaban: *&ldquo;Income transaksi ini sudah masuk laporan &mdash; bulan ini
  (Nov 2026) terhitung Rp 16.800.000 atas nama Zulfikar. Seluruhnya Rp 201.600.000 tersebar di 12 bulan.&rdquo;*
  Lengkap dengan tombol ke Laporan PIC bulan itu.
- Tabel **Breakdown Bulanan** dapat kolom **Income**: tiap bulan ditandai **&#10003; sudah masuk**,
  **&#10003; sudah masuk &middot; bulan ini**, **belum &mdash; menyusul**, atau *tidak ada porsi*. Bulan yang
  sesudah bulan berjalan masuk otomatis saat bulannya tiba &mdash; dan itu dikatakan di bawah tabelnya,
  supaya tidak ada yang merasa perlu menginput ulang.

## Fitur & Perbaikan — 20 November 2026

### Sales baru akhirnya bisa dipakai sejak hari pertama

- Menyimpan user yang **sudah ada** berakhir layar putih `Fatal error`. Penyebabnya nomor user dikirim
  sebagai teks ke parameter yang menuntut angka, dan berkas ini memakai `declare(strict_types=1)`.
  Yang membuat ini berbahaya: baris user dan akses propertinya **sudah terlanjur tersimpan** sebelum
  kesalahan itu dilempar, sedangkan Izin Tambahan tidak pernah ikut tersimpan. Dari layar, admin melihat
  penyuntingan seperti gagal total; sebagian isinya sebenarnya sudah masuk.
- Layar **Tambah User** hanya membuat akun login, tidak pernah membuat barisnya di **Master PIC** &mdash;
  itu pekerjaan terpisah di menu lain, dan mudah terlewat. Akibatnya orang baru bisa masuk, tetapi
  namanya **tidak ada** di pilihan *PIC Sales (pembuat)* pada Surat Penawaran. Kotak itu wajib diisi,
  jadi satu-satunya jalan baginya adalah memakai nama sales lain &mdash; dan incomenya jatuh ke orang itu.
  Daftar Penawaran/SKP/Transaksinya juga kosong, dan ia tidak muncul di Laporan PIC maupun Achievement.
- Formulir user sekarang punya bagian **Master PIC** sendiri: jabatan, nomor WhatsApp, porsi target,
  kategori komisi, tampil-di-penawaran, dan tampil-di-achievement. Untuk peran *Sales* bagian itu
  tercentang sejak awal. Warna di Kalender Pameran dipilihkan dari yang belum terpakai.
- Nama PIC adalah kunci pencocokan transaksi dan laporan, jadi nama yang sudah dipegang akun lain
  **ditolak saat simpan** &mdash; bukan tersimpan lalu memecah riwayat dua orang. Baris lama yang senama
  dan belum bertuan **diambil alih**, bukan digandakan. Melepas centang tidak pernah menghapus baris
  yang sudah ada, dan nama lengkap serta email yang sudah terisi di Master PIC tidak tertimpa.
- Daftar **Pengguna** dapat kolom **Master PIC**. Akun yang semestinya membuat dokumen tetapi belum
  punya barisnya ditandai *&ldquo;belum terdaftar&rdquo;* dan bisa langsung diklik untuk diperbaiki. Halaman
  setelah akun dibuat juga menyebutkan hal yang sama, selagi orang yang membuatnya masih di layar itu.

### &ldquo;Buat SKP&rdquo; tidak lagi menyodorkan daftar kosong tanpa sebab

- Menu **SKP Exhibition &rarr; + Buat dari Penawaran DEAL** bermuara ke tab *Deal* pada Surat Penawaran.
  Sales yang baru membuat penawaran mendarat di sana dan melihat **&ldquo;Belum ada penawaran.&rdquo;** &mdash; terbaca
  seperti penawarannya hilang, padahal yang kurang adalah dua langkah yang tidak pernah disebutkan:
  penawarannya belum ditandai **DEAL**, dan belum ditandatangani client.
- Tab *Deal* yang kosong sekarang menjelaskan dirinya: syaratnya apa, berapa penawaran yang sedang
  berjalan, dan tombol langsung ke tab *On Going*.
- Penawaran DEAL yang **belum diteken client** ditandai di daftarnya (*&ldquo;belum diteken client &mdash; SKP belum
  bisa dibuat&rdquo;*), begitu juga yang sudah siap dan yang SKP-nya sudah ada. Sebelumnya syarat kedua ini
  baru ketahuan setelah tombol *Buat SKP* ditekan dan memantul balik.


### Income tiap komponen paket bisa jatuh ke sales yang berbeda

- Penawaran Paket melahirkan **satu transaksi per komponen**, tetapi semuanya terbit atas nama satu orang:
  PIC dokumennya. Padahal paket tiga island kerap dikerjakan dua sales &mdash; 10/GF ISLAND oleh yang satu,
  27/GF dan 30/GF oleh yang lain. Tidak ada tempat untuk menyatakan itu: tabel &ldquo;Pembagian Income per PIC&rdquo;
  sengaja dimatikan pada dokumen paket, dengan catatan agar diisi di halaman Alokasi **setelah** dokumen
  disetujui &mdash; artinya transaksinya sudah terlanjur terbit atas nama yang keliru, dan achievement-nya
  sudah ikut terhitung ke orang yang salah.
- Sekarang tabel **Komponen Paket** di formulir SKP punya kolom **&ldquo;Income ke PIC&rdquo;**. Tiap komponen
  dipilih pemiliknya sendiri; yang dibiarkan kosong ikut PIC dokumen. Di bawah tabel ada rekap hidup
  &mdash; *&ldquo;Income masuk ke: Sita Rp 33.040.000 &middot; Zulfikar Rp 33.040.000&rdquo;* &mdash; jadi salah pilih
  terbaca sebelum disubmit, bukan sesudah transaksinya lahir.
- Saat dokumen disetujui, **tiap transaksi komponen terbit langsung atas nama PIC-nya**, berikut baris
  alokasi bulanannya. Laporan PIC dan Achievement ikut terbagi tanpa satu pun perbaikan manual.
- Nama PIC yang tidak ada di Master PIC aktif **ditolak saat submit**, bukan tersimpan lalu hilang dari
  semua laporan. Komponen yang dikirim pun wajib milik penawaran dokumen itu sendiri.
- **Tidak tercetak di surat yang diserahkan ke client.** Pembagian ini catatan internal: dokumen yang sudah
  terkunci tetap bisa menjawab &ldquo;komponen ini milik siapa&rdquo; di layar, sementara surat, PDF, dan halaman
  tanda tangan client tidak berubah satu baris pun.
- Butuh migrasi: `php db_migrate.php` (tabel `skp_item_pic`).

---

## Fitur & Perbaikan — 17 November 2026

### Prorata bulan kalender akhirnya benar-benar bisa dipakai

- Kotak **&ldquo;Prorata ikut bulan kalender&rdquo;** di Surat Penawaran sudah lama ada, tetapi
  centangnya hanya tersimpan bila Dasar Harga Sewa-nya tepat **Per bulan**. Pada **Per m&sup2; / bulan**
  &mdash; dasar harga yang dipakai booth dan island yang disewa bulanan &mdash; centangnya dibuang diam-diam
  saat disimpan: nilainya tidak berubah, tidak ada pesan apa pun, dan kotaknya kembali kosong begitu
  suratnya dibuka lagi. Dari 102 penawaran yang pernah dibuat, tidak satu pun tersimpan dengan prorata aktif.
- Sekarang **Per m&sup2; / bulan ikut diprorata**, di layar maupun saat disimpan. Sewa Rp 10.000.000/m&sup2;/bulan
  untuk 10 m&sup2;, 11 Nov&ndash;10 Feb, kini bernilai **Rp 302.380.953** (November 20/30 bulan, Februari 10/28)
  &mdash; bukan Rp 300.000.000 yang menghitung tiga bulan penuh untuk sewa yang tidak penuh tiga bulan.
- **Dasar DP & Security Deposit** pada kontrak prorata memakai sewa sebulannya, bukan total dibagi jumlah bulan.
- Pada dasar harga **harian**, kotaknya kini **mati dengan alasannya tertulis** di kotak itu juga: harga harian
  sudah dihitung per hari, jadi tidak ada bulan yang perlu diprorata. Bila centangnya tetap terkirim, pesan
  simpannya menyebutkan bahwa centang itu tidak ikut tersimpan &mdash; tidak lagi hilang tanpa sepatah kata.
- **Tarif yang tercetak di baris diskon** pada kontrak prorata kembali ke angka yang disepakati. Lama sewanya
  kini dihitung sebagai bulan pecahan (3,0238 bulan), sehingga tarif yang diturunkan dari total berhenti
  menjadi Rp 10.079.365 untuk harga yang dinegosiasikan Rp 10.000.000.

---

## Fitur & Perbaikan — 16 November 2026

### Satu media promo bisa dipasang di beberapa titik, masing-masing dengan harganya

- Di Form Utilities tiap item hanya punya **satu** kotak Lokasi Pemasangan dan **satu** kotak Biaya.
  Padahal satu media kerap dipasang di lebih dari satu tempat dengan harga yang berbeda &mdash; TVC di
  tiga titik, misalnya. Selama ini jalan keluarnya menumpuk beberapa lokasi dalam satu kotak dan
  menuliskan satu angka gabungan; di surat yang sampai ke penyewa, titik mana dihargai berapa jadi tidak
  bisa dibaca sama sekali.
- Sekarang tiap item punya tautan **&ldquo;+ titik lain&rdquo;** di kolom Item. Sekali klik, muncul baris
  baru untuk item yang sama &mdash; lokasi dan biayanya sendiri, satuannya ikut terbawa &mdash; dan baris
  itu bisa dibuang lagi lewat **&ldquo;hapus titik ini&rdquo;**. Baris tambahan ditandai &ldquo;&#8627;&rdquo;
  supaya terbaca sebagai titik lain dari item di atasnya, bukan item baru.
- **Total Nilai Sewa ikut menghitung semua titik** yang dicentang, persis seperti item satuan selama ini.
  Menambah titik menaikkan totalnya, menghapusnya menurunkannya kembali.
- **Di surat, PDF, dan halaman tanda tangan client** bentuknya sama: nama itemnya sekali, lalu titiknya
  berderet di bawahnya.

  > &#9632; &nbsp;TVC <span style="color:#6b7280">(3 titik)</span>
  > &ndash; &nbsp;GF Depan Beach Gate &nbsp;&nbsp;**Rp. 77.000** &nbsp;/Titik/Hari
  > &ndash; &nbsp;LG Atrium Utama &nbsp;&nbsp;**Rp. 55.000** &nbsp;/Titik/Hari
  > &ndash; &nbsp;UG Void Timur &nbsp;&nbsp;**Rp. 40.000** &nbsp;/Titik/Hari

- **Tidak ada baris &ldquo;Jumlah&rdquo; per item.** Nilai yang ditagih sudah berdiri sendiri di Rincian
  Biaya, dan menjumlahkan tarif yang satuannya bisa berbeda-beda hanya menambah satu angka lagi yang tidak
  berarti apa pun.
- **Item yang titiknya tetap satu dicetak persis seperti dulu**, tanpa kepala di atasnya.
  Dokumen lama tidak berubah bentuk hanya karena kemampuan ini ada.
- Titik yang ditambahkan lalu dibiarkan kosong tidak ikut tercetak, dan hilang sendiri saat dokumennya
  dibuka lagi &mdash; ia memang cuma sisa klik yang batal.
- Tautannya hanya ada di **Media Promo**. Utilities dan Parkir tidak punya kolom lokasi, sehingga dua baris
  item yang sama di sana tidak akan bisa dibedakan isinya oleh siapa pun yang membaca suratnya.
- **User Guide Sales** bertambah bagian **D. Form Utilities (Media)** &mdash; cara mengisi ketiga kelompok,
  cara menambah titik, dan bentuk jadinya di surat, berikut tangkapan layarnya.
- **Jarak barisnya dilonggarkan.** Baris titik semula memakai gaya rincian SKP yang sengaja dirapatkan
  sampai 1px &mdash; di sana memang perlu, supaya surat berjadwal panjang tidak tumpah ke halaman baru.
  Di tengah daftar centang Form Utilities yang semua barisnya setinggi sama, baris serapat itu terbaca
  sesak. Sekarang seluruh tabel Form Utilities punya kelas sendiri: barisnya **5px** (dari 4px), jarak
  kiri-kanannya **8px** (dari 6px), dan titiknya menjorok rata di satu garis. Tabel pembayaran SKP tidak
  ikut berubah &mdash; keduanya sengaja dipisah supaya tidak saling menyeret.
- Diukur pada enam dokumen FU yang sudah terbit: **tidak ada yang bertambah halaman**, dan keterisian
  halaman pertamanya justru naik (77&ndash;85% &rarr; 80&ndash;84%).
- **Kolom uangnya diluruskan.** &ldquo;Rp.&rdquo; beserta angkanya dulu satu untai teks yang dirata-kanan,
  sehingga letak &ldquo;Rp.&rdquo; ikut bergeser mengikuti panjang angkanya &mdash; berderet ke bawah tidak
  ada satu pun yang lurus. Sekarang &ldquo;Rp. 77.000&rdquo; duduk di sel sendiri yang **dirata-kiri**:
  &ldquo;Rp.&rdquo; berdiri di garis yang sama pada tiap baris, dan angkanya tetap **menempel di
  sebelahnya**. Satuannya sel tersendiri, duduk di ujung kanan.
- Sempat dicoba memisah &ldquo;Rp.&rdquo; dan angkanya jadi dua sel yang sama-sama rata kanan. Memang lurus
  &mdash; tapi angka pendek terlempar ke ujung kolomnya sendiri dan menganga jauh dari &ldquo;Rp.&rdquo;-nya.
  Dipakai bentuk rata-kiri karena itu.
- Perataan yang sama dipakai di **Rincian Biaya** &mdash; di sana pun &ldquo;Rp. 247.500&rdquo; dulu tidak
  pernah lurus dengan &ldquo;Rp. 2.250.000&rdquo; di baris atasnya.
- **Penandanya (&#9632; / &#9633; / &ndash;) pindah ke kolomnya sendiri.** Baris titik dulu dijorokkan dengan
  padding, sehingga nama titik tidak pernah benar-benar segaris dengan nama itemnya &mdash; yang menentukan
  letaknya bukan kolom, melainkan lebar glyph penandanya. Sekarang seluruh nama, item maupun titik, mulai
  di satu garis yang sama.

### Orang baru: akun login dan barisnya di Master PIC dibuat sekaligus

- Menambah satu orang ke CLARA sebetulnya **dua pekerjaan di dua tempat**: menu **Users &amp; Role** membuat
  akun loginnya, lalu **Master PIC** ditambah sendiri dan ditautkan ke akun itu. Yang kedua gampang terlewat,
  dan akibatnya tidak terlihat dari layar mana pun: orangnya **tetap bisa login**, tetapi daftar Penawaran,
  SKP, dan Transaksinya kosong. Pembatasan per-sales mencari nama PIC-nya lewat tautan itu &mdash; selama
  tautannya belum ada, yang terlihat olehnya hanya dokumen yang **dia buat sendiri**, dan dokumen yang
  dibuatkan admin atas namanya tidak pernah muncul. Yang dilaporkan ke IT: &ldquo;CLARA saya kosong.&rdquo;
- Sekarang keduanya bisa dikerjakan sekali jalan: `php scripts/tambah_akun_pic.php "<Nama>" --email=&hellip;
  --properti=1 --porsi=15 --terapkan`. Satu transaksi &mdash; jadi dua-duanya, atau tidak jadi sama sekali.
- **Laporan dulu, baru menulis.** Tanpa `--terapkan` tidak ada satu baris pun diubah; yang tercetak hanya
  keadaan sekarang dan daftar apa yang akan dikerjakan.
- **Porsi target diperlihatkan sebelum disimpan**, lengkap dengan jumlahnya sesudah orang ini masuk. Target
  satu PIC = porsi &times; target bulanan properti, jadi jumlahnya harus tepat 100%; kalau tidak, yang
  tercetak adalah peringatan &mdash; bukan ketahuan belakangan dari halaman Cek Data.
- **Baris yang sudah ada tidak ditimpa.** Kolom yang kosong diisi, yang isinya berbeda hanya dilaporkan.
  Peran akun, nama akun, dan porsi target yang sudah terisi sengaja **tidak** diubah dari skrip: ketiganya
  mengubah apa yang boleh dilihat, kepemilikan dokumen lama, dan target seluruh tim. Jadi skrip ini aman
  dijalankan ulang.
- **Dua keadaan dihentikan, bukan diteruskan dengan peringatan:** nama akun yang kembar dengan orang lain
  (nama dipakai sebagai penanda pembuat dokumen &mdash; dua nama sama membuat dokumen keduanya saling
  terlihat), dan baris Master PIC yang sudah tertaut ke akun lain.
- Sesudah tersimpan, **tujuh syaratnya dibaca ulang dari database** dan dicetak satu per satu: akun aktif,
  akses properti, baris PIC aktif &amp; tertaut, daftarnya sendiri akan terisi, masuk papan Achievement,
  muncul di pilihan PIC Surat Penawaran, dan jumlah porsi target properti.
- Terakhir, **teks WA** berisi link, email, dan sandi awal dicetak siap disalin &mdash; sama dengan yang
  muncul di layar sesudah menambah user lewat menu.

---

## Fitur & Perbaikan — 13 November 2026

### Jadwal pembayaran SKP diuraikan sampai angka transfer

- Pada rincian bentuk **Per bulan**, tiap periode di bagian Grand Total dulu dicetak sebagai **satu nominal
  jadi**: &ldquo;Pembayaran Periode Pertama &hellip; dan Terakhir &hellip; Rp 51.282.000&rdquo;. Angkanya benar,
  tapi tidak bisa dicocokkan penyewa dengan apa pun di bagian A &mdash; di sana yang tertulis Rp 23.100.000 dan
  Rp 2.541.000 **per bulan**, sedangkan yang ditagih dua periode sekaligus. Selisihnya harus dihitung sendiri
  oleh yang membaca, dan tiap kali ada yang keliru, yang ditanyakan ke PIC adalah &ldquo;kenapa tagihannya lebih
  besar dari yang di surat&rdquo;.
- Sekarang kepalanya tetap nama periode berikut rentang tanggalnya, lalu di bawahnya komponennya dipecah
  sampai bertemu angka yang benar-benar ditransfer:

  > a. Pembayaran Periode Pertama (8 Nov. 2026 s.d 7 Des. 2026) dan Terakhir (8 Okt. 2027 s.d 7 Nov. 2027)
  > &nbsp;&nbsp;&nbsp;&ndash; Biaya Sewa &nbsp;Rp 46.200.000
  > &nbsp;&nbsp;&nbsp;&ndash; PPN 12% &nbsp;Rp 5.082.000
  > &nbsp;&nbsp;&nbsp;&ndash; Biaya Sewa + PPN &nbsp;**Rp 51.282.000**

- Listrik ikut terurai bila ditagih: &ndash; Biaya Sewa, &ndash; PPN 12%, &ndash; Biaya Listrik,
  &ndash; PPN Listrik 12%, lalu &ndash; Biaya Sewa + Listrik + PPN. Keterangan &ldquo;+ Biaya Listrik&rdquo;
  yang dulu menempel di judul periode tidak diperlukan lagi &mdash; listriknya sekarang punya barisnya sendiri
  berikut nominalnya.
- Angka komponennya **tidak ditebalkan**; hanya baris terakhir yang tebal. Kalau ketiganya sama tebal, mata
  menangkap tiga nominal setara dan surat yang tadinya memperjelas malah membingungkan.
- Sewa tanpa PPN dan tanpa listrik **tidak diurai** &mdash; komponennya cuma satu dan nilainya sama persis
  dengan totalnya, jadi barisnya tetap satu seperti dulu.
- Tabel rincian yang panjang kini **boleh terbelah antar halaman**, tapi tidak di tengah baris. Sebelumnya
  blok rinciannya wajib utuh, sehingga tambahan enam baris ini membuat seluruh tabel melompat ke halaman
  berikutnya dan halaman sebelumnya ditinggal separuh kosong. Uji ulang 40 dokumen terbit: jumlah halaman dan
  isinya tidak berubah satu pun.
- Berlaku di ketiganya sekaligus &mdash; **contoh surat** di formulir, **PDF**, dan **halaman tanda tangan
  client** &mdash; karena ketiganya merender badan surat yang sama. Tidak ada migrasi.
- **Halaman kedua tidak lagi tersisa separuh kosong.** Enam baris tambahan membuat tabel rincian tumpah
  sedikit ke halaman berikutnya, dan karena daftar Note selalu wajib mulai di halaman baru, sisa halaman itu
  menganggur hampir seluruhnya &mdash; surat dua halaman jadi tiga. Perapatan otomatis kini ikut merapatkan
  tabel rincian sejak tingkat pertama (padding barisnya, bukan ukuran hurufnya), sehingga rinciannya kembali
  muat di halaman pertama. Diuji pada dokumen yang tumpah: 3 halaman &rarr; **2 halaman**, terisi 85% / 51%.
- Perapatan ini juga membuat SKP lain yang selama ini sudah bergantung pada perapatan **tidak perlu lagi
  mengecilkan huruf** &mdash; merapatkan jarak baris jauh lebih tidak terasa daripada menyusutkan teksnya.

---

## Fitur & Perbaikan — 12 November 2026

### Rincian Pembayaran SKP punya bentuk kedua: "Per bulan"

- Rincian SKP selama ini cuma satu bentuk: daftar datar berisi nilai total. Benar angkanya, tapi tidak menjawab
  pertanyaan yang selalu ditanya penyewa kontrak panjang &mdash; **sebulan bayar berapa, dan di muka berapa**.
  Surat seperti *SKP Star Toys (1 Juli &ndash; 31 Desember 2026)* karena itu masih diketik di Excel.
- Sekarang bentuknya **dipilih per dokumen** di formulir SKP, bukan ditebak dari datanya. Pameran tiga hari
  tetap memakai bentuk **Ringkas** (bawaan, tidak berubah sama sekali); kontrak bulanan bisa memakai
  **Per bulan**, yang menyusun suratnya persis seperti kertasnya:
  A. Biaya Sewa Area (harga per m&sup2; per bulan &rarr; harga/bulan &rarr; PPN &rarr; per bulan setelah PPN
  &rarr; total N bulan), B. Jaminan Area, C. Biaya Listrik sebagai bagian tersendiri, lalu D. Grand Total
  berikut **jadwal pembayaran** (periode pertama &amp; terakhir di muka, sisanya per bulan).
- **Harga per m&sup2; per bulan** ikut tercetak berikut perkaliannya &mdash; &ldquo;Harga Sewa / Bulan
  (6 m&sup2; &times; Rp 500.000)&rdquo;. Diturunkan dari harga per bulan dibagi luas, bukan dari tarif
  tersimpan: pada kontrak berharga paket tarif tersimpan bukan harga per m&sup2; sama sekali.
- **Jadwal pembayarannya menyebut periodenya**, bukan sekadar nomor urut. Periodenya dihitung dari
  **tanggal kontrak**, bukan bulan kalender: sewa 08/11/2026 s.d 07/11/2027 berjalan dari tanggal 8 ke
  tanggal 7, sehingga periode pertamanya 08/11/2026 s.d 07/12/2026 &mdash; melintasi dua nama bulan.
  Menyebutnya &ldquo;November 2026&rdquo; membuat penyewa mengira tagihan berikutnya jatuh 1 Desember,
  padahal 8 Desember. Yang tercetak: &ldquo;Periode Pertama (8 Nov. 2026 s.d 7 Des. 2026) dan Terakhir
  (8 Okt. 2027 s.d 7 Nov. 2027)&rdquo;, lalu &ldquo;Periode Kedua s.d Kesebelas (8 Des. 2026 s.d 7 Okt. 2027)&rdquo;. Tanggalnya ditulis dengan nama bulan singkat dan hari tanpa nol di depan &mdash; satu baris memuat empat tanggal sekaligus, dan deretan angka di situ tidak terbaca.
- Kontrak yang memang mulai **tanggal 1** tetap ditulis nama bulannya &mdash; 01/11/2026 s.d 30/11/2026 persis
  sama dengan &ldquo;November 2026&rdquo;, dan nama bulan lebih enak dibaca.
- Penambahan bulannya dijepit ke hari terakhir bulan tujuan: 31 Januari + 1 bulan = 28/29 Februari, bukan
  3 Maret seperti yang dilakukan `strtotime` apa adanya. Tanggal jangkarnya tetap dipertahankan, jadi periode
  berikutnya kembali ke tanggal 31.
- Baris harga publish &amp; diskon tetap ikut tercetak pada bentuk baru &mdash; dokumen hasil nego tidak
  kehilangan keterangan diskonnya hanya karena bentuknya diganti.
- Security Deposit bisa diberi keterangan bebas, mis. &ldquo;sudah dibayarkan bulan Januari 2026&rdquo;.
  Centang *Sudah dibayarkan* tetap yang menentukan deposit ikut ditagih atau tidak; keterangan ini tulisan saja.
- Jumlah periode yang dibayar di muka bisa disetel (bawaan 2 untuk kontrak bulanan baru). Pilih
  *Jadwal tidak dicetak* bila term-nya diatur tersendiri di kontrak.
- Dokumen yang **sudah terbit tidak tersentuh**: bentuknya ikut dibekukan ke snapshot, dan dokumen lama tidak
  punya kuncinya sama sekali sehingga cetak ulangnya tetap sama persis seperti saat diserahkan ke client.
- Butuh migrasi: `php db_migrate.php` (114 &mdash; kolom `rincian_gaya`, `dp_periode`, `deposit_note`).

### Template Surat Penawaran bisa diubah semua peran

- Sebelumnya hanya administrasi &amp; asst_manager (plus satu sales lewat izin per-orang). Sekarang sales,
  finance, supervisor, dan viewer ikut mendapat **Kelola Template Penawaran** &mdash; template surat adalah
  alat kerja harian tim, bukan pengaturan sistem.
- Dua izin sekaligus, karena halaman daftarnya di balik `view_master` sementara tombol tambah/simpan/duplikat
  di balik `manage_offer_templates`. Memberi yang kedua saja membuat orang punya wewenang tanpa punya pintu.
- Bisa dibatalkan kapan saja tanpa migrasi: hilangkan centangnya di **Admin &rsaquo; Hak Akses**.
- Butuh migrasi: `php db_migrate.php` (113).

### Nama PT di kolom tanda tangan tidak lagi pecah dua baris

- &ldquo;PT. Wulandari Bangun Laksana, Tbk.&rdquo; tercetak terputus jadi dua baris di Surat Penawaran
  (termasuk template Sewa Gudang) dan di Surat Konfirmasi Sewa Gudang. Lebar kolomnya 22% = 39,2 mm, padahal
  namanya butuh 54,2 mm (Helvetica 11px) dan 58,4 mm (Carlito 11pt) &mdash; diukur langsung dari mesin cetak
  PDF-nya, bukan dikira-kira.
- Kolom dilebarkan ke 34% dan 36%. Keterangan &ldquo;Ditandatangani elektronik &hellip;&rdquo; di kolom kanan
  yang juga terpotong ikut jadi satu baris.
- SKP dan Form Utilities sengaja tidak ikut: kolom pertamanya cuma berbunyi &ldquo;Dibuat Oleh,&rdquo; yang
  tidak pernah pecah, dan melebarkannya justru menggeser blok tanda tangan yang sudah pas.

---

## Fitur & Perbaikan — 9 Oktober 2026

### Peran di luar daftar tidak lagi kehilangan izinnya saat Role & Permission disimpan

- Menekan **Simpan** di halaman Role & Permission menghapus seluruh baris izin selain `superadmin`, lalu
  mengisinya kembali **hanya** untuk lima peran yang tampil di layar (supervisor, sales, finance, administrasi,
  viewer). Peran di luar lima itu &mdash; mis. peran buatan sendiri &mdash; kehilangan **seluruh** izinnya,
  diam-diam, tanpa pernah muncul di halaman tersebut.
- Diuji pada data yang sama: cara lama membuat peran khusus turun dari 3 izin menjadi **0**; sekarang tetap 3,
  sementara peran yang memang diedit tetap tersimpan benar.
- Yang dikosongkan sekarang hanya peran yang benar-benar ada di layar itu.

### Batas jumlah baris tidak lagi menyembunyikan data diam-diam

- Daftar pengajuan memotong di 1000 baris per modul dan Riwayat di 200 baris &mdash; keduanya **tanpa
  pemberitahuan**. Itu persis penyebab Gudang pernah hilang sama sekali: datanya ada, hanya terpotong, dan tidak
  ada satu pun tanda bahwa yang tampil belum lengkap.
- Sekarang pemotongannya terdeteksi dan **dikatakan**: judul golongan yang terpotong diberi label merah
  "hanya 1000 teratas — masih ada lagi, persempit dengan pencarian", dan Riwayat memberi tahu bila hanya
  200 terbaru yang tampil.

### Total Biaya Sewa bisa diisi langsung saat revisi

- Dokumen perpanjangan yang dibuka untuk revisi sudah bisa diubah masa sewa dan tarifnya, tetapi **Total Biaya
  Sewa** masih kolom mati. Padahal harga akhir sering hasil nego &mdash; bukan tarif &times; luas &times; hari &mdash;
  dan satu-satunya tempat mengetiknya ada di form transaksi, yang justru tidak lagi tampil di daftar saat
  dokumennya sedang direvisi. Jalannya buntu.
- Sekarang ada kotak **Total Biaya Sewa (kosongkan = hitung otomatis)** tepat di bawah tarif. Dikosongkan berarti
  sistem yang menghitung; diisi berarti angka itu yang dipakai dan disimpan sebagai nilai kesepakatan. Hitungan
  otomatisnya tetap tersimpan terpisah sebagai pembanding, dan pesan setelah simpan menyebut keduanya bila beda.
- Mengosongkan kotak itu kembali melepas nilai manualnya &mdash; kembali ke hitungan sistem.

### Override Aktual tidak lagi tertinggal dari nilai kontrak

- Saat nominal **per bulan** disesuaikan di form transaksi, nilai kontrak dihitung ulang dari jumlah alokasi
  tetapi kotak **Override Aktual** dibiarkan menyimpan angka lama. Akibatnya satu kontrak punya dua angka:
  daftar Exhibition/Media/Gudang menampilkan nilai kontrak, form Edit menampilkan override yang sudah usang.
- Bahayanya bukan sekadar beda tampilan: `transaction_update()` memakai isi kotak override sebagai nilai
  kontrak, dan form Edit mengisi kotak itu dari kolom yang usang &mdash; jadi membuka lalu menyimpan transaksi
  tanpa menyentuh nominal per bulan akan mengembalikan angka lama dan menurunkan nilai kontraknya diam-diam.
- Keduanya kini disamakan di kedua jalur (transaksi baru & pengeditan), sama seperti yang sudah dilakukan
  override alokasi per bulan di halaman Detail Alokasi.
- Skrip `scripts/cek_override_vs_final.php` mendaftar transaksi yang sudah terlanjur melenceng dan bisa
  menyamakannya. Patokannya jumlah alokasi &mdash; baris yang alokasinya juga tidak cocok dilewati, tidak ditebak.

---


### Form Pengajuan Hapus Data

Data yang salah input tidak lagi dihapus sepihak. PIC mengajukan lewat menu **Pengajuan Hapus Data**,
pemutus (bawaan: Manager, bisa disetel per properti) menyetujui atau menolak, dan semuanya tercatat.

- **Persetujuan pemutus langsung menghapus** &mdash; tidak menunggu superadmin menekan tombol kedua.
  Langkah itu tidak menambah pengamanan apa pun: keputusannya sudah diambil, yang tersisa hanya penundaan.
  Pengamanannya dipindah ke arah sebaliknya, yaitu tombol Pulihkan.
- **Tombol Pulihkan.** Penghapusan hanya penandaan &mdash; barisnya tidak pernah dibuang &mdash; jadi dokumen,
  transaksi dan alokasi income bisa dikembalikan utuh oleh pemutus atau superadmin. Income yang kembali tetap
  mengikuti aturan alur: dokumen yang belum ditandatangani client menunggu TTD dulu.
- **Beberapa dokumen dalam satu pengajuan.** Barisnya tetap satu per dokumen supaya rekap per PIC tetap
  menghitung dokumen, tetapi diikat satu nomor batch sehingga pemutus memutuskannya sekali. Formulirnya
  menampilkan total nilai yang akan hilang dari income sebelum dikirim.
- **Lencana angka di sidebar** untuk pemutus, plus tautan pengingat WhatsApp bagi pengaju &mdash; sebelumnya
  pengajuan bisa menggantung berhari-hari karena pemutus hanya tahu kalau membuka menunya.
- **PIC hanya bisa mengajukan dokumen atas namanya sendiri.** Patokannya PIC, bukan siapa yang mengetik:
  yang dihapus adalah income milik seseorang, jadi dia yang berhak memintanya hilang.
- **Rekap pengajuan per PIC** dihitung dari jenis alasan yang dipilih (dobel / salah input / client batal),
  terlihat oleh semua orang &mdash; termasuk kolom Ditolak, karena pengajuan yang sering ditolak berarti
  alasannya kurang kuat, bukan datanya yang salah.
- Penghapusan satu batch dibungkus satu transaksi basis data: kalau satu dokumen gagal, tidak ada yang
  terhapus separuh. *(migrasi 070, 071, 072)*
- **Nilai dokumen diperbaiki.** Daftar pilihan sempat menampilkan "Rp 0" dan unit "-" untuk hampir semua dokumen:
  nilainya diambil dari kolom di tabel dokumen, padahal dokumen perpanjangan dan dokumen dari Surat Penawaran
  menyimpannya di transaksi / penawarannya. Sekarang dibaca berurutan dari transaksi → dokumen → penawaran, dan
  untuk Penawaran Paket **dijumlahkan dari seluruh transaksi komponennya**. Pengajuan lama ikut diperbaiki. *(migrasi 073)*
- **Tampilan dibuat lebih nyaman dibaca:** baris alat (pencarian, saringan modul, jumlah) jadi satu bar
  bernada lembut; daftar diberi ruang gulir yang lega dengan pemisah golongan yang menempel di atas saat
  digulir; baris yang dicentang disorot dan diberi garis merah di tepi kiri supaya pilihan tetap terlihat
  saat menggulir jauh; ringkasan pilihan jadi kotak berwarna &mdash; merah hanya bila income memang berkurang,
  netral bila tidak; dan tombol kirim dipisah garis sebagai kaki formulir.
- **Dua formulir sebelumnya menumpuk selebar panel** karena memakai kelas `grid2` yang tidak pernah ada di
  stylesheet. Sekarang memakai grid yang benar-benar didefinisikan, dan ikut menyempit jadi satu kolom di HP.
- **Gudang & Media sempat hilang sama sekali dari daftar.** Semua modul berbagi satu batas 500 baris yang
  diurut dari ID terbesar, sedangkan ID Gudang justru yang paling lama &mdash; ratusan transaksi Exhibition yang
  lebih baru menenggelamkannya. Diuji pada data yang sama: cara lama mengembalikan 500 baris yang **seluruhnya**
  Exhibition (Gudang 0, Media 0); sekarang tiap modul diambil terpisah dengan batasnya sendiri.
- **Daftar dipisah bergolong dan diurut menaik:** dokumen SKP/SKS/FU dulu, lalu Exhibition, Media, dan Gudang
  menurut ID transaksinya, masing-masing dari terkecil ke terbesar. Pemisahnya bertahan saat kolom diurutkan
  (pengurutan berlaku di dalam golongan), dan judul golongan ikut hilang saat isinya tersaring habis.
- **Transaksi tanpa dokumen kini bisa diajukan juga.** Sebelumnya pengajuan selalu menunjuk sebuah SKP/SKS/FU,
  padahal sebagian besar data yang perlu dihapus justru transaksi yang diinput langsung dari menu
  Exhibition / Media / Gudang dan tidak pernah dibuatkan dokumennya. Akibatnya **seluruh Gudang tidak bisa
  diajukan sama sekali**, dan dari ratusan transaksi Exhibition hanya puluhan yang muncul. Sekarang keduanya
  tampil dalam satu daftar: baris berdokumen memakai nomor SKP-nya, baris tanpa dokumen memakai nomor
  transaksinya dan diberi label **Tanpa dokumen**. Menyetujui, menghapus, dan memulihkan bekerja sama untuk
  kedua jenis. *(migrasi 075)*
- **Nilai kontrak dan income dibedakan.** Daftar sempat memperingatkan "Rp 14.560.000 akan hilang dari income"
  untuk dokumen berstatus Draft &mdash; padahal dokumen yang belum ditandatangani client belum pernah masuk laporan,
  jadi menghapusnya tidak memotong income siapa pun. Sekarang ada dua kolom: **Nilai Kontrak** dan **Income Berjalan**
  (dibaca dari baris alokasi yang benar-benar ada, bukan dari nilai dokumen). Ringkasan, konfirmasi, pesan hasil,
  riwayat dan kartu dashboard semuanya memakai angka yang kedua. *(migrasi 074)*
- **Kolom Modul + saringan Exhibition / Media / Gudang** pada daftar dokumen, lengkap dengan jumlah per modul.
- **Kepemilikan dokumen mengikuti pemilik income.** Sebelumnya hanya `pic_name` di baris dokumen yang dicocokkan,
  padahal banyak dokumen dibiarkan kosong dan pemilik income sesungguhnya ada di transaksinya &mdash; akibatnya
  sebagian besar transaksi seseorang tidak pernah muncul di daftar yang bisa dia ajukan. Sekarang dicocokkan ke
  PIC dokumen **atau** PIC transaksinya.
- **Rekap per PIC diganti grafik ringkas:** satu kalimat "siapa paling sering dan karena apa", batang bertumpuk
  per PIC yang dipecah menurut jenis alasan, dan tabel angka lengkapnya tinggal dibuka bila perlu.
- **Tampilan dirapikan:** ringkasan angka + rekap per PIC naik ke paling atas sebagai dashboard kecil, daftar
  dokumen jadi tabel berkolom yang bisa **dicari dan diurutkan** (dengan "pilih semua yang tampil"), dan Riwayat
  turun ke paling bawah dengan pencarian sendiri.

---

## Fitur & Perbaikan — 8 Oktober 2026

### Revisi perpanjangan benar-benar bisa direvisi

- **Masa sewa dan harga kini diisi langsung di formulir SKP** pada dokumen perpanjangan (dokumen yang bersumber transaksi, tanpa Surat Penawaran). Sebelumnya keduanya hanya kolom mati: dokumen yang dikembalikan untuk revisi tidak bisa diubah justru pada dua hal yang paling sering diminta berubah.
- Kolomnya muncul hanya selama dokumen berstatus **Draft** atau **Ditolak/Dikembalikan**, dan hanya untuk **PIC dokumen itu sendiri**. Begitu masuk approval (Submitted/Disetujui) atau sudah ditandatangani client, kolomnya kembali mati.
- Saat disimpan, nilai kontrak **dihitung ulang oleh mesin hitung aplikasi** (tarif × luas/slot/titik × hari, atau per bulan sesuai jenis harga), lalu ditulis ke transaksinya dan ke salinan periode di dokumen SKP — sehingga surat dan kontrak tidak lagi bisa menyebut dua angka berbeda.
- **Override nilai manual yang lama otomatis dilepas** ketika harga diubah. Selama override masih terpasang, harga baru tidak akan terlihat sama sekali pada nilai kontrak.
- Income tetap mengikuti aturan alur: **tidak masuk laporan sampai client menandatangani**. Transaksi lama (sebelum aturan tanda tangan berlaku) alokasinya diperbarui mengikuti angka baru, bukan ditinggal usang.
- Dokumen **Paket** tidak bisa disunting dari sini — tarif tiap komponen berbeda, jadi diarahkan ke halaman Alokasi/transaksi komponennya.

---

## Fitur & Perbaikan — 2 Oktober 2026

### Master data sebagai acuan proyeksi

- **Potensi Bulanan dihitung otomatis** dan tidak bisa diketik lagi: Exhibition = tarif/hari/m² × luas × 30, Gudang = tarif/m² × luas, Media = tarif × qty (× slot × 30 hari, menurut jenis harga). Master adalah angka proyeksi; realisasi tetap dari transaksi dan harga negosiasi sales tidak tersentuh.
- **Tarif Gudang kini selalu per m² per bulan** ("Tarif per m² / Bulan"). Sebelumnya kolom "Rate Bulanan" diisi dua arti — sebagian per m², sebagian total sebulan. 33 unit yang berisi total dikonversi sekali (total ÷ luas); potensinya tetap, kecuali Guda-UG dan P402B yang sebelumnya 0. *(migrasi 056)*
- Isian otomatis transaksi & SKP Gudang memakai luas × tarif/m² (tetap boleh diubah).
- **Lantai baku per properti** — Lantai Exhibition dan Lokasi Gudang dipilih dari daftar (E-Walk LG–SF, Pentacity sampai P5), dikelola di Kelola Opsi Dropdown → Lantai. Keterangan posisi ditulis di kolom nama. *(migrasi 055)*
- Tarif per m² yang tak wajar (Gudang > Rp500 ribu/bulan, Exhibition > Rp1 juta/hari) diberi peringatan — kemungkinan yang diketik adalah total sewa.
- Daftar master menampilkan label yang mudah dibaca, bukan nama kolom basis data.

### Notifikasi "data master perlu diperbaiki" di Dashboard

- Untuk pengelola master: daftar unit yang salah isi dan berpengaruh ke proyeksi — tarif kosong / tak wajar / berbeda dari acuan, luas kosong, slot atau qty Media keliru, potensi tak sesuai rumus, lantai/tipe unit di luar daftar baku, dan porsi target PIC yang jumlahnya bukan 100%. Tiap unit langsung tertaut ke form edit-nya.

### Pilihan periode Executive Summary & Simulasi Komisi

- Bulan-bulan 2026 kembali bisa dipilih. Sebelumnya daftar hanya berisi 36 bulan terjauh ke depan (sampai 2030, akibat kontrak panjang), sehingga bulan lalu — yang dicari untuk laporan dan komisi — tak tersedia.

---

## Fitur & Perbaikan — 22 September 2026

### Surat Penawaran: dua cara persetujuan customer

- **Opsi A (tetap seperti sebelumnya).** Tautan dikirim ke customer, customer meninjau lalu menandatangani langsung di layar.
- **Opsi B (baru).** Untuk customer yang lebih suka menandatangani di berkasnya sendiri: surat dikirim/dicetak, customer menandatangani, lalu sales **mengunggah kembali PDF** (atau foto/scan) yang sudah ber-TTD di halaman penawaran. Hasil akhirnya sama dengan Opsi A — penawaran menjadi **DEAL**, nilainya dikunci lewat snapshot, dan bisa langsung dilanjutkan ke SKP.
- Pengaman: hanya penawaran bernomor yang belum DEAL/batal; berkas pdf/jpg/png/webp maksimal 8 MB tersimpan di `public/uploads/offer`; tercatat di Activity Log sebagai `customer_sign_wet`; memakai hak **Kelola Surat Penawaran** yang sudah ada. *(migrasi 043: kolom `sign_method` & `signed_doc_path`)*

### Ruang tanda tangan pada PDF Surat Penawaran & SKP

- Dokumen yang dicetak sebelumnya tidak menyediakan tempat menandatangani — nama penanggung jawab menempel tepat di bawah kata "Menyetujui". Sekarang tersedia **ruang 20 mm bergaris** di atas nama, pada Surat Penawaran maupun SKP/SKS.
- Dokumen yang sudah ditandatangani elektronik tidak berubah: gambar tanda tangan beserta keterangan waktunya tetap tampil.

### Bukti Transfer pindah dari SKP ke Permintaan Kontrak

- Urutan di lapangan adalah **SKP terbit → klien membayar → bukti transfer masuk → berkas ke Legal**, sedangkan sistem menuntut bukti transfer lebih dulu. Lampiran wajib SKP kini tinggal **Scan KTP** dan **Scan NPWP**.
- Bukti transfer diunggah di **Permintaan Kontrak** dan menjadi **syarat sebelum formulir ditandai terkirim ke Legal** — tanpa bukti, perubahan tetap tersimpan sebagai draft disertai pesan yang jelas. Berkasnya disimpan sebagai lampiran SKP terkait supaya Legal tetap menerima satu berkas utuh.

### Perbaikan lain

- **Nominal DP / Deposit Rp 0 tidak lagi tertimpa.** Nilai nol yang disengaja sebelumnya tidak bisa dibedakan dari "belum diisi", sehingga terisi ulang oleh hitungan otomatis begitu penawaran dibuka untuk revisi.
- **Tombol "Perpanjang" di daftar transaksi.** Membuat periode lanjutan dari kontrak berjalan lalu langsung membuka formulir SKP perpanjangan (Status Sewa otomatis "Perpanjangan").
- **Scan surat ber-TTD bisa dibuka** lewat penyaji berkas aman (`secure_file`) — folder `uploads/offer` ikut masuk daftar yang diizinkan.

---
## Perbaikan — 27 Agustus 2026

### Transaksi tanpa tanggal ikut terhitung di pencapaian PIC

- **Temuan.** Achievement Juni 2026 Evan terbaca Rp 337.858.267, sedangkan file operasional Rp 334.080.357. Selisih Rp 3.777.910 berasal dari **transaksi #914 (P502, gudang)** yang tersimpan dengan `start_date`/`end_date` = `0000-00-00`. Alokasinya tetap terbentuk — memakai tanggal input (2 Juni 2026) — sehingga nilainya ikut dihitung padahal transaksinya tidak punya periode kontrak.
- **Penyebab.** `transaction_save`/`transaction_update` tidak memvalidasi tanggal di sisi server; atribut `required` di form bisa terlewat. String kosong tersimpan sebagai `0000-00-00` (MySQL non-strict), lalu `AllocationService` membaca string kosong sebagai "hari ini".
- **Perbaikan.** Tanggal mulai kini wajib valid dan tanggal selesai tidak boleh mendahuluinya — transaksi ditolak dengan pesan yang jelas dan tidak ada baris rusak yang tersimpan. `AllocationService::preview()` juga menolak tanggal kosong/`0000-00-00` sebagai penjagaan lapis kedua.
- **Pemeriksaan berkala.** `scripts/audit/cek_integritas.sql` — enam pemeriksaan (tanggal kosong, alokasi di luar periode, alokasi yatim, alokasi milik transaksi terhapus, jumlah alokasi ≠ nilai transaksi, tanggal terbalik). Selain #914, data lain bersih.
- **Tindakan data.** Transaksi #914 perlu dihapus lewat menu Gudang (hak Superadmin) — penghapusan otomatis membuang alokasinya. Setelah itu Juni Evan menjadi Rp 334.080.358, cocok dengan file operasional.

---

## Fitur — 15 Agustus 2026

### Menu baru: Laporan Stock counter (replika form kertas, bisa diisi dari HP)

- **Menu "Laporan Stock"** (grup Input) — mencatat stock counter brand **TRISET / WATCHOUT / TRISET KIDS** persis seperti form kertasnya: judul, baris brand ber-coret, Nama Counter, Periode, tipe "NORMAL"/"DISCOUNT", Barang Datang, Retur, Terjual, Discount, Stock Akhir, sampai baris **GRAND TOTAL**.
- **Kolom tabel** sesuai urutan yang dipakai counter: ARTIKEL, WARNA, **36–41**, STOCK AWAL, STOCK AKHIR, HARGA, KETERANGAN. Tersedia **baris grup** (TE / TF / TQ / TZ) dengan satu kolom panjang di kanannya untuk keterangan kelompok artikel.
- **Lembarnya berupa kanvas**: kertas bisa **dicubit untuk zoom** dan **digeser**, jadi tetap berbentuk kertas walau dibuka di HP. Mengisinya lewat panel besar di bawah layar (bukan mengetik di sel kecil).
- **Hitungan stok mengikuti kertas**: stock awal = jumlah turus semua ukuran; tiap penjualan mencoret satu turus dan menulis tanggalnya (merah); **stock akhir dihitung otomatis** (awal − laku), begitu pula Terjual & Stock Akhir di kepala laporan. Turus tidak bisa dikurangi di bawah jumlah yang sudah laku, dan ukuran yang habis tidak bisa dijual lagi.
- Tersedia **versi cetak** (`?r=stock_sheet&id=…&print=1`) berukuran A4 tanpa kerangka aplikasi. *(migrasi 042; hak akses baru: **Lihat Laporan Stock** & **Isi Laporan Stock** — atur di Role & Permission)*

---

## Dokumentasi — 28 Juni 2026

### User Guide PDF per peran (Sales / Manager / Superadmin)

- **Tiga panduan penggunaan CLARA** dibuat sesuai peran: **Sales** (alur Penawaran→SKP→Kontrak, pantau data sendiri), **Manajer** (approve SKP/kontrak Legal, pengawasan tim, ringkasan eksekutif), **Superadmin** (pengguna & hak akses, audit, master data, konfigurasi). Setiap PDF berisi **screenshot asli aplikasi** (tampilan desktop + HP berdampingan) dan langkah ber-ilustrasi.
- Naskah sumber di `docs/PANDUAN_*.md`; PDF dibangkitkan ulang via `scripts/build_userguide.js` (+ `userguide_screenshot.js`). Tersedia juga skill internal `/userguide` untuk membuat/audit/update guide.
- PDF jadi disimpan terpisah (di luar repo), bukan bagian aplikasi.

---

## Version 4.25 — 27 Juni 2026

### Hardening keamanan (hasil pentest white-box)

Audit menyeluruh (kode + uji HTTP langsung) menemukan & menutup 8 temuan. Tidak ada SQL injection/RCE/path-traversal yang ditemukan; perbaikan fokus pada eksposur berkas, kontrol akses, dan kebersihan token.

- **[H1] Skrip maintenance tidak lagi bisa dipanggil via web.** `db_migrate.php`, `db_check.php`, `migrate.php` sebelumnya bisa di-hit lewat HTTP (memicu DDL ke DB tanpa login). Kini ditolak (guard `PHP_SAPI==='cli'` + blok `.htaccess`); tetap jalan dari command line.
- **[H2] Berkas unggahan (KTP/NPWP/akta/surat-kuasa/TTD basah) tidak lagi world-readable.** Dulu bisa diunduh siapa pun via URL `/uploads/...`. Kini disajikan lewat route `?r=file` yang mewajibkan **sesi login** atau **share_token Legal yang sah** dan **dibatasi ke berkas milik token tsb**; akses langsung HTTP diblok total.
- **[H3] Link tanda tangan SKP & Penawaran kini kedaluwarsa (30 hari).** Sebelumnya berlaku selamanya → link bocor memaparkan PII/harga permanen. Halaman validasi QR sengaja tetap permanen (sebagai bukti). *(migrasi 040)*
- **[M1] Kelola Master Referrer (no. rekening komisi) kini wajib `manage_master`** — sebelumnya cukup izin baca.
- **[M2] Stored-XSS dropdown** input transaksi & penawaran ditutup (`json_encode` HEX-flag + escape `innerHTML`).
- **[M3] Buka link TTD Penawaran tidak lagi mengubah status** (draft→sent) saat GET — promosi dipindah ke proses tanda tangan (POST), mencegah crawler/prefetch merusak metrik.
- **[M4] Form periode reward** kini berproteksi CSRF.
- **[Low] Token TV Display dirotasi** ke nilai acak kuat — **perlu update URL display TV** dengan token baru.

---

## Version 4.24 — 24 Juni 2026

### Penawaran PAKET (bundling Exhibition + Media)

- **Satu Surat Penawaran kini bisa memuat beberapa komponen** (multi-booth dan/atau multi-titik media) dengan **harga sendiri-sendiri per komponen** dan **periode yang sama**. Centang "Penawaran Paket" lalu **+ Tambah komponen**.
- **1 surat → 1 TTD → 1 SKP Paket**. Dokumen (Surat Penawaran, halaman TTD, SKP) **mengitemkan tiap komponen** + total paket.
- Saat **SKP Paket di-approve**, sistem menerbitkan **transaksi terpisah per komponen** (Exhibition & Media masing-masing, segmen + recurring sendiri) → laporan tiap segmen tetap akurat. Di metrik **jumlah deal**, satu paket **dihitung 1 deal** (bukan N).
- **Cek bentrok slot:** unit/titik yang sudah dipakai penawaran aktif lain pada periode bertumpukan otomatis ditolak (cegah dobel-booking).
- **Batal sebagian:** satu komponen paket bisa dibatalkan tanpa membatalkan yang lain — **wajib alasan & hanya oleh manajer** (tercatat di audit). Komponen lain tetap berjalan.

---

## Version 4.23 — 15 Juni 2026

### SKP — kelengkapan identitas & lampiran (KTP, NPWP, SIUP)

- Saat buat SKP/SKS, **Nomor KTP Penanggung Jawab dan Nomor NPWP kini wajib diisi** sebelum bisa submit approval.
- **SIUP** ditambahkan (No. + scan) sebagai data **opsional** — nomor & scan tersimpan ke Master Client (auto-prefill SKP berikutnya, bisa pakai-ulang scan).
- **PDF SKP/SKS** kini menuliskan **No. KTP, No. NPWP, dan No. SIUP** di bagian "Lampiran Dokumen" (sebelumnya hanya nama berkas). Tampil juga di halaman tanda tangan customer.

## Version 4.22 — 15 Juni 2026

### Kontrol — kunci nilai transaksi yang sudah ber-SKP (offer-first)

- Transaksi yang **terbit dari SKP/SKS yang sudah disetujui & ditandatangani** kini **terkunci nilainya**: harga, tanggal, unit, luas, recurring, override, dan alokasi bulanan **tidak bisa diubah** lagi (di form maupun via override per-bulan) agar selalu **sama dengan dokumen bertanda tangan**.
- Yang masih boleh diperbaiki: **PIC, Referrer, No. Invoice, Catatan** (administratif).
- Halaman Edit menampilkan **banner kunci** + tombol "Edit (PIC/Invoice/Catatan)"; penegakan utama di **server** (bukan sekadar form), jadi tak bisa ditembus dari sisi tampilan. Semua perubahan tetap **ter-audit**.
- Untuk mengubah nilai, dokumen SKP/SKS harus direvisi/dibatalkan dulu (alur resmi).

## Version 4.21 — 15 Juni 2026

### PDF surat 1-ketuk, sama persis di HP & PC (server-side mPDF)

- **Surat Penawaran, SKP/SKS, dan Formulir Permintaan Kontrak** kini diunduh sebagai **PDF asli** langsung dari tombol "PDF" — tak perlu lagi lewat dialog cetak browser & memilih "Simpan sebagai PDF".
- **Kop surat (header & footer) berulang rapi di setiap halaman**, identik di HP maupun PC. Sebelumnya cetak dari HP (Chrome Android) sering merusak posisi kop / memotong halaman; sekarang dirender di server sehingga konsisten di semua perangkat.
- **QR validasi** ikut tercetak tajam di PDF. Lampiran gambar (KTP/NPWP/Bukti Transfer) tersisip otomatis ke PDF Permintaan Kontrak.
- **Kop menyentuh tepi kertas (full-bleed)** & ukuran tepat A4.
- **Teks rata kiri-kanan (justify)** pada paragraf & ketentuan di semua surat — tampak lebih rapi/profesional.
- **SKP/SKS** — kolom tanda tangan (Dibuat / Mengetahui / Menyetujui) kini **berjajar rapi** dan penomoran **Note** lurus.
- **Tombol "Bagikan PDF" di HP** — di daftar Penawaran & SKP mobile, sekali ketuk langsung membuka share sheet HP (WhatsApp/Email/dll) dengan file PDF terlampir; otomatis fallback ke unduh bila perangkat tak mendukung.
- Pratinjau lama (mode cetak browser) tetap tersedia bila diperlukan melalui `&html=1`.

> Catatan teknis: PDF memakai mesin **mPDF** (PHP) dengan font **DejaVu Sans** (sans-serif standar; pengganti Inter/Arial yang dipakai di layar).

## Version 4.20 — 14 Juni 2026

### Mobile/PWA — penyelesaian Fase 2 + 3 (form, aksi, teknis PWA)

- **Menu akun di HP** — topbar mobile kini punya menu akun: **Tanda Tangan Saya**, Ganti Password, Tampilan Desktop, Logout (sebelumnya tak ada akses akun dari HP).
- **Form & aksi nyaman di HP** — form Penawaran, SKP/SKS, dan Permintaan Kontrak ber-tombol aksi full-width yang mudah disentuh; daftar Kontrak jadi kartu bertumpuk di layar kecil.
- **Foto langsung untuk lampiran** — input unggah Scan TTD basah & dokumen kontrak memakai `image/*` sehingga opsi **kamera** muncul di HP (tetap bisa PDF/galeri).
- **Preview surat pas layar HP** — Surat Penawaran, SKP/SKS, dan Formulir Kontrak otomatis diskalakan agar muat lebar layar saat dipratinjau di HP (hasil cetak/PDF tidak berubah).
- **PWA** — manifest dapat **shortcut "Buat Penawaran" & "Daftar Penawaran"** (tekan-lama ikon app); service worker di-bump versi agar aset terbaru terambil bersih. Halaman dinamis tetap tidak pernah di-cache.

### Mobile/PWA menyesuaikan pipeline offer-first & per-sales (Fase 0 + 1)

- **Visibilitas per-sales di mobile** — beranda HP role *sales* tak lagi menampilkan angka agregat lintas-sales; bila akun belum tertaut PIC, tampil beranda pribadi kosong (bukan total properti). Daftar transaksi mobile difilter hanya milik sales tersebut.
- **Offer-first di mobile** — titik masuk sales kini **Penawaran**, bukan input transaksi langsung. Quick-action beranda & tombol tambah jadi "Buat Penawaran" saat mode offer-first aktif.
- **Tab "Penawaran" di bottom-nav** — navigasi bawah HP punya tab Penawaran baru.
- **Daftar Penawaran mobile** — kartu ringkas dengan tab On Going/Deal/Tidak Deal (+ jumlah), filter modul (Exhibition/Media/Gudang), buka preview untuk aksi Buat SKP/Tutup/PDF.
- **Daftar SKP/SKS mobile** — kartu dengan filter status & modul, aksi Edit/Lihat/PDF/Scan TTD. Toggle cepat **Penawaran ↔ SKP/SKS** di kedua halaman.

## Version 4.19 — 13 Juni 2026

### Isi Surat Penawaran lebih rapi & jelas

- **Tabel Rincian Biaya** — biaya kini disajikan dalam tabel: sewa/bulan, masa sewa, subtotal, **PPN 12%**, total setelah PPN, security deposit, dan **Grand Total** — tidak lagi berserak di paragraf.
- **Durasi nyata** — "Masa sewa" menampilkan durasi sebenarnya (mis. *7 hari*, atau *6 bulan · 184 hari*), tidak lagi memaksa "1 bulan" untuk sewa harian.
- **Masa berlaku penawaran** — ditambah label *"Penawaran berlaku s/d <tanggal>"* (14 hari sejak tanggal penawaran).
- **Kontak rapi** — bila email/WA PIC kosong, otomatis pakai kontak kantor; tidak ada lagi tanda "‑" kosong di bagian pembayaran/penutup.
- Bagian tanda tangan dijaga tidak terpotong antar-halaman.

## Version 4.18 — 13 Juni 2026

### Tampilan — Kop Surat (Letterhead) di semua surat

- **Background kop surat A4** — Surat Penawaran dan SKP/SKS kini memakai **kop surat resmi e-Walk × Pentacity** (header logo + footer alamat) sebagai latar A4 penuh. Logo & garis lama dihapus karena sudah menyatu di kop; isi surat ditempatkan rapi di area tengah kosong. Tampil sama di layar maupun saat dicetak/PDF.

## Version 4.17 — 13 Juni 2026

### Fitur Baru — Tanda Tangan QR & Validasi Dokumen

- **Tanda Tangan Saya** (menu *Akun*) — sales & manager mengunggah gambar tanda tangan (PNG/JPG, maks 2 MB) sekali di akun masing-masing.
- **QR di PDF, bukan gambar TTD** — pada PDF SKP/SKS, blok **"Dibuat Oleh" (sales)** dan **"Mengetahui" (manager)** kini tampil sebagai **QR code**, sehingga tanda tangan tidak mudah dijiplak dari dokumen.
- **Validasi via scan** — memindai QR membuka halaman publik yang menampilkan **"✅ DOKUMEN SAH"** beserta nomor dokumen, penyewa, nilai, siapa membuat & menyetujui + waktunya, status TTD customer, dan penanda **"TTD terdaftar ✓"**. Token tak dikenal → **"✕ DOKUMEN TIDAK VALID"**. TTD customer tetap berupa tanda tangan tangan (kanvas) seperti sebelumnya.

## Version 4.16 — 13 Juni 2026

### Penyempurnaan — Surat Penawaran setara Input Transaksi

Form Surat Penawaran kini memakai **mesin perhitungan & kontrol recurring yang sama** dengan form Input Transaksi, agar nilai penawaran konsisten dengan transaksi yang terbit nanti.

- **Mesin pricing** — total dihitung otomatis dari **Pricing Type** (`daily_area` = rate × luas × hari, `daily_slot` = rate × slot × hari, `daily_point` = rate × hari, `monthly`/`fixed` = rate), dengan tombol **Kalkulasi Total** + ringkasan hari/bulan. **Harga / Bulan** kini turunan otomatis (total ÷ masa kontrak), tidak diinput manual.
- **Harga Nego Final (override)** — bila ada diskon/nego, isi nominal final yang menimpa hasil kalkulasi (format ribuan otomatis).
- **Pengakuan & Recurring** — sales menentukan **Metode Pengakuan** (Sekaligus/anchor atau **Spread per Bulan**), **Pengakuan per Siklus**, dan menandai **Diakui Recurring** langsung di penawaran. Nilai ini **diteruskan ke transaksi** saat konfirmasi disetujui — sebelumnya recurring selalu ditebak sistem & flag recurring tidak pernah ikut tertandai.
- **Jumlah Slot** (khusus Media) muncul otomatis untuk media berbasis slot (TVC/LED).
- **Referral** — field referral (komisi 1%) ikut di penawaran dan diteruskan ke transaksi.
- **Cek overlap unit** — peringatan otomatis bila unit sudah punya transaksi yang bertabrakan tanggal, sejak tahap penawaran.
- **Preview spread per bulan** — saat metode Spread, klik *Kalkulasi Total* menampilkan rincian nilai **tiap bulan** (mis. Ags 2026 … Jan 2027) sebelum disimpan. Field harga nego diberi keterangan **(override)** agar jelas fungsinya menimpa hasil kalkulasi.
- **Pilih PIC mana yang tampil di penawaran** — di **Master PIC** ada opsi *Tampil di pilihan Penawaran*. Hanya PIC yang di-set "Ya" yang muncul di dropdown PIC saat membuat penawaran (awalnya otomatis: hanya kategori Sales, sisanya disembunyikan). PIC penawaran lama & PIC yang tertaut akun login tetap bisa dipilih.
- **Penawaran Media & Gudang** — tombol *Buat Penawaran* kini punya pilihan modul **Exhibition (SKP) · Media (SKS) · Gudang (SKS)**. Media menampilkan **Jumlah Slot** (TVC/LED) dengan pricing per-slot; Gudang memakai pricing **bulanan** sehingga total = harga/bulan × jumlah bulan. Saat deal, Media/Gudang otomatis membuat **Surat Konfirmasi Sewa (SKS)**.
- **DP & Deposit** — DP minimal **1 bulan** (bukan 2). Nominal DP & deposit kini **dihitung otomatis dari harga/bulan** (yang sudah mengikuti override bila diisi) × jumlah bulan, dan **tetap bisa di-override manual** — bila diisi sendiri tidak akan ditimpa, bila dikosongkan kembali mengikuti hitungan otomatis.

## Version 4.15 — 13 Juni 2026

### Fitur Baru — Tata Kelola Penawaran & Analisa Aktivitas PIC

- **Penawaran wajib di-*close* dengan alasan** — penawaran yang tidak jadi deal **tidak boleh digantung**. Tombol "Batalkan" diganti **"Tutup (Tidak Deal)"** yang mewajibkan **kategori alasan** (harga, pilih kompetitor, budget client batal, tidak respon, jadwal, lokasi, tidak valid/internal, lainnya) **+ catatan kronologi**. Alasan tampil di daftar & detail penawaran sehingga bisa dianalisa.
- **Laporan baru: Aktivitas & Pipeline PIC** (menu *Analisa*) — menghitung **semua** penawaran yang dibuat tiap PIC (deal **maupun** tidak deal), bukan hanya yang berhasil. Leaderboard per PIC: jumlah penawaran, berapa yang **benar-benar dikirim** ke client (indikator kerja nyata), nego, deal, tidak deal, **konversi %**, nilai deal & nilai pipeline, rata-rata revisi, dan skor risiko. Sehingga terlihat PIC mana yang aktif sungguhan.
- **Deteksi penawaran murni vs fiktif** — tiap penawaran dinilai **skor risiko fiktif (0–100)** dari sinyal aktivitas: tidak pernah ditandai terkirim ke client, ditutup instan (< 1 jam) tanpa revisi, ditandai tidak valid/internal, tanpa contact person, client tanpa nomor telepon, dan **duplikat** (client+unit+nilai sama). Penawaran berisiko (skor ≥ 25) muncul di daftar **"Perlu Ditinjau"** lengkap dengan sinyal-nya untuk konfirmasi manual — bukan tuduhan, tapi alat bantu pengawasan.
- **Funnel & analisa nego** (di laporan yang sama) — corong pipeline **Dibuat → Dikirim → Nego → Deal** dengan % lanjut tiap tahap, **breakdown alasan tidak deal** (kategori mana paling sering), dan tabel **effort nego vs konversi** (apakah penawaran yang lebih banyak direvisi lebih sering deal).
- **Pakai ulang lampiran** — saat membuat SKP/SKS untuk client yang **sudah pernah** punya dokumen, scan **KTP/NPWP** lama otomatis ditawarkan untuk dipakai ulang (centang) sehingga tidak perlu unggah scan yang sama berkali-kali. Hapus centang bila ingin unggah baru.

### Peningkatan UX — Surat Penawaran

- **Dropdown Client & Unit pakai pencarian ketik** (sama seperti form input transaksi) — tinggal ketik nama client/unit lalu pilih dari daftar, tidak perlu scroll panjang.
- **Tab di daftar penawaran**: **On Going** (draft/terkirim/nego — masih proses & menunggu konfirmasi client), **Deal**, dan **Tidak Deal**. Penawaran yang ditutup otomatis pindah ke tab "Tidak Deal" sehingga tab "On Going" hanya berisi yang benar-benar masih berjalan. Tiap tab menampilkan jumlahnya.
- **Masa kontrak otomatis** — field "Masa Kontrak (bulan)" tidak perlu diisi manual lagi; **dihitung otomatis dari periode tanggal mulai–selesai** dan langsung dipakai untuk menghitung total kontrak.

## Version 4.14 — 13 Juni 2026

### Fitur Baru — Pipeline Penawaran (alur baru input transaksi)

Titik masuk transaksi baru kini berbasis **Surat Penawaran**, bukan input transaksi manual. Alur lengkap: **Surat Penawaran → Dokumen Konfirmasi (SKP/SKS) → Transaksi terbit otomatis**.

- **Surat Penawaran** (menu baru, grup *Input*) — buat penawaran ke calon penyewa, **revisi berkali-kali** (tiap revisi tersimpan untuk catatan nego), cetak PDF, lalu tandai **DEAL** saat disepakati. Penomoran otomatis (mis. `001/QT-CL/e-Walk/BSB-BPN/VI/2026`). DP minimal 2 bulan, deposit dapat disesuaikan, total/DP/deposit terhitung otomatis.
- **Dokumen Konfirmasi dari penawaran** — dari penawaran DEAL, tekan **Buat SKP/SKS**. Nilai mengikuti penawaran final. Jenis dokumen otomatis: **SKP** (Pameran/Casual Leasing) atau **SKS** (Media/Gudang).
- **Lampiran dokumen** — unggah **KTP, NPWP, bukti transfer, dan dokumen pengajuan** (gambar/PDF, maks 5 MB) langsung pada konfirmasi. **Surat penawaran final otomatis menjadi rujukan lampiran**. KTP & NPWP otomatis tersimpan ke **Master Client** sehingga otomatis terisi pada dokumen berikutnya.
- **Lampiran tampil di PDF & halaman tanda tangan** — daftar lampiran (penawaran final + dokumen yang diunggah) kini muncul di PDF konfirmasi dan di halaman TTD customer, agar penyewa tahu persis dokumen apa saja yang menyertai.
- **Transaksi terbit saat manajer menyetujui** — saat konfirmasi di-approve, **transaksi + alokasi bulanan terbit otomatis** dan langsung masuk Dashboard / Achievement / laporan recurring. Inilah satu-satunya titik deal masuk analitik.
- **Tanda tangan customer online** — penyewa menandatangani konfirmasi lewat tautan (judul & teks persetujuan menyesuaikan SKP/SKS), hasil tertanam di PDF final.
- **Offer-first** — input transaksi manual untuk transaksi baru dinonaktifkan (diarahkan ke Surat Penawaran). **Perpanjangan** tetap bisa lewat jalur lama.

## Version 4.13 — 9 Juni 2026

### Fitur Baru / Peningkatan

- **Profil Client** (halaman baru) — klik nama perusahaan di **Master Client** untuk membuka profil per-client. Berisi:
  - **Header:** status hubungan (Aktif / Lapsed X bulan), chip industri/skala/segmen/kota, kontak & account manager, "client sejak".
  - **6 KPI** (basis `start_date`): jumlah kontrak tahun ini + total sepanjang waktu, rata-rata durasi (all-time & tahun ini), rata-rata nilai, lifetime value, terakhir aktif s/d, dan pola (rasio recurring + jeda rata-rata antar kontrak). Durasi dihitung dari `start_date`→`end_date` (kolom `contract_months` tidak terisi di data).
  - **Pola waktu:** breakdown produk per modul + PIC penangan, nilai per tahun, **heatmap bulan favorit berkontrak** (12 bulan, seluruh riwayat), dan **riwayat transaksi** dengan badge status (Aktif / Berakhir <30hr / Selesai) + link ke Detail Alokasi.
  - **Recurring konsisten:** rasio & badge "R" memakai definisi recurring kanonik (`recurring_match_sql`) yang sama dengan dashboard/exec/laporan — termasuk `anchor_cycle` berulang (master_code+klien sama, bulan bersebelahan), bukan hanya `spread`/`recurring_flag`.
  - **Scope per properti aktif** (agar konsisten dengan seluruh aplikasi & link Detail Alokasi tetap berfungsi); muncul banner bila client juga punya transaksi di properti lain yang boleh diakses. Read-only (`view_master`).

- **PWA — klik transaksi membuka preview dulu:** di tampilan mobile, mengetuk kartu transaksi kini membuka **Detail Alokasi** (preview transaksi + breakdown bulanan), bukan langsung form edit. Tombol **Edit Transaksi** tersedia di halaman itu untuk yang ingin mengubah.

## Version 4.12 — 8 Juni 2026

### Performa / Hosting

- **Pengurangan beban proses TV Display** (penyebab proses PHP menumpuk di shared hosting):
  - Interval auto-refresh diperlambat **30 dtk → 3 menit**; retry saat gagal **10 dtk → 1 menit**.
  - **Cache server-side** untuk `display_data` (TTL 120 dtk) — banyak panel/TV berbagi 1 hasil, query berat tidak dijalankan ulang tiap polling.
  - Audit log **dihapus dari tiap refresh** (dulu menulis 1 baris ke DB tiap polling → beban + bloat log).

### Fitur Baru / Peningkatan

- **PWA (Progressive Web App)** — CLARA kini bisa **di-install ke home screen HP** (Android/iOS) dan dijalankan layaknya aplikasi (fullscreen, tanpa address bar):
  - `manifest.webmanifest` + ikon 192/512/maskable, warna tema teal CLARA.
  - Service worker dengan strategi aman untuk aplikasi multi-user: **HTML hasil render tidak pernah di-cache** (tidak ada data basi / bocor antar user); hanya aset statis (CSS/JS/ikon) yang di-cache (cache-first).
  - Halaman **offline** ber-branding saat tidak ada koneksi, dengan tombol "Coba lagi".
  - Service worker & manifest di-set `no-cache` agar pembaruan PWA langsung diterima browser (tidak ikut aturan cache 1 tahun aset statis).
  - Tidak mengubah logika apa pun — murni lapisan instalasi/offline di atas aplikasi yang sudah responsive.

- **Tampilan khusus mobile (app-like)** — saat dibuka dari HP, CLARA otomatis tampil sebagai aplikasi: **top bar** ringkas + **bottom navigation** (Beranda · Transaksi · Renewal), tanpa sidebar. Bisa dipaksa lewat `?view=mobile` / `?view=desktop` (tersimpan di cookie); ada link "📱 Tampilan HP" di sidebar desktop saat diakses dari HP.
  - **Beranda menyesuaikan peran:**
    - *PIC sales* → beranda personal: achievement & target pribadi (ring %), peringkat di antara PIC, kontribusi per segmen, transaksi terbaru sendiri.
    - *Akses multi-properti* → ringkasan agregat + rincian pencapaian per properti.
    - *Properti tunggal* → ringkasan properti (segmen, Top PIC, transaksi terbaru).
  - **Transaksi** → daftar kartu ringkas (kode/client/nilai/tanggal/PIC) + tab modul + pencarian + tombol tambah (FAB).
  - **Executive Summary versi mobile** (tab "Eksekutif") — hanya muncul untuk user dengan hak `view_exec_summary`: pencapaian gabungan, KPI (proyeksi, recurring, klien baru, gap), per segmen, rincian per properti, dan **occupancy per properti** (Exhibition per lantai, Media per jenis, Gudang per lokasi). Memakai ulang query exec dashboard desktop.
  - **Achievement PIC di beranda** untuk user non-sales: persentase pencapaian vs target individu, **dikelompokkan per properti** (untuk akses multi-properti).
  - Form transaksi & Renewal ikut tampil di dalam shell mobile (bottom-nav konsisten). Halaman lain (master data, audit, dll) tetap memakai layout desktop. Bottom-nav menyesuaikan hak akses tiap user.
  - **Header kontekstual:** halaman agregat (Beranda multi-properti & Eksekutif) menampilkan "Semua Properti"; halaman per-properti (Transaksi/form) menampilkan **pemilih properti** (dropdown) bagi user multi-properti untuk ganti properti aktif langsung dari HP.
  - **Konsistensi dengan desktop:** warna Recurring biru (`#0369a1`/latar biru muda) sama seperti dashboard/exec; urutan occupancy lantai Exhibition & lokasi Gudang memakai map lantai yang sama (LG→GF→UG→FF→SF, lalu lainnya).
  - Bukan aplikasi/native terpisah — semua tetap 1 codebase PHP. Layout desktop tidak berubah sama sekali.

- **Perbaikan bug perhitungan achievement PIC:** target individu PIC dihitung `target_properti × target_share` (target_share tersimpan sebagai pecahan, mis. 0,25 = 25%). Sebelumnya welcome-modal membagi lagi dengan 100 sehingga target 100× lebih kecil & persentase pencapaian 100× lebih besar. Kini konsisten dengan halaman Performa PIC / Executive Summary / Rewarding.

- **Perbaikan tampilan mobile menyeluruh:**
  - **Tabel data → kartu bertumpuk** di layar HP (≤768px): tiap baris jadi kartu dengan label kolom di kiri & nilai di kanan, otomatis untuk semua halaman (judul kolom diambil dari header tabel). Baris grup/subtotal & total tetap tampil sebagai banner full-width. Tabel yang belum bisa dipetakan tetap aman di-scroll samping.
  - Cegah scroll horizontal halaman yang tidak diinginkan; gambar/chart dibatasi agar tidak meluber.
  - Target sentuh tombol diperbesar; field input pakai font ≥16px agar tidak auto-zoom di iOS.
  - Toolbar/filter & tab properti dirapikan untuk layar sempit.

---

## Version 4.11 — 8 Juni 2026

### Fitur Baru / Peningkatan

- **Renewal Kontrak** (`Analisa → Renewal Kontrak`) — papan baru untuk mencegah revenue bocor karena kontrak habis tanpa tindak lanjut:
  - Menampilkan kontrak sewa & recurring yang berakhir dalam 30 hari ke depan (termasuk yang sudah lewat dan belum ditindaklanjuti).
  - Cakupan: recurring (`billing_method=spread`) + modul Exhibition (CL) & Gudang. Booking media pendek diabaikan. Ada filter modul.
  - Dua tingkat urgensi: 🔴 kritis (≤15 hari) · 🟠 perlu tindak lanjut (16–30 hari).
  - Kartu ringkasan: total nilai at-risk per bulan, jumlah kontrak per tingkat urgensi.
  - Status renewal dikelola manual oleh PIC: Belum dihubungi → Sudah dihubungi → Sedang nego → Akan perpanjang → Diperpanjang → Tidak lanjut. Kontrak yang ditandai "Diperpanjang" / "Tidak lanjut" otomatis hilang dari papan.
  - **Visibilitas per-sales:** role `sales` hanya melihat kontrak milik PIC yang terhubung ke akunnya (`master_pic.user_id`); supervisor/finance/administrasi/admin/superadmin melihat semua. Sales juga tidak bisa mengubah status kontrak PIC lain (proteksi IDOR di handler).
  - Tombol **+ Perpanjang** membuka form transaksi baru yang **sudah terisi** dari kontrak lama (unit, client, contact, PIC, rate, pricing, luas, materi) — tanggal mulai otomatis disarankan sehari setelah kontrak lama berakhir; tinggal sesuaikan tanggal selesai lalu simpan.
  - Desain **mobile-first** (kartu, bukan tabel lebar) — dapat digunakan sales langsung dari HP di lapangan.
  - Tidak mengubah logika transaksi/alokasi/komisi — hanya membaca `end_date` yang sudah ada + menambah kolom status renewal.
  - Permission baru: `view_renewals` (lihat) & `manage_renewals` (ubah status) — perlu di-set di Role & Permission setelah deploy.

- **Rewarding PIC — penyesuaian besaran tier:** Tier I Rp 250.000 · Tier II Rp 500.000 · Tier III Rp 750.000 · Tier IV Rp 1.000.000 (sebelumnya 500rb/750rb/1jt/1,5jt).

### Database

- Migration `011_add_renewal_tracking` — menambah kolom `renewal_status`, `renewal_note`, `renewal_updated_at`, `renewal_updated_by` ke tabel `transactions`.

---

## Version 4.10 — 7 Juni 2026

### Fitur Baru / Peningkatan

- **Performa PIC** (`Analisa → Performa PIC`) — halaman baru untuk melihat performa historis per individu PIC:
  - Filter PIC + rentang dari–sampai bulan (picker YYYY-MM).
  - Kartu ringkasan: total dealing, rata-rata per bulan, bulan terbaik, streak bulan tercapai berturut-turut.
  - Tabel historis per bulan: dealing, target individu (`target_share × property target`), % pencapaian ✅/❌, vs bulan lalu (↑/↓), TRX count, rata-rata per TRX.
  - Semua bulan dalam rentang selalu tampil — bulan tanpa transaksi ditampilkan sebagai Rp 0 (tidak hilang dari tabel).

- **Master Referrer — diperluas:**
  - Tambah field: Jabatan, No. Rekening, Nama Bank (dropdown: BCA, BNI, BRI, Mandiri, CIMB Niaga, BSI, BTN, Maybank, Bankaltimtara, Mega).
  - Dipindah dari section Admin ke **Master Data** dengan permission `view_master` — sales dapat input referrer sendiri tanpa perlu akses Admin.
  - Print Komisi Tabel B kini menampilkan jabatan, departemen, no. rekening, dan nama bank referrer.

- **Konversi Recurring — redesign besar:**
  - Nominal per bulan dari transaksi `anchor_cycle` lama kini dipertahankan **persis** (tidak dihitung ulang rata-rata) saat dikonversi ke spread — penting untuk kontrak dengan diskon berbeda tiap bulan.
  - Tombol **Kalkulasi & Preview Spread** menampilkan tabel preview per siklus beserta nominal masing-masing sebelum submit.
  - Jika rentang tanggal diperluas (siklus bertambah dari jumlah transaksi lama), submit **diblokir** sampai user mengisi nominal siklus tambahan secara manual — mencegah angka 0 masuk ke data.
  - Filter properti di halaman list kini mengikuti `current_property_id()` dari session; tab properti di header sekarang ikut memfilter data.
  - Urutan list: Property → Nama PIC (A–Z) → Lantai (LG→GF→UG→FF→SF) → Nomor Unit (numerik).

### Perbaikan

- **Laporan PIC** — kolom TRX terpotong di kanan pada hosting karena wrapper `.panel` (padding 18px) mempersempit lebar efektif; wrapper dihapus dan `overflow-x:auto` diaplikasikan langsung di `.table-wrap`.

---

## Version 4.9 — 7 Juni 2026

### Fitur Baru

- **Sistem Referrer** — karyawan non-CL yang mereferensikan klien mendapat komisi 1% per dealing:
  - **Master Referrer** (`Admin → Master Referrer`) — CRUD untuk mengelola daftar referrer (nama, departemen, status aktif/nonaktif).
  - **Dropdown referrer** di form input & edit transaksi — opsional, bebas dikosongkan.
  - Migration `009`: tabel `master_referrer` + kolom `referrer_name` di tabel `transactions`.

- **Simulasi Komisi — update signifikan:**
  - Referrer masuk ke perhitungan: komisi referrer = 1% × total dealing yang ia referensikan di periode itu.
  - Komisi 1% referrer di-deduct langsung dari komisi sales PIC yang memegang deal tersebut.
  - Jika rate tidak tercapai (0,65%) dan semua dealing PIC ada referrer, hasil komisi PIC bisa negatif — ini disengaja (PIC bertanggung jawab perform tanpa bergantung referrer). Ditampilkan merah dengan label "potongan melebihi komisi".
  - Kolom **Potongan Referrer** di tabel PIC menampilkan nominal deduction + nama referrer yang menyebabkan potongan.
  - **Tabel Komisi Referrer** baru — detail per referrer: membantu sales siapa, dealing direferensikan berapa, komisi 1%.
  - Urutan tabel PIC: Manager → Asst. Manager → Sales Executive → Sales → Admin → Other.

- **Form Pengajuan Komisi** (print) — tombol "Cetak / Ajukan" membuka dokumen siap cetak (`?r=commission_sim&action=print&period=...`):
  - Letterhead PT. Wulandari Bangun Laksana Tbk., nomor dokumen otomatis, tanggal cetak.
  - Info periode: target, revenue, % pencapaian, rate berlaku.
  - Tabel A: Komisi PIC (lengkap dengan potongan referrer).
  - Tabel B: Komisi Referrer (muncul hanya jika ada).
  - Grand total gabungan PIC + Referrer.
  - Blok tanda tangan: Dibuat oleh / Diperiksa oleh / Disetujui oleh.

### Perbaikan

- **`db_check.php`** diperbarui dengan skema terkini: kolom `commission_cat`, `show_achievement` (master_pic), `billing_method`, `cycle_recognition`, `referrer_name` (transactions), serta tabel `settings` dan `master_referrer` — sehingga schema drift ke hosting dapat terdeteksi lebih awal.

---

## Version 4.8 — 4 Juni 2026

### Fitur Baru

- **Special price per bulan untuk transaksi recurring** — kontrak spread kini mendukung override amount di bulan tertentu (misal promo, negosiasi khusus):
  - Tersedia di **form input baru**, **form edit**, dan **halaman Detail Alokasi** (tanpa perlu buka form edit).
  - Bulan yang di-override ditandai badge **KHUSUS** (biru) + tombol **Reset** untuk mengembalikan ke distribusi rata.
  - Saat base amount diubah dan Kalkulasi dijalankan ulang, bulan KHUSUS tetap terkunci — hanya bulan normal yang ikut update.
  - `final_amount` transaksi otomatis diperbarui ke total aktual (jumlah semua bulan setelah override).
  - **Perpanjang periode recurring**: buka Edit → ganti `end_date` → Kalkulasi → bulan lama tetap terkunci, bulan baru dapat base amount secara otomatis.
  - Form edit recurring langsung menampilkan spread table dengan semua bulan tersimpan sudah ditandai KHUSUS saat halaman dibuka.

---

## Version 4.7 — 3 Juni 2026

### Fitur Baru

- **Simulasi Komisi PIC** (`Analisa → Simulasi Komisi`) — halaman preview komisi bulanan per PIC berdasarkan struktur komisi yang disepakati:
  - Sales: komisi = rate × dealing sendiri per PIC (individual).
  - Non-Sales (Manager/Asst. Manager/Admin/Other): komisi = rate × total revenue properti.
  - Rate berbeda antara periode tercapai (3,7% total) dan tidak tercapai (1,36% total).
  - Tabel breakdown per PIC: basis komisi, rate berlaku, dan nominal komisi.
- **Drag-drop reorder Master** — Master Exhibition, Media, dan Gudang kini mendukung pengurutan baris dengan drag handle (⠿). Urutan tersimpan otomatis via AJAX tanpa reload halaman.
- **Auto-generate kode** di form tambah Master — tombol ⚡ Generate mengisi kode otomatis (`LG-NNN` / `GF-NNN` berdasarkan lantai untuk Exhibition, `Guda-NNN` untuk Gudang, `Medi-NNN` untuk Media).

### Perbaikan

- **Filter transaksi — recurring tidak tampil**: logika filter tanggal diubah dari *contains* (`start >= from AND end <= to`) menjadi *overlap* (`start <= to AND end >= from`), sehingga transaksi recurring dengan durasi panjang ikut tampil saat filter bulan tertentu.
- **Dropdown unit di form transaksi**: ganti `<select>` menjadi searchable picker bergaya client picker — ketik nama unit, hasil filter muncul real-time dengan nama (bold) dan kode (abu-abu kecil).
- **Dropdown kode master**: kode unit tidak lagi ditampilkan di label opsi, hanya nama/lokasi.
- **countUp dashboard — Aktual PIC tampil "Rp 0"**: animasi `requestAnimationFrame` diganti dengan direct set sehingga nilai selalu tampil di semua kondisi navigasi antar periode.

### Perubahan Master PIC

- Dua field baru di Master PIC:
  - **Kategori Komisi**: dropdown (Tidak Dapat Komisi / Sales / Manager / Asst. Manager / Admin / Other) — menentukan apakah PIC masuk perhitungan komisi dan di kategori mana.
  - **Tampil di Achievement PIC**: toggle Ya/Tidak — kontrol eksplisit apakah PIC ditampilkan di tabel Achievement di Dashboard, Exec Summary, dan Laporan PIC.
- PIC dengan `target_share = 0` otomatis dikecualikan dari semua tabel Achievement.
- Migration `008`: kolom `commission_cat` dan `show_achievement` di tabel `master_pic`.
- Migration `007`: kolom `sort_order` di tabel `master_cl_units`, `master_gudang`, `master_media`.

---

## Version 4.6 — 2 Juni 2026

### Fitur Baru

- **Recurring di Trend Revenue** — halaman Trend Revenue kini menampilkan pemisahan Regular dan Recurring:
  - 5 KPI card: Total Aktual, Regular, Recurring, Target, Achievement.
  - Chart Aktual vs Target: bar dipecah jadi Regular (hijau) + Recurring (biru), stacked.
  - Tabel bulanan: kolom Regular dan Recurring ditambahkan.
- **Brand name di Konversi Recurring** — nama brand ditampilkan di bawah nama perusahaan pada daftar kandidat dan form review.

---

## Version 4.5 — 1 Juni 2026

### Fitur Baru

- **Pengakuan per Siklus (Cycle Recognition)** — untuk transaksi recurring/spread dengan `pricing_type=monthly` yang tanggal kontraknya lintas bulan kalender (misal 9 Jan – 8 Feb), user kini bisa memilih revenue tiap siklus diakui di **Bulan Awal** atau **Bulan Akhir** siklus tersebut, alih-alih dipecah proporsional per hari.
  - Tersedia di form **Tambah Transaksi** dan **Edit Transaksi** — muncul otomatis saat "Spread per Bulan (Recurring)" dipilih.
  - Tersedia di halaman **Konversi Recurring** — pilihan sama di form review per grup.
  - Kolom baru `cycle_recognition` di tabel `transactions` (migration `006`).
  - `AllocationService` diperbarui: jika `billing_method=spread`, `pricing_type=monthly`, dan `cycle_recognition` di-set, alokasi dibuat per siklus bulanan (1 siklus = 1 baris alokasi di 1 period_key) tanpa split kalender.

### Perbaikan

- **Konversi Recurring — filter properti**: tambah dropdown filter properti di halaman daftar kandidat.
- **Konversi Recurring — urutan**: daftar diurutkan per properti → CL → Media → Gudang → high confidence → bulan terbanyak.
- **Konversi Recurring — lompat bulan**: grup dengan bulan tidak berurutan (ada gap) otomatis dikeluarkan dari daftar kandidat menggunakan `PERIOD_DIFF`.
- **Konversi Recurring — end_date pre-fill**: menggunakan tanggal asli kontrak, bukan akhir bulan period_key.

---

## Version 4.4 — 1 Juni 2026

### Fitur Baru

- **Konversi Recurring** (`Admin → Konversi Recurring`) — halaman deteksi dan konversi transaksi yang diinput manual per bulan menjadi satu transaksi recurring (spread).
  - **Deteksi otomatis** 121 grup kandidat (467 transaksi) berdasarkan pola `master_code + client` yang muncul di 2+ bulan dengan `billing_method = anchor_cycle`.
  - **Confidence level**: High (amount identik, 90 grup) dan Medium (amount bervariasi, 31 grup).
  - **Filter** per modul dan confidence level.
  - **Halaman review per grup**: tampilkan daftar transaksi lama yang akan di-soft-delete, form editable start_date/end_date (bisa diperpanjang), nilai/bulan, override total, dan preview breakdown spread per bulan sebelum konfirmasi.
  - **Eksekusi merge**: soft-delete transaksi lama + alokasi, buat 1 transaksi baru `billing_method=spread`, hitung ulang alokasi via `AllocationService`, catat ke audit log. Hanya bisa diakses `superadmin`.

---

## Version 4.3 — 1 Juni 2026

### Fitur Baru

- **Occupancy Harian** (`Analisa → Occupancy Harian`) — lihat snapshot occupancy pada tanggal tertentu untuk segmen Exhibition dan Media.
  - **Summary card** per segmen: jumlah unit terisi, total unit, dan persentase occupancy dengan progress bar.
  - **Exhibition — Per Lantai**: breakdown occupancy per lantai (LG/GF/UG/FF/SF) lengkap dengan jumlah unit occupied, kosong, dan %. Warna % mengikuti threshold: hijau ≥80%, kuning ≥50%, merah <50%.
  - **Media — Per Tipe**: breakdown occupancy per tipe media.
  - **Detail unit terisi**: di bawah setiap lantai/tipe, tabel menampilkan kode unit, lokasi, client, durasi kontrak, PIC, dan nilai — dengan link ke Detail Alokasi.
  - **Date picker**: pilih tanggal bebas; default hari ini. Tombol "Hari Ini" muncul bila tanggal berbeda.
  - **Edge case**: tanggal tanpa transaksi menampilkan pesan kosong yang tepat per lantai/tipe.

---

## Version 4.2 — 26 Mei 2026

### Fitur Baru

- **Cek Overlap Transaksi** — halaman baru di `Input Transaksi` (tombol ⚠ Cek Overlap di toolbar) yang menampilkan semua pasang transaksi dengan tanggal tumpang tindih pada unit yang sama. Dilengkapi filter per bulan dan per modul. Link langsung ke Detail Alokasi masing-masing transaksi.

### Perbaikan Bug

- **Executive Summary — avg rate per lantai/jenis/lokasi tidak akurat**: Query SQL untuk tabel occupancy (CL, Media, Gudang) kini menggunakan subquery yang mengagregasi `SUM(amount)` dan `SUM(days)` per unit (`master_code`) terlebih dahulu sebelum menghitung `AVG(rate)`. Sebelumnya `AVG()` dihitung langsung atas baris alokasi sehingga unit dengan lebih dari satu alokasi dalam sebulan menimbang rata-rata lebih banyak dari seharusnya.
- **Dashboard — rate rata-rata tidak termasuk unit tanpa revenue**: Filter `actual > 0` ditambahkan pada kalkulasi avg rate per unit di segmen CL, Media, dan Gudang agar unit dengan hari alokasi tapi nilai Rp 0 (anchor cycle) tidak masuk perhitungan rata-rata harian.
- **Cek Overlap — transaksi terhapus ikut muncul**: Kondisi `deleted_at IS NULL` dipindah ke `WHERE` clause (eksplisit untuk kedua sisi join) sehingga transaksi yang sudah dihapus (soft delete) tidak lagi muncul di laporan overlap.

---

## Version 4.1 — 24 Mei 2026

### Fitur Baru — Rewarding PIC

- **Halaman Rewarding PIC** (`Analisa → Rewarding PIC`) — tracking streak dan bonus achievement bulanan per PIC.
- **Skema Tier Bonus**: streak 3–5 bulan → Rp 500.000/bln | 6–8 bulan → Rp 750.000/bln | 9–11 bulan → Rp 1.000.000/bln | 12+ bulan → Rp 1.500.000/bln.
- **Streak Reset Otomatis** — jika satu bulan tidak achieve target posisi (100%), streak kembali ke 0 dan bonus berhenti.
- **Riwayat Bulanan per PIC** — klik baris PIC untuk expand timeline bulan per bulan: achieve/tidak, streak, tier, bonus.
- **KPI Strip** — ringkasan tracking sejak kapan, total bulan berjalan, bonus bulan ini, dan total akumulasi sejak awal.
- **Set Periode Mulai** — admin dapat menentukan dari bulan berapa tracking dimulai (tersimpan di tabel `settings`). Global untuk semua properti.
- **Badge Streak di Laporan PIC** — nama PIC di tabel Laporan PIC menampilkan badge 🔥 NNbln jika streak ≥ 3.
- **Tombol Rewarding PIC** — di toolbar Laporan PIC tersedia shortcut ke halaman Rewarding.
- Hak akses mengikuti `view_pic_report` (sama dengan Laporan PIC).
- Migration `005_create_settings.php` — tabel `settings` (key-value) untuk konfigurasi aplikasi.

---

## Version 4.0 — 24 Mei 2026

### Recurring — Integrasi Menyeluruh ke Seluruh Modul

- **Dashboard**: KPI card Recurring ditambahkan sebagai kartu kelima di samping Potensi, Target, Aktual, dan % Achievement vs Target.
- **Executive Summary — KPI Strip gabungan**: Card "Achievement vs Potensi" dihapus, diganti card Recurring. Strip kini menampilkan Potensi, Target, Regular, Recurring, dan Aktual.
- **Executive Summary — Tabel Occupancy**: Progress bar dihapus, diganti tiga kolom Regular / Recurring / Total di setiap segmen (Exhibition, Media, Gudang).
- **Executive Summary — Card per Properti**: Layout KPI dipecah dua baris — Potensi/Target di atas; Regular/Recurring/Aktual+% di bawah.
- **Executive Summary — Tabel PIC**: Kolom TRX ditambahkan (format `recurring/total`, angka recurring ditampilkan biru).
- **Laporan PIC**: Kolom TRX (format `recurring/total`) di tabel summary. Brand name ditampilkan dalam tanda kurung di tabel dealing. `<colgroup>` untuk lebar kolom konsisten. Font 12 px agar angka tidak wrap.
- **Print Dashboard & Print Exec**: Semua perubahan layar disinkronkan ke tampilan cetak — tile Recurring di KPI strip, kolom TRX di tabel PIC, layout Regular/Recurring/Total di occupancy.

---

## Version 3.9 — 24 Mei 2026

### Laporan PIC — Perbaikan & Fitur

- **Multi-property layout** — Jika user punya akses ke 2 properti, laporan PIC menampilkan E-Walk di atas dan Pentacity di bawah dalam satu halaman, masing-masing dengan KPI dan tabel PIC-nya sendiri.
- **Fix dropdown periode double** — Periode tidak lagi muncul duplikat ketika 2 properti punya period_key yang sama (`GROUP BY period_key`).
- **Kolom Regular & Recurring** — Tabel PIC kini menampilkan pemisahan revenue Regular vs Recurring per PIC, plus total masing-masing di baris Total. KPI card juga menampilkan keduanya secara terpisah.
- **Badge Recurring di detail transaksi PIC** — Transaksi recurring ditandai badge biru saat klik expand nama PIC.

---

## Version 3.8 — 24 Mei 2026

### Fitur Baru — Transaksi Recurring (Spread per Bulan)

- **Opsi "Spread per Bulan (Recurring)"** di field *Nilai Diakui di Bulan* pada form tambah dan edit transaksi. Pilih opsi ini untuk kontrak yang nilainya dibagi rata ke setiap bulan selama durasi kontrak.
- **Distribusi Bagi Rata** — Saat disimpan, sistem menghitung total bulan kontrak dan membagi `final_amount` secara merata ke setiap bulan. Sisa pembulatan diakumulasikan ke bulan terakhir.
- **Badge "Recurring"** — Transaksi dengan `billing_method='spread'` ditandai badge biru "Recurring" di daftar transaksi dan halaman detail alokasi.
- **Preview Estimasi Spread** — Setelah klik Kalkulasi dengan mode Recurring dipilih, muncul panel breakdown nilai per bulan. Jika Override Aktual diisi, estimasi otomatis menggunakan nilai override tersebut.
- **Panduan Input Recurring** — Instruksi 6 langkah di bagian bawah form tambah dan edit transaksi.
- `billing_method` kini ikut diperbarui saat edit transaksi (sebelumnya tidak tersimpan saat update).
- Migration 004: kolom `billing_method` di tabel `transactions`.

---

## Version 3.7 — 24 Mei 2026

### Fitur Baru — Historis Potensi

- **Snapshot Potensi per Periode** — Setiap kali data master CL, Media, atau Gudang disimpan (edit rate, luasan, atau potensi bulanan), sistem otomatis menyimpan snapshot potensi slot tersebut untuk bulan berjalan ke tabel `period_potentials`. Dashboard, laporan cetak, Exec Summary, dan TV Display kini membaca potensi dari snapshot ini — bukan lagi langsung dari master — sehingga potensi bulan yang sudah lewat tidak ikut berubah ketika ada perubahan di master.

- **Freeze Bulan Lalu** — Saat slot pertama kali di-snapshot, 12 bulan ke belakang yang belum punya snapshot otomatis dibekukan dengan nilai sebelum perubahan (nilai lama master). Slot baru yang ditambahkan di bulan berjalan membekukan bulan-bulan sebelumnya dengan nilai 0 (slot belum ada).

- **Histori Perubahan Potensi** — Setiap perubahan nilai potensi dicatat di tabel `potential_history`: siapa yang mengubah, kapan, dari berapa, ke berapa, dan sumbernya (manual edit atau import). Histori ini bisa dilihat di halaman Master → Target.

- **Import Ikut Trigger Snapshot** — Import CSV Media dan Import Template Excel (semua segmen) juga men-trigger snapshot dan merekam histori perubahan, sama seperti edit manual.

- **Migration Runner** — Script `db_migrate.php` untuk menjalankan perubahan skema database secara terkontrol. Migrasi: `001_create_period_potentials.php`, `002_create_potential_history.php`.

### Perbaikan Internal

- `snapshot_potential()` dipindah dari `master.php` ke `helpers.php` agar bisa diakses dari semua modul.
- `DashboardService`, `exec_dashboard`, `print_export` (semua section GROUP BY subtotal dan occ per lantai/jenis/lokasi) diperbarui menggunakan COALESCE JOIN ke `period_potentials`.
- Dead code `$dashboard = DashboardService::data()` di `dashboard.php` dihapus.

---

## Version 3.6 — 24 Mei 2026

### UX — Input Transaksi

- **Datepicker Modern (Flatpickr)** — Semua field tanggal di seluruh halaman kini menggunakan Flatpickr menggantikan datepicker bawaan browser. Tampilan lebih rapi dan konsisten: tema teal, kalender kompak (252px), ikon kalender di dalam field, minggu dimulai dari Senin.

- **Tanggal Merah Otomatis** — Sabtu dan Minggu tampil merah di kalender. Hari libur nasional Indonesia ditandai merah dengan dot indikator di bawah tanggal. Cuti bersama ditandai oranye dengan dot indikator. Data diambil otomatis dari API `libur.deno.dev` yang mencakup semua jenis libur nasional termasuk Idul Fitri, Nyepi, dan Waisak.

- **Tooltip Keterangan Libur** — Saat kursor diarahkan ke tanggal merah atau oranye, muncul popup keterangan nama hari libur (misal: "Hari Raya Idul Fitri 1447 Hijriyah").

- **Urutan Field Form** — Urutan field di form input transaksi diubah menjadi: Luas m² → Tanggal Mulai → Tanggal Selesai, sesuai alur pengisian yang lebih natural.

- **Autocomplete Client** — Dropdown client diganti dengan field autocomplete yang bisa dicari berdasarkan nama perusahaan atau brand. Hasil muncul sebagai daftar floating yang tidak terhalang elemen lain di form.

### UX — Daftar Transaksi

- **Pagination** — Daftar transaksi dibatasi 50 baris per halaman dengan navigasi Prev/Next. Filter aktif tetap terjaga saat pindah halaman.

- **Tabel Lebih Ringkas** — Kolom dikurangi dari 11 menjadi 9: No. Invoice ditampilkan di bawah nama client (font kecil), kolom Waktu Input digabung ke kolom Input. Menghilangkan scroll horizontal di layar standar.

### Perbaikan Bug

- **Analisa Market Client per-Properti** — Query daftar periode sebelumnya tidak difilter per properti, menyebabkan periode dari properti lain ikut muncul. Sudah diperbaiki.

- **Sidebar Scroll Reset** — Posisi scroll sidebar kembali ke atas setiap kali navigasi halaman. Diperbaiki dengan menyimpan posisi scroll ke `sessionStorage` dan memulihkannya saat halaman dimuat.

---

## Version 3.5 — 24 Mei 2026

### Manajemen User

- **Password Default & Paksa Ganti** — Saat admin membuat akun baru, password otomatis diset ke `123456` dan user diwajibkan mengganti password sebelum bisa mengakses sistem. Seluruh route diblokir hingga password baru disimpan. Halaman ganti password tidak bisa dilewati.

- **Reset Password oleh Admin** — Di form edit user, admin dapat mencentang "Reset password ke default 123456" untuk mereset akun yang lupa password. User akan diminta ganti saat login berikutnya.

- **Template WA Setelah Buat Akun** — Setelah admin membuat user baru, muncul halaman sukses dengan template pesan WhatsApp siap salin, berisi link akses, email, dan password default. Tombol "Salin Teks WA" mengcopy ke clipboard.

- **Indikator Status Password** — Kolom "Password" di daftar user menampilkan badge kuning "Harus Ganti" untuk akun yang belum mengganti password default.

- **Form Edit User Didesain Ulang** — Dibagi menjadi 3 panel terpisah: Informasi Dasar, Password, dan Akses Property. Lebih rapi dan mudah dibaca.

### Keamanan

- **Password Complexity Policy** — Password baru wajib memenuhi: minimal 8 karakter, ada huruf besar, huruf kecil, angka, dan karakter spesial. Berlaku saat ganti password pertama kali maupun setelah reset.

- **Session Timeout** — Dipersingkat dari 2 jam menjadi 30 menit tidak aktif.

### Konfigurasi

- **APP_URL** — Tambah variabel `APP_URL` di `.env` untuk URL publik aplikasi (digunakan di template WA dan notifikasi).

---

## Version 3.4 — 23 Mei 2026

### Executive Summary (Dashboard & Print)

- **KPI Pemenuhan Occupancy Rate per Properti** — Setiap property card di Executive Summary Dashboard dan Print kini menampilkan 3 KPI box OCC: Exhibition, Media Promo, dan Gudang. Masing-masing dilengkapi label "Occupancy Rate" agar tidak terbaca sebagai angka achievement. Color-coding hijau (≥100%), kuning (≥80%), merah (<80%).

- **Tabel Achievement PIC dipisah per Properti** — Sebelumnya satu tabel gabungan semua properti. Sekarang masing-masing properti memiliki tabelnya sendiri, baik di dashboard maupun di print. Kolom "Properti" dihapus karena sudah terwakili oleh judul tabel.

- **Kolom HARI diganti Avg Hari** — Pada tabel occupancy (Exhibition per Lantai, Media per Jenis, Gudang per Lokasi) di print Executive Summary, kolom "Hari" kini menampilkan rata-rata hari terisi per unit (`days_total ÷ unit_count`), lebih mudah dibaca dan nyambung logis ke kolom OCC%.

- **Kolom Avg Rate per Segmen** — Tabel occupancy Exhibition, Media Promo, dan Gudang kini memiliki kolom rate rata-rata dari transaksi yang sudah ter-deal di bulan berjalan. Formula berbasis `amount` aktual alokasi (bukan master rate), sehingga mencerminkan harga dealing yang sebenarnya:
  - Exhibition → `Avg Rate/Hari/m²` (`amount ÷ allocated_days ÷ area_sqm`)
  - Media Promo → `Avg Rate/Hari` (`amount ÷ allocated_days`)
  - Gudang → `Avg Rate/m²/Bln` (`amount ÷ area_sqm`)

### Display TV

- **OCC% per Segmen** — Di setiap panel properti, bawah angka achievement per segmen kini muncul "Occ X%" dengan color-coding yang sama (hijau/kuning/merah). Data diambil dari `allocated_days ÷ (unit_count × hari bulan)`.

### Transaksi

- **Warning Overlap Tanggal** — Form tambah dan edit transaksi kini mendeteksi secara real-time apakah unit yang dipilih sudah memiliki transaksi lain dengan tanggal yang overlap di periode yang sama. Muncul kotak peringatan kuning dengan detail transaksi yang bentrok (nama client, tanggal, PIC). Input tetap bisa disimpan — peringatan hanya informatif, karena satu unit bisa sah diisi dua client sekaligus jika dibagi per slot atau luasan.

### Lain-lain

- **Nama aplikasi dipersingkat** — Dari "CLARA Unified" menjadi "CLARA" di konfigurasi default, title bar, dan session name.

---

## Version 3.3 — 18 Mei 2026

### Fitur Baru — Master Client

- **Field Kota & Provinsi** — Ditambahkan dua field baru pada data client: Provinsi (dropdown 38 provinsi Indonesia) dan Kota/Kabupaten (dropdown cascading, isi otomatis mengikuti provinsi yang dipilih). Kedua field wajib diisi saat membuat atau mengedit client.

- **Kolom Kota/Provinsi di list Master Client** — Tabel daftar client kini menampilkan kota dan provinsi pada kolom tersendiri setelah Nama Brand.

- **Filter Provinsi di Analisa Market Client** — Dropdown filter provinsi ditambahkan di toolbar halaman analisa, berfungsi bersama filter Jenis Usaha, Skala, dan Segmen.

- **Grafik Sebaran per Provinsi & Kota** — Dua panel baru ditampilkan berdampingan: distribusi jumlah client per provinsi dan sebaran per kota (bar chart horizontal dengan skala relatif). Hanya muncul jika data tersedia.

- **Kolom Kota di tabel At-Risk Clients & Top 10** — Informasi kota dan provinsi ditambahkan pada kedua tabel tersebut untuk memudahkan identifikasi asal client.

---

## Version 3.2 — 15 Mei 2026

### UX & Animasi

- **Animasi halaman login** — Background login kini menampilkan gradient animasi yang bergeser secara dinamis (teal–biru) dengan tiga floating blob yang bergerak lambat. Panel login tetap tampak bersih dengan efek glassmorphism.

- **Welcome popup setelah login** — Popup muncul 1 kali setelah login berhasil dan menutup otomatis dalam 3 detik. Menampilkan achievement pribadi untuk user yang terdaftar sebagai PIC Sales (Aktual vs Target vs persentase). Untuk user non-PIC, menampilkan achievement per-properti masing-masing secara terpisah (bukan gabungan) sehingga user multi-properti dapat melihat persentase tiap properti sekaligus.

- **Animasi halaman Executive Summary** — KPI cards (Combined Strip) slide-up berurutan dengan stagger 70ms. Per-properti cards muncul dengan delay berdasarkan posisi kartu. Section titles fade-in. Segment bars (Exhibition/Media/Gudang) dan mini bars occupancy table animate dari lebar 0 ke nilai aktual saat halaman dimuat.

### Performa

- **PDO persistent connections** — Koneksi database di-reuse antar request sehingga overhead koneksi MySQL berkurang.

- **Hapus reverse DNS lookup** — `gethostbyaddr()` dihapus dari audit log. Delay 1–10 detik saat simpan transaksi (akibat timeout DNS) teratasi.

- **Logo dikompresi** — `clara-logo.png` diubah ukuran dari 1254×1254 px (416 KB) menjadi 256×256 px (49 KB), menghemat ~370 KB per load.

- **CSS version constant** — `CSS_VER` dihitung sekali saat boot dari `filemtime()`, bukan per-request, menghilangkan overhead file stat pada setiap render halaman.

- **Session optimization** — `session.lazy_write` aktif; `last_activity` hanya di-update tiap 60 detik; refresh nama properti di-cache 5 menit (TTL) di session.

- **Audit log efisien** — Logging GET request (view biasa) dihapus; hanya login, logout, insert, update, delete yang dicatat. Volume tabel `audit_logs` berkurang drastis.

### Perbaikan Bug

- **Tab properti topbar kembali ke Master Media** — Setiap pindah properti via tab, halaman selalu kembali ke Master Media. Diperbaiki dengan menggunakan `$_SERVER['QUERY_STRING']` lengkap sebagai URL balik, bukan hanya `?r=<route>`.

---

## Version 3.1 — 15 Mei 2026

### Fitur Baru

- **Executive Summary** — Halaman lintas properti yang menampilkan KPI gabungan, per-properti, perbandingan segment (Exhibition / Media / Gudang), occupancy per lantai/jenis/lokasi, dan achievement PIC dari semua properti dalam satu halaman. Tidak ada tab properti — data selalu ditampilkan untuk semua properti sekaligus.

- **Print-out Executive Summary** — Cetak/ekspor PDF format A4 landscape (`?r=print_exec_summary`) dengan layout lengkap: combined KPI strip, per-properti cards dengan segment bars, tabel perbandingan segment, occupancy side-by-side, dan tabel PIC semua properti. Tombol cetak tersedia di toolbar halaman Executive Summary.

- **Permission `view_exec_summary`** — Akses Executive Summary dikontrol tersendiri terlepas dari `view_dashboard`. Default aktif untuk role: Administrasi, Finance, Viewer. Dapat diubah kapan saja di Admin → Role & Permission.

### Perubahan

- **Nama "Executive Dashboard" → "Executive Summary"** — Nav sidebar, title halaman, dan badge toolbar diperbarui.

- **Urutan lantai seragam LG → GF → UG → FF → SF** — Berlaku di tabel occupancy Exhibition pada halaman Executive Summary dan print-out.

- **Occupancy Media & Gudang tanpa union** — Tiap properti hanya menampilkan data miliknya sendiri; tidak ada baris "—" yang berasal dari properti lain. Exhibition tetap menggunakan union agar lantai yang sama dapat dibandingkan baris per baris.

- **Tab properti topbar** — Styling diperbarui: inactive tab kini memiliki border, background putih, dan teks gelap sehingga terlihat jelas di topbar terang. Active tab tetap teal.

- **Refresh nama properti tanpa re-login** — Nama properti di session di-refresh dari database setiap request. Perubahan nama properti langsung efektif tanpa harus logout/login ulang.

- **schema.sql** — Nama Pentacity diperbarui menjadi "Pentacity Shopping Venue" pada data awal.

### Infrastruktur

- Inisialisasi Git repository untuk `clara-unified`
- `.gitignore` — exclude `.env`, `tmp/`, log files
- Push ke GitHub: `github.com/wblforall/Clara`

---

## Version 3.0 — 15 Mei 2026

### Rilis Major — Penggabungan E-Walk + Pentacity (CLARA Unified)

**Arsitektur:**
- 1 codebase, 1 database (`clara_unified`), multi-property dengan kolom `property_id` di semua tabel data
- Tabel `properties` + `user_properties` untuk manajemen akses per properti
- User dapat memiliki akses ke 1 atau 2 properti; property selector otomatis muncul untuk user multi-properti
- Tab properti di topbar untuk beralih konteks antar properti

**Modul yang disesuaikan:**
- Dashboard bulanan — filter per properti (`DashboardService.php`)
- Trend Revenue & Perbandingan Periode — filter per properti
- Input Transaksi (Exhibition / Media / Gudang) — simpan `property_id` dari sesi
- Master Data (CL Units, Media, Gudang, PIC, Target, Lookup) — filter per properti
- Master Client — SHARED antar properti (tidak per-property)
- Import CSV — include `property_id`
- Export: XLSX transaksi, laporan PIC, analisa client
- Print: Dashboard Bulanan, Ringkasan Direksi, Trend Revenue — semua dinamis per properti aktif
- Admin: Users + assignment properti per user (checkbox), Role & Permission global, Activity Log

**Auth & Session:**
- Login unified satu entry point
- Session name `CLARA_UNIFIED`, path `clara-sessions-unified`
- Property selector setelah login untuk user multi-properti
- Session timeout 2 jam dengan peringatan 2 menit

**Migrasi Data:**
- E-Walk: 14 users, 169 clients, 339 transaksi, 761 alokasi — Revenue Rp 2.120.800.915 ✓
- Pentacity: data lengkap — Revenue Rp 1.925.064.760 ✓

---

## Version 2.3 — 8 Mei 2026

### Fitur Baru

- **Tracking client baru per bulan** — Dashboard dan laporan cetak kini menampilkan ringkasan "Client Baru Bulan Ini" di atas tabel Achievement PIC. Target kolektif adalah 5 client baru per bulan; angka tampil hijau jika tercapai dan merah jika belum. Kolom "Client Baru" pada tabel PIC menampilkan breakdown per-PIC secara informatif. Definisi client baru: company yang belum pernah muncul di transaksi manapun sebelum periode ini (first-ever), dihitung otomatis dari data transaksi yang ada tanpa perlu input manual.

### UX — Animasi

- **Animasi halaman Trend Revenue** — Semua elemen halaman kini muncul dengan animasi terurut saat load: 4 kartu KPI slide-up berurutan, angka Aktual/Target/Achievement count-up dari nol, panel chart fade-up, baris tabel fade-in satu per satu. Bar chart stagger per kolom (50ms antar bulan). Berlaku di kedua project.

- **Animasi form Input Transaksi** — Halaman Tambah Transaksi (Exhibition, Media, Gudang) kini menampilkan setiap field secara berurutan dengan animasi slide-up stagger. Tombol Kalkulasi dan Simpan muncul paling terakhir setelah semua field tampil. Berlaku di kedua project.

- **Focus animation input global** — Seluruh input, select, dan textarea di semua halaman kini memiliki animasi fokus yang lebih terasa: border hijau, glow shadow, dan naik 1px saat diklik. Transisi smooth cubic-bezier 200ms.

---

## Version 2.2 — 6 Mei 2026

### UX — Dashboard & Laporan

- **KPI Aktual merah saat belum capai target** — Angka Aktual pada kartu KPI atas tampil berwarna merah apabila nilai aktual masih di bawah target bulanan. Berlaku di dashboard, print preview/printout, dan Display TV.

- **Dial target Display TV berwarna dinamis** — Ring/dial di layar Display TV kini mengikuti skema warna achievement: hijau (≥ 100%), amber (≥ 80%), merah (< 80%).

- **Occupancy >100% bold merah di laporan cetak** — Kolom % Occupancy tampil bold merah apabila nilainya melebihi 100%.

- **Nama PIC tidak terpotong di Display TV** — Teks dibungkus ke baris berikutnya sehingga nama selalu terbaca lengkap.

---

## Version 2.1 — 5 Mei 2026

### Keamanan

- **Proteksi brute force login** — Setelah 5 kali login gagal, akun dikunci selama 5 menit. Counter disimpan di sesi dan dicatat di audit log.

- **Perbaikan session fixation** — `session_regenerate_id(true)` dipanggil tepat sebelum `$_SESSION['user']` diisi saat login berhasil.

### Perbaikan Bug

- **Permission `manage_deleted` dapat diatur via Role & Permission.**

- **Highlight occupancy 100% tampil saat dicetak** — Diperbaiki dengan `print-color-adjust: exact`.

### Performa

- **Fix N+1 query di `periods()`** — Sekarang berjalan dengan tepat 2 query menggunakan `IN (...)`.

### UX

- **Format separator ribuan pada input Rate dan Potensi Bulanan.**

---

## Version 2.0 — 5 Mei 2026

### Arsitektur & Performa

- **Refactor struktural** — `index.php` dari ~4.830 baris menjadi 231 baris. Seluruh fungsi halaman dipindahkan ke modul terpisah di `app/pages/`.

- **Lazy loading halaman** — Hanya 1 file halaman dimuat sesuai route aktif. File I/O per request berkurang dari 10 menjadi 1.

- **Eliminasi query sia-sia per request** — Install check dan permission matrix dikache di sesi (refresh 5 menit).

- **OPcache diaktifkan** — Memory 128 MB, max 10.000 file, JIT mode `tracing` 64 MB.

- **Realpath cache** — TTL dinaikkan dari 120 ke 600 detik.

- **Gzip compression** — `mod_deflate` diaktifkan. Ukuran respons berkurang rata-rata ~60%.

- **Browser caching asset** — CSS, JS, gambar dikache 1 tahun via `Cache-Control`.

- **Security headers** — `X-Content-Type-Options: nosniff` dan `X-Frame-Options: SAMEORIGIN`.

- **Index database tambahan** — `transactions`, `transaction_allocations`, `audit_logs`.

---

## Version 1.12 — 30 April 2026

### Fitur Baru

- **Nama Brand di list transaksi.**

- **Achievement per PIC di Perbandingan Periode** — Tabel tambahan dengan delta VS P1↔P2 dan VS P1↔P3.

### Perbaikan

- **Edit Contact Person di Master Client** — Variabel `$pdo` tidak ter-capture di closure layout. Sudah diperbaiki.

- **Rate Rata-rata/Bulan menggunakan hari aktual bulan** (`$periodDays`) sebagai pembagi.

- **Subtotal Rate Rata-rata menggunakan rata-rata sederhana** antar unit dalam satu grup.

- **Highlight baris PIC tercapai** — Hijau muda di dashboard dan laporan cetak.

- **Highlight baris occupancy 100%** di laporan cetak.

---

## Version 1.11.1 — 30 April 2026

- **Anti double-submit** — Tombol submit disabled setelah diklik pertama kali di seluruh form.

---

## Version 1.11 — 30 April 2026

- **Field Nama Brand di Master Client.**

- **Nama Brand tampil di dropdown transaksi.**

---

## Version 1.10 — 30 April 2026

- **Indikator PIC terendah** — Emoji 😢 untuk PIC achievement terendah.

- **Display TV Gabungan** — `display-tv.html` untuk menampilkan eWalk dan Pentacity berdampingan.

---

## Version 1.9 — 29 April 2026

- **Filter status PIC di Master PIC** — Tab Aktif / Tidak Aktif / Arsip / Semua.

- **Role Administrasi** ditambahkan ke sistem.

- **Format angka otomatis pada field Target Amount.**

---

## Version 1.8 — 29 April 2026

- **Format angka otomatis pada field Override Aktual.**

---

## Version 1.7 — 29 April 2026

- **Eliminasi dependency eksternal** — Google Fonts diganti system font; Chart.js dipindahkan ke lokal.

- **Panduan Pengguna diperbarui** dengan ilustrasi UI berbasis HTML/CSS.

---

## Version 1.6 — 27 April 2026

- **Export Excel** — List Transaksi, Laporan PIC, Analisa Market Client (`.xlsx` tanpa library eksternal).

- **Riwayat Perubahan Transaksi** — Timeline audit trail per transaksi dengan diff nilai lama vs baru.

---

## Version 1.5 — 26 April 2026

- **Ikon mata pada field password login.**

- **Optimasi performa database** — Index tambahan pada kolom-kolom yang sering diquery.

- **Rename database** — `cl_achievement` → `clara_ewalk`.

- **Contact Person di detail alokasi** — Nama dan nomor telepon tampil dan dapat diklik.

- **Halaman Laporan PIC** — Ringkasan achievement PIC per periode, cetak A4, permission `view_pic_report`.

---

## Version 1.4 — 26 April 2026

- **No. Invoice Accurate** — Referensi ke sistem akuntansi Accurate.

- **Filter di Analisa Market Client** — Jenis Usaha, Skala, Segmen.

- **Fix edit transaksi** — Client & Contact Person tidak terpilih otomatis akibat type mismatch ID.

---

## Version 1.3 — 25 April 2026

- **Profil bisnis client** — Jenis Usaha, Skala, Asal Brand, Target Segmen, Channel, Tags.

- **Halaman Analisa Market Client** — Distribusi, KPI, revenue per jenis usaha.

- **Kelola Opsi Dropdown** — CRUD opsi pilihan dropdown via `master_lookup_options`.

- **Sidebar Admin group** — Item admin dikelompokkan dan disembunyikan by default.

---

## Version 1.2 — 25 April 2026

- **Nama aplikasi dinamis** dari `APP_NAME` di `.env`.

- **Copyright sidebar**, favicon, session timeout 2 jam dengan countdown peringatan.

---

## Version 1.1 *(perdana internal)*

- Rilis internal perdana: dashboard, input transaksi, master data, TV display.

---

*Dokumen ini diperbarui setiap ada perubahan versi program.*
