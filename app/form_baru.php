<?php
/**
 * Potongan formulir tampilan baru: satu halaman, empat bagian.
 *
 * Bentuk isian, saklar, lipatan, dan tandanya ditulis sekali di sini, supaya
 * setiap dokumen yang memakainya terlihat dan bekerja sama persis. Gayanya di
 * public/assets/form-baru.css, kerjanya di public/assets/form-baru.js.
 *
 * Aturan tandanya:
 *   wajib   merah "Wajib diisi", berganti centang hijau setelah terisi
 *   ops     "Boleh kosong"
 *   auto    diisi CLARA, kotaknya hijau muda, boleh diubah
 *   hitung  hasil hitungan, tidak bisa diketik
 *   kunci   terkunci
 */

/**
 * Halaman formulir. Di laptop tinggal di dalam kerangka CLARA (menu samping dan
 * kepala halaman tetap ada); di HP memenuhi layar, karena menu bawahnya akan
 * bertumpuk dengan total dan tombol simpan. $isi dipanggil dengan pesan kilat.
 */
function fb_layout(string $judul, callable $isi): void
{
    layout($judul, $isi, ['css' => ['form-baru.css'], 'kelas' => 'fb-kal', 'kilat' => true, 'polos' => mobile_view_active()]);
}

/** Ikon garis 24x24. */
function fb_ikon(string $nama, int $w = 22): string
{
    static $i = [
        'ok'     => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'kiri'   => '<path d="M15 5l-7 7 7 7"/>',
        'bawah'  => '<path d="M6 9l6 6 6-6"/>',
        'atas'   => '<path d="M6 15l6-6 6 6"/>',
        'kal'    => '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M8 3v4M16 3v4"/>',
        'cari'   => '<circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/>',
        'awas'   => '<path d="M12 4l9 16H3z"/><path d="M12 10v4M12 17v.1"/>',
        'tahu'   => '<circle cx="12" cy="12" r="8.5"/><path d="M12 11.5v4.5M12 8v.1"/>',
        'jam'    => '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>',
        'mata'   => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'kunci'  => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 018 0v3"/>',
        'buang'  => '<path d="M5 7h14M10 7V4h4v3M7 7l1 13h8l1-13"/>',
        'plus'   => '<path d="M12 5v14M5 12h14"/>',
        'berkas' => '<path d="M14 3H7a1 1 0 00-1 1v16a1 1 0 001 1h10a1 1 0 001-1V7z"/><path d="M14 3v4h4"/>',
        'unggah' => '<path d="M12 16V5M7.5 9.5L12 5l4.5 4.5"/><path d="M5 15v4a1 1 0 001 1h12a1 1 0 001-1v-4"/>',
        'cetak'  => '<path d="M7 9V4h10v5M7 17H5a1 1 0 01-1-1v-5a2 2 0 012-2h12a2 2 0 012 2v5a1 1 0 01-1 1h-2"/><rect x="7" y="14" width="10" height="6"/>',
    ];
    return '<svg class="fb-ik" width="' . $w . '" height="' . $w . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
         . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($i[$nama] ?? '') . '</svg>';
}

/** Tombol tanda i. Penjelasannya baru muncul kalau ditekan. */
function fb_i(string $judul, string $isi): string
{
    if ($isi === '') return '';
    return '<button type="button" class="fb-i" data-judul="' . h($judul) . '" data-isi="' . h($isi)
         . '" aria-label="Penjelasan ' . h($judul) . '">i</button>';
}

/** Tanda keadaan sebuah isian, sebelum JavaScript mengambil alih. */
function fb_tanda(string $s): string
{
    return match ($s) {
        'wajib'  => '<em class="fb-st w">Wajib diisi</em>',
        'ops'    => '<em class="fb-st o">Boleh kosong</em>',
        'auto'   => '<em class="fb-st a">Terisi otomatis</em>',
        'hitung' => '<em class="fb-st q">Dihitung CLARA</em>',
        'kunci'  => '<em class="fb-st q">' . fb_ikon('kunci', 16) . 'Terkunci</em>',
        default  => '<em class="fb-st"></em>',
    };
}

/**
 * Satu isian: judul, tanda i, keadaannya, lalu kotaknya.
 *
 * $kotak adalah <input>/<select> jadi. Pilihan $o:
 *   k      kunci isian, dipakai skrip untuk memeriksa dan melompat
 *   untuk  id kotaknya, supaya judulnya bisa ditekan
 *   s      wajib | ops | auto | hitung | kunci
 *   i      isi tanda i
 *   pre/suf  "Rp" di depan, "bulan" di belakang
 *   ic     ikon di ujung kanan kotak
 *   ubah   true = tautan "Ubah" saat isinya terisi otomatis
 *   w      kelas tambahan ("lebar" = sebaris penuh)
 *   bwh    keterangan di bawah kotak (HTML)
 *   lbid   id untuk teks judul (judul yang berganti)
 *   area   true = kotak tulisan panjang (<textarea>)
 *   attr   atribut tambahan pada pembungkusnya
 */
function fb_f(string $judul, string $kotak, array $o = []): string
{
    $s = $o['s'] ?? '';
    $ic = !empty($o['ic']) ? '<u>' . fb_ikon($o['ic']) . '</u>' : '';
    return '<div class="fb-f ' . h($o['w'] ?? '') . ($s === 'auto' ? ' auto' : '') . ($s === 'hitung' || $s === 'kunci' ? ' terk' : '') . '"'
         . (!empty($o['k']) ? ' data-f="' . h($o['k']) . '"' : '') . ' data-s="' . h($s) . '"' . (!empty($o['attr']) ? ' ' . $o['attr'] : '') . '>'
         . '<div class="fb-lb"><label' . (!empty($o['untuk']) ? ' for="' . h($o['untuk']) . '"' : '') . (!empty($o['lbid']) ? ' id="' . h($o['lbid']) . '"' : '') . '>'
         . h($judul) . '</label>' . fb_i($judul, (string) ($o['i'] ?? '')) . fb_tanda($s) . '</div>'
         . '<div class="fb-in' . (!empty($o['area']) ? ' area' : '') . ($ic !== '' ? ' ada-ic' : '') . (!empty($o['suf']) ? ' ada-suf' : '') . (!empty($o['ubah']) ? ' ada-ubah' : '') . '">'
         . (!empty($o['pre']) ? '<b class="pre">' . h($o['pre']) . '</b>' : '') . $kotak
         . (!empty($o['suf']) ? '<b class="suf">' . h($o['suf']) . '</b>' : '') . $ic
         . (!empty($o['ubah']) ? '<button type="button" class="fb-ubah">Ubah</button>' : '') . '</div>'
         . (isset($o['bwh']) ? '<div class="fb-bw">' . $o['bwh'] . '</div>' : '')
         . '<p class="fb-pe" hidden></p></div>';
}

/**
 * Kotak abu-abu berisi data yang hanya dibaca, misalnya yang datang dari
 * penawaran. $baris = [judul, isi, id kotak yang dicerminkan, kelas][]; kotak
 * itu (biasanya tersembunyi) tetap diisi skrip bersama, dan form-baru-skp.js
 * menyalin isinya ke sini.
 */
function fb_bc(array $baris, string $kelas = 'lebar', string $attr = ''): string
{
    $o = '<div class="fb-bc ' . h($kelas) . '"' . ($attr !== '' ? ' ' . $attr : '') . '>';
    foreach (array_filter($baris) as $b) {
        $isi = trim((string) ($b[1] ?? ''));
        $o .= '<div' . (!empty($b[3]) ? ' class="' . h($b[3]) . '"' : '') . '><small>' . h($b[0]) . '</small><b'
            . (!empty($b[2]) ? ' data-cermin="' . h($b[2]) . '"' : '') . '>' . ($isi !== '' ? h($isi) : '-') . '</b></div>';
    }
    return $o . '</div>';
}

/** Kartu putih berjudul. $o: id, i, polos (tanpa kisi dua kolom), attr. */
function fb_g(string $judul, string $isi, array $o = []): string
{
    return '<section class="fb-g"' . (!empty($o['id']) ? ' id="' . h($o['id']) . '"' : '') . (!empty($o['attr']) ? ' ' . $o['attr'] : '') . '>'
         . ($judul !== '' ? '<h3>' . $judul . fb_i(strip_tags($judul), (string) ($o['i'] ?? '')) . '</h3>' : '')
         . (!empty($o['polos']) ? $isi : '<div class="fb-grid">' . $isi . '</div>') . '</section>';
}

/**
 * Saklar nyala/mati, dengan isian lanjutan yang terbuka saat dinyalakan.
 * $centang adalah <input type="checkbox"> jadi. $o: k, i, isi, tiga, attr.
 */
function fb_sw(string $judul, string $centang, array $o = []): string
{
    $isi = (string) ($o['isi'] ?? '');
    return '<div class="fb-sw ' . h($o['w'] ?? '') . '"' . (!empty($o['k']) ? ' data-f="' . h($o['k']) . '" data-s="saklar"' : '') . (!empty($o['attr']) ? ' ' . $o['attr'] : '') . '>'
         . '<div class="fb-sh"><label class="fb-tg">' . $centang . '<i></i><b>' . $judul . '</b></label>'
         . fb_i(strip_tags($judul), (string) ($o['i'] ?? '')) . '<span class="fb-ang"></span></div>'
         . '<p class="fb-ket" hidden></p>'
         . ($isi !== '' ? '<div class="fb-si"><div><div class="' . (!empty($o['polos']) ? '' : 'fb-grid' . (!empty($o['tiga']) ? ' tiga' : '')) . '">' . $isi . '</div></div></div>' : '')
         . '</div>';
}

/** Kartu yang dilipat. Saat tertutup, isinya tetap terbaca lewat data-ringkas. */
function fb_lipat(string $judul, string $ringkas, string $isi, array $o = []): string
{
    $id = h($o['id'] ?? '');
    return '<section class="fb-g fb-lp"' . ($id !== '' ? ' id="' . $id . '"' : '') . (!empty($o['attr']) ? ' ' . $o['attr'] : '') . '>'
         . '<div class="fb-lh"><button type="button" class="fb-lt" aria-expanded="false"><b>' . h($judul) . '</b></button>'
         . fb_i($judul, (string) ($o['i'] ?? '')) . '<span data-ringkas="' . $id . '">' . h($ringkas) . '</span>'
         . '<button type="button" class="fb-lt tx"><em class="bk">Buka ' . fb_ikon('bawah', 20) . '</em><em class="tt">Tutup ' . fb_ikon('atas', 20) . '</em></button></div>'
         . '<div class="fb-li"><div>' . $isi . '</div></div></section>';
}

/** Pesan berwarna: baik | kurang | salah | tahu | tunggu. */
function fb_psn(string $j, string $isi, string $attr = ''): string
{
    $ik = ['baik' => 'ok', 'kurang' => 'awas', 'salah' => 'awas', 'tahu' => 'tahu', 'tunggu' => 'jam', 'kunci' => 'kunci'][$j] ?? 'tahu';
    return '<div class="fb-psn ' . h($j) . '"' . ($attr !== '' ? ' ' . $attr : '') . '>' . fb_ikon($ik) . '<span>' . $isi . '</span></div>';
}

/** Kepala bagian bernomor. */
function fb_bagian_buka(int $n, string $judul): string
{
    return '<section class="fb-bag" id="fb-' . $n . '" data-n="' . $n . '"><h2><i>' . $n . '</i>' . h($judul) . '<em class="fb-bs"></em></h2>';
}

/** Nomor 1 sampai 4 yang menempel di atas layar. $nama = [panjang, pendek][]. */
function fb_nav(array $nama): string
{
    $o = '<nav class="fb-nav" aria-label="Bagian formulir"><ol>';
    foreach ($nama as $k => [$panjang, $pendek]) {
        $n = $k + 1;
        $o .= '<li data-n="' . $n . '"' . ($n === 1 ? ' class="on"' : '') . '><button type="button"><i>' . $n . '<q>' . fb_ikon('ok', 13) . '</q></i>'
            . '<span><b class="pj">' . h($panjang) . '</b><b class="pd">' . h($pendek) . '</b><small></small></span></button></li>';
    }
    return $o . '</ol></nav>';
}

/**
 * Baris paling atas. Di laptop cukup tautan kembali, nomor, dan PDF, karena judul,
 * nama, dan pilihan propertinya sudah ada di kepala halaman CLARA. Di HP memuat
 * semuanya.
 */
function fb_kepala(string $judul, string $kembali, string $kel = 'Kembali', string $tambahan = ''): string
{
    if (!mobile_view_active()) {
        return '<div class="fb-alat"><a class="fb-kel" href="' . h($kembali) . '">' . fb_ikon('kiri', 20) . '<span>' . h($kel) . '</span></a>' . $tambahan . '</div>';
    }
    $nama  = trim((string) ($_SESSION['user']['name'] ?? '')) ?: 'Pengguna';
    $kini  = current_property();
    $semua = allowed_properties();
    $back  = urlencode('?' . (string) ($_SERVER['QUERY_STRING'] ?? ''));
    $prop  = '<small>' . h((string) ($kini['name'] ?? '')) . '</small>';
    if (count($semua) > 1) {
        // Tetap tautan ganti properti yang lama; hanya bentuknya yang dikecilkan.
        $prop = '<select class="fb-prop" aria-label="Ganti properti">';
        foreach ($semua as $p) {
            $prop .= '<option value="?r=switch_property&amp;to=' . (int) $p['id'] . '&amp;back=' . $back . '"'
                   . ((int) $p['id'] === (int) $kini['id'] ? ' selected' : '') . '>' . h((string) $p['name']) . '</option>';
        }
        $prop .= '</select>';
    }
    return '<header class="fb-kpl"><img src="assets/clara-logo.png" alt="CLARA" width="66" height="66">'
         . '<a class="fb-kel" href="' . h($kembali) . '">' . fb_ikon('kiri') . '<span>' . h($kel) . '</span></a>'
         . '<h1>' . h($judul) . '</h1>' . $tambahan
         . '<div class="fb-org"><b>' . h(mb_strtoupper(mb_substr($nama, 0, 1))) . '</b><span>' . h($nama) . $prop . '</span></div></header>';
}
