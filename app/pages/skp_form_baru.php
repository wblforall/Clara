<?php
/**
 * SKP, SKS Gudang, dan Form Utilities, tampilan baru: satu halaman, empat bagian.
 *
 * Yang berbeda dari tampilan lama hanya susunan, tulisan, dan pemeriksaannya.
 * Nama kolom yang dikirim, rumus (_skp_form_skrip(), skp_standalone_skrip(), dan
 * kawan-kawannya), panel persetujuan, serta proses simpannya (skp_save) tetap
 * satu untuk keduanya, jadi isian yang sama menghasilkan data yang sama persis.
 *
 * Dipanggil dari skp_form() dengan seluruh bahannya di $k.
 */
require_once dirname(__DIR__) . '/form_baru.php';

/** Satu kotak foto dokumen: sudah ada, dipakai lagi, atau masih harus diunggah. */
function _skp_fb_berkas(string $jenis, string $judul, bool $wajib, ?array $ada, ?array $lama, bool $bisa, string $batas): string
{
    $nama  = $ada ? trim((string) ($ada['original_name'] ?? '')) : trim((string) ($lama['original_name'] ?? ''));
    $tanda = $ada || $lama ? 'auto' : ($wajib ? 'wajib' : 'ops');
    $isi   = $ada
        ? '<b><a href="' . h(upload_url($ada['file_path'])) . '" target="_blank" rel="noopener">' . h($nama ?: 'Lihat berkasnya') . '</a></b><small>Sudah ada di dokumen ini</small>'
        : ($lama ? '<b>' . h($nama ?: 'Scan sebelumnya') . '</b><small>Dari dokumen client ini sebelumnya</small>'
                 : '<b>' . ($bisa ? 'Pilih foto atau PDF' : 'Belum ada') . '</b><small>' . ($bisa ? 'Paling besar ' . h($batas) : 'Tidak diunggah') . '</small>');
    return '<div class="fb-f fb-up" data-f="att_' . $jenis . '" data-s="' . $tanda . '" data-ada="' . ($ada ? '1' : '') . '">'
        . '<div class="fb-lb"><label for="att_' . $jenis . '">' . h($judul) . '</label>'
        . fb_i($judul, $wajib
            ? 'Wajib ada sebelum dikirim ke atasan. Untuk client yang pernah dibuatkan dokumen, scan lamanya otomatis dipakai lagi.'
            : 'Boleh dikosongkan. Yang diterima foto JPG, PNG, WEBP, atau PDF.')
        . fb_tanda($tanda) . '</div>'
        . '<div class="fb-bk' . ($ada || $lama ? ' ada' : '') . ($bisa ? '' : ' kunci') . '">' . fb_ikon($ada || $lama ? 'berkas' : 'unggah', 24) . '<span>' . $isi . '</span>'
        . ($bisa ? '<u>' . ($ada || $lama ? 'Ganti' : 'Pilih') . '</u><input type="file" name="att_' . $jenis . '" id="att_' . $jenis . '"'
            . ' accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf">' : '') . '</div>'
        . ($lama && $bisa ? '<label class="fb-ck"><input type="checkbox" name="reuse_' . $jenis . '" value="1" checked><i>' . fb_ikon('ok', 16) . '</i><b>Pakai lagi berkas ini</b></label>' : '')
        . '<p class="fb-pe" hidden></p></div>';
}

/** "12 Nov 2026 pukul 09.36" */
function _skp_fb_waktu(?string $t): string
{
    $w = $t ? strtotime($t) : false;
    return $w ? tgl_teks($t) . ' pukul ' . date('H.i', $w) : '-';
}

/** Dua atau tiga pilihan berdampingan. Nilainya disimpan di kotak tersembunyi. */
function _skp_fb_pil(string $judul, string $nama, array $pilihan, string $kini, string $mati, array $o = []): string
{
    $t = '';
    foreach ($pilihan as $nilai => $teks) {
        $t .= '<button type="button" role="radio" data-nilai="' . h((string) $nilai) . '" aria-checked="' . ((string) $nilai === $kini ? 'true' : 'false') . '"' . $mati . '><i></i><span>' . $teks . '</span></button>';
    }
    return '<div class="fb-f lebar fb-pl" data-f="' . h($nama) . '" data-s="pilih"><div class="fb-lb"><label id="lb-' . h($nama) . '">' . h($judul) . '</label>' . fb_i($judul, (string) ($o['i'] ?? '')) . '</div>'
        . '<div class="fb-pil" role="radiogroup" aria-labelledby="lb-' . h($nama) . '" data-kotak="' . h($o['id'] ?? $nama) . '">' . $t . '</div>'
        . '<input type="hidden" name="' . h($nama) . '" id="' . h($o['id'] ?? $nama) . '" value="' . h($kini) . '"' . $mati . '></div>';
}

/**
 * Isi saklar "Harga bertahap" di dokumen gudang. Yang diketik cukup satu dari
 * diskon, harga per m², atau harga per bulan; dua lainnya dihitung di layar oleh
 * form-baru-skp.js dan sekali lagi di server oleh skp_tahap_hitung().
 */
function _skp_fb_tahap(array $detail, array $src, string $mati): string
{
    $rp    = fn($n) => (float) $n > 0 ? number_format((float) $n, 0, ',', '.') : '';
    $kali  = fn($n) => (float) $n > 0 ? angka($n) : '';
    $tahap = (array) ($detail['tahap'] ?? []);
    $baris = array_values((array) ($tahap['daftar'] ?? [])) ?: [[], []];
    $label = array_column((array) ($src['tahap']['tahap'] ?? []), 'label');
    $kotak = fn(string $jdl, string $isi) => '<td data-j="' . $jdl . '"><div class="fb-in">' . $isi . '</div></td>';
    $tr = '';
    foreach ($baris as $i => $t) {
        $n = 'tahap[' . $i . ']';
        $sampai = (int) ($t['sampai'] ?? 0);
        $tr .= '<tr><td data-j="Masa"><div class="fb-in ada-ic"><select name="' . $n . '[sampai]" class="th-sampai" aria-label="Masa tahap ini" data-mau="' . $sampai . '"' . $mati . '><option value="' . $sampai . '">' . h($label[$i] ?? 'Isi tanggalnya dulu') . '</option></select><u>' . fb_ikon('bawah', 19) . '</u></div>'
            . '<small class="th-tgl"></small><input type="hidden" name="' . $n . '[dasar]" class="th-dasar" value="' . h($t['dasar'] ?? 'diskon') . '"></td>'
            . $kotak('Diskon', '<input type="text" inputmode="decimal" name="' . $n . '[diskon]" class="th-diskon" placeholder="0" aria-label="Diskon" value="' . h($kali($t['diskon'] ?? 0)) . '"' . $mati . '><b class="suf">%</b>')
            . $kotak('Harga per m²', '<b class="pre">Rp</b><input type="text" inputmode="numeric" name="' . $n . '[m2]" class="rp-input th-m2" placeholder="0" aria-label="Harga per m² per bulan setelah diskon" value="' . h($rp($t['m2'] ?? 0)) . '"' . $mati . '>')
            . $kotak('Harga per bulan', '<b class="pre">Rp</b><input type="text" inputmode="numeric" name="' . $n . '[bulan]" class="rp-input th-bulan" placeholder="0" aria-label="Harga per bulan" value="' . h($rp($t['bulan'] ?? 0)) . '"' . $mati . '>')
            . '<td class="hps">' . ($mati === '' ? '<button type="button" class="fb-hps th-hapus" aria-label="Hapus tahap ini">' . fb_ikon('buang', 21) . '<span>Hapus tahap ini</span></button>' : '') . '</td></tr>';
    }
    $catat = (string) ($tahap['catat_mulai'] ?? '');
    return '<div class="fb-grid">'
        . fb_f('Harga awal per m²', '<input type="text" inputmode="numeric" class="rp-input" id="tahap_publish" placeholder="0" value="' . h($rp($detail['rows'][0]['harga_m2'] ?? 0)) . '"' . $mati . '>',
            ['k' => 'tahap_publish', 'untuk' => 'tahap_publish', 's' => 'auto', 'pre' => 'Rp', 'suf' => '/ bulan', 'i' => 'Harga sebelum diskon. Terisi dari data gudang, boleh diubah. Tercetak di kolom Harga / m² / bulan.'])
        . fb_f('Luas', '<input type="text" id="tahap_luas" readonly tabindex="-1" placeholder="0" value="">', ['k' => 'tahap_luas', 's' => 'hitung', 'suf' => 'm²', 'i' => 'Diambil dari Rincian yang tercetak di surat.'])
        . '</div><div class="fb-psn tahu" id="fb-tahap-banyak" hidden></div>'
        . '<table class="fb-tb" id="tahap-tabel"><thead><tr><th style="width:26%">Masa</th><th style="width:15%">Diskon</th><th style="width:23%">Harga per m²<em>Setelah diskon</em></th><th>Harga per bulan</th><th style="width:44px"></th></tr></thead><tbody>' . $tr . '</tbody></table>'
        . ($mati === '' ? '<button type="button" class="fb-b3" id="tahap-tambah">' . fb_ikon('plus', 20) . 'Tambah tahap</button>' : '')
        . '<div class="fb-psn" id="fb-tahap" hidden></div>'
        . '<div class="fb-grid">'
        . fb_f('Income dicatat mulai', '<select name="tahap_catat_mulai" id="tahap_catat_mulai" data-tangan="' . ($catat !== '' ? '1' : '') . '"' . $mati . '><option value="' . h($catat) . '">' . h($catat !== '' ? skp_tgl($catat) : 'Dari awal sewa') . '</option></select>',
            ['k' => 'tahap_catat_mulai', 'untuk' => 'tahap_catat_mulai', 's' => 'auto', 'w' => 'lebar', 'ic' => 'bawah', 'bwh' => '', 'i' => 'Untuk surat yang masa sewanya sudah berjalan. Bulan yang sudah tercatat di transaksi lain tidak dicatat lagi, sedangkan suratnya tetap menyebut masa sewa yang utuh.'])
        . '</div>';
}

function skp_form_tampil_baru(array $k): void
{
    $pendek = skp_doc_short((string) $k['docType']);
    $judul  = (!empty($k['skp']['id']) ? ($k['editable'] ? 'Ubah' : 'Lihat') : 'Buat') . ' ' . $pendek;

    fb_layout($judul, function ($flash) use ($k, $judul, $pendek) {
        extract($k);
        $gudang = $docType === 'sks';
        $media  = $docType === 'fu';
        $mati   = $editable ? '' : ' disabled';
        $rp     = fn($n) => (float) $n > 0 ? number_format((float) $n, 0, ',', '.') : '';
        $isian  = fn(string $nama, string $nilai, string $attr = '') => '<input type="text" name="' . $nama . '" id="' . trim(preg_replace('/\W+/', '_', $nama), '_') . '" value="' . $nilai . '"' . $attr . $mati . '>';
        $rupiah = fn(string $nama, $nilai, string $kelas = '', string $attr = '') => '<input type="text" inputmode="numeric" class="rp-input' . ($kelas !== '' ? ' ' . $kelas : '') . '" name="' . $nama . '" id="' . trim(preg_replace('/\W+/', '_', $nama), '_') . '" placeholder="0" value="' . h($rp($nilai)) . '"' . $attr . $mati . '>';
        $centang = fn(string $nama, bool $on, string $attr = '') => '<input type="checkbox" name="' . $nama . '" value="1"' . ($on ? ' checked' : '') . $mati . $attr . '>';
        $opsi   = function (array $daftar, string $kini): string {
            $o = '';
            foreach ($daftar as $nilai => $label) $o .= '<option value="' . h((string) $nilai) . '"' . ((string) $nilai === $kini ? ' selected' : '') . '>' . h($label) . '</option>';
            return $o;
        };
        $tgl = function (string $t): string {
            $w = strtotime($t);
            return $t === '' || !$w ? '-' : (int) date('j', $w) . ' ' . ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][(int) date('n', $w) - 1] . ' ' . date('Y', $w);
        };
        $isi = fn(string $kol) => (string) ($src[$kol] ?? '');

        $status   = (string) ($skp['status'] ?? '');
        $picDok   = $isi('pic_name');
        $namaUnit = skp_pilih_isi($src['location_name'] ?? '', $src['master_code'] ?? '', '-');
        $daftar   = $standalone ? skp_standalone_data($pdo, $pid, $modKind, $src) : [];
        $statusSewa = (string) ($skp['status_sewa'] ?? (($isRenew || (!empty($src['renewal_status']) && $src['renewal_status'] !== 'none')) ? 'Perpanjangan' : 'Baru'));

        $keDaftar = $standalone || $sumberHilang;
        $kembali  = $keDaftar ? '?r=skp' : ($offerId ? '?r=offer_form&id=' . (int) $offerId : '?r=allocation_detail&id=' . (int) $trxId);
        $prevQ    = !empty($skp['id']) ? 'id=' . (int) $skp['id'] : ($offerId ? 'offer_id=' . (int) $offerId : ($trxId ? 'transaction_id=' . (int) $trxId : 'module=' . h($modKind)));
        $tambahan = '<span class="fb-no">' . h(!empty($skp['skp_no']) ? (string) $skp['skp_no'] : $docLabel)
            . ((int) ($skp['revisi_ke'] ?? 0) > 0 ? ' <small>Revisi ke-' . (int) $skp['revisi_ke'] . '</small>' : '') . '</span>'
            . ($keDaftar ? '' : '<a class="fb-b2 kcl" href="?r=skp">Daftar dokumen</a>');

        // Data yang di formulir ini hanya tampil, dibutuhkan jendela konfirmasi
        // lama. Jendela itu mengambil alih kalau bagian Periksa gagal berjalan.
        $konf = [
            'client_id' => (int) ($src['client_id'] ?? 0), 'client' => $isi('company_name'), 'pic' => $picDok, 'unit' => $isi('master_code'),
            'kode' => $komponenPaket ? implode('|', array_filter(array_column($komponenPaket, 'kode'))) : $isi('master_code'),
            'paket' => max(count($komponenPaket ?: []), $lokasiPaket > 1 ? (int) $lokasiPaket : 0),
            'mulai' => $isi('start_date'), 'selesai' => $isi('end_date'),
            'tipe' => $isi('pricing_type'), 'tipe_label' => clara_satuan_harga($isi('pricing_type')),
            'tarif' => (float) ($src['unit_rate'] ?? 0), 'total' => (float) $total, 'listrik' => (float) $listrikAll,
        ];
        // Tarif hanya bisa diubah kalau dokumennya tidak berasal dari Surat
        // Penawaran: di sana harganya sudah disetujui client.
        $bisaTarif  = $editable && ($ubahPeriode || $standalone);
        $batasBerkas = str_replace(',0 ', ' ', $batasUnggahMb);
        $batasKirim = trim((string) ini_get('post_max_size'));
        $batasKirim = (int) $batasKirim * (['g' => 1073741824, 'm' => 1048576, 'k' => 1024][strtolower(substr($batasKirim, -1))] ?? 1);
        $bahan = $konf + [
            'id' => (int) ($skp['id'] ?? 0), 'bisa' => $editable, 'doc' => $docType, 'mandiri' => $standalone, 'modul' => skp_doc_module($docType),
            'ubahPeriode' => (bool) $ubahPeriode, 'offerId' => (int) $offerId, 'trxId' => (int) $trxId, 'penawaran' => $isi('offer_no'),
            'lokasi' => $komponenPaket ? implode(', ', array_column($komponenPaket, 'nama')) : $namaUnit, 'kodeUnit' => $isi('master_code'), 'usaha' => $isi('business_type'),
            'luas' => (float) ($komponenPaket ? $luasPaket : $area), 'bulan' => max(1, (int) $scBulan), 'hari' => (int) $days,
            // Bahan hitungan sewa, sama dengan yang dibaca AllocationService.
            'luasHitung' => (float) ($src['area_sqm'] ?? 0), 'jumlah' => (float) ($src['quantity'] ?? 1), 'slot' => (float) ($src['slots'] ?? 1),
            'bulanKontrak' => (int) ($src['contract_months'] ?? 0), 'prorata' => !empty($src['prorata_kalender']), 'pengali' => (float) clara_pengali_harga($src),
            'publish' => (float) ($defPublish > 0 ? $defPublish : ($src['unit_rate'] ?? 0)), 'bisaTarif' => $bisaTarif, 'lokasiListrik' => (int) $lokasiPaket,
            'totalKini' => (float) $total, 'nego' => (int) $tampilTotalManual, 'acuan' => (int) round($nilaiAcuan),
            // Yang terisi sendiri dari data client dan kontaknya.
            'oto' => ['cp_name' => $isi('cp_name'), 'phone_pj' => $isi('cp_phone'), 'ktp_pj' => $isi('client_ktp'), 'npwp_no' => $isi('npwp'), 'siup_no' => $isi('siup'), 'produk' => $isi('brand_name')],
            // Kiriman yang melewati batas server sampai dalam keadaan kosong,
            // jadi ukuran berkasnya ditahan sebelum berangkat.
            'batas' => _skp_batas_unggah(), 'batasTeks' => $batasBerkas, 'batasSemua' => (int) ($batasKirim * 0.95),
            'kotor' => !empty($draftSesi),
        ];
        // Harga bertahap hanya bisa diatur di dokumen gudang yang harganya diisi
        // di formulir ini. Dari Surat Penawaran, harganya sudah disepakati di sana.
        $bisaTahap = $gudang && ($standalone || $ubahPeriode || skp_tahap_aktif($detail));
        if ($bisaTahap) {
            $m2 = $pdo->prepare("SELECT code, monthly_rate FROM master_gudang WHERE property_id = ? AND monthly_rate > 0");
            $m2->execute([$pid]);
            $bahan['m2Gudang'] = array_map('intval', $m2->fetchAll(PDO::FETCH_KEY_PAIR));
            foreach (['biasa' => '', 'bertahap' => 'bertahap'] as $jenis => $tipe) {
                $bahan['ketTpl'][$jenis] = array_values(skp_template($pdo, $pid, 'gudang', $tipe)['extra']['keterangan_default'] ?? []);
            }
        }
        $nav = $gudang ? ['Gudang dan tanggal', 'Gudang', 'Harga', 'Harga'] : ($media ? ['Acara dan tanggal', 'Acara', 'Layanan dan harga', 'Layanan'] : ['Lokasi dan tanggal', 'Lokasi', 'Harga', 'Harga']);
        ?>
        <form class="fb no-mobile-cards<?= $editable ? '' : ' baca' ?>" method="post" action="?r=skp_save" id="skp-form" enctype="multipart/form-data" autocomplete="off" data-mode="<?= $komponenPaket ? 'paket' : 'satu' ?>"
              data-konf="<?= h(json_encode($konf, JSON_UNESCAPED_UNICODE)) ?>">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="id" value="<?= (int) ($skp['id'] ?? 0) ?>">
            <input type="hidden" name="transaction_id" value="<?= (int) $trxId ?>">
            <input type="hidden" name="offer_id" value="<?= (int) $offerId ?>">
            <input type="hidden" name="doc_type" value="<?= h($docType) ?>">
            <?php if ($standalone): ?><input type="hidden" name="standalone" value="1"><input type="hidden" name="module" value="<?= h($modKind) ?>"><?php endif; ?>
            <?php /* save atau submit. Lewat kotak ini, bukan nama tombolnya: penahan
                     kirim ganda mematikan tombol sehingga namanya tidak ikut terkirim. */ ?>
            <input type="hidden" name="action" id="skp-action" value="save">

            <?= fb_kepala($judul, $kembali, $keDaftar ? 'Daftar dokumen' : ($offerId ? 'Kembali ke penawaran' : 'Kembali ke transaksi'), $tambahan) ?>
            <?= fb_nav([['Penyewa', 'Penyewa'], [$nav[0], $nav[1]], [$nav[2], $nav[3]], ['Periksa dan kirim', 'Periksa']]) ?>

            <main class="fb-main">
            <div class="fb-isi">
                <?php
                if ($flash) echo fb_psn(!empty($draftSesi) ? 'salah' : 'tahu', h($flash), 'id="fb-kilat"');

                // ── Keadaan dokumennya ──
                if ($terhapus) {
                    $oleh = trim((string) ($skp['deleted_by'] ?? ''));
                    $jalan = $skpGanti ? '<a href="?r=skp_form&amp;id=' . (int) $skpGanti . '">Buka ' . h($pendek) . ' yang berlaku</a>'
                        : (!$sumberHilang && ($offerId || $trxId) ? '<a href="?r=skp_form&amp;' . ($offerId ? 'offer_id=' . (int) $offerId : 'transaction_id=' . (int) $trxId) . '">Buat ' . h($pendek) . ' baru</a>' : '');
                    if (in_array($status, ['approved', 'signed'], true)) $jalan .= ($jalan !== '' ? ' &middot; ' : '') . '<a href="?r=skp_print&amp;id=' . (int) $skp['id'] . '" target="_blank" rel="noopener">Lihat suratnya</a>';
                    echo fb_psn('salah', '<b>Dokumen ini sudah ' . ($oleh === '' ? 'dibuang' : 'dihapus') . '</b> pada ' . h(date('d/m/Y H:i', strtotime((string) $skp['deleted_at']))) . ($oleh !== '' ? ' oleh ' . h($oleh) : '')
                        . '. Isinya hanya bisa dibaca, tidak ada di daftar, dan tidak bisa dikirim atau disetujui.' . ($jalan !== '' ? '<br>' . $jalan : ''));
                } elseif ($sumberHilang) {
                    echo fb_psn('kurang', '<b>Transaksi atau penawaran asalnya sudah tidak ada.</b> ' . (in_array($status, ['draft', 'rejected'], true)
                        ? 'Dokumen ini hanya bisa dibaca. Kalau masih perlu, buat dokumen baru.'
                        : 'Dokumennya tetap bisa dibaca, diparaf, dan dicetak dari datanya sendiri. Yang tidak bisa hanya menghitung ulang dari sumbernya.'));
                }
                if ($skp && $status === 'draft' && (int) ($skp['revisi_ke'] ?? 0) > 0) {
                    $rv  = $revRiwayat[0] ?? null;
                    $sah = $rv && ($rv['status'] ?? '') === 'approved'
                        ? ' Disetujui ' . h($rv['decided_by'] ?: '-') . (($rv['decided_role'] ?? '') !== '' ? ' (' . h($rv['decided_role']) . ')' : '') . ', ' . _skp_fb_waktu($rv['decided_at'] ?? null) . '.' : '';
                    echo fb_psn('kurang', '<b>Dibuka kembali untuk revisi ke-' . (int) $skp['revisi_ke'] . '.</b>' . $sah . ' Alasan: ' . h($rv['alasan'] ?? ($skp['reject_note'] ?? '-'))
                        . '<br>Nomornya tetap <b>' . h($skp['skp_no'] ?: '-') . '</b>. ' . ($editable
                            ? 'Perbaiki, lalu kirim lagi. Alurnya dimulai dari tahap pertama, dan tautan tanda tangan baru terbit setelah disetujui lagi.'
                            : 'Hanya PIC dokumen ini yang bisa memperbaikinya.'));
                }
                if ($skp && $status === 'rejected') {
                    // Siapa yang mengembalikan dan dari tahap mana, dibaca dari jejaknya.
                    $tlk = null;
                    foreach (array_reverse($alurJejak) as $j) if (in_array($j['action'] ?? '', ['tolak', 'batal'], true)) { $tlk = $j; break; }
                    $oleh = $tlk ? ' oleh ' . h($tlk['approver_name'] ?: '-') . (($tlk['role_name'] ?? '') !== '' ? ' (' . h($tlk['role_name']) . ')' : '')
                        . (($tlk['created_at'] ?? '') !== '' ? ', ' . _skp_fb_waktu($tlk['created_at']) : '') : '';
                    echo fb_psn($dibatalkan ? 'salah' : 'kurang', '<b>' . ($dibatalkan ? 'Kesepakatan dibatalkan' : 'Dikembalikan untuk diperbaiki') . $oleh . '.</b><br>Catatan: ' . h($skp['reject_note'] ?? '-') . '<br>'
                        . ($dibatalkan ? 'Dokumen ini tidak bisa diperbaiki lagi, transaksinya ikut dibatalkan. Kalau ternyata jadi, buat dokumen baru.'
                            : ($editable ? 'Perbaiki, lalu kirim lagi. Alurnya dimulai dari tahap pertama.' : ($sumberHilang ? 'Dokumen ini tidak bisa diperbaiki lagi.' : 'Hanya PIC dokumen ini yang bisa memperbaikinya.'))));
                }
                if ($skp && !$editable && !$terhapus) {
                    $ke = fn(string $t) => '<a href="#fb-proses">' . $t . '</a>';
                    if ($status === 'submitted' && $alurBoleh && !$alurWakil) {
                        echo fb_psn('tunggu', '<b>Menunggu keputusan Anda.</b> Baca isinya, lalu ' . $ke(($alurAkhir ? 'setujui' : 'paraf') . ' atau kembalikan di bawah') . '.');
                    } elseif ($status === 'submitted') {
                        echo fb_psn('tunggu', '<b>Sudah dikirim' . ($alurTunggu ? ', menunggu ' . h(implode(', ', (array) $alurTunggu)) : '') . '.</b> Isinya terkunci. ' . $ke('Lihat alur persetujuannya') . '.');
                    } elseif ($status === 'approved') {
                        echo fb_psn('kunci', '<b>Sudah disetujui,</b> jadi isinya terkunci. ' . $ke('Buka surat, tanda tangan client, dan permintaan revisi') . '.');
                    } elseif ($status === 'signed') {
                        echo fb_psn('kunci', '<b>Sudah ditandatangani client,</b> jadi isinya terkunci. ' . $ke('Buka suratnya') . '.');
                    } elseif ($status === 'draft' && (int) ($skp['revisi_ke'] ?? 0) === 0 && !$sumberHilang) {
                        echo fb_psn('kunci', '<b>Hanya PIC dokumen ini yang bisa mengubahnya.</b> Isinya tetap bisa dibaca.');
                    }
                }

                // ── 1. Penyewa ─────────────────────────────────────────────
                echo fb_bagian_buka(1, 'Penyewa');
                $adaKtp  = trim($isi('client_ktp')) !== '';
                $adaNpwp = trim($isi('npwp')) !== '';
                $simpan  = fn(bool $ada) => $ada ? 'Diambil dari data client.' : 'Belum ada di data client. Cukup diisi sekali, sesudah itu tersimpan sendiri.';
                $identitas = fb_f('Penanggung jawab', $isian('cp_name', $val('cp_name', $src['cp_name'] ?? ''), ' placeholder="Nama lengkap"'),
                        ['k' => 'cp_name', 'untuk' => 'cp_name', 's' => 'auto', 'i' => 'Orang yang menandatangani dari pihak client. Tercetak di surat.'])
                    . fb_f('Nomor telepon', $isian('phone_pj', $val('phone_pj', $src['cp_phone'] ?? ''), ' placeholder="08" inputmode="tel"'),
                        ['k' => 'phone_pj', 'untuk' => 'phone_pj', 's' => 'auto', 'i' => 'Terisi dari contact person client. Boleh diubah.'])
                    . fb_f('Nomor KTP', $isian('ktp_pj', $val('ktp_pj', $src['client_ktp'] ?? ''), ' placeholder="16 angka" inputmode="numeric"'),
                        ['k' => 'ktp_pj', 'untuk' => 'ktp_pj', 's' => 'wajib', 'bwh' => '', 'i' => 'KTP penanggung jawab. ' . $simpan($adaKtp)])
                    . fb_f('Nomor NPWP', $isian('npwp_no', $val('npwp_no', $src['npwp'] ?? ''), ' placeholder="15 atau 16 angka" inputmode="numeric"'),
                        ['k' => 'npwp_no', 'untuk' => 'npwp_no', 's' => 'wajib', 'bwh' => '', 'i' => $simpan($adaNpwp)])
                    . fb_f('Nomor SIUP', $isian('siup_no', $val('siup_no', $src['siup'] ?? ''), ' placeholder="Tidak ada"'),
                        ['k' => 'siup_no', 'untuk' => 'siup_no', 's' => 'ops', 'i' => 'Kalau diisi, ikut tersimpan ke data client.']);
                if ($standalone) {
                    $cari = fn(string $id, string $nama, string $label, string $nilai, string $contoh) => $editable
                        ? '<input type="text" id="s-' . $id . '-cari" autocomplete="off" placeholder="' . $contoh . '" value="' . h($label) . '"><input type="hidden" name="' . $nama . '" id="s-' . ($id === 'kontak' ? 'contact' : $id) . '" value="' . h($nilai) . '"><div id="s-' . $id . '-drop" class="fb-sr" style="display:none"></div>'
                        : '<input type="text" value="' . h($label) . '" disabled>';
                    $kotakPic = $picKunci !== null
                        ? '<input type="text" id="s_pic_tampil" value="' . h($picKunci) . '" readonly tabindex="-1"><input type="hidden" name="s_pic_name" id="s_pic_name" value="' . h($picKunci) . '">'
                        : '<select name="s_pic_name" id="s_pic_name"' . $mati . '><option value="">Pilih PIC</option>' . $opsi(array_combine($daftar['pics'], $daftar['pics']), $picDok)
                            . ($picDok !== '' && !in_array($picDok, $daftar['pics'], true) ? '<option value="' . h($picDok) . '" selected>' . h($picDok) . ' (tidak aktif)</option>' : '') . '</select>';
                    echo fb_g('Siapa penyewanya?',
                        fb_f('Client / Perusahaan', $cari('client', 's_client_id', $daftar['lblClient'], (string) ((int) $src['client_id'] ?: ''), 'Ketik nama client'),
                            ['k' => 's_client_id', 'untuk' => 's-client-cari', 's' => 'wajib', 'ic' => 'cari', 'w' => 'lebar', 'i' => 'Ketik nama perusahaan atau brand, lalu pilih dari daftar. Alamat, KTP, NPWP, dan produknya terisi sendiri.'])
                        . fb_bc([['Nama perusahaan', $isi('company_name'), 'idn-company'], ['Alamat', $isi('address'), 'idn-address', 'dua'], ['Jenis usaha', $isi('business_type'), 'spec-usaha']], 'lebar', 'id="skp-bc-client"')
                        . fb_f('Contact person', $cari('kontak', 's_contact_id', $daftar['lblKontak'], (string) ((int) $src['contact_id'] ?: ''), 'Ketik nama kontak'),
                            ['k' => 's_contact_id', 'untuk' => 's-kontak-cari', 's' => 'ops', 'ic' => 'cari', 'i' => 'Kontak yang tersimpan di data client. Kalau dipilih, nama penanggung jawab dan teleponnya terisi sendiri.'])
                        . fb_f('PIC Sales', $kotakPic, ['k' => 's_pic_name', 'untuk' => 's_pic_name', 's' => 'auto', 'ic' => $picKunci !== null ? 'kunci' : 'bawah',
                            'i' => $picKunci !== null ? 'Mengikuti akun yang sedang masuk. Dokumen lama tetap memakai PIC yang sudah tersimpan.' : 'Income dokumen ini tercatat atas nama PIC ini.'])
                        . $identitas, ['id' => 'skp-penyewa']);
                } else {
                    echo fb_g('Data penyewa', fb_bc([['Nama perusahaan', $isi('company_name')], ['Alamat', $isi('address'), '', 'dua'], ['PIC Sales', $picDok]]) . $identitas,
                        ['id' => 'skp-penyewa', 'i' => 'Nama dan alamat mengikuti data client. Kalau salah, betulkan di Master Client.']);
                }
                $kotakProduk = fb_f('Produk', $isian('produk', $val('produk', $src['brand_name'] ?? ''), ' placeholder="Nama brand client"'),
                    ['k' => 'produk', 'untuk' => 'produk', 's' => 'auto', 'i' => 'Terisi dari brand client. Tercetak di surat, jadi pastikan namanya benar.']);
                if ($gudang) {
                    echo '<input type="hidden" name="d_ket_tpl" value="' . h(json_encode($detail['ket_tpl'] ?? [], JSON_UNESCAPED_UNICODE)) . '">';
                    echo fb_g('Toko penyewa',
                        fb_f('Nama toko', $isian('d_nama_toko', h($detail['nama_toko'] ?? ''), ' placeholder="Nama toko di mall"'), ['k' => 'd_nama_toko', 'untuk' => 'd_nama_toko', 's' => 'ops'])
                        . fb_f('Lokasi toko', $isian('d_lokasi_tenant', h($detail['lokasi_tenant'] ?? ''), ' placeholder="P5 Pentacity"'), ['k' => 'd_lokasi_tenant', 'untuk' => 'd_lokasi_tenant', 's' => 'ops', 'i' => 'Lantai dan unit tokonya, bukan gudangnya.'])
                        . fb_f('Jenis usaha di surat', $isian('d_jenis_usaha', h($detail['jenis_usaha'] ?? ''), ' placeholder="Makanan"'), ['k' => 'd_jenis_usaha', 'untuk' => 'd_jenis_usaha', 's' => 'ops'])
                        . $kotakProduk, ['id' => 'skp-toko']);
                }
                $foto = '';
                foreach (['ktp' => 'Scan KTP', 'npwp' => 'Scan NPWP', 'siup' => 'Scan SIUP', 'pengajuan' => 'Surat pengajuan'] as $jenis => $teks) {
                    $foto .= _skp_fb_berkas($jenis, $teks, in_array($jenis, ['ktp', 'npwp'], true), $atts[$jenis] ?? null, empty($atts[$jenis]) && $editable ? ($reuse[$jenis] ?? null) : null, $editable, $batasBerkas);
                }
                echo fb_g('Foto dokumen', $foto
                    . '<div class="fb-f fb-up"><div class="fb-lb"><label>Surat Penawaran</label></div><div class="fb-bk kunci">' . fb_ikon('berkas', 24) . '<span><b style="color:inherit">'
                    . ($offerId ? 'Dilampirkan sendiri oleh CLARA' : 'Tidak ada') . '</b><small>' . ($offerId ? 'PDF dari penawaran' . ($isi('offer_no') !== '' ? ' ' . h($isi('offer_no')) : '') : 'Dokumen ini tidak lewat Surat Penawaran') . '</small></span></div></div>',
                    ['id' => 'skp-foto', 'i' => 'Bukti transfer tidak diunggah di sini. Tempatnya di Permintaan Kontrak, sebelum berkasnya dikirim ke Legal.']);
                echo '</section>';

                // ── 2. Lokasi dan tanggal ──────────────────────────────────
                echo fb_bagian_buka(2, $nav[0]);
                $kotakStatus  = _skp_fb_pil('Status sewa', 'status_sewa', ['Baru' => 'Baru', 'Perpanjangan' => 'Perpanjangan'], $statusSewa === 'Perpanjangan' ? 'Perpanjangan' : 'Baru', $mati);
                $kotakSeating = $media ? '' : fb_f('Luas seating area', $isian('seating_area', $val('seating_area'), ' placeholder="Tidak ada" inputmode="decimal"'),
                    ['k' => 'seating_area', 'untuk' => 'seating_area', 's' => 'ops', 'suf' => 'm²', 'i' => 'Isi hanya kalau client memakai area duduk di luar luas sewanya.']);
                $belumDaftar = !$komponenPaket && skp_pilih_isi($src['location_name'] ?? '') === '' && $isi('master_code') !== ''
                    ? fb_psn('kurang', 'Unit <b>' . h($isi('master_code')) . '</b> belum terdaftar di data unit, jadi nama dan luasnya belum terisi.' . ($gudang ? ' Lokasi yang tercetak di surat diisi di kotak Lokasi gudang di surat.' : ''), 'data-belum-daftar') : '';
                $terbalik = _skp_masa_terbalik($isi('start_date'), $isi('end_date'));
                if ($terbalik && !$editable) echo fb_psn('salah', '<b>Masa sewanya terbalik.</b> Tanggal selesai (' . h($tgl($isi('end_date'))) . ') lebih awal dari tanggal mulai (' . h($tgl($isi('start_date'))) . '), jadi nilainya tidak bisa dihitung.'
                    . ($status === 'submitted' ? ' Minta pemeriksa mengembalikannya dulu supaya bisa diperbaiki.' : ''));

                $lokasiGudang  = $gudang ? fb_f('Lokasi gudang di surat', $isian('d_lokasi_gudang', h($detail['lokasi_gudang'] ?? ''), ' placeholder="P5 B13"'),
                    ['k' => 'd_lokasi_gudang', 'untuk' => 'd_lokasi_gudang', 's' => 'auto', 'i' => 'Tempat gudangnya, seperti yang tercetak di surat. Terisi dari data gudang, boleh diubah.']) : '';
                $lokasiAcara   = $media ? fb_f('Nama acara', $isian('d_nama_event', h($detail['nama_event'] ?? ''), ' placeholder="Event BYD"'),
                        ['k' => 'd_nama_event', 'untuk' => 'd_nama_event', 's' => 'ops', 'i' => 'Tercetak di surat, tepat di bawah Tanggal Pemakaian.'])
                    . fb_f('Lokasi kegiatan di surat', $isian('d_lokasi_kegiatan', h(clara_gabung_lokasi($detail['lokasi_kegiatan'] ?? '')), ' placeholder="Mengikuti titik media"'),
                        ['k' => 'd_lokasi_kegiatan', 'untuk' => 'd_lokasi_kegiatan', 's' => 'auto', 'i' => 'Mengikuti titik media yang dipilih. Boleh ditulis lain.']) : '';
                $tanggalAcara  = $media ? fb_f('Tanggal pemakaian di surat', $isian('d_tanggal_pemakaian', h($detail['tanggal_pemakaian'] ?? ''), ' placeholder="Mengikuti tanggal sewa"'),
                    ['k' => 'd_tanggal_pemakaian', 'untuk' => 'd_tanggal_pemakaian', 's' => 'auto', 'w' => 'lebar', 'i' => 'Mengikuti tanggal sewa. Boleh ditulis lain, misalnya kalau hanya dipakai akhir pekan.']) : '';

                if ($standalone) {
                    $luasTeks = $media ? null : ['Luas', angka($area) . ' m²', 'spec-luas'];
                    echo fb_g($gudang ? 'Gudang mana yang disewa?' : 'Titik media dan acaranya',
                        fb_f($gudang ? 'Unit gudang' : 'Titik media', $cari('unit', 's_master_code', $daftar['lblUnit'] ?: $isi('master_code'), $isi('master_code'), 'Ketik kode atau nama'),
                            ['k' => 's_master_code', 'untuk' => 's-unit-cari', 's' => 'wajib', 'ic' => 'cari', 'w' => 'lebar', 'i' => 'Ketik, lalu pilih dari daftar. Harganya terisi dari data ' . ($gudang ? 'gudang' : 'media') . '.'])
                        . '<div class="lebar fb-psn" id="fb-cek-lokasi" hidden></div>' . ($belumDaftar !== '' ? '<div class="lebar">' . $belumDaftar . '</div>' : '')
                        . fb_bc([['Lokasi', $namaUnit, 'spec-lokasi'], ['Lantai', skp_pilih_isi($src['floor'] ?? '', '-'), 'spec-lantai'], $luasTeks])
                        . $lokasiGudang . $lokasiAcara . $kotakSeating . ($media ? $kotakProduk : ''), ['id' => 'skp-lokasi']);
                    $tombolLama = '';
                    if ($gudang) foreach ([1 => '1 bulan', 3 => '3 bulan', 6 => '6 bulan', 12 => '1 tahun', 36 => '3 tahun', 60 => '5 tahun', 0 => 'Lainnya'] as $n => $t) $tombolLama .= '<button type="button" data-bln="' . $n . '" aria-pressed="false"' . $mati . '>' . $t . '</button>';
                    echo fb_g($media ? 'Kapan acaranya?' : 'Kapan sewanya?',
                        ($gudang ? '<div class="lebar fb-cp" id="fb-lama" role="group" aria-label="Lama sewa"><span>Lama sewa</span>' . $tombolLama . '</div>' : '')
                        . fb_f('Tanggal mulai', '<input type="date" name="s_start_date" id="s-mulai" data-tampil="panjang" placeholder="Pilih tanggal" value="' . h($isi('start_date')) . '" required' . $mati . '>', ['k' => 'mulai', 'untuk' => 's-mulai', 's' => 'wajib', 'ic' => 'kal'])
                        . fb_f('Tanggal selesai', '<input type="date" name="s_end_date" id="s-selesai" data-tampil="panjang" placeholder="' . ($gudang ? 'Mengikuti lama sewa' : 'Pilih tanggal') . '" value="' . h($isi('end_date')) . '" required' . $mati . '>', ['k' => 'selesai', 'untuk' => 's-selesai', 's' => 'wajib', 'ic' => 'kal'])
                        . '<div class="lebar fb-psn kurang" id="fb-cek-tanggal" hidden></div>' . $tanggalAcara . $kotakStatus, ['id' => 'skp-tanggal']);
                } else {
                    if ($offerId) echo fb_psn('kunci', '<b>Lokasi, tanggal, dan harga sudah disetujui client di penawaran' . ($isi('offer_no') !== '' ? ' ' . h($isi('offer_no')) : '') . ',</b> jadi tidak bisa diubah di sini, termasuk lewat revisi. Kalau salah, <a href="?r=deletion_request">ajukan penghapusan</a>, lalu buat ulang.');
                    $masa = $ubahPeriode ? null : ['Masa sewa', $tgl($isi('start_date')) . ' s.d ' . $tgl($isi('end_date')) . ' (' . (int) $days . ' hari)', '', 'dua'];
                    if ($komponenPaket) {
                        // Tiap komponen terbit sebagai transaksinya sendiri, jadi yang
                        // dipilih di kolom terakhir adalah pemilik transaksi itu.
                        $segL = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];
                        $baris = ''; $rekap = [];
                        foreach ($komponenPaket as $x) {
                            $kid = (int) ($x['id'] ?? 0);
                            $nm  = ($bagiItem[$kid] ?? '') ?: ($picDok ?: '(PIC belum diisi)');
                            $rekap[$nm] = ($rekap[$nm] ?? 0) + (float) $x['nilai'];
                            $opsiPic = '<option value="">Ikut PIC dokumen</option>';
                            foreach ($picAktif as $p) $opsiPic .= '<option value="' . h($p['name']) . '"' . (($bagiItem[$kid] ?? '') === $p['name'] ? ' selected' : '') . '>' . h($p['name']) . ($p['di_laporan'] ? '' : ' (tidak tampil di Laporan PIC)') . '</option>';
                            $baris .= '<tr><td class="tp">' . h($x['nama']) . '<small>' . h(($segL[$x['segment']] ?? $x['segment']) . ($x['lantai'] !== '' && $x['lantai'] !== '-' ? ' · ' . $x['lantai'] : '')) . '</small></td>'
                                . '<td class="kn" data-j="Luas">' . h(angka($x['luas'])) . ' m²</td><td class="kn" data-j="Nilai sewa">' . h(money($x['nilai'])) . '</td>'
                                . '<td data-j="Income ke PIC">' . ($editable && $kid > 0
                                    ? '<div class="fb-in ada-ic"><select name="bagi_item[' . $kid . ']" class="bagi-item-pic" aria-label="Income ke PIC" data-nilai="' . (int) round((float) $x['nilai']) . '">' . $opsiPic . '</select><u>' . fb_ikon('bawah', 19) . '</u></div>'
                                    : h(($bagiItem[$kid] ?? '') ?: ($picDok ?: '-'))) . '</td></tr>';
                        }
                        $rekapTeks = [];
                        foreach ($rekap as $nm => $nl) $rekapTeks[] = '<strong>' . h($nm) . '</strong> ' . h(money($nl));
                        echo fb_g(count($komponenPaket) . ' lokasi di dalam paket',
                            '<table class="fb-tb" id="komponen-paket"><thead><tr><th style="width:36%">Lokasi</th><th style="width:15%">Luas</th><th style="width:20%">Nilai sewa</th><th><span>Income ke PIC'
                            . fb_i('Income ke PIC', 'Setelah disetujui, tiap lokasi menjadi transaksi sendiri dan income-nya masuk ke PIC yang dipilih di sini. Kalau dibiarkan, ikut PIC dokumen' . ($picDok !== '' ? ' (' . $picDok . ')' : '') . '.') . '</span></th></tr></thead><tbody>' . $baris . '</tbody>'
                            . '<tfoot><tr><td>Total</td><td data-j="Luas">' . h(angka($luasPaket)) . ' m²</td><td data-j="Nilai sewa">' . h(money(array_sum(array_column($komponenPaket, 'nilai')))) . '</td><td></td></tr></tfoot></table>'
                            . '<div class="fb-psn" id="fb-cek-lokasi" hidden></div>'
                            . fb_psn('tahu', '<span id="bagi-paket-ringkas" data-pic="' . h($picDok) . '">Income masuk ke: ' . implode(' &middot; ', $rekapTeks) . '</span>')
                            . fb_bc([$masa, ['Jenis usaha', $isi('business_type')]]), ['id' => 'skp-lokasi', 'polos' => true]);
                    } else {
                        echo fb_g($offerId ? 'Mengikuti penawaran' : 'Lokasinya', $belumDaftar
                            . fb_bc([['Lokasi', $namaUnit], ['Lantai', skp_pilih_isi($src['floor'] ?? '', '-')], $media ? null : ['Luas', angka($area) . ' m²'], $masa, ['Jenis usaha', $isi('business_type')]])
                            . '<div class="fb-psn" id="fb-cek-lokasi" hidden></div>'
                            . ($ubahTrxUrl ? fb_psn('tahu', 'Mengubah lokasi atau jumlahnya dilakukan di transaksinya. <a href="' . h($ubahTrxUrl) . '">Buka transaksi</a>') : ''), ['id' => 'skp-lokasi', 'polos' => true]);
                    }
                    if ($ubahPeriode) {
                        echo fb_g('Kapan sewanya?',
                            fb_f('Tanggal mulai', '<input type="date" name="p_start_date" id="p_start_date" data-tampil="panjang" placeholder="Pilih tanggal" value="' . h($isi('start_date')) . '" required>', ['k' => 'mulai', 'untuk' => 'p_start_date', 's' => 'wajib', 'ic' => 'kal'])
                            . fb_f('Tanggal selesai', '<input type="date" name="p_end_date" id="p_end_date" data-tampil="panjang" placeholder="Pilih tanggal" value="' . h($isi('end_date')) . '" required>', ['k' => 'selesai', 'untuk' => 'p_end_date', 's' => 'wajib', 'ic' => 'kal'])
                            . '<div class="lebar fb-psn kurang" id="fb-cek-tanggal" hidden></div>', ['id' => 'skp-tanggal']);
                    }
                    echo fb_g($media ? 'Acaranya' : 'Dilengkapi di ' . $pendek, $lokasiGudang . $lokasiAcara . $tanggalAcara . ($gudang ? '' : $kotakProduk) . $kotakSeating . $kotakStatus, ['id' => 'skp-lengkap']);
                }
                echo '</section>';

                // ── 3. Harga ───────────────────────────────────────────────
                echo fb_bagian_buka(3, $nav[2]);
                $kotakDeposit = fn(string $w = '') => fb_f('Deposit', '<input type="text" name="deposit_amount" id="deposit_amount" class="skp-dep-fmt" inputmode="numeric" placeholder="Tidak ada" value="' . h($rp($defDeposit)) . '"' . $mati . '><input type="hidden" name="deposit_raw" class="skp-dep-val" value="' . (int) $defDeposit . '">',
                    ['k' => 'deposit_amount', 'untuk' => 'deposit_amount', 's' => 'ops', 'pre' => 'Rp', 'w' => $w, 'bwh' => '', 'i' => 'Jaminan area atau security deposit. Kalau tidak ada, kosongkan.' . ($gudang ? ' Muncul di butir Peraturan Sewa Gudang.' : '')]);
                $swDeposit = fb_sw('Deposit sudah dibayar', $centang('deposit_paid', (bool) $defDepPaid, ' id="skp_dep_paid"'), ['k' => 'deposit_paid', 'w' => 'lebar', 'i' => 'Nyalakan kalau sudah disetor di kontrak sebelumnya. Tetap tercetak di surat, tetapi tidak ditagih lagi.']);

                $tahapOn  = $bisaTahap && skp_tahap_aktif($detail);
                $swTahap  = !$bisaTahap ? '' : '<div class="lebar">' . fb_sw('Harga bertahap', $centang('tahap_aktif', $tahapOn, ' id="s-tahap"'), ['k' => 'tahap_aktif', 'polos' => true, 'attr' => 'id="skp-tahap"',
                    'i' => 'Untuk sewa yang harganya berganti menurut tahunnya, misalnya diskon 20% di Tahun 1-2 lalu 10% di Tahun 3-5. Surat memuat tabel tiap tahapnya, dan income tiap bulan mengikuti harganya.',
                    'isi' => _skp_fb_tahap($detail, $src, $mati)]) . '</div>';
                $persenDep = (float) ($detail['tahap']['deposit_persen'] ?? 0);
                $kotakPersen = !$bisaTahap ? '' : fb_f('Deposit berapa persen', '<input type="text" inputmode="decimal" name="tahap_deposit_persen" id="tahap_deposit_persen" placeholder="0" value="' . h($persenDep > 0 ? angka($persenDep) : '') . '"' . $mati . '>',
                    ['k' => 'tahap_deposit_persen', 'untuk' => 'tahap_deposit_persen', 's' => 'ops', 'suf' => '%', 'attr' => 'id="skp-dep-persen"' . ($tahapOn ? '' : ' hidden'), 'i' => 'Persen dari total sewa selama masa kontrak. Kalau depositnya nominal biasa, kosongkan lalu isi kotak Deposit.']);
                $hargaBiasa = fn(string $isi) => $bisaTahap ? $swTahap . '<div class="lebar" id="skp-harga-biasa"' . ($tahapOn ? ' hidden' : '') . '><div class="fb-grid">' . $isi . '</div></div>' : $isi;

                if ($ubahPeriode) {
                    echo fb_g('Berapa harganya?', $hargaBiasa(
                        fb_f('Cara hitung harga', '<select name="p_pricing_type" id="p_pricing_type">' . $opsi(clara_cara_harga(), $isi('pricing_type') ?: 'daily_area') . '</select>',
                            ['k' => 'p_pricing_type', 'untuk' => 'p_pricing_type', 's' => 'auto', 'ic' => 'bawah', 'i' => 'Menentukan arti kotak harga di sebelahnya dan satuan yang tercetak di surat.'])
                        . fb_f('Harga sewa', $rupiah('p_unit_rate', $defDiskon && $defPublish > 0 ? $defPublish : (float) ($src['unit_rate'] ?? 0)),
                            ['k' => 'p_unit_rate', 'untuk' => 'p_unit_rate', 'lbid' => 'lb-tarif', 's' => 'auto', 'pre' => 'Rp', 'i' => 'Kalau dikosongkan, barisnya tidak tercetak di surat, PDF, maupun halaman tanda tangan client. Isi Total sewa sebagai gantinya.'])
                        . ($isi('pricing_type') === 'monthly' ? fb_f('Dihitung berapa bulan', $isian('p_contract_months', h((string) ((int) ($src['contract_months'] ?? 0) ?: '')), ' placeholder="Mengikuti tanggal" inputmode="numeric"'),
                            ['k' => 'p_contract_months', 'untuk' => 'p_contract_months', 's' => 'ops', 'suf' => 'bulan', 'i' => 'Kosongkan supaya mengikuti tanggalnya.']) : '')
                        . fb_f('Total sewa', $rupiah('p_total', $tampilTotalManual),
                            ['k' => 'p_total', 'untuk' => 'p_total', 's' => 'ops', 'pre' => 'Rp', 'bwh' => '', 'i' => 'Isi hanya kalau harga akhirnya hasil nego atau dibulatkan. Kalau kosong, CLARA menghitungnya dari harga, luas, dan lama sewa.'])),
                        ['id' => 'skp-harga']);
                } elseif (!$standalone && !$media) {
                    $barisHarga = array_filter([
                        (float) ($amt['rate_m_day'] ?? 0) > 0 ? [clara_satuan_harga($isi('pricing_type')), money($amt['rate_m_day'])] : null,
                        ['Nilai sewa', money((float) ($amt['sewa'] ?? 0) ?: $total)],
                        (float) ($src['electricity'] ?? 0) > 0 ? ['Listrik dari penawaran', money($src['electricity'])] : null,
                    ]);
                    if (!$gudang) echo fb_g($offerId ? 'Harga dari penawaran' : 'Harga sewa', fb_bc($barisHarga), ['id' => 'skp-harga', 'polos' => true, 'i' => 'Rinciannya setelah PPN dan deposit ada di Ringkasan dan di bagian 4.']);
                }

                if ($docType === 'skp') {
                    // Listrik milik dokumen ini. Dokumen baru dari Surat Penawaran
                    // langsung terisi dari penawarannya.
                    $lDari  = (float) ($src['electricity'] ?? 0);
                    $lOn    = $skp ? !empty($skp['electricity_flag']) : ($lDari > 0);
                    $lTarif = (float) ($skp['electricity_monthly'] ?? 0) ?: 150000;
                    $lUnit  = (int) ($skp['electricity_units'] ?? 0);
                    $lTotal = $skp ? (float) ($skp['electricity_amount'] ?? 0) : $lDari;
                    $satuan = '<option value="0"' . ($lUnit <= 0 ? ' selected' : '') . '>Otomatis</option>';
                    for ($u = 1; $u <= 12; $u++) $satuan .= '<option value="' . $u . '"' . ($lUnit === $u ? ' selected' : '') . '>' . $u . ' ×</option>';
                    echo fb_g('Biaya lain', '<div class="fb-sws">'
                        . fb_sw('Listrik', $centang('electricity_flag', $lOn, ' id="skp_listrik_on"'), ['k' => 'electricity_flag', 'tiga' => true, 'i' => 'Nyalakan kalau client ditagih listrik. Sering terlewat, jadi periksa dulu ke client.',
                            'isi' => fb_f('Listrik per bulan', '<input type="text" inputmode="numeric" id="skp_listrik_tarif" placeholder="150.000" value="' . h($rp($lTarif)) . '"' . $mati . '><input type="hidden" name="electricity_monthly" id="skp_listrik_tarif_val" value="' . (int) $lTarif . '">',
                                    ['k' => 'electricity_monthly', 'untuk' => 'skp_listrik_tarif', 's' => 'auto', 'pre' => 'Rp', 'i' => 'Angka standarnya Rp 150.000 untuk 30 hari' . ($lokasiPaket > 1 ? ' dan satu lokasi' : '') . '. Boleh diubah.'])
                                . fb_f('Jumlah satuan', '<select name="electricity_units" id="skp_listrik_unit"' . $mati . '>' . $satuan . '</select>',
                                    ['k' => 'electricity_units', 'untuk' => 'skp_listrik_unit', 's' => 'auto', 'ic' => 'bawah', 'bwh' => '', 'i' => '1 satuan sama dengan 30 hari' . ($lokasiPaket > 1 ? ' untuk satu lokasi' : '') . '. Otomatis berarti mengikuti lama sewa' . ($lokasiPaket > 1 ? ' dan jumlah lokasinya' : '') . '.'])
                                . fb_f('Total listrik', '<input type="text" inputmode="numeric" id="skp_listrik_total" placeholder="Otomatis" value="' . h($rp($lTotal)) . '"' . $mati . '><input type="hidden" name="electricity_amount" id="skp_listrik_total_val" value="' . (int) $lTotal . '">',
                                    ['k' => 'electricity_amount', 'untuk' => 'skp_listrik_total', 's' => 'auto', 'pre' => 'Rp', 'bwh' => '', 'i' => 'Belum termasuk PPN. Kalau diketik sendiri, angka ini yang dipakai dan Jumlah satuan dikunci.'])])
                        . fb_sw('PPN 12%', $centang('ppn_flag', (bool) $defPpn, ' id="skp_ppn"'), ['k' => 'ppn_flag', 'polos' => true, 'i' => 'Matikan kalau harganya bersih. Baris PPN tidak akan tercetak di surat.',
                            'isi' => fb_sw('Bulatkan PPN ke bawah', $centang('ppn_bulat_bawah', !empty($skp['ppn_bulat_bawah']), ' id="skp_ppn_bawah"'), ['k' => 'ppn_bulat_bawah', 'i' => 'Angka di belakang koma dibuang, misalnya 734.515,65 menjadi 734.515. Untuk client yang menghitung PPN-nya seperti itu.'])])
                        . fb_sw('Service charge', $centang('sc_flag', (bool) $defSc, ' id="skp_sc"'), ['k' => 'sc_flag', 'i' => 'Ditagih per bulan dan tercetak sebagai bagian tersendiri di surat.',
                            'isi' => fb_f('Service charge per bulan', '<input type="text" inputmode="numeric" id="skp_sc_rp" placeholder="500.000" value="' . h($rp($defScRp)) . '"' . $mati . '><input type="hidden" name="sc_monthly" id="skp_sc_val" value="' . (int) $defScRp . '">',
                                    ['k' => 'sc_monthly', 'untuk' => 'skp_sc_rp', 's' => 'wajib', 'pre' => 'Rp', 'bwh' => ''])
                                . fb_f('Dikalikan', '<input type="text" value="' . (int) $scBulan . ' bulan" readonly tabindex="-1">', ['k' => 'sc_bulan', 's' => 'hitung', 'i' => 'Dihitung dari lama sewa.'])])
                        . fb_sw('Tampilkan harga diskon', $centang('diskon_aktif', (bool) $defDiskon, ' id="skp_diskon_on"'), ['k' => 'diskon_aktif', 'i' => 'Harga sewa menjadi harga publish. Surat memuat potongan dan persentasenya, supaya client, Legal, dan Finance melihat harganya memang diskon.',
                            'isi' => fb_f('Harga setelah diskon', '<input type="text" inputmode="numeric" id="skp_publish_rp" placeholder="0" value="' . h($defDiskon ? $rp($src['unit_rate'] ?? 0) : '') . '"' . ($bisaTarif ? '' : ' disabled') . '><input type="hidden" name="tarif_diskon" id="skp_publish_val" value="' . (int) ($src['unit_rate'] ?? 0) . '"><input type="hidden" name="tarif_publish_src" value="' . (int) ($defPublish > 0 ? $defPublish : (float) ($src['unit_rate'] ?? 0)) . '">',
                                ['k' => 'tarif_diskon', 'untuk' => 'skp_publish_rp', 's' => $bisaTarif ? 'wajib' : 'kunci', 'pre' => 'Rp', 'bwh' => '', 'i' => $bisaTarif || !$editable ? 'Harga nego untuk client, harus lebih kecil dari harga sewanya.'
                                    : ($offerId ? 'Mengikuti Surat Penawaran. Untuk mengubah diskonnya, ubah di penawarannya.' : 'Harga dokumen ini tidak bisa diubah dari sini, jadi diskonnya mengikuti yang sudah tercatat.')])])
                        . '</div>', ['id' => 'skp-biaya', 'polos' => true]);

                    echo fb_g('Deposit', $kotakDeposit()
                        . fb_f('Keterangan deposit', '<input type="text" name="deposit_note" id="deposit_note" maxlength="140" placeholder="Dibayar Januari 2027" value="' . h((string) ($skp['deposit_note'] ?? '')) . '"' . $mati . '>',
                            ['k' => 'deposit_note', 'untuk' => 'deposit_note', 's' => 'ops', 'i' => 'Tercetak di samping angka deposit. Hanya tulisan; yang menentukan ditagih atau tidak adalah saklar Deposit sudah dibayar.'])
                        . $swDeposit, ['id' => 'skp-deposit']);

                    // Bentuk rinciannya dipilih per dokumen: pameran harian ditagih
                    // sekali, kontrak bulanan dibaca per bulan.
                    $bulanK = max(1, (int) $scBulan);
                    $muka   = (int) $dpPeriodeDoc;
                    if ($muka <= 0 && $gayaRinciDoc !== 'bulanan' && !empty($skp['jadwal_bayar'])) $muka = min(2, $bulanK);
                    $opsiMuka = '<option value="0"' . ($muka <= 0 ? ' selected' : '') . '>Jadwal tidak dicetak</option>';
                    for ($u = 1; $u <= max(2, $bulanK); $u++) $opsiMuka .= '<option value="' . $u . '"' . ($muka === $u ? ' selected' : '') . '>' . ($u === 2 ? '2 bulan, pertama dan terakhir' : $u . ' bulan') . '</option>';
                    echo fb_g('Tampilan di surat',
                        _skp_fb_pil('Bentuk rincian', 'rincian_gaya', ['ringkas' => 'Ringkas<small>Satu daftar nilai total</small>', 'bulanan' => 'Per bulan<small id="skp-gaya-ket">' . ($sewaBerekor ? 'Harga tiap periode, listrik dipisah' : 'Harga sebulan' . (str_contains($lamaSewa, 'bulan') ? ', total ' . $lamaSewa . ',' : '') . ' dan listrik dipisah') . '</small>'], $gayaRinciDoc === 'bulanan' ? 'bulanan' : 'ringkas', $mati,
                            ['id' => 'skp_rincian_gaya', 'i' => $bulananWajarDoc ? 'Kontrak ini ' . $lamaSewa . '. Per bulan yang biasa dipakai di surat kertas: harga sebulan, dikalikan lama kontrak, lalu jadwal pembayarannya.'
                                : 'Pameran harian cukup Ringkas. Per bulan hanya masuk akal untuk kontrak yang berjalan beberapa bulan.'])
                        . '<div id="skp_dp_box">' . fb_f('Bulan yang dibayar di muka', '<select name="dp_periode" id="dp_periode"' . $mati . '>' . $opsiMuka . '</select>',
                            ['k' => 'dp_periode', 'untuk' => 'dp_periode', 's' => 'auto', 'ic' => 'bawah', 'i' => '2 bulan berarti pembayaran pertama meliputi bulan pertama dan terakhir, sisanya per bulan.']) . '</div>'
                        . '<div class="lebar fb-sws">'
                        . '<div id="skp_jadwal_box">' . fb_sw('Cetak pembayaran bulan pertama dan terakhir', $centang('jadwal_bayar', !empty($skp['jadwal_bayar']), ' id="skp_jadwal_bayar"'), ['k' => 'jadwal_bayar', 'i' => 'Menambah baris Pembayaran Sewa Bulan Pertama dan Terakhir beserta tanggalnya. Tanggalnya dihitung dari masa sewa. Bentuk Per bulan selalu mencetaknya.']) . '</div>'
                        . fb_sw('Sembunyikan harga per bulan', $centang('sewa_bulan_sembunyi', !empty($skp['sewa_bulan_sembunyi']), ' id="sewa_bulan_sembunyi"'), ['k' => 'sewa_bulan_sembunyi', 'i' => 'Untuk sewa borongan. Harga sebulannya hanya hasil bagi, jadi tidak ada di kesepakatan mana pun.'])
                        . fb_sw('Sembunyikan baris kosong dan ulangan', $centang('rincian_ringkas', !empty($skp['rincian_ringkas']), ' id="rincian_ringkas"'), ['k' => 'rincian_ringkas', 'i' => 'Jaminan Area Rp 0 dan Grand Total yang sama persis dengan baris di atasnya tidak dicetak. Grand Total yang menjumlahkan deposit atau service charge tetap tercetak.'])
                        . '</div>', ['id' => 'skp-tampilan']);
                }

                if ($gudang) {
                    if ($standalone) {
                        echo fb_g('Berapa harganya?', $hargaBiasa(
                            fb_f('Harga sewa per bulan', $rupiah('s_unit_rate', $src['unit_rate'] ?? 0), ['k' => 's_unit_rate', 'untuk' => 's_unit_rate', 's' => 'auto', 'pre' => 'Rp', 'i' => 'Terisi dari data gudang, boleh diubah.'])
                            . fb_f('Total sewa', $rupiah('s_total_amount', $src['final_amount'] ?? 0), ['k' => 's_total_amount', 'untuk' => 's_total_amount', 's' => 'auto', 'pre' => 'Rp', 'bwh' => '', 'i' => 'Harga sebulan × lama sewa. Kalau diketik sendiri, angkanya tidak ditimpa lagi.']))
                            . $kotakPersen . $kotakDeposit(), ['id' => 'skp-harga']);
                    } elseif ($ubahPeriode) {
                        echo fb_g('Deposit', $kotakPersen . $kotakDeposit(), ['id' => 'skp-deposit']);
                    } else {
                        echo $tahapOn ? fb_g('Harga sewa', $swTahap . $kotakPersen . $kotakDeposit(), ['id' => 'skp-harga'])
                            : fb_g('Harga sewa', fb_bc($barisHarga) . '<div class="fb-grid">' . $kotakDeposit() . '</div>', ['id' => 'skp-harga', 'polos' => true]);
                    }
                    $baris = '';
                    foreach (array_values(($detail['rows'] ?? []) ?: [[]]) as $i => $r) {
                        $sel = fn(string $j, string $kol, string $kotak) => '<td class="' . $kol . '" data-j="' . $j . '">' . $kotak . '</td>';
                        $baris .= '<tr>' . $sel('Lokasi', 'kr-lok', '<div class="fb-in"><input type="text" name="row[' . $i . '][lokasi]" placeholder="P5 B13" value="' . h($r['lokasi'] ?? '') . '"' . $mati . '></div>')
                            . $sel('Luas', 'kr-luas', '<div class="fb-in"><input type="text" inputmode="decimal" name="row[' . $i . '][luas]" placeholder="0" value="' . h(skp_num($r['luas'] ?? '')) . '"' . $mati . '><b class="suf">m²</b></div>');
                        foreach (['harga_m2' => 'Harga per m² / bulan', 'harga_bulan' => 'Harga per bulan', 'total' => 'Total sewa'] as $kol => $j) {
                            $baris .= $sel($j, 'kr-rp', '<div class="fb-in"><b class="pre">Rp</b><input type="text" inputmode="numeric" class="rp-input" name="row[' . $i . '][' . $kol . ']" placeholder="0" value="' . h($rp($r[$kol] ?? 0)) . '"' . $mati . '></div>');
                        }
                        $baris .= $sel('Keterangan, satu baris satu butir', 'kr-ket', '<div class="fb-in area"><textarea name="row[' . $i . '][keterangan]" class="ket-baris" rows="4" placeholder="Listrik ditanggung penyewa"' . $mati . '>' . h($r['keterangan'] ?? '') . '</textarea></div>')
                            . ($editable ? '<td class="hps"><button type="button" class="fb-hps sks-del" aria-label="Hapus gudang ini">' . fb_ikon('buang', 21) . '<span>Hapus gudang ini</span></button></td>' : '') . '</tr>';
                    }
                    echo fb_g('Rincian yang tercetak di surat', '<table class="fb-kr" id="sks-rows"><tbody>' . $baris . '</tbody></table>'
                        . ($editable ? '<button type="button" class="fb-b3" id="sks-add">' . fb_ikon('plus', 20) . 'Tambah gudang</button>' : ''),
                        ['id' => 'skp-rincian', 'polos' => true, 'i' => 'Baris pertama terisi sendiri dari harga dan tanggal di atas. Kalau gudangnya lebih dari satu, tambahkan barisnya.']);
                }

                if ($media) {
                    // Urutan barisnya tidak boleh diubah: item yang namanya sama dan
                    // berurutan digabungkan di surat menjadi satu item beberapa titik.
                    $kelompok = function (string $kunci, string $judul, string $grup, bool $pakaiLokasi) use ($detail, $editable, $mati, $rp, $centang): string {
                        $o = '<div class="fb-lgh"><h4>' . $judul . '</h4>' . fb_sw('Sembunyikan harga di surat', '<input type="checkbox" name="d_sembunyi[' . $grup . ']" value="1" id="fu-sbn-' . $grup . '" data-grup="' . $grup . '"' . (!empty($detail['sembunyi_harga'][$grup]) ? ' checked' : '') . $mati . '>',
                            ['k' => 'sbn_' . $grup, 'i' => 'Harga kelompok ini tidak tercetak dan tidak ikut dijumlahkan. Angkanya tetap tersimpan, jadi bisa ditampilkan lagi kapan saja.']) . '</div>';
                        if (empty($detail[$grup])) return $o . fb_psn('kurang', 'Daftarnya belum diatur. Isi lewat menu Template Penawaran, bagian Media.');
                        $o .= '<table class="fb-lay" id="fu-' . $kunci . '"><tbody>';
                        $sebelum = '';
                        foreach ($detail[$grup] as $i => $it) {
                            $nama  = trim((string) ($it['nama'] ?? ''));
                            $lanjut = $sebelum !== '' && strcasecmp($nama, $sebelum) === 0;
                            $sebelum = $nama;
                            $n = $kunci . '[' . $i . ']';
                            $bebas = strcasecmp($nama, 'Lainnya') === 0;
                            $on = !empty($it['checked']);
                            $angka = fn($v) => (int) $v > 0 ? (string) (int) $v : '';
                            $o .= '<tr class="fu-row' . ($lanjut ? ' fu-titik' : '') . ($on ? ' on' : '') . '" data-grup="' . $grup . '" data-item="' . h(mb_strtolower($nama)) . '">'
                                . '<td class="nm"><input type="hidden" name="' . $n . '[nama]" value="' . h($nama) . '">' . ($bebas ? '' : '<input type="hidden" name="' . $n . '[ket]" value="' . h($it['ket'] ?? '') . '">')
                                . '<label class="fb-ck"><input type="checkbox" class="fu-cek" name="' . $n . '[checked]" value="1"' . ($on ? ' checked' : '') . $mati . '><i>' . fb_ikon('ok', 18) . '</i><b class="fu-nama-teks">' . h($nama) . '</b></label><span class="jml"></span></td>'
                                . ($bebas ? '<td class="lb-nama" data-j="Nama layanannya"><div class="fb-in"><input type="text" name="' . $n . '[ket]" placeholder="Tulis sendiri" value="' . h($it['ket'] ?? '') . '"' . $mati . '></div></td>' : '')
                                . ($pakaiLokasi ? '<td class="lb-lokasi" data-j="Dipasang di mana?"><div class="fb-in"><input type="text" name="' . $n . '[lokasi]" placeholder="Lobby Utama Lt. 1" value="' . h($it['lokasi'] ?? '') . '"' . $mati . '></div></td>' : '')
                                . '<td class="lb-harga" data-j="Harga satuan"><div class="fb-in"><b class="pre">Rp</b><input type="text" inputmode="numeric" class="rp-input fu-tarif" name="' . $n . '[tarif]" placeholder="0" value="' . h($rp($it['tarif'] ?? 0)) . '"' . $mati . '></div></td>'
                                . '<td class="lb-titik" data-j="Titik"><div class="fb-in"><input type="text" inputmode="numeric" class="fu-titik-n" name="' . $n . '[titik]" placeholder="0" value="' . $angka($it['titik'] ?? 0) . '"' . $mati . '></div></td>'
                                . '<td class="lb-hari" data-j="Hari"><div class="fb-in"><input type="text" inputmode="numeric" class="fu-hari-n" name="' . $n . '[hari]" placeholder="0" value="' . $angka($it['hari'] ?? 0) . '"' . $mati . '></div></td>'
                                . '<td class="lb-satuan" data-j="Satuan"><div class="fb-in"><input type="text" name="' . $n . '[satuan]" placeholder="/Titik/Hari" value="' . h($it['satuan'] ?? '') . '"' . $mati . '></div></td>'
                                . '<td class="lb-biaya" data-j="Biaya"><div class="fb-in"><b class="pre">Rp</b><input type="text" inputmode="numeric" class="rp-input fu-biaya" name="' . $n . '[biaya]" placeholder="0" value="' . h($rp($it['biaya'] ?? 0)) . '"' . $mati . '></div></td>'
                                . '<td class="aksi">' . ($editable && $pakaiLokasi ? ($lanjut ? '<button type="button" class="fb-tx fu-hapus-titik">Hapus titik ini</button>' : '<button type="button" class="fb-tx fu-tambah-titik">Tambah titik lain</button>') : '') . '<p class="fu-hint" style="display:none"></p></td></tr>';
                        }
                        return $o . '</tbody></table>';
                    };
                    echo fb_g('Pilih layanan yang dipakai', $kelompok('util', 'Utilities', 'utilities', false) . $kelompok('promo', 'Media promo', 'media_promo', true) . $kelompok('parkir', 'Parkir kendaraan', 'parkir', false)
                        . '<div class="fb-grid" id="fu-plat">' . fb_f('Plat nomor kendaraan', $isian('d_plat_nomor', h($detail['plat_nomor'] ?? ''), ' placeholder="KT 1234 AB"'), ['k' => 'd_plat_nomor', 'untuk' => 'd_plat_nomor', 's' => 'ops', 'w' => 'lebar', 'i' => 'Untuk test drive. Fotokopi STNK-nya dilampirkan.']) . '</div>',
                        ['id' => 'fu-layanan', 'polos' => true, 'i' => 'Centang yang dipakai, lalu isi harganya. Biaya dihitung dari harga × titik × hari, atau diketik langsung kalau borongan.']);

                    $fuPpn   = (float) ($detail['ppn'] ?? 0) ?: (float) $amt['ppn'];
                    $fuGrand = (float) ($detail['grand'] ?? 0) ?: (float) $amt['total'] + $fuPpn;
                    // PPN yang memang nol ditulis "0". Kalau dikosongkan, hitungan
                    // otomatis mengisinya lagi dan client jadi ditagih PPN.
                    $tanpaPpn = $fuPpn <= 0 && (float) $amt['total'] > 0;
                    // Terbilang yang tersimpan kosong tidak diisikan saat dokumennya
                    // sekadar dibuka. Baru terisi begitu angkanya berubah.
                    $tetapKosong = $skp && trim((string) ($detail['terbilang'] ?? '')) === '' ? ' data-tetap=""' : '';
                    echo fb_g('Jumlah biaya',
                        ($standalone ? fb_f('Sewa titik per hari', $rupiah('s_unit_rate', $src['unit_rate'] ?? 0), ['k' => 's_unit_rate', 'untuk' => 's_unit_rate', 's' => 'ops', 'pre' => 'Rp', 'i' => 'Isi hanya kalau titiknya sendiri disewakan. Dikalikan jumlah hari, lalu ditambah biaya layanannya.']) : '')
                        . fb_f('Total biaya', $rupiah('s_total_amount', $amt['total'], '', $standalone ? '' : ' readonly tabindex="-1"'),
                            ['k' => 's_total_amount', 'untuk' => 's_total_amount', 's' => $standalone ? 'auto' : 'kunci', 'pre' => 'Rp', 'bwh' => '', 'i' => $standalone ? 'Jumlah layanan yang dicentang. Kalau diketik sendiri, angkanya tidak ditimpa lagi.' : ($ubahPeriode ? 'Mengikuti Total sewa di atas.' : 'Mengikuti ' . ($offerId ? 'penawarannya' : 'transaksinya') . '.')])
                        . fb_f('PPN 12%', $tanpaPpn ? '<input type="text" inputmode="numeric" class="rp-input" name="d_ppn" id="d_ppn" placeholder="0" value="0"' . $mati . '>' : $rupiah('d_ppn', $fuPpn), ['k' => 'd_ppn', 'untuk' => 'd_ppn', 's' => 'auto', 'pre' => 'Rp', 'i' => 'Total biaya × 11/12 × 12%. Boleh diketik sendiri.'])
                        . fb_f('Total + PPN', $rupiah('d_grand', $fuGrand), ['k' => 'd_grand', 'untuk' => 'd_grand', 's' => 'auto', 'pre' => 'Rp', 'i' => 'Boleh diketik sendiri.'])
                        . '<div class="lebar fb-psn kurang" id="fb-cek-rekap" hidden></div>'
                        . $kotakDeposit()
                        . fb_f('Yang harus dibayar', '<input type="text" id="fu-bayar" readonly tabindex="-1" placeholder="0" value="">', ['k' => 'fu_bayar', 's' => 'hitung', 'pre' => 'Rp', 'i' => 'Total + PPN, ditambah deposit yang belum dibayar.'])
                        . $swDeposit
                        . fb_f('Terbilang', '<input type="text" name="d_terbilang" id="fu-terbilang" placeholder="Mengikuti angka di atas" value="' . h($detail['terbilang'] ?? '') . '"' . $tetapKosong . $mati . '>', ['k' => 'd_terbilang', 'untuk' => 'fu-terbilang', 's' => 'auto', 'w' => 'lebar', 'i' => 'Mengikuti yang harus dibayar. Boleh ditulis sendiri.']),
                        ['id' => $ubahPeriode ? 'skp-jumlah' : 'skp-harga']);
                }

                // ── Lipatan: pencatatan income ──
                if ($standalone) {
                    $periode   = skp_periode_akui($src);
                    $tersimpan = json_decode($isi('recognition_json'), true) ?: [];
                    $tabelAkui = '';
                    if (count($periode) >= 2) {
                        $jml = 0.0;
                        foreach ($periode as $pk => $bawaan) {
                            $nilai = array_key_exists($pk, $tersimpan) ? (float) $tersimpan[$pk] : (float) $bawaan;
                            $jml  += $nilai;
                            $tabelAkui .= '<tr data-pk="' . h((string) $pk) . '"><td class="tp">' . h(skp_nama_periode((string) $pk)) . '</td><td data-j="Dicatat"><div class="fb-in"><b class="pre">Rp</b>' . $rupiah('s_akui[' . $pk . ']', $nilai, 'akui-nilai', ' aria-label="' . h(skp_nama_periode((string) $pk)) . '"') . '</div></td></tr>';
                        }
                        $tabelAkui = '<div id="skp-akui"><h4>Income per bulan</h4><table class="fb-tb" id="s-akui"><thead><tr><th style="width:46%">Bulan</th><th>Dicatat<em>Boleh berbeda tiap bulan</em></th></tr></thead><tbody>' . $tabelAkui . '</tbody>'
                            . '<tfoot><tr><td>Jumlah</td><td>Rp <span id="s-akui-jml">' . h(number_format($jml, 0, ',', '.')) . '</span></td></tr></tfoot></table>'
                            . '<div class="fb-psn" id="fb-akui" hidden></div>' . ($editable ? '<button type="button" class="fb-b3" id="s-akui-rata">Bagi rata lagi</button>' : '') . '</div>';
                    }
                    echo fb_lipat('Pencatatan income', 'Otomatis',
                        '<div class="fb-grid">'
                        . fb_f('Income dicatat', '<select name="s_billing_method" id="s-bm"' . $mati . '>' . $opsi(['' => 'Otomatis, mengikuti lama sewa', 'anchor_cycle' => 'Sekaligus di satu bulan', 'spread' => 'Dibagi rata tiap bulan'], $isi('billing_method')) . '</select>',
                            ['k' => 's_billing_method', 'untuk' => 's-bm', 's' => 'auto', 'ic' => 'bawah', 'i' => 'Otomatis: kontrak lebih dari 1 bulan dibagi tiap bulan. Satu periode dicatat utuh di bulan mulai.'])
                        . fb_f('Dicatat di bulan', '<select name="s_cycle_recognition" id="s-cr"' . $mati . '>' . $opsi(['cycle_start' => 'Bulan awal', 'cycle_end' => 'Bulan akhir'], $isi('cycle_recognition') === 'cycle_end' ? 'cycle_end' : 'cycle_start') . '</select>',
                            ['k' => 's_cycle_recognition', 'untuk' => 's-cr', 's' => 'auto', 'ic' => 'bawah', 'attr' => 'id="s-cr-wrap"', 'i' => 'Tiap siklus dicatat di bulan awalnya atau bulan akhirnya.'])
                        . '</div><div class="fb-sws">'
                        . ($gudang ? fb_sw('Hitung per hari di bulan yang tidak penuh', $centang('s_prorata_kalender', !empty($src['prorata_kalender']), ' id="s-prorata"'), ['k' => 's_prorata_kalender',
                            'i' => 'Nyalakan kalau sewa tidak mulai tanggal 1. Contoh: 11 s/d 30 November dihitung 20/30 bulan, sisanya bulan penuh.']) : '')
                        . fb_sw('Recurring', $centang('s_recurring_flag', !empty($src['recurring_flag']), ' id="s-recurring"'), ['k' => 's_recurring_flag', 'i' => 'Dihitung sebagai Recurring di Dashboard dan Laporan. Menyala sendiri kalau income-nya dibagi rata tiap bulan.'])
                        . '</div>' . $tabelAkui . '<div class="fb-psn tahu" id="fb-akui-ket" hidden></div>', ['id' => 'skp-income']);
                }

                // ── Lipatan: bagi income ke PIC lain ──
                if (empty($src['is_bundle'])) {
                    $baris = '';
                    foreach ($bagi ?: [['pic_name' => '', 'amount' => '']] as $b) {
                        $opsiPic = '<option value="">Pilih PIC</option>';
                        foreach ($picAktif as $p) $opsiPic .= '<option value="' . h($p['name']) . '" data-lapor="' . ($p['di_laporan'] ? '1' : '') . '"' . (($b['pic_name'] ?? '') === $p['name'] ? ' selected' : '') . '>' . h($p['name']) . ($p['di_laporan'] ? '' : ' (tidak tampil di Laporan PIC)') . '</option>';
                        $baris .= '<tr><td data-j="PIC penerima"><div class="fb-in ada-ic"><select name="bagi_pic[]" aria-label="PIC penerima"' . $mati . '>' . $opsiPic . '</select><u>' . fb_ikon('bawah', 19) . '</u></div></td>'
                            . '<td data-j="Nominal"><div class="fb-in"><b class="pre">Rp</b><input type="text" inputmode="numeric" class="bagi-nilai" placeholder="0" aria-label="Nominal" value="' . h($rp($b['amount'] ?? 0)) . '"' . $mati . '><input type="hidden" name="bagi_nominal[]" value="' . (int) ($b['amount'] ?? 0) . '"></div></td>'
                            . '<td class="hps">' . ($editable ? '<button type="button" class="fb-hps bagi-hapus" aria-label="Hapus PIC ini">' . fb_ikon('buang', 21) . '<span>Hapus PIC ini</span></button>' : '') . '</td></tr>';
                    }
                    echo fb_lipat('Bagi income ke PIC lain', 'Tidak dibagi',
                        '<div id="bagi-box" data-acuan="' . (int) round($nilaiAcuan) . '"><table class="fb-tb" id="bagi-tabel"><thead><tr><th style="width:52%">PIC penerima</th><th>Nominal</th><th style="width:50px"></th></tr></thead><tbody>' . $baris . '</tbody></table>'
                        . ($editable ? '<button type="button" class="fb-b3" id="bagi-tambah">' . fb_ikon('plus', 20) . 'Tambah PIC</button>' : '') . '<div class="fb-psn" id="fb-bagi" hidden></div><div id="bagi-ringkas" hidden></div></div>',
                        ['id' => 'skp-bagi', 'i' => 'Untuk dokumen yang dikerjakan beberapa sales. Kosongkan kalau seluruhnya milik ' . ($picDok !== '' ? $picDok : 'PIC dokumen') . '. Jumlahnya harus sama dengan nilai sewa.']);
                } elseif (!$komponenPaket) {
                    echo fb_psn('tahu', 'Dokumen paket: tiap lokasi menjadi transaksi sendiri, jadi income-nya mengikuti PIC tiap lokasi.');
                }
                echo '</section>';

                // ── 4. Periksa dan kirim ───────────────────────────────────
                echo fb_bagian_buka(4, 'Periksa dan kirim');
                echo '<div id="fb-periksa"></div>';
                echo fb_g('', fb_f('Catatan internal', '<textarea name="note" id="note" rows="2" placeholder="Hanya terbaca oleh tim"' . $mati . '>' . h($skp['note'] ?? '') . '</textarea>',
                    ['k' => 'note', 'untuk' => 'note', 's' => 'ops', 'area' => true, 'w' => 'lebar', 'i' => 'Tidak tercetak di surat.']), ['id' => 'skp-catatan']);
                $sudah = $gudang ? 'Gudang, tanggal, dan harga sudah saya periksa' : ($media ? 'Acara, tanggal, dan harga layanan sudah saya periksa' : 'Data penyewa, harga, dan listrik sudah saya periksa');
                $contoh = '?r=skp_form&amp;' . $prevQ . '&amp;pratinjau=1';
                ?>
                <section class="fb-g" id="skp-kirim">
                    <?php if ($editable): ?>
                    <label class="fb-ck" id="fb-ck-periksa"><input type="checkbox" id="fb-sudah"><i><?= fb_ikon('ok', 20) ?></i><b><?= h($sudah) ?></b></label>
                    <button type="button" class="fb-psn salah" id="fb-belum" hidden></button>
                    <?php endif; ?>
                    <div class="fb-tbl">
                        <a class="fb-b4" href="?r=skp"><?= $editable ? 'Batal' : 'Kembali' ?></a>
                        <?php if ($buangDraft): ?><button type="submit" class="fb-b4 mrh" formaction="?r=skp_discard" formnovalidate data-buang>Buang draft</button><?php endif; ?>
                        <s></s>
                        <?php if ($editable): ?>
                        <button type="submit" class="fb-b2" formaction="<?= $contoh ?>" formtarget="pratinjau-surat" formnovalidate data-contoh><?= fb_ikon('mata', 21) ?> Lihat contoh surat</button>
                        <button type="submit" class="fb-b2" data-simpan="save" onclick="document.getElementById('skp-action').value='save'">Simpan draft</button>
                        <button type="submit" class="fb-b1" data-simpan="submit" onclick="document.getElementById('skp-action').value='submit'">Kirim ke atasan</button>
                        <?php else: ?>
                        <a class="fb-b2" href="<?= $contoh ?>" target="_blank" rel="noopener"><?= fb_ikon('mata', 21) ?> Lihat contoh surat</a>
                        <?php endif; ?>
                    </div>
                </section>
                </section>
                <p class="fb-kelama" data-tampilan-form><a href="<?= h(tautan_tampilan('lama')) ?>">Pakai tampilan lama</a></p>
            </div>

            <?php // ── Ringkasan: selalu terlihat di laptop, dibuka dari bawah di HP ── ?>
            <div class="fb-tirai" id="fb-tirai" hidden></div>
            <aside class="fb-ring" id="fb-ring" aria-label="Ringkasan">
                <h3>Ringkasan<button type="button" class="fb-tutup" aria-label="Tutup ringkasan">Tutup</button></h3>
                <dl id="fb-ring-isi"></dl>
                <div class="fb-rk">
                <div class="fb-tot"><span><?= $gudang ? 'Total sewa' : 'Total dibayar client' ?></span><b id="fb-grand">Rp 0</b></div>
                <p class="fb-ctt" id="fb-ring-catatan" hidden></p>
                <?php if ($editable): ?>
                <button type="button" class="fb-b1" data-ke="4">Periksa dan kirim</button>
                <button type="submit" class="fb-b2" data-simpan="save" onclick="document.getElementById('skp-action').value='save'">Simpan draft</button>
                <button type="submit" class="fb-lihat" formaction="<?= $contoh ?>" formtarget="pratinjau-surat" formnovalidate data-contoh><?= fb_ikon('mata') ?> Lihat contoh surat</button>
                <?php endif; ?>
                </div>
            </aside>
            </main>

            <div class="fb-bilah">
                <button type="button" class="fb-bt" aria-controls="fb-ring"><small><?= $gudang ? 'Total sewa' : 'Total dibayar client' ?> <?= fb_ikon('atas', 16) ?></small><b id="fb-grand2">Rp 0</b></button>
                <?php if ($editable): ?><button type="button" class="fb-b1" data-bilah>Periksa</button><?php endif; ?>
            </div>

            <?php /* Kotak keluaran milik skrip bersama. Tidak ditampilkan di sini;
                     isinya disalin ke tempatnya oleh form-baru-skp.js. */ ?>
            <div hidden>
                <?php if ($standalone && $editable): ?>
                <input id="idn-company" value="<?= h($isi('company_name') ?: '-') ?>" disabled><input id="idn-address" value="<?= h($isi('address') ?: '-') ?>" disabled><input id="spec-usaha" value="<?= h($isi('business_type') ?: '-') ?>" disabled>
                <input id="spec-lokasi" value="<?= h($namaUnit) ?>" disabled><input id="spec-lantai" value="<?= h(skp_pilih_isi($src['floor'] ?? '', '-')) ?>" disabled><input id="spec-luas" value="<?= h(angka($area)) ?>" disabled><input id="spec-masa" disabled>
                <?php endif; ?>
                <?php /* Penanda dokumen mandiri: tanpanya, skrip bersama tidak menjumlahkan totalnya. */ ?>
                <?php if ($standalone): ?><div id="s-total-info"></div><?php endif; ?><div id="skp_dep_help"></div>
                <?php if ($media): ?><div id="fu-rekap"></div><div id="fu-cek-hitung"></div><div id="fu-baris"></div><button type="button" id="fu-reset"></button><?php endif; ?>
                <?php if ($docType === 'skp'): ?>
                <input id="skp-total" disabled><input id="skp-ppn" disabled><input id="skp-after" disabled><input id="skp-grand" disabled>
                <div id="skp_listrik_box"></div><div id="skp_listrik_info"></div><div id="skp_listrik_unit_info"></div><div id="skp_sc_box"></div><div id="skp_sc_info"></div><div id="skp_diskon_box"></div><div id="skp_diskon_info"></div>
                <?php endif; ?>
                <?php if ($standalone): ?><div id="s-akui-cek"></div><?php endif; ?>
            </div>
        </form>

        <?php /* Panel persetujuan punya formulirnya sendiri-sendiri, jadi harus di luar formulir dokumennya. */ ?>
        <div class="fb-proses" id="fb-proses"><?php _skp_form_proses($k); ?></div>

        <script>window.FB_SKP = <?= json_encode($bahan, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
        <?php $ver = fn(string $f) => 'assets/' . $f . '?v=' . (int) @filemtime(__DIR__ . '/../../public/assets/' . $f); ?>
        <script src="<?= $ver('sewa-periode.js') ?>"></script>
        <script src="<?= $ver('form-baru.js') ?>"></script>
        <?php
        if ($docType === 'skp') { _skp_skrip_bulat(); _skp_skrip_bentuk(); }
        _skp_form_skrip($k);
        if ($editable) {
            if ($gudang) skp_sks_skrip();
            if ($media) skp_fu_skrip();
            if ($standalone && count($periode) >= 2) skp_akui_skrip();
            if ($standalone) skp_bm_skrip();
            // Dokumen perpanjangan ikut memakainya untuk hitungan biaya dan
            // terbilangnya. Kotak pencariannya memang tidak ada di sana.
            if ($gudang || $media) skp_standalone_skrip(skp_doc_module($docType), $src, $daftar ?: ['clients' => [], 'kontak' => [], 'units' => []]);
        }
        ?>
        <script src="<?= $ver('form-baru-skp.js') ?>"></script>
        <?php
    });
}
