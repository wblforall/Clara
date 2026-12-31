<?php
// ─── Dokumen konfirmasi per modul ────────────────────────────────────────────
// Exhibition → SKP (Surat Konfirmasi Pameran)
// Gudang     → SKS (Surat Konfirmasi Sewa Gudang)   — tabel harga sewa per unit
// Media      → FU  (Form Utilities Casual Leasing)  — daftar centang utilities
//
// Ketiganya memakai satu alur yang sama (draft → submit → approve manager +
// nomor & QR → TTD customer lewat tautan / unggah dokumen ber-TTD), hanya isi
// formulir & cetakannya yang berbeda. Isi teksnya (intro, peraturan, catatan
// kaki, daftar item) ditarik dari Template Dokumen sehingga bisa diubah user —
// lihat migrasi 044. Isi per dokumen disimpan di skp_documents.detail_json
// (migrasi 045) dan ikut terkunci ke snapshot saat approve.
require_once __DIR__ . '/skp_tahap.php';

/** Jenis dokumen untuk sebuah modul transaksi. */
function skp_doc_type(?string $module): string
{
    return match ($module) { 'gudang' => 'sks', 'media' => 'fu', default => 'skp' };
}

/** Modul asal sebuah jenis dokumen. */
function skp_doc_module(string $docType): string
{
    return match ($docType) { 'sks' => 'gudang', 'fu' => 'media', default => 'cl' };
}

/** Singkatan untuk nomor dokumen & judul halaman. */
function skp_doc_short(string $docType): string
{
    return match ($docType) { 'sks' => 'SKS', 'fu' => 'FU', default => 'SKP' };
}

/** Label panjang untuk badge & judul halaman. */
function skp_doc_label(string $docType): string
{
    return match ($docType) {
        'sks'   => 'SKS (Surat Konfirmasi Sewa Gudang)',
        'fu'    => 'Form Utilities (Media)',
        default => 'SKP (Surat Konfirmasi Pameran)',
    };
}

/**
 * Ukuran kertas cetak per jenis surat.
 *
 * Surat Gudang (sks) dicetak di F4/folio — itu kertas yang dipakai di kantor;
 * di A4 tata letaknya nanggung. Pameran (skp) & Form Utilities (fu) tetap A4.
 */
function skp_ukuran_kertas(string $docType): string
{
    return $docType === 'sks' ? 'F4' : 'A4';
}

/**
 * CSS pemadatan bertingkat untuk surat yang "nanggung".
 *
 * Dipakai penyesuai halaman di skp.php: surat dirender apa adanya dulu, dan
 * hanya kalau hasilnya dua halaman dengan halaman terakhir nyaris kosong
 * (lazimnya cuma blok tanda tangan) bentuk yang lebih rapat dicoba.
 *
 *   1 = jarak antar bagian dirapatkan. Ukuran huruf TIDAK disentuh.
 *   2 = tingkat 1 + huruf turun setengah poin (11pt -> 10.5pt). Masih ukuran
 *       surat resmi yang wajar; di bawah itu tidak dilakukan supaya surat ke
 *       client tidak terlihat dimampatkan.
 *   3 = tingkat 1 + huruf 10pt. Masih ukuran surat resmi yang lazim; di
 *       bawah ini tidak pernah dilakukan.
 *   4 = tingkat 3 + sisa jarak antar bagian dirapatkan. Hanya dipakai surat
 *       gudang berharga bertahap, yang diusahakan muat satu halaman.
 *
 * Kalau dirapatkan pun tetap tidak muat, suratnya DIBAGI — lihat
 * skp_css_potong(); pembagian tidak pernah digabung dengan pemampatan, sebab
 * kalau toh jadi dua halaman tidak ada gunanya ada yang disempitkan.
 */
function skp_css_rapat(int $tingkat): string
{
    if ($tingkat < 1) return '';
    $css = '
.skpdoc .doc-no { margin-bottom: 8px; }
.skpdoc .sec { margin: 9px 0 5px; }
.skpdoc table.kv td { padding: 1.5px 0; }
/* Tabel rincian ikut dirapatkan sejak tingkat pertama. Sebelumnya tingkat
   ini hanya menyentuh table.kv, padahal pada SKP bulanan berjadwal justru
   table.pay yang paling panjang — dua puluhan baris, dan tiap baris
   menyumbang 8px padding. Merapatkannya di sini jauh lebih tidak terasa
   daripada mengecilkan hurufnya di tingkat 2. */
.skpdoc table.pay td { padding: 2px 6px; }
.skpdoc table.pay td.sub2 { padding-top: 0; padding-bottom: 0; }
/* Form Utilities ikut dirapatkan, tapi dari 6px ke 3px — bukan dikembalikan ke
   angka tabel SKP. Tanpa baris ini, aturan .fu yang lebih khusus akan menang
   dan dokumen Media tidak pernah bisa dipadatkan sama sekali. */
.skpdoc table.pay.fu td { padding: 3px 6px; }
.skpdoc table.notes td.nt { padding-bottom: 2px; }
.skpdoc .tgl-surat { margin-top: 9px; }
.skpdoc table.sign { margin-top: 12px; }
.skpdoc.kertas { line-height: 1.24; }
.skpdoc.kertas .doc-sub { margin-bottom: 5px; }
.skpdoc.kertas .just { margin: 4px 0; }
.skpdoc.kertas .kaki { margin: 3px 0 6px; }
.skpdoc.kertas table.harga td { padding: 4px 7px; line-height: 1.32; }
.skpdoc.kertas p.judul-aturan { margin-top: 8px; }
.skpdoc.kertas ol.aturan li { margin-bottom: 0; }
';
    if ($tingkat === 2) {
        $css .= '
.skpdoc.kertas { font-size: 10.5pt; line-height: 1.18; }
.skpdoc.kertas table.idn td { font-size: 10.5pt; }
.skpdoc.kertas .doc-sub { font-size: 11.5pt; }
.skpdoc table.kv td, .skpdoc table.pay td, .skpdoc table.notes td.nt { font-size: 10.5px; }
.skpdoc .sec { margin: 7px 0 4px; }
.skpdoc table.sign { margin-top: 8px; }
.skpdoc table.sigarea td { height: 21mm; }
';
    }
    if ($tingkat >= 3) {
        // 10pt masih ukuran surat resmi yang lazim (Calibri 10–11pt). Di bawah
        // ini tidak pernah dilakukan — lebih baik suratnya dibagi dua.
        $css .= '
.skpdoc.kertas { font-size: 10pt; line-height: 1.16; }
.skpdoc.kertas table.idn td { font-size: 10pt; }
.skpdoc.kertas .doc-sub { font-size: 11pt; }
.skpdoc.kertas .kaki { font-size: 9pt; margin: 2px 0 5px; }
.skpdoc.kertas table.harga th, .skpdoc.kertas table.harga td { font-size: 9pt; padding: 3px 6px; line-height: 1.25; }
.skpdoc table.kv td, .skpdoc table.pay td, .skpdoc table.notes td.nt { font-size: 10px; }
.skpdoc .sec { margin: 6px 0 4px; }
.skpdoc table.sign { margin-top: 6px; }
.skpdoc table.sigarea td { height: 20mm; }
.skpdoc .qrbox { width: 64px; height: 64px; }
.skpdoc .qrbox img, .skpdoc .qrbox svg { width: 64px !important; height: 64px !important; }
';
    }
    if ($tingkat >= 4) {
        $css .= '
.skpdoc.kertas .doc-no { margin-bottom: 4px; }
.skpdoc.kertas p { margin-top: 2px; margin-bottom: 2px; }
.skpdoc.kertas .just { margin: 2px 0 3px; }
.skpdoc.kertas p.judul-aturan { margin-top: 4px; }
.skpdoc.kertas .bayar { margin: 4px 0 0; }
.skpdoc .tgl-surat { margin-top: 4px; }
.skpdoc table.sign { margin-top: 2px; }
';
    }
    return '<style>' . $css . '</style>';
}

/**
 * Nomor urut titik potong halaman.
 *
 * Tiap bagian surat yang MASUK AKAL dijadikan awal halaman baru memanggil ini
 * sekali, berurutan dari atas. Penyesuai halaman di skp.php lalu memilih
 * SALAH SATU nomornya — yang pembagiannya paling seimbang — lewat
 * skp_css_potong(). Dulu titik potongnya dipaku satu ("Rincian Pembayaran
 * Sewa"), sehingga surat yang titik seimbangnya di bagian lain terbelah di
 * tempat yang salah dan halaman pertamanya tinggal separuh.
 *
 * Dipanggil dengan $ulang = true di awal tiap kali surat dirender, supaya
 * penomorannya selalu mulai dari 1.
 */
function skp_potong_nomor(bool $ulang = false): int
{
    static $n = 0;
    if ($ulang) { $n = 0; return 0; }
    return ++$n;
}

function skp_potong_kelas(bool $ulang = false): string
{
    if ($ulang) { skp_potong_nomor(true); return ''; }
    return ' potong-' . skp_potong_nomor();
}

/**
 * Titik potong yang SEDANG dipilih penyesuai halaman (0 = tidak dibagi).
 *
 * Dibutuhkan bagian yang tidak bisa dipotong lewat CSS saja — daftar bernomor
 * peraturan gudang. mPDF mengulang penomoran dari 1 kalau satu <ol> dipotong
 * di tengah, jadi daftarnya harus dipecah jadi dua <ol> dengan start= yang
 * benar, dan itu hanya bisa dilakukan saat HTML-nya dibangun.
 */
function skp_potong_dipilih(?int $ke = null): int
{
    static $pilih = 0;
    if ($ke !== null) $pilih = $ke;
    return $pilih;
}

/** Gaya yang memaksa bagian ke-$ke mulai di halaman baru. 0 = tidak dibagi. */
function skp_css_potong(int $ke): string
{
    if ($ke < 1) return '';
    // page-break-inside:auto sengaja ikut: bagian yang dipaksa mulai di halaman
    // baru sudah berada di puncak halaman kosong, dan menggabungkannya dengan
    // "jangan dipotong" membuat mPDF menyisipkan halaman kosong.
    return '<style>.skpdoc .potong-' . $ke . ', .potong-' . $ke
         . ' { page-break-before: always; margin-top: 0; page-break-inside: auto; }</style>';
}

/**
 * Jabatan penanda tangan dari pihak mal, LENGKAP dengan nama propertinya:
 * "Sales e-Walk", "Sales Executive Pentacity", dan seterusnya.
 *
 * Orang yang sama memegang surat dari kedua properti, jadi jabatan tanpa nama
 * mal membuat pembaca surat tidak tahu sales itu mewakili mal yang mana.
 * Kalau jabatan di Master PIC sudah menyebut propertinya, tidak ditambah dua
 * kali.
 */
function skp_jabatan_properti(string $jabatan, string $namaProperti): string
{
    $jabatan = trim($jabatan) ?: 'Sales';
    $pendek  = stripos($namaProperti, 'pentacity') !== false ? 'Pentacity' : 'e-Walk';
    return stripos($jabatan, $pendek) !== false ? $jabatan : $jabatan . ' ' . $pendek;
}

/** Judul baku di kepala cetakan (bisa ditimpa "Perihal" template). */
function skp_doc_title(string $docType): string
{
    return match ($docType) {
        'sks'   => 'Surat Konfirmasi Sewa Gudang',
        'fu'    => 'Form Utilities Casual Leasing',
        default => 'Surat Konfirmasi Pameran',
    };
}

/**
 * Judul yang tercetak di kepala dokumen.
 *
 * Gudang & Media memakai perihal dari templatenya (memang sudah berbunyi
 * "Surat Konfirmasi Sewa Gudang" / "Form Utilities"). SKP TIDAK boleh ikut
 * template Surat Penawaran — perihal di sana berbunyi "Surat Penawaran Sewa
 * Area Pameran", padahal dokumen ini surat konfirmasi, bukan penawaran.
 */
function skp_doc_heading(string $docType, array $tpl = []): string
{
    if ($docType === 'skp') return skp_doc_title($docType);   // Surat Konfirmasi Pameran
    return ((string) ($tpl['perihal'] ?? '')) ?: skp_doc_title($docType);
}

/**
 * Template dokumen milik sebuah modul (default properti). Query langsung supaya
 * halaman SKP tidak perlu memuat seluruh offers.php.
 *
 * $jenis 'bertahap' = surat gudang berharga bertahap, yang butir keterangan dan
 * peraturannya berbeda. Kalau template itu tidak ada, dipakai template biasanya.
 */
function skp_template(PDO $pdo, int $pid, string $module, string $jenis = ''): array
{
    $st = $pdo->prepare("SELECT * FROM offer_templates WHERE property_id=? AND module=? AND unit_type IN ('', ?) AND status='active' ORDER BY unit_type = ? DESC, id LIMIT 1");
    $st->execute([$pid, $module, $jenis, $jenis]);
    return skp_template_isi($st->fetch() ?: []);
}

/** Isi template dari satu baris offer_templates, tersimpan maupun belum. */
function skp_template_isi(array $t): array
{
    $arr = fn(string $k) => json_decode((string) ($t[$k] ?? '[]'), true) ?: [];
    // Judul kolom tabel diambil dari Template Dokumen yang sama dengan yang
    // dipakai Surat Penawaran. Sebelumnya Surat Konfirmasi Sewa Gudang menulis
    // judul kolomnya sendiri di dalam kode, sehingga apa pun yang disetel di
    // Master Template tidak pernah terpakai di suratnya.
    // Bawaannya disalin di sini, bukan dengan memuat offers.php — berkas itu
    // sendiri memuat berkas ini, dan memuatnya balik hanya untuk satu daftar
    // judul membuat lingkaran yang tidak perlu.
    $judulBawaan = function_exists('offer_judul_bawaan') ? offer_judul_bawaan() : [
        'kolom_lokasi' => 'Lokasi / Titik',
        'kolom_luas'   => 'Luasan',
        'kolom_harga'  => 'Harga Sewa / Periode',
        'kolom_ket'    => 'Keterangan',
    ];
    $judul = array_merge($judulBawaan, json_decode((string) ($t['judul_json'] ?? '{}'), true) ?: []);
    return [
        'name'    => (string) ($t['name'] ?? ''),
        'perihal' => (string) ($t['perihal'] ?? ''),
        'intro'   => (string) ($t['intro'] ?? ''),
        'terms'   => $arr('terms_json'),
        'notes'   => $arr('notes_json'),
        'judul'   => $judul,
        'extra'   => json_decode((string) ($t['extra_json'] ?? '{}'), true) ?: [],
    ];
}

/** Nama hari: Senin … Minggu. */
function skp_hari(?string $d): string
{
    $t = strtotime((string) $d);
    if (!$t) return '';
    return ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', "Jumat", 'Sabtu'][(int) date('w', $t)];
}

/** Tanggal gaya Indonesia: 1 Maret 2026. */
function skp_tgl(?string $d): string
{
    $t = strtotime((string) $d);
    if (!$t) return "";
    $bln = [1=>"Januari","Februari","Maret","April","Mei","Juni","Juli","Agustus","September","Oktober","November","Desember"];
    return (int) date("j", $t) . " " . $bln[(int) date("n", $t)] . " " . date("Y", $t);
}

/** Ganti placeholder pada teks template dokumen. */
function skp_fill(string $text, array $v): string
{
    return strtr($text, [
        '{hari}'    => $v['hari'] ?? '',
        '{periode}' => $v['periode'] ?? '',
        '{deposit}' => $v['deposit'] ?? '',
        '{total}'   => $v['total'] ?? '',
        '{ppn}'     => $v['ppn'] ?? '',
        '{grand}'   => $v['grand'] ?? '',
        '{lama}'    => $v['lama'] ?? '',
        '{deposit_persen}' => $v['deposit_persen'] ?? '',
    ]);
}

// ─── Isi awal formulir (dari template + data sumber) ─────────────────────────

/** Struktur detail kosong/berisi default utk dokumen baru. */
/** Nilai pertama yang benar-benar berisi — '' dan null sama-sama dianggap kosong. */
function skp_pilih_isi(...$nilai): string
{
    foreach ($nilai as $v) {
        $v = trim((string) ($v ?? ''));
        if ($v !== '') return $v;
    }
    return '';
}

function skp_detail_defaults(array $tpl, string $docType, array $src, array $amt = []): array
{
    if ($docType === 'sks') {
        $mulai   = trim((string) ($src['start_date'] ?? ''));
        $selesai = trim((string) ($src['end_date'] ?? ''));
        $periode = $mulai !== '' ? skp_tgl($mulai) . ' s.d ' . skp_tgl($selesai) : '';
        $hari    = ($mulai !== '' && $selesai !== '')
            ? (string) ((int) ((strtotime($selesai) - strtotime($mulai)) / 86400) + 1) : '';
        $ket = $mulai === '' ? [] : array_map(
            fn($b) => skp_fill((string) $b, [
                'periode' => $periode, 'hari' => $hari,
                'lama'    => skp_tahap_lama(count(skp_tahap_siklus($mulai, $selesai))),
                'deposit' => money((float) ($src['deposit_amount'] ?? 0)),
            ]),
            $tpl['extra']['keterangan_default'] ?? []
        );
        return [
            // Nama toko hampir selalu sama dengan merek yang terdaftar di
            // Master Client — diisikan sebagai bawaan supaya tidak perlu
            // diketik ulang, dan tetap bisa diganti.
            'nama_toko'     => (string) ($src['brand_name'] ?? ''),
            'lokasi_tenant' => '',
            'jenis_usaha'   => (string) ($src['business_type'] ?? ''),
            'lokasi_gudang' => skp_pilih_isi($src['floor'] ?? '', $src['location_name'] ?? '', $src['master_code'] ?? ''),
            // Bullet keterangan mentah (masih ber-placeholder) supaya bisa disusun
            // ulang di layar begitu tanggalnya diisi.
            'ket_tpl'       => array_values($tpl['extra']['keterangan_default'] ?? []),
            'rows'          => [[
                'lokasi'      => skp_pilih_isi($src['floor'] ?? '', $src['location_name'] ?? '', $src['master_code'] ?? ''),
                'luas'        => ((float) ($src['area_sqm'] ?? $src['unit_area'] ?? 0)) ?: '',
                'harga_m2'    => '',
                'harga_bulan' => '',
                'total'       => ((float) ($amt['total'] ?? 0)) ?: '',
                'keterangan'  => implode("\n", $ket),
            ]],
        ];
    }

    if ($docType === 'fu') {
        // 'ket' hanya dipakai item bernama "Lainnya" — namanya sendiri belum
        // menyebut apa pun, jadi isinya ditulis sendiri oleh pengisi formulir.
        $mk = fn(array $names) => array_map(
            fn($n) => ['nama' => (string) $n, 'checked' => 0, 'ket' => '', 'lokasi' => '', 'biaya' => '', 'satuan' => '',
                       'tarif' => '', 'titik' => '', 'hari' => ''],
            $names
        );
        return [
            // Nama acara yang digelar penyewa. Satu penyewa bisa mengajukan
            // beberapa Form Utilities untuk acara yang berbeda di bulan yang
            // sama, dan tanpa nama acaranya surat-surat itu tidak bisa
            // dibedakan satu sama lain — bahkan oleh penyewanya sendiri.
            'nama_event'        => '',
            'lokasi_kegiatan'   => (string) ($src['location_name'] ?? $src['master_code'] ?? ''),
            'tanggal_pemakaian' => trim((string) ($src['start_date'] ?? '')) !== ''
                ? skp_tgl((string) $src['start_date']) . ' – ' . skp_tgl((string) $src['end_date'])
                : '',
            'utilities'   => $mk($tpl['extra']['utilities']   ?? []),
            'media_promo' => $mk($tpl['extra']['media_promo'] ?? []),
            'parkir'      => $mk($tpl['extra']['parkir']      ?? []),
            // Bawaannya harga TAMPIL, seperti selama ini.
            'sembunyi_harga' => ['utilities' => 0, 'media_promo' => 0, 'parkir' => 0],
            'plat_nomor'  => '',
            'ppn'         => '',
            'grand'       => '',
            'terbilang'   => '',
        ];
    }

    return [];
}

/** Baca isi formulir modul dari POST. */
function skp_detail_from_post(string $docType): array
{
    if ($docType === 'sks') {
        $rows = [];
        foreach ((array) ($_POST['row'] ?? []) as $r) {
            $lokasi = trim((string) ($r['lokasi'] ?? ''));
            $luas   = trim((string) ($r['luas'] ?? ''));
            $luasNum = $luas === '' ? '' : (float) str_replace(',', '.', str_replace('.', '', $luas));
            if ($lokasi === '' && $luas === '') continue;   // baris kosong dibuang
            $rows[] = [
                'lokasi'      => $lokasi,
                'luas'        => $luasNum,
                // Disimpan sebagai angka murni — supaya saat dibuka lagi tetap
                // terbaca & cetakannya bisa diformat 'Rp 110.000' dengan benar.
                'harga_m2'    => parse_rupiah((string) ($r['harga_m2'] ?? '0')),
                'harga_bulan' => parse_rupiah((string) ($r['harga_bulan'] ?? '0')),
                'total'       => parse_rupiah((string) ($r['total'] ?? '0')),
                'keterangan'  => trim((string) ($r['keterangan'] ?? '')),
            ];
        }
        $detail = [
            'ket_tpl'       => json_decode((string) post('d_ket_tpl', '[]'), true) ?: [],
            'nama_toko'     => trim((string) post('d_nama_toko', '')),
            'lokasi_tenant' => trim((string) post('d_lokasi_tenant', '')),
            'jenis_usaha'   => trim((string) post('d_jenis_usaha', '')),
            'lokasi_gudang' => trim((string) post('d_lokasi_gudang', '')),
            'rows'          => $rows,
        ];
        // Harga bertahap: rincian tiap gudang diisi dari hitungan tahapnya,
        // bukan dari angka kiriman, supaya keduanya tidak bisa berbeda.
        if ($tahap = skp_tahap_dari_post()) {
            $detail['tahap'] = $tahap;
            $detail = skp_tahap_terapkan($detail, skp_tahap_hitung($detail, ...skp_tahap_tanggal_post()));
        }
        return $detail;
    }

    if ($docType === 'fu') {
        $grup = function (string $key): array {
            $out = [];
            foreach ((array) ($_POST[$key] ?? []) as $i => $r) {
                $nama = trim((string) ($r['nama'] ?? ''));
                if ($nama === '') continue;
                $out[] = [
                    'nama'    => $nama,
                    'checked' => !empty($r['checked']) ? 1 : 0,
                    // Isian bebas pada baris "Lainnya".
                    'ket'     => trim((string) ($r['ket'] ?? '')),
                    'lokasi'  => trim((string) ($r['lokasi'] ?? '')),
                    // Angka murni supaya bisa dijumlahkan & dicetak "Rp. 400.000".
                    'biaya'   => parse_rupiah((string) ($r['biaya'] ?? '0')),
                    // Keterangan satuan bebas, mis. "/Titik/Hari".
                    'satuan'  => trim((string) ($r['satuan'] ?? '')),
                    // Bahan hitungan biayanya, supaya surat bisa mencetak
                    // "Rp. 135.000 × 5 titik × 7 hari = Rp. 4.725.000" dan
                    // bukan hanya angka jadinya. Boleh kosong: item yang
                    // harganya borongan tetap tercetak satu angka seperti dulu.
                    'tarif'   => parse_rupiah((string) ($r['tarif'] ?? '0')),
                    'titik'   => max(0, (int) preg_replace('/\D/', '', (string) ($r['titik'] ?? ''))),
                    'hari'    => max(0, (int) preg_replace('/\D/', '', (string) ($r['hari'] ?? ''))),
                ];
            }
            return $out;
        };
        $sembunyi = (array) ($_POST['d_sembunyi'] ?? []);
        return [
            'nama_event'        => mb_substr(trim((string) post('d_nama_event', '')), 0, 160),
            'lokasi_kegiatan'   => trim((string) post('d_lokasi_kegiatan', '')),
            'tanggal_pemakaian' => trim((string) post('d_tanggal_pemakaian', '')),
            'utilities'         => $grup('util'),
            'media_promo'       => $grup('promo'),
            'parkir'            => $grup('parkir'),
            // Sembunyikan kolom biaya per kelompok saat dicetak. Biayanya tetap
            // tersimpan — yang berubah hanya apa yang tercetak dan apa yang
            // ikut dijumlahkan ke Total Nilai Sewa.
            'sembunyi_harga'    => [
                'utilities'   => !empty($sembunyi['utilities'])   ? 1 : 0,
                'media_promo' => !empty($sembunyi['media_promo']) ? 1 : 0,
                'parkir'      => !empty($sembunyi['parkir'])      ? 1 : 0,
            ],
            'plat_nomor'        => trim((string) post('d_plat_nomor', '')),
            // Angka rincian boleh diketik sendiri — yang tersimpan dipakai apa
            // adanya saat dicetak.
            'ppn'               => parse_rupiah((string) post('d_ppn', '0')),
            'grand'             => parse_rupiah((string) post('d_grand', '0')),
            'terbilang'         => trim((string) post('d_terbilang', '')),
        ];
    }

    return [];
}

/**
 * Samakan daftar item Form Utilities dengan daftar di Template Dokumen.
 *
 * Isi dokumen disimpan sebagai salinan (detail_json) supaya dokumen yang sudah
 * terbit tidak ikut berubah ketika templatenya diubah. Untuk dokumen yang MASIH
 * draft salinan itu justru menyesatkan: daftar itemnya membeku di keadaan saat
 * dokumen dibuat.
 *
 * Maka selama dokumennya masih bisa diedit, daftarnya disamakan DUA ARAH:
 *
 *   - item template yang belum ada di dokumen → ditambahkan di bawah daftarnya;
 *   - item yang sudah DIHAPUS dari template → ikut hilang dari dokumen.
 *
 * Yang kedua dijaga ketat: item hanya boleh hilang bila belum tersentuh sama
 * sekali — belum dicentang, belum berisi biaya, keterangan, atau lokasi. Item
 * yang sudah dipakai tetap tinggal walaupun templatenya berubah, karena itu
 * keputusan orang yang mengisi dokumennya, bukan keputusan template.
 *
 * Penjaga kedua: bila daftar template kelompok itu KOSONG (templatenya memang
 * belum diatur), tidak ada yang dibuang sama sekali. Tanpa itu, template yang
 * belum diisi akan mengosongkan daftar item seluruh dokumen draft.
 */
function skp_fu_sinkron_tpl(array $det, array $tpl): array
{
    foreach (['utilities', 'media_promo', 'parkir'] as $k) {
        $tplNama = [];
        foreach ((array) ($tpl['extra'][$k] ?? []) as $n) {
            $n = trim((string) $n);
            if ($n !== '') $tplNama[mb_strtolower($n)] = $n;
        }
        $bolehBuang = $tplNama !== [];
        $hasil = $ada = [];
        foreach ((array) ($det[$k] ?? []) as $it) {
            $nama = trim((string) ($it['nama'] ?? ''));
            if ($nama === '') continue;
            $kunci = mb_strtolower($nama);
            $terpakai = !empty($it['checked'])
                || (float) ($it['biaya'] ?? 0) > 0
                || trim((string) ($it['ket'] ?? '')) !== ''
                || trim((string) ($it['lokasi'] ?? '')) !== '';
            // Satu item boleh punya BEBERAPA baris — satu per titik pemasangan,
            // masing-masing dengan lokasi dan biayanya sendiri. Jadi nama yang
            // berulang tidak lagi otomatis dianggap kembar: yang dibuang hanya
            // baris kembar yang masih kosong (sisa daftar lama, atau tombol
            // "+ titik" yang diklik lalu tidak jadi dipakai).
            if (in_array($kunci, $ada, true) && !$terpakai) continue;
            if ($bolehBuang && !$terpakai && !isset($tplNama[$kunci])) continue;
            $hasil[] = $it;
            $ada[]   = $kunci;
        }
        foreach ($tplNama as $kunci => $nama) {
            if (in_array($kunci, $ada, true)) continue;
            $hasil[] = ['nama' => $nama, 'checked' => 0, 'ket' => '', 'lokasi' => '', 'biaya' => '', 'satuan' => '',
                        'tarif' => '', 'titik' => '', 'hari' => ''];
            $ada[]   = $kunci;
        }
        $det[$k] = $hasil;
    }
    return $det;
}

// ─── Blok formulir (dipanggil dari skp_form) ─────────────────────────────────

function skp_detail_form(string $docType, array $d, bool $editable, array $srcHarga = []): void
{
    $dis = $editable ? '' : 'disabled';
    // Blok harga disisipkan setelah data client/kegiatan modulnya, sehingga
    // semua angka uang berkumpul di bagian bawah formulir.
    $harga = fn(string $modul) => $srcHarga ? skp_blok_harga($modul, $srcHarga, $editable) : null;
    if ($docType === 'sks') {
        $rows = $d['rows'] ?: [['lokasi' => '', 'luas' => '', 'harga_m2' => '', 'harga_bulan' => '', 'total' => '', 'keterangan' => '']];
        ?>
        <input type="hidden" name="d_ket_tpl" value="<?= h(json_encode($d['ket_tpl'] ?? [], JSON_UNESCAPED_UNICODE)) ?>">
        <h3>Identitas Tambahan (Gudang)</h3>
        <div class="form-grid">
            <div><label>Nama Toko</label><input name="d_nama_toko" value="<?= h($d['nama_toko'] ?? '') ?>" <?= $dis ?>></div>
            <div><label>Lokasi Tenant (Lantai/Unit)</label><input name="d_lokasi_tenant" value="<?= h($d['lokasi_tenant'] ?? '') ?>" placeholder="mis. P5 Pentacity" <?= $dis ?>></div>
            <div><label>Jenis Usaha</label><input name="d_jenis_usaha" value="<?= h($d['jenis_usaha'] ?? '') ?>" <?= $dis ?>></div>
            <div><label>Lokasi Gudang Yang Akan Disewa</label><input name="d_lokasi_gudang" value="<?= h($d['lokasi_gudang'] ?? '') ?>" placeholder="mis. P5 B13" <?= $dis ?>></div>
        </div>

        <?php $harga('gudang'); ?>
        <?php if (skp_tahap_aktif($d)): ?>
        <?php /* Tampilan lama tidak punya isian tahap. Datanya ikut dikirim apa
                 adanya supaya menyimpan dari sini tidak menghapusnya. */ ?>
        <input type="hidden" name="tahap_aktif" value="1">
        <input type="hidden" name="tahap_deposit_persen" value="<?= h(angka($d['tahap']['deposit_persen'] ?? 0)) ?>">
        <input type="hidden" name="tahap_catat_mulai" value="<?= h((string) ($d['tahap']['catat_mulai'] ?? '')) ?>">
        <?php foreach (array_values((array) ($d['tahap']['daftar'] ?? [])) as $i => $t): foreach (['sampai', 'dasar', 'diskon', 'm2', 'bulan'] as $k): ?>
        <input type="hidden" name="tahap[<?= $i ?>][<?= $k ?>]" value="<?= h($k === 'diskon' ? angka($t[$k] ?? 0) : (string) (is_numeric($t[$k] ?? '') ? (int) $t[$k] : ($t[$k] ?? ''))) ?>">
        <?php endforeach; endforeach; ?>
        <p style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:10px 14px;font-size:13px;color:#1e40af">
            Dokumen ini memakai <strong>harga bertahap</strong>. Harga tiap tahapnya diubah di tampilan baru; di sini total dan harga per bulannya dihitung dari tahap itu.</p>
        <?php endif; ?>

        <h3>Rincian Harga Sewa Gudang <span style="font-weight:400;font-size:12px;color:var(--muted)">(bisa lebih dari satu unit)</span></h3>
        <div style="overflow-x:auto">
        <table class="data" id="sks-rows" style="width:100%;min-width:720px">
            <thead><tr>
                <th style="width:16%">Lokasi</th><th style="width:9%">Luasan (m²)</th>
                <th style="width:15%">Harga Sewa /m²/Bulan</th><th style="width:15%">Harga Sewa /Bulan</th>
                <th style="width:15%">Total Harga Sewa</th><th>Keterangan <span class="muted" style="font-weight:400">(1 baris = 1 bullet)</span></th>
                <?php if ($editable): ?><th style="width:34px"></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $i => $r): ?>
                <tr>
                    <td><input name="row[<?= $i ?>][lokasi]" value="<?= h($r['lokasi'] ?? '') ?>" style="width:100%" <?= $dis ?>></td>
                    <td><input name="row[<?= $i ?>][luas]" value="<?= h(skp_num($r['luas'] ?? '')) ?>" inputmode="decimal" style="width:100%;text-align:right" <?= $dis ?>></td>
                    <td><?php skp_input_rp("row[{$i}][harga_m2]", $r['harga_m2'] ?? '', $dis, false, true); ?></td>
                    <td><?php skp_input_rp("row[{$i}][harga_bulan]", $r['harga_bulan'] ?? '', $dis, false, true); ?></td>
                    <td><?php skp_input_rp("row[{$i}][total]", $r['total'] ?? '', $dis, false, true); ?></td>
                    <td><textarea name="row[<?= $i ?>][keterangan]" class="ket-baris" rows="4" style="width:100%" <?= $dis ?>><?= h($r['keterangan'] ?? '') ?></textarea></td>
                    <?php if ($editable): ?><td><button type="button" class="btn light sks-del" title="Hapus baris" style="padding:2px 8px">✕</button></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if ($editable): ?>
        <p style="margin:8px 0 0"><button type="button" class="btn light" id="sks-add">+ Tambah Baris Unit</button></p>
        <?php skp_sks_skrip(); ?>
        <?php endif;
        return;
    }

    if ($docType === 'fu') {
        ?>
        <h3>Data Permohonan (Media)</h3>
        <div class="form-grid">
            <?php /* Keduanya terisi sendiri dari Titik Media & tanggal di atas —
                     tetap bisa diketik ulang bila penulisannya mau lain. */ ?>
            <?php /* Dokumen lama bisa menyimpan penggal yang berulang ("Atrium - GF -
                     Atrium - GF"). Dilebur di sini juga, bukan hanya saat dicetak,
                     supaya yang terlihat di formulir sama dengan yang tercetak —
                     dan tersimpan rapi begitu dokumennya disimpan lagi. */ ?>
            <div><label>Lokasi Kegiatan</label><input name="d_lokasi_kegiatan" value="<?= h(clara_gabung_lokasi($d['lokasi_kegiatan'] ?? '')) ?>" <?= $dis ?>><div class="help">Otomatis mengikuti Titik Media.</div></div>
            <div><label>Tanggal Pemakaian</label><input name="d_tanggal_pemakaian" value="<?= h($d['tanggal_pemakaian'] ?? '') ?>" <?= $dis ?>><div class="help">Otomatis mengikuti tanggal sewa.</div></div>
            <div><label>Nama Event <span class="muted" style="font-weight:400">(opsional)</span></label><input name="d_nama_event" value="<?= h($d['nama_event'] ?? '') ?>" placeholder="mis. Event BYD" <?= $dis ?>><div class="help">Tercetak di surat, tepat di bawah Tanggal Pemakaian.</div></div>
        </div>

        <?php $harga('media'); ?>

        <?php
        /* Satu saklar per kelompok: "Sembunyikan harga". Dicentang → kolom
           biaya tidak dicetak di surat, DAN biayanya tidak ikut menambah Total
           Nilai Sewa. Harga yang sudah diketik tetap tersimpan, jadi saklarnya
           bisa dilepas lagi kapan saja tanpa mengetik ulang. */
        $sbn = (array) ($d['sembunyi_harga'] ?? []);
        $saklar = function (string $key) use ($sbn, $dis) {
            $on = !empty($sbn[$key]);
            echo '<label class="fu-sembunyi" style="font-weight:400;font-size:12px;color:var(--muted);display:inline-flex;align-items:center;gap:6px;margin-left:10px">'
               . '<input type="checkbox" id="fu-sbn-' . h($key) . '" name="d_sembunyi[' . h($key) . ']" value="1" data-grup="' . h($key) . '"'
               . ($on ? ' checked' : '') . ' ' . $dis . ' style="width:15px;height:15px">'
               . 'Sembunyikan harga di surat</label>';
        };
        ?>
        <h3>Utilities <span style="font-weight:400;font-size:12px;color:var(--muted)">(centang yang dipakai, isi biayanya — biaya yang dicentang ikut menambah Total Nilai Sewa)</span><?php $saklar('utilities'); ?></h3>
        <?php skp_fu_group('util', $d['utilities'] ?? [], false, $editable, 'utilities'); ?>

        <h3>Media Promo<?php $saklar('media_promo'); ?></h3>
        <?php skp_fu_group('promo', $d['media_promo'] ?? [], true, $editable, 'media_promo'); ?>

        <h3>Parkir Kendaraan (Test Drive)<?php $saklar('parkir'); ?></h3>
        <?php skp_fu_group('parkir', $d['parkir'] ?? [], false, $editable, 'parkir'); ?>
        <div class="form-grid" style="margin-top:8px">
            <div class="wide"><label>Plat Nomor Kendaraan <span class="muted" style="font-weight:400">(STNK dilampirkan)</span></label><input name="d_plat_nomor" value="<?= h($d['plat_nomor'] ?? '') ?>" <?= $dis ?>></div>
        </div>
        <?php if ($editable): ?>
        <?php skp_fu_skrip(); ?>
        <?php endif; ?>
        <?php
        return;
    }
}

/**
 * Satu kelompok daftar centang pada Form Utilities.
 *
 * Bentuknya tabel — kolomnya lurus (centang / item / lokasi / biaya) supaya
 * daftar sepanjang ini terbaca sekali lihat; versi lama memakai baris flex
 * sehingga nama item ikut membungkus dan kotaknya tidak sejajar.
 */
function skp_fu_group(string $key, array $items, bool $withLokasi, bool $editable, string $grup = ''): void
{
    $dis = $editable ? '' : 'disabled';
    if (!$items) { echo '<p class="muted" style="margin:0">Daftar item belum diatur — isi lewat menu <strong>Template Penawaran → Media</strong>.</p>'; return; }
    // Tiga kelompok memakai gaya yang sama; ditulis sekali saja.
    static $gaya = false;
    if (!$gaya) {
        $gaya = true;
        echo '<style>'
           . '.fu-tabel td.fu-nama { font-weight: 600; }'
           . '.fu-tabel tr.fu-titik td.fu-nama { font-weight: 400; color: var(--muted); }'
           . '.fu-tabel tr.fu-titik td.fu-nama .fu-nama-teks:before { content: "\\21B3  "; }'
           . '.fu-aksi { display: block; margin-top: 3px; padding: 0; border: 0; background: none;'
           . ' font-size: 11px; font-weight: 400; color: var(--primary, #0d9488); cursor: pointer; }'
           . '.fu-aksi:hover { text-decoration: underline; }'
           . '.fu-tabel tr.fu-titik .fu-aksi { color: #b91c1c; }'
           . '</style>';
    }
    ?>
    <div style="overflow-x:auto">
    <table class="data fu-tabel" style="width:100%">
        <thead><tr>
            <th style="width:54px;text-align:center">Pakai</th>
            <th style="<?= $withLokasi ? 'width:26%' : '' ?>">Item</th>
            <?php if ($withLokasi): ?><th>Lokasi Pemasangan</th><?php endif; ?>
            <th style="width:250px">Hitungan <span style="font-weight:400;color:var(--muted);font-size:11px">(harga &times; titik &times; hari)</span></th>
            <th style="width:150px;text-align:right">Biaya</th>
            <th style="width:120px">Satuan</th>
        </tr></thead>
        <tbody>
        <?php
        $sebelum = '';
        foreach ($items as $i => $it):
            $nama = trim((string) ($it['nama'] ?? ''));
            $on   = !empty($it['checked']);
            // "Lainnya" tidak menyebut apa pun — barisnya diberi kotak isian
            // supaya yang dicentang itu jelas barangnya, bukan cuma biayanya.
            $bebas = strcasecmp($nama, 'Lainnya') === 0;
            // Baris titik TAMBAHAN: item yang sama dipasang di tempat lain,
            // dengan lokasi dan biayanya sendiri. Dikenali dari namanya yang
            // sama dengan baris tepat di atasnya — urutan itu pula yang dipakai
            // cetakan untuk menggabungkannya jadi satu item.
            $lanjutan = $sebelum !== '' && strcasecmp($nama, $sebelum) === 0;
            $sebelum  = $nama; ?>
            <tr class="fu-row<?= $lanjutan ? ' fu-titik' : '' ?>" data-grup="<?= h($grup) ?>"
                data-item="<?= h(mb_strtolower($nama)) ?>" style="background:<?= $on ? '#f0fdf4' : 'transparent' ?>">
                <td style="text-align:center">
                    <input type="hidden" name="<?= $key ?>[<?= $i ?>][nama]" value="<?= h($nama) ?>">
                    <input type="checkbox" class="fu-cek" name="<?= $key ?>[<?= $i ?>][checked]" value="1" <?= $on ? 'checked' : '' ?> <?= $dis ?>>
                </td>
                <td class="fu-nama"><span class="fu-nama-teks"><?= h($nama) ?></span>
                    <?php if ($bebas): ?>
                        <input name="<?= $key ?>[<?= $i ?>][ket]" value="<?= h($it['ket'] ?? '') ?>" placeholder="tulis sendiri itemnya"
                               style="width:100%;margin-top:4px;font-weight:400;font-size:11.5px" <?= $dis ?>>
                    <?php else: ?>
                        <input type="hidden" name="<?= $key ?>[<?= $i ?>][ket]" value="<?= h($it['ket'] ?? '') ?>">
                    <?php endif; ?>
                    <?php /* Satu item, beberapa titik: tombolnya hanya ada di kelompok
                             yang memang punya kolom lokasi — tanpa lokasi, dua baris
                             item yang sama tidak bisa dibedakan isinya. */ ?>
                    <?php if ($editable && $withLokasi): ?>
                        <?php if ($lanjutan): ?>
                            <button type="button" class="fu-aksi fu-hapus-titik">hapus titik ini</button>
                        <?php else: ?>
                            <button type="button" class="fu-aksi fu-tambah-titik">+ titik lain</button>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
                <?php if ($withLokasi): ?>
                <td><input name="<?= $key ?>[<?= $i ?>][lokasi]" value="<?= h($it['lokasi'] ?? '') ?>" placeholder="mis. Lobby Utama Lt. 1" style="width:100%" <?= $dis ?>></td>
                <?php endif; ?>
                <?php /* Harga satuan, jumlah titik, jumlah hari. Diisi di sini supaya
                         SURATNYA bisa mencetak hitungannya — formulir kertas memang
                         menuliskannya begitu ("Rp 135.000 x 5 titik x 7 hari =
                         Rp 4.725.000"), dan tanpa ketiga angka ini yang tersimpan
                         hanya hasil akhirnya. Boleh dikosongkan: item berharga
                         borongan tetap cukup mengisi kolom Biaya. */ ?>
                <td>
                    <div style="display:flex;align-items:center;gap:4px;font-size:11px;color:var(--muted)">
                        <?php skp_input_rp("{$key}[{$i}][tarif]", $it['tarif'] ?? '', $dis, false, true, 'fu-tarif'); ?>
                        <span>&times;</span>
                        <input name="<?= $key ?>[<?= $i ?>][titik]" class="fu-titik-n" inputmode="numeric"
                               value="<?= h((int) ($it['titik'] ?? 0) > 0 ? (string) (int) $it['titik'] : '') ?>" placeholder="0"
                               style="width:40px;text-align:right;font-size:11.5px;padding:0 4px" <?= $dis ?>>
                        <span>titik &times;</span>
                        <input name="<?= $key ?>[<?= $i ?>][hari]" class="fu-hari-n" inputmode="numeric"
                               value="<?= h((int) ($it['hari'] ?? 0) > 0 ? (string) (int) $it['hari'] : '') ?>" placeholder="0"
                               style="width:40px;text-align:right;font-size:11.5px;padding:0 4px" <?= $dis ?>>
                        <span>hari</span>
                    </div>
                    <?php /* Item yang sudah ada biayanya tapi hitungannya kosong tetap
                             tercetak satu angka saja di surat. Tanpa keterangan ini
                             orang mengira fiturnya tidak jalan — padahal yang kurang
                             tiga angka di baris ini. Dokumen lama semuanya begini. */ ?>
                    <?php
                    $hitungLengkap = (float) ($it['tarif'] ?? 0) > 0
                                  && (int) ($it['titik'] ?? 0) > 0
                                  && (int) ($it['hari'] ?? 0) > 0; ?>
                    <div class="fu-hint" style="margin-top:3px;font-size:10.5px;color:#92400e;<?= ($on && (float) ($it['biaya'] ?? 0) > 0 && !$hitungLengkap) ? '' : 'display:none' ?>">
                        Belum diisi &mdash; di surat hanya tercetak satu angka, tanpa rinciannya.
                    </div>
                </td>
                <td><?php skp_input_rp("{$key}[{$i}][biaya]", $it['biaya'] ?? '', $dis, false, true, 'fu-biaya'); ?></td>
                <td><input name="<?= $key ?>[<?= $i ?>][satuan]" value="<?= h($it['satuan'] ?? '') ?>" placeholder="/Titik/Hari" style="width:100%;font-size:11.5px" <?= $dis ?>></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php
}

// ─── Blok cetakan (dipanggil dari skp_print_body) ────────────────────────────

/**
 * Badan dokumen untuk SKS / Form Utilities. Mengembalikan HTML; blok tanda
 * tangan (QR manager + TTD customer) tetap dipakai bersama dari skp_print_body.
 */
function skp_detail_print(string $docType, array $d, array $tpl): string
{
    $h  = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $rp = fn($v) => is_numeric($v) ? 'Rp ' . number_format((float) $v, 0, ',', '.') : (string) $v;
    $det = $d['detail'] ?? [];
    $amt = $d['amounts'] ?? [];
    $o   = '';

    // Identitas penyewa — susunannya mengikuti formulir kertas masing-masing.
    if ($docType === 'sks') {
        // Susunan mengikuti berkas kertas "Surat Konfirmasi Sewa Gudang".
        $o .= '<table class="idn">';
        foreach ([
            'Nama Perusahaan/Pribadi'        => $d['company_name'] ?? '-',
            'Nama Penanggung Jawab'          => $d['cp_name'] ?? '-',
            'Alamat'                         => $d['address'] ?? '-',
            'No. Telepon/Fax'                => $d['phone'] ?? '-',
            'Nama Toko'                      => $det['nama_toko'] ?? '-',
            'Lokasi (Unit/Outlet)'           => $det['lokasi_tenant'] ?? '-',
            'Jenis Usaha'                    => $det['jenis_usaha'] ?? ($d['business_type'] ?? '-'),
            'Lokasi Gudang Yang Akan Disewa' => $det['lokasi_gudang'] ?? '-',
        ] as $l => $v) {
            $o .= '<tr><td class="l">' . $h($l) . '</td><td class="c">:</td><td>' . $h($v ?: '-') . '</td></tr>';
        }
        $o .= '</table>';

        if (!empty($tpl['intro'])) {
            $o .= '<p class="just">' . $h($tpl['intro']) . '</p>';
        }

        // Tabel harga — kolomnya tetap milik sistem (bisa banyak unit), hanya
        // bentuknya yang disamakan dengan kertas: kepala biru tua, isi biru muda.
        //
        // Kolom "Harga Sewa /Bulan" disembunyikan bila SELURUH barisnya berisi
        // angka yang sama dengan "Total Harga Sewa" — yang selalu terjadi pada
        // sewa gudang 1 bulan. Dua kolom berjudul beda berisi angka sama persis
        // membuat penyewa mengira ada dua komponen biaya, lalu menagih
        // penjelasan yang tidak ada. Kolomnya hanya disembunyikan; angkanya
        // tidak diubah sama sekali.
        $tahap = $d['tahap'] ?? skp_tahap_hitung($det, (string) ($d['start_date'] ?? ''), (string) ($d['end_date'] ?? ''));
        $barisGdg = $tahap ? [] : array_values((array) ($det['rows'] ?? []));
        $adaKolomBulan = false;
        foreach ($barisGdg as $r) {
            $hb = (float) ($r['harga_bulan'] ?? 0);
            if ($hb > 0 && round($hb) !== round((float) ($r['total'] ?? 0))) { $adaKolomBulan = true; break; }
        }
        // Judul kolom mengikuti Template Dokumen (Master Template Penawaran).
        // Kolom "per m²" dan "Total" khusus milik surat gudang, jadi judulnya
        // dirangkai dari judul harga yang disetel di template.
        // Judul kolom Lokasi, Luasan, dan Keterangan mengikuti Template Dokumen
        // (Master Template Penawaran). Kolom harga TIDAK: surat gudang punya
        // tiga kolom harga (per m², per bulan, total) sedangkan template hanya
        // menyediakan satu judul harga — memaksakannya ke tiga kolom hanya
        // menghasilkan judul yang janggal seperti "Total Harga Sewa / Periode".
        $jd = (array) ($tpl['judul'] ?? []);
        $jdl = fn(string $k, string $bawaan) => skp_pilih_isi($jd[$k] ?? '', $bawaan);
        if ($tahap) $o .= skp_tahap_tabel($det, $tahap, $jdl);
        else $o .= '<table class="harga"><tr>'
            . '<th style="width:28mm">' . $h($jdl('kolom_lokasi', 'Lokasi')) . '</th>'
            . '<th style="width:13mm">' . $h($jdl('kolom_luas', 'Luasan')) . ' (m2)</th>'
            . '<th style="width:23mm">Harga Sewa /m&sup2;/Bulan</th>'
            . ($adaKolomBulan ? '<th style="width:25mm">Harga Sewa /Bulan</th>' : '')
            . '<th style="width:25mm">Total Harga Sewa</th>'
            . '<th>' . $h($jdl('kolom_ket', 'Keterangan')) . '</th></tr>';
        foreach ($barisGdg as $r) {
            $ket = '';
            foreach (preg_split('/\R/', (string) ($r['keterangan'] ?? '')) as $b) {
                if (trim($b) !== '') $ket .= '● ' . $h(trim($b)) . '<br>';
            }
            $o .= '<tr>'
                . '<td class="n">' . $h($r['lokasi'] ?? '') . '</td>'
                . '<td class="n">' . $h(skp_num($r['luas'] ?? '')) . (($r['luas'] ?? '') !== '' ? ' m' : '') . '</td>'
                // Tarif dan harga per bulan boleh dikosongkan — kosong dicetak
                // kosong, bukan "Rp 0" yang terbaca sebagai gratis.
                . '<td class="n">' . ((float) ($r['harga_m2'] ?? 0) > 0 ? $h($rp($r['harga_m2'])) : '&nbsp;') . '</td>'
                . ($adaKolomBulan
                    ? '<td class="n">' . ((float) ($r['harga_bulan'] ?? 0) > 0 ? $h($rp($r['harga_bulan'])) : '&nbsp;') . '</td>'
                    : '')
                . '<td class="n">' . $h($rp($r['total'] ?? '')) . '</td>'
                . '<td class="ket">' . ($ket ?: '&nbsp;') . '</td></tr>';
        }
        if (!$tahap) $o .= '</table>';

        // Catatan PPN (catatan kaki pertama) berdiri tepat di bawah tabel.
        $notes = $tpl['notes'] ?? [];
        if (!empty($notes[0])) {
            $o .= '<div class="kaki">' . $h($notes[0]) . '</div>';
        }

        if (!empty($tpl['terms'])) {
            // Judul peraturan ditawarkan sebagai titik potong halaman: kalau
            // surat gudang tidak muat satu halaman, di sinilah batas yang
            // masuk akal untuk membaginya.
            // Titik potongnya di pembungkus, bukan di judulnya: halaman baru yang
            // dimulai dari DALAM blok "jangan dipotong" membuat mPDF berputar
            // tanpa henti, dan suratnya tidak pernah selesai dicetak.
            $o .= '<div class="bagian' . skp_potong_kelas()
                . '"><p class="judul-aturan"><strong>Peraturan Sewa Gudang :</strong></p><ol class="aturan">';
            // Daftar peraturan TIDAK pernah dipotong di tengah: satu bagian
            // berpindah seluruhnya ke halaman berikutnya kalau sisa halaman
            // tidak cukup (lihat page-break-inside pada ol.aturan). Dulu tiap
            // poin ditawarkan sebagai titik potong; hasilnya judul bagian bisa
            // tertinggal di halaman sebelumnya, terpisah dari sebagian isinya.
            $deposit = (float) ($d['deposit_amount'] ?? ($amt['deposit'] ?? 0));
            $persen  = (float) ($det['tahap']['deposit_persen'] ?? 0);
            foreach ($tpl['terms'] as $t) {
                $t = (string) $t;
                // Sewa tanpa deposit tidak menagih "deposit senilai Rp 0".
                if ($deposit <= 0 && str_contains($t, '{deposit}')) continue;
                // Depositnya diketik sebagai nominal, bukan persen dari total.
                if ($persen <= 0) $t = str_replace('{deposit_persen} dari total sewa selama {lama}, ', '', $t);
                $t = skp_fill($t, [
                    'deposit' => $rp($deposit), 'deposit_persen' => $persen > 0 ? angka($persen) . '%' : '',
                    'lama' => (string) ($tahap['lama'] ?? ''),
                ]);
                // **teks** dicetak tebal.
                $o .= '<li>' . preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $h($t)) . '</li>';
            }
            $o .= '</ol></div>';
        }

        // Sisa catatan kaki (mis. nomor rekening) — tebal, seperti di kertas.
        foreach (array_slice($notes, 1) as $n) {
            $o .= '<p class="bayar">' . $h($n) . '</p>';
        }
        return $o;
    }

    // ── Form Utilities (media) ───────────────────────────────────────────────
    {
        $rp = fn($v) => is_numeric($v) ? 'Rp. ' . number_format((float) $v, 0, ',', '.') : (string) $v;
        $o .= '<div class="bagian"><div class="sec">Data Permohonan</div><table class="kv tebal">';
        $tglDoc = (string) ($d['doc_date'] ?? date('Y-m-d'));
        foreach ([
            'Hari / Tanggal Permohonan' => skp_hari($tglDoc) . ', ' . skp_tgl($tglDoc),
            'Nama Perusahaan / Tenant' => $d['company_name'] ?? '-',
            'Nama Penanggung Jawab'    => $d['cp_name'] ?? '-',
            'No. KTP Penanggung Jawab' => $d['ktp_pj'] ?? '-',
            'No. NPWP'                 => $d['npwp'] ?? '-',
            'No. Telepon / Handphone'  => $d['phone'] ?? '-',
            // Penggal yang berulang dilebur: Jenis Media dan Lokasi di Master
            // Media bisa saling memuat, dan rangkaian lugasnya mencetak
            // "Atrium - GF - Atrium - GF". Berlaku juga untuk dokumen lama,
            // karena peleburannya terjadi saat dicetak.
            'Lokasi Kegiatan'          => clara_gabung_lokasi($det['lokasi_kegiatan'] ?? ''),
            'Tanggal Pemakaian'        => $det['tanggal_pemakaian'] ?? '-',
            // Baris ini hanya ada bila memang diisi: surat lama tidak boleh
            // mendadak memuat baris kosong hanya karena kemampuan ini ada.
        ] + (trim((string) ($det['nama_event'] ?? '')) !== ''
                ? ['Nama Event' => (string) $det['nama_event']] : []) as $l => $v) {
            $o .= '<tr><td class="l">' . $h($l) . '</td><td class="c">:</td><td class="v">' . $h($v ?: '-') . '</td></tr>';
        }
        $o .= '</table></div>';

        // Daftar centang. Kolom biaya bisa disembunyikan per kelompok: ada
        // penyewa yang cukup diberi tahu fasilitas APA yang dipakai, sedangkan
        // tarif tiap fasilitas bukan urusannya — tarifnya tetap tersimpan di
        // dokumen, hanya tidak dicetak.
        $sembunyi = (array) ($det['sembunyi_harga'] ?? []);
        //
        // SATU ITEM, BEBERAPA TITIK. Satu media promo bisa terpasang di lebih
        // dari satu tempat dengan harga yang berbeda — mis. TVC di dua titik.
        // Di formulir itu beberapa baris berurutan yang namanya sama; di sini
        // baris-baris itu dilebur jadi SATU item dengan titiknya menjorok di
        // bawahnya, lalu ditutup jumlahnya. Kalau namanya diulang begitu saja,
        // yang terbaca penyewa adalah tiga item berbeda yang kebetulan senama,
        // dan tidak ada yang menunjukkan ketiganya ditagih sebagai satu.
        //
        // Item yang titiknya cuma satu dicetak persis seperti dulu — dokumen
        // lama tidak boleh berubah bentuk hanya karena kemampuan ini ada.
        $grup = function (string $judul, array $items, bool $withLokasi, bool $tanpaHarga) use ($h, $rp): string {
            if (!$items) return '';
            // ■/□ (bukan ☑/☐) — font PDF DejaVu tidak punya glyph ballot-box.
            $tandaOn  = '<span style="color:#0D9488">■</span>';
            $tandaOff = '<span style="color:#9ca3af">□</span>';
            // Kolom uang dipecah TIGA sel: "Rp.", angkanya, lalu satuannya.
            // Sebelumnya ketiganya satu untai teks yang dirata-kanan, sehingga
            // letak "Rp." ikut bergeser mengikuti panjang angkanya — berderet ke
            // bawah tidak ada satu pun yang lurus. Dipecah begini, "Rp." berdiri
            // di satu garis, angkanya rata kanan di garis yang sama, dan
            // satuannya tetap menempel di ujung kanan kolom.
            $nf = fn($v) => number_format((float) $v, 0, ',', '.');
            $nilai = function ($b, string $sat) use ($h, $nf): string {
                if (!is_numeric($b) || (float) $b <= 0) {
                    // Nilai bukan angka (mis. tulisan "termasuk paket") dicetak
                    // apa adanya; yang benar-benar kosong jadi "—" di tengah.
                    $isi = (!is_numeric($b) && trim((string) $b) !== '')
                        ? $h((string) $b) : '<span class="muted">&mdash;</span>';
                    return '<td class="nilai kosong" colspan="2">' . $isi . '</td>';
                }
                return '<td class="nilai">Rp. ' . $h($nf($b)) . '</td>'
                     . '<td class="sat">' . ($sat !== '' ? $h($sat) : '') . '</td>';
            };
            // Penanda (■ / □ / &ndash;) jadi KOLOM tersendiri. Dulu ia ikut di
            // dalam sel nama, dan baris titik dijorokkan lewat padding — hasilnya
            // nama titik tidak pernah segaris dengan nama itemnya, karena yang
            // menentukan letaknya bukan kolom melainkan lebar glyph penanda.
            // Dipisah begini, seluruh nama mulai di satu garis apa pun penandanya.
            $kolomNm = $tanpaHarga ? ' colspan="3" style="width:auto"' : '';

            // Baris berurutan yang namanya sama → satu blok.
            $blok = [];
            foreach ($items as $it) {
                $nama = trim((string) ($it['nama'] ?? ''));
                if ($nama === '') continue;
                $n = count($blok);
                if ($n > 0 && strcasecmp((string) $blok[$n - 1]['nama'], $nama) === 0) $blok[$n - 1]['baris'][] = $it;
                else $blok[] = ['nama' => $nama, 'baris' => [$it]];
            }
            if (!$blok) return '';

            // Judul bagian & isinya satu blok utuh — tidak pernah terpisah halaman.
            $x = '<div class="bagian"><div class="sec">' . $h($judul) . '</div><table class="pay fu">';
            foreach ($blok as $bl) {
                // Titik yang tidak terpakai sama sekali tidak ikut tercetak: ia
                // hanya sisa tombol "+ titik" yang batal diisi.
                $pakai = [];
                foreach ($bl['baris'] as $it) {
                    if (empty($it['checked'])
                        && trim((string) ($it['lokasi'] ?? '')) === ''
                        && trim((string) ($it['ket'] ?? '')) === ''
                        && (float) ($it['biaya'] ?? 0) <= 0) continue;
                    $pakai[] = $it;
                }

                // ── Satu titik: bentuk lama, apa adanya ──────────────────────
                if (count($pakai) <= 1) {
                    $it  = $pakai[0] ?? $bl['baris'][0];
                    // Baris "Lainnya" dicetak beserta isian bebasnya, selain lokasinya.
                    $ket = trim((string) ($it['ket'] ?? '')) !== ''
                        ? ' <span class="muted">— ' . $h($it['ket']) . '</span>' : '';
                    if ($withLokasi && trim((string) ($it['lokasi'] ?? '')) !== '') {
                        $ket .= ' <span class="muted">— Lokasi: ' . $h($it['lokasi']) . '</span>';
                    }
                    $x .= '<tr><td class="tnd">' . (!empty($it['checked']) ? $tandaOn : $tandaOff) . '</td>'
                        . '<td class="nm"' . $kolomNm . '>' . $h($bl['nama']) . $ket . '</td>'
                        . ($tanpaHarga ? '' : $nilai($it['biaya'] ?? '', trim((string) ($it['satuan'] ?? ''))))
                        . '</tr>';
                    continue;
                }

                // ── Beberapa titik yang TIDAK dibedakan apa pun ──────────────
                // Lokasi kosong, keterangan kosong, nominal & satuannya sama:
                // memecahnya jadi "Titik ke-1 … ke-5" hanya mencetak lima baris
                // yang bunyinya persis sama. Yang ingin dibaca penyewa cuma dua
                // hal — berapa titik, dan berapa harganya per titik per hari.
                $seragam = true; $wakil = null;
                foreach ($pakai as $it) {
                    if (trim((string) ($it['lokasi'] ?? '')) !== ''
                        || trim((string) ($it['ket'] ?? '')) !== '') { $seragam = false; break; }
                    if ($wakil === null) { $wakil = $it; continue; }
                    if (abs((float) ($wakil['biaya'] ?? 0) - (float) ($it['biaya'] ?? 0)) > 0.009
                        || trim((string) ($wakil['satuan'] ?? '')) !== trim((string) ($it['satuan'] ?? ''))) {
                        $seragam = false; break;
                    }
                }
                if ($seragam && $wakil !== null) {
                    $adaCek = false;
                    foreach ($bl['baris'] as $it) { if (!empty($it['checked'])) { $adaCek = true; break; } }
                    $x .= '<tr><td class="tnd">' . ($adaCek ? $tandaOn : $tandaOff) . '</td>'
                        . '<td class="nm"' . $kolomNm . '>' . $h($bl['nama'])
                        . ' <span class="muted">(' . count($pakai) . ' titik)</span></td>'
                        . ($tanpaHarga ? '' : $nilai($wakil['biaya'] ?? '', trim((string) ($wakil['satuan'] ?? ''))))
                        . '</tr>';
                    continue;
                }

                // ── Beberapa titik yang berbeda lokasi: kepala item, lalu satu baris per titik ───
                $adaCek = false;
                foreach ($bl['baris'] as $it) { if (!empty($it['checked'])) { $adaCek = true; break; } }
                $x .= '<tr><td class="tnd">' . ($adaCek ? $tandaOn : $tandaOff) . '</td>'
                    . '<td class="nm"' . $kolomNm . '>' . $h($bl['nama'])
                    . ' <span class="muted">(' . count($pakai) . ' titik)</span></td>'
                    . ($tanpaHarga ? '' : '<td class="nilai kosong" colspan="2"></td>')
                    . '</tr>';

                // Tidak ada baris "Jumlah" per item: nilai yang ditagih sudah
                // berdiri sendiri di Rincian Biaya, dan menjumlahkan tarif yang
                // satuannya bisa berbeda-beda ("/Titik/Hari" dengan "/Paket")
                // hanya menambah satu angka lagi yang tidak berarti apa pun.
                foreach ($pakai as $no => $it) {
                    // Lokasi kosong tetap dapat namanya sendiri — tanpa itu dua
                    // baris tak berlokasi tercetak sebagai dua garis yang sama.
                    $lbl = trim((string) ($it['lokasi'] ?? ''));
                    $lbl = $h($lbl !== '' ? $lbl : 'Titik ke-' . ($no + 1));
                    if (trim((string) ($it['ket'] ?? '')) !== '') $lbl = $h($it['ket']) . ' &mdash; ' . $lbl;
                    $x .= '<tr><td class="tnd">&ndash;</td>'
                        . '<td class="nm"' . $kolomNm . '>' . $lbl . '</td>'
                        . ($tanpaHarga ? '' : $nilai($it['biaya'] ?? '', trim((string) ($it['satuan'] ?? ''))))
                        . '</tr>';
                }
            }
            return $x . '</table></div>';
        };
        $o .= $grup('Utilities', $det['utilities'] ?? [], false, !empty($sembunyi['utilities']));
        $o .= $grup('Media Promo', $det['media_promo'] ?? [], true, !empty($sembunyi['media_promo']));
        $o .= $grup('Parkir Kendaraan (Test Drive)', $det['parkir'] ?? [], false, !empty($sembunyi['parkir']));
        if (trim((string) ($det['plat_nomor'] ?? '')) !== '') {
            $o .= '<p style="margin:4px 0;font-size:11px">Plat Nomor Kendaraan (STNK dilampirkan): <strong>' . $h($det['plat_nomor']) . '</strong></p>';
        }

        // Rincian biaya sebagai TABEL — satu baris satu angka, jumlahnya bisa
        // ditelusuri dari atas ke bawah. Sebelumnya berupa kalimat
        // "100.000.000 + 11.000.000 = Rp. 111.000.000,-" lalu baris "Total Yang
        // Harus Dibayarkan" yang mengulang angka yang sama ditambah jaminan —
        // dua angka besar berdampingan yang artinya sulit dibedakan.
        //
        // Angkanya sama persis dengan sebelumnya; hanya susunannya yang berubah.
        $nf    = fn($v) => number_format((float) $v, 0, ',', '.');
        $tot   = (float) ($amt['total'] ?? 0);
        $ppn   = (float) ($det['ppn'] ?? 0) > 0 ? (float) $det['ppn'] : (float) ($amt['ppn'] ?? 0);
        $grand = (float) ($det['grand'] ?? 0) > 0 ? (float) $det['grand'] : $tot + $ppn;
        $dep   = (float) ($amt['deposit'] ?? 0);
        $depOk = !empty($amt['deposit_paid']);
        // Jaminan yang SUDAH disetor tetap tercetak sebagai keterangan, tapi
        // tidak ditagih ulang — sama seperti di SKP.
        $bayar = $grand + ($dep > 0 && !$depOk ? $dep : 0.0);
        // Baris tarif kontrak ("Biaya / Hari") sengaja TIDAK dicetak di sini.
        // Formulir Utilities menagih per item — tiap barisnya sudah menyebut
        // harga satuan, jumlah titik, dan jumlah harinya sendiri. Tarif kontrak
        // berdiri di luar penjumlahan itu, jadi yang membaca melihat satu angka
        // yang tidak ikut ke mana-mana dan mengira ada biaya tambahan.
        // Formulir kertasnya pun tidak memuat baris ini.
        // "Rp." dipisah dari angkanya, sama seperti daftar centang di atas:
        // dirata-kanan sebagai satu untai, letak "Rp." ikut bergeser mengikuti
        // panjang angka — "Rp. 247.500" tidak pernah lurus dengan
        // "Rp. 2.250.000" di barisnya sendiri. Angkanya tetap mentok kanan
        // karena sel angka menelan kolom satuan yang di sini memang kosong.
        $brs = fn(string $l, float $v, string $gaya = '') => '<tr><td class="lbl"' . $gaya . '>' . $l
            . '</td><td class="nilai" colspan="2"' . $gaya . '>Rp. ' . $nf($v) . '</td></tr>';
        $o .= '<div style="page-break-inside:avoid">'
            . '<div class="sec">Rincian Biaya</div><table class="pay fu">';
        // ── Baris hitungan per item ──────────────────────────────────────
        // Formulir kertasnya menulis asal angkanya: "Total biaya t-banner
        // Rp 135.000 x 5 titik x 7 hari = Rp 4.725.000". Dua sumber dipakai,
        // berurutan:
        //
        //   1. Kolom Hitungan yang DIISI di formulir (harga/titik/hari) — ini
        //      yang berlaku kalau ada, karena hanya pengisinya yang tahu bila
        //      satu item dipakai lebih pendek dari masa sewanya (test drive 5
        //      hari di dalam sewa 7 hari).
        //   2. Kalau kosong, DITURUNKAN dari yang memang sudah tersimpan: satu
        //      item yang dipasang di beberapa titik tersimpan sebagai beberapa
        //      baris, dan tiap baris bersatuan "/Titik/Hari" dengan nominal yang
        //      sama. Satuan itu tidak bermakna ganda — nominalnya harga per
        //      titik per hari — jadi jumlah titiknya = jumlah barisnya dan
        //      jumlah harinya = masa sewa dokumen. Dokumen lama pun langsung
        //      punya rinciannya tanpa diketik ulang.
        //
        // Satuan selain itu (mis. "/5 Titik/Hari" yang nominalnya sudah total)
        // sengaja TIDAK ditebak: menebak di sini berarti mencetak harga satuan
        // karangan di surat yang dipegang client.
        $hariDok = (int) ($d['days'] ?? 0);
        foreach ([
            'utilities'   => $det['utilities']   ?? [],
            'media_promo' => $det['media_promo'] ?? [],
            'parkir'      => $det['parkir']      ?? [],
        ] as $gKey => $gItems) {
            if (!empty($sembunyi[$gKey])) continue;   // harga kelompok ini memang tidak dicetak
            // Baris dikelompokkan menurut nama item, sama seperti daftar centang
            // di atas menggabungkan beberapa titik jadi satu item.
            $kelompok = [];
            foreach ((array) $gItems as $it) {
                // Aturannya sama dengan daftar centang di atas: yang dicetak
                // adalah baris yang punya harga, tercentang atau tidak.
                if (empty($it['checked']) && (float) ($it['biaya'] ?? 0) <= 0) continue;
                $nm = trim((string) ($it['ket'] ?? '')) !== ''
                    ? (string) $it['ket'] : (string) ($it['nama'] ?? '');
                $kelompok[mb_strtolower($nm)][] = $it;
            }
            foreach ($kelompok as $barisItem) {
                $awal    = $barisItem[0];
                $itTarif = (float) ($awal['tarif'] ?? 0);
                $itTitik = (int) ($awal['titik'] ?? 0);
                $itHari  = (int) ($awal['hari'] ?? 0);

                if ($itTarif <= 0 || $itTitik <= 0 || $itHari <= 0) {
                    // Diturunkan — hanya bila SELURUH barisnya bersatuan
                    // "/Titik/Hari" dengan nominal yang sama persis.
                    $satuan1 = null; $sah = $hariDok > 0;
                    foreach ($barisItem as $r) {
                        $sat = strtolower(preg_replace('/\s+/', '', (string) ($r['satuan'] ?? '')));
                        $nil = (float) ($r['biaya'] ?? 0);
                        if ($sat !== '/titik/hari' || $nil <= 0) { $sah = false; break; }
                        if ($satuan1 === null) $satuan1 = $nil;
                        elseif (abs($satuan1 - $nil) > 0.009) { $sah = false; break; }
                    }
                    if (!$sah) continue;
                    $itTarif = (float) $satuan1;
                    $itTitik = count($barisItem);
                    $itHari  = $hariDok;
                }

                $itNama = trim((string) ($awal['ket'] ?? '')) !== ''
                    ? (string) $awal['ket'] : (string) ($awal['nama'] ?? '');
                // "Mobil" sendirian tidak menyebut jasanya. Formulir kertas
                // menulis "test drive", jadi kelompok parkir diberi awalan itu.
                if ($gKey === 'parkir') $itNama = 'Test Drive ' . $itNama;
                $itLok = trim((string) ($awal['lokasi'] ?? ''));
                // Nominalnya SELALU hasil hitungan yang tercetak di sebelahnya,
                // supaya baris itu tidak pernah memuat matematika yang tidak cocok.
                $o .= $brs(
                    'Total biaya ' . $h($itNama)
                    . ($itLok !== '' ? ' <span class="muted">(' . $h($itLok) . ')</span>' : '')
                    . '<br><span class="muted" style="font-size:9.5px">Rp. ' . $nf($itTarif)
                    . ' &times; ' . $itTitik . ' titik &times; ' . $itHari . ' hari</span>',
                    $itTarif * $itTitik * $itHari
                );
            }
        }
        $o .= $brs('Total Biaya Sewa', $tot);
        if ($ppn > 0) $o .= $brs('PPN 12%', $ppn);
        if ($dep > 0) {
            $o .= $brs('Jaminan Area (Security Deposit)' . ($depOk ? ' <span class="muted">(Sudah Dibayarkan)</span>' : ''),
                       $dep, $depOk ? ' style="color:#166534"' : '');
        }
        $o .= '<tr class="grand"><td class="lbl">Grand Total</td>'
            . '<td class="nilai" colspan="2">Rp. ' . $nf($bayar) . '</td></tr>'
            . '</table>';
        if (trim((string) ($det['terbilang'] ?? '')) !== '') {
            $o .= '<p style="font-size:10.5px;line-height:1.6;margin:5px 0 7px;font-style:italic;font-weight:bold">(terbilang : ' . $h($det['terbilang']) . ')</p>';
        }
        // Catatan kaki: butir pertama (*PPN) kecil, tebal, miring — keterangan
        // dasar hukum, bukan bagian dari angka. Sisanya — nomor rekening
        // pembayaran — tebal seukuran badan surat, mengikuti formulir aslinya.
        foreach (($tpl['notes'] ?? []) as $i => $n) {
            // Butir pertama adalah dasar hukum PPN. Dokumen tanpa PPN tidak
            // boleh ikut mencetaknya: penyewa membaca catatan itu sebagai
            // pemberitahuan bahwa angkanya masih akan ditambah 12%.
            if ($i === 0 && $ppn <= 0) continue;
            $o .= $i === 0
                ? '<p style="font-size:9px;line-height:1.5;margin:0 0 8px;font-style:italic;font-weight:bold">' . $h($n) . '</p>'
                // Baris rekening diberi jarak atas supaya blok uang tidak menempel
                // ke catatan kaki PPN di atasnya — sama lapangnya dengan SKP.
                : '<p style="font-size:10.5px;line-height:1.6;margin:8px 0 6px;font-weight:bold">' . $h($n) . '</p>';
        }
        $o .= '</div>';

        // Blok "CATATAN" sengaja tidak dicetak di sini — di formulir aslinya
        // letaknya di bawah tanda tangan (lihat skp_print_body.php).
    }

    return $o;
}

// ─── Dokumen berdiri sendiri (Gudang & Media) ────────────────────────────────
// Kedua modul ini tidak lewat Surat Penawaran: dokumennya dibuat langsung,
// datanya (client, unit, periode, nilai) disimpan di dokumen itu sendiri
// (migrasi 046), dan transaksinya terbit otomatis saat manager menyetujui —
// sama seperti SKP Exhibition yang lahir dari penawaran DEAL.

/**
 * Data sewa dokumen berdiri sendiri, dibentuk menyerupai _skp_source() supaya
 * sisa alur (hitungan, snapshot, pembuatan transaksi) tidak perlu tahu bedanya.
 */
function skp_standalone_src(PDO $pdo, int $pid, string $module, ?array $skp): array
{
    $src = [
        'id' => null, 'property_id' => $pid, 'module' => $module,
        'client_id'   => (int) ($skp['client_id'] ?? 0),
        'contact_id'  => (int) ($skp['contact_id'] ?? 0),
        'master_code' => (string) ($skp['master_code'] ?? ''),
        'start_date'  => (string) ($skp['start_date'] ?? ''),
        'end_date'    => (string) ($skp['end_date'] ?? ''),
        'unit_rate'   => (float) ($skp['unit_rate'] ?? 0),
        'final_amount'     => (float) ($skp['total_amount'] ?? 0),
        'total_calculated' => (float) ($skp['total_amount'] ?? 0),
        'deposit_amount'   => (float) ($skp['deposit_amount'] ?? 0),
        'pic_name'    => (string) ($skp['pic_name'] ?? ''),
        'quantity' => 1, 'slots' => 1, 'area_sqm' => 0.0,
        'pricing_type' => $module === 'gudang' ? 'monthly' : 'daily',
        // Pengakuan & Recurring diatur di dokumennya sendiri (migrasi 099) —
        // Gudang & Media tidak lewat Surat Penawaran, jadi tidak ada tempat lain
        // yang bisa menentukannya. Nilainya diteruskan apa adanya ke transaksi
        // yang terbit saat dokumen disetujui.
        'contract_months' => null,
        'billing_method'    => (string) ($skp['billing_method'] ?? ''),
        'cycle_recognition' => (string) ($skp['cycle_recognition'] ?? ''),
        'recurring_flag'    => (int) ($skp['recurring_flag'] ?? 0),
        'recognition_json'  => (string) ($skp['recognition_json'] ?? ''),
        'prorata_kalender'  => (int) ($skp['prorata_kalender'] ?? 0),
        'renewal_status' => null, 'content_note' => null,
        'offer_no' => null, 'doc_type' => skp_doc_type($module),
        'company_name' => '', 'brand_name' => '', 'npwp' => '', 'client_ktp' => '',
        'siup' => '', 'address' => '', 'business_type' => '',
        'cp_name' => '', 'cp_phone' => '',
        'location_name' => '', 'floor' => '', 'unit_area' => 0.0,
    ];

    // Dokumen BARU: Sales/PIC diisi dengan PIC milik yang sedang membuatnya.
    // Dialah yang namanya tercetak di kolom "Dibuat Oleh", jadi membiarkannya
    // kosong hanya menghasilkan surat tanpa nama pembuat — dan dokumen Gudang/
    // Media lama memang banyak yang tersimpan dengan pic_name kosong.
    // Tetap bisa diganti lewat kotak Sales/PIC di formulir.
    if (!$skp && $src['pic_name'] === '' && ($uid = (int) ($_SESSION['user']['id'] ?? 0))) {
        $st = $pdo->prepare("SELECT name FROM master_pic WHERE user_id = ? AND property_id = ? AND status = 'active' LIMIT 1");
        $st->execute([$uid, $pid]);
        $src['pic_name'] = (string) ($st->fetchColumn() ?: '');
    }

    $src = skp_isi_identitas_client($pdo, $src);
    if ($src['master_code'] !== '') {
        if ($module === 'gudang') {
            $st = $pdo->prepare('SELECT name AS location_name, location AS floor, area_sqm, ROUND(monthly_rate * area_sqm) AS monthly_rate FROM master_gudang WHERE code=? AND property_id=? LIMIT 1');
            $st->execute([$src['master_code'], $pid]);
            if ($u = $st->fetch()) {
                $src['location_name'] = $u['location_name'];
                $src['floor']     = $u['floor'];
                $src['unit_area'] = (float) $u['area_sqm'];
                $src['area_sqm']  = (float) $u['area_sqm'];
                if (!$src['unit_rate']) $src['unit_rate'] = (float) $u['monthly_rate'];
            }
        } elseif ($module === 'cl') {
            // SKP Pameran biasanya punya sumber (Penawaran/Transaksi), jadi jalur
            // ini hanya terpakai saat sumbernya hilang dan dokumennya dibaca dari
            // dirinya sendiri — lihat skp_form().
            $st = $pdo->prepare('SELECT location_name, floor, area_sqm, rate FROM master_cl_units WHERE code=? AND property_id=? LIMIT 1');
            $st->execute([$src['master_code'], $pid]);
            if ($u = $st->fetch()) {
                $src['location_name'] = $u['location_name'];
                $src['floor']     = $u['floor'];
                $src['unit_area'] = (float) $u['area_sqm'];
                $src['area_sqm']  = (float) $u['area_sqm'];
                if (!$src['unit_rate']) $src['unit_rate'] = (float) $u['rate'];
            }
        } else {
            // Labelnya dirangkai di PHP, bukan lewat CONCAT_WS: Jenis Media dan
            // Lokasi bisa saling memuat, dan rangkaian lugasnya mencetak
            // "Atrium - GF - Atrium - GF" di Lokasi Kegiatan.
            $st = $pdo->prepare("SELECT media_type, location, point, location AS floor, rate, pricing_type, slots FROM master_media WHERE code=? AND property_id=? LIMIT 1");
            $st->execute([$src['master_code'], $pid]);
            if ($u = $st->fetch()) {
                $src['location_name'] = clara_gabung_lokasi($u['media_type'], $u['location'], $u['point']);
                $src['floor']  = $u['floor'];
                $src['slots']  = (float) ($u['slots'] ?: 1);
                $src['pricing_type'] = $u['pricing_type'] ?: 'daily';
                if (!$src['unit_rate']) $src['unit_rate'] = (float) $u['rate'];
            }
        }
    }
    // Jumlah bulan kontrak (dipakai saat transaksi terbit) — dari rentang tanggal.
    if ($src['start_date'] && $src['end_date']) {
        $a = new DateTimeImmutable($src['start_date']);
        $b = new DateTimeImmutable($src['end_date']);
        $src['contract_months'] = skp_bulan_kontrak($a, $b);
    }
    return $module === 'gudang' ? skp_tahap_sumber($src, $skp) : $src;
}

/**
 * Jumlah bulan kontrak. Masa sewa yang genap per bulan dihitung dari tanggalnya;
 * hari dibagi 30 membuat sewa 5 tahun terbaca 61 bulan.
 */
function skp_bulan_kontrak(DateTimeImmutable $a, DateTimeImmutable $b): int
{
    [$penuh, $sisa] = clara_lama_bulan($a, $b);
    return $penuh > 0 && $sisa === 0 ? $penuh : max(1, (int) round(($a->diff($b)->days + 1) / 30));
}

/**
 * Sumber data untuk dokumen Gudang/Media PERIODE BERIKUTNYA.
 *
 * "Diakui Recurring" selama ini hanya penggolongan untuk laporan — tidak ada
 * satu pun tombol yang benar-benar meneruskan kontraknya, sehingga periode
 * berikutnya diketik ulang dari nol setiap kali, lengkap dengan risiko salah
 * ketik client, unit, dan tarif.
 *
 * Fungsi ini menyalin isi dokumen yang sudah berjalan dan memajukan tanggalnya
 * satu periode penuh: hari pertama sesudah periode lama berakhir, selama jumlah
 * bulan yang sama (Gudang) atau jumlah hari yang sama (Media). Yang TIDAK ikut
 * disalin: nominal pengakuan per bulan — bulannya memang sudah berbeda — dan
 * seluruh isian dokumen (nomor, tanda tangan, lampiran), karena ini dokumen
 * baru yang masih harus diperiksa dan disetujui seperti biasa.
 */
/**
 * Isi nama perusahaan, alamat, NPWP, dan kontak dari Master Client.
 *
 * Dipisah supaya pratinjau surat memakai sumber yang SAMA dengan penyimpanan.
 * Sebelumnya pratinjau tidak pernah membaca client yang sedang dipilih di
 * formulir, sehingga "Nama Perusahaan/Pribadi" dan "Alamat" di contoh Surat
 * Konfirmasi Sewa Gudang selalu tercetak "-" meski datanya sudah lengkap di
 * Master Client.
 */
function skp_isi_identitas_client(PDO $pdo, array $src): array
{
    if (!empty($src['client_id'])) {
        $st = $pdo->prepare('SELECT company_name, brand_name, npwp, ktp AS client_ktp, siup, address, business_type
                               FROM master_clients WHERE id = ? LIMIT 1');
        $st->execute([(int) $src['client_id']]);
        if ($c = $st->fetch(PDO::FETCH_ASSOC)) {
            // Isian yang sudah ada di formulir tidak ditimpa nilai kosong dari
            // master — yang diketik orang selalu menang atas kolom yang kosong.
            foreach ($c as $k => $v) {
                if ((string) $v !== '' || (string) ($src[$k] ?? '') === '') $src[$k] = $v;
            }
        }
    }
    if (!empty($src['contact_id'])) {
        $st = $pdo->prepare('SELECT name, phone FROM master_client_contacts WHERE id = ? LIMIT 1');
        $st->execute([(int) $src['contact_id']]);
        if ($k = $st->fetch(PDO::FETCH_ASSOC)) {
            if ((string) $k['name']  !== '') $src['cp_name']  = $k['name'];
            if ((string) $k['phone'] !== '') $src['cp_phone'] = $k['phone'];
        }
    }
    return $src;
}

/**
 * Isian identitas dari dokumen yang DIPERPANJANG.
 *
 * Nama Toko, Lokasi Tenant, dan Jenis Usaha diketik tangan dan tidak ada di
 * master mana pun — pada perpanjangan, mengetiknya ulang berarti mengetik
 * ulang data yang sudah dimiliki sistem, dan satu huruf beda membuat dua
 * dokumen untuk penyewa yang sama terlihat seperti dua penyewa berbeda.
 *
 * Hanya kolom identitas yang dibawa. Tabel harga, keterangan periode, dan
 * daftar centang TIDAK ikut — semuanya bergantung pada tanggal dan nilai yang
 * baru.
 */
/**
 * Isi kolom yang masih KOSONG dengan nilai bawaan yang bisa diturunkan dari
 * data yang sudah ada (master unit, transaksi, atau hitungan sederhana).
 *
 * Dokumen yang disimpan sebagai draft ikut menyimpan kolom kosongnya. Begitu
 * tersimpan, kolom itu tidak pernah diisi ulang walau datanya sebenarnya
 * tersedia — Surat Konfirmasi Sewa Gudang karena itu bisa tercetak dengan
 * Lokasi Gudang, kolom Lokasi, dan Total Harga Sewa yang kosong, padahal unit
 * dan nilainya jelas. Selama dokumennya masih bisa diedit, kekosongan itu
 * diisikan lagi di sini.
 *
 * Yang sudah berisi TIDAK PERNAH ditimpa — apa pun yang diketik orang menang.
 */
/**
 * Unit/outlet tenant di mal — untuk kolom "Lokasi (Unit/Outlet)" di Surat
 * Konfirmasi Sewa Gudang.
 *
 * Dokumen gudang tidak menyimpannya: transaksinya tentang gudang, bukan
 * outletnya. Tapi CLARA sebenarnya tahu — client yang sama punya transaksi
 * Exhibition di unit outletnya. Diambil dari kontrak non-gudang terakhir
 * milik client tersebut, bukan diketik ulang.
 */
function skp_outlet_tenant(PDO $pdo, int $pid, int $clientId): string
{
    if ($clientId <= 0) return '';
    try {
        $st = $pdo->prepare("SELECT COALESCE(u.location_name, t.master_code) unit
                               FROM transactions t
                               LEFT JOIN master_cl_units u
                                      ON u.property_id = t.property_id AND u.code = t.master_code
                              WHERE t.deleted_at IS NULL AND t.property_id = ? AND t.client_id = ?
                                AND t.module <> 'gudang' AND COALESCE(t.master_code,'') <> ''
                              ORDER BY t.start_date DESC, t.id DESC LIMIT 1");
        $st->execute([$pid, $clientId]);
        return trim((string) ($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

function skp_detail_lengkapi(string $docType, array $detail, array $bawaan): array
{
    if ($docType !== 'sks') return $detail;
    $kosong = static fn($v) => $v === null || $v === '' || $v === '0' || (is_numeric($v) && (float) $v == 0.0);

    foreach (['nama_toko', 'lokasi_tenant', 'jenis_usaha', 'lokasi_gudang'] as $k) {
        if ($kosong($detail[$k] ?? '') && !$kosong($bawaan[$k] ?? '')) $detail[$k] = $bawaan[$k];
    }
    if (empty($detail['rows']) || !is_array($detail['rows'])) return $detail;

    $b0 = $bawaan['rows'][0] ?? [];
    foreach ($detail['rows'] as $i => $r) {
        if (!is_array($r)) continue;
        // Hanya baris pertama yang punya pembanding; baris tambahan diisi sendiri.
        if ($i === 0) {
            foreach (['lokasi', 'luas', 'total'] as $k) {
                if ($kosong($r[$k] ?? '') && !$kosong($b0[$k] ?? '')) $detail['rows'][$i][$k] = $b0[$k];
            }
        }
        // Harga bertahap mengisi rinciannya sendiri. Harga per m² yang kosong di
        // sana berarti harga paket, jadi tidak diturunkan dari luasnya.
        if (skp_tahap_aktif($detail)) continue;
        $hb = (float) ($detail['rows'][$i]['harga_bulan'] ?? 0);
        $ls = (float) ($detail['rows'][$i]['luas'] ?? 0);
        // Harga per m² per bulan tidak perlu diketik: ia hasil bagi harga per
        // bulan dengan luasnya.
        if ($kosong($detail['rows'][$i]['harga_m2'] ?? '') && $hb > 0 && $ls > 0) {
            $detail['rows'][$i]['harga_m2'] = round($hb / $ls);
        }
        // Total masih kosong sementara harga per bulannya ada → pakai itu.
        if ($kosong($detail['rows'][$i]['total'] ?? '') && $hb > 0) {
            $detail['rows'][$i]['total'] = $hb;
        }
    }
    return $detail;
}

function skp_detail_lanjut(PDO $pdo, int $pid, string $module, int $dariId): array
{
    $st = $pdo->prepare('SELECT detail_json FROM skp_documents
                          WHERE id = ? AND property_id = ? AND module = ? AND deleted_at IS NULL');
    $st->execute([$dariId, $pid, $module]);
    $lama = json_decode((string) ($st->fetchColumn() ?: ''), true);
    if (!is_array($lama)) return [];
    $bawa = ['nama_toko', 'lokasi_tenant', 'jenis_usaha', 'lokasi_gudang'];
    $out = [];
    foreach ($bawa as $k) {
        if (isset($lama[$k]) && is_scalar($lama[$k]) && (string) $lama[$k] !== '') $out[$k] = (string) $lama[$k];
    }
    return $out;
}

function skp_lanjut_periode(PDO $pdo, int $pid, string $module, int $dariId): ?array
{
    $st = $pdo->prepare("SELECT * FROM skp_documents
                          WHERE id = ? AND property_id = ? AND module = ?
                            AND status IN ('approved', 'signed') AND deleted_at IS NULL");
    $st->execute([$dariId, $pid, $module]);
    $asal = $st->fetch(PDO::FETCH_ASSOC);
    if (!$asal) return null;

    $mulaiLama = (string) ($asal['start_date'] ?? '');
    $akhirLama = (string) ($asal['end_date'] ?? '');
    if ($mulaiLama === '' || $akhirLama === '' || $akhirLama < $mulaiLama) return null;

    try {
        $a = new DateTimeImmutable($mulaiLama);
        $b = new DateTimeImmutable($akhirLama);
        $mulaiBaru = $b->modify('+1 day');
        if ($module === 'gudang') {
            // Kontrak bulanan dilanjutkan per BULAN, bukan per jumlah hari —
            // 3 bulan Des–Feb berlanjut ke Mar–Mei, bukan Mar + 89 hari.
            $bulan = skp_bulan_kontrak($a, $b);
            $akhirBaru = $mulaiBaru->modify('+' . $bulan . ' months')->modify('-1 day');
            // Harga bertahap: periode berikutnya memakai harga tahap terakhir,
            // bukan harga diskon di tahun pertamanya.
            if ($h = skp_tahap_hitung(json_decode((string) ($asal['detail_json'] ?? ''), true), $mulaiLama, $akhirLama)) {
                $asal['unit_rate']    = (float) ($h['tahap'][count($h['tahap']) - 1]['sebulan'] ?? 0);
                $asal['total_amount'] = $asal['unit_rate'] * $bulan;
            }
        } else {
            $akhirBaru = $mulaiBaru->modify('+' . $a->diff($b)->days . ' days');
        }
    } catch (Throwable $e) {
        return null;
    }

    return skp_standalone_src($pdo, $pid, $module, [
        'client_id'   => $asal['client_id'],
        'contact_id'  => $asal['contact_id'],
        'master_code' => $asal['master_code'],
        'start_date'  => $mulaiBaru->format('Y-m-d'),
        'end_date'    => $akhirBaru->format('Y-m-d'),
        'unit_rate'   => $asal['unit_rate'],
        'total_amount'=> $asal['total_amount'],
        'deposit_amount' => $asal['deposit_amount'],
        'pic_name'    => $asal['pic_name'],
        'billing_method'    => $asal['billing_method'],
        'cycle_recognition' => $asal['cycle_recognition'],
        'recurring_flag'    => $asal['recurring_flag'],
        'prorata_kalender'  => $asal['prorata_kalender'] ?? 0,
        'recognition_json'  => null,
    ]);
}

/** Angka desimal gaya Indonesia: 6 → "6", 12.5 → "12,5". */
function skp_num($v): string
{
    // Satu sumber aturan angka rapi untuk seluruh CLARA — lihat angka() di
    // app/helpers.php. Dulu rumus trim-nya disalin di beberapa berkas, dan
    // setiap salinan yang tertinggal mencetak "4,00" lagi.
    return angka($v);
}

/** Kotak isian rupiah: ada label "Rp." di depan & angkanya dirapikan saat diketik. */
function skp_input_rp(string $name, $value, string $dis, bool $wajib = false, bool $ringkas = false, string $kelas = ''): void
{
    $v = (float) $value > 0 ? number_format((float) $value, 0, ',', '.') : '';
    $pad = $ringkas ? '0 6px' : '0 10px';
    $fs  = $ringkas ? '11.5px' : '13px';
    ?>
    <div style="display:flex;align-items:stretch">
        <span style="display:flex;align-items:center;padding:<?= $pad ?>;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:<?= $fs ?>;font-weight:700;color:#475569">Rp.</span>
        <input name="<?= h($name) ?>" class="rp-input <?= h($kelas) ?>" inputmode="numeric" value="<?= h($v) ?>" placeholder="0"
               style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right" <?= $wajib ? 'required' : '' ?> <?= $dis ?>>
    </div>
    <?php
}
/** Blok "Data Sewa" untuk dokumen berdiri sendiri. */
/**
 * Blok harga untuk dokumen Gudang/Media yang berdiri sendiri: tarif & total
 * nilai sewa. Dipisah dari blok Data Sewa supaya semua angka uang berkumpul di
 * bagian bawah formulir, sejajar dengan Security Deposit & Rincian Biaya.
 */
/**
 * Bulan-bulan tempat nilai kontrak ini akan diakui, beserta nominal bawaannya.
 *
 * Mengikuti aturan yang sama persis dengan yang dipakai saat alokasi ditulis
 * (AllocationService::saveAllocations), supaya daftar bulan di formulir tidak
 * pernah berbeda dari bulan yang nanti benar-benar terbentuk:
 *
 *   - diakui sekaligus  → satu bulan saja (awal atau akhir, sesuai siklusnya);
 *   - dibagi rata, harga BULANAN tanpa prorata kalender → per siklus tanggal;
 *   - selebihnya        → per bulan kalender, lewat preview().
 *
 * Mengembalikan [period_key => nominal]. Tanggal yang belum lengkap atau
 * terbalik mengembalikan daftar kosong — formulirnya lalu tidak menampilkan
 * tabel apa pun, bukan menampilkan bulan karangan.
 */
function skp_periode_akui(array $src): array
{
    require_once dirname(__DIR__) . '/AllocationService.php';
    $mulai = trim((string) ($src['start_date'] ?? ''));
    $akhir = trim((string) ($src['end_date'] ?? ''));
    if ($mulai === '' || $akhir === '' || $akhir < $mulai) return [];
    $total = (float) (($src['final_amount'] ?? 0) ?: ($src['total_calculated'] ?? 0));
    if ($total <= 0) return [];

    $sebar = skp_sebar($src);
    $cr = ($src['cycle_recognition'] ?? '') === 'cycle_end' ? 'cycle_end' : 'cycle_start';
    if (!empty($src['catat'])) return skp_tahap_akui($src['catat'], $cr);

    if (!$sebar) {
        return [substr($cr === 'cycle_end' ? $akhir : $mulai, 0, 7) => $total];
    }

    $pt = (string) ($src['pricing_type'] ?? '');
    try {
        if (empty($src['prorata_kalender']) && in_array($pt, ['monthly', 'monthly_area'], true)) {
            $baris = AllocationService::siklusSewa(['cycle_recognition' => $cr] + $src, $total);
        } else {
            $baris = AllocationService::preview(array_merge($src, [
                'final_amount'   => $total,
                'billing_method' => 'spread',
            ]));
        }
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($baris as $b) {
        $pk = (string) ($b['period_key'] ?? '');
        if ($pk === '') continue;
        $out[$pk] = ($out[$pk] ?? 0) + (float) ($b['amount'] ?? 0);
    }
    ksort($out);
    if (!$out) return [];

    // preview() menghitung dari TARIF, bukan dari nilai kontrak — pada kontrak
    // yang nilainya di-override hasilnya bisa jauh berbeda. Yang dipakai dari
    // sana hanya BULAN-nya; nominalnya diskalakan ke nilai kontrak, dan sisa
    // pembulatannya ditaruh di bulan terakhir supaya jumlahnya pas.
    $jumlah = array_sum($out);
    if ($jumlah > 0 && round($jumlah) !== round($total)) {
        $kunci = array_keys($out);
        $akhirnya = array_pop($kunci);
        $sisa = $total;
        foreach ($kunci as $pk) {
            $out[$pk] = round($out[$pk] / $jumlah * $total);
            $sisa -= $out[$pk];
        }
        $out[$akhirnya] = round($sisa);
    }
    return $out;
}

/**
 * Income dokumen ini dibagi rata ke beberapa bulan? Pilihannya sendiri menang;
 * "otomatis" mengikuti lama kontraknya. Dibagi rata berarti Recurring.
 */
function skp_sebar(array $src): bool
{
    $bm = (string) ($src['billing_method'] ?? '');
    return in_array($bm, ['spread', 'anchor_cycle'], true) ? $bm === 'spread' : (int) ($src['contract_months'] ?? 0) > 1;
}

/** "2026-12" → "Desember 2026". */
function skp_nama_periode(string $pk): string
{
    $bln = ['01'=>'Januari','02'=>'Februari','03'=>'Maret','04'=>'April','05'=>'Mei','06'=>'Juni',
            '07'=>'Juli','08'=>'Agustus','09'=>'September','10'=>'Oktober','11'=>'November','12'=>'Desember'];
    return ($bln[substr($pk, 5, 2)] ?? $pk) . ' ' . substr($pk, 0, 4);
}

function skp_blok_harga(string $module, array $src, bool $editable): void
{
    $dis = $editable ? '' : 'disabled';
    ?>
    <h3>Harga Sewa</h3>
    <div class="form-grid">
        <div>
            <label>Tarif <span class="muted" style="font-weight:400">(<?= $module === 'gudang' ? 'per bulan' : 'per hari/titik' ?>)</span></label>
            <?php skp_input_rp('s_unit_rate', $src['unit_rate'], $dis); ?>
        </div>
        <?php /* Media: nilai sewanya diisi di blok "Rincian Biaya" — satu tempat
                 saja, persis seperti formulir kertasnya. */ ?>
        <?php if ($module !== 'media'): ?>
        <div>
            <label>Total Nilai Sewa <span style="color:#dc2626">*</span></label>
            <?php skp_input_rp('s_total_amount', $src['final_amount'], $dis, true); ?>
            <div class="help" id="s-total-info" style="margin-top:3px">Dihitung otomatis dari tarif × periode — boleh diubah manual.</div>
        </div>
        <?php endif; ?>
    </div>

    <?php
    /* ── Pengakuan & Recurring ─────────────────────────────────────────────
       Isinya sama dengan yang di Surat Penawaran, karena hasil akhirnya memang
       sama: kolom billing_method / cycle_recognition / recurring_flag pada
       transaksi yang terbit saat dokumen ini disetujui.

       Tabel nominal per bulan hanya muncul bila nilainya memang jatuh ke lebih
       dari satu bulan. Daftar bulannya mengikuti tanggal & metode yang
       TERSIMPAN — bukan yang sedang diketik — supaya tidak pernah menampilkan
       bulan yang nanti tidak terbentuk. Ganti tanggalnya, simpan, daftarnya
       ikut menyesuaikan. */
    $bmKini = (string) ($src['billing_method'] ?? '');
    $crKini = ($src['cycle_recognition'] ?? '') === 'cycle_end' ? 'cycle_end' : 'cycle_start';
    $periode  = skp_periode_akui($src);
    $tersimpan = json_decode((string) ($src['recognition_json'] ?? ''), true);
    if (!is_array($tersimpan)) $tersimpan = [];
    ?>
    <h3 id="s-pengakuan">Pengakuan &amp; Recurring</h3>
    <div class="form-grid">
        <div>
            <label>Metode Pengakuan</label>
            <select name="s_billing_method" id="s-bm" <?= $dis ?>>
                <option value="" <?= $bmKini === '' ? 'selected' : '' ?>>Otomatis (ikut periode)</option>
                <option value="anchor_cycle" <?= $bmKini === 'anchor_cycle' ? 'selected' : '' ?>>Sekaligus &mdash; diakui utuh di 1 bulan</option>
                <option value="spread" <?= $bmKini === 'spread' ? 'selected' : '' ?>>Dibagi rata tiap bulan</option>
            </select>
            <div class="help">Otomatis: kontrak <b>lebih dari 1 bulan</b> &rarr; dibagi rata. Satu periode &rarr; diakui utuh di bulan mulai.</div>
        </div>
        <div id="s-cr-wrap">
            <label>Pengakuan per Siklus</label>
            <select name="s_cycle_recognition" id="s-cr" <?= $dis ?>>
                <option value="cycle_start" <?= $crKini === 'cycle_start' ? 'selected' : '' ?>>Bulan Awal siklus</option>
                <option value="cycle_end" <?= $crKini === 'cycle_end' ? 'selected' : '' ?>>Bulan Akhir siklus</option>
            </select>
            <div class="help">Nilai tiap siklus diakui di bulan awal atau bulan akhir siklus itu.</div>
        </div>
        <?php if ($module === 'gudang'): ?>
        <div class="wide" id="s-prorata-wrap" style="display:flex;align-items:flex-start;gap:10px;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:11px 14px">
            <input type="checkbox" name="s_prorata_kalender" id="s-prorata" value="1" style="width:18px;height:18px;flex-shrink:0;margin-top:1px" <?= !empty($src['prorata_kalender']) ? 'checked' : '' ?> <?= $dis ?>>
            <label for="s-prorata" style="margin:0;cursor:pointer">
                <span style="font-weight:700;color:#92400e">Prorata ikut bulan kalender</span>
                <span class="help" style="display:block;margin-top:2px;font-weight:400">
                    Centang bila sewanya tidak mulai tanggal 1. Bulan yang tidak penuh dihitung
                    <b>per hari bulan itu</b> (mis. 11&ndash;30 November = 20/30 bulan), sisanya bulan penuh &mdash;
                    cara yang dipakai surat kertas. Tanpa centang, siklusnya mengikuti tanggal mulai (11 &rarr; 10)
                    dan nilainya bisa berbeda ratusan ribu.
                </span>
            </label>
        </div>
        <?php endif; ?>
        <div class="wide" style="display:flex;align-items:flex-start;gap:10px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:11px 14px">
            <input type="checkbox" name="s_recurring_flag" id="s-recurring" value="1" style="width:18px;height:18px;flex-shrink:0;margin-top:1px" <?= !empty($src['recurring_flag']) ? 'checked' : '' ?> <?= $dis ?>>
            <label for="s-recurring" style="margin:0;cursor:pointer">
                <span style="font-weight:700;color:#0369a1">Recurring</span>
                <span class="help" style="display:block;margin-top:2px;font-weight:400">Dihitung sebagai Recurring di Dashboard dan Laporan. Menyala sendiri kalau income-nya dibagi rata tiap bulan.</span>
            </label>
        </div>
    </div>

    <?php if (count($periode) >= 2): $jml = 0.0; ?>
    <h3 style="margin-top:14px">Nominal Diakui per Bulan
        <span style="font-weight:400;font-size:12px;color:var(--muted)">(<?= count($periode) ?> bulan &mdash; boleh berbeda tiap bulan)</span></h3>
    <div style="overflow-x:auto">
    <table class="data" id="s-akui" style="width:100%;max-width:560px">
        <thead><tr><th>Bulan</th><th style="width:190px;text-align:right">Nominal Diakui</th></tr></thead>
        <tbody>
        <?php foreach ($periode as $pk => $bawaan):
            $nilai = array_key_exists($pk, $tersimpan) ? (float) $tersimpan[$pk] : (float) $bawaan;
            $jml += $nilai; ?>
            <tr>
                <td style="font-weight:600"><?= h(skp_nama_periode((string) $pk)) ?></td>
                <td><?php skp_input_rp('s_akui[' . $pk . ']', $nilai, $dis, false, true, 'akui-nilai'); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td style="font-weight:700">Jumlah</td>
            <td style="text-align:right;font-weight:700"><span id="s-akui-jml"><?= h(number_format($jml, 0, ',', '.')) ?></span></td>
        </tr></tfoot>
    </table>
    </div>
    <p class="help" id="s-akui-cek" style="margin-top:5px"></p>
    <?php if ($editable): ?>
    <p style="margin:6px 0 0"><button type="button" class="btn light" id="s-akui-rata">Bagi rata lagi</button></p>
    <?php skp_akui_skrip(); ?>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($editable): ?>
    <?php skp_bm_skrip(); ?>
    <?php endif; ?>
    <?php
}

/**
 * Isi daftar pilihan formulir Gudang & Media: client, kontak, PIC, dan unitnya.
 *
 * Dipakai formulir baru dan formulir lama, supaya daftar yang bisa dipilih di
 * keduanya selalu sama.
 */
function skp_standalone_data(PDO $pdo, int $pid, string $module, array $src): array
{
    $clients = $pdo->query("SELECT id, company_name, brand_name, address, npwp, ktp, siup, business_type FROM master_clients WHERE status='active' ORDER BY company_name")->fetchAll();
    $kontak  = $pdo->query("SELECT id, client_id, name, phone FROM master_client_contacts WHERE status='active' ORDER BY name")->fetchAll();
    $pics    = $pdo->prepare("SELECT name FROM master_pic WHERE property_id=? AND status='active' ORDER BY name");
    $pics->execute([$pid]);
    $pics = $pics->fetchAll(PDO::FETCH_COLUMN);
    if ($module === 'gudang') {
        $units = $pdo->prepare("SELECT code, CONCAT(code, ' — ', name) lbl, name nm, location lantai, area_sqm luas, ROUND(monthly_rate * area_sqm) tarif FROM master_gudang WHERE property_id=? AND status='active' ORDER BY sort_order, code");
    } else {
        $units = $pdo->prepare("SELECT code, CONCAT(code, ' — ', CONCAT_WS(' ', media_type, location)) lbl, media_type, location, point, location lantai, 0 luas, rate tarif FROM master_media WHERE property_id=? AND status='active' ORDER BY sort_order, code");
    }
    $units->execute([$pid]);
    $units = $units->fetchAll();
    // Nama titik media dirangkai di sini (bukan di SQL) supaya penggal yang
    // berulang — "Atrium - GF - Atrium - GF" — dilebur jadi satu.
    foreach ($units as $i => $u) {
        if (!array_key_exists('nm', $u)) {
            $units[$i]['nm'] = clara_gabung_lokasi($u['media_type'] ?? '', $u['location'] ?? '', $u['point'] ?? '');
        }
    }
    // Label yang sudah terpilih (ditampilkan di kotak pencarian).
    $lblClient = '';
    foreach ($clients as $c) if ((int) $c['id'] === (int) $src['client_id']) $lblClient = $c['company_name'] . ($c['brand_name'] ? ' · ' . $c['brand_name'] : '');
    $lblKontak = '';
    foreach ($kontak as $k) if ((int) $k['id'] === (int) $src['contact_id']) $lblKontak = $k['name'] . ($k['phone'] ? ' · ' . $k['phone'] : '');
    $lblUnit = '';
    foreach ($units as $u) if ($u['code'] === $src['master_code']) $lblUnit = $u['lbl'];
    return compact('clients', 'kontak', 'pics', 'units', 'lblClient', 'lblKontak', 'lblUnit');
}

function skp_standalone_form(PDO $pdo, int $pid, string $module, array $src, bool $editable, ?string $picKunci = null): void
{
    $dis = $editable ? '' : 'disabled';
    $bahan = skp_standalone_data($pdo, $pid, $module, $src);
    ['clients' => $clients, 'kontak' => $kontak, 'pics' => $pics, 'units' => $units,
     'lblClient' => $lblClient, 'lblKontak' => $lblKontak, 'lblUnit' => $lblUnit] = $bahan;
    $rp = fn($v) => $v > 0 ? number_format((float) $v, 0, ',', '.') : '';
    ?>
    <h3>Data Sewa <span style="font-weight:400;font-size:12px;color:var(--muted)">(<?= $module === 'gudang' ? 'gudang' : 'media' ?> tidak lewat Surat Penawaran — isi di sini)</span></h3>
    <div class="form-grid">
        <div class="wide">
            <label>Client <span style="color:#dc2626">*</span></label>
            <?php if ($editable): ?>
            <div style="position:relative">
                <input type="text" id="s-client-cari" autocomplete="off" placeholder="Ketik nama perusahaan atau brand…" value="<?= h($lblClient) ?>">
                <input type="hidden" name="s_client_id" id="s-client" value="<?= (int) $src['client_id'] ?: '' ?>">
                <div id="s-client-drop" style="display:none"></div>
            </div>
            <div class="help">Ketik untuk mencari, lalu pilih dari daftar.</div>
            <?php else: ?><input value="<?= h($lblClient) ?>" disabled><?php endif; ?>
        </div>
        <div>
            <label>Kontak / Penanggung Jawab</label>
            <?php if ($editable): ?>
            <div style="position:relative">
                <input type="text" id="s-kontak-cari" autocomplete="off" placeholder="Ketik nama kontak…" value="<?= h($lblKontak) ?>">
                <input type="hidden" name="s_contact_id" id="s-contact" value="<?= (int) $src['contact_id'] ?: '' ?>">
                <div id="s-kontak-drop" style="display:none"></div>
            </div>
            <?php else: ?><input value="<?= h($lblKontak) ?>" disabled><?php endif; ?>
        </div>
        <div>
            <label><?= $module === 'gudang' ? 'Unit Gudang' : 'Titik Media' ?> <span style="color:#dc2626">*</span></label>
            <?php if ($editable): ?>
            <div style="position:relative">
                <input type="text" id="s-unit-cari" autocomplete="off" placeholder="Ketik kode atau nama…" value="<?= h($lblUnit) ?>">
                <input type="hidden" name="s_master_code" id="s-unit" value="<?= h($src['master_code']) ?>">
                <div id="s-unit-drop" style="display:none"></div>
            </div>
            <?php else: ?><input value="<?= h($lblUnit) ?>" disabled><?php endif; ?>
        </div>
        <div>
            <label>Sales / PIC</label>
            <?php /* Akun sales terkunci ke PIC-nya sendiri, sama seperti tampilan baru. */
            if ($picKunci !== null) $src['pic_name'] = $picKunci; ?>
            <select name="s_pic_name" <?= $dis ?>>
                <?php if ($picKunci === null): ?><option value="">— pilih —</option><?php endif; ?>
                <?php foreach ($picKunci !== null ? [$picKunci] : $pics as $pn): ?><option value="<?= h($pn) ?>" <?= $src['pic_name'] === $pn ? 'selected' : '' ?>><?= h($pn) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php /* Tanggal mulai & selesai sengaja bersebelahan supaya periodenya
                 terbaca sekali lihat. */ ?>
        <div><label>Tanggal Mulai <span style="color:#dc2626">*</span></label><input type="date" name="s_start_date" id="s-mulai" value="<?= h($src['start_date']) ?>" required <?= $dis ?>></div>
        <div><label>Tanggal Selesai <span style="color:#dc2626">*</span></label><input type="date" name="s_end_date" id="s-selesai" value="<?= h($src['end_date']) ?>" required <?= $dis ?>></div>
        <?php /* Peringatan tabrakan jadwal. Gudang & Media tidak lewat Surat
                 Penawaran maupun formulir Transaksi — dua tempat yang selama ini
                 memeriksanya — sehingga satu unit bisa terjual dua kali untuk
                 tanggal yang bertabrakan tanpa ada yang tahu sampai seseorang
                 kebetulan membuka Kalender. Endpoint-nya dipakai ulang, bukan
                 ditulis kedua kalinya. */ ?>
        <div class="wide" id="s-overlap" style="display:none;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;font-size:12.5px;color:#92400e"></div>
        <?php /* Masa sewa terbalik: dokumen lama bisa tersimpan begitu sebelum
                 penjaga di penyimpanan ada. Dikatakan terang-terangan di sini
                 supaya yang membukanya tahu apa yang harus dibetulkan — tanpa
                 ini angkanya hanya tampak aneh tanpa sebab. */ ?>
        <?php if (function_exists('_skp_masa_terbalik') && _skp_masa_terbalik((string) $src['start_date'], (string) $src['end_date'])): ?>
        <div class="wide" style="background:#fef2f2;border:1px solid #fca5a5;border-radius:8px;padding:10px 14px;font-size:12.5px;color:#991b1b">
            <b>Masa sewanya terbalik.</b> Tanggal Selesai (<?= h((string) $src['end_date']) ?>)
            mendahului Tanggal Mulai (<?= h((string) $src['start_date']) ?>), sehingga nilai sewa dan
            pembagian bulanannya tidak bisa dihitung. Betulkan tanggalnya lalu simpan ulang.
            <?php if ($dis !== ''): ?>
            Dokumen ini sedang menunggu persetujuan — minta pemeriksa menolaknya dulu agar bisa diperbaiki.
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php /* Tarif & Total Nilai Sewa TIDAK di sini — semua yang menyangkut
                 uang dikumpulkan di bagian bawah formulir (skp_blok_harga). */ ?>
    </div>
    <p class="help" style="margin-top:6px">Transaksi &amp; alokasi bulanannya terbit otomatis saat manager menyetujui dokumen ini.</p>
    <?php if ($editable): ?>
    <?php skp_standalone_skrip($module, $src, $bahan); ?>
    <?php endif;
}

/** Tambah dan hapus baris unit pada SKS Gudang. */
function skp_sks_skrip(): void
{
    ?>
        <script>
        (function () {
            var tb = document.querySelector('#sks-rows tbody'), urut = tb.rows.length;
            document.getElementById('sks-add').addEventListener('click', function () {
                // Terus naik. Memakai jumlah baris bisa mengulang nomor yang masih
                // dipakai setelah ada baris dihapus, dan isinya saling menimpa.
                var i = urut++;
                var tr = tb.rows[0].cloneNode(true);
                tr.querySelectorAll('input, textarea').forEach(function (el) {
                    el.name = el.name.replace(/row\[\d+\]/, 'row[' + i + ']');
                    el.value = '';
                });
                tb.appendChild(tr);
            });
            tb.addEventListener('click', function (e) {
                if (!e.target.classList.contains('sks-del')) return;
                if (tb.rows.length === 1) { e.target.closest('tr').querySelectorAll('input, textarea').forEach(function (el) { el.value = ''; }); return; }
                e.target.closest('tr').remove();
            });
        })();
        </script>
    <?php
}

/** Beberapa titik untuk satu item promo, dan hitungan titik x hari. */
function skp_fu_skrip(): void
{
    ?>
        <script>
        /* Satu item media promo bisa terpasang di beberapa titik — mis. TVC di
           dua lokasi dengan harga berbeda. Tiap titik satu baris: item yang sama,
           lokasi & biaya sendiri. Barisnya sengaja disisipkan tepat di bawah
           titik terakhir milik item itu, karena cetakan menggabungkan baris
           BERURUTAN yang namanya sama jadi satu blok.

           Skrip ini berdiri sendiri: formulir FU dari transaksi tidak memuat
           skrip dokumen mandiri, jadi tombolnya tidak boleh bergantung padanya.
           Total Nilai Sewa tetap dihitung skrip itu lewat pendengar yang
           didelegasikan ke document — yang perlu dilakukan di sini hanya
           membangunkannya sesudah baris berubah. */
        (function () {
            if (window.__fuTitik) return;
            window.__fuTitik = true;
            var urut = 90000;   // indeks baru, jauh dari indeks bawaan 0..n

            document.addEventListener('click', function (e) {
                var b = e.target;
                if (!b || !b.classList) return;
                if (b.classList.contains('fu-tambah-titik'))      { e.preventDefault(); tambah(b); }
                else if (b.classList.contains('fu-hapus-titik'))  { e.preventDefault(); hapus(b); }
            });

            function tambah(tombol) {
                var tr = tombol.closest('tr');
                if (!tr) return;
                var item = tr.getAttribute('data-item'), akhir = tr;
                for (var n = tr.nextElementSibling; n && n.getAttribute('data-item') === item; n = n.nextElementSibling) {
                    akhir = n;
                }
                var baru = tr.cloneNode(true);
                baru.classList.add('fu-titik');
                var ke = ++urut, kotak = baru.querySelectorAll('input');
                for (var i = 0; i < kotak.length; i++) {
                    var el = kotak[i];
                    if (el.name) el.name = el.name.replace(/\[\d+\]/, '[' + ke + ']');
                    // Lokasi & biaya dikosongkan — titik baru memang belum punya
                    // keduanya. Satuan ikut terbawa karena hampir selalu sama.
                    if (/\[(lokasi|biaya)\]$/.test(el.name || '')) el.value = '';
                    // Titik yang baru ditambah = dipakai; kalau tidak, biayanya
                    // tidak akan ikut menambah Total Nilai Sewa.
                    if (el.type === 'checkbox') el.checked = true;
                }
                var t = baru.querySelector('.fu-tambah-titik');
                if (t) {
                    t.classList.remove('fu-tambah-titik');
                    t.classList.add('fu-hapus-titik');
                    t.textContent = 'hapus titik ini';
                }
                baru.style.background = '#f0fdf4';
                akhir.parentNode.insertBefore(baru, akhir.nextSibling);
                var isi = baru.querySelector('input[name$="[lokasi]"]');
                if (isi) isi.focus();
                hitungUlang(baru.querySelector('.fu-cek'));
            }

            function hapus(tombol) {
                var tr = tombol.closest('tr');
                if (!tr) return;
                tr.parentNode.removeChild(tr);
                hitungUlang(document.querySelector('.fu-cek'));
            }

            /* Dibangunkan lewat 'change' pada kotak centang, bukan 'input' pada
               kotak biaya: pendengar biaya ikut MENCENTANG baris yang nilainya
               di atas nol, dan baris orang lain tidak boleh ikut tercentang
               hanya karena ada titik yang ditambah di tempat lain. */
            function hitungUlang(cek) {
                if (cek) cek.dispatchEvent(new Event('change', { bubbles: true }));
            }
        })();
        </script>
    <?php
}

/** Nominal yang diakui per bulan: penjumlahan dan bagi rata. */
function skp_akui_skrip(): void
{
    ?>
    <script>
    (function () {
        var tabel = document.getElementById('s-akui');
        if (!tabel) return;
        var angka = function (el) { return el ? parseInt((el.value || '').replace(/\D/g, ''), 10) || 0 : 0; };
        var fmt   = function (n) { return (n || 0).toLocaleString('id-ID'); };
        var baris = function () { return [].slice.call(tabel.querySelectorAll('.akui-nilai')); };
        var totalKontrak = function () {
            return angka(document.querySelector('input[name="s_total_amount"]'));
        };
        function periksa() {
            var isi = baris(), jml = 0;
            isi.forEach(function (el) { jml += angka(el); });
            document.getElementById('s-akui-jml').textContent = fmt(jml);
            var t = totalKontrak(), cek = document.getElementById('s-akui-cek');
            if (!t) { cek.textContent = ''; return; }
            if (jml === t) {
                cek.innerHTML = '<span style="color:#166534">Cocok dengan Total Nilai Sewa ' + fmt(t) + '.</span>';
            } else {
                cek.innerHTML = '<span style="color:#b45309">Jumlahnya ' + fmt(jml)
                    + ', sedangkan Total Nilai Sewa ' + fmt(t) + ' &mdash; selisih ' + fmt(Math.abs(jml - t))
                    + '. Dokumen belum bisa disubmit sampai keduanya sama.</span>';
            }
        }
        function bagiRata() {
            var isi = baris(), t = totalKontrak();
            if (!isi.length || !t) return;
            var per = Math.floor(t / isi.length);
            isi.forEach(function (el, i) {
                var v = (i === isi.length - 1) ? t - per * (isi.length - 1) : per;
                el.value = fmt(v);
                el.dispatchEvent(new Event('input', { bubbles: true }));
            });
            periksa();
        }
        document.addEventListener('input', function (e) {
            if (!e.target) return;
            if (e.target.classList && e.target.classList.contains('akui-nilai')) periksa();
            if (e.target.name === 's_total_amount') periksa();
        });
        document.getElementById('s-akui-rata').addEventListener('click', bagiRata);
        periksa();
    })();
    </script>
    <?php
}

/** Pengakuan per siklus dan Recurring mengikuti cara pencatatan income. */
function skp_bm_skrip(): void
{
    ?>
    <script>
    /* "Pengakuan per Siklus" hanya berarti pada pembagian rata — di luar itu
       nilainya diakui utuh di bulan mulai, dan kotak ini tidak mengubah apa pun.
       Surat Penawaran menyembunyikannya dengan aturan yang sama persis; kalau di
       sini dibiarkan tampak, orang mengira sudah memilih sesuatu padahal tidak. */
    (function () {
        var bm = document.getElementById('s-bm');
        var wrap = document.getElementById('s-cr-wrap');
        if (!bm || !wrap) return;
        var d1 = document.querySelector('input[name="s_start_date"]');
        var d2 = document.querySelector('input[name="s_end_date"]');
        function bulanKontrak() {
            if (!d1 || !d2 || !d1.value || !d2.value) return 0;
            var a = new Date(d1.value), b = new Date(d2.value);
            if (isNaN(a) || isNaN(b) || b < a) return 0;
            // Sama dengan hitungan server (skp_standalone_src): jumlah hari / 30.
            return Math.max(1, Math.round((Math.round((b - a) / 864e5) + 1) / 30));
        }
        function sebar() { return bm.value === 'spread' || (bm.value === '' && bulanKontrak() > 1); }
        var segarRecurring = function () {};
        function sinkron() {
            wrap.style.display = sebar() ? '' : 'none';
            segarRecurring();
        }
        document.addEventListener('DOMContentLoaded', function () {   // skripnya dimuat di kaki halaman
            segarRecurring = claraRecurring(document.getElementById('s-recurring'), sebar);
        });
        bm.addEventListener('change', sinkron);
        if (d1) d1.addEventListener('change', sinkron);
        if (d2) d2.addEventListener('change', sinkron);
        sinkron();
    })();
    </script>
    <?php
}

/** Pencarian client/kontak/unit, isian otomatis, dan hitungan total Gudang & Media. */
function skp_standalone_skrip(string $module, array $src, array $bahan): void
{
    ['clients' => $clients, 'kontak' => $kontak, 'units' => $units] = $bahan;
    ?>
    <script>
    (function () {
        var CLIENTS = <?= json_encode(array_map(fn($c) => [
            'v' => (int) $c['id'], 'lbl' => $c['company_name'], 'sub' => (string) $c['brand_name'],
            'company' => $c['company_name'], 'address' => (string) $c['address'], 'npwp' => (string) $c['npwp'],
            'ktp' => (string) $c['ktp'], 'siup' => (string) $c['siup'], 'usaha' => (string) $c['business_type'],
            'brand' => (string) $c['brand_name'],
        ], $clients), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var KONTAK = <?= json_encode(array_map(fn($k) => [
            'v' => (int) $k['id'], 'lbl' => $k['name'], 'sub' => (string) $k['phone'], 'client' => (int) $k['client_id'],
        ], $kontak), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var UNITS = <?= json_encode(array_map(fn($u) => [
            'v' => $u['code'], 'lbl' => $u['lbl'], 'sub' => '',
            'nama' => (string) $u['nm'], 'lantai' => (string) $u['lantai'],
            'luas' => (float) $u['luas'], 'tarif' => (int) $u['tarif'],
        ], $units), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        function esc(s) { return String(s == null ? '' : s).replace(/[<>&"]/g, function (c) { return ({ '<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;' })[c]; }); }
        function set(sel, val, hanyaBilaKosong) {
            var el = document.querySelector(sel); if (!el) return;
            if (hanyaBilaKosong && el.value && el.value !== '-') return;
            el.value = val || '';
        }

        /** Dropdown yang bisa dicari — pola sama dengan form Surat Penawaran. */
        function picker(o) {
            var src = document.getElementById(o.cari), hid = document.getElementById(o.nilai), dd = document.getElementById(o.drop);
            if (!src || !hid || !dd) return null;
            document.body.appendChild(dd);
            dd.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line,#e2e8f0);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:260px;overflow-y:auto';
            function pos() {
                if (window.claraPosDrop) { window.claraPosDrop(src, dd, 260);
                    return;
                }
                var r = src.getBoundingClientRect();
                dd.style.top = (r.bottom + 2) + 'px';
                dd.style.left = r.left + 'px';
                dd.style.width = r.width + 'px';
            }
            function isi() { return typeof o.isi === 'function' ? o.isi() : o.isi; }
            function render(q) {
                pos();
                var lq = String(q || '').toLowerCase().trim();
                var list = isi().filter(function (it) {
                    if (!lq) return true;
                    return (it.lbl + ' ' + (it.sub || '') + ' ' + it.v).toLowerCase().indexOf(lq) >= 0;
                });
                dd.innerHTML = '';
                var BATAS_ITEM = 400;
                list.slice(0, BATAS_ITEM).forEach(function (it) {
                    var d = document.createElement('div');
                    d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9';
                    d.innerHTML = '<strong>' + esc(it.lbl) + '</strong>' + (it.sub ? ' <span style="color:var(--muted,#64748b);font-size:11px">· ' + esc(it.sub) + '</span>' : '');
                    d.addEventListener('mouseover', function () { this.style.background = '#f0fdf4'; });
                    d.addEventListener('mouseout', function () { this.style.background = ''; });
                    d.addEventListener('mousedown', function (e) {
                        e.preventDefault();
                        src.value = it.lbl + (it.sub ? ' · ' + it.sub : '');
                        hid.value = it.v;
                        src.style.outline = '';
                        dd.style.display = 'none';
                        if (o.onPilih) o.onPilih(it);
                    });
                    dd.appendChild(d);
                });
                if (window.claraBatasSaran) window.claraBatasSaran(dd, list.length, BATAS_ITEM);
                if (!list.length) dd.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted,#64748b)">Tidak ditemukan</div>';
                dd.style.display = '';
            }
            src.addEventListener('input', function () { hid.value = ''; render(this.value); });
            src.addEventListener('focus', function () { render(this.value); });
            src.addEventListener('blur', function () { setTimeout(function () { dd.style.display = 'none'; }, 200); });
            window.addEventListener('scroll', function () { if (dd.style.display !== 'none') pos(); }, true);
            return { el: src, hid: hid };
        }

        function kontakTerpilih(it) {
            set('input[name="cp_name"]', it.lbl, true);
            if (it.sub) set('input[name="phone_pj"]', it.sub, true);
        }
        // Client yang kontaknya cuma satu langsung memakai kontak itu, sama
        // dengan di Surat Penawaran. Isian dari client sebelumnya dilepas dulu.
        var kontakOto = null;
        function kontakDariClient(client) {
            var k = document.getElementById('s-kontak-cari'); if (!k) return;
            if (kontakOto) [['cp_name', kontakOto.lbl], ['phone_pj', kontakOto.sub]].forEach(function (x) {
                var e = document.querySelector('input[name="' + x[0] + '"]'); if (e && x[1] && e.value === x[1]) e.value = '';
            });
            var punya = KONTAK.filter(function (x) { return x.client === client; });
            kontakOto = punya.length === 1 ? punya[0] : null;
            k.value = kontakOto ? kontakOto.lbl + (kontakOto.sub ? ' · ' + kontakOto.sub : '') : '';
            document.getElementById('s-contact').value = kontakOto ? kontakOto.v : '';
            if (kontakOto) kontakTerpilih(kontakOto);
        }

        // Identitas & spesifikasi ikut terisi dari master begitu pilihan dibuat.
        var pClient = picker({
            cari: 's-client-cari', nilai: 's-client', drop: 's-client-drop', isi: CLIENTS,
            onPilih: function (it) {
                set('#idn-company', it.company); set('#idn-address', it.address); set('#spec-usaha', it.usaha);
                set('input[name="ktp_pj"]', it.ktp, true); set('input[name="npwp_no"]', it.npwp, true);
                set('input[name="siup_no"]', it.siup, true); set('input[name="produk"]', it.brand, true);
                kontakDariClient(it.v);
            },
        });
        picker({
            cari: 's-kontak-cari', nilai: 's-contact', drop: 's-kontak-drop',
            // Kontak dibatasi milik client terpilih supaya tidak salah pasang.
            isi: function () {
                var cid = pClient && pClient.hid.value ? parseInt(pClient.hid.value, 10) : 0;
                return cid ? KONTAK.filter(function (k) { return k.client === cid; }) : KONTAK;
            },
            onPilih: kontakTerpilih,
        });
        picker({
            cari: 's-unit-cari', nilai: 's-unit', drop: 's-unit-drop', isi: UNITS,
            onPilih: function (it) {
                set('#spec-lokasi', it.nama || it.v);
                set('#spec-lantai', it.lantai || '-');
                set('#spec-luas', (it.luas || 0).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
                // Tarif ikut master tiap kali titik/unit diganti — kecuali sudah
                // diketik sendiri (setAuto hanya menimpa angka hasil otomatis).
                if (it.tarif) setAuto('input[name="s_unit_rate"]', (it.tarif).toLocaleString('id-ID'));
                setAuto('input[name="d_lokasi_kegiatan"]', it.nama || it.v);
                hitungTotal();
                isiBaris();
                cekOverlap();
            },
        });

        // Masa sewa ikut terhitung begitu tanggal diisi.
        var d1 = document.querySelector('input[name="s_start_date"]'), d2 = document.querySelector('input[name="s_end_date"]');
        function isiMasa() {
            if (!d1 || !d2 || !d1.value || !d2.value) return;
            var hari = Math.round((new Date(d2.value) - new Date(d1.value)) / 86400000) + 1;
            set('#spec-masa', d1.value + ' s/d ' + d2.value + (hari > 0 ? ' (' + hari + ' hari)' : ''));
        }
        function isiPemakaian() {
            if (!d1 || !d2 || !d1.value || !d2.value) return;
            setAuto('input[name="d_tanggal_pemakaian"]', tglID(d1.value) + ' – ' + tglID(d2.value));
        }
        // Peringatan tabrakan jadwal — memakai endpoint yang sama dengan Surat
        // Penawaran & Transaksi, jadi aturan "overlap" cuma ada satu di aplikasi.
        var jedaOverlap = null;
        function cekOverlap() {
            var kotak = document.getElementById('s-overlap');
            var unit  = document.getElementById('s-unit');
            if (!kotak || !unit || !d1 || !d2) return;
            var kode = unit.value, a = d1.value, b = d2.value;
            if (!kode || !a || !b) { kotak.style.display = 'none'; return; }
            clearTimeout(jedaOverlap);
            jedaOverlap = setTimeout(function () {
                fetch('?r=transaction_overlap_check&_prop=' + (window.claraProp || '') + '&master_code=' + encodeURIComponent(kode)
                    + '&start_date=' + encodeURIComponent(a) + '&end_date=' + encodeURIComponent(b), { cache: 'no-store' })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (data.overlaps && data.overlaps.length) {
                            var baris = data.overlaps.map(function (o) {
                                return '<li><strong>' + esc(o.company_name) + '</strong> &middot; ' + esc(o.start_date)
                                     + ' s/d ' + esc(o.end_date) + ' &middot; PIC: ' + esc(o.pic_name) + '</li>';
                            }).join('');
                            kotak.innerHTML = '&#9888; Unit/titik ini sudah punya <strong>' + data.overlaps.length
                                + '</strong> kontrak yang tanggalnya bertabrakan. Tetap bisa lanjut bila memang dibagi slot/luasan.'
                                + '<ul style="margin:6px 0 0 16px">' + baris + '</ul>';
                            kotak.style.display = '';
                        } else { kotak.style.display = 'none'; }
                    }).catch(function () {});
            }, 400);
        }
        function esc(v) {
            return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }
        if (d1) d1.addEventListener('change', function () { isiMasa(); isiPemakaian(); cekOverlap(); });
        if (d2) d2.addEventListener('change', function () { isiMasa(); isiPemakaian(); cekOverlap(); });
        cekOverlap();

        // Kotak rupiah: angka dirapikan saat diketik (1000 → 1.000).
        // Delegasi: baris tabel gudang yang baru ditambah ikut kebagian format ini.
        document.addEventListener('input', function (e) {
            var el = e.target;
            if (!el.classList || !el.classList.contains('rp-input')) return;
            var raw = el.value.replace(/\D/g, '');
            el.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
        });

        // ── Total nilai sewa = tarif × periode ────────────────────────────────
        // Dihitung otomatis, TAPI begitu diisi manual angkanya tidak ditimpa lagi
        // (pelajaran dari kasus DP Rp 0 yang dulu ketimpa hitungan otomatis).
        // Mengosongkan kotaknya = minta dihitung otomatis lagi.
        var MODE  = '<?= h($module) ?>';
        // Kotak tarif & total dirender SETELAH skrip ini (blok harga ada di
        // bagian bawah formulir), jadi pencariannya ditunda sampai siap.
        var tarif = null, total = null, info = null;
        function pasangTarif() { if (!tarif) tarif = document.querySelector('input[name="s_unit_rate"]'); return !!tarif; }
        // Pada Form Utilities kotak totalnya dirender setelah skrip ini, jadi
        // pencariannya diulang saat halaman siap.
        function pasangTotal() {
            if (total) return true;
            total = document.querySelector('input[name="s_total_amount"]');
            info  = document.getElementById('s-total-info');
            if (!total) return false;
            // Sementara ditandai manual supaya angka tersimpan tidak tertimpa
            // sebelum daftar item ikut terbaca; dinilai ulang di tandaiManual().
            if (total.value.replace(/\D/g, '') !== '') total.dataset.manual = '1';
            total.addEventListener('input', function () {
                this.dataset.manual = this.value.replace(/\D/g, '') === '' ? '' : '1';
                hitungTotal();
            });
            return true;
        }
        pasangTotal();

        function angka(el) { return el ? parseInt((el.value || '').replace(/\D/g, ''), 10) || 0 : 0; }
        function durasi() {
            if (!d1 || !d2 || !d1.value || !d2.value) return null;
            var a = new Date(d1.value), b = new Date(d2.value);
            if (isNaN(a) || isNaN(b) || b < a) return null;
            var hari = Math.round((b - a) / 86400000) + 1;
            if (MODE !== 'gudang') return { n: hari, satuan: 'hari' };
            // Gudang dihitung per bulan: hitung selisih bulan dari tanggal+1 hari.
            var e = new Date(b); e.setDate(e.getDate() + 1);
            var bln = (e.getFullYear() - a.getFullYear()) * 12 + (e.getMonth() - a.getMonth());
            if (e.getDate() < a.getDate()) bln -= 1;
            return { n: Math.max(1, bln), satuan: 'bulan' };
        }
        function fmt(n) { return (n || 0).toLocaleString('id-ID'); }
        function rupiah(n) { return 'Rp. ' + fmt(n); }

        // Biaya utilities / media promo / parkir yang dicentang — hanya ada di
        // Form Utilities; untuk Gudang hasilnya 0 sehingga hitungannya tak berubah.
        // Kelompok yang harganya disembunyikan tidak ikut dijumlahkan: harga yang
        // tidak tercetak di surat tidak boleh diam-diam menambah tagihan.
        function grupSembunyi(g) {
            if (!g) return false;
            var cb = document.getElementById('fu-sbn-' + g);
            return !!(cb && cb.checked);
        }
        function itemFU() {
            var s = 0;
            var baris = document.querySelectorAll('tr.fu-row');
            for (var i = 0; i < baris.length; i++) {
                if (grupSembunyi(baris[i].getAttribute('data-grup'))) continue;
                var c = baris[i].querySelector('.fu-cek'), b = baris[i].querySelector('.fu-biaya');
                // Yang dihitung adalah baris yang PUNYA harga — bukan hanya yang
                // tercentang. Daftar centang di surat mencetak harga tiap baris
                // yang terisi, tercentang atau tidak; kalau penjumlahannya
                // mensyaratkan centang, suratnya memuat harga yang tidak pernah
                // masuk ke totalnya sendiri.
                if (b && (angka(b) > 0 || (c && c.checked))) s += angka(b);
            }
            return s;
        }

        function hitungTotal() {
            var d = durasi(), t = angka(tarif), item = itemFU();
            if (!info) { isiRekap(); return; }
            // Form Utilities media biasanya TIDAK punya tarif sewa area — yang
            // ditagih hanya item yang dicentang. Dulu hitungan ini berhenti di
            // sini, jadi biaya item tidak pernah sampai ke Total Biaya Sewa:
            // kotaknya tetap berisi angka bawaan dari penawaran dan suratnya
            // menyebut total yang lebih kecil dari rinciannya sendiri.
            var adaSewa = !!(d && t);
            if (!adaSewa && !item) {
                info.textContent = 'Dihitung otomatis dari tarif × periode — boleh diubah manual.';
                isiRekap();
                return;
            }
            var sewa = adaSewa ? t * d.n : 0, nilai = sewa + item;
            var ket = adaSewa
                ? d.n + ' ' + d.satuan + ' × ' + rupiah(t) + ' = ' + rupiah(sewa)
                  + (item ? ' + item ' + rupiah(item) + ' = ' + rupiah(nilai) : '')
                : 'jumlah biaya item yang dicentang = ' + rupiah(item);
            if (total && total.dataset.manual === '1') {
                // Selisih antara yang diketik dan yang terhitung ditandai
                // kuning: total yang tidak sama dengan rinciannya sendiri
                // adalah hal yang harus terlihat, bukan keterangan lewat.
                var beda = angka(total) !== nilai;
                info.innerHTML = (beda
                        ? '<span style="color:#b45309"><b>Tidak sama dengan rinciannya</b> — tertulis '
                          + rupiah(angka(total)) + ', hitungan dari isian di atas ' + rupiah(nilai) + '.</span> '
                        : 'Diisi manual. Hitungan otomatis: ' + ket + ' — ')
                    + '<a href="#" id="s-total-auto">pakai hitungan ini</a>';
                var lk = document.getElementById('s-total-auto');
                if (lk) lk.addEventListener('click', function (e) {
                    e.preventDefault();
                    total.dataset.manual = '';
                    total.value = fmt(nilai);
                    hitungTotal();
                });
                isiRekap();
                return;
            }
            if (total) { total.value = fmt(nilai); total.dataset.auto = total.value; }
            info.textContent = 'Otomatis: ' + ket + ' — boleh diubah manual.';
            isiBaris();
            isiRekap();
        }

        // ── Rincian Biaya Form Utilities ─────────────────────────────────────
        // Susunannya mengikuti formulir kertas: satu baris
        // "sewa + ppn = Rp. total,-". Ketiga angkanya terisi otomatis tapi boleh
        // diketik sendiri — begitu diketik, angkanya tidak ditimpa lagi.
        function isiAuto(el, v) {
            if (!el) return;
            var isi = el.value.trim();
            // Isian yang tersimpan kosong dibiarkan kosong selama hitungannya
            // masih sama dengan saat dokumennya dibuka.
            if (isi === '' && el.dataset.tetap !== undefined) {
                if (el.dataset.tetap === '') el.dataset.tetap = v;
                if (el.dataset.tetap === v) return;
                delete el.dataset.tetap;
            }
            // Angka tersimpan yang masih sama dengan hitungan otomatis dianggap
            // hasil otomatis, jadi tetap ikut berubah.
            if (el.dataset.auto === undefined && isi !== '' && isi === v) el.dataset.auto = el.value;
            if (isi === '' || el.dataset.auto === el.value) { el.value = v; el.dataset.auto = v; }
        }
        function isiRekap() {
            if (!document.getElementById('fu-rekap')) return;   // hanya dokumen media
            var ppnEl   = document.querySelector('input[name="d_ppn"]');
            var grandEl = document.querySelector('input[name="d_grand"]');
            var tot = angka(total);
            isiAuto(ppnEl, fmt(Math.round(tot * 11 / 12 * 0.12)));
            var ppn = angka(ppnEl);
            isiAuto(grandEl, fmt(tot + ppn));
            var grand = angka(grandEl);
            // Jaminan area: yang SUDAH disetor tetap tercetak sebagai keterangan
            // tapi tidak ditagih lagi, jadi hanya yang belum disetor menambah
            // angka yang harus dibayar. Kosong/0 = tidak ada jaminan sama sekali.
            var depEl = document.querySelector('.skp-dep-val'),
                depCb = document.getElementById('skp_dep_paid'),
                depBantu = document.getElementById('skp_dep_help');
            var dep = depEl ? (parseInt(depEl.value, 10) || 0) : 0;
            var depLunas = !!(depCb && depCb.checked);
            var bayar = grand + (dep > 0 && !depLunas ? dep : 0);
            if (depBantu) depBantu.innerHTML = dep <= 0
                ? 'Kosongkan atau isi 0 bila tidak ada jaminan.'
                : (depLunas
                    ? '<span style="color:#166534">Tercetak sebagai <b>' + rupiah(dep) + ' (Sudah Dibayarkan)</b> — tidak menambah yang harus dibayar.</span>'
                    : 'Ditagih di dokumen ini — yang harus dibayar jadi <b>' + rupiah(bayar) + '</b>.');
            var baris = document.getElementById('fu-baris');
            var ketDep = dep > 0
                ? ' · Jaminan Rp. ' + fmt(dep) + ',-' + (depLunas ? ' (sudah dibayarkan)' : '')
                  + ' · harus dibayar Rp. ' + fmt(bayar) + ',-'
                : '';
            if (baris) baris.textContent = tot ? fmt(tot) + ' + ' + fmt(ppn) + ' = Rp. ' + fmt(grand) + ',-' + ketDep : '—';
            // Terbilang mengikuti angka yang benar-benar harus dibayar.
            isiAuto(document.getElementById('fu-terbilang'), terbilang(bayar));
            // Angka yang diketik sendiri boleh berapa saja, tapi kalau
            // penjumlahannya tidak nyambung surat jadi janggal — diingatkan di
            // sini, lengkap dengan cara mengembalikannya ke hitungan otomatis.
            var tanda = document.getElementById('fu-cek-hitung');
            if (tanda) {
                tanda.innerHTML = (!tot || tot + ppn === grand) ? '' :
                    '<span style="color:#b45309">Penjumlahannya tidak cocok — ' + fmt(tot) + ' + ' + fmt(ppn)
                    + ' seharusnya ' + fmt(tot + ppn) + '.</span> <a href="#" id="fu-reset">Kembalikan ke hitungan otomatis</a>';
            }
        }

        function terbilang(n) {
            var a = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
            function baca(x) {
                if (x < 12) return a[x];
                if (x < 20) return baca(x - 10) + ' belas';
                if (x < 100) return baca(Math.floor(x / 10)) + ' puluh' + (x % 10 ? ' ' + baca(x % 10) : '');
                if (x < 200) return 'seratus' + (x % 100 ? ' ' + baca(x % 100) : '');
                if (x < 1000) return baca(Math.floor(x / 100)) + ' ratus' + (x % 100 ? ' ' + baca(x % 100) : '');
                if (x < 2000) return 'seribu' + (x % 1000 ? ' ' + baca(x % 1000) : '');
                if (x < 1e6) return baca(Math.floor(x / 1000)) + ' ribu' + (x % 1000 ? ' ' + baca(x % 1000) : '');
                if (x < 1e9) return baca(Math.floor(x / 1e6)) + ' juta' + (x % 1e6 ? ' ' + baca(x % 1e6) : '');
                return baca(Math.floor(x / 1e9)) + ' miliar' + (x % 1e9 ? ' ' + baca(x % 1e9) : '');
            }
            return n > 0 ? baca(n).replace(/\s+/g, ' ').trim() + ' rupiah' : '';
        }
        // ── Baris pertama tabel harga ikut Data Sewa ─────────────────────────
        // Diisi otomatis selama sel-nya masih kosong atau masih berisi angka
        // hasil isian otomatis sebelumnya — ketikan sendiri tidak ditimpa.
        function setAuto(sel, val) {
            var el = document.querySelector(sel);
            if (!el) return;
            var kosong = el.value === '' || el.value === '0' || el.value === '0,00';
            if (!kosong && el.dataset.auto !== el.value) return;
            el.value = val;
            el.dataset.auto = val;
        }
        function isiBaris() {
            var lok = document.querySelector('input[name="row[0][lokasi]"]');
            if (!lok) return;                       // dokumen media tidak punya tabel ini
            var u = document.getElementById('s-unit');
            var uItem = u && u.value ? UNITS.filter(function (x) { return x.v === u.value; })[0] : null;
            if (uItem) {
                // Lokasi gudang = letak fisiknya (mis. "Lantai UG ( Samping Rockie)"),
                // bukan nama tenant yang tercatat di master unit.
                setAuto('input[name="d_lokasi_gudang"]', uItem.lantai || uItem.v);
                if (uItem.luas) setAuto('input[name="row[0][luas]"]', (uItem.luas).toLocaleString('id-ID', { maximumFractionDigits: 2 }));
            }
            var lg = document.querySelector('input[name="d_lokasi_gudang"]');
            var namaLokasi = lg && lg.value.trim() !== '' ? lg.value.trim() : (uItem ? (uItem.lantai || uItem.v) : '');
            if (namaLokasi) setAuto('input[name="row[0][lokasi]"]', namaLokasi);
            var t = angka(tarif), tot = angka(total);
            if (t) setAuto('input[name="row[0][harga_bulan]"]', t.toLocaleString('id-ID'));
            if (tot) setAuto('input[name="row[0][total]"]', tot.toLocaleString('id-ID'));
            var luasEl = document.querySelector('input[name="row[0][luas]"]');
            var luas = luasEl ? parseFloat((luasEl.value || '0').replace(/\./g, '').replace(',', '.')) || 0 : 0;
            if (t && luas > 0) setAuto('input[name="row[0][harga_m2]"]', Math.round(t / luas).toLocaleString('id-ID'));
            isiKeterangan();
        }

        // Bullet kolom Keterangan disusun dari template: {hari} & {periode} diisi
        // dari tanggal sewa. Tidak menimpa kalau sudah diketik sendiri.
        function ketTemplate() {
            // Dibaca saat dipakai, bukan saat skrip dimuat: kolom tersembunyi ini
            // dirender setelah blok Data Sewa.
            var el = document.querySelector('input[name="d_ket_tpl"]');
            try { return el ? (JSON.parse(el.value || '[]') || []) : []; } catch (e) { return []; }
        }
        function isiKeterangan() {
            var ta = document.querySelector('textarea[name="row[0][keterangan]"]');
            var KET = ketTemplate();
            if (!ta || !KET.length || !d1 || !d2 || !d1.value || !d2.value) return;
            var hari = Math.round((new Date(d2.value) - new Date(d1.value)) / 86400000) + 1;
            var per  = tglID(d1.value) + ' s.d ' + tglID(d2.value);
            var bln  = (durasi() || {}).n || 0, lama = bln && bln % 12 === 0 ? bln / 12 + ' tahun' : bln + ' bulan';
            var teks = KET.map(function (b) {
                return String(b).replace('{hari}', hari).replace('{periode}', per).replace('{lama}', lama);
            }).join('\n');
            var kosong = ta.value.trim() === '' || ta.dataset.auto === ta.value;
            if (!kosong) return;
            ta.value = teks;
            ta.dataset.auto = teks;
        }
        function tglID(v) {
            var b = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
            var t = new Date(v);
            return t.getDate() + ' ' + b[t.getMonth()] + ' ' + t.getFullYear();
        }

        var lgEl = document.querySelector('input[name="d_lokasi_gudang"]');
        if (lgEl) lgEl.addEventListener('input', isiBaris);
        // Tarif dipasang saat halaman siap (kotaknya dirender di bagian bawah).
        function pasangPemicuTarif() { if (pasangTarif() && !tarif.dataset.terikat) { tarif.dataset.terikat = '1'; tarif.addEventListener('input', hitungTotal); } }
        pasangPemicuTarif();
        if (d1) d1.addEventListener('change', hitungTotal);
        if (d2) d2.addEventListener('change', hitungTotal);

        // Daftar item Form Utilities dirender SETELAH skrip ini, jadi pemicunya
        // didelegasikan ke document dan pengisian awalnya menunggu halaman siap.
        document.addEventListener('input', function (e) {
            var el = e.target;
            if (!el.classList || !el.classList.contains('fu-biaya')) return;
            var tr = el.closest('tr'), c = tr ? tr.querySelector('.fu-cek') : null;
            if (c && !c.checked && angka(el) > 0) c.checked = true;   // diisi = dipakai
            if (tr && c) tr.style.background = c.checked ? '#f0fdf4' : 'transparent';
            // Biaya yang diketik sendiri menang atas hitungan harga × titik × hari.
            if (tr) tr.dataset.biayaManual = angka(el) > 0 ? '1' : '';
            hitungTotal();
        });
        // Harga satuan × titik × hari → kolom Biaya. Yang tersimpan tetap satu
        // angka seperti dulu; ketiga angkanya ikut tersimpan hanya supaya
        // suratnya bisa mencetak hitungannya.
        document.addEventListener('input', function (e) {
            var el = e.target;
            if (!el.classList) return;
            if (!el.classList.contains('fu-tarif') && !el.classList.contains('fu-titik-n')
                && !el.classList.contains('fu-hari-n')) return;
            var tr = el.closest('tr');
            if (!tr) return;
            var t = angka(tr.querySelector('.fu-tarif')),
                n = angka(tr.querySelector('.fu-titik-n')),
                d = angka(tr.querySelector('.fu-hari-n')),
                b = tr.querySelector('.fu-biaya');
            if (!b || t <= 0 || n <= 0 || d <= 0) return;
            // Hanya menimpa Biaya yang memang lahir dari hitungan ini — angka
            // yang diketik tangan tidak ditarik pergi dari bawah penggunanya.
            if (tr.dataset.biayaManual === '1' && b.value.replace(/\D/g, '') !== (tr.dataset.biayaAuto || '')) return;
            var hasil = t * n * d;
            b.value = fmt(hasil);
            var hint = tr.querySelector('.fu-hint');
            if (hint) hint.style.display = 'none';
            tr.dataset.biayaAuto = String(hasil);
            tr.dataset.biayaManual = '';
            var c = tr.querySelector('.fu-cek');
            if (c && !c.checked) { c.checked = true; tr.style.background = '#f0fdf4'; }
            hitungTotal();
        });
        document.addEventListener('input', function (e) {
            var n = e.target.name;
            // deposit_amount diformat oleh skrip di skp.php yang terpasang
            // langsung di kotaknya; pendengar ini menyala setelahnya, jadi
            // nilai tersembunyinya sudah diperbarui saat isiRekap() membacanya.
            if (n === 'd_ppn' || n === 'd_grand' || n === 'deposit_amount') isiRekap();
        });
        document.addEventListener('change', function (e) {
            if (e.target && e.target.id === 'skp_dep_paid') isiRekap();
        });
        document.addEventListener('click', function (e) {
            if (!e.target || e.target.id !== 'fu-reset') return;
            e.preventDefault();
            ['input[name="d_ppn"]', 'input[name="d_grand"]', '#fu-terbilang'].forEach(function (sel) {
                var el = document.querySelector(sel);
                if (el) { el.value = ''; delete el.dataset.auto; }
            });
            isiRekap();
        });
        document.addEventListener('change', function (e) {
            var el = e.target;
            if (!el.classList || !el.classList.contains('fu-cek')) return;
            var tr = el.closest('tr');
            if (tr) tr.style.background = el.checked ? '#f0fdf4' : 'transparent';
            hitungTotal();
        });
        // Saklar "Sembunyikan harga": totalnya langsung dihitung ulang, dan
        // kolom biaya kelompok itu diredupkan supaya terlihat tidak terpakai.
        document.addEventListener('change', function (e) {
            var el = e.target;
            if (!el.id || el.id.indexOf('fu-sbn-') !== 0) return;
            redupkanGrup(el.getAttribute('data-grup'), el.checked);
            hitungTotal();
        });
        function redupkanGrup(g, redup) {
            if (!g) return;
            var baris = document.querySelectorAll('tr.fu-row[data-grup="' + g + '"]');
            for (var i = 0; i < baris.length; i++) {
                var sel = baris[i].querySelectorAll('.fu-biaya, .fu-tarif, .fu-titik-n, .fu-hari-n, input[name$="[satuan]"]');
                for (var j = 0; j < sel.length; j++) {
                    var kotak = sel[j].closest('div') || sel[j];
                    kotak.style.opacity = redup ? '.4' : '';
                }
            }
        }

        function siap(fn) {
            if (document.readyState !== 'loading') fn();
            else document.addEventListener('DOMContentLoaded', fn);
        }
        // Angka tersimpan yang ternyata sama persis dengan hitungan otomatis tidak
        // perlu dilabeli "diisi manual" — supaya keterangannya tidak membingungkan.
        function tandaiManual() {
            if (!total) return;
            var isi = angka(total);
            if (!isi) { total.dataset.manual = ''; return; }
            var d = durasi(), t = angka(tarif);
            var auto = ((d && t) ? t * d.n : 0) + itemFU();
            if (auto && isi === auto) { total.dataset.manual = ''; total.dataset.auto = total.value; }
            else total.dataset.manual = '1';
        }
        siap(function () {
            pasangPemicuTarif();
            pasangTotal();
            ['utilities', 'media_promo', 'parkir'].forEach(function (g) {
                var cb = document.getElementById('fu-sbn-' + g);
                if (cb && cb.checked) redupkanGrup(g, true);
            });
            // Baris tersimpan yang punya harga tapi lupa dicentang: suratnya
            // sudah mencetak harganya, jadi tandanya disamakan sekarang —
            // aturan yang sama dengan mengetik harga ("diisi = dipakai").
            var brs = document.querySelectorAll('tr.fu-row');
            for (var i = 0; i < brs.length; i++) {
                var cek = brs[i].querySelector('.fu-cek'), bya = brs[i].querySelector('.fu-biaya');
                if (cek && bya && !cek.checked && angka(bya) > 0) {
                    cek.checked = true;
                    brs[i].style.background = '#f0fdf4';
                }
            }
            tandaiManual();
            var u = document.getElementById('s-unit');
            var uItem = u && u.value ? UNITS.filter(function (x) { return x.v === u.value; })[0] : null;
            if (uItem) setAuto('input[name="d_lokasi_kegiatan"]', uItem.nama || uItem.v);
            isiPemakaian();
            hitungTotal();
        });
        hitungTotal();
    })();
    </script>
    <?php
}
