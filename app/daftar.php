<?php
/**
 * Bahan bersama untuk semua halaman berbentuk daftar: nama client, periode,
 * pencarian, dan nomor halaman. Gayanya di public/assets/app.css, kelas
 * berawalan "dft".
 */

/**
 * [nama client, nama perusahaan]. Yang diingat orang adalah brand-nya, yang
 * tercetak di surat adalah perusahaannya; keduanya selalu disebut. Bila hanya
 * satu yang terisi atau keduanya sama, cukup sekali.
 */
function klien_pasangan(?string $brand, ?string $perusahaan): array
{
    $b = trim((string) $brand);
    $p = trim((string) $perusahaan);
    if ($b === '' || $b === '-') return [$p, ''];
    return [$b, $p !== '' && mb_strtolower($b) !== mb_strtolower($p) ? $p : ''];
}

/** Nama client untuk satu sel tabel. $cari: kata yang ditandai. */
function klien_html(?string $brand, ?string $perusahaan, string $cari = ''): string
{
    [$atas, $bawah] = klien_pasangan($brand, $perusahaan);
    if ($atas === '') return '<span class="muted">—</span>';
    return '<div class="klien"><b>' . cari_tandai($atas, $cari) . '</b>'
         . ($bawah !== '' ? '<span>' . cari_tandai($bawah, $cari) . '</span>' : '') . '</div>';
}

/** Nama client dalam satu baris teks polos: judul, pesan, unduhan. */
function klien_teks(?string $brand, ?string $perusahaan, string $kosong = '-'): string
{
    [$atas, $bawah] = klien_pasangan($brand, $perusahaan);
    return $atas === '' ? $kosong : $atas . ($bawah !== '' ? ' (' . $bawah . ')' : '');
}

/** Kata-kata yang dicari, tanpa pengulangan. */
function cari_kata(string $q): array
{
    $kata = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_slice(array_values(array_unique($kata)), 0, 8);
}

/**
 * Syarat SQL pencarian: SETIAP kata harus ada, masing-masing boleh di kolom
 * mana pun. "efata kia" menemukan KIA milik PT. Efata walau kedua kata itu
 * tersimpan di kolom berbeda.
 *
 * $kolom berisi nama kolom, ungkapan yang memuat satu "?" (mis. EXISTS), atau
 * unit_cari() untuk kolom kode unit yang juga dicari lewat namanya.
 * $nama kosong: parameter ditambahkan berurutan ke $params. Terisi: memakai
 * parameter bernama :{nama}0, :{nama}1, dan seterusnya.
 */
function cari_sql(string $q, array $kolom, array &$params, string $nama = ''): string
{
    $syarat = [];
    $n = 0;
    // Menitipkan satu nilai ke $params dan mengembalikan tandanya di SQL.
    $ikat = function (string $nilai) use (&$params, &$n, $nama): string {
        if ($nama === '') {
            $params[] = $nilai;
            return '?';
        }
        $params[$tanda = ':' . $nama . $n++] = $nilai;
        return $tanda;
    };
    foreach (cari_kata($q) as $kata) {
        $isi  = '%' . addcslashes($kata, '%_\\') . '%';
        $atau = [];
        foreach ($kolom as $k) {
            if ($k instanceof Closure) $atau[] = $k($kata, $isi, $ikat);
            else $atau[] = str_contains($k, '?') ? str_replace('?', $ikat($isi), $k) : $k . ' LIKE ' . $ikat($isi);
        }
        $syarat[] = '(' . implode(' OR ', $atau) . ')';
    }
    return $syarat ? '(' . implode(' AND ', $syarat) . ')' : '1=1';
}

/**
 * Pencarian transaksi (t = transactions, c = master_clients): client,
 * perusahaan, unit, invoice, #ID, dan nomor dokumennya. Dipakai layar dan
 * unduhan Excel, supaya isi keduanya selalu sama.
 */
function trx_cari_sql(string $q, array &$params): string
{
    return cari_sql($q, [
        'c.company_name', 'c.brand_name', unit_cari('t.master_code'), 't.invoice_no', "CONCAT('#', t.id)",
        'EXISTS (SELECT 1 FROM skp_documents sq WHERE sq.id = t.skp_id AND sq.skp_no COLLATE utf8mb4_general_ci LIKE ?)',
        'EXISTS (SELECT 1 FROM skp_documents sr WHERE sr.transaction_id = t.id AND sr.skp_no COLLATE utf8mb4_general_ci LIKE ?)',
    ], $params, 'cari');
}

/** Teks yang sudah aman untuk HTML, dengan kata yang dicari diberi tanda. */
function cari_tandai(?string $teks, string $q): string
{
    $kata = cari_kata($q);
    if (!$kata) return h($teks);
    usort($kata, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $pola = '/(' . implode('|', array_map(fn($k) => preg_quote($k, '/'), $kata)) . ')/iu';
    $hasil = '';
    foreach (preg_split($pola, (string) $teks, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [(string) $teks] as $i => $b) {
        $hasil .= $i % 2 ? '<mark>' . h($b) . '</mark>' : h($b);
    }
    return $hasil;
}

/** "14 Nov 2026" */
function tgl_teks(?string $t, bool $tahun = true): string
{
    static $bulan = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $w = $t ? strtotime($t) : false;
    return $w ? date('j ', $w) . $bulan[(int) date('n', $w)] . ($tahun ? date(' Y', $w) : '') : '—';
}

/** "1 – 31 Des 2026", "14 Nov – 13 Des 2026", "1 Okt 2026 – 30 Sep 2027". */
function periode_teks(?string $mulai, ?string $akhir): string
{
    if (!$mulai) return '—';
    if (!$akhir || $akhir === $mulai) return tgl_teks($mulai);
    $awal = substr($mulai, 0, 7) === substr($akhir, 0, 7)
        ? (string) (int) substr($mulai, 8, 2)
        : tgl_teks($mulai, substr($mulai, 0, 4) !== substr($akhir, 0, 4));
    return $awal . ' – ' . tgl_teks($akhir);
}

/** Kotak cari seragam. $lain: isian tersembunyi, $hapus: alamat tanpa kata cari. */
function dft_cari(string $nama, string $q, string $petunjuk, string $hapus = ''): string
{
    return '<div class="dft-cari"><input type="search" name="' . h($nama) . '" value="' . h($q) . '" placeholder="' . h($petunjuk)
         . '" aria-label="' . h($petunjuk) . '" autocomplete="off">'
         . ($q !== '' && $hapus !== '' ? '<a href="' . h($hapus) . '" title="Hapus pencarian" aria-label="Hapus pencarian">&times;</a>' : '')
         . '</div>';
}

/**
 * Kotak cari untuk daftar pendek yang seluruh barisnya sudah tampil: menyaring
 * di layar tanpa memuat ulang. $baris: selektor baris/kartu, $grup: selektor
 * pembungkus yang ikut hilang bila isinya habis. Baris yang sudah dicentang
 * tidak pernah disembunyikan, supaya tidak ada yang terkirim tanpa terlihat.
 */
function dft_cari_layar(string $baris, string $petunjuk, string $grup = ''): string
{
    return '<div class="dft-cari layar"><input type="search" placeholder="' . h($petunjuk) . '" aria-label="' . h($petunjuk) . '" autocomplete="off"></div>'
         . '<p class="dft-nihil muted" hidden>Tidak ada yang cocok.</p><script>(function(){var p=document.currentScript.previousElementSibling,'
         . 'i=p.previousElementSibling.querySelector("input"),B=' . json_encode($baris) . ',G=' . json_encode($grup) . ';'
         . 'i.addEventListener("keydown",function(e){if(e.key==="Enter")e.preventDefault()});'
         . 'i.addEventListener("input",function(){var k=i.value.toLowerCase().split(/\\s+/).filter(Boolean),n=0;'
         . 'document.querySelectorAll(B).forEach(function(r){var t=r.textContent.toLowerCase(),'
         . 'ada=k.every(function(x){return t.indexOf(x)>=0})||!!r.querySelector("input[type=checkbox]:checked");r.hidden=!ada;if(ada)n++});'
         . 'if(G)document.querySelectorAll(G).forEach(function(g){g.hidden=!g.querySelector(B+":not([hidden])")});p.hidden=n>0})})();</script>';
}

/** Nomor halaman di bawah tabel. $url(int $hal) mengembalikan alamat halaman itu. */
function dft_halaman(int $hal, int $nHal, int $total, int $per, callable $url): string
{
    if ($total === 0) return '';
    $rb   = fn(int $n) => number_format($n, 0, ',', '.');
    $html = '<div class="dft-hal"><span>' . $rb(($hal - 1) * $per + 1) . '–' . $rb(min($total, $hal * $per))
          . ' dari <b>' . $rb($total) . '</b></span>';
    if ($nHal > 1) {
        $a = fn(int $n, string $isi, string $judul = '') => '<a href="' . h($url($n)) . '"' . ($judul ? ' aria-label="' . $judul . '"' : '') . '>' . $isi . '</a>';
        $html .= '<nav aria-label="Halaman">' . ($hal > 1 ? $a($hal - 1, '‹', 'Sebelumnya') : '<span class="mati">‹</span>');
        $lalu = 0;
        for ($n = 1; $n <= $nHal; $n++) {
            if ($n !== 1 && $n !== $nHal && abs($n - $hal) > 1) continue;
            if ($n - $lalu > 1) $html .= '<span class="titik">…</span>';
            $html .= $n === $hal ? '<span class="aktif" aria-current="page">' . $n . '</span>' : $a($n, (string) $n);
            $lalu = $n;
        }
        $html .= ($hal < $nHal ? $a($hal + 1, '›', 'Berikutnya') : '<span class="mati">›</span>') . '</nav>';
    }
    return $html . '</div>';
}

/**
 * Nama semua unit satu properti: [KODE => nama], dibaca sekali per halaman.
 * Di dalam satu properti tidak ada kode yang dipakai dua modul, jadi petanya
 * cukup satu. Dua unit yang namanya kembar diberi kode di belakangnya supaya
 * tetap bisa dibedakan.
 */
function unit_peta(?int $pid = null): array
{
    static $peta = [];
    $pid = $pid ?: (int) current_property_id();
    if (isset($peta[$pid])) return $peta[$pid];
    $st = Database::connect()->prepare(
        "SELECT code, location_name AS nama FROM master_cl_units WHERE property_id = ?
         UNION ALL SELECT code, name FROM master_gudang WHERE property_id = ?
         UNION ALL SELECT code, CONCAT_WS(' - ', NULLIF(TRIM(media_type), ''), NULLIF(TRIM(location), ''), NULLIF(TRIM(point), ''))
                     FROM master_media WHERE property_id = ?"
    );
    $st->execute([$pid, $pid, $pid]);
    $isi = $jumlah = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$kode, $nama]) {
        $kode = trim((string) $kode);
        $nama = trim((string) preg_replace('/\s+/u', ' ', (string) $nama));
        if ($kode === '' || $nama === '' || $nama === '-') continue;
        $isi[mb_strtoupper($kode)] = [$kode, $nama];
        $jumlah[mb_strtolower($nama)] = ($jumlah[mb_strtolower($nama)] ?? 0) + 1;
    }
    foreach ($isi as $k => [$kode, $nama]) {
        $isi[$k] = $jumlah[mb_strtolower($nama)] > 1 ? $nama . ' (' . $kode . ')' : $nama;
    }
    return $peta[$pid] = $isi;
}

/**
 * [[kode, nama], ...] dari satu kode atau daftar kode paket ("LG-017 · LG-022",
 * "LG-017, LG-022"). Kode yang tidak ada di master tetap disebut kodenya.
 */
function unit_daftar(?string $kode, ?int $pid = null): array
{
    $kode = trim((string) $kode);
    if ($kode === '') return [];
    $peta  = unit_peta($pid);
    $satu  = isset($peta[mb_strtoupper($kode)]) ? [$kode] : preg_split('/\s*[,|·]\s*/u', $kode, -1, PREG_SPLIT_NO_EMPTY);
    return array_map(fn($k) => [$k, $peta[mb_strtoupper($k)] ?? $k], array_values(array_unique($satu ?: [$kode])));
}

/** Nama unit sebagai teks polos: judul, pesan, unduhan. */
function unit_nama(?string $kode, ?int $pid = null, string $kosong = '-'): string
{
    return implode(', ', array_column(unit_daftar($kode, $pid), 1)) ?: $kosong;
}

/**
 * Nama unit untuk satu sel tabel; kodenya terbaca saat disorot. Paket lebih
 * dari tiga lokasi diringkas, kecuali sedang dicari supaya yang cocok terlihat.
 * Bila yang cocok dengan pencarian hanya kodenya, kode itu ikut ditampilkan.
 */
function unit_html(?string $kode, string $cari = '', ?int $pid = null): string
{
    $unit = unit_daftar($kode, $pid);
    if (!$unit) return '<b class="rapat">—</b>';
    $tampil = $cari === '' && count($unit) > 3 ? array_slice($unit, 0, 2) : $unit;
    $isi    = [];
    foreach ($tampil as [$k, $nama]) {
        $lewatKode = false;
        foreach (cari_kata($cari) as $kata) {
            if (mb_stripos($k, $kata) !== false && mb_stripos($nama, $kata) === false) $lewatKode = true;
        }
        $isi[] = '<b' . (mb_strlen($nama) <= 16 ? ' class="rapat"' : '') . ($nama !== $k ? ' title="Kode ' . h($k) . '"' : '') . '>'
               . cari_tandai($nama, $cari) . '</b>' . ($lewatKode ? ' <span class="muted">' . cari_tandai($k, $cari) . '</span>' : '');
    }
    $sisa = array_slice($unit, count($tampil));
    return '<span class="unit">' . implode(', ', $isi)
         . ($sisa ? ' <span class="muted" title="' . h(implode(', ', array_column($sisa, 1))) . '">+' . count($sisa) . ' lokasi lagi</span>' : '') . '</span>';
}

/**
 * Kolom kode unit untuk cari_sql(): cocok lewat kodenya maupun lewat nama
 * unitnya. $bungkus dipakai bila kolomnya ada di tabel lain, dengan {} sebagai
 * tempat syaratnya: 'EXISTS (SELECT 1 FROM ... WHERE ... AND {})'.
 */
function unit_cari(string $kolom, string $bungkus = '{}', ?int $pid = null): Closure
{
    return function (string $kata, string $isi, callable $ikat) use ($kolom, $bungkus, $pid): string {
        $syarat = $kolom . ' LIKE ' . $ikat($isi);
        $kode   = array_keys(array_filter(unit_peta($pid), fn($nama) => mb_stripos($nama, $kata) !== false));
        if ($kode) $syarat .= ' OR ' . $kolom . ' IN (' . implode(', ', array_map(fn($k) => $ikat((string) $k), $kode)) . ')';
        return str_replace('{}', '(' . $syarat . ')', $bungkus);
    };
}

/** Nomor dokumen. Yang panjang dibagi dua baris: "115/QT-CL" lalu sisanya. */
function nomor_html(?string $no, string $cari = ''): string
{
    $no = trim((string) $no);
    if (mb_strlen($no) > 20 && preg_match('~^([^/]+/[^/]+)/(.+)$~', $no, $m)) {
        return '<b class="rapat">' . cari_tandai($m[1], $cari) . '</b><span class="kecil rapat">/' . cari_tandai($m[2], $cari) . '</span>';
    }
    return '<b class="rapat">' . cari_tandai($no, $cari) . '</b>';
}

/** Cara penetapan harga untuk kolom sempit: "per m² / bulan". */
function satuan_singkat(?string $pricingType): string
{
    return [
        'daily_area'   => 'per m² / hari',
        'monthly_area' => 'per m² / bulan',
        'daily_slot'   => 'per slot / hari',
        'daily_point'  => 'per titik / hari',
        'monthly'      => 'tarif bulanan',
        'fixed'        => 'nilai kontrak',
    ][(string) $pricingType] ?? (string) $pricingType;
}

/**
 * Alasan sebuah draft TIDAK bisa dihapus langsung, atau null bila boleh.
 * $jenis: 'offer' (Surat Penawaran) atau 'skp' (SKP / SKS / Form Utilities).
 * Dipakai tombolnya di daftar dan draft_hapus(), supaya keduanya sepakat.
 */
function draft_tertahan(string $jenis, array $r): ?string
{
    if (($r['status'] ?? '') !== 'draft') return 'statusnya sudah bukan draft';
    if (!empty($r['signed_at']))          return 'sudah ditandatangani client';
    if ($jenis === 'offer')               return empty($r['skp_id']) ? null : 'sudah dibuatkan SKP';
    if (!empty($r['skp_no']))             return 'nomornya sudah terbit (' . $r['skp_no'] . ')';
    if ((int) ($r['revisi_ke'] ?? 0) > 0) return 'ini dokumen revisi, jejaknya harus utuh';
    if (!empty($r['sudah_income']))       return 'transaksinya sudah menyumbang ke laporan';
    return null;
}

/** Kolom untuk draft_tertahan(): draft lama yang transaksinya terlanjur tercatat di laporan. $s = alias skp_documents. */
function draft_income_sql(string $s = 's'): string
{
    return "($s.status = 'draft' AND EXISTS (SELECT 1 FROM transaction_allocations da WHERE da.transaction_id = $s.transaction_id AND da.amount <> 0)) sudah_income";
}

/**
 * Tombol Hapus untuk satu baris draft. $isi: pasangan [label, nilai] yang
 * tampil di dialognya, supaya jelas draft mana yang akan dihapus.
 */
function draft_tombol(string $rute, int $id, array $isi): string
{
    $isi = array_values(array_filter($isi, fn($x) => trim((string) $x[1]) !== ''));
    return '<button type="button" class="btn bahaya" data-draft="' . $id . '" data-rute="' . h($rute) . '" data-isi="'
         . h(json_encode($isi, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '">Hapus</button>';
}

/** Tombol Hapus untuk satu penawaran draft di daftar (laptop dan HP). */
function offer_draft_tombol(array $r): string
{
    return draft_tombol('offer_discard', (int) $r['id'], [
        ['Surat Penawaran', $r['offer_no'] ?: 'Draft #' . (int) $r['id']],
        ['Client', klien_teks($r['brand_name'], $r['company_name'])],
        ['Unit', unit_nama(($r['kode_paket'] ?? '') ?: ($r['master_code'] ?? ''), null, '')],
        ['Periode sewa', periode_teks($r['start_date'], $r['end_date'])],
        ['Nilai', money((float) ($r['override_amount'] ?: $r['total_calculated']))],
    ]);
}

/** Tombol Hapus untuk satu dokumen draft di daftar (laptop dan HP). */
function skp_draft_tombol(array $r): string
{
    $jenis = ['sks' => 'SKS Gudang', 'fu' => 'Form Utilities'][(string) ($r['doc_type'] ?? '')] ?? 'SKP';
    return draft_tombol('skp_discard', (int) $r['id'], [
        [$jenis, 'Draft #' . (int) $r['id']],
        ['Client', klien_teks($r['brand_name'], $r['company_name'])],
        ['Unit', unit_nama(($r['paket_kode'] ?? '') ?: ($r['master_code'] ?? ''), null, '')],
        ['Periode sewa', periode_teks($r['start_date'], $r['end_date'])],
        ['Ikut terhapus', !empty($r['transaction_id']) ? 'Transaksinya, belum masuk income' : ''],
    ]);
}

/** Dialog untuk semua draft_tombol() di halaman. $kembali: alamat daftar yang sedang dibuka. */
function draft_dialog(string $kembali): string
{
    return '<dialog class="dft-dialog" id="dlgDraft" aria-labelledby="dlgDraftJudul"><form method="post">'
         . '<input type="hidden" name="_csrf" value="' . csrf_token() . '"><input type="hidden" name="id">'
         . '<input type="hidden" name="kembali" value="' . h(ltrim($kembali, '?')) . '">'
         . '<h3 id="dlgDraftJudul">Hapus draft ini?</h3><ul></ul>'
         . '<p class="muted">Kalau salah hapus, Super Admin bisa memulihkannya dari Pengajuan Hapus Data, tab Riwayat.</p>'
         . '<footer><button type="button" class="btn light" data-tutup>Batal</button><button type="submit" class="btn warn">Hapus draft</button></footer></form></dialog>'
         . <<<'JS'
<script>
(function () {
    var d = document.getElementById('dlgDraft'), f = d.querySelector('form'), ul = d.querySelector('ul'), kirim = f.querySelector('[type=submit]');
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-draft]');
        if (!b) return;
        e.preventDefault();
        f.action = '?r=' + b.dataset.rute;
        f.elements.id.value = b.dataset.draft;
        ul.textContent = '';
        JSON.parse(b.dataset.isi).forEach(function (x) {
            var li = document.createElement('li'), k = document.createElement('span'), v = document.createElement('b');
            k.textContent = x[0]; v.textContent = x[1]; li.append(k, v); ul.append(li);
        });
        kirim.disabled = false;
        d.showModal();
    });
    f.addEventListener('submit', function () { setTimeout(function () { kirim.disabled = true; }); });
    d.querySelector('[data-tutup]').addEventListener('click', function () { d.close(); });
})();
</script>
JS;
}

/**
 * Kembali ke daftar tempat tombolnya ditekan, lengkap dengan saringan dan
 * nomor halamannya. $asal datang dari formulir, jadi hanya daftar yang dikenal
 * yang diterima; selain itu dipakai $bawaan.
 */
function daftar_kembali(string $asal, string $bawaan, array $params = []): never
{
    parse_str($asal, $q);
    $r = $q['r'] ?? '';
    if (!in_array($r, ['offers', 'm2_offers', 'skp', 'm2_skp', 'transactions'], true)) redirect_to($bawaan, $params);
    redirect_to($r, array_filter(array_intersect_key($q, array_flip(
        ['tab', 'status', 'module', 'q', 'page', 'giliran', 'search', 'pic', 'date_from', 'date_to', 'belum'])), 'is_string'));
}
