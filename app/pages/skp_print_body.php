<?php
/**
 * Partial isi dokumen SKP (tanpa <html>/<head>/letterhead) — dipakai oleh
 * skp_print_template.php DAN sebagai lampiran "SKP Final" di berkas Legal.
 * CSS di-scope ke .skpdoc agar tidak bentrok dgn template induk.
 * Vars wajib: $skp, $d (snapshot), $a (amounts), $rp, $chk. Opsional $h.
 */
$h = $h ?? fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
// Partial ini juga dipakai lampiran Legal (contract_legal_print) yang tak memuat
// skp.php → pastikan helper ketentuan tersedia.
if (!function_exists('skp_terms')) require_once __DIR__ . '/skp.php';
if (!function_exists('skp_doc_title')) require_once __DIR__ . '/skp_modules.php';
require_once dirname(__DIR__) . '/Paraf.php';

/**
 * Paraf bergambar yang ditempel di posisi tetap pada halaman.
 *
 * Bentuk & koordinatnya TIDAK dibaca dari pengaturan yang berlaku sekarang,
 * melainkan dari yang sudah dikunci ke dokumen ini saat orangnya memaraf —
 * supaya dokumen yang sudah diserahkan ke client tidak ikut berubah ketika
 * pemeriksanya menggeser parafnya untuk dokumen berikutnya.
 *
 * Dipakai dua kali dengan cara berbeda: pratinjau HTML menempelkannya sebagai
 * elemen absolut di dalam kertas, sedangkan PDF memakai WriteFixedPosHTML
 * milik mPDF. Keduanya membaca milimeter yang sama persis.
 */
$PARAF_OVERLAY = [];   // mode manual — ditempel pada koordinat halaman
foreach (($d['paraf'] ?? []) as $iPf => $pf) {
    $set = $pf['paraf'] ?? null;
    if (!$set || !in_array($pf['action'] ?? '', ['paraf', 'approve'], true)) continue;
    $kapan = ($pf['waktu'] ?? '') !== '' ? date('d/m/Y H:i', strtotime((string) $pf['waktu'])) : '';

    // Mode OTOMATIS tidak mencetak apa pun di surat. Dulu parafnya keluar
    // sebagai baris "Diperiksa sebelum disetujui: Nama (Jabatan) — tanggal" di
    // bawah blok tanda tangan; baris itu bukan bagian dari surat yang diberikan
    // ke client — jejak pemeriksaannya tetap ada di halaman verifikasi QR dan
    // di rantai persetujuan pada halaman dokumen.
    //
    // Snapshot lama belum punya kunci 'mode' — dan pada masanya mode otomatis
    // memang belum ada, jadi semuanya manual. Default 'manual' di sini membuat
    // dokumen yang sudah terbit tetap tercetak persis seperti aslinya.
    if (($set['mode'] ?? 'manual') !== 'manual') continue;
    $sumberGbr = !empty($PDF_MODE) ? 'file' : 'web';
    $isi = Paraf::html($set, (string) ($pf['nama'] ?? ''), (string) ($pf['role_name'] ?? ''), $kapan, $sumberGbr);
    if ($isi === '') continue;
    $PARAF_OVERLAY[] = [
        'html' => $isi,
        'x'    => (float) $set['pos_x'],
        'y'    => (float) $set['pos_y'],
        'w'    => (float) $set['lebar'],
    ];
}
// Penomoran titik potong halaman dimulai dari nol tiap kali surat dirender,
// dan bagian yang memotong dirinya sendiri (daftar bernomor) diberi tahu titik
// mana yang sedang dipilih.
skp_potong_kelas(true);
skp_potong_dipilih((int) ($POTONG ?? 0));
$skpNotes = skp_terms();
// Nama di blok "Mengetahui": manajer yang tercatat di pengaturan
// (doc_manager_name). Tanpa itu, dipakai nama yang menekan tombol Setujui —
// yang bisa saja superadmin yang menyetujui atas nama manajer.
$skpManager = '';
if (function_exists('get_setting') && class_exists('Database')) {
    try { $skpManager = trim((string) get_setting(Database::connect(), 'doc_manager_name', '')); }
    catch (Throwable $e) { $skpManager = ''; }
}
if ($skpManager === '') $skpManager = (string) ($skp['approved_by'] ?? '-');
// Nama lengkap juga untuk yang "Mengetahui" — baik yang disetel di Pengaturan
// maupun nama penyetuju yang terbaca dari dokumennya.
if ($skpManager !== '' && $skpManager !== '-' && function_exists('clara_nama_lengkap') && class_exists('Database')) {
    try { $skpManager = clara_nama_lengkap(Database::connect(), $skpManager, (int) ($skp['property_id'] ?? 0)); }
    catch (Throwable $e) { /* dibiarkan memakai nama pendeknya */ }
}
// Gudang (sks) & Media (fu) memakai badan dokumen sendiri; teksnya dari snapshot
// template yang terkunci saat approve.
$skpDocType = (string) ($skp['doc_type'] ?? 'skp');
$skpTpl     = $d['tpl'] ?? [];
$skpToday = date('d') . ' ' . ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'][(int) date('n')] . ' ' . date('Y');
$skpScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$skpDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$skpVerifyUrl = $skpScheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $skpDir . '/?r=doc_verify&token=' . ($skp['sign_token'] ?? '');
// Di PRATINJAU kotak QR tetap dirender meski tokennya belum terbit. Tanpa itu
// kedua kolom berdiri kosong dan pemeriksanya tidak bisa menilai apakah surat
// ini sudah benar — padahal di surat asli keduanya memang berisi QR, bukan
// tanda tangan.
$skpHasQr = !empty($skp['sign_token']) || !empty($PRATINJAU);
?>
<style>
.skpdoc .doc-title { text-align: center; font-size: 16px; font-weight: bold; letter-spacing: .5px; margin: 0 0 2px; text-transform: uppercase; color: #111; }
.skpdoc .doc-no { text-align: center; font-size: 11px; color: #555; margin-bottom: 14px; }
/* Kota & tanggal: RATA KIRI di semua jenis surat, sejajar kolom tanda tangan
   pertama di bawahnya. Dibuat sebagai kelas (bukan gaya sebaris) supaya
   penyesuai halaman bisa merapatkannya. */
.skpdoc .tgl-surat { text-align: left; margin-top: 16px; }
/* Bagian yang SELALU mulai di halaman baru, bukan sekadar ditawarkan sebagai
   titik potong kepada penyesuai halaman. */
/* Bagian yang memulai halaman baru TIDAK perlu lagi dijaga agar utuh: ia
   sudah mulai dari puncak halaman kosong. Memberi dua perintah sekaligus
   (mulai halaman baru + jangan dipotong) membuat mPDF membuka halaman lalu
   memindahkan isinya lagi — hasilnya satu halaman kosong di tengah surat. */
.skpdoc .potong-wajib { page-break-before: always; margin-top: 0; page-break-inside: auto; }
/* SUBJUDUL DAN ISINYA TIDAK PERNAH TERPISAH HALAMAN. Satu BAGIAN = judul +
   isinya, dibungkus satu blok yang tidak boleh terpotong; kalau sisa halaman
   tidak cukup, bagian itu pindah SELURUHNYA ke halaman berikutnya.
   page-break-after pada judulnya saja tidak cukup — mPDF mengabaikannya.
   Pembungkusnya SATU LAPIS: memberi page-break-inside:avoid pada tabel DI
   DALAM blok yang juga avoid membuat mPDF berputar sampai batas waktu PHP
   (Mpdf.php:7916), bukan sekadar lambat. */
.skpdoc .bagian { page-break-inside: avoid; }
/* Pengecualian untuk rincian bentuk "bulanan" yang berjadwal: bagian A
   sampai jadwal pembayaran bisa lebih dari dua puluh baris, kerap melebihi
   sisa halaman. Kalau bloknya tetap wajib utuh, SELURUH tabel pindah ke
   halaman berikutnya dan halaman sebelumnya ditinggal separuh kosong —
   justru bentuk yang dihindari clara_kirim_pdf_rapi(). Jadi di sini tabelnya
   boleh terbelah, tapi tidak di tengah baris: tiap <tr> tetap utuh sehingga
   nominal tidak pernah terpisah dari nama biayanya. */
.skpdoc .bagian.panjang { page-break-inside: auto; }
.skpdoc .bagian.panjang table.pay tr { page-break-inside: avoid; }
/* SATU BAGIAN RINCIAN = SATU KELOMPOK YANG UTUH. Tabelnya boleh terbelah antar
   bagian, tapi tidak di dalam sebuah bagian: judul "C. Biaya Listrik" tidak
   pernah tertinggal sendirian di kaki halaman, dan "Grand Total" — yang
   MENJUMLAHKAN baris-baris di atasnya — tidak pernah terlempar sendirian ke
   puncak halaman berikutnya, terbaca seolah tagihan baru yang berdiri sendiri.
   Tiap kelompok paling banyak enam baris, jauh di bawah satu halaman, jadi
   tidak ada kelompok yang mustahil ditempatkan.
   Caranya lewat tr, bukan tbody: mPDF hanya mengenal page-break-before/after
   pada <tr> (Mpdf\Tag\Tr::open) — page-break-inside pada <tbody> dilewatinya
   tanpa pesan apa pun, jadi terlihat seperti berhasil padahal tidak.
   Aturannya ikut ditulis sebagai style langsung pada barisnya: mPDF membaca
   CSS untuk <tr> lewat MergeCSS, dan pemilih berantai yang panjang tidak
   selalu ia cocokkan. Kelasnya tetap ada untuk pratinjau HTML di browser. */
.skpdoc table.pay tr.nb { page-break-before: avoid; }
.skpdoc .sec { font-size: 11px; font-weight: bold; text-transform: uppercase; letter-spacing: .04em; color: #0D9488; border-bottom: 1px solid #d1d5db; padding-bottom: 3px; margin: 14px 0 7px; page-break-after: avoid; }
.skpdoc table.kv { width: 100%; border-collapse: collapse; }
.skpdoc table.kv td { padding: 2.5px 0; vertical-align: top; border: none; font-size: 11px; }
.skpdoc table.kv td.l { width: 38%; color: #374151; }
.skpdoc table.kv td.c { width: 3%; }
.skpdoc table.kv td.v { font-weight: bold; }
/* Form Utilities: kolom keterangan ikut tebal, seperti formulir kertasnya. */
.skpdoc table.kv.tebal td.l { font-weight: bold; color: #111; }
.skpdoc table.pay { width: 100%; border-collapse: collapse; margin-top: 3px; }
.skpdoc table.pay td { padding: 4px 6px; border: 1px solid #e5e7eb; font-size: 11px; }
.skpdoc table.pay td.lbl { width: 60%; } .skpdoc table.pay td.amt { text-align: right; font-weight: bold; white-space: nowrap; }
/* Butir di dalam bagian (a, b, c ...). Menjoroknya dipasang sebagai PADDING,
   bukan rangkaian &nbsp;: spasi hanya mendorong baris PERTAMA, sehingga butir
   yang teksnya panjang — "Pembayaran Periode Pertama (8 Nov. 2026 s.d 7 Des.
   2026) dan Terakhir (...)" — melipat ke baris kedua yang mulai mepet di tepi
   kiri sel, tidak sejajar dengan apa pun.
   text-indent negatif menarik baris pertamanya kembali ke tempat huruf urutnya,
   jadi "a." tetap di luar dan seluruh baris sambungannya rata di bawah kata
   pertama teksnya. */
.skpdoc table.pay td.sub { padding-left: 7mm; text-indent: -3mm; }
/* Satu tingkat lebih dalam lagi: pecahan DI DALAM sebuah butir jadwal
   ("- Biaya Sewa", "- PPN 12%", "- Biaya Sewa + PPN"). Jarak joroknya
   dibuat jelas berbeda dari butir induknya supaya terbaca sebagai uraian
   angka butir itu, bukan tiga tagihan baru yang berdiri sendiri.
   Angka komponennya TIDAK ditebalkan. Yang benar-benar ditransfer client
   adalah baris terakhir; kalau ketiganya sama tebal, mata menangkap tiga
   nominal setara dan surat yang tadinya memperjelas malah membingungkan. */
.skpdoc table.pay td.sub2 { padding: 1px 6px 1px 13mm; text-indent: -3mm; }
/* Form Utilities. Daftar centangnya panjang dan seluruhnya berupa kotak, jadi
   barisnya diberi napas lebih daripada tabel pembayaran SKP — yang justru harus
   padat supaya suratnya tidak tumpah ke halaman berikutnya. Dipisahkan lewat
   kelas .fu supaya keduanya tidak saling menyeret.
   Baris titik TIDAK memakai td.sub2: rincian SKP sengaja dirapatkan sampai 1px,
   dan di tengah tabel yang semua barisnya setinggi sama, baris serapat itu
   terbaca sesak — persis yang dikeluhkan. Yang dipakai hanya menjoroknya. */
.skpdoc table.pay.fu td { padding: 5px 8px; }
/* Penanda ■ / □ / &ndash; berdiri di kolomnya sendiri yang sempit, lalu nama
   itemnya di kolom berikutnya. Nama titik jadi mulai di garis yang sama dengan
   nama item di atasnya — sebelumnya baris titik dijorokkan dengan padding, dan
   tidak pernah benar-benar segaris. Garis di antara keduanya dihapus supaya
   tetap terbaca satu kolom. */
.skpdoc table.pay.fu td.tnd { width: 4%;  text-align: left; padding-right: 0; border-right: none; }
.skpdoc table.pay.fu td.nm  { width: 52%; padding-left: 3px; border-left: none; }
/* Kolom uang: "Rp." berdiri di satu garis, angkanya rata kanan di garis yang
   sama, satuannya menempel di ujung kanan. Lebarnya ditetapkan supaya ketiganya
   lurus ke bawah — tabel yang lebar kolomnya dibiarkan menyesuaikan isi akan
   bergeser setiap kali ada angka yang lebih panjang dari baris lain. */
.skpdoc table.pay.fu td.lbl   { width: 56%; }
/* "Rp." dan angkanya SATU sel yang dirata-KIRI: itu membuat "Rp." berdiri di
   garis yang sama pada tiap baris, sekaligus menahan angkanya tetap menempel di
   sebelahnya. Dipisah jadi dua sel yang masing-masing rata kanan, "Rp." memang
   lurus — tapi angka pendek terlempar ke ujung kolomnya sendiri dan menganga
   jauh dari "Rp." itu. Satuannya tetap sel sendiri supaya duduk di ujung kanan.
   Garis di antara keduanya dihapus: keduanya satu kolom uang, bukan dua kotak. */
.skpdoc table.pay.fu td.nilai { width: 26%; text-align: left; white-space: nowrap; font-weight: bold; border-right: none; }
.skpdoc table.pay.fu td.nilai.kosong { text-align: center; font-weight: normal; }
.skpdoc table.pay.fu td.sat   { width: 18%; text-align: right; white-space: nowrap; font-weight: normal; color: #374151; border-left: none; }
.skpdoc table.pay td.amt.lemah { font-weight: normal; color: #374151; }
.skpdoc table.pay tr.grand td { background: #f0fdfa; font-weight: bold; color: #0f766e; }
.skpdoc .chk { font-size: 13px; }
.skpdoc table.notes { width: 100%; border-collapse: collapse; margin-top: 4px; }
.skpdoc table.notes tr { page-break-inside: avoid; }
.skpdoc table.notes td.nn { width: 20px; vertical-align: top; font-weight: bold; font-size: 11px; color: #374151; }
.skpdoc table.notes td.nt { font-size: 11px; color: #374151; line-height: 1.45; padding-bottom: 3px; text-align: justify; }
/* Jarak sebelum blok tanda tangan dibuat selebar satu baris kosong supaya
   batas antara isi surat dan tanda tangan jelas terlihat. */
/* overflow:wrap mematikan penyusutan huruf otomatis milik mPDF: tanpa ini
   mPDF mengecilkan SELURUH isi tabel supaya muat kolom (huruf tanda tangan
   tercetak 8,5pt padahal isi suratnya 11pt). Dengan wrap, kata yang terlalu
   panjang dipotong ke baris berikutnya dan ukuran hurufnya dipertahankan. */
.skpdoc table.sign { width: 100%; border-collapse: collapse; margin-top: 7mm; page-break-inside: avoid; table-layout: fixed; overflow: visible; }
/* Isi SEMUA kolom rata tengah. Kolom tepi dibuat lebih sempit daripada kolom
   tengah supaya titik tengahnya bergeser ke luar — blok pertama duduk lebih
   mepet ke garis kiri dan blok terakhir lebih mepet ke garis kanan, tanpa
   ada yang jadi rata kiri/rata kanan. */
/* Ukuran huruf blok tanda tangan dipasang di SEL-nya, bukan di div di
   dalamnya: mPDF mewariskan font-size dari sel ke isinya, tetapi aturan
   bersatuan pt yang ditulis pada div di dalam sel tidak tersalur. */
.skpdoc table.sign td.col { width: 22%; padding: 0; border: none; vertical-align: bottom; text-align: center; }

.skpdoc table.sign td.tengah { width: 56%; }
.skpdoc table.sign td.col img { max-width: 100%; height: auto; }
/* Baris jabatan kolom ("Hormat Kami," + nama PT) menempel ke DASAR barisnya,
   jadi berapa pun barisnya, ruang tanda tangan di bawahnya tetap mulai pada
   ketinggian yang sama di ketiga kolom. */
/* SELURUH blok tanda tangan — keterangan kolom, nama, dan jabatan — seukuran
   BADAN SURAT. Satu ukuran dari atas sampai bawah, tidak ada yang menonjol
   sendiri; ukurannya diwarisi dari sel di atas. */
.skpdoc table.sign td.peran { color: #6b7280; line-height: 1.3; padding-bottom: 1.2mm; }
/* Ruang tanda tangan: tingginya dikunci supaya muat QR / coretan / ruang
   kosong bergaris, dan isinya menempel ke dasar — itulah yang membuat nama
   ketiga penanda tangan sejajar, apa pun isinya. */
.skpdoc table.sign td.sigarea { height: 20mm; }
/* Baris nama menempel ke ATAS: kolom penyewa bisa punya satu baris tambahan
   ("Ditandatangani elektronik ..."), dan kalau barisnya rata bawah justru
   namanya yang terangkat sendiri. */
.skpdoc table.sign td.nama { vertical-align: top; }
/* Nama & jabatan sedikit lebih besar daripada paragraf surat, tidak
   ditebalkan; jabatan dimiringkan. */
.skpdoc .name { display: block; padding-top: 3px; line-height: 1.3; }
.skpdoc .jab { display: block; font-style: italic; line-height: 1.3; }
.skpdoc .ttd-ket { display: block; font-style: normal; color: #6b7280; font-size: 8px; }
.skpdoc .qrbox { width: 70px; height: 70px; margin: 0 auto 3px; }
.skpdoc .qrbox img, .skpdoc .qrbox svg { width: 70px !important; height: 70px !important; display: block; }
.skpdoc .qrhint { font-size: 7.5px; color: #6b7280; margin-bottom: 3px; }
/* Keterangan dalam kurung tetap ramping walau induknya tebal — mPDF tidak
   mengenal font-weight angka, jadi "normal" ditulis eksplisit di sini. */
.skpdoc .muted { color: #6b7280; font-weight: normal; }

/* Gudang (SKS) & Media (FU) mengikuti bentuk dokumen kertas: Calibri (dipakai
   penggantinya yang metriknya sama, Carlito), judul tebal bergaris bawah,
   paragraf rata kiri-kanan, tabel harga berkepala biru tua. */
.skpdoc.kertas { font-family: carlito, sans-serif; font-size: 11pt; color: #000; line-height: 1.32; }
.skpdoc.kertas .doc-title { font-size: 12pt; font-weight: bold; text-decoration: underline; letter-spacing: 0; margin-bottom: 1px; }
.skpdoc.kertas .doc-sub { text-align: center; font-weight: bold; font-size: 12pt; margin-bottom: 9px; }
.skpdoc.kertas p { margin: 0 0 3px; }
.skpdoc.kertas .just { text-align: justify; margin: 7px 0; }
.skpdoc.kertas table.idn { width: 100%; border-collapse: collapse; margin: 0 0 2px; font-family: carlito, sans-serif; }
.skpdoc.kertas table.idn td { padding: 0 0 1px; font-size: 11pt; vertical-align: top; font-family: carlito, sans-serif; }
.skpdoc.kertas table.idn td.l { width: 56mm; padding-left: 6mm; }
.skpdoc.kertas table.idn td.c { width: 4mm; }
.skpdoc.kertas table.harga { width: 100%; border-collapse: collapse; margin: 4px 0 3px; }
.skpdoc.kertas table.harga th { background: #1F3864; color: #fff; font-weight: bold; font-size: 11pt; text-align: center; padding: 4px 5px; border: 0.6pt solid #000; }
.skpdoc.kertas table.harga { font-family: carlito, sans-serif; }
.skpdoc.kertas table.harga th { font-size: 9.5pt; padding: 4px 3px; }
.skpdoc.kertas table.harga td { background: #D9E2F3; border: 0.6pt solid #000; padding: 6px 7px; font-size: 9.5pt; line-height: 1.45; vertical-align: middle; font-family: carlito, sans-serif; }
.skpdoc.kertas table.harga td.n { text-align: center; }
.skpdoc.kertas table.harga td.ket { text-align: left; }
/* Surat gudang berharga bertahap: "Rp" rata kiri dan angkanya rata kanan, tanpa
   garis di antaranya, seperti di surat kertasnya. */
.skpdoc.bertahap table.idn td.l { white-space: nowrap; }
.skpdoc.kertas table.tahap td.n { padding: 5px 3px; }
.skpdoc.kertas table.tahap td.rp { border-right: none; padding: 5px 0 5px 4px; text-align: left; width: 6mm; }
.skpdoc.kertas table.tahap td.nom { border-left: none; padding: 5px 4px 5px 0; text-align: right; white-space: nowrap; }
.skpdoc.kertas table.tahap td.masa { width: 17mm; }
.skpdoc.kertas table.tahap td.ket { padding: 4px 4px; font-size: 9pt; line-height: 1.3; }
.skpdoc.kertas .kaki { font-style: italic; font-weight: bold; font-size: 10pt; margin: 4px 0 12px; }
.skpdoc.kertas .bayar { font-weight: bold; margin: 8px 0 0; }
.skpdoc.kertas p.judul-aturan { margin-top: 16px; }
/* Daftar peraturan gudang utuh satu halaman bersama judulnya. */
.skpdoc.kertas p.judul-aturan { page-break-after: avoid; }
.skpdoc.kertas ol.aturan { margin: 2px 0 0 6mm; padding: 0; page-break-inside: avoid; }
.skpdoc.kertas table.harga { page-break-inside: avoid; }
.skpdoc.kertas ol.aturan li { text-align: justify; margin-bottom: 2px; }
/* Blok tanda tangan surat gudang SAMA PERSIS dengan SKP — ukuran huruf dan
   lebar kolomnya tidak lagi mengikuti satuan pt badan suratnya. Dulu dibuat
   ikut (12,5pt = 16,7px) dan hasilnya jauh lebih besar daripada surat lain,
   sehingga antar surat terlihat tidak konsisten. Yang tersisa khas kertas
   cuma warnanya: hitam, bukan abu-abu. */
/* mPDF TIDAK mewariskan font-family ke dalam sel tabel — tanpa penyebutan
   ulang, blok tanda tangan surat gudang tercetak dengan huruf berkait
   (serif) sementara badan suratnya Carlito. Sama seperti yang sudah
   dilakukan pada table.idn dan table.harga di atas. */
.skpdoc.kertas table.sign td, .skpdoc.kertas table.sign td.peran,
.skpdoc.kertas .name, .skpdoc.kertas .jab, .skpdoc.kertas .qrhint,
.skpdoc.kertas .ttd-ket { font-family: carlito, sans-serif; }
/* Badan surat gudang 11pt, jadi blok tanda tangannya pun 11pt — seukuran
   "Peraturan Sewa Gudang :" dan poin-poinnya. Angka px di atas akan terbaca
   jauh lebih kecil di surat bersatuan pt. */
.skpdoc.kertas table.sign td.peran { color: #000; }
.skpdoc.kertas .name { color: #000; }
.skpdoc.kertas .jab  { color: #000; }
/* HANYA surat gudang: kolom tanda tangannya dilebarkan. Kolom pertamanya
   menyebut nama penanda tangan sebelah mal — "PT. Wulandari Bangun Laksana,
   Tbk." — dan pada Carlito 11pt nama itu selebar 58,4 mm, sedangkan kolom 22%
   cuma 39,2 mm dari 178 mm isi surat. Hasilnya nama PT tercetak pecah dua
   baris. 36% = 64,1 mm, satu baris penuh.
   Kolom tepi KIRI dan KANAN harus tetap sama lebar: titik tengah kolom tengah
   = kiri + setengah tengah, jadi begitu salah satu tepinya berbeda, tanda
   tangan Manager di tengah ikut bergeser dari sumbu kertas. Sisanya 28%
   (49,8 mm) — masih lebih lebar daripada "Casual Leasing Manager" (38,5 mm)
   dan kotak QR-nya.
   Surat lain (SKP, Form Utilities) tidak ikut: kolom pertamanya hanya berbunyi
   "Dibuat Oleh," sehingga tidak pernah pecah, dan melebarkannya justru
   menggeser blok tanda tangan yang sudah pas. */
.skpdoc.kertas table.sign td.col    { width: 36%; }
.skpdoc.kertas table.sign td.tengah { width: 28%; }
/* Penjaga sama seperti Surat Penawaran: nama PT tetap satu baris. Kelebihan
   huruf melebar ke kolom tengah, tidak ke luar kertas. */
.skpdoc.kertas table.sign td.peran.kiri { white-space: nowrap; }
</style>
<?php /* Lapisan pemadatan OTOMATIS. Kosong pada keadaan biasa; hanya terisi
         kalau penyesuai halaman di skp.php memutuskan surat ini "nanggung".
         Ditaruh SESUDAH gaya utama supaya menimpanya. */ ?>
<?= skp_css_rapat((int) ($RAPAT ?? 0)) ?>
<?php
/* Ukuran huruf blok tanda tangan = ukuran BADAN SURAT, dan IKUT TURUN
   bersama isinya saat penyesuai halaman merapatkan surat — kalau tidak,
   begitu isinya dimampatkan tanda tangannya jadi lebih besar sendiri.
   Satuannya ikut jenis surat: gudang memakai pt (isinya 11pt), surat lain
   px (isinya 11px). Ditulis dari PHP dan ditaruh SESUDAH lapisan pemadatan,
   karena aturan bersatuan pt yang ditumpuk lewat ".skpdoc.kertas ..." tidak
   tersalur ke dalam sel tabel di mPDF. */
/* Baris kota & tanggal ikut ukuran yang sama — ia satu kesatuan dengan blok
   tanda tangan di bawahnya. */
$skpUkuranTtd = $skpDocType === 'sks'
    ? ['11pt', '11pt', '10.5pt', '10pt'][min(3, (int) ($RAPAT ?? 0))]
    : ['11px', '11px', '10.5px', '10px'][min(3, (int) ($RAPAT ?? 0))];
?>
<style>.skpdoc table.sign td, .skpdoc .tgl-surat { font-size: <?= $skpUkuranTtd ?>; }</style>
<?= skp_css_potong((int) ($POTONG ?? 0)) ?>
<div class="skpdoc<?= $skpDocType === 'sks' ? ' kertas' . (skp_tahap_aktif($d['detail'] ?? null) ? ' bertahap' : '') : '' ?>">
    <div class="doc-title"<?= $skpDocType === 'sks' ? ' style="font-weight:bold;text-decoration:underline"' : '' ?>><?= $h(skp_doc_heading($skpDocType, $skpTpl)) ?></div>
    <?php if ($skpDocType === 'sks'): ?>
    <div class="doc-sub" style="font-weight:bold"><?= $h($d['property_name'] ?? '') ?></div>
    <?php /* Nomor surat RATA TENGAH, satu sumbu dengan judul & nama properti —
             persis Surat Konfirmasi Pameran. Sebelumnya rata kanan sehingga
             kepala suratnya terlihat tidak sejajar. Berlaku untuk pratinjau
             maupun surat jadi, karena keduanya memakai berkas ini. */ ?>
    <div class="doc-no" style="margin-top:-6px">No. <?= $h($skp['skp_no']) ?></div>
    <?php else: ?>
    <div class="doc-no">No. <?= $h($skp['skp_no']) ?></div>
    <?php endif; ?>

    <?php if ($skpDocType !== 'skp'): ?>
    <?php /* Form Utilities langsung masuk ke Data Permohonan — tanggalnya sudah
             jadi baris pertama di sana, seperti formulir kertasnya. */ ?>
    <?php if ($skpDocType === 'sks'): ?>
    <p>Pada hari ini, <?= $h(skp_hari($d['doc_date'] ?? date('Y-m-d'))) ?> <?= $h(skp_tgl($d['doc_date'] ?? date('Y-m-d'))) ?> dibuat dan ditandatangani <strong><?= $h(skp_doc_heading($skpDocType, $skpTpl)) ?></strong> oleh dan antara:</p>
    <p>Kami yang bertanda tangan dibawah ini :</p>
    <?php endif; ?>
    <?= skp_detail_print($skpDocType, $d, $skpTpl) ?>
    <?php else: ?>

    <div class="bagian">
    <div class="sec">Identitas Penyewa</div>
    <table class="kv">
        <tr><td class="l">Nama Perusahaan</td><td class="c">:</td><td class="v"><?= $h($d['company_name'] ?? '-') ?></td></tr>
        <tr><td class="l">Nama Penanggung Jawab</td><td class="c">:</td><td class="v"><?= $h($d['cp_name'] ?? '-') ?></td></tr>
        <tr><td class="l">Alamat Kantor / PJ</td><td class="c">:</td><td class="v"><?= $h($d['address'] ?? '-') ?></td></tr>
        <tr><td class="l">Nomor KTP Penanggung Jawab</td><td class="c">:</td><td class="v"><?= $h($d['ktp_pj'] ?? '-') ?></td></tr>
        <tr><td class="l">Nomor Telepon</td><td class="c">:</td><td class="v"><?= $h($d['phone'] ?? '-') ?></td></tr>
    </table>
    </div>

    <?php
    $att = $d['attachments'] ?? [];
    $hasOffer = !empty($d['offer_no']);
    if ($hasOffer || $att):
        $fn = fn($k) => isset($att[$k]) ? ' <span class="muted" style="font-weight:normal">(' . $h($att[$k]) . ')</span>' : '';
    ?>
    <div class="bagian<?= skp_potong_kelas() ?>">
    <div class="sec">Lampiran Dokumen</div>
    <table class="kv">
        <?php if ($hasOffer): ?><tr><td class="l">Surat Penawaran Final</td><td class="c">:</td><td class="v chk"><span style="color:#0D9488">■</span> <span class="muted" style="font-weight:normal">No. <?= $h($d['offer_no']) ?></span></td></tr><?php endif; ?>
        <tr><td class="l">Copy KTP Penanggung Jawab</td><td class="c">:</td><td class="v chk"><?= $chk(isset($att['ktp']) || ($d['admin_ktp'] ?? 0)) ?> <span class="muted" style="font-weight:normal"><?= !empty($d['ktp_pj']) ? 'No. ' . $h($d['ktp_pj']) : '' ?></span><?= $fn('ktp') ?></td></tr>
        <tr><td class="l">Copy NPWP</td><td class="c">:</td><td class="v chk"><?= $chk(isset($att['npwp']) || ($d['admin_npwp'] ?? 0)) ?> <span class="muted" style="font-weight:normal"><?= !empty($d['npwp']) ? 'No. ' . $h($d['npwp']) : '' ?></span><?= $fn('npwp') ?></td></tr>
        <tr><td class="l">Copy SIUP</td><td class="c">:</td><td class="v chk"><?= $chk(isset($att['siup']) || ($d['admin_siup'] ?? 0)) ?> <span class="muted" style="font-weight:normal"><?= !empty($d['siup']) ? 'No. ' . $h($d['siup']) : '' ?></span><?= $fn('siup') ?></td></tr>
        <tr><td class="l">Bukti Transfer</td><td class="c">:</td><td class="v chk"><?= $chk(isset($att['bukti_transfer'])) ?><?= $fn('bukti_transfer') ?></td></tr>
        <?php if (isset($att['pengajuan'])): ?><tr><td class="l">Dokumen Pengajuan</td><td class="c">:</td><td class="v chk"><span style="color:#0D9488">■</span><?= $fn('pengajuan') ?></td></tr><?php endif; ?>
    </table>
    </div>
    <?php endif; ?>

    <?php
    /* Dokumen paket menyebut SELURUH lokasinya di kepala dokumen. Tanpa ini,
       dokumen gabungan 4 lokasi tercetak "1 lokasi, 20 m²" — dan pemeriksa
       (asst. manager & manager) tidak punya cara tahu sisanya ada. Dokumen yang
       sudah disetujui sebelum perbaikan ini rinciannya diambil dari Surat
       Penawaran saat dicetak; angka pembayarannya tetap dari snapshot. */
    $kmpSkp    = array_values((array) ($d['bundle_items'] ?? []));
    $adaKmp    = count($kmpSkp) >= 2;
    $luasKmp   = array_sum(array_map(fn($x) => (float) ($x['luas'] ?? 0), $kmpSkp));
    $lantaiKmp = implode(', ', array_values(array_unique(array_filter(
        array_map(fn($x) => trim((string) ($x['lantai'] ?? '')), $kmpSkp),
        fn($x) => $x !== '' && $x !== '-'))));
    $lokSkp = $adaKmp ? 'Paket — ' . count($kmpSkp) . ' lokasi' : (string) ($d['location'] ?? '-');
    ?>
    <div class="bagian<?= skp_potong_kelas() ?>">
    <div class="sec">Spesifikasi Tempat &amp; Periode Sewa</div>
    <table class="kv">
        <tr><td class="l">Lokasi</td><td class="c">:</td><td class="v"><?= $h($lokSkp) ?></td></tr>
        <tr><td class="l">Lantai</td><td class="c">:</td><td class="v"><?= $h($adaKmp && $lantaiKmp !== '' ? $lantaiKmp : ($d['floor'] ?? '-')) ?></td></tr>
        <tr><td class="l">Luas Area</td><td class="c">:</td><td class="v"><?= angka($adaKmp && $luasKmp > 0 ? $luasKmp : (float) ($d['area'] ?? 0)) ?> m²</td></tr>
        <?php if (!empty($d['seating_area'])): ?><tr><td class="l">Luas Seating Area</td><td class="c">:</td><td class="v"><?= angka($d['seating_area']) ?> m²</td></tr><?php endif; ?>
        <tr><td class="l">Masa Sewa</td><td class="c">:</td><td class="v"><?= $h(date('d/m/Y', strtotime($d['start_date'])) . ' s/d ' . date('d/m/Y', strtotime($d['end_date']))) ?> (<?= (int) ($d['days'] ?? 0) ?> hari)</td></tr>
        <tr><td class="l">Status Sewa</td><td class="c">:</td><td class="v"><?= $h($d['status_sewa'] ?? '-') ?></td></tr>
        <tr><td class="l">Jenis Usaha / Kegiatan</td><td class="c">:</td><td class="v"><?= $h($d['business_type'] ?? '-') ?></td></tr>
        <tr><td class="l">Produk</td><td class="c">:</td><td class="v"><?= $h(($d['produk'] ?? '') ?: ($d['brand_name'] ?? '-')) ?></td></tr>
    </table>
    </div>

    <?php /* Patokannya ada tidaknya komponen, bukan penanda is_bundle: ada
             dokumen paket yang penandanya tidak tersimpan. */ ?>
    <?php if ($adaKmp): $segL = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang']; ?>
    <div class="bagian<?= skp_potong_kelas() ?>">
    <div class="sec">Komponen Paket &mdash; <?= count($kmpSkp) ?> lokasi</div>
    <table class="pay">
        <tr>
            <td style="width:10%"><strong>Kode</strong></td>
            <td class="lbl" style="width:34%"><strong>Titik / Unit</strong></td>
            <td style="width:16%"><strong>Jenis</strong></td>
            <td style="width:10%"><strong>Lantai</strong></td>
            <td class="amt" style="width:12%"><strong>Luas</strong></td>
            <td class="amt" style="width:18%"><strong>Harga / Periode</strong></td>
        </tr>
        <?php foreach ($kmpSkp as $bi): ?>
        <tr>
            <td><?= $h($bi['master_code'] ?? '-') ?></td>
            <td class="lbl"><?= $h(($bi['name'] ?? '') ?: ($bi['master_code'] ?? '-')) ?></td>
            <td><?= $h($segL[$bi['segment'] ?? ''] ?? ($bi['segment'] ?? '-')) ?></td>
            <td><?= $h(($bi['lantai'] ?? '') !== '' ? $bi['lantai'] : '-') ?></td>
            <td class="amt"><?= angka_satuan($bi['luas'] ?? 0) ?></td>
            <td class="amt"><?= $rp($bi['total'] ?? 0) ?></td>
        </tr>
        <?php endforeach; ?>
        <tr class="grand">
            <td colspan="4">TOTAL <?= count($kmpSkp) ?> lokasi</td>
            <td class="amt"><?= angka_satuan($luasKmp) ?></td>
            <td class="amt"><?= $rp(array_sum(array_map(fn($x) => (float) ($x['total'] ?? 0), $kmpSkp))) ?></td>
        </tr>
    </table>
    </div>
    <?php /* Nilai per lokasi adalah daftar harga penawaran; yang ditagih adalah
             Total di Rincian Pembayaran Sewa. Disebut supaya pemeriksa tidak
             mengira ada dua harga yang bertentangan. */ ?>
    <div style="font-size:9px;font-style:italic;color:#475569;margin-top:3px">
        Nilai tiap lokasi di atas mengikuti rincian Surat Penawaran<?= !empty($d['bundle_susulan']) ? ' (diambil saat dokumen ini dicetak)' : '' ?>.
        Nilai yang ditagih adalah Total pada Rincian Pembayaran Sewa.
    </div>
    <?php endif; ?>

    <?php /* Dokumen berharga bersih: seluruh baris PPN tidak dicetak. */ ?>
    <?php
    $kenaPpn = !isset($a['kena_ppn']) || !empty($a['kena_ppn']);
    // Huruf urut dibuat berjalan supaya tidak meloncat (a, b, d) saat baris PPN
    // tidak dicetak.
    $abjad = 0;
    $ab = function () use (&$abjad) { return chr(97 + $abjad++) . '. '; };
    /*
     * Harga publish & diskon. Ditulis SEKALI sebagai closure karena baris
     * "Total Biaya Sewa" ada di DUA cabang (ada listrik / tidak) — kalau
     * HTML-nya disalin dua kali, cepat atau lambat salah satunya tertinggal
     * dan separuh dokumen kehilangan keterangan diskonnya.
     *
     * Penjaganya ketat: dokumen lama tidak punya kunci ini sama sekali, dan
     * tanpa penjaga ini ratusan dokumen yang sudah ditandatangani akan
     * mendadak memuat baris "Harga Publish Rp 0 / Diskon 0%".
     *
     * Tanda minus ditulis sebagai teks di luar angka, bukan dikirim ke $rp():
     * "Rp -15.000.000" sulit dibaca, dan tanda minus tipografis tidak ada
     * glyph-nya di font PDF yang dipakai.
     */
    $barisDiskon = function () use ($a, $rp, $h) {
        if (empty($a['publish_on']) || (float) ($a['diskon'] ?? 0) <= 0) return [];
        $pctTxt = angka($a['diskon_pct'] ?? 0);
        // Dokumen yang dibekukan SEBELUM harga publish berbasis tarif tidak punya
        // kunci tarifnya. Dokumen itu harus tercetak persis seperti saat
        // ditandatangani — kalau dipaksa memakai kata-kata baru, yang muncul
        // "tarif Rp 0" di dokumen client.
        $pakaiTarif = (float) ($a['tarif_publish'] ?? 0) > 0 && (float) ($a['tarif_pakai'] ?? 0) > 0;
        if (!$pakaiTarif) {
            return [
                ['label' => 'Harga Publish', 'note' => 'sebelum diskon', 'amount' => (float) $a['publish']],
                ['label' => 'Diskon', 'note' => $h($pctTxt) . '%', 'amount' => (float) $a['diskon'], 'minus' => true],
            ];
        }
        // Nilai sewa SEBELUM diskon, lalu potongannya — berikut tarifnya, supaya
        // client melihat tarif turun dari berapa ke berapa sekaligus berapa
        // rupiah yang dipotong dari nilai sewanya.
        return [
            ['label' => 'Nilai Sewa sebelum diskon', 'note' => 'tarif ' . $rp($a['tarif_publish']), 'amount' => (float) $a['publish']],
            ['label' => 'Diskon', 'note' => $h($pctTxt) . '% &mdash; tarif jadi ' . $rp($a['tarif_pakai']),
             'amount' => (float) $a['diskon'], 'minus' => true],
        ];
    };
    ?>
    <?php
    /* ──────────────────────────────────────────────────────────────────────
       BENTUK RINCIAN. Dua bentuk, dipilih per dokumen di formulir (migrasi 114):

         'ringkas'  satu daftar datar berisi nilai total — bentuk yang dipakai
                    CLARA selama ini, dan tetap jadi bawaan. Benar untuk
                    pameran harian yang ditagih sekali.
         'bulanan'  bentuk surat kertas: harga per bulan dulu, baru dikalikan
                    lama kontrak; listrik berdiri sebagai bagian sendiri; dan
                    ditutup jadwal pembayaran. Ini yang ditanya client pada
                    kontrak panjang — "sebulan berapa, di muka berapa".

       Dokumen yang sudah terbit tidak punya kunci 'rincian_gaya' sama sekali,
       jadi cetakan ulangnya tetap bentuk lama — persis seperti saat
       diserahkan ke client.
       ────────────────────────────────────────────────────────────────────── */
    $rinciBulanan  = ((string) ($d['rincian_gaya'] ?? '')) === 'bulanan';
    $bulanSewa     = max(1, (int) ($d['bulan_sewa'] ?? 0));
    $satuanListrik = max(1, (int) ($d['listrik_satuan'] ?? 0));
    /* Dokumen paket menagih listrik PER LOKASI. Yang dicetak nilai seluruh
       lokasi, dan perkaliannya ikut ditulis supaya client bisa mencocokkan
       sendiri dengan jumlah booth-nya. Dokumen lama tidak punya kunci ini
       (nilainya jadi 1), jadi cetakan ulangnya tidak berubah. */
    $lokasiListrik = max(1, (int) ($d['listrik_lokasi'] ?? 0));
    $ketListrik = function (float $total) use ($lokasiListrik, $rp): string {
        return $lokasiListrik > 1
            ? $lokasiListrik . ' lokasi &times; ' . $rp($total / $lokasiListrik)
            : 'sesuai penawaran';
    };
    $dpPeriode     = max(0, min($bulanSewa, (int) ($d['dp_periode'] ?? 0)));
    /* Jadwal pembayaran dicetak bila ada periode di muka. Bentuk RINGKAS
       memerlukan centang tersendiri (migrasi 119): jumlah periode tersimpan
       pada semua dokumen, juga yang bentuknya ringkas, sehingga tanpa centang
       itu ratusan surat ringkas yang sudah terbit akan mendadak menumbuhkan
       jadwal pembayaran begitu dicetak ulang. */
    $jadwalRingkas = !$rinciBulanan && !empty($d['jadwal_bayar']);
    /* Dicentang tetapi periodenya masih "tidak dicetak" berarti TIDAK ADA yang
       tercetak — centang yang menyala tanpa akibat apa pun, dan yang
       mencentangnya tidak pernah diberi tahu kenapa. Dokumen seperti itu
       memakai 2 periode (pertama & terakhir), kebiasaan di surat kertas, dan
       tetap bisa diubah di formulir. Bentuk BULANAN tidak ikut: di sana 0
       memang berarti jadwalnya diatur tersendiri di kontrak. */
    if ($dpPeriode <= 0 && $jadwalRingkas) $dpPeriode = min(2, $bulanSewa);
    $tampilJadwal  = $dpPeriode > 0 && ($rinciBulanan || $jadwalRingkas);
    $depNote       = trim((string) ($d['deposit_note'] ?? ''));
    // Dipakai kedua bentuk, jadi disetel di sini — bukan di tengah daftar baris
    // seperti dulu, ketika hanya satu bentuk yang memerlukannya.
    $depLunas      = !empty($a['deposit_paid']);
    ?>
    <div class="bagian<?= $tampilJadwal ? ' panjang' : '' ?><?= skp_potong_kelas() ?>">
    <div class="sec">Rincian Pembayaran Sewa</div>
    <table class="pay">
    <?php
    /* Angka per bulan diturunkan dari nilai yang SUDAH dibekukan, bukan
       dihitung ulang dari tarif: yang ditagih adalah totalnya, dan baris
       per bulan tidak boleh menghasilkan jumlah yang berbeda dari itu.
       Untuk kontrak bulanan pembagiannya memang bulat — total sewa = harga
       per bulan x jumlah bulan — jadi keduanya selalu cocok. */
    $sewaTotal = (float) ($a['sewa'] ?? 0);
    $sewaBulan = (float) ($d['sewa_per_bulan'] ?? 0);
    if ($sewaBulan <= 0) $sewaBulan = round($sewaTotal / $bulanSewa);
    /* Pembulatan PPN ikut dokumennya (migrasi 117) — di sini pun, supaya
       angka per bulan pada bentuk bulanan tidak berbeda dari totalnya. */
    $ppnKeBawahDoc = !empty($d['ppn_bulat_bawah']);
    $bulatPpnDoc   = $ppnKeBawahDoc ? fn(float $v): float => floor($v) : fn(float $v): float => round($v);
    /* Bulan terakhirnya tidak penuh: totalnya tidak bisa dibagi rata jumlah
       bulan, jadi tiap periode ditulis sendiri dengan nilainya. Hanya untuk
       surat yang belum terbit saat aturan ini dibuat ('aturan_rincian'); surat
       yang sudah di tangan client tercetak ulang persis seperti semula. */
    $aturanBaru = (int) ($d['aturan_rincian'] ?? 0) >= 2;
    $perPeriode = $aturanBaru && empty($d['tier_harga']) ? clara_sewa_per_periode(
        (string) ($d['pricing_type'] ?? ''), $adaKmp ? 0.0 : (float) ($a['rate_m_day'] ?? 0), (float) ($d['area'] ?? 0),
        $sewaTotal, (string) ($d['start_date'] ?? ''), (string) ($d['end_date'] ?? '')) : null;
    if ($perPeriode && $perPeriode['bulan'] > 0) $sewaBulan = $perPeriode['bulan'];
    $lamaPeriode = $perPeriode ? $perPeriode['penuh'] . ' bulan ' . $perPeriode['ekor'] . ' hari' : '';
    // Banyaknya pembayaran di jadwal: sisa harinya dibayar sendiri kalau nilainya diketahui.
    $jmlPeriode = !empty($perPeriode['baris']) ? $perPeriode['penuh'] + 1 : $bulanSewa;
    $ppnSewaBulan = $kenaPpn ? $bulatPpnDoc($sewaBulan * 11 / 12 * 0.12) : 0.0;
    $sewaBulanPpn = $sewaBulan + $ppnSewaBulan;
    $sewaTotalPpn = $sewaTotal + (float) ($a['ppn_sewa'] ?? 0);

    /* Harga per m² per bulan — dasar yang dipakai sales saat menawar, dan
       yang dipakai penyewa membandingkan dengan unit lain. Diturunkan dari
       harga per bulan DIBAGI LUAS, bukan dari tarif tersimpan: pada kontrak
       berharga paket tarif tersimpan bukan harga per m² sama sekali, dan
       mencetaknya apa adanya akan menyesatkan. */
    $luasSewa   = (float) ($d['area'] ?? 0);
    $perM2Bulan = $luasSewa > 0 ? round($sewaBulan / $luasSewa) : 0.0;
    /* Di bawah Rp 3.000.000 per m² sebulan disebut HARGA PAKET, dan harga per
       m²-nya tidak dicetak. Sewa yang tidak genap sebulan disetarakan 30 hari. */
    $m2Setara   = $luasSewa <= 0 ? 0.0 : ($perPeriode && $perPeriode['bulan'] > 0 ? $perPeriode['bulan']
        : $sewaTotal / max(1, (int) ($d['days'] ?? 0)) * 30) / $luasSewa;
    $hargaPaket = $aturanBaru && !$adaKmp && empty($d['tier_harga']) && $m2Setara > 0 && $m2Setara < 3000000;

    $listrikTotal = (float) ($a['listrik'] ?? 0);
    $listrikBulan = $listrikTotal > 0 ? round($listrikTotal / $satuanListrik) : 0.0;
    $ppnListrikBulan = $kenaPpn ? $bulatPpnDoc($listrikBulan * 11 / 12 * 0.12) : 0.0;
    $listrikBulanPpn = $listrikBulan + $ppnListrikBulan;
    $listrikTotalPpn = $listrikTotal + (float) ($a['ppn_listrik'] ?? 0);

    // Huruf bagian (A, B, C, ...) dibagikan BERJALAN: bagian listrik dan
    // service charge boleh tidak ada, dan hurufnya tidak pernah meloncat.
    $hurufBagian = 0;
    $bagian = function () use (&$hurufBagian) { return chr(65 + $hurufBagian++) . '. '; };
    // Huruf butir di dalam bagian, direset tiap ganti bagian.
    $butirKe = 0;
    $butir   = function () use (&$butirKe) { return chr(97 + $butirKe++) . '. '; };
    $mulaiBagian = function () use (&$butirKe) { $butirKe = 0; };
    $baris = function (string $label, $nilai, string $ket = '', bool $minus = false) use ($rp, $butir) {
        $gaya = $minus ? ' style="color:#b91c1c"' : '';
        echo '<tr class="nb" style="page-break-before:avoid"><td class="lbl sub"' . $gaya . '>' . $butir() . $label
           . ($ket !== '' ? ' <span class="muted">(' . $ket . ')</span>' : '')
           . '</td><td class="amt"' . $gaya . '>'
           . ($minus ? '- ' : '') . (is_string($nilai) ? $nilai : $rp($nilai)) . '</td></tr>';
    };
    $ppnKet = 'nilai × 11/12 × 12%';
    ?>
    <?php
    /* Penolong tanggal jadwal pembayaran. Dipakai KEDUA bentuk rincian,
       jadi disiapkan di sini — bentuk ringkas menaruh barisnya di dalam
       bagian A, bentuk bulanan merincinya sebagai blok tersendiri. */
    if ($tampilJadwal):
    $urut = function (int $n): string {
        return [1 => 'Pertama', 2 => 'Kedua', 3 => 'Ketiga', 4 => 'Keempat', 5 => 'Kelima',
                6 => 'Keenam', 7 => 'Ketujuh', 8 => 'Kedelapan', 9 => 'Kesembilan',
                10 => 'Kesepuluh', 11 => 'Kesebelas', 12 => 'Kedua Belas'][$n] ?? ('ke-' . $n);
    };
    /* ── PERIODE DIHITUNG DARI TANGGAL KONTRAK, BUKAN BULAN KALENDER ──
       Sewa jarang mulai tanggal 1. Kontrak 08/11/2026 s.d 07/11/2027
       berjalan dari tanggal 8 ke tanggal 7, jadi periode pertamanya
       08/11/2026 s.d 07/12/2026 — melintasi DUA nama bulan sekaligus.
       Menamainya "November 2026" bukan sekadar kurang teliti: yang
       membayar akan mengira tagihan berikutnya jatuh 1 Desember,
       padahal 8 Desember, dan periode terakhirnya pun bergeser satu
       bulan penuh.
       Maka yang dicetak RENTANG TANGGALNYA. Kecuali kontrak yang
       memang mulai tanggal 1: di situ 01/11/2026 s.d 30/11/2026 persis
       sama dengan "November 2026", dan nama bulan lebih enak dibaca. */
    $tsMulai = ($sm = (string) ($d['start_date'] ?? '')) !== '' ? strtotime($sm) : false;
    $tsAkhir = ($se = (string) ($d['end_date'] ?? '')) !== '' ? strtotime($se) : false;
    /* Tambah bulan yang TIDAK meloncat. strtotime('31 Januari +1 month')
       menghasilkan 3 Maret; pada kontrak yang mulai akhir bulan seluruh
       jadwalnya jadi salah. Di sini tanggalnya dijepit ke hari terakhir
       bulan tujuan — 31 Januari + 1 bulan = 28/29 Februari. */
    $tambahBulan = static function (int $ts, int $n): int {
        $th = (int) date('Y', $ts); $bl = (int) date('n', $ts) + $n; $tg = (int) date('j', $ts);
        $th += (int) floor(($bl - 1) / 12); $bl = (($bl - 1) % 12 + 12) % 12 + 1;
        $maks = (int) date('t', mktime(12, 0, 0, $bl, 1, $th));
        return (int) mktime(12, 0, 0, $bl, min($tg, $maks), $th);
    };
    $awalKe = fn(int $k): int => $tambahBulan((int) $tsMulai, $k - 1);
    // Akhir periode = sehari sebelum periode berikutnya mulai, dan tidak
    // pernah melewati tanggal berakhirnya kontrak.
    $akhirKe = function (int $k) use ($tambahBulan, $tsMulai, $tsAkhir, $perPeriode, $jmlPeriode): int {
        // Sisa harinya tidak dirinci: pembayaran terakhir mencakupnya.
        if ($perPeriode && $k >= $jmlPeriode && $tsAkhir !== false) return (int) $tsAkhir;
        $t = strtotime('-1 day', $tambahBulan((int) $tsMulai, $k));
        return $tsAkhir !== false ? min($t, (int) $tsAkhir) : $t;
    };
    $namaBulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
                  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    /* Tanggal periode ditulis dengan nama bulan, bukan angka: di satu
       baris yang memuat EMPAT tanggal sekaligus, "08/11/2026 s.d
       07/12/2026" menuntut pembacanya menerjemahkan angka bulan satu
       per satu. Harinya tanpa nol di depan — "8", bukan "08".
       Mei tidak diberi titik: ia nama utuh, bukan singkatan. */
    $singkatBulan = [1 => 'Jan.', 'Feb.', 'Mar.', 'Apr.', 'Mei', 'Jun.',
                     'Jul.', 'Agu.', 'Sep.', 'Okt.', 'Nov.', 'Des.'];
    $tglRapi = static fn(int $ts): string =>
        (int) date('j', $ts) . ' ' . ($singkatBulan[(int) date('n', $ts)] ?? '') . ' ' . date('Y', $ts);
    // Mulai tanggal 1 → periodenya memang bulan kalender.
    $ikutKalender = $tsMulai !== false && (int) date('j', $tsMulai) === 1 && !$perPeriode;
    /* Keterangan satu rentang periode, mis. periode 2 s.d 11.
       Dokumen tanpa tanggal mulai (tidak seharusnya ada, tapi pernah)
       tetap mencetak jadwalnya — hanya tanpa keterangan periode. */
    $rentang = function (int $dari, int $sampai) use (
        $tsMulai, $awalKe, $akhirKe, $namaBulan, $ikutKalender, $tglRapi
    ): string {
        if ($tsMulai === false) return '';
        if ($ikutKalender) {
            $n = fn(int $k): string => ($namaBulan[(int) date('n', $awalKe($k))] ?? '') . ' ' . date('Y', $awalKe($k));
            return ' (' . ($dari === $sampai ? $n($dari) : $n($dari) . ' s.d ' . $n($sampai)) . ')';
        }
        return ' (' . $tglRapi($awalKe($dari)) . ' s.d ' . $tglRapi($akhirKe($sampai)) . ')';
    };
    endif;
    ?>
    <?php if ($rinciBulanan): ?>
        <tr><td class="lbl"><?= $bagian() ?>Biaya Sewa Area<?= $hargaPaket && $perPeriode ? ' <span class="muted">(Harga Paket)</span>' : '' ?></td><td class="amt"></td></tr>
        <?php
        $mulaiBagian();
        /* Harga per m² hanya DISEPAKATI pada sewa yang memang dihargai per m².
           Pada sewa PAKET (nilai kontrak borongan) angka itu cuma hasil bagi
           nilai paket dengan luas — tidak ada di Surat Penawaran, tidak pernah
           diketik siapa pun, dan begitu tercetak client memakainya untuk
           menghitung ulang: "27 m² × Rp 1.000.000", padahal yang disepakati
           satu nilai utuh untuk seluruh paket. Dokumen lama yang belum
           menyimpan pricing_type tidak diubah — suratnya sudah terbit dengan
           baris itu dan tidak boleh berubah bentuk sendiri. */
        $ptBulanan = (string) ($d['pricing_type'] ?? '');
        $hargaPerM2 = $ptBulanan === '' || in_array($ptBulanan, ['monthly_area', 'daily_area'], true);
        if ($perPeriode) {
            $rinci = $perPeriode['baris'];
            // Kontrak panjang: bulan-bulan penuhnya disatukan supaya tabelnya tetap sehalaman.
            if ($rinci && $perPeriode['penuh'] > 6 && $perPeriode['bulan'] > 0) {
                $baris(clara_rentang_panjang($rinci[0]['dari'], $rinci[$perPeriode['penuh'] - 1]['sampai']), $perPeriode['penuh'] * $perPeriode['bulan'],
                    $perPeriode['penuh'] . ' bulan &times; ' . $rp($perPeriode['bulan']));
                $rinci = [$perPeriode['penuh'] => end($rinci)];
            }
            foreach ($rinci as $i => $r) {
                $baris(clara_rentang_panjang($r['dari'], $r['sampai']), $r['nilai'], $i === $perPeriode['penuh'] ? 'prorate ' . $r['hari'] . ' hari' : '');
            }
            // Harga sebulannya tidak bisa dipastikan: cukup totalnya.
            if (!$rinci) $baris(clara_rentang_panjang((string) $d['start_date'], (string) $d['end_date']), $sewaTotal, $lamaPeriode);
        } elseif ($hargaPaket) {
            $baris('Harga Paket / Bulan', $sewaBulan, angka($luasSewa) . ' m&sup2;');
        } elseif ($perM2Bulan > 0 && $hargaPerM2) {
            $baris('Harga Sewa / m&sup2; / Bulan', $perM2Bulan);
            // Keterangan perkalian hanya ditulis bila memang menghasilkan
            // angkanya persis. Luas berkoma kerap menyisakan pembulatan, dan
            // "8,33 m² × Rp 500.000" yang tidak pas dijumlah pembaca justru
            // bikin ragu pada angka yang sebenarnya benar.
            $pas = abs($perM2Bulan * $luasSewa - $sewaBulan) < 1;
            $baris('Harga Sewa / Bulan', $sewaBulan,
                $pas ? angka($luasSewa) . ' m&sup2; &times; ' . $rp($perM2Bulan) : angka($luasSewa) . ' m&sup2;');
        } else {
            // Paket: luasnya tetap disebut, tanpa tarif per m² yang mengundang
            // perkalian ulang.
            $baris('Harga Sewa / Bulan', $sewaBulan,
                $luasSewa > 0 ? angka($luasSewa) . ' m&sup2;' : '');
        }
        if ($kenaPpn && !$perPeriode) {
            $baris('PPN 12%', $ppnSewaBulan, $ppnKet);
            $baris('Biaya Sewa / Bulan setelah PPN', $sewaBulanPpn);
        }
        /* Harga publish & diskon memakai cetakan yang SAMA dengan bentuk
           ringkas — kalau tidak, dokumen yang harganya hasil nego kehilangan
           keterangan diskonnya begitu bentuknya diganti, dan client, legal,
           serta finance tidak lagi melihat harganya turun dari berapa.
           Angkanya nilai SEPANJANG KONTRAK, bukan per bulan: itu dasar yang
           dipakai menghitung diskonnya. */
        foreach ($barisDiskon() as $bd) {
            $baris((string) $bd['label'], (float) $bd['amount'], (string) ($bd['note'] ?? ''), !empty($bd['minus']));
        }
        if ($perPeriode) {
            // Satu baris saja sudah sama dengan totalnya.
            if (count($perPeriode['baris']) > 1) $baris('Total Biaya Sewa', $sewaTotal);
            if ($kenaPpn) {
                $baris('PPN 12%', (float) ($a['ppn_sewa'] ?? 0), $ppnKet);
                $baris('Total Biaya Sewa + PPN', $sewaTotalPpn);
            }
        } else {
            $baris('Total Biaya Sewa ' . $bulanSewa . ' Bulan' . ($kenaPpn ? ' + PPN' : ''), $sewaTotalPpn);
        }
        ?>
        <tr><td class="lbl"<?= $depLunas ? ' style="color:#166534"' : '' ?>><?= $bagian() ?>Jaminan Area</td><td class="amt"></td></tr>
        <?php
        $mulaiBagian();
        // Keterangan deposit ditulis apa adanya dari formulir — "sudah
        // dibayarkan bulan Januari 2026" dan sejenisnya. Centang "sudah
        // dibayarkan" hanya bisa bilang SUDAH, tidak bisa bilang KAPAN.
        $ketDep = $depNote !== '' ? $h($depNote) : ($depLunas ? 'sudah dibayarkan' : '');
        $baris('Security Deposit', (float) ($a['deposit'] ?? 0), $ketDep);
        ?>
        <?php if ($listrikTotal > 0): ?>
        <tr><td class="lbl"><?= $bagian() ?>Biaya Listrik</td><td class="amt"></td></tr>
        <?php
        $mulaiBagian();
        $baris('Harga Listrik / Bulan', $listrikBulan);
        if ($kenaPpn) {
            $baris('PPN 12%', $ppnListrikBulan, $ppnKet);
            $baris('Total Biaya Listrik / Bulan setelah PPN', $listrikBulanPpn);
        }
        $baris('Total Biaya Listrik ' . $satuanListrik . ' Bulan' . ($kenaPpn ? ' + PPN' : ''), $listrikTotalPpn);
        ?>
        <?php endif; ?>
        <?php if ((float) ($a['sc_bulanan'] ?? 0) > 0): ?>
        <tr><td class="lbl"><?= $bagian() ?>Service Charge</td><td class="amt"></td></tr>
        <?php
        $mulaiBagian();
        $baris('Biaya SC / Bulan', (float) $a['sc_bulanan']);
        if ($kenaPpn) {
            $baris('PPN 12%', (float) ($a['sc_ppn_bulan'] ?? 0), $ppnKet);
            $baris('Total SC / Bulan setelah PPN', (float) ($a['sc_total_bulan'] ?? 0));
        }
        $baris('Total Biaya SC ' . (int) ($a['sc_bulan'] ?? 1) . ' Bulan' . ($kenaPpn ? ' + PPN' : ''), (float) ($a['sc_total'] ?? 0));
        ?>
        <?php endif; ?>
        <?php /* class="nb": Grand Total TIDAK boleh membuka halaman sendiri —
                 yang dijumlahkannya ada tepat di atasnya. */ ?>
        <tr class="grand nb" style="page-break-before:avoid"><td class="lbl"><?= $bagian() ?>Grand Total Biaya Sewa Area<?= $depLunas ? ' <span class="muted">(di luar Security Deposit)</span>' : '' ?></td>
            <td class="amt"><?= $rp($a['grand_total'] ?? 0) ?></td></tr>
    <?php else: ?>
        <?php /* Dua centang per dokumen, keduanya mati sebagai bawaan sehingga
                 surat lain tetap apa adanya. Dokumen yang sudah terbit membawa
                 centangnya di snapshot.
                   sewa_bulan_sembunyi (migrasi 118) — baris "Biaya Sewa / Bulan"
                     yang diturunkan sendiri dari sewa borongan.
                   rincian_ringkas (migrasi 116) — "Jaminan Area Rp 0" dan Grand
                     Total yang mengulang baris di atasnya. */ ?>
        <?php
        $ringkasRin        = !empty($d['rincian_ringkas']);
        $sembunyiSewaBulan = !empty($d['sewa_bulan_sembunyi']);
        ?>
        <tr><td class="lbl"><?= $bagian() ?>Biaya Sewa Area<?= $hargaPaket ? ' <span class="muted">(Harga Paket)</span>' : '' ?></td><td class="amt"></td></tr>
        <?php
        /*
         * Barisnya DISUSUN DULU sebagai daftar, baru dicetak.
         *
         * Dulu tiap baris ditulis langsung sebagai HTML, dan tidak ada tempat
         * untuk melihat bahwa dua baris bersebelahan ternyata berisi angka yang
         * sama. Pada kontrak 1 bulan hal itu selalu terjadi: tarif per m² per
         * bulan dikalikan luas menghasilkan angka yang sama persis dengan Nilai
         * Sewa, dan surat memuat Rp 14.400.000 dua kali dengan dua nama. Client
         * membacanya sebagai dua tagihan.
         *
         * clara_rincian_rapi() melebur pasangan seperti itu: barisnya tinggal
         * satu, keterangan "(4 m² × Rp 3.600.000)" pindah ke baris yang
         * bertahan. Huruf urut (a, b, c) dibagikan SETELAH peleburan sehingga
         * tidak pernah meloncat.
         *
         * Tidak ada nominal yang diubah — hanya baris mana yang dicetak.
         */
        $barisA  = [];
        $tierSkp = $d['tier_harga'] ?? [];
        $hariSkp = (int) ($d['days'] ?? 0);
        $ptSkp   = (string) ($d['pricing_type'] ?? '');
        $hariProSkp = 0;

        if ($tierSkp && $hariSkp > 0) {
            // Tarif bertingkat per m²: dirinci apa adanya seperti di kertas —
            // tiap tingkatan dengan luas, tarif, dan lama harinya sendiri.
            // TIDAK ikut dilebur: dua tingkatan boleh saja bernilai sama persis,
            // dan keduanya memang harus tercetak.
            $luasSkp = 0.0;
            foreach ($tierSkp as $t) {
                $luasSkp += (float) $t['area_sqm'];
                $barisA[] = [
                    'label'  => $h(($t['label'] ?? '') ?: 'Harga Sewa'),
                    'note'   => angka($t['area_sqm']) . ' m² × ' . $rp($t['rate_per_sqm']) . ' × ' . $hariSkp . ' Hari',
                    'amount' => (float) $t['area_sqm'] * (float) $t['rate_per_sqm'] * $hariSkp,
                ];
            }
            $barisA[] = ['label' => 'Total Luas Area', 'note' => 'dasar perhitungan',
                         'teks' => angka($luasSkp) . ' m²', 'amount' => 0.0];
        } else {
            /* Satuannya mengikuti jenis harga kontrak. Sewa bulanan selama ini
               tetap berlabel "per m² per hari" padahal isinya tarif PER BULAN —
               salah baca yang sudah lama dikeluhkan. Dokumen lama tidak
               menyimpan pricing_type, jadi labelnya dibiarkan seperti dulu. */
            $satuanSkp = $ptSkp !== '' ? clara_satuan_harga($ptSkp) : 'Biaya Sewa / m² / hari';
            /* Dokumen PAKET: tarif yang tersimpan adalah harga SATU lokasi,
               sementara yang ditagih adalah seluruh paket. Dicetak apa adanya,
               barisnya terbaca "Nilai Kontrak (lump sum) Rp 7.500.000" tepat di
               atas "Nilai Sewa Rp 22.500.000" — dua angka yang seolah
               bertentangan, padahal yang pertama baru sepertiganya.
               Yang dicetak karena itu harga SEBULAN untuk seluruh paket, dan
               harga tiap lokasinya sudah dirinci di tabel Komponen Paket. */
            /* Harga satu lokasi diambil dari tabel Komponen Paket, bukan dari
               tarif yang tersimpan: tarif itu satuannya bermacam-macam (per m²
               per hari, per slot, borongan) sehingga untuk sebagian paket
               angkanya bukan harga satu booth sama sekali. Dipakai hanya bila
               semua lokasinya berharga SAMA — kalau berbeda, satu angka tidak
               bisa mewakilinya dan barisnya kembali seperti semula. */
            $hargaKmp = array_values(array_unique(array_map(
                fn($x) => (float) ($x['total'] ?? 0), $kmpSkp)));
            $perBulanPkt = ($adaKmp && count($hargaKmp) === 1 && $hargaKmp[0] > 0)
                ? $hargaKmp[0] : 0.0;
            if ($perBulanPkt > 0) {
                /* Angkanya harga SATU lokasi — itu yang disepakati dan yang
                   tercantum di tiap baris tabel Komponen Paket. Jumlah seluruh
                   lokasinya dibaca pada "Total Nilai Sewa" di bawahnya.
                   TIDAK ikut peleburan baris berkembar: pada paket satu lokasi
                   angkanya bisa sama dengan totalnya, dan kalau dilebur
                   suratnya kehilangan salah satu dari dua baris itu. */
                $barisA[] = ['label' => 'Harga Sewa / Bulan',
                             'note'  => '1 lokasi',
                             'amount' => $perBulanPkt];
            /* Tarif boleh dikosongkan. Kosong berarti barisnya memang tidak ada
               di surat — bukan "Rp 0", yang terbaca sebagai gratis. */
            } elseif ((float) ($a['rate_m_day'] ?? 0) > 0 && !($hargaPaket && in_array($ptSkp, ['daily_area', 'monthly_area'], true))) {
                $barisA[] = ['label' => $h($satuanSkp), 'amount' => (float) $a['rate_m_day'], 'lebur' => true];
            }
            /* Biaya sewa per BULAN. Hanya untuk kontrak yang memang DIHARGAI per
               bulan. Dokumen yang SUDAH TERBIT dicetak dari snapshotnya; yang
               terbit sebelum baris ini ada tidak punya kunci 'sewa_per_bulan',
               dan cetakan ulangnya harus tetap sama persis seperti saat
               diserahkan ke client. */
            $perBulanSkp = 0.0;
            if (array_key_exists('sewa_per_bulan', (array) $d)) {
                $perBulanSkp = (float) $d['sewa_per_bulan'];
            }
            /* Tarifnya boleh dikosongkan di formulir — sales yang menyepakati
               harga borongan sering mengetik totalnya saja. Angka sebulan lalu
               diturunkan dari nilai sewanya sendiri, bukan dihilangkan. */
            if ($perBulanSkp <= 0 && empty($skp['skp_no'])) {
                $perBulanSkp = clara_sewa_sebulan(
                    $ptSkp, (float) ($a['rate_m_day'] ?? 0), (float) ($d['area'] ?? 0),
                    (float) ($a['sewa'] ?? 0),
                    (string) ($d['start_date'] ?? ''), (string) ($d['end_date'] ?? '')
                );
            }
            /* Dokumen yang DICENTANG "sembunyikan Biaya Sewa / Bulan" (migrasi
               118) tidak mencetak harga sebulan yang diturunkan sendiri dari
               nilai borongan dibagi lama sewa — angka itu tidak ada di
               kesepakatan mana pun. Kendalinya SENDIRI, terpisah dari baris
               kosong/ulangan, karena dua surat pertama yang memakainya ternyata
               butuh yang satu tanpa yang lain.
               WAJIB SETELAH penurunan di atas: dokumen yang belum bernomor
               menghitung ulang angka sebulannya di sana, sehingga baris yang
               baru saja dinolkan terisi lagi. */
            // Bulan terakhir tidak penuh: harga sebulannya yang benar-benar
            // menghasilkan totalnya, atau tidak dicetak sama sekali.
            if ($perPeriode && $perBulanPkt <= 0) $perBulanSkp = in_array($ptSkp, ['monthly', 'monthly_area'], true) ? $perPeriode['bulan'] : 0.0;
            if ($sembunyiSewaBulan) $perBulanSkp = 0.0;
            /* Berapa hari yang jadi dasar prorata. Dibekukan di snapshot sejak
               sekarang; dokumen yang terbit sebelum kunci ini ada dicetak ulang
               persis seperti saat diserahkan ke client — tanpa keterangan ini. */
            $hariProSkp = array_key_exists('prorata_hari', (array) $d)
                ? (int) $d['prorata_hari']
                : (empty($skp['skp_no'])
                    ? clara_prorata_hari($ptSkp, (string) ($d['start_date'] ?? ''),
                                         (string) ($d['end_date'] ?? ''))
                    : 0);

            // Pas sekian bulan dan totalnya memang harga sebulan dikali itu:
            // tidak ada yang diprorata.
            $bulanPas = $aturanBaru ? clara_bulan_pas((string) ($d['start_date'] ?? ''), (string) ($d['end_date'] ?? '')) : 0;
            if ($bulanPas > 0 && ($perBulanSkp <= 0 || abs((float) ($a['sewa'] ?? 0) - $bulanPas * $perBulanSkp) < 1)) $hariProSkp = 0;

            /* Dokumen paket sudah menyebut harga sebulannya di baris pertama
               (seluruh lokasi). Baris ini akan mengulanginya dengan angka lain
               — turunan satu lokasi — jadi dua "per bulan" yang berbeda. */
            if ($perBulanPkt > 0) $perBulanSkp = 0.0;
            if ($perBulanSkp > 0) {
                $barisA[] = [
                    'label'  => 'Biaya Sewa / Bulan',
                    'note'   => $ptSkp === 'monthly_area' && !$hargaPaket && (!$perPeriode || (float) ($a['rate_m_day'] ?? 0) > 0)
                        ? angka($d['area'] ?? 0) . ' m² × ' . $rp($a['rate_m_day'] ?? 0) : '',
                    'amount' => $perBulanSkp,
                    'lebur'  => true,
                ];
            }
        }

        if (($a['listrik'] ?? 0) > 0) {
            /* Kontrak yang diprorata menyebut dasarnya di LABEL, bukan sebagai
               keterangan kecil di sampingnya — persis seperti surat kertas:
               "Biaya sewa /bulan" lalu "Biaya sewa prorate 28 hari". */
            /* Pada dokumen paket, baris ini menjumlahkan SELURUH lokasi —
               sebutkan "Total" supaya tidak terbaca sebagai nilai satu lokasi. */
            $barisA[] = ['label' => $perPeriode && $hariProSkp > 0 ? 'Biaya Sewa ' . $lamaPeriode
                            : ($hariProSkp > 0 ? 'Biaya Sewa prorate ' . $hariProSkp . ' hari'
                            : ($adaKmp ? 'Total Nilai Sewa' : 'Nilai Sewa')),
                         'amount' => (float) ($a['sewa'] ?? 0), 'lebur' => true];
            if ($kenaPpn) $barisA[] = ['label' => 'PPN 12% Sewa', 'note' => 'nilai × 11/12 × 12%',
                                       'amount' => (float) ($a['ppn_sewa'] ?? 0)];
            $barisA[] = ['label' => 'Biaya Listrik', 'note' => $ketListrik((float) $a['listrik']),
                         'amount' => (float) $a['listrik']];
            if ($kenaPpn) $barisA[] = ['label' => 'PPN 12% Listrik', 'note' => 'nilai × 11/12 × 12%',
                                       'amount' => (float) ($a['ppn_listrik'] ?? 0)];
            foreach ($barisDiskon() as $bd) $barisA[] = $bd;
            $barisA[] = ['label' => 'Total Biaya Sewa', 'amount' => (float) ($a['total'] ?? 0), 'lebur' => true];
            if ($kenaPpn) $barisA[] = ['label' => 'Total Biaya Sewa Setelah PPN', 'amount' => (float) ($a['after_ppn'] ?? 0)];
        } else {
            foreach ($barisDiskon() as $bd) $barisA[] = $bd;
            /* Tanpa listrik, baris ini sekaligus jadi subtotalnya — labelnya
               tetap "Total Biaya Sewa" supaya penjumlahan di bawahnya terbaca,
               dasar prorata ditempel sebagai keterangan. */
            $barisA[] = ['label' => 'Total Biaya Sewa',
                         'note'  => $perPeriode ? $lamaPeriode : ($hariProSkp > 0 ? 'prorate ' . $hariProSkp . ' hari' : ''),
                         'amount' => (float) ($a['total'] ?? 0), 'lebur' => true];
            if ($kenaPpn) {
                $barisA[] = ['label' => 'PPN 12%', 'note' => 'nilai × 11/12 × 12%', 'amount' => (float) ($a['ppn'] ?? 0)];
                $barisA[] = ['label' => 'Total Biaya Sewa Setelah PPN', 'amount' => (float) ($a['after_ppn'] ?? 0)];
            }
        }

        /* ── JADWAL PEMBAYARAN, DI DALAM BAGIAN A ──
           Barisnya duduk sebagai butir biasa di bawah nilai sewa, bukan sebagai
           bagian tersendiri: yang dibaca client adalah "kapan bayar, berapa",
           dan satu baris per pembayaran sudah menjawab itu. Rentang tanggalnya
           jadi keterangan abu-abu di sebelah namanya, sama seperti keterangan
           "(12 m² × Rp 2.200.000)" di atasnya.

           Nilainya sewa SEBULAN apa adanya — tanpa PPN dipecah per pembayaran.
           PPN sudah punya barisnya sendiri di atas, dan mengulanginya per
           periode membuat satu surat memuat angka pajak yang sama berkali-kali.

           TIDAK ikut dilebur (tanpa kunci 'lebur'): dua pembayaran yang
           nilainya memang sama persis harus tetap tercetak dua baris. */
        if ($tampilJadwal) {
            $sewaSebulanJadwal = (float) ($d['sewa_per_bulan'] ?? 0);
            if ($sewaSebulanJadwal <= 0) $sewaSebulanJadwal = round((float) ($a['sewa'] ?? 0) / $bulanSewa);
            $nilaiKe = fn(int $k): float => (float) ($perPeriode['baris'][$k - 1]['nilai'] ?? $sewaSebulanJadwal);
            if ($dpPeriode === 2 && $jmlPeriode >= 2) {
                // Pertama & TERAKHIR — dua rentang yang tidak bersambung.
                $barisA[] = ['label' => 'Pembayaran Sewa Bulan Pertama',
                             'note' => trim($rentang(1, 1), ' ()'),
                             'amount' => $nilaiKe(1)];
                $barisA[] = ['label' => 'Pembayaran Sewa Bulan Terakhir',
                             'note' => trim($rentang($jmlPeriode, $jmlPeriode), ' ()'),
                             'amount' => $nilaiKe($jmlPeriode)];
            } else {
                // Satu baris per bulan yang dibayar di muka, berurutan.
                for ($k = 1; $k <= $dpPeriode; $k++) {
                    $barisA[] = ['label' => 'Pembayaran Sewa Bulan ' . $urut($k),
                                 'note' => trim($rentang($k, $k), ' ()'),
                                 'amount' => $nilaiKe($k)];
                }
            }
        }

        foreach (clara_rincian_rapi($barisA) as $b) {
            $gaya  = !empty($b['minus']) ? ' style="color:#b91c1c"' : '';
            $nilai = array_key_exists('teks', $b)
                ? $b['teks']
                : (!empty($b['minus']) ? '- ' : '') . $rp($b['amount']);
            echo '<tr><td class="lbl"' . $gaya . '>&nbsp;&nbsp;&nbsp;' . $ab() . $b['label']
               . ($b['note'] !== '' ? ' <span class="muted">(' . $b['note'] . ')</span>' : '')
               . '</td><td class="amt"' . $gaya . '>' . $nilai . '</td></tr>';
        }
        ?>
        <?php /* Deposit yang sudah disetor di kontrak sebelumnya tetap dicantumkan
                 sebagai catatan (hijau), tapi tidak ditagih ulang di Grand Total.
                 Pada dokumen yang dicentang ringkas, nol berarti tidak ada
                 jaminan area yang disepakati sama sekali — "Jaminan Area Rp 0"
                 cuma memancing pertanyaan client, jadi barisnya tidak dicetak.
                 Huruf bagiannya dibagikan BERJALAN supaya tidak pernah meloncat
                 saat salah satu bagian tidak ada. */ ?>
        <?php
        $depLunas  = !empty($a['deposit_paid']);
        $adaDep    = (float) ($a['deposit'] ?? 0) > 0 || $depLunas;
        ?>
        <?php if ($adaDep || !$ringkasRin): ?>
        <tr><td class="lbl"<?= $depLunas ? ' style="color:#166534"' : '' ?>><?= $bagian() ?>Jaminan Area (Security Deposit)</td>
            <td class="amt"<?= $depLunas ? ' style="color:#166534;font-weight:bold"' : '' ?>><?= $rp($a['deposit'] ?? 0) ?><?= $depLunas ? ' (Sudah Dibayarkan)' : '' ?></td></tr>
        <?php endif; ?>
        <?php /* Service Charge ditagih per bulan — tercetak sebagai blok sendiri
                 mengikuti format surat yang dipakai selama ini. */ ?>
        <?php /* Jadwal harga bertahap: tiap tahap tercetak agar perubahan harga
                 di tahun berikutnya tercantum sejak dokumen pertama. */ ?>
        <?php $tahapDoc = $d['tahap_harga'] ?? []; ?>
        <?php if ($tahapDoc): ?>
        <tr><td class="lbl"><strong>Jadwal Harga</strong></td><td class="amt"></td></tr>
        <?php foreach ($tahapDoc as $t): ?>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Mulai <?= $h(date('d/m/Y', strtotime($t['from']))) ?><?= !empty($t['label']) ? ' <span class="muted">(' . $h($t['label']) . ')</span>' : '' ?></td>
            <td class="amt"><?= $rp($t['amount']) ?> <span class="muted">/ bulan</span></td></tr>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php $adaSc = (float) ($a['sc_bulanan'] ?? 0) > 0; ?>
        <?php if ($adaSc): $abjad = 0; ?>
        <tr><td class="lbl"><?= $bagian() ?>Service Charge</td><td class="amt"></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;<?= $ab() ?>Biaya SC / bulan</td><td class="amt"><?= $rp($a['sc_bulanan']) ?></td></tr>
        <?php if ($kenaPpn): ?>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;<?= $ab() ?>PPN 12% <span class="muted">(nilai × 11/12 × 12%)</span></td><td class="amt"><?= $rp($a['sc_ppn_bulan'] ?? 0) ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;<?= $ab() ?>Total SC + PPN / bulan</td><td class="amt"><?= $rp($a['sc_total_bulan'] ?? 0) ?></td></tr>
        <?php endif; ?>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;<?= $ab() ?>Total Biaya SC <?= (int) ($a['sc_bulan'] ?? 1) ?> bulan<?= $kenaPpn ? ' + PPN' : '' ?></td><td class="amt"><?= $rp($a['sc_total'] ?? 0) ?></td></tr>
        <?php endif; ?>
        <?php /* Grand Total hanya berguna bila memang MENJUMLAHKAN sesuatu. Pada
                 sewa tanpa deposit dan tanpa service charge, angkanya sama persis
                 dengan baris terakhir di atasnya, dan surat menyebut nominal yang
                 sama dua kali dengan dua nama — client membacanya sebagai dua
                 tagihan. Yang begitu tidak dicetak, tapi HANYA pada dokumen yang
                 dicentang ringkas. */ ?>
        <?php
        $subAkhirRin = (float) ($kenaPpn ? ($a['after_ppn'] ?? 0) : ($a['total'] ?? 0));
        $grandRin    = (float) ($a['grand_total'] ?? 0);
        $tampilGrand = !$ringkasRin || $adaSc || abs($grandRin - $subAkhirRin) > 0.5;
        ?>
        <?php if ($tampilGrand): ?>
        <tr class="grand"><td class="lbl"><?= $bagian() ?><?= $adaSc ? 'Total Biaya Sewa + SC' . ($kenaPpn ? ' Inc. PPN' : '') : 'Grand Total Biaya Area' ?><?= $depLunas ? ' <span class="muted">(di luar Security Deposit)</span>' : '' ?></td><td class="amt"><?= $rp($grandRin) ?></td></tr>
        <?php endif; ?>
    <?php endif; /* bentuk rincian */ ?>
    <?php
    /* Jadwal pembayaran. Yang dibayar di muka pada surat kertas adalah
       periode PERTAMA dan TERAKHIR sekaligus — sisanya ditagih per bulan.
       Jumlah periodenya dipilih di formulir; 0 = jadwalnya tidak dicetak
       (dokumen yang term-nya diatur tersendiri di kontrak). */
    if ($tampilJadwal && $rinciBulanan):
        if ($dpPeriode === 2 && $jmlPeriode >= 2) {
            // Periode pertama & TERAKHIR — dua rentang yang tidak bersambung,
            // jadi masing-masing ditulis sendiri.
            $lblMuka = 'Pembayaran Periode Pertama' . $rentang(1, 1)
                     . ' dan Terakhir' . $rentang($jmlPeriode, $jmlPeriode);
            $dimuka = [1, $jmlPeriode];
            $sisaDari = 2; $sisaSampai = $jmlPeriode - 1;
        } elseif ($dpPeriode === 1) {
            $lblMuka = 'Pembayaran Periode Pertama' . $rentang(1, 1);
            $dimuka = [1];
            $sisaDari = 2; $sisaSampai = $jmlPeriode;
        } else {
            $lblMuka = 'Pembayaran Periode Pertama s.d ' . $urut($dpPeriode) . $rentang(1, $dpPeriode);
            $dimuka = range(1, $dpPeriode);
            $sisaDari = $dpPeriode + 1; $sisaSampai = $jmlPeriode;
        }
        /* ── TIAP PERIODE DIURAIKAN, BUKAN SATU ANGKA JADI ──
           Sebelumnya satu periode dicetak sebagai satu nominal: "Pembayaran
           Periode Pertama dan Terakhir ... Rp 51.282.000". Angkanya benar,
           tapi tidak bisa dicocokkan client dengan apa pun di bagian A —
           di sana yang tertulis Rp 23.100.000 dan Rp 2.541.000 per bulan,
           sedangkan yang ditagih dua periode sekaligus. Jarak antara kedua
           angka itu harus dihitung sendiri oleh yang membaca, dan tiap kali
           ada yang keliru menghitungnya, yang ditanyakan ke PIC adalah
           "kenapa tagihannya lebih besar dari yang di surat".
           Maka kepalanya tetap nama periode + rentang tanggalnya, lalu di
           bawahnya komponennya dipecah sampai bertemu angka transfer. */
        /* $imbuh ("/ Bulan") ditulis DI BELAKANG NAMA BIAYANYA, bukan di
           belakang nominalnya. Di kolom nominal ia mendorong angkanya ke kiri
           sepanjang kata itu, sehingga "Rp 36.400.000 / Bulan" tidak lagi
           segaris dengan "Rp 243.423.000" di atasnya — satu-satunya kolom yang
           dibaca berurutan dari atas ke bawah justru jadi zigzag. Di kolom kiri
           ia tidak mengganggu apa pun: kolom itu memang rata kiri. */
        $rinciPeriode = function (string $label, float $kali, string $imbuh, bool $awal = false, ?array $ke = null) use (
            $perPeriode, $jmlPeriode, $satuanListrik,
            $butir, $rp, $kenaPpn, $sewaBulan, $ppnSewaBulan, $sewaBulanPpn, $bulatPpnDoc,
            $listrikTotal, $listrikBulan, $ppnListrikBulan, $listrikBulanPpn
        ): void {
            $adaListrik = $listrikTotal > 0;
            $sewaIni = $sewaBulan * $kali;
            $ppnIni  = $ppnSewaBulan * $kali;
            $kaliListrik = $kali;
            // $ke: periode mana saja, supaya bulan yang tidak penuh memakai
            // nilainya sendiri. Listrik yang satuannya habis di bulan-bulan
            // penuh tidak ditagihkan lagi pada sisa harinya.
            if ($ke && !empty($perPeriode['baris'])) {
                $sewaIni = $ppnIni = 0.0;
                foreach ($ke as $k) {
                    $sewaIni += $nilaiK = (float) $perPeriode['baris'][$k - 1]['nilai'];
                    if ($kenaPpn) $ppnIni += $bulatPpnDoc($nilaiK * 11 / 12 * 0.12);
                    if ($k === $jmlPeriode && $satuanListrik < $jmlPeriode) $kaliListrik--;
                }
                $adaListrik = $adaListrik && $kaliListrik > 0;
            }
            $komponen = [['Biaya Sewa', $sewaIni]];
            if ($kenaPpn)   { $komponen[] = ['PPN 12%', $ppnIni]; }
            if ($adaListrik) {
                $komponen[] = ['Biaya Listrik', $listrikBulan * $kaliListrik];
                if ($kenaPpn) { $komponen[] = ['PPN Listrik 12%', $ppnListrikBulan * $kaliListrik]; }
            }
            $total = $sewaIni + $ppnIni + ($adaListrik ? $listrikBulanPpn : 0.0) * $kaliListrik;

            /* Sewa tanpa PPN dan tanpa listrik tidak punya yang bisa
               dipecah: komponennya cuma satu dan nilainya sama persis
               dengan totalnya. Mencetaknya tetap dua baris hanya akan
               mengulang nominal yang sama — bentuk lamanya yang benar. */
            /* $awal = butir ini membuka kelompoknya sendiri, jadi boleh mulai
               di halaman baru. Yang tidak membuka (butir pertama di bawah judul
               "Jadwal Pembayaran") menempel pada judulnya. */
            $kepala = $awal ? '<tr>' : '<tr class="nb" style="page-break-before:avoid">';
            if (count($komponen) < 2) {
                echo $kepala . '<td class="lbl sub">' . $butir() . $label . $imbuh . '</td>'
                   . '<td class="amt">' . $rp($total) . '</td></tr>';
                return;
            }
            echo $kepala . '<td class="lbl sub">' . $butir() . $label . '</td><td class="amt"></td></tr>';
            foreach ($komponen as [$nama, $nilai]) {
                echo '<tr class="nb" style="page-break-before:avoid"><td class="lbl sub2">&ndash; ' . $nama . $imbuh . '</td>'
                   . '<td class="amt lemah">' . $rp($nilai) . '</td></tr>';
            }
            echo '<tr class="nb" style="page-break-before:avoid"><td class="lbl sub2">&ndash; Biaya Sewa'
               . ($adaListrik ? ' + Listrik' : '') . ($kenaPpn ? ' + PPN' : '') . $imbuh . '</td>'
               . '<td class="amt">' . $rp($total) . '</td></tr>';
        };

        /* Kepala bagiannya sendiri. Tanpa ini butir a/b jadwal menempel di
           bawah baris Grand Total, jadi terbaca seolah pembayaran periode
           pertama ADALAH rincian dari grand total itu. */
        echo '<tr><td class="lbl">' . $bagian() . 'Jadwal Pembayaran</td><td class="amt"></td></tr>';
        $mulaiBagian();
        $rinciPeriode($lblMuka, (float) $dpPeriode, '', false, $dimuka);
        /* Periode berurutan yang nilainya sama disatukan. Kontrak biasa selalu
           satu kelompok; yang bulan terakhirnya tidak penuh, atau yang dihargai
           per hari, terpecah sesuai nilainya masing-masing. */
        $nilaiRinci = $perPeriode['baris'] ?? [];
        while ($sisaDari <= $sisaSampai) {
            $s = $nilaiRinci ? $sisaDari : $sisaSampai;
            while ($nilaiRinci && $s < $sisaSampai && $nilaiRinci[$s]['nilai'] == $nilaiRinci[$sisaDari - 1]['nilai']) $s++;
            $terakhir = $nilaiRinci && $sisaDari === $jmlPeriode;
            $lblSisa  = $terakhir ? 'Pembayaran Periode Terakhir' : ($s === $sisaDari
                ? 'Pembayaran Periode ' . $urut($sisaDari)
                : 'Pembayaran Periode ' . $urut($sisaDari) . ' s.d ' . $urut($s));
            // Harga sebulannya tidak diketahui: yang dibagi rata itu
            // pembayarannya, bukan "sewa per bulan".
            $rinciPeriode($lblSisa . $rentang($sisaDari, $s), 1.0, $terakhir ? ''
                : ' <span class="muted">/ ' . ($perPeriode && !$nilaiRinci ? 'Periode' : 'Bulan') . '</span>', true, [$sisaDari]);
            $sisaDari = $s + 1;
        }
    endif;
    ?>
    </table>
    <?php if ($kenaPpn): ?><div class="muted" style="font-size:9px;margin-top:3px">*PPN 12% sesuai PMK Nomor 131 Tahun 2024.</div><?php endif; ?>
    </div>

    <?php /* NOTE MENYAMBUNG di bawah catatan PPN, tidak lagi dipaksa membuka
             halaman sendiri. Paksaan itu menyisakan setengah halaman kosong di
             bawah tabel rincian pada hampir setiap surat, lalu menaruh daftar
             ketentuan sendirian di halaman berikutnya — pembaca menghitungnya
             sebagai dua halaman padahal isinya satu.
             Yang dijaga paksaan itu tetap aman: .bagian melarang blok ini
             terpotong, jadi daftar ketentuan tidak pernah terbelah satu-dua
             poin di kaki halaman. Kalau sisa halaman tidak cukup, SELURUHNYA
             yang pindah — sama seperti sebelumnya, bedanya cuma tidak dipaksa
             pindah saat tempatnya sebenarnya masih ada. */ ?>
    <div class="bagian<?= skp_potong_kelas() ?>">
    <div class="sec">Note</div>
    <table class="notes">
        <?php foreach ($skpNotes as $i => $n): ?><tr><td class="nn"><?= $i + 1 ?>.</td><td class="nt"><?= $h($n) ?></td></tr><?php endforeach; ?>
    </table>
    </div>

    <?php endif; ?>

    <?php /* Kota & tanggal RATA KIRI pada semua dokumen — SKP, SKS, maupun
             Form Utilities, di kedua properti. Sejajar dengan kolom tanda
             tangan pertama di bawahnya, dan sama dengan Surat Penawaran yang
             memang sudah rata kiri sejak awal. */ ?>
    <div class="tgl-surat">Balikpapan, <?= $h($skpToday) ?></div>
    <?php
    /* ------------------------------------------------------------------
       Blok tanda tangan. Ketiga kolom dibangun dari SATU cetakan yang sama
       supaya sejajar. Dulu tiap kolom ditulis sendiri-sendiri, sehingga:
         - kolom yang judulnya dua baris ("Hormat Kami," + nama PT) mendorong
           nama di bawahnya turun satu baris, dan
         - kolom penyewa yang berisi gambar tanda tangan (bukan QR) menaikkan
           namanya, karena gambarnya lebih pendek daripada kotak QR.
       Sekarang jumlah baris judul disamakan dan ruang tanda tangan ketiganya
       setinggi sel tabel yang sama (mPDF mengabaikan height pada div, tetapi
       menghormatinya pada sel tabel), isinya menempel ke DASAR ruang — jadi
       nama & jabatan ketiga kolom selalu duduk di garis yang sama.
       ------------------------------------------------------------------ */
    // Halaman HTML surat tidak menyetel $PDF_MODE sama sekali, jadi nilainya
    // dibaca lewat empty() dulu — "use" pada closure akan memperingatkan
    // variabel yang belum ada.
    $skpModePdf = !empty($PDF_MODE);
    // Margin kotak mengikuti perataan kolomnya: kiri menempel garis kiri,
    // tengah betul-betul di tengah, kanan menempel garis kanan.
    // Kotak QR / garis tanda tangan selalu di TENGAH kolomnya; yang membuat
    // blok tepi terlihat mepet ke pinggir adalah lebar kolomnya, bukan
    // perataan isinya.
    $skpMargin = static fn(string $rata, string $bawah): string => '0 auto ' . $bawah;
    $skpKotakQr = static function (string $rata) use ($skp, $skpVerifyUrl, $h, $skpModePdf, $skpMargin): string {
        $m = $skpMargin($rata, '3px');
        // Pratinjau: kotaknya ada supaya letaknya persis seperti surat asli,
        // tetapi TIDAK memuat QR sungguhan — tokennya memang belum terbit, dan
        // QR yang dipindai lalu gagal lebih buruk daripada tidak ada QR.
        if (empty($skp['sign_token'])) {
            return '<table style="width:70px;margin:' . $m . ';border-collapse:collapse"><tr>'
                 . '<td style="width:70px;height:70px;border:1px dashed #cbd5e1;text-align:center;'
                 . 'vertical-align:middle;font-size:6.5px;color:#94a3b8;line-height:1.4">'
                 . 'QR validasi<br>terbit saat<br>disetujui</td></tr></table>'
                 . '<div class="qrhint ' . $rata . '">Scan untuk validasi</div>';
        }
        $kotak = $skpModePdf
            ? '<div class="qrbox" style="margin:' . $m . '">' . clara_qr_img($skpVerifyUrl, 18) . '</div>'
            : '<div class="qrbox" style="margin:' . $m . '" data-qr="' . $h($skpVerifyUrl) . '"></div>';
        return $kotak . '<div class="qrhint ' . $rata . '">Scan untuk validasi</div>';
    };
    // Ruang bergaris untuk tanda tangan basah. mPDF mengabaikan height pada
    // div tapi menghormatinya pada sel tabel, jadi dipakai tabel 1 sel —
    // sama seperti di Surat Penawaran (offer_print_template.php).
    $skpGarisTtd = static fn(string $rata): string =>
        '<table style="width:34mm;margin:' . $skpMargin($rata, '0') . ';border-collapse:collapse"><tr>'
        . '<td style="height:18mm;border-bottom:1px solid #111;font-size:1pt;color:#ffffff">&nbsp;</td>'
        . '</tr></table>';

    $skpSudahTtd = ($skp['status'] ?? '') === 'signed';
    $skpKetPenyewa = '';
    if ($skpSudahTtd && !empty($skp['signature_data'])) {
        $skpTtdPenyewa = '<img src="' . $h($skp['signature_data']) . '" alt="TTD" style="max-height:60px;max-width:100%">';
        $skpKetPenyewa = '<span class="ttd-ket"><span style="color:#16a34a">&#9632;</span> Ditandatangani elektronik '
                       . $h(substr($skp['signed_at'] ?? '', 0, 16)) . '</span>';
    } elseif ($skpSudahTtd && ($skp['sign_method'] ?? '') === 'wet') {
        $skpTtdPenyewa = $skpGarisTtd('kanan');
        $skpKetPenyewa = '<span class="ttd-ket"><span style="color:#16a34a">&#9632;</span> Ditandatangani basah (scan terlampir)</span>';
    } else {
        $skpTtdPenyewa = $skpGarisTtd('kanan');
    }

    // Jabatan sales menyebut propertinya: "Sales e-Walk", "Sales Executive
    // Pentacity", dan seterusnya. Surat dari kedua properti dipegang orang
    // yang sama, jadi tanpa nama properti pembacanya tidak tahu sales itu
    // mewakili mal yang mana.
    $skpJabSales = skp_jabatan_properti(
        (string) ($d['sales_jabatan'] ?? ''),
        (string) ($d['property_name'] ?? '')
    );

    $skpKolomTtd = [
        [
            'rata'  => 'kiri',
            'peran' => $skpDocType === 'sks' ? 'Hormat Kami,<br><strong>PT. Wulandari Bangun Laksana, Tbk.</strong>' : 'Dibuat Oleh,',
            'ttd'   => $skpHasQr ? $skpKotakQr('kiri') : $skpGarisTtd('kiri'),
            'nama'  => $h(trim((string) ($d['sales_nama'] ?? $d['sales'] ?? '')) ?: '-'),
            'jab'   => $h($skpJabSales),
            'ket'   => '',
        ],
        [
            'rata'  => 'tengah',
            'peran' => $skpDocType === 'sks' ? 'Menyetujui,' : 'Mengetahui,',
            'ttd'   => $skpHasQr ? $skpKotakQr('tengah') : $skpGarisTtd('tengah'),
            'nama'  => $h($skpManager),
            'jab'   => 'Casual Leasing Manager',
            'ket'   => '',
        ],
        [
            'rata'  => 'kanan',
            'peran' => $skpDocType === 'sks' ? 'Pihak Penyewa,' : ($skpDocType === 'fu' ? 'Pemohon,' : 'Menyetujui,'),
            'ttd'   => $skpTtdPenyewa,
            'nama'  => $h(($skpSudahTtd && ($skp['sign_name'] ?? '') !== '') ? $skp['sign_name'] : ($d['cp_name'] ?? '-')),
            'jab'   => 'Penanggung Jawab',
            'ket'   => $skpKetPenyewa,
        ],
    ];
    ?>
    <?php /* Satu tabel TIGA BARIS, bukan tiga kolom yang masing-masing
             menyusun isinya sendiri. Sel pada baris yang sama otomatis
             setinggi sel tertinggi, jadi kalau nama PT pecah jadi dua baris
             ketiga kolom ikut turun bersama — tidak ada lagi kolom yang
             bergeser sendiri. */ ?>
    <table class="sign">
        <tr><?php foreach ($skpKolomTtd as $kol): ?><td class="col peran <?= $kol['rata'] ?>"><?= $kol['peran'] ?></td><?php endforeach; ?></tr>
        <tr><?php foreach ($skpKolomTtd as $kol): ?><td class="col sigarea <?= $kol['rata'] ?>"><?= $kol['ttd'] ?></td><?php endforeach; ?></tr>
        <tr><?php foreach ($skpKolomTtd as $kol): ?><td class="col nama <?= $kol['rata'] ?>"><div class="name"><?= $kol['nama'] ?></div><div class="jab"><?= $kol['jab'] ?></div><?= $kol['ket'] ?></td><?php endforeach; ?></tr>
    </table>

    <?php /* Form Utilities: blok CATATAN berada di bawah tanda tangan, mengikuti
             susunan formulir kertasnya. */ ?>
    <?php if ($skpDocType === 'fu' && !empty($skpTpl['terms'])): ?>
    <div class="bagian">
    <div class="sec" style="margin-top:10mm">Catatan</div>
    <table class="notes">
        <?php foreach ($skpTpl['terms'] as $i => $t): ?><tr><td class="nn"><?= $i + 1 ?>.</td><td class="nt"><?= $h($t) ?></td></tr><?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
</div>
