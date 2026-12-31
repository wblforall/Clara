<?php
/**
 * Surat Penawaran, tampilan baru: satu halaman dengan empat bagian.
 *
 * Yang berbeda dari tampilan lama hanya susunan, tulisan, dan pemeriksaannya.
 * Nama kolom yang dikirim, rumus (offer_form_skrip.php), dan proses simpannya
 * (offer_save) tetap satu untuk keduanya, jadi isian yang sama menghasilkan
 * data yang sama persis.
 *
 * Dipanggil dari offer_form() dengan seluruh bahannya di $k.
 */
require_once dirname(__DIR__) . '/form_baru.php';

function offer_form_tampil_baru(array $k): void
{
    extract($k);
    $judul = ($existing ? ($editable ? 'Ubah' : 'Lihat') : 'Buat') . ' Surat Penawaran'
           . ($module === 'cl' ? '' : ' ' . _offer_module_label($module));

    fb_layout($judul, function ($flash) use ($k, $judul) {
        extract($k);
        $mati    = $editable ? '' : ' disabled';
        $picSel  = (string) ($offer['pic_name'] ?? $linkedPic);
        // Isian yang datang dari data tersimpan atau dari simpan yang ditolak
        // dianggap pilihan orang: tidak ditimpa lagi oleh pengisi otomatis.
        $diketik = ($existing || $draftPost) ? ' data-ketik="1"' : '';
        $rp      = fn($n) => (float) $n > 0 ? number_format((float) $n, 0, ',', '.') : '';
        $opsi    = function (array $daftar, string $kini): string {
            $o = '';
            foreach ($daftar as $nilai => $label) {
                $o .= '<option value="' . h((string) $nilai) . '"' . ((string) $nilai === $kini ? ' selected' : '') . '>' . h($label) . '</option>';
            }
            return $o;
        };
        $centang = fn(string $nama, bool $on, string $attr = '') => '<input type="checkbox" name="' . $nama . '" value="1"' . ($on ? ' checked' : '') . $mati . $attr . '>';

        // Client dan unit yang sedang terpilih.
        $cliLabel = '';
        foreach ($clients as $cl) if ((int) $cl['id'] === (int) ($offer['client_id'] ?? 0)) { $cliLabel = $cl['company_name'] . ($cl['brand_name'] ? ' (' . $cl['brand_name'] . ')' : ''); break; }
        $unitKini = null;
        foreach ($masters as $m) if ($m['code'] === ($offer['master_code'] ?? '')) { $unitKini = $m; break; }
        $unitLabel = $unitKini ? $unitKini['code'] . ' — ' . $unitKini['label'] : (string) ($offer['master_code'] ?? '');

        // Jumlah slot hanya untuk media yang memang dijual per slot.
        $jenisMedia = strtolower((string) ($unitKini['media_type'] ?? ''));
        $perSlot    = $module === 'media' && ($jenisMedia === 'tvc' || str_starts_with($jenisMedia, 'led'));

        // Harga: kotak yang terlihat adalah harga publish bila diskon dipakai.
        $rateNilai = (float) ($offer['tarif_publish'] ?? 0) > 0 ? (float) $offer['tarif_publish'] : (float) ($offer['unit_rate'] ?? 0);
        $diskonOn  = !empty($offer['diskon_aktif']);
        $diskonRp  = $diskonOn ? (float) ($offer['tarif_diskon'] ?? $offer['unit_rate'] ?? 0) : (float) ($offer['tarif_diskon'] ?? 0);
        $scRp      = (float) ($offer['sc_monthly'] ?? 0);
        $ppnOn     = array_key_exists('ppn_flag', (array) $offer) && ($existing || $draftPost) ? !empty($offer['ppn_flag']) : true;
        $blnNilai  = (float) ($offer['monthly_amount'] ?? 0);
        $angkaLuas = fn($n) => (float) $n > 0 ? rtrim(rtrim(number_format((float) $n, 2, ',', ''), '0'), ',') : '';

        $kembali = $existing ? '?r=offer_view&id=' . (int) $offer['id'] : '?r=offers';
        $judulTambahan = '';
        if ($existing) {
            $judulTambahan = '<span class="fb-no">' . h($offer['offer_no'] ?: 'Nomor terbit saat disimpan')
                . ((int) $offer['revision_count'] > 0 ? ' <small>Revisi ke-' . (int) $offer['revision_count'] . '</small>' : '') . '</span>'
                . (!empty($offer['offer_no']) ? '<a class="fb-b2 kcl" href="?r=offer_print&amp;id=' . (int) $offer['id'] . '" target="_blank" rel="noopener">' . fb_ikon('cetak', 20) . ' PDF</a>' : '');
        }
        $bahan = [
            'id' => (int) ($existing ? $offer['id'] : 0), 'ubah' => $existing, 'bisa' => $editable, 'kotor' => (bool) $draftPost,
            'module' => $module, 'segmen' => ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'],
            'unit' => $unitKini ? ['area' => (float) $unitKini['area_sqm'], 'rate' => (float) $unitKini['rate'], 'cara' => $unitKini['pricing_type']] : null,
            'adaTemplate' => (bool) $tplList, 'perpanjang' => $isRenew,
        ];
        ?>
        <form class="fb no-mobile-cards" method="post" action="?r=offer_save" id="offer-form" autocomplete="off" data-mode="<?= $isBundle ? 'paket' : 'satu' ?>">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="id" value="<?= (int) ($existing ? $offer['id'] : 0) ?>">
            <input type="hidden" name="module" value="<?= h($module) ?>">
            <?php /* Prospeknya ditandai selesai begitu penawaran ini tersimpan. */ ?>
            <?php if ($dariProspek > 0): ?><input type="hidden" name="from_prospect" value="<?= (int) $dariProspek ?>"><?php endif; ?>
            <?php if ($renewFrom > 0): ?><input type="hidden" name="renew_from" value="<?= (int) $renewFrom ?>"><?php endif; ?>

            <?= fb_kepala($judul, $kembali, $existing ? 'Kembali ke penawaran' : 'Daftar penawaran', $judulTambahan) ?>
            <?= fb_nav([['Penyewa', 'Penyewa'], ['Lokasi dan tanggal', 'Lokasi'], ['Harga', 'Harga'], ['Periksa dan simpan', 'Periksa']]) ?>

            <main class="fb-main">
            <div class="fb-isi">
                <?php if ($flash): ?><?= fb_psn($draftPost ? 'salah' : 'tahu', h($flash), 'id="fb-kilat"') ?><?php endif; ?>
                <?php if (!$editable): ?>
                <?= fb_psn('kunci', ($offer['status'] ?? '') === 'cancelled'
                    ? 'Penawaran ini sudah ditutup, jadi isinya terkunci.'
                    : 'Penawaran ini sudah ditandatangani, jadi isinya terkunci. Kalau memang salah, ajukan penghapusan.') ?>
                <?php elseif ($isRenew): ?>
                <?= fb_psn('tahu', '<b>Perpanjangan kontrak.</b> Client, lokasi, PIC, dan harganya diambil dari kontrak sebelumnya. Periksa tanggal dan harganya.') ?>
                <?php endif; ?>

                <?php // ── 1. Penyewa ────────────────────────────────────────────── ?>
                <?= fb_bagian_buka(1, 'Penyewa') ?>
                <?php
                $kotakClient = $editable
                    ? '<input type="text" id="cliSearch" autocomplete="off" placeholder="Ketik nama client" value="' . h($cliLabel) . '">'
                      . '<input type="hidden" name="client_id" id="client_id" value="' . ((int) ($offer['client_id'] ?? 0) ?: '') . '"><div id="cliDrop" class="fb-sr" style="display:none"></div>'
                    : '<input type="text" id="cliSearch-t" value="' . h($cliLabel) . '" disabled><input type="hidden" name="client_id" id="client_id" value="' . (int) ($offer['client_id'] ?? 0) . '">';
                $opsiPic = '<option value="">Pilih PIC</option>';
                foreach ($pics as $p) $opsiPic .= '<option' . ($p['name'] === $picSel ? ' selected' : '') . '>' . h($p['name']) . '</option>';
                $kotakPic = $picKunci !== null
                    ? '<input type="text" id="pic_tampil" value="' . h($picKunci) . '" readonly tabindex="-1"><input type="hidden" name="pic_name" id="pic_name" value="' . h($picKunci) . '">'
                    : '<select name="pic_name" id="pic_name" required' . $mati . '>' . $opsiPic . '</select>';
                $opsiTpl = $tplList ? '' : '<option value="0">Belum ada template</option>';
                foreach ($tplList as $tt) {
                    $persen = (float) ($tt['ppn_persen'] ?? 12);
                    $opsiTpl .= '<option value="' . (int) $tt['id'] . '"' . ((int) $tt['id'] === $tplSel ? ' selected' : '')
                        . ' data-ppn="' . h((string) (!empty($tt['ppn_rumus']) ? $persen / 100 * 11 / 12 : $persen / 100)) . '" data-persen="' . h($angkaLuas($persen)) . '"'
                        . ' data-dp="' . (!empty($tt['dp_required']) ? '1' : '0') . '" data-listrik="' . (int) ($tt['electricity_default'] ?? 0) . '">' . h($tt['name']) . '</option>';
                }
                $opsiRef = '<option value="">Tidak ada</option>';
                foreach ($referrers as $ref) $opsiRef .= '<option' . (($offer['referrer_name'] ?? '') === $ref['name'] ? ' selected' : '') . '>' . h($ref['name']) . '</option>';

                echo fb_g('Siapa penyewanya?',
                    fb_f('Client / Perusahaan', $kotakClient, ['k' => 'client_id', 'untuk' => 'cliSearch', 's' => 'wajib', 'ic' => 'cari', 'w' => 'lebar',
                        'i' => 'Ketik nama perusahaan atau brand, lalu pilih dari daftar.'])
                    . fb_f('Contact person', '<select name="contact_id" id="contact_id"' . $diketik . $mati . '><option value="">Pilih</option></select>',
                        ['k' => 'contact_id', 'untuk' => 'contact_id', 's' => 'auto', 'ic' => 'bawah',
                         'i' => 'Orang yang dituju di surat. Kalau client punya beberapa kontak, pilih salah satu.'])
                    . fb_f('PIC Sales', $kotakPic, ['k' => 'pic_name', 'untuk' => 'pic_name', 's' => 'auto', 'ic' => $picKunci !== null ? 'kunci' : 'bawah',
                        'i' => $picKunci !== null
                            ? 'Mengikuti akun yang sedang masuk. Data lama dan perpanjangan tetap memakai PIC yang sudah tersimpan.'
                            : 'Terisi dari akun yang sedang masuk. Boleh diganti kalau penawaran ini dibuat untuk orang lain.'])
                    . fb_f('Template surat', '<select name="template_id" id="template_id"' . $diketik . $mati . '>' . $opsiTpl . '</select>',
                        ['k' => 'template_id', 'untuk' => 'template_id', 's' => 'auto', 'ic' => 'bawah',
                         'i' => 'Menentukan isi baku surat. Isinya dikunci saat penawaran disimpan, jadi mengubah template nanti tidak mengubah surat ini.'])
                    . fb_f('Referral karyawan', '<select name="referrer_name" id="referrer_name"' . $mati . '>' . $opsiRef . '</select>',
                        ['k' => 'referrer_name', 'untuk' => 'referrer_name', 's' => 'ops', 'ic' => 'bawah',
                         'i' => 'Karyawan yang mereferensikan client ini. Komisinya 1% saat deal.']));
                offer_skrip_ppn();
                ?>
                </section>

                <?php // ── 2. Lokasi dan tanggal ─────────────────────────────────── ?>
                <?= fb_bagian_buka(2, 'Lokasi dan tanggal') ?>
                <div class="fb-pl" data-f="is_bundle" data-s="pilih">
                    <div class="fb-lb"><label id="lb-berapa">Penawaran ini untuk berapa lokasi?</label><?= fb_i('Penawaran paket', 'Paket berisi beberapa booth atau titik dalam satu surat. Paling sedikit 2 lokasi, dan tanggalnya berlaku untuk semuanya.') ?></div>
                    <div class="fb-pil" role="radiogroup" aria-labelledby="lb-berapa">
                        <button type="button" role="radio" data-paket="0" aria-checked="<?= $isBundle ? 'false' : 'true' ?>"<?= $mati ?>><i></i>Satu lokasi</button>
                        <button type="button" role="radio" data-paket="1" aria-checked="<?= $isBundle ? 'true' : 'false' ?>"<?= $mati ?>><i></i>Paket, beberapa lokasi</button>
                    </div>
                    <input type="checkbox" name="is_bundle" id="is_bundle" value="1" hidden<?= $isBundle ? ' checked' : '' ?><?= $mati ?>>
                </div>

                <?php
                $kotakUnit = $editable
                    ? '<input type="text" id="masterSearch" autocomplete="off" placeholder="Ketik kode atau nama unit" value="' . h($unitLabel) . '">'
                      . '<input type="hidden" name="master_code" id="master_code" value="' . h($offer['master_code'] ?? '') . '"><div id="masterDrop" class="fb-sr"></div>'
                    : '<input type="text" value="' . h($unitLabel) . '" disabled><input type="hidden" name="master_code" id="master_code" value="' . h($offer['master_code'] ?? '') . '">';
                echo fb_g('Di mana lokasinya?',
                    fb_f('Unit / Lokasi', $kotakUnit, ['k' => 'master_code', 'untuk' => 'masterSearch', 's' => 'wajib', 'ic' => 'cari', 'w' => 'lebar',
                        'i' => 'Hanya unit Exhibition. Gudang dan media tidak lewat Surat Penawaran, dokumennya SKS dan FU.'])
                    . '<div class="lebar fb-psn" id="fb-cek-lokasi" hidden></div>'
                    . fb_f('Luas', '<input type="number" step="0.01" min="0" inputmode="decimal" name="area_sqm" id="area_sqm" placeholder="0" value="' . h(angka_input($offer['area_sqm'] ?? '')) . '"' . $mati . '>',
                        ['k' => 'area_sqm', 'untuk' => 'area_sqm', 's' => 'auto', 'suf' => 'm²', 'ubah' => $editable, 'i' => 'Terisi dari data unit, boleh diubah.'])
                    . fb_f('Ukuran di surat', '<input type="text" name="ukuran" id="ukuran" maxlength="60" placeholder="3 x 4 m" value="' . h((string) ($offer['ukuran'] ?? '')) . '"' . $mati . '>',
                        ['k' => 'ukuran', 'untuk' => 'ukuran', 's' => 'ops', 'i' => 'Kalau diisi, ini yang tercetak di kolom Luas. Kalau kosong, yang tercetak luasnya.'])
                    . fb_f('Keterangan untuk tim', '<input type="text" name="keterangan" id="keterangan" placeholder="Harga paket" value="' . $v('keterangan') . '"' . $mati . '>',
                        ['k' => 'keterangan', 'untuk' => 'keterangan', 's' => 'ops', 'i' => 'Terbaca di daftar penawaran, transaksi, dan laporan. Kalimat untuk client ditulis di Template Penawaran, bukan di sini.'])
                    . ($module === 'media'
                        ? fb_f('Jumlah slot', '<input type="number" name="slots" id="slots_input" min="1" value="' . $v('slots', '1') . '"' . $mati . '>',
                            ['k' => 'slots', 'untuk' => 'slots_input', 's' => 'auto', 'attr' => 'id="slots_wrap"' . ($perSlot ? '' : ' style="display:none"'),
                             'i' => 'Satu media berisi 12 slot video. Isi jumlah slot yang dibeli. Ikut mengalikan harga.'])
                        : '<input type="hidden" name="slots" value="1">'),
                    ['id' => 'sp-lokasi', 'attr' => 'data-untuk="satu"']);

                // Baris paket. Harga, DP, dan deposit tiap lokasi ikut di barisnya
                // sebagai kolom tersembunyi; kotaknya ditampilkan di bagian Harga.
                $baris = '';
                foreach ($bundleRows ?: [[], []] as $br) {
                    $seg = in_array($br['segment'] ?? 'cl', ['cl', 'media', 'gudang'], true) ? ($br['segment'] ?? 'cl') : 'cl';
                    $baris .= '<tr class="bundle-row">'
                        . '<td data-j="Jenis"><div class="fb-in ada-ic"><select name="item_segment[]" aria-label="Jenis"' . $mati . '>' . $opsi(['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'], $seg) . '</select><u>' . fb_ikon('bawah', 19) . '</u></div></td>'
                        . '<td data-j="Unit / titik"><div class="fb-in ada-ic"><input type="text" class="item-cari" autocomplete="off" placeholder="Cari unit" aria-label="Unit atau titik" value="' . h(_offer_label_unit($mastersSeg[$seg] ?? [], (string) ($br['master_code'] ?? ''))) . '"' . $mati . '>'
                        . '<input type="hidden" name="item_master_code[]" class="item-kode" value="' . h($br['master_code'] ?? '') . '"><u>' . fb_ikon('cari', 19) . '</u></div></td>'
                        . '<td data-j="Nama di surat"><div class="fb-in"><input type="text" class="item-nama" name="item_name[]" placeholder="Mengikuti unit" aria-label="Nama di surat" value="' . h($br['name'] ?? '') . '"' . $mati . '></div></td>'
                        . '<td data-j="Luas"><div class="fb-in"><input type="text" inputmode="decimal" class="item-area" name="item_area[]" placeholder="0" aria-label="Luas" value="' . h((string) ($br['area'] ?? '')) . '"' . $mati . '><b class="suf">m²</b></div></td>'
                        . '<td class="hps"><input type="hidden" class="item-harga" name="item_monthly[]" value="' . h($rp($br['monthly'] ?? 0)) . '"><input type="hidden" name="item_dp[]" value="' . h($rp($br['dp'] ?? 0)) . '"><input type="hidden" name="item_deposit[]" value="' . h($rp($br['deposit'] ?? 0)) . '">'
                        . ($editable ? '<button type="button" class="fb-hps bundle-del" aria-label="Hapus lokasi ini">' . fb_ikon('buang', 21) . '<span>Hapus lokasi ini</span></button>' : '') . '</td></tr>';
                }
                $bentrokHtml = '';
                if ($bentrokKini && $editable) {
                    $daftarBentrok = '';
                    foreach ($bentrokKini as $c) $daftarBentrok .= '<br>' . h(_offer_conflict_text($c));
                    $bentrokHtml = '<div class="lebar" id="fb-bentrok">' . fb_psn('salah', '<b>Lokasinya bentrok dengan penawaran lain.</b>' . $daftarBentrok . '<br>Ganti tanggal atau lokasinya, atau tutup dulu penawaran yang lain itu.')
                        . '<label class="fb-ck" data-f="abaikan_bentrok">' . $centang('abaikan_bentrok', !empty($draftPost['abaikan_bentrok']), ' id="abaikan_bentrok"') . '<i>' . fb_ikon('ok', 20) . '</i><b>Tetap simpan walau bentrok</b></label>'
                        . fb_f('Alasan tetap disimpan', '<input type="text" name="alasan_bentrok" id="alasan_bentrok" placeholder="Sudah disepakati berbagi tempat" value="' . h((string) ($draftPost['alasan_bentrok'] ?? '')) . '">',
                            ['k' => 'alasan_bentrok', 'untuk' => 'alasan_bentrok', 's' => 'wajib', 'i' => 'Tercatat di Activity Log.']) . '</div>';
                }
                echo fb_g('Lokasi di dalam paket',
                    '<table class="fb-tb" id="bundle-table"><thead><tr><th style="width:158px">Jenis</th><th style="width:29%">Unit / titik<em class="w">Wajib</em></th>'
                    . '<th><span>Nama di surat' . fb_i('Nama di surat', 'Terisi dari nama unit kalau dikosongkan.') . '</span><em>Boleh kosong</em></th>'
                    . '<th style="width:122px"><span>Luas' . fb_i('Luas', 'Dipakai untuk membagi nilai paket. Kalau ada yang kosong, nilainya dibagi rata.') . '</span></th><th style="width:50px"></th></tr></thead>'
                    . '<tbody id="bundle-body">' . $baris . '</tbody></table>'
                    . ($editable ? '<button type="button" class="fb-b3" id="bundle-add">' . fb_ikon('plus', 20) . 'Tambah lokasi</button>' : '')
                    . '<div class="lebar fb-psn" id="fb-cek-paket" hidden></div><p class="fb-pe" id="fb-pe-paket" hidden></p>' . $bentrokHtml,
                    ['id' => 'spk-lok', 'polos' => true, 'attr' => 'data-untuk="paket"']);

                $tombolLama = '';
                foreach ([1 => '1 bulan', 3 => '3 bulan', 6 => '6 bulan', 12 => '1 tahun', 0 => 'Lainnya'] as $n => $t) $tombolLama .= '<button type="button" data-bln="' . $n . '" aria-pressed="false"' . $mati . '>' . $t . '</button>';
                echo fb_g('Kapan sewanya?',
                    '<div class="lebar fb-cp" id="fb-lama" role="group" aria-label="Lama sewa"><span>Lama sewa</span>' . $tombolLama . '</div>'
                    . fb_f('Tanggal mulai', '<input type="date" name="start_date" id="start_date" data-tampil="panjang" placeholder="Pilih tanggal" value="' . $v('start_date') . '" required' . $mati . '>',
                        ['k' => 'start_date', 'untuk' => 'start_date', 's' => 'wajib', 'ic' => 'kal'])
                    . fb_f('Tanggal selesai', '<input type="date" name="end_date" id="end_date" data-tampil="panjang" placeholder="Mengikuti lama sewa" value="' . $v('end_date') . '" required' . $mati . '>',
                        ['k' => 'end_date', 'untuk' => 'end_date', 's' => 'auto', 'ic' => 'kal', 'ubah' => $editable, 'i' => 'Mengikuti lama sewa. Boleh diubah kalau berbeda.'])
                    . '<div class="lebar fb-psn kurang" id="fb-cek-tanggal" hidden></div>',
                    ['id' => 'sp-tgl']);
                ?>
                </section>

                <?php // ── 3. Harga ──────────────────────────────────────────────── ?>
                <?= fb_bagian_buka(3, 'Harga') ?>
                <?php
                $caraHarga = ['daily_area' => 'Per m² / hari', 'monthly_area' => 'Per m² / bulan', 'daily_slot' => 'Per slot / hari',
                              'daily_point' => 'Per titik / hari', 'monthly' => 'Per bulan', 'fixed' => 'Satu nilai untuk seluruh sewa'];
                $ptKini = (string) ($offer['pricing_type'] ?? '') ?: 'daily_area';
                echo fb_g('Berapa harganya?',
                    fb_f('Cara hitung harga', '<select name="pricing_type" id="pricing_type"' . $diketik . $mati . '>' . $opsi($caraHarga, $ptKini) . '</select>',
                        ['k' => 'pricing_type', 'untuk' => 'pricing_type', 's' => 'auto', 'ic' => 'bawah',
                         'i' => 'Terisi dari data unit, boleh diubah. Menentukan arti kotak harga di sebelahnya dan satuan yang tercetak di surat.'])
                    . fb_f('Harga sewa', '<input type="text" inputmode="numeric" id="unit_rate_fmt" placeholder="0" value="' . h($rp($rateNilai)) . '"' . $mati . '>'
                        . '<input type="hidden" name="unit_rate" id="unit_rate" value="' . ($rateNilai > 0 ? (int) $rateNilai : '') . '">',
                        ['k' => 'unit_rate', 'untuk' => 'unit_rate_fmt', 'lbid' => 'lb-harga', 's' => 'auto', 'pre' => 'Rp', 'ubah' => $editable,
                         'i' => 'Terisi dari data unit, boleh diubah. Kalau dikosongkan, barisnya tidak tercetak di surat, PDF, maupun halaman tanda tangan client.'])
                    . fb_f('Total sewa', '<input type="text" id="fb-total" value="" readonly tabindex="-1" placeholder="0">',
                        ['k' => 'total_calculated', 's' => 'hitung', 'pre' => 'Rp', 'bwh' => '', 'i' => 'Dihitung CLARA dari harga dan lama sewa. Tidak bisa diketik.'])
                    . fb_f('Harga hasil nego', '<input type="text" inputmode="numeric" id="override_fmt" placeholder="Tidak ada nego"' . $mati . '>'
                        . '<input type="hidden" name="override_amount" id="override_amount" value="' . ((int) (float) ($offer['override_amount'] ?? 0) ?: '') . '">',
                        ['k' => 'override_amount', 'untuk' => 'override_fmt', 's' => 'ops', 'pre' => 'Rp',
                         'i' => 'Isi hanya kalau nilai akhirnya berbeda dari Total sewa. Kalau diisi, angka ini yang dipakai.'])
                    . fb_f('Harga per bulan di surat', '<input type="text" inputmode="numeric" id="monthly_disp" placeholder="Tidak tercetak" value="' . h($rp($blnNilai)) . '"' . $mati . '>'
                        . '<input type="hidden" name="monthly_amount" id="monthly_amount" value="' . ($blnNilai > 0 ? (int) $blnNilai : '') . '">',
                        ['k' => 'monthly_amount', 'untuk' => 'monthly_disp', 's' => 'ops', 'pre' => 'Rp',
                         'i' => 'Kalau kosong, tidak tercetak di surat mana pun. Kontrak 1 bulan tidak perlu diisi, karena angkanya sama dengan total sewa.']),
                    ['id' => 'sp-harga', 'attr' => 'data-untuk="satu"']);

                $barisTier = '';
                foreach ($tierRows ?: [['area_sqm' => '', 'rate_per_sqm' => '', 'label' => '']] as $t) {
                    $barisTier .= '<tr><td data-j="Luas"><div class="fb-in"><input type="text" inputmode="decimal" class="tier-luas" name="tier_luas[]" placeholder="0" aria-label="Luas tingkatan" value="' . h($angkaLuas($t['area_sqm'] ?? 0)) . '"' . $mati . '><b class="suf">m²</b></div></td>'
                        . '<td data-j="Harga per m² per hari"><div class="fb-in"><b class="pre">Rp</b><input type="text" inputmode="numeric" class="tier-tarif" placeholder="0" aria-label="Harga per m² per hari" value="' . h($rp($t['rate_per_sqm'] ?? 0)) . '"' . $mati . '><input type="hidden" name="tier_tarif[]" value="' . (int) ($t['rate_per_sqm'] ?? 0) . '"></div></td>'
                        . '<td data-j="Keterangan"><div class="fb-in"><input type="text" name="tier_label[]" placeholder="Harga sewa 75%" aria-label="Keterangan tingkatan" value="' . h($t['label'] ?? '') . '"' . $mati . '></div></td>'
                        . '<td class="hps">' . ($editable ? '<button type="button" class="fb-hps tier-hapus" aria-label="Hapus tingkatan ini">' . fb_ikon('buang', 21) . '<span>Hapus tingkatan ini</span></button>' : '') . '</td></tr>';
                }
                echo fb_g('Harga tiap lokasi',
                    '<table class="fb-tb" id="fb-harga-lokasi"><thead><tr><th style="width:26%">Lokasi</th><th>Harga per bulan<em class="w">Wajib</em></th><th>DP<em>Boleh kosong</em></th><th>Deposit<em>Boleh kosong</em></th></tr></thead><tbody></tbody><tfoot></tfoot></table>'
                    . '<div class="fb-sws">' . fb_sw('Harga per m² bertingkat untuk seluruh paket', $centang('pakai_tier', (bool) $tierRows, ' id="pakai_tier"'), ['k' => 'pakai_tier', 'polos' => true,
                        'i' => 'Dipakai kalau tarifnya berbeda menurut luas, misalnya 48 m² pertama satu tarif dan sisanya tarif lain. Harga tiap lokasi dihitung otomatis menurut luasnya.',
                        'isi' => '<div id="tier-box"><table class="fb-tb" id="tier-tabel"><thead><tr><th style="width:21%">Luas<em class="w">Wajib</em></th><th style="width:33%">Harga per m² per hari<em class="w">Wajib</em></th><th>Keterangan<em>Boleh kosong</em></th><th style="width:50px"></th></tr></thead><tbody>' . $barisTier . '</tbody></table>'
                            . ($editable ? '<button type="button" class="fb-b3" id="tier-tambah">' . fb_ikon('plus', 20) . 'Tambah tingkatan</button>' : '')
                            . '<div class="fb-psn tahu" id="fb-tier-ringkas" hidden></div></div>']) . '</div>',
                    ['id' => 'spk-harga', 'polos' => true, 'attr' => 'data-untuk="paket"']);

                // ── Biaya lain ──
                $listrikHtml = '';
                if ($module === 'cl') {
                    $opsiSatuan = '<option value="0"' . ($listrikUnit <= 0 ? ' selected' : '') . '>Otomatis</option>';
                    for ($u = 1; $u <= 12; $u++) $opsiSatuan .= '<option value="' . $u . '"' . ($listrikUnit === $u ? ' selected' : '') . '>' . $u . ' ×</option>';
                    $listrikHtml = fb_sw('Listrik', $centang('electricity_flag', $listrikOn, ' id="listrik_on"'), ['k' => 'electricity_flag', 'tiga' => true, 'i' => 'Nyalakan kalau client ditagih listrik.',
                        'isi' => fb_f('Listrik per bulan', '<input type="text" inputmode="numeric" id="listrik_fmt" placeholder="150.000" value="' . h($rp($listrikRp)) . '"' . ($diketik !== '' ? ' data-manual="1"' : '') . $diketik . $mati . '><input type="hidden" name="electricity_monthly" id="listrik_val" value="' . (int) $listrikRp . '">',
                                ['k' => 'electricity_monthly', 'untuk' => 'listrik_fmt', 's' => 'auto', 'pre' => 'Rp', 'i' => 'Angka standarnya mengikuti template, biasanya Rp 150.000 untuk 30 hari. Boleh diubah.'])
                            . fb_f('Jumlah satuan', '<select name="electricity_units" id="listrik_unit"' . $mati . '>' . $opsiSatuan . '</select>',
                                ['k' => 'electricity_units', 'untuk' => 'listrik_unit', 's' => 'auto', 'ic' => 'bawah', 'i' => '1 satuan sama dengan 30 hari. Otomatis berarti mengikuti lama sewa; bisa juga dipilih sendiri dari 1 sampai 12 ×.'])
                            . fb_f('Total listrik', '<input type="text" inputmode="numeric" id="listrik_total" placeholder="Otomatis" value="' . h($rp($listrikTotal)) . '"' . $mati . '><input type="hidden" name="electricity_amount" id="listrik_total_val" value="' . (int) $listrikTotal . '">',
                                ['k' => 'electricity_amount', 'untuk' => 'listrik_total', 's' => 'auto', 'pre' => 'Rp', 'bwh' => '', 'i' => 'Belum termasuk PPN. Kalau diketik sendiri, angka ini yang dipakai dan Jumlah satuan dikunci.'])]);
                }
                echo fb_g('Biaya lain', '<div class="fb-sws">' . $listrikHtml
                    . fb_sw('PPN <span id="fb-ppn-persen">12</span>%', $centang('ppn_flag', $ppnOn, ' id="ppn_flag"'), ['k' => 'ppn_flag', 'i' => 'Matikan kalau harganya bersih. Baris PPN tidak akan tercetak di surat.'])
                    . fb_sw('Service charge', $centang('sc_flag', !empty($offer['sc_flag']), ' id="sc_flag"'), ['k' => 'sc_flag', 'i' => 'Ditagih per bulan dan tercetak sebagai bagian tersendiri di surat.',
                        'isi' => fb_f('Service charge per bulan', '<input type="text" inputmode="numeric" id="sc_fmt" placeholder="500.000" value="' . h($rp($scRp)) . '"' . $mati . '><input type="hidden" name="sc_monthly" id="sc_monthly" value="' . ($scRp > 0 ? (int) $scRp : '') . '">',
                            ['k' => 'sc_monthly', 'untuk' => 'sc_fmt', 's' => 'wajib', 'pre' => 'Rp', 'bwh' => ''])])
                    . fb_sw('Tampilkan harga diskon', $centang('diskon_aktif', $diskonOn, ' id="diskon_aktif"'), ['k' => 'diskon_aktif', 'attr' => 'data-untuk="satu"', 'i' => 'Harga di atas menjadi harga publish. Surat memuat potongan dan persentasenya.',
                        'isi' => fb_f('Harga setelah diskon', '<input type="text" inputmode="numeric" id="publish_fmt" placeholder="13.500.000" value="' . h($rp($diskonRp)) . '"' . $mati . '><input type="hidden" name="tarif_diskon" id="tarif_diskon" value="' . (int) $diskonRp . '">',
                            ['k' => 'tarif_diskon', 'untuk' => 'publish_fmt', 's' => 'wajib', 'pre' => 'Rp', 'bwh' => '', 'i' => 'Harga nego untuk client, harus lebih kecil dari harga di atas.'])])
                    . '</div>', ['id' => 'sp-biaya', 'polos' => true]);

                // Nominal DP dan deposit dari data tersimpan apa adanya; sisanya dihitung.
                $dpNilai  = $draftPost ? (empty($draftPost['_dp_ketik']) ? '' : (string) (int) (float) ($offer['dp_amount'] ?? 0)) : ($existing ? (string) (int) (float) ($offer['dp_amount'] ?? 0) : '');
                $depNilai = $draftPost ? (empty($draftPost['_deposit_ketik']) ? '' : (string) (int) (float) ($offer['deposit_amount'] ?? 0)) : ($existing ? (string) (int) (float) ($offer['deposit_amount'] ?? 0) : '');
                echo fb_g('<span data-untuk="satu"><span class="fb-ada-dp">DP dan deposit</span><span class="fb-tanpa-dp">Deposit</span></span><span data-untuk="paket">Deposit</span>',
                    fb_f('DP berapa bulan', '<input type="number" step="0.5" min="0" inputmode="decimal" name="dp_months" id="dp_months" placeholder="0" value="' . $v('dp_months', '1') . '"' . $diketik . $mati . '>',
                        ['k' => 'dp_months', 'untuk' => 'dp_months', 's' => 'auto', 'suf' => 'bulan', 'w' => 'fb-ada-dp', 'attr' => 'data-untuk="satu"', 'bwh' => '', 'i' => 'Kalau tidak ada DP, tulis 0 atau kosongkan. Nominalnya ikut nol.'])
                    . fb_f('Nominal DP', '<input type="text" inputmode="numeric" id="dp_fmt" placeholder="0"' . $mati . '><input type="hidden" name="dp_amount" id="dp_amount" value="' . $dpNilai . '"><input type="hidden" name="_dp_ketik" id="dp_ketik" value="">',
                        ['k' => 'dp_amount', 'untuk' => 'dp_fmt', 's' => 'auto', 'pre' => 'Rp', 'ubah' => $editable, 'w' => 'fb-ada-dp', 'attr' => 'data-untuk="satu"', 'i' => 'Harga sebulan × jumlah bulannya. Kalau diketik sendiri, angkanya tidak ditimpa lagi.'])
                    . fb_f('Deposit berapa bulan', '<input type="number" step="0.5" min="0" inputmode="decimal" name="deposit_months" id="deposit_months" placeholder="0" value="' . $v('deposit_months', '1') . '"' . $diketik . $mati . '>',
                        ['k' => 'deposit_months', 'untuk' => 'deposit_months', 's' => 'auto', 'suf' => 'bulan', 'attr' => 'data-untuk="satu"', 'bwh' => '', 'i' => 'Kalau tidak ada deposit, tulis 0 atau kosongkan. Nominalnya ikut nol.'])
                    . fb_f('Nominal deposit', '<input type="text" inputmode="numeric" id="dep_fmt" placeholder="0"' . $mati . '><input type="hidden" name="deposit_amount" id="deposit_amount" value="' . $depNilai . '"><input type="hidden" name="_deposit_ketik" id="deposit_ketik" value="">',
                        ['k' => 'deposit_amount', 'untuk' => 'dep_fmt', 's' => 'auto', 'pre' => 'Rp', 'ubah' => $editable, 'attr' => 'data-untuk="satu"', 'i' => 'Harga sebulan × jumlah bulannya. Kalau diketik sendiri, angkanya tidak ditimpa lagi.'])
                    . fb_sw('Deposit sudah dibayar', $centang('deposit_paid', !empty($offer['deposit_paid']), ' id="deposit_paid"'), ['k' => 'deposit_paid', 'w' => 'lebar', 'i' => 'Tetap tercantum di surat, tetapi tidak ditambahkan ke Grand Total.']),
                    ['id' => 'sp-dp']);

                // ── Lipatan: harga bertahap ──
                $barisTahap = '';
                foreach ($tahapHarga ?: [['from' => '', 'amount' => '', 'label' => '']] as $t) {
                    $barisTahap .= '<tr><td data-j="Berlaku mulai"><div class="fb-in ada-ic"><input type="date" name="tahap_mulai[]" data-tampil="panjang" placeholder="Pilih tanggal" aria-label="Berlaku mulai" value="' . h($t['from'] ?? '') . '"' . $mati . '><u>' . fb_ikon('kal', 19) . '</u></div></td>'
                        . '<td data-j="Harga per bulan"><div class="fb-in"><b class="pre">Rp</b><input type="text" inputmode="numeric" class="tahap-nilai" placeholder="0" aria-label="Harga per bulan" value="' . h($rp($t['amount'] ?? 0)) . '"' . $mati . '><input type="hidden" name="tahap_nilai[]" value="' . (int) ($t['amount'] ?? 0) . '"></div></td>'
                        . '<td data-j="Keterangan"><div class="fb-in"><input type="text" name="tahap_label[]" placeholder="Tahun 1-2" aria-label="Keterangan tahap" value="' . h($t['label'] ?? '') . '"' . $mati . '></div></td>'
                        . '<td class="hps">' . ($editable ? '<button type="button" class="fb-hps tahap-hapus" aria-label="Hapus tahap ini">' . fb_ikon('buang', 21) . '<span>Hapus tahap ini</span></button>' : '') . '</td></tr>';
                }
                echo fb_lipat('Harga bertahap', 'Tidak ada',
                    '<table class="fb-tb" id="tahap-tabel"><thead><tr><th style="width:31%">Berlaku mulai</th><th style="width:29%">Harga per bulan</th><th>Keterangan<em>Boleh kosong</em></th><th style="width:50px"></th></tr></thead><tbody>' . $barisTahap . '</tbody></table>'
                    . ($editable ? '<button type="button" class="fb-b3" id="tahap-tambah">' . fb_ikon('plus', 20) . 'Tambah tahap</button>' : '')
                    . '<div class="fb-psn" id="fb-tahap-ringkas" hidden></div>',
                    ['id' => 'sp-tahap', 'attr' => 'data-untuk="satu"', 'i' => 'Untuk kontrak yang harganya berubah di tengah jalan. Tiap tahap berlaku sampai tahap berikutnya mulai, dan tahap terakhir sampai kontrak selesai. Kosong berarti satu harga untuk seluruh masa sewa.']);

                // ── Lipatan: pencatatan income ──
                echo fb_lipat('Pencatatan income', 'Otomatis',
                    '<div class="fb-grid">'
                    . fb_f('Income dicatat', '<select name="billing_method" id="billing_method"' . $mati . '>' . $opsi(['' => 'Otomatis, mengikuti lama sewa', 'anchor_cycle' => 'Sekaligus di satu bulan', 'spread' => 'Dibagi rata tiap bulan'], (string) ($offer['billing_method'] ?? '')) . '</select>',
                        ['k' => 'billing_method', 'untuk' => 'billing_method', 's' => 'auto', 'ic' => 'bawah', 'i' => 'Otomatis: kontrak lebih dari 1 bulan dibagi tiap bulan. Satu periode dicatat utuh di bulan mulai, juga kalau melewati pergantian bulan.'])
                    . fb_f('Dicatat di bulan', '<select name="cycle_recognition" id="cycle_recognition"' . $mati . '>' . $opsi(['cycle_start' => 'Bulan awal', 'cycle_end' => 'Bulan akhir'], ($offer['cycle_recognition'] ?? '') === 'cycle_end' ? 'cycle_end' : 'cycle_start') . '</select>',
                        ['k' => 'cycle_recognition', 'untuk' => 'cycle_recognition', 's' => 'auto', 'ic' => 'bawah', 'attr' => 'id="cycle_wrap"', 'i' => 'Tiap siklus dicatat di bulan awalnya atau bulan akhirnya.'])
                    . '</div><div class="fb-sws">'
                    . fb_sw('Hitung per hari di bulan yang tidak penuh', $centang('prorata_kalender', !empty($offer['prorata_kalender']), ' id="prorata_kalender" data-kunci="' . ($editable ? '' : '1') . '"'), ['k' => 'prorata_kalender', 'attr' => 'data-untuk="satu"',
                        'i' => 'Nyalakan kalau sewa tidak mulai tanggal 1. Contoh: 11 s/d 30 November dihitung 20/30 bulan, sisanya bulan penuh. Hanya untuk harga per bulan dan per m² per bulan.'])
                    . fb_sw('Recurring', $centang('recurring_flag', !empty($offer['recurring_flag']), ' id="recurring_flag"'), ['k' => 'recurring_flag', 'i' => 'Dihitung sebagai Recurring di Dashboard dan Laporan. Menyala sendiri kalau income-nya dibagi rata tiap bulan.'])
                    . '</div><h4>Pembagian income per bulan</h4><div id="fb-income"></div>',
                    ['id' => 'sp-income']);
                ?>
                </section>

                <?php // ── 4. Periksa dan simpan ─────────────────────────────────── ?>
                <?= fb_bagian_buka(4, 'Periksa dan simpan') ?>
                <div id="fb-periksa"></div>
                <?php
                if ($existing && $editable) {
                    echo fb_g('', fb_f('Apa yang diubah?', '<input type="text" name="rev_note" id="rev_note" placeholder="Harga turun jadi 13,5 juta" value="' . h((string) ($draftPost['rev_note'] ?? '')) . '">',
                        ['k' => 'rev_note', 'untuk' => 'rev_note', 's' => 'ops', 'w' => 'lebar', 'i' => 'Tercatat di riwayat revisi penawaran.']), ['id' => 'sp-rev']);
                }
                ?>
                <section class="fb-g" id="sp-simpan">
                    <?php if ($editable): ?>
                    <label class="fb-ck" id="fb-ck-periksa"><input type="checkbox" id="fb-sudah"><i><?= fb_ikon('ok', 20) ?></i><b><span data-untuk="satu">Harga, tanggal, dan lokasi sudah saya periksa</span><span data-untuk="paket">Harga, tanggal, dan semua lokasi sudah saya periksa</span></b></label>
                    <button type="button" class="fb-psn salah" id="fb-belum" hidden></button>
                    <?php endif; ?>
                    <div class="fb-tbl">
                        <a class="fb-b4" href="<?= h($existing ? $kembali : '?r=offers') ?>"><?= $editable ? 'Batal' : 'Kembali' ?></a><s></s>
                        <?php if ($editable): ?>
                        <button type="submit" class="fb-b2" formaction="?r=offer_preview" formtarget="pratinjau-surat" formnovalidate data-contoh><?= fb_ikon('mata', 21) ?> Lihat contoh surat</button>
                        <button type="submit" class="fb-b1" data-simpan><?= $existing ? 'Simpan revisi' : 'Simpan penawaran' ?></button>
                        <?php elseif (!empty($offer['offer_no'])): ?>
                        <a class="fb-b2" href="?r=offer_print&amp;id=<?= (int) $offer['id'] ?>" target="_blank" rel="noopener"><?= fb_ikon('cetak', 21) ?> Lihat surat</a>
                        <?php endif; ?>
                    </div>
                </section>
                </section>
                <p class="fb-kelama" data-tampilan-form><a href="<?= h(offer_form_tautan('lama')) ?>">Pakai tampilan lama</a></p>
            </div>

            <?php // ── Ringkasan: selalu terlihat di laptop, dibuka dari bawah di HP ── ?>
            <div class="fb-tirai" id="fb-tirai" hidden></div>
            <aside class="fb-ring" id="fb-ring" aria-label="Ringkasan">
                <h3>Ringkasan<button type="button" class="fb-tutup" aria-label="Tutup ringkasan">Tutup</button></h3>
                <dl id="fb-ring-isi"></dl>
                <div class="fb-rk">
                <div class="fb-tot"><span>Total dibayar client</span><b id="fb-grand">Rp 0</b></div>
                <p class="fb-ctt" id="fb-ring-catatan" hidden></p>
                <?php if ($editable): ?>
                <button type="button" class="fb-b1" data-ke="4">Periksa dan simpan</button>
                <button type="submit" class="fb-lihat" formaction="?r=offer_preview" formtarget="pratinjau-surat" formnovalidate data-contoh><?= fb_ikon('mata') ?> Lihat contoh surat</button>
                <?php endif; ?>
                </div>
            </aside>
            </main>

            <div class="fb-bilah">
                <button type="button" class="fb-bt" aria-controls="fb-ring"><small>Total dibayar client <?= fb_ikon('atas', 16) ?></small><b id="fb-grand2">Rp 0</b></button>
                <?php if ($editable): ?><button type="button" class="fb-b1" data-bilah>Periksa</button><?php endif; ?>
            </div>

            <?php /* Kotak keluaran milik skrip bersama yang tidak ditampilkan di sini. */ ?>
            <div hidden><input type="text" id="total_calc" readonly tabindex="-1"><input type="hidden" name="total_calculated" id="total_calc_h" value="<?= $v('total_calculated') ?>">
                <div id="listrik_box"></div><div id="tpl-note"></div><div id="tier-ringkas"></div><div id="tahap-ringkas"></div></div>
        </form>

        <script>window.FB_SP = <?= json_encode($bahan, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;</script>
        <?php $ver = fn(string $f) => 'assets/' . $f . '?v=' . (int) @filemtime(__DIR__ . '/../../public/assets/' . $f); ?>
        <script src="<?= $ver('form-baru.js') ?>"></script>
        <?php
        if ($module === 'cl') offer_skrip_listrik();
        offer_skrip_form(['contacts' => $contacts, 'contact_id' => (int) ($offer['contact_id'] ?? 0), 'mastersSeg' => $mastersSeg, 'masters' => $masters,
                          'module' => $module, 'dariKalender' => $dariKalender, 'clients' => $clients]);
        ?>
        <script src="<?= $ver('form-baru-sp.js') ?>"></script>
        <?php
    });
}
