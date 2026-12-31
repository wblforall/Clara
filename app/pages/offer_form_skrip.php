<?php
/**
 * Skrip formulir Surat Penawaran, dipakai bersama oleh tampilan lama
 * (offers.php) dan tampilan baru (offer_form_baru.php).
 *
 * Satu salinan saja: rumus dan aturan pengisian kedua tampilan tidak boleh
 * berbeda, karena keduanya mengirim ke offer_save yang sama. Tampilan baru
 * menitip beberapa kait kecil di sini: id bundleDrop, dan peristiwa clara:unit,
 * clara:lokasi, clara:template, serta clara:hitung. Tampilan lama tidak mendengarkannya.
 */

/** Tarif PPN milik template yang sedang dipilih. Dipasang sebelum skrip lain. */
function offer_skrip_ppn(): void
{
    ?>
<script>
window.claraPpnTarif = function () {
    var sel = document.querySelector('select[name="template_id"]');
    var opt = sel && sel.options[sel.selectedIndex];
    var v = opt ? parseFloat(opt.getAttribute('data-ppn')) : NaN;
    return (isFinite(v) && v > 0) ? v : (11 / 12 * 0.12);
};
</script>
<?php
}

/** Hitungan listrik: per bulan, jumlah satuan, dan total. */
function offer_skrip_listrik(): void
{
    ?>
<script>
(function () {
    var on = document.getElementById('listrik_on'),
        fmt = document.getElementById('listrik_fmt'),
        val = document.getElementById('listrik_val'),
        box = document.getElementById('listrik_box'),
        info = document.getElementById('listrik_info'),
        d1 = document.getElementById('start_date'),
        d2 = document.getElementById('end_date');
    if (!on || !fmt) return;

    // Bulan listrik dihitung dari LAMA HARI sewa (30 hari = 1 bulan,
    // dibulatkan, minimal 1) — rumusnya sama persis dengan
    // offer_listrik_bulan() di PHP supaya angka di layar dan di surat
    // tidak pernah berbeda.
    function hari() {
        if (!d1 || !d2 || !d1.value || !d2.value) return 0;
        var a = new Date(d1.value), b = new Date(d2.value);
        if (isNaN(a) || isNaN(b) || b < a) return 0;
        return Math.floor((b - a) / 86400000) + 1;
    }
    var unitSel = document.getElementById('listrik_unit'),
        unitInfo = document.getElementById('listrik_unit_info'),
        unitWrap = document.getElementById('listrik_unit_wrap');
    function satuanOtomatis() {
        var h = hari();
        return h > 0 ? Math.max(1, Math.round(h / 30)) : 1;
    }
    // Jumlah satuan: pilihan sendiri menang atas hitungan otomatis.
    function bulan() {
        var pilih = unitSel ? parseInt(unitSel.value, 10) || 0 : 0;
        return pilih > 0 ? pilih : satuanOtomatis();
    }
    function angka() { return parseInt((fmt.value || '').replace(/\D/g, ''), 10) || 0; }
    var totWrap = document.getElementById('listrik_total_wrap'),
        totBox  = document.getElementById('listrik_total'),
        totVal  = document.getElementById('listrik_total_val'),
        totInfo = document.getElementById('listrik_total_info');
    // Sudah ada isinya saat halaman dibuka = pernah diketik sendiri.
    if (totBox && totBox.value.replace(/\D/g, '') !== '') totBox.dataset.manual = '1';
    function angkaTot() { return parseInt((totBox.value || '').replace(/\D/g, ''), 10) || 0; }
    function gambar() {
        box.style.display = on.checked ? 'flex' : 'none';
        if (totWrap) totWrap.style.display = on.checked ? '' : 'none';
        val.value = on.checked ? angka() : 0;
        if (info) info.style.display = on.checked ? '' : 'none';
        if (!on.checked) return;
        var n = bulan(), t = angka(), h = hari();
        var rp = function (x) { return 'Rp ' + (x || 0).toLocaleString('id-ID'); };
        var ppn = Math.round(n * t * claraPpnTarif());

        // "Sedang/pernah diketik sendiri" — kotaknya tidak ditimpa,
        // termasuk saat isinya baru dikosongkan untuk diganti.
        if (unitWrap) unitWrap.style.display = on.checked ? '' : 'none';
        var manual = totBox && totBox.dataset.manual === '1';
        var adaTotal = manual && angkaTot() > 0;
        if (unitSel) unitSel.disabled = adaTotal;
        if (unitInfo) {
            var pilih = unitSel ? parseInt(unitSel.value, 10) || 0 : 0;
            unitInfo.textContent = adaTotal
                ? 'Diabaikan — Total diisi sendiri.'
                : (pilih > 0
                    ? 'Dipilih sendiri. Otomatisnya ' + satuanOtomatis() + ' ×.'
                    : (h ? h + ' hari → ' + satuanOtomatis() + ' ×' : 'Ikut lama sewa.'));
        }
        if (totBox && !manual) totBox.value = (n * t).toLocaleString('id-ID');
        var isiManual = manual ? angkaTot() : 0;
        var dipakai = isiManual > 0 ? isiManual : n * t;
        var ppnPakai = Math.round(dipakai * claraPpnTarif());
        if (totVal) totVal.value = isiManual > 0 ? isiManual : 0;
        if (totInfo) {
            // PPN selalu disebut — pertanyaan "ini sudah sama PPN belum?"
            // tidak boleh perlu ditebak.
            var ppnTeks = '<b>belum termasuk PPN</b> · PPN 12% ' + rp(ppnPakai)
                + ' · dibayar ' + rp(dipakai + ppnPakai);
            if (isiManual > 0) {
                totInfo.innerHTML = 'Diisi sendiri, ' + ppnTeks
                    + '<br>Kalau dikosongkan: ' + n + ' × ' + rp(t) + ' = ' + rp(n * t)
                    + ' — <a href="#" id="listrik_auto">pakai hitungan otomatis</a>';
            } else {
                totInfo.innerHTML = (h ? h + ' hari → ' : 'Tanggal belum diisi · ')
                    + n + ' × ' + rp(t) + ' · ' + ppnTeks;
            }
            var lk = document.getElementById('listrik_auto');
            if (lk) lk.addEventListener('click', function (e) {
                e.preventDefault(); totBox.dataset.manual = ''; gambar();
            });
        }
    }
    fmt.addEventListener('input', function () {
        var raw = this.value.replace(/\D/g, '');
        this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
        fmt.dataset.manual = '1';
        gambar();
    });
    window.claraSetListrik = function (nilai) {
        nilai = parseInt(nilai, 10) || 0;
        if (!nilai || fmt.dataset.manual === '1') return;
        fmt.value = nilai.toLocaleString('id-ID');
        gambar();
    };
    on.addEventListener('change', gambar);
    // Ganti jumlah satuan = minta dihitung ulang, bukan pakai angka lama.
    if (unitSel) unitSel.addEventListener('change', gambar);
    if (totBox) {
        totBox.addEventListener('input', function () {
            var raw = this.value.replace(/\D/g, '');
            this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
            this.dataset.manual = '1';   // dikosongkan pun jangan diisi ulang
            gambar();
        });
        // Ditinggal dalam keadaan kosong = minta hitungan otomatis lagi.
        totBox.addEventListener('blur', function () {
            if (this.value.replace(/\D/g, '') === '') { this.dataset.manual = ''; gambar(); }
        });
    }
    if (d1) d1.addEventListener('change', gambar);
    if (d2) d2.addEventListener('change', gambar);
    gambar();
})();
</script>
<?php
}

/** Skrip utama: client, unit, paket, harga, dan ringkasan. */
function offer_skrip_form(array $k): void
{
    ['contacts' => $contacts, 'contact_id' => $contactId, 'mastersSeg' => $mastersSeg, 'masters' => $masters,
     'module' => $module, 'dariKalender' => $dariKalender, 'clients' => $clients] = $k;
    ?>
<script>
(function () {
    // esc() didefinisikan global di assets/spread-table.js (M2).
    var contacts =<?= json_encode($contacts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var clientHid = document.getElementById('client_id'), contactSel = document.getElementById('contact_id');
    var curContact = <?= (int) $contactId ?>;
    function fillContacts() {
        var cid = parseInt((clientHid && clientHid.value) || '0', 10);
        if (!contactSel) return;
        contactSel.innerHTML = '<option value="">- Pilih -</option>';
        contacts.filter(function (c) { return parseInt(c.client_id, 10) === cid; }).forEach(function (c) {
            var o = document.createElement('option'); o.value = c.id; o.textContent = c.name;
            if (parseInt(c.id, 10) === curContact) o.selected = true;
            contactSel.appendChild(o);
        });
    }
    fillContacts();

    // ── Paket Bundling: toggle mode + editor komponen ──────────────────
    var bundleChk = document.getElementById('is_bundle');
    function bundleOn() { return !!(bundleChk && bundleChk.checked); }
    function setVis(el, show) { if (el) el.style.display = show ? '' : 'none'; }
    function applyBundleMode() {
        var on = bundleOn();
        setVis(document.getElementById('bundle-fields'), on);
        setVis(document.getElementById('single-fields'), !on);
        setVis(document.getElementById('single-pay'), !on);
        setVis(document.getElementById('ph-price-hd'), !on);
        document.querySelectorAll('.single-price').forEach(function (el) {
            // hormati elemen yg memang disembunyikan default (spread/overlap)
            if (on) { el.dataset.prevDisplay = el.style.display; el.style.display = 'none'; }
            else { el.style.display = el.dataset.prevDisplay || ''; }
        });
        // master_code wajib hanya di mode tunggal (agar paket bisa disubmit)
        var mc = document.getElementById('master_code');
        if (mc) { if (on) mc.removeAttribute('required'); else mc.setAttribute('required', 'required'); }
    }
    // format ribuan utk input nominal komponen
    function bundleFmt(inp) {
        inp.addEventListener('input', function () {
            var raw = this.value.replace(/\D/g, '');
            this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
        });
    }
    // ── Picker unit per baris komponen paket ─────────────────────────
    // Pola yang sama dengan kotak Unit / Lokasi di Objek Sewa: ketik untuk
    // menyaring, klik untuk memilih. Satu kotak dipakai bersama semua baris
    // — dipindahkan ke bawah kotak yang sedang dibuka, bukan dibuat N kali.
    var UNIT_SEG = <?= json_encode($mastersSeg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var bundleDD = document.createElement('div');
    bundleDD.id = 'bundleDrop'; bundleDD.className = 'fb-sr';
    bundleDD.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:260px;overflow-y:auto';
    document.body.appendChild(bundleDD);
    var bundleSrc = null;
    function bundleDDPos() {
        if (!bundleSrc) return;
        if (window.claraPosDrop) {
            window.claraPosDrop(bundleSrc, bundleDD, 260);
            if (bundleDD.offsetWidth < 260) bundleDD.style.width = '260px';
            return;
        }
        var r = bundleSrc.getBoundingClientRect();
        bundleDD.style.top = (r.bottom + 2) + 'px';
        bundleDD.style.left = r.left + 'px';
        bundleDD.style.width = Math.max(r.width, 260) + 'px';
    }
    function bundleDDTutup() { bundleDD.style.display = 'none'; bundleSrc = null; }
    window.addEventListener('scroll', function () { if (bundleDD.style.display !== 'none') bundleDDPos(); }, true);

    function bundlePilih(tr, m) {
        var src  = tr.querySelector('.item-cari');
        var hid  = tr.querySelector('.item-kode');
        var nama = tr.querySelector('.item-nama');
        var luas = tr.querySelector('.item-area');
        if (src) { src.value = m.code + ' — ' + m.label; src.style.outline = ''; }
        if (hid) hid.value = m.code;
        // Nama tampil & luas ikut terisi, tetapi yang sudah diketik sendiri
        // tidak ditimpa — ada booth yang di surat ditulis dengan nama acara.
        if (nama && (!nama.value.trim() || nama.dataset.auto === '1')) {
            nama.value = m.label || ''; nama.dataset.auto = '1';
        }
        if (luas && (!luas.value.trim() || luas.dataset.auto === '1')) {
            var a = parseFloat(m.area_sqm || 0) || 0;
            // Koma, bukan titik: PHP membaca titik sebagai pemisah ribuan,
            // jadi "12.5" akan tersimpan 125 m².
            luas.value = a > 0 ? String(m.area_sqm).replace('.', ',').replace(/,00$/, '') : '';
            luas.dataset.auto = '1';
        }
        if (window.claraHitungTier) window.claraHitungTier();
        document.dispatchEvent(new CustomEvent('clara:lokasi'));
    }

    function bundleDDBuka(tr, src) {
        bundleSrc = src; bundleDDPos();
        var segEl  = tr.querySelector('select[name="item_segment[]"]');
        var daftar = UNIT_SEG[segEl ? segEl.value : 'cl'] || [];
        var hid    = tr.querySelector('.item-kode');
        var q      = (src.value || '').toLowerCase().trim();
        // Kotak yang sudah berisi pilihan menampilkan "KODE — Nama". Kalau
        // teks itu ikut dipakai menyaring, membuka ulang kotaknya selalu
        // berakhir "Tidak ditemukan" — jadi dianggap kosong.
        if (hid && hid.value && q === (hid.value + ' — ' + bundleNamaKode(daftar, hid.value)).toLowerCase()) q = '';
        var list = q ? daftar.filter(function (m) {
            return m.label.toLowerCase().indexOf(q) >= 0 || m.code.toLowerCase().indexOf(q) >= 0;
        }) : daftar;
        bundleDD.innerHTML = '';
        var BATAS_UNIT = 400;
        list.slice(0, BATAS_UNIT).forEach(function (m) {
            var d = document.createElement('div');
            d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;gap:8px';
            d.innerHTML = '<span style="font-weight:600">' + esc(m.label) + '</span><span style="color:var(--muted);font-size:11px;flex-shrink:0">' + esc(m.code) + '</span>';
            d.addEventListener('mouseover', function () { this.style.background = '#f0fdf4'; });
            d.addEventListener('mouseout', function () { this.style.background = ''; });
            d.addEventListener('mousedown', function (e) { e.preventDefault(); bundlePilih(tr, m); bundleDDTutup(); });
            bundleDD.appendChild(d);
        });
        if (window.claraBatasSaran) window.claraBatasSaran(bundleDD, list.length, BATAS_UNIT);
        if (!list.length) bundleDD.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted)">Tidak ditemukan</div>';
        bundleDD.style.display = '';
    }
    function bundleNamaKode(daftar, kode) {
        for (var i = 0; i < daftar.length; i++) if (daftar[i].code === kode) return daftar[i].label;
        return '(tidak ada di master)';
    }
    function wireRow(tr) {
        tr.querySelectorAll('input[name="item_monthly[]"],input[name="item_dp[]"],input[name="item_deposit[]"]').forEach(bundleFmt);
        var seg  = tr.querySelector('select[name="item_segment[]"]');
        var cari = tr.querySelector('.item-cari');
        var hid  = tr.querySelector('.item-kode');
        var nama = tr.querySelector('.item-nama');
        var luas = tr.querySelector('.item-area');
        // Begitu nama tampil atau luas diketik sendiri, keduanya tidak
        // ditimpa lagi oleh unit yang dipilih berikutnya.
        if (nama) nama.addEventListener('input', function () { this.dataset.auto = ''; });
        if (luas) luas.addEventListener('input', function () { this.dataset.auto = ''; });
        if (cari) {
            // Mengetik ulang membatalkan pilihan sebelumnya: kode baru sah
            // hanya setelah satu baris di daftar benar-benar diklik.
            cari.addEventListener('input', function () { if (hid) hid.value = ''; bundleDDBuka(tr, this); });
            cari.addEventListener('focus', function () { bundleDDBuka(tr, this); });
            // 'click' juga, bukan hanya 'focus': sesudah satu unit dipilih
            // kotaknya masih memegang fokus, jadi mengkliknya lagi untuk
            // berganti unit tidak akan memunculkan daftarnya.
            cari.addEventListener('click', function () { bundleDDBuka(tr, this); });
            // Hanya tutup bila daftarnya memang masih milik kotak ini.
            // Pindah langsung dari kotak satu ke kotak lain membuat timer
            // kotak lama menutup daftar kotak baru yang baru saja terbuka.
            cari.addEventListener('blur', function () {
                var aku = this;
                setTimeout(function () { if (bundleSrc === aku) bundleDDTutup(); }, 200);
            });
        }
        if (seg) seg.addEventListener('change', function () {
            // Unit milik segmen lama tidak berlaku lagi di segmen baru.
            if (cari) cari.value = '';
            if (hid) hid.value = '';
            if (nama && nama.dataset.auto === '1') { nama.value = ''; nama.dataset.auto = ''; }
            if (luas && luas.dataset.auto === '1') { luas.value = ''; luas.dataset.auto = ''; }
        });
        var del = tr.querySelector('.bundle-del');
        if (del) del.addEventListener('click', function () {
            var body = document.getElementById('bundle-body');
            if (body && body.querySelectorAll('.bundle-row').length > 1) tr.remove();
            else tr.querySelectorAll('input').forEach(function (i) { i.value = ''; i.dataset.auto = ''; });
        });
    }
    document.querySelectorAll('#bundle-body .bundle-row').forEach(wireRow);
    var addBtn = document.getElementById('bundle-add');
    if (addBtn) addBtn.addEventListener('click', function () {
        var body = document.getElementById('bundle-body');
        var rows = body.querySelectorAll('.bundle-row');
        var clone = rows[rows.length - 1].cloneNode(true);
        clone.querySelectorAll('input').forEach(function (i) { i.value = ''; i.dataset.auto = ''; });
        var sel = clone.querySelector('select[name="item_segment[]"]'); if (sel) sel.selectedIndex = 0;
        body.appendChild(clone); wireRow(clone);
    });
    // Mematikan centang hanya menyembunyikan editornya, isiannya tetap
    // terkirim. Supaya tidak ada komponen yang hilang diam-diam,
    // mematikannya ditanya dulu lalu barisnya benar-benar dikosongkan.
    function komponenTerisi() {
        var n = 0;
        document.querySelectorAll('#bundle-body .bundle-row').forEach(function (tr) {
            var k = tr.querySelector('[name="item_master_code[]"]');
            var m = tr.querySelector('[name="item_name[]"]');
            if ((k && k.value.trim()) || (m && m.value.trim())) n++;
        });
        return n;
    }
    if (bundleChk) bundleChk.addEventListener('change', function () {
        if (!bundleChk.checked) {
            var n = komponenTerisi();
            if (n > 0) {
                if (!confirm('Hapus ' + n + ' komponen paket dari penawaran ini?\n\nKalau Batal, penawaran tetap berupa Paket.')) {
                    bundleChk.checked = true; applyBundleMode(); return;
                }
                document.querySelectorAll('#bundle-body .bundle-row input').forEach(function (i) { i.value = ''; i.dataset.auto = ''; });
            }
        }
        applyBundleMode();
    });
    applyBundleMode();

    // ── Tarif bertingkat per m² (harga melekat ke PAKET) ─────────────
    (function () {
        var chk   = document.getElementById('pakai_tier');
        var box   = document.getElementById('tier-box');
        var tabel = document.getElementById('tier-tabel');
        if (!chk || !box || !tabel) return;
        var ringkas = document.getElementById('tier-ringkas');
        function rp(x) { return 'Rp ' + Math.round(x || 0).toLocaleString('id-ID'); }
        function num(v) { return parseFloat(String(v || '').replace(/\./g, '').replace(',', '.')) || 0; }
        function hari() {
            var a = (document.getElementById('start_date') || {}).value,
                b = (document.getElementById('end_date') || {}).value;
            if (!a || !b) return 0;
            var d = Math.round((new Date(b) - new Date(a)) / 86400000) + 1;
            return d > 0 ? d : 0;
        }
        function luasKomponen() {
            var t = 0;
            document.querySelectorAll('#bundle-body .item-area').forEach(function (i) { t += num(i.value); });
            return t;
        }
        function hitung() {
            var n = hari(), total = 0, luas = 0, rinci = [];
            tabel.querySelectorAll('tbody tr').forEach(function (tr) {
                var m = num(tr.querySelector('.tier-luas').value);
                var f = tr.querySelector('.tier-tarif'), hid = tr.querySelector('input[name^="tier_tarif"]');
                var r = parseInt((f.value || '').replace(/\D/g, ''), 10) || 0;
                if (hid) hid.value = r;
                if (m > 0 && r > 0) { total += m * r * n; luas += m; rinci.push(m + ' m² × ' + rp(r)); }
            });
            if (!chk.checked) { ringkas.textContent = ''; return; }
            if (!n) { ringkas.innerHTML = '<span style="color:#b45309">Isi tanggal mulai &amp; selesai dulu untuk menghitung totalnya.</span>'; return; }
            if (!rinci.length) { ringkas.textContent = 'Isi luas dan tarifnya untuk melihat nilai paket.'; return; }
            var lk = luasKomponen();
            var pesan = rinci.join(' · ') + ' × ' + n + ' hari &rarr; <b>nilai paket = ' + rp(total) + '</b>';
            if (lk > 0 && Math.abs(lk - luas) >= 0.01) {
                pesan += '<div style="margin-top:4px;color:#92400e">Luas tingkatan <b>' + luas + ' m²</b>, jumlah luas lokasi <b>' + lk + ' m²</b>'
                       + ' &mdash; boleh berbeda (mis. area sirkulasi ikut dihitung), nilai paket tetap memakai tingkatan di atas.</div>';
            }
            ringkas.innerHTML = pesan;
        }
        chk.addEventListener('change', function () { box.style.display = this.checked ? '' : 'none'; hitung(); });
        tabel.addEventListener('input', function (e) {
            if (e.target.classList.contains('tier-tarif')) {
                var raw = e.target.value.replace(/\D/g, '');
                e.target.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
            }
            hitung();
        });
        tabel.addEventListener('click', function (e) {
            if (!e.target.classList.contains('tier-hapus')) return;
            var rows = tabel.querySelectorAll('tbody tr');
            if (rows.length > 1) e.target.closest('tr').remove();
            else e.target.closest('tr').querySelectorAll('input').forEach(function (i) { i.value = ''; });
            hitung();
        });
        var tb = document.getElementById('tier-tambah');
        if (tb) tb.addEventListener('click', function () {
            var baru = tabel.querySelector('tbody tr').cloneNode(true);
            baru.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            tabel.querySelector('tbody').appendChild(baru);
            hitung();
        });
        ['start_date', 'end_date'].forEach(function (id) {
            var e = document.getElementById(id);
            if (e) e.addEventListener('change', hitung);
        });
        document.addEventListener('input', function (e) {
            if (e.target.classList && e.target.classList.contains('item-area')) hitung();
        });
        window.claraHitungTier = hitung;
        hitung();
    })();

    // ── Picker unit (searchable, sama seperti input transaksi) ──
    var masters = <?= json_encode(array_values($masters), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var byCode = Object.fromEntries(masters.map(function (m) { return [m.code, m]; }));
    function parseSizeM2(size) {
        var m = String(size || '').replace(/[mM²]/g, '').match(/(\d+\.?\d*)\s*[×xX]\s*(\d+\.?\d*)/);
        return m ? parseFloat(m[1]) * parseFloat(m[2]) : 0;
    }
    // Kotak Rate: yang terlihat berformat ribuan, yang terkirim angka murni.
    // Semua perhitungan di halaman ini membaca #unit_rate, jadi id itu
    // tetap dipegang field tersembunyi agar tidak ada yang perlu diubah.
    function claraSetRateOffer(v) {
        var raw = document.getElementById('unit_rate'), fmt = document.getElementById('unit_rate_fmt');
        var n = parseFloat(v) || 0;
        if (raw) raw.value = n > 0 ? Math.round(n) : '';
        if (fmt) fmt.value = n > 0 ? Math.round(n).toLocaleString('id-ID') : '';
    }
    (function () {
        var fmt = document.getElementById('unit_rate_fmt'), raw = document.getElementById('unit_rate');
        if (!fmt || !raw) return;
        fmt.addEventListener('input', function () {
            var d = this.value.replace(/\D/g, '');
            this.value = d ? parseInt(d, 10).toLocaleString('id-ID') : '';
            raw.value = d;
            if (typeof kalkulasi === 'function') kalkulasi();
        });
        // Jaring pengaman saat submit, kalau ada JS lain yang gagal.
        var f = fmt.form || fmt.closest('form');
        if (f) f.addEventListener('submit', function () { raw.value = (fmt.value || '').replace(/\D/g, ''); });
    })();

    // Kotak Harga / Bulan: yang terlihat berformat ribuan, yang terkirim
    // angka murni — pola yang sama dengan kotak Rate di atas.
    (function () {
        var fmt = document.getElementById('monthly_disp'), raw = document.getElementById('monthly_amount');
        if (!fmt || !raw) return;
        fmt.addEventListener('input', function () {
            var d = this.value.replace(/\D/g, '');
            this.value = d ? parseInt(d, 10).toLocaleString('id-ID') : '';
            raw.value = d;
        });
        var f = fmt.form || fmt.closest('form');
        if (f) f.addEventListener('submit', function () { raw.value = (fmt.value || '').replace(/\D/g, ''); });
    })();

    // Label satuan Rate — satu daftar, sama dengan yang dipakai PHP
    // (clara_satuan_harga) supaya tidak pernah berbeda sebutan.
    var SATUAN_RATE = {
        daily_area: 'per m\u00b2 / hari', monthly_area: 'per m\u00b2 / bulan',
        daily_slot: 'per slot / hari', daily_point: 'per titik / hari',
        monthly: 'per bulan', fixed: 'nilai borongan'
    };
    function updateSatuanRate() {
        var pt = document.getElementById('pricing_type'), el = document.getElementById('rate_satuan');
        if (!pt || !el) return;
        var t = SATUAN_RATE[pt.value] || '';
        el.textContent = t ? '(Rp ' + t + ')' : '';
    }
    document.addEventListener('DOMContentLoaded', updateSatuanRate);
    (function () {
        var pt = document.getElementById('pricing_type');
        if (pt) pt.addEventListener('change', updateSatuanRate);
        updateSatuanRate();
    })();

    function fillMaster(code) {
        var m = byCode[code]; if (!m) return;
        document.dispatchEvent(new CustomEvent('clara:unit', { detail: m }));
        var area = document.getElementById('area_sqm'), rate = document.getElementById('unit_rate'), pt = document.getElementById('pricing_type');
        if (m.rate && rate && !rate.value) claraSetRateOffer(m.rate);
        // Mengganti Dasar Harga Sewa dari master adalah perubahan betulan:
        // kotak prorata, kalkulasi, dan jadwal harga ikut menyesuaikan.
        // Mengisi .value saja tidak membangunkan satu pun dari mereka.
        if (m.pricing_type && pt) {
            pt.value = m.pricing_type;
            updateSatuanRate();
            pt.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (area && !area.value) area.value = m.area_sqm || 0;
        <?php if ($module === 'media'): ?>
        var a = parseSizeM2(m.size); if (a > 0 && area) area.value = a.toFixed(2);
        var mt = (m.media_type || '').toLowerCase(), isSlot = mt === 'tvc' || mt.indexOf('led') === 0;
        var sw = document.getElementById('slots_wrap');
        if (sw) { sw.style.display = isSlot ? '' : 'none'; var si = document.getElementById('slots_input'); if (isSlot && si && (!si.value || si.value == '1')) si.value = m.slots || 1; }
        <?php endif; ?>
        if (typeof kalkulasi === 'function') kalkulasi();
        applyTemplateRule(code);
    }
    // Template per jenis booth: tampilkan & atur aturan DP saat unit dipilih.
    // Ganti template di dropdown → aturan DP & baseline listrik ikut
    // menyesuaikan, supaya isian formulir tidak bertentangan dengan surat
    // yang akan terbit. Angka yang sudah diketik sales tidak ditimpa.
    (function () {
        var selTpl = document.querySelector('select[name=template_id]');
        if (!selTpl) return;
        selTpl.addEventListener('change', function () {
            var mc = document.querySelector('[name=master_code]');
            applyTemplateRule(mc ? (mc.value || '-') : '-');
        });
    })();
    function applyTemplateRule(code) {
        var note = document.getElementById('tpl-note'); if (!note || !code) return;
        var selTpl = document.querySelector('select[name=template_id]');
        var idTpl  = selTpl ? (selTpl.value || 0) : 0;
        fetch('?r=offer_template_rule&_prop=' + (window.claraProp || '') + '&master_code=' + encodeURIComponent(code) + '&template_id=' + encodeURIComponent(idTpl), { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                var dpm = document.getElementById('dp_months');
                if (d.dp_required) {
                    note.innerHTML = '📄 Tipe <strong>' + esc(d.unit_type || '-') + '</strong> · template <strong>' + esc(d.template) + '</strong> · <strong>DP</strong> biasanya ' + esc(d.dp_months_default) + ' bln. Tulis 0 atau kosongkan kalau tidak ada.';
                    // Diisi hanya selama belum ada yang menuliskannya. Angka 0 yang
                    // berasal dari template tanpa DP bukan pilihan orang.
                    if (dpm) {
                        if (dpm.dataset.tanpa === '1') { dpm.value = dpm.dataset.semula || d.dp_months_default || 1; dpm.dataset.tanpa = ''; }
                        else if (dpm.dataset.ketik !== '1' && !(parseFloat(dpm.value) > 0)) dpm.value = d.dp_months_default || 1;
                    }
                    // Baseline listrik ikut tipe unit — hanya diperbarui
                    // selama sales belum mengetik nominalnya sendiri.
                    if (typeof claraSetListrik === 'function') claraSetListrik(d.electricity_default);
                } else {
                    note.innerHTML = '📄 Tipe <strong>' + esc(d.unit_type || '-') + '</strong> · template <strong>' + esc(d.template) + '</strong> · <strong>tanpa DP</strong> (deposit-only). Kosongkan DP.';
                    if (dpm) {
                        if (dpm.dataset.tanpa !== '1') { dpm.dataset.semula = parseFloat(dpm.value) > 0 ? dpm.value : ''; dpm.dataset.tanpa = '1'; }
                        dpm.value = '0';
                    }
                }
                note.style.display = '';
                document.dispatchEvent(new CustomEvent('clara:template', { detail: d }));
                if (typeof kalkulasi === 'function') kalkulasi();
            })
            .catch(function () {});
    }
    (function () { var mc = (document.getElementById('master_code') || {}).value; if (mc) applyTemplateRule(mc); })();
    <?php if ($dariKalender !== ''): ?>fillMaster(<?= json_encode($dariKalender) ?>);<?php endif; ?>
    (function () {
        var src = document.getElementById('masterSearch'), hid = document.getElementById('master_code'), dd = document.getElementById('masterDrop');
        if (!src || !hid || !dd) return;
        document.body.appendChild(dd);
        dd.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:260px;overflow-y:auto';
        function pos() {
            if (window.claraPosDrop) { window.claraPosDrop(src, dd, 260);
                return;
            }
            var r = src.getBoundingClientRect();
            dd.style.top = (r.bottom + 2) + 'px';
            dd.style.left = r.left + 'px';
            dd.style.width = r.width + 'px';
        }
        function render(q) {
            pos(); var lq = q.toLowerCase().trim();
            var list = lq ? masters.filter(function (m) { return m.label.toLowerCase().includes(lq) || m.code.toLowerCase().includes(lq); }) : masters;
            dd.innerHTML = '';
            var BATAS = 400;
            list.slice(0, BATAS).forEach(function (m) {
                var d = document.createElement('div');
                d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;gap:8px';
                d.innerHTML = '<span style="font-weight:600">' + m.label + '</span><span style="color:var(--muted);font-size:11px;flex-shrink:0">' + m.code + '</span>';
                d.addEventListener('mouseover', function () { this.style.background = '#f0fdf4'; });
                d.addEventListener('mouseout', function () { this.style.background = ''; });
                d.addEventListener('mousedown', function (e) { e.preventDefault(); src.value = m.code + ' — ' + m.label; hid.value = m.code; src.style.outline = ''; dd.style.display = 'none'; fillMaster(m.code); });
                dd.appendChild(d);
            });
            if (window.claraBatasSaran) window.claraBatasSaran(dd, list.length, BATAS);
            if (!list.length) dd.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted)">Tidak ditemukan</div>';
            dd.style.display = '';
        }
        src.addEventListener('input', function () { hid.value = ''; render(this.value); });
        src.addEventListener('focus', function () { render(this.value); });
        src.addEventListener('blur', function () { setTimeout(function () { dd.style.display = 'none'; }, 200); });
        window.addEventListener('scroll', function () { if (dd.style.display !== 'none') pos(); }, true);
        document.querySelectorAll('#offer-form button[type=submit]').forEach(function (btn) {
            btn.addEventListener('click', function (e) { if (bundleOn()) return; if (!hid.value) { e.preventDefault(); e.stopImmediatePropagation(); src.style.outline = '2px solid #EF4444'; src.focus(); } });
        });
    })();

    // ── Picker client (searchable, sama seperti input transaksi) ──
    (function () {
        var cliData = <?= json_encode(array_values($clients), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var src = document.getElementById('cliSearch'), hid = document.getElementById('client_id'), dd = document.getElementById('cliDrop');
        if (!src || !hid || !dd) return;
        document.body.appendChild(dd);
        dd.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:220px;overflow-y:auto';
        function pos() {
            if (window.claraPosDrop) { window.claraPosDrop(src, dd, 220); return; }
            var r = src.getBoundingClientRect();
            dd.style.top = (r.bottom + 2) + 'px';
            dd.style.left = r.left + 'px';
            dd.style.width = r.width + 'px';
        }
        function render(q) {
            pos(); var lq = q.toLowerCase().trim();
            var list = lq ? cliData.filter(function (c) { return c.company_name.toLowerCase().includes(lq) || (c.brand_name && c.brand_name.toLowerCase().includes(lq)); }) : cliData;
            dd.innerHTML = '';
            var BATAS_CLI = 200;
            list.slice(0, BATAS_CLI).forEach(function (c) {
                var d = document.createElement('div');
                d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9';
                d.innerHTML = '<strong>' + esc(c.company_name) + '</strong>' + (c.brand_name ? ' <span style="color:var(--muted);font-size:11px">(' + esc(c.brand_name) + ')</span>' : '');
                d.addEventListener('mouseover', function () { this.style.background = '#f0fdf4'; });
                d.addEventListener('mouseout', function () { this.style.background = ''; });
                d.addEventListener('mousedown', function (e) { e.preventDefault(); src.value = c.company_name + (c.brand_name ? ' (' + c.brand_name + ')' : ''); hid.value = c.id; src.style.outline = ''; dd.style.display = 'none'; curContact = 0; fillContacts(); });
                dd.appendChild(d);
            });
            if (window.claraBatasSaran) window.claraBatasSaran(dd, list.length, BATAS_CLI);
            if (!list.length) dd.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted)">Tidak ditemukan</div>';
            dd.style.display = '';
        }
        src.addEventListener('input', function () { hid.value = ''; render(this.value); });
        src.addEventListener('focus', function () { render(this.value); });
        src.addEventListener('blur', function () { setTimeout(function () { dd.style.display = 'none'; }, 200); });
        window.addEventListener('scroll', function () { if (dd.style.display !== 'none') pos(); }, true);
        document.querySelectorAll('#offer-form button[type=submit]').forEach(function (btn) {
            btn.addEventListener('click', function (e) { if (!hid.value) { e.preventDefault(); e.stopImmediatePropagation(); src.style.outline = '2px solid #EF4444'; src.focus(); } });
        });
    })();

    function num(id) { return parseFloat((document.getElementById(id) || {}).value || '0') || 0; }
    function rp(v) { return 'Rp ' + Math.round(v).toLocaleString('id-ID'); }
    function daysBetween(s, e) { if (!s || !e) return 0; var d = Math.round((new Date(e) - new Date(s)) / 86400000) + 1; return d > 0 ? d : 0; }
    // Masa kontrak otomatis dari rentang tanggal (cermin _offer_months di PHP).
    function monthsFromDates() {
        var s = (document.getElementById('start_date') || {}).value, e = (document.getElementById('end_date') || {}).value;
        if (!s || !e) return 1;
        var ds = new Date(s), de = new Date(e);
        if (isNaN(ds) || isNaN(de) || de < ds) return 1;
        var m = (de.getFullYear() - ds.getFullYear()) * 12 + (de.getMonth() - ds.getMonth());
        if (de.getDate() >= ds.getDate()) m++;
        return Math.max(1, m);
    }
    // ── Input nominal ber-format ribuan (titik) → simpan angka ke hidden ──
    function fmtNum(n) { return Math.round(n).toLocaleString('id-ID'); }
    function bindMoney(fmtId, hidId, onChange) {
        var fmt = document.getElementById(fmtId), hid = document.getElementById(hidId);
        if (!fmt || !hid) return;
        // Nilai '0' yang tersimpan HARUS dihitung sudah-diisi. Sebelumnya 0
        // disamakan dgn kosong, sehingga DP yang sengaja dinolkan ketimpa
        // hitungan otomatis begitu penawaran dibuka untuk revisi.
        if (hid.value !== '' && hid.value !== null) { fmt.value = fmtNum(parseInt(hid.value, 10) || 0); fmt.dataset.touched = '1'; }
        // Tanda "nominal ini diketik orang" ikut terkirim, supaya angkanya tetap
        // miliknya kalau penyimpanan ditolak dan formulirnya dibuka lagi.
        var ketik = document.querySelector('[data-ketik="' + fmtId + '"]');
        function tandai() { if (ketik) ketik.value = fmt.dataset.touched ? '1' : ''; }
        tandai();
        fmt.addEventListener('input', function () {
            var raw = this.value.replace(/\D/g, '');
            this.value = raw ? fmtNum(parseInt(raw, 10)) : '';
            hid.value = raw;
            this.dataset.touched = raw ? '1' : '';
            kotakKosong = raw ? null : this;
            tandai();
            if (onChange) onChange();
        });
        // Dikosongkan lalu ditinggalkan: baru di sini hitungan otomatisnya kembali.
        function kembali() { if (kotakKosong === fmt) { kotakKosong = null; kalkulasi(); } }
        fmt.addEventListener('blur', kembali);
        fmt.addEventListener('keydown', function (e) { if (e.key === 'Enter') kembali(); });
    }
    // Kotak yang baru dihapus isinya dan masih dipakai mengetik. Jangan diisi
    // otomatis dulu: angka hitungan yang muncul saat orang hendak mengetik akan
    // bersambung dengan ketikannya (12.000.000 lalu 7.000.000 jadi 12 miliar).
    var kotakKosong = null;
    // Set nominal otomatis (hidden + tampilan) bila belum diisi manual.
    function setMoneyAuto(fmtId, hidId, val) {
        var fmt = document.getElementById(fmtId), hid = document.getElementById(hidId);
        if (!fmt || !hid || fmt.dataset.touched || fmt === kotakKosong) return;
        var r = Math.round(val); hid.value = r || ''; fmt.value = r ? fmtNum(r) : '';
    }
    bindMoney('override_fmt', 'override_amount', function () { kalkulasi(); });
    bindMoney('dp_fmt', 'dp_amount');
    bindMoney('dep_fmt', 'deposit_amount');
    bindMoney('sc_fmt', 'sc_monthly', function () { gambarSc(); });
    // Jumlah bulannya ditulis 0 atau dikosongkan = tidak ada DP / deposit, jadi
    // nominalnya ikut nol, juga yang tadinya diketik. Begitu bulannya diisi lagi,
    // nominalnya dihitung lagi.
    [['dp_months', 'dp_fmt', 'dp_amount'], ['deposit_months', 'dep_fmt', 'deposit_amount']].forEach(function (x) {
        var bln = document.getElementById(x[0]), fmt = document.getElementById(x[1]), hid = document.getElementById(x[2]);
        if (!bln || !fmt || !hid) return;
        bln.addEventListener('input', function () {
            if (bln.validity && bln.validity.badInput) return;   // baru separuh diketik
            bln.dataset.ketik = '1'; bln.dataset.tanpa = '';
            if (parseFloat(bln.value) > 0) return;
            fmt.dataset.touched = ''; fmt.value = ''; hid.value = '0';
            var tanda = document.querySelector('[data-ketik="' + x[1] + '"]'); if (tanda) tanda.value = '';
        });
    });
    // ── Jadwal harga bertahap ───────────────────────────────────────
    (function () {
        var tabel = document.getElementById('tahap-tabel');
        if (!tabel) return;
        var ringkas = document.getElementById('tahap-ringkas');
        function rp(x) { return 'Rp ' + Math.round(x || 0).toLocaleString('id-ID'); }
        function hitung() {
            var tahap = [];
            tabel.querySelectorAll('tbody tr').forEach(function (tr) {
                // flatpickr mengubah jenis input tanggalnya, jadi "text" atau
                // "hidden" menurut tampilannya. Karena itu keduanya dicari
                // lewat name: mencari "input hidden pertama" pernah menulis
                // nominalnya ke kolom tanggal.
                var d = tr.querySelector('input[name^="tahap_mulai"]'),
                    n = tr.querySelector('.tahap-nilai'),
                    h = tr.querySelector('input[name^="tahap_nilai"]');
                var nilai = parseInt((n.value || '').replace(/\D/g, ''), 10) || 0;
                if (h) h.value = nilai;
                if (d.value && nilai > 0) tahap.push({ from: d.value, amount: nilai });
            });
            if (!tahap.length) { ringkas.textContent = 'Kosong = satu harga untuk seluruh periode kontrak.'; return; }
            tahap.sort(function (a, b) { return a.from < b.from ? -1 : 1; });
            var s = (document.getElementById('start_date') || {}).value,
                e = (document.getElementById('end_date') || {}).value;
            if (!s || !e) { ringkas.textContent = 'Isi tanggal mulai & selesai dulu untuk melihat total kontraknya.'; return; }
            // Susun siklus bulanan dari tanggal mulai, lalu ambil tahap yang berlaku.
            var total = 0, n = 0, cur = new Date(s), akhir = new Date(e), rinci = {};
            while (cur <= akhir && n < 240) {
                var iso = cur.toISOString().slice(0, 10);
                var pakai = tahap[0];
                tahap.forEach(function (t) { if (t.from <= iso) pakai = t; });
                total += pakai.amount; n++;
                rinci[pakai.amount] = (rinci[pakai.amount] || 0) + 1;
                cur.setMonth(cur.getMonth() + 1);
            }
            var bagian = Object.keys(rinci).map(function (k) { return rp(k) + ' × ' + rinci[k] + ' bulan'; });
            ringkas.innerHTML = bagian.join(' · ') + ' &rarr; <b>total ' + n + ' bulan = ' + rp(total) + '</b>' + syaratPesan();
        }
        // Mesin alokasi hanya mengikuti jadwal pada kontrak bulanan
        // dengan pengakuan Spread per Bulan. Di luar itu jadwalnya tidak
        // akan tersimpan — harus terbaca SEBELUM surat dikirim ke client,
        // bukan setelahnya.
        function syaratKurang() {
            var pt = (document.getElementById('pricing_type') || {}).value,
                bm = (document.getElementById('billing_method') || {}).value;
            var kurang = [];
            if (pt && pt !== 'monthly') kurang.push('Pricing Type harus <b>monthly</b> (sekarang ' + pt + ')');
            if (bm && bm !== 'spread') kurang.push('Pengakuan harus <b>Spread per Bulan</b>');
            return kurang;
        }
        function syaratPesan() {
            var kurang = syaratKurang();
            if (!kurang.length) return '';
            return '<div style="margin-top:6px;color:#b91c1c;font-weight:600">Jadwal ini TIDAK akan tersimpan: '
                 + kurang.join(' &amp; ') + '. Perbaiki dulu, kalau tidak surat menjanjikan harga bertahap '
                 + 'sementara sistem menagih rata setiap bulan.</div>';
        }
        ['pricing_type', 'billing_method'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('change', hitung);
        });
        tabel.addEventListener('input', function (e) {
            if (e.target.classList.contains('tahap-nilai')) {
                var raw = e.target.value.replace(/\D/g, '');
                e.target.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
            }
            hitung();
        });
        tabel.addEventListener('change', hitung);
        tabel.addEventListener('click', function (e) {
            if (!e.target.classList.contains('tahap-hapus')) return;
            var tr = e.target.closest('tr');
            if (tabel.querySelectorAll('tbody tr').length > 1) tr.remove();
            else tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            hitung();
        });
        var tambah = document.getElementById('tahap-tambah');
        if (tambah) tambah.addEventListener('click', function () {
            var tb = tabel.querySelector('tbody');
            var baru = tb.rows[0].cloneNode(true);
            baru.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            tb.appendChild(baru);
            // Kolom tanggal pada baris klona belum punya kalender — pasang.
            if (window.claraTanggal) window.claraTanggal(baru);
            hitung();
        });
        ['start_date', 'end_date'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('change', hitung);
        });
        hitung();
    })();
    // Ringkasan Service Charge: PPN per bulan & total untuk seluruh masa sewa.
    function gambarSc() {
        var on = document.getElementById('sc_flag'), box = document.getElementById('sc_box'),
            info = document.getElementById('sc_info'), val = document.getElementById('sc_monthly'),
            ppnOn = document.getElementById('ppn_flag');
        if (!on || !box) return;
        box.style.display = on.checked ? '' : 'none';
        var rpSc = on.checked ? (parseInt((val || {}).value, 10) || 0) : 0;
        var kena = !ppnOn || ppnOn.checked;
        var ppn = kena ? Math.round(rpSc * claraPpnTarif()) : 0;
        var bulan = bulanSewa();
        if (info) info.innerHTML = rpSc <= 0 ? ''
            : (kena ? ('PPN Rp ' + ppn.toLocaleString('id-ID') + ' · Rp ' + (rpSc + ppn).toLocaleString('id-ID') + ' per bulan · ')
                    : ('Rp ' + rpSc.toLocaleString('id-ID') + ' per bulan · '))
              + '<b>' + bulan + ' bulan = Rp ' + ((rpSc + ppn) * bulan).toLocaleString('id-ID') + '</b>';
    }
    // Jumlah bulan sewa — dasar pengali Service Charge.
    function bulanSewa() {
        var s = (document.getElementById('start_date') || {}).value,
            e = (document.getElementById('end_date') || {}).value;
        if (!s || !e) return 1;
        var a = new Date(s), b = new Date(e);
        var n = (b.getFullYear() - a.getFullYear()) * 12 + (b.getMonth() - a.getMonth());
        if (b.getDate() >= a.getDate()) n += 1;
        return Math.max(1, n);
    }
    ['sc_flag', 'ppn_flag', 'start_date', 'end_date'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('change', gambarSc);
    });
    gambarSc();
    // Harga publish: kotak rupiah diformat sambil diketik dan nilainya
    // disalin ke field tersembunyi — pola yang sama dengan Service Charge.
    (function () {
        var cb = document.getElementById('diskon_aktif'),
            fmt = document.getElementById('publish_fmt'),
            val = document.getElementById('tarif_diskon'),
            box = document.getElementById('diskon_box');
        var segar = function () { if (typeof claraRingkasBiaya === 'function') claraRingkasBiaya(); };
        if (box && cb) box.style.display = cb.checked ? '' : 'none';
        if (cb) cb.addEventListener('change', function () {
            if (box) box.style.display = cb.checked ? '' : 'none';
            segar();
        });
        if (fmt) fmt.addEventListener('input', function () {
            var raw = this.value.replace(/\D/g, '');
            this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
            if (val) val.value = raw || 0;
            segar();
        });
    })();
    /**
     * Total sewa dengan patokan bulan kalender — kembaran
     * AllocationService::monthlyCalendarAllocations() di server.
     * Bulan penuh dikenai tarif utuh; bulan yang tidak penuh dibagi
     * menurut jumlah hari bulan itu sendiri.
     */
    function prorataKalender(mulai, akhir, tarif) {
        var s = new Date(mulai + 'T00:00:00'), e = new Date(akhir + 'T00:00:00');
        if (isNaN(s) || isNaN(e) || e < s) return 0;
        var total = 0, k = new Date(s.getFullYear(), s.getMonth(), 1);
        while (k <= e) {
            var awalBln  = new Date(k.getFullYear(), k.getMonth(), 1);
            var akhirBln = new Date(k.getFullYear(), k.getMonth() + 1, 0);
            var a = awalBln  < s ? s : awalBln;
            var b = akhirBln > e ? e : akhirBln;
            if (a <= b) {
                var penuh = a.getTime() === awalBln.getTime() && b.getTime() === akhirBln.getTime();
                if (penuh) {
                    total += tarif;
                } else {
                    var hari = Math.round((b - a) / 86400000) + 1;
                    total += Math.round(tarif * hari / akhirBln.getDate());
                }
            }
            k = new Date(k.getFullYear(), k.getMonth() + 1, 1);
        }
        return total;
    }

    // ── Mesin pricing (sama dgn input transaksi) ──
    function kalkulasi() {
        var s = (document.getElementById('start_date') || {}).value, e = (document.getElementById('end_date') || {}).value;
        var tarifPublish = num('unit_rate'), area = num('area_sqm'), pricing = (document.getElementById('pricing_type') || {}).value;
        // Harga diskon: kotak Rate di atas adalah tarif PUBLISH, dan yang
        // diketik di kotak diskon adalah tarif setelah nego. Tarif nego
        // itulah yang memakai seluruh rumus di bawah, jadi totalnya ikut
        // turun sendiri tanpa perlu override manual.
        var dsOnK = document.getElementById('diskon_aktif'),
            dsFmtK = document.getElementById('publish_fmt'),
            dsValK = document.getElementById('tarif_diskon');
        var tarifDiskon = (dsOnK && dsOnK.checked && dsFmtK)
            ? (parseInt((dsFmtK.value || '').replace(/\D/g, ''), 10) || 0) : 0;
        if (dsValK) dsValK.value = tarifDiskon;
        var pakaiDiskon = tarifDiskon > 0 && tarifPublish > 0 && tarifDiskon < tarifPublish;
        var rate = pakaiDiskon ? tarifDiskon : tarifPublish;
        var si = document.getElementById('slots_input');
        var slots = (si && si.closest('#slots_wrap') && si.closest('#slots_wrap').style.display !== 'none') ? (parseFloat(si.value) || 1) : 1;
        var days = daysBetween(s, e), months = monthsFromDates();
        var calc = 0;
        switch (pricing) {
            case 'daily_point': calc = rate * days; break;
            case 'daily_slot':  calc = rate * Math.max(1, slots) * days; break;
            case 'daily_area':  calc = rate * Math.max(1, area) * days; break;
            // Prorata bulan kalender berlaku untuk KEDUA harga bulanan.
            // Yang membedakan "per bulan" dan "per m2 / bulan" hanyalah
            // besar sewa sebulannya; pembagian ke bulan kalendernya sama
            // persis — sama seperti AllocationService di sisi server,
            // yang melewatkan keduanya ke jalur yang sama. Dulu hanya
            // 'monthly' yang dihitung prorata di sini, jadi booth yang
            // harganya per m2 per bulan mencentang kotaknya dan tidak
            // terjadi apa-apa, di layar maupun setelah disimpan.
            case 'monthly_area':
            case 'monthly':
                var pk = document.getElementById('prorata_kalender');
                var sewaBulan = pricing === 'monthly_area' ? rate * Math.max(1, area) : rate;
                calc = (pk && pk.checked && !pk.disabled && s && e)
                     ? prorataKalender(s, e, sewaBulan)
                     : sewaBulan * Math.max(1, months);
                break;
            case 'fixed':   calc = rate; break;
        }
        calc = Math.round(calc);
        var override = parseFloat((document.getElementById('override_amount') || {}).value || '0') || 0;
        var total = override > 0 ? override : calc;
        // Kontrak prorata: harga/bulan adalah TARIF-nya, bukan total dibagi
        // jumlah bulan. Rata-rata itu angka yang tidak ada di surat mana pun
        // dan membuat DP serta deposit otomatis ikut meleset.
        var pkM = document.getElementById('prorata_kalender');
        // Dasar DP & deposit tetap dihitung di sini, tetapi TIDAK ditulis
        // ke kotak Harga / Bulan: kotak itu diisi sendiri, dan kosong
        // berarti suratnya memang tidak menyebut harga per bulan.
        var dasarBulan = (pkM && pkM.checked && !pkM.disabled && (pricing === 'monthly' || pricing === 'monthly_area'))
                    ? Math.round(pricing === 'monthly_area' ? rate * Math.max(1, area) : rate)
                    : (months > 0 ? Math.round(total / months) : total);
        document.getElementById('total_calc').value = rp(total);
        document.getElementById('total_calc_h').value = total;
        // DP/deposit auto bila kosong/0 (nego manual tidak ketimpa)
        setMoneyAuto('dp_fmt', 'dp_amount', dasarBulan * num('dp_months'));
        setMoneyAuto('dep_fmt', 'deposit_amount', dasarBulan * num('deposit_months'));
        // Ringkasan + estimasi spread
        var res = document.getElementById('kalkulasi-result');
        if (res) { res.style.display = ''; res.innerHTML = 'Kalkulasi: <strong>' + rp(calc) + '</strong> · ' + days + ' hari · ' + months + ' bulan' + (override > 0 ? ' · <span style="color:#b45309">override ' + rp(override) + '</span>' : ''); }
        // Tarif yang DIPAKAI diturunkan dari total, bukan dibaca dari kotak
        // Rate: begitu Harga Nego Final diisi, tarif di kotak bukan lagi
        // harga sebenarnya. calc = rate x pengali, jadi pengalinya
        // didapat tanpa menghitung ulang struktur kontraknya di sini.
        var pengaliStruktur = rate > 0 ? calc / rate : 0;
        var tarifEfektif = pengaliStruktur > 0 ? total / pengaliStruktur : rate;
        ringkasBiaya(total, months, pakaiDiskon ? tarifPublish : 0, tarifEfektif);
        var sp = document.getElementById('kalkulasi-spread');
        if (sp) {
            if (effectiveBilling() === 'spread' && months > 1 && total > 0 && s) {
                var mnames = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Ags','Sep','Okt','Nov','Des'];
                var per = Math.floor(total / months), last = total - per * (months - 1);
                var d0 = new Date(s), rows = '';
                for (var i = 0; i < months; i++) {
                    var yy = d0.getFullYear() + Math.floor((d0.getMonth() + i) / 12);
                    var mm = (d0.getMonth() + i) % 12;
                    var amt = (i === months - 1) ? last : per;
                    rows += '<div style="display:flex;justify-content:space-between;gap:12px"><span>' + mnames[mm] + ' ' + yy + '</span><strong>' + rp(amt) + '</strong></div>';
                }
                sp.style.display = '';
                sp.innerHTML = '<div style="font-weight:700;margin-bottom:4px">Preview Spread (recurring) — ' + months + ' bulan</div>' + rows + '<div style="font-size:11px;color:var(--muted);margin-top:4px">Pembagian rata; selisih pembulatan masuk ke bulan terakhir. Alokasi final dihitung saat transaksi terbit.</div>';
            } else { sp.style.display = 'none'; }
        }
        document.dispatchEvent(new CustomEvent('clara:hitung', { detail: { calc: calc, total: total, rate: rate, override: override, tarifEfektif: tarifEfektif, dasarBulan: dasarBulan } }));
    }
    /**
     * Ringkasan biaya seperti yang akan tercetak di surat.
     *
     * Rumusnya menyalin offer_print_template.php: PPN dihitung per
     * komponen (sewa, listrik) lalu dijumlahkan, Service Charge ditagih
     * per bulan berikut PPN-nya, dan deposit yang SUDAH dibayar tidak
     * ikut Grand Total. Kalau rumusnya dikarang sendiri di sini, angka
     * di layar dan di surat akan berbeda — dan yang dipegang client
     * adalah suratnya.
     */
    // Dipanggil juga dari pengatur harga publish di bawah.
    window.claraRingkasBiaya = function () { kalkulasi(); };
    function ringkasBiaya(total, months, tarifPublish, tarifPakai) {
        var kotak = document.getElementById('ringkas-biaya'),
            isi   = document.getElementById('ringkas-isi'),
            ket   = document.getElementById('ringkas-catatan');
        if (!kotak || !isi) return;
        total = Math.round(total || 0);
        months = Math.max(1, months || 1);
        if (total <= 0) { kotak.style.display = 'none'; return; }

        // Dicari lewat id DAN name. Isian listrik id-nya tidak sama dengan
        // name-nya (listrik_val vs electricity_monthly), dan sebelum ini
        // ringkasan hanya mencari lewat id yang salah — akibatnya listrik
        // selalu terbaca nol dan Grand Total di layar lebih kecil daripada
        // yang benar-benar tercetak di surat.
        var el = function (k) {
            return document.getElementById(k) || document.querySelector('[name="' + k + '"]');
        };
        var nilai = function (k) {
            var e = el(k);
            return parseInt(((e || {}).value || '').replace(/\D/g, ''), 10) || 0;
        };

        var tarif = claraPpnTarif();
        var ppnOn = el('ppn_flag');
        var kena  = !ppnOn || ppnOn.checked;

        // Listrik: pakai total yang diketik sendiri bila ada, kalau tidak
        // tarif per bulan × jumlah bulan — sama seperti offer_listrik().
        var lisOn = el('electricity_flag');
        var listrik = 0;
        if (lisOn && lisOn.checked) {
            var manual = nilai('electricity_amount');
            listrik = manual > 0 ? manual : nilai('electricity_monthly') * months;
        }
        var scOn = el('sc_flag');
        var scBln = (scOn && scOn.checked) ? nilai('sc_monthly') : 0;
        var deposit = nilai('deposit_amount');
        var depLunas = (document.getElementById('deposit_paid') || {}).checked;
        var dp = nilai('dp_amount');

        var ppnSewa    = kena ? Math.round(total * tarif) : 0;
        var ppnListrik = kena ? Math.round(listrik * tarif) : 0;
        var scPpnBln   = kena ? Math.round(scBln * tarif) : 0;
        var scTotal    = scBln > 0 ? (scBln + scPpnBln) * months : 0;
        var grand = total + listrik + ppnSewa + ppnListrik + scTotal + (depLunas ? 0 : deposit);

        var baris = [];
        var tambah = function (label, nilaiRp, tebal) {
            baris.push('<tr><td style="padding:3px 0' + (tebal ? ';font-weight:800;border-top:1px solid #cbd5e1;padding-top:6px' : '') + '">' + label
                     + '</td><td style="padding:3px 0;text-align:right;white-space:nowrap'
                     + (tebal ? ';font-weight:800;border-top:1px solid #cbd5e1;padding-top:6px' : '') + '">' + rp(nilaiRp) + '</td></tr>');
        };
        // Harga publish & diskon: keterangan saja, tidak ikut dijumlahkan.
        // Rumusnya sama persis dengan offer_print_template.php supaya
        // angka di layar tidak pernah berbeda dengan yang tercetak.
        var dsOn = document.getElementById('diskon_aktif'),
            dsFmt = document.getElementById('publish_fmt'),
            dsBox = document.getElementById('diskon_box'),
            dsInfo = document.getElementById('diskon_info');
        if (dsBox) dsBox.style.display = (dsOn && dsOn.checked) ? '' : 'none';
        // Kedua tarif dikirim dari kalkulasi() — bukan dibaca ulang di sini —
        // supaya angka ringkasan tidak pernah beda dengan tarif yang dipakai
        // menghitung totalnya.
        var tarif   = Math.round(tarifPakai || 0);
        var pub     = Math.round(tarifPublish || 0);
        var pengali = tarif > 0 ? total / tarif : 0;
        var adaDiskon = tarif > 0 && pub > tarif;
        var diskonRp  = adaDiskon ? Math.round((pub - tarif) * pengali) : 0;
        var publishRp = adaDiskon ? Math.round(pub * pengali) : 0;
        var pctTarif  = adaDiskon ? Math.round((pub - tarif) / pub * 10000) / 100 : 0;
        if (dsInfo) {
            var rateEl   = document.getElementById('unit_rate');
            var rateAtas = rateEl ? (parseFloat(rateEl.value) || 0) : 0;
            var diketik  = dsFmt ? (parseInt((dsFmt.value || '').replace(/\D/g, ''), 10) || 0) : 0;
            if (rateAtas <= 0) {
                dsInfo.innerHTML = '<span style="color:#b45309">Rate di atas masih kosong &mdash; isi dulu '
                    + 'tarif publishnya, baru potongan bisa dihitung.</span>';
            } else if (!(dsOn && dsOn.checked) || diketik <= 0) {
                dsInfo.innerHTML = 'Tarif publish <b>' + rp(rateAtas) + '</b> (diambil dari Rate di atas). '
                    + 'Isi tarif setelah diskon &mdash; potongan dan totalnya dihitung otomatis.';
            } else if (diketik >= rateAtas) {
                dsInfo.innerHTML = '<span style="color:#b91c1c">Tarif setelah diskon harus lebih KECIL dari '
                    + rp(rateAtas) + ' &mdash; baris diskon tidak akan dicetak.</span>';
            } else {
                dsInfo.innerHTML = '<b>' + rp(pub) + ' &rarr; ' + rp(tarif) + ' (diskon '
                    + String(pctTarif).replace('.', ',') + '%)</b><br>Nilai sewa: ' + rp(publishRp)
                    + ' &minus; ' + rp(diskonRp) + ' = <b>' + rp(total) + '</b>';
            }
        }
        if (diskonRp > 0) {
            tambah('Harga Sewa sebelum diskon (tarif ' + rp(pub) + ')', publishRp);
            tambah('Diskon ' + String(pctTarif).replace('.', ',') + '% (tarif jadi ' + rp(tarif) + ')', -diskonRp);
        }
        tambah('Biaya sewa (' + months + ' bulan)', total);
        if (listrik > 0) tambah('Biaya listrik', listrik);
        if (kena) tambah('PPN' + (listrik > 0 ? ' (sewa + listrik)' : ''), ppnSewa + ppnListrik);
        if (scTotal > 0) tambah('Service Charge ' + months + ' bulan (termasuk PPN)', scTotal);
        if (deposit > 0) tambah('Security Deposit' + (depLunas ? ' — sudah dibayar, di luar total' : ''), depLunas ? 0 : deposit);
        tambah('GRAND TOTAL', grand, true);
        isi.innerHTML = baris.join('');
        kotak.style.display = '';

        var catatan = [];
        if (!kena) catatan.push('Harga bersih — baris PPN tidak dicetak di surat.');
        if (dp > 0) catatan.push('DP ' + rp(dp) + ' adalah bagian dari Grand Total, bukan tambahan.');
        if (depLunas && deposit > 0) catatan.push('Deposit ' + rp(deposit) + ' tetap tercantum di surat tapi tidak ditagih lagi.');
        ket.innerHTML = catatan.join(' ');
    }
    ['ppn_flag', 'sc_flag', 'sc_monthly', 'deposit_paid', 'dep_fmt', 'dp_fmt',
     'electricity_flag', 'electricity_monthly', 'electricity_amount', 'template_id'].forEach(function (id) {
        var el = document.getElementById(id) || document.querySelector('[name="' + id + '"]');
        if (el) ['change', 'input'].forEach(function (ev) { el.addEventListener(ev, function () { kalkulasi(); }); });
    });

    // ── Pengakuan: hitung metode efektif (Otomatis → ikut periode), toggle siklus ──
    function effectiveBilling() {
        var bm = (document.getElementById('billing_method') || {}).value;
        if (bm === 'spread' || bm === 'anchor_cycle') return bm;
        // Aturan ini harus sama dengan yang dipakai saat menyimpan
        // (lihat $billing di offer_save): hanya multi-bulan yang Spread.
        return monthsFromDates() > 1 ? 'spread' : 'anchor_cycle';
    }
    // Dibagi rata tiap bulan = Recurring. Menyala sendiri dan tidak bisa dimatikan
    // selama pembagiannya memang begitu.
    // Penolongnya (assets/spread-table.js) dimuat di kaki halaman.
    var segarRecurring = function () {};
    document.addEventListener('DOMContentLoaded', function () {
        if (window.claraRecurring) segarRecurring = claraRecurring(document.getElementById('recurring_flag'), function () { return effectiveBilling() === 'spread'; });
    });
    function syncRecognition() {
        var cw = document.getElementById('cycle_wrap');
        if (cw) cw.style.display = effectiveBilling() === 'spread' ? '' : 'none';
        segarRecurring();
    }
    var bmEl = document.getElementById('billing_method');
    if (bmEl) bmEl.addEventListener('change', function () { syncRecognition(); kalkulasi(); });
    ['unit_rate', 'area_sqm', 'slots_input', 'dp_months', 'deposit_months'].forEach(function (id) { var el = document.getElementById(id); if (el) el.addEventListener('input', kalkulasi); });
    // Mencentang prorata mengubah total kontrak, jadi angkanya harus
    // ikut berubah saat itu juga — bukan baru ketahuan setelah disimpan.
    var pkEl = document.getElementById('prorata_kalender');
    if (pkEl) pkEl.addEventListener('change', kalkulasi);
    /**
     * Kotak prorata hidup hanya pada harga bulanan. Pada harga harian
     * ia dimatikan DAN alasannya ditulis di kotaknya — bukan dibiarkan
     * bisa dicentang lalu centangnya hilang tanpa sepatah kata pun
     * setelah disimpan.
     */
    function syncProrata() {
        var pk = document.getElementById('prorata_kalender');
        if (!pk || pk.dataset.kunci === '1') return;   // surat terkunci: jangan dihidupkan
        var pt = (document.getElementById('pricing_type') || {}).value;
        var wrap = document.getElementById('prorata_wrap');
        var alasan = document.getElementById('prorata_alasan');
        var bisa = pt === 'monthly' || pt === 'monthly_area';
        pk.disabled = !bisa;
        if (!bisa && pk.checked) pk.checked = false;
        if (wrap) { wrap.style.opacity = bisa ? '' : '.55'; }
        if (alasan) {
            alasan.style.display = bisa ? 'none' : '';
            alasan.innerHTML = bisa ? '' :
                'Tidak berlaku untuk Dasar Harga Sewa yang sekarang \u2014 harga harian sudah dihitung per hari, '
                + 'jadi tidak ada bulan yang perlu diprorata. Ganti ke <strong>Per bulan</strong> atau '
                + '<strong>Per m\u00b2 / bulan</strong> bila sewanya memang dihitung bulanan.';
        }
    }
    var ptEl = document.getElementById('pricing_type');
    if (ptEl) ptEl.addEventListener('change', function () { syncProrata(); kalkulasi(); });
    ['start_date', 'end_date'].forEach(function (id) { var el = document.getElementById(id); if (el) el.addEventListener('change', function () { syncRecognition(); kalkulasi(); checkOverlap(); }); });
    var btn = document.getElementById('btn-kalkulasi'); if (btn) btn.addEventListener('click', kalkulasi);

    // ── Cek overlap unit (reuse endpoint transaksi) ──
    var overlapTimer = null;
    function checkOverlap() {
        var warn = document.getElementById('overlap-warn'); if (!warn) return;
        clearTimeout(overlapTimer);
        overlapTimer = setTimeout(function () {
            var code = (document.getElementById('master_code') || {}).value, s = (document.getElementById('start_date') || {}).value, e = (document.getElementById('end_date') || {}).value;
            if (!code || !s || !e) { warn.style.display = 'none'; return; }
            fetch('?r=transaction_overlap_check&_prop=' + (window.claraProp || '') + '&master_code=' + encodeURIComponent(code) + '&start_date=' + encodeURIComponent(s) + '&end_date=' + encodeURIComponent(e), { cache: 'no-store' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.overlaps && data.overlaps.length) {
                        var rows = data.overlaps.map(function (o) { return '<li><strong>' + o.company_name + '</strong> · ' + o.start_date + ' s/d ' + o.end_date + ' · PIC: ' + o.pic_name + '</li>'; }).join('');
                        warn.innerHTML = '⚠ Unit ini sudah punya <strong>' + data.overlaps.length + '</strong> transaksi yang overlap tanggal. Tetap bisa lanjut bila memang dibagi slot/luasan.<ul style="margin:6px 0 0 16px">' + rows + '</ul>';
                        warn.style.display = '';
                    } else { warn.style.display = 'none'; }
                }).catch(function () {});
        }, 400);
    }

    syncRecognition();
    syncProrata();
    kalkulasi();
    checkOverlap();
})();
</script>
<?php
}
