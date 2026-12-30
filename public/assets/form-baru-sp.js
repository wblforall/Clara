/**
 * Surat Penawaran, tampilan baru: isian otomatis, Ringkasan, dan Periksa.
 *
 * Harga, DP, dan deposit tetap dihitung skrip bersama (offer_form_skrip.php);
 * di sini hasilnya ditampilkan, ditambah yang tercetak di surat: listrik, PPN,
 * service charge, paket, harga bertahap, dan pembagian income. Rumusnya
 * menyalin PHP. Kalau salah satunya diubah, pasangannya harus ikut:
 *   offer_listrik_bulan, _offer_months, _offer_bagi_paket  (offers.php)
 *   rincian biaya                                          (offer_print_template.php)
 *   monthlyCycleAllocations, monthlyCalendarAllocations    (AllocationService.php)
 */
(function (w, d) {
    'use strict';
    var F = w.FB, B = w.FB_SP;
    if (!F || !B) return;
    var form = F.form, $ = F.$, $$ = F.$$, id = F.id, esc = F.esc, rp = F.rp, angka = F.angka, desimal = F.desimal;
    var SATUAN = {
        daily_area: 'per m² per hari', monthly_area: 'per m² per bulan', daily_slot: 'per slot per hari',
        daily_point: 'per titik per hari', monthly: 'per bulan', fixed: 'untuk seluruh sewa'
    };

    function nilai(x) { var e = id(x); return e ? String(e.value || '').trim() : ''; }
    function centang(x) { var e = id(x); return !!(e && e.checked); }
    function pilihan(x) { var e = id(x), o = e && e.options && e.options[e.selectedIndex]; return o && o.value !== '' ? o.textContent.trim() : ''; }
    /** Pembulatan seperti round() PHP: sisa pecahan biner tidak ikut terbaca. */
    function bulat(x) { return Math.round(Number((x || 0).toPrecision(15))); }
    function ribuan(n) { return n > 0 ? Math.round(n).toLocaleString('id-ID') : ''; }
    // Angka dan satuannya tidak boleh terbelah di ujung baris.
    function utuh(t) { return t.replace(/ /g, '\u00a0'); }
    function luasTeks(n) { return utuh(F.teksAngka(n) + ' m²'); }
    function tebal(t) { return '<b>' + t + '</b>'; }
    function ubah(k, teks) { return ' <button type="button" class="fb-tx" data-ke="' + k + '">' + (teks || 'Ubah') + '</button>'; }

    // ── Tanggal ──────────────────────────────────────────────────────────
    function hariInkl(a, b) { a = F.tgl(a); b = F.tgl(b); return a && b && b >= a ? Math.round((b - a) / 864e5) + 1 : 0; }
    function bulanSewa(a, b) {
        a = F.tgl(a); b = F.tgl(b); if (!a || !b || b < a) return 1;
        var n = (b.getFullYear() - a.getFullYear()) * 12 + b.getMonth() - a.getMonth();
        if (b.getDate() >= a.getDate()) n++;
        return Math.max(1, n);
    }
    /** Sewa n bulan berakhir sehari sebelum tanggal yang sama. Tanggal yang tidak ada = hari terakhir bulannya. */
    function selesaiDari(a, n) {
        var t = F.tgl(a); if (!t) return '';
        var y = t.getFullYear(), m = t.getMonth() + n, akhir = new Date(y, m + 1, 0).getDate();
        return F.iso(t.getDate() > akhir ? new Date(y, m, akhir) : new Date(y, m, t.getDate() - 1));
    }
    function ym(t) { return t.getFullYear() + '-' + ('0' + (t.getMonth() + 1)).slice(-2); }
    function bulanTeks(k) { return F.BLN[+k.slice(5) - 1] + ' ' + k.slice(0, 4); }

    // ── Pembagian income, sama dengan yang ditulis saat SKP disetujui ────
    function siklus(a, b, diAkhir) {
        var out = [], k = F.tgl(a), e = F.tgl(b), n = 0;
        while (k && e && k <= e && n++ < 120) {
            var s = new Date(k.getFullYear(), k.getMonth() + 1, k.getDate()); s.setDate(s.getDate() - 1);
            if (s > e) s = e;
            out.push({ bulan: ym(diAkhir ? s : k), mulai: F.iso(k), nilai: 0 });
            k = new Date(s.getFullYear(), s.getMonth(), s.getDate() + 1);
        }
        return out;
    }
    function bulanKalender(a, b, tarif) {
        var out = [], s = F.tgl(a), e = F.tgl(b); if (!s || !e) return out;
        for (var k = new Date(s.getFullYear(), s.getMonth(), 1); k <= e; k = new Date(k.getFullYear(), k.getMonth() + 1, 1)) {
            var akhir = new Date(k.getFullYear(), k.getMonth() + 1, 0), x = k < s ? s : k, y = akhir > e ? e : akhir;
            var h = Math.round((y - x) / 864e5) + 1;
            out.push({ bulan: ym(k), hari: h, nilai: h === akhir.getDate() ? tarif : bulat(tarif * h / akhir.getDate()) });
        }
        return out;
    }
    function bagiRata(baris, total) {
        var n = baris.length, per = Math.floor(total / n), jalan = 0;
        baris.forEach(function (x, i) { x.nilai = i === n - 1 ? Math.round(total - jalan) : per; jalan += x.nilai; });
        return baris;
    }
    function tahapUntuk(tahap, mulai) {
        var pakai = tahap[0];
        tahap.forEach(function (t) { if (t.from <= mulai) pakai = t; });
        return pakai.amount;
    }
    function income(S, total) {
        if (!S.a || !S.b || S.balik || total <= 0) return [];
        if (!S.spread) return [{ bulan: S.a.slice(0, 7), nilai: total }];
        var bulanan = S.cara === 'monthly' || S.cara === 'monthly_area', baris;
        if (bulanan && !S.prorata) {
            baris = siklus(S.a, S.b, S.diAkhir);
            if (S.tahapSah) baris.forEach(function (x) { x.nilai = Math.round(tahapUntuk(S.tahap, x.mulai)); });
            else bagiRata(baris, total);
        } else if (S.prorata) {
            baris = bulanKalender(S.a, S.b, S.cara === 'monthly_area' ? S.tarif * Math.max(1, S.luas) : S.tarif);
            var dasar = baris.reduce(function (n, x) { return n + x.nilai; }, 0), hari = S.hari, jalan = 0;
            baris.forEach(function (x, i) {
                x.nilai = i === baris.length - 1 ? Math.round(total - jalan) : bulat(total * (dasar > 0 ? x.nilai / dasar : x.hari / hari));
                jalan += x.nilai;
            });
        } else baris = bagiRata(bulanKalender(S.a, S.b, 0), total);
        return baris;
    }
    /** Beberapa baris di bulan yang sama dijadikan satu, urut bulan. */
    function perBulan(daftar) {
        var j = {}; daftar.forEach(function (x) { j[x.bulan] = (j[x.bulan] || 0) + x.nilai; });
        return Object.keys(j).sort().map(function (k) { return { bulan: k, nilai: j[k] }; });
    }

    // ── Yang diketik orang dan yang terisi sendiri ───────────────────────
    // Isian otomatis boleh berganti mengikuti unit, template, atau tanggal.
    // Yang sudah diketik tidak pernah ditimpa.
    var ketik = {}, unit = B.unit, hit = null, aturan = null;
    var KUNCI = {
        area_sqm: 'area_sqm', unit_rate_fmt: 'unit_rate', pricing_type: 'pricing_type', contact_id: 'contact_id', template_id: 'template_id',
        pic_name: 'pic_name', dp_months: 'dp_months', deposit_months: 'deposit_months', billing_method: 'billing_method',
        cycle_recognition: 'cycle_recognition', slots_input: 'slots'
    };
    Object.keys(KUNCI).forEach(function (x) { var e = id(x); if (e && e.dataset.ketik === '1') ketik[KUNCI[x]] = true; });
    if (unit) {
        ketik.area_sqm = nilai('area_sqm') !== '' && parseFloat(nilai('area_sqm')) !== unit.area;
        ketik.unit_rate = nilai('unit_rate') !== '' && +nilai('unit_rate') !== Math.round(unit.rate);
        if (ketik.pricing_type) ketik.pricing_type = nilai('pricing_type') !== unit.cara;
    } else {
        ketik.area_sqm = nilai('area_sqm') !== ''; ketik.unit_rate = nilai('unit_rate') !== '';
    }
    if (nilai('billing_method') !== '') ketik.billing_method = true;
    var picAwal = nilai('pic_name'), lama = null, sedangIsi = false;

    form.addEventListener('input', function (e) {
        if (!e.isTrusted) return;
        var k = KUNCI[e.target.id];
        if (k) ketik[k] = e.target.value !== '';
    }, true);
    form.addEventListener('change', function (e) {
        if (!e.isTrusted) return;
        var k = KUNCI[e.target.id]; if (k && e.target.tagName === 'SELECT') ketik[k] = e.target.value !== '';
        // Luas: "10.5" di kotak teks dibaca PHP sebagai 105, jadi titik
        // desimalnya ditulis ulang menjadi koma begitu kotaknya ditinggalkan.
        if (e.target.matches('.item-area,.tier-luas') && /^\d+\.\d{1,2}$/.test(e.target.value.trim())) {
            e.target.value = e.target.value.trim().replace('.', ',');
            e.target.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (e.target.id === 'pricing_type') gantiCara();
        if (e.target.id === 'template_id') gantiTemplate();
    }, true);

    function setHarga(n) {
        var f = id('unit_rate_fmt'), h = id('unit_rate'); if (!f || !h) return;
        h.value = n > 0 ? Math.round(n) : ''; f.value = ribuan(n);
    }
    /** Harga unit berlaku untuk cara hitung unitnya sendiri, tidak untuk cara lain. */
    function gantiCara() {
        if (ketik.unit_rate || !unit) return;
        setHarga(nilai('pricing_type') === unit.cara ? unit.rate : 0);
        hitungUlang();
    }
    function hitungUlang() { if (w.claraRingkasBiaya) w.claraRingkasBiaya(); }
    // Dikirim skrip bersama SEBELUM ia mengisi luas, harga, dan cara hitung.
    d.addEventListener('clara:unit', function (e) {
        var m = e.detail, pt = id('pricing_type'), sendiri = ketik.pricing_type ? pt.value : '';
        unit = { area: parseFloat(m.area_sqm) || 0, rate: parseFloat(m.rate) || 0, cara: m.pricing_type || '' };
        if (!ketik.area_sqm && id('area_sqm')) id('area_sqm').value = '';
        if (!ketik.unit_rate) setHarga(0);
        Promise.resolve().then(function () {
            var l = id('area_sqm'); if (l && parseFloat(l.value) > 0) l.value = String(parseFloat(l.value));   // 10,50 menjadi 10,5
            if (sendiri && sendiri !== pt.value) {
                pt.value = sendiri;
                if (!ketik.unit_rate) setHarga(0);
                pt.dispatchEvent(new Event('change', { bubbles: true }));
            }
            jadwal();
        });
    });
    d.addEventListener('clara:lokasi', jadwal);
    d.addEventListener('clara:template', function (e) { aturan = e.detail; jadwal(); });
    d.addEventListener('clara:hitung', function (e) { if (e.detail) hit = e.detail; jadwal(); });

    /** Template tanpa DP: suratnya tidak menyebut DP, jadi nominalnya dilepas. */
    function pakaiDp() {
        var o = id('template_id') && id('template_id').options[id('template_id').selectedIndex];
        if (o && +o.value > 0) return o.dataset.dp === '1';
        return aturan ? !!aturan.dp_required : true;
    }
    function gantiTemplate() {
        if (!pakaiDp()) {
            var f = id('dp_fmt'); if (f) { f.dataset.touched = ''; f.value = ''; id('dp_amount').value = ''; }
            ketik.dp_months = false;
        }
    }

    // ── Client dan kontak ────────────────────────────────────────────────
    var kontak = id('contact_id');
    function segarKontak() {
        if (!kontak || !kontak.options.length) return;
        var n = kontak.options.length - 1, t = !angka(nilai('client_id')) ? 'Pilih client dulu' : n ? 'Pilih' : 'Belum ada kontak';
        if (kontak.options[0].value === '' && kontak.options[0].textContent !== t) kontak.options[0].textContent = t;
    }
    if (kontak) new MutationObserver(function (m) {
        if (!m.some(function (x) { return x.type === 'childList' && x.target === kontak; })) return;
        // Client berganti: kontak yang tadi dipilih milik client lain.
        ketik.contact_id = false;
        if (!kontak.value && kontak.options.length === 2) kontak.selectedIndex = 1;
        segarKontak(); jadwal();
    }).observe(kontak, { childList: true });

    // ── Lama sewa ────────────────────────────────────────────────────────
    var tombolLama = $$('#fb-lama button[data-bln]');
    function tandaiLama(n) {
        lama = n;
        tombolLama.forEach(function (b) { b.setAttribute('aria-pressed', n !== null && +b.dataset.bln === n ? 'true' : 'false'); });
    }
    function bacaLama() {
        var a = nilai('start_date'), b = nilai('end_date');
        if (!a || !b) { if (b) tandaiLama(0); return; }
        var cocok = [1, 3, 6, 12].filter(function (n) { return selesaiDari(a, n) === b; })[0];
        tandaiLama(cocok || 0);
    }
    function isiSelesai() {
        var a = nilai('start_date'); if (!lama || !a) return;
        sedangIsi = true; F.setTgl(id('end_date'), selesaiDari(a, lama)); sedangIsi = false;
    }
    if (id('fb-lama')) id('fb-lama').addEventListener('click', function (e) {
        var b = e.target.closest('button[data-bln]'); if (!b || b.disabled) return;
        tandaiLama(+b.dataset.bln); F.kotor(true); isiSelesai();
        if (lama === 0) F.lompat(nilai('start_date') ? 'end_date' : 'start_date');
        jadwal();
    });
    if (id('start_date')) id('start_date').addEventListener('change', function () { if (!sedangIsi) { if (lama) isiSelesai(); else if (nilai('end_date')) bacaLama(); } });
    if (id('end_date')) id('end_date').addEventListener('change', function () { if (!sedangIsi) bacaLama(); });

    // ── Satu lokasi atau paket ───────────────────────────────────────────
    var paketCek = id('is_bundle');
    function barisPaket() {
        return $$('#bundle-body .bundle-row').map(function (tr) {
            var q = function (s) { return tr.querySelector(s); }, h = q('.item-harga'), p = q('[name="item_dp[]"]'), t = q('[name="item_deposit[]"]');
            return {
                tr: tr, kode: q('.item-kode').value.trim(), nama: q('.item-nama').value.trim(), cari: q('.item-cari').value.trim(), luas: Math.max(0, desimal(q('.item-area').value)),
                luasOto: q('.item-area').dataset.auto === '1', hHarga: h, hDp: p, hDep: t, harga: angka(h.value), dp: angka(p.value), dep: angka(t.value)
            };
        });
    }
    function terisi(x) { return x.kode !== '' || x.nama !== ''; }
    function terapkanPaket(on) {
        if (on) ['prorata_kalender', 'diskon_aktif'].forEach(function (x) { if (id(x)) id(x).checked = false; });
        paketCek.checked = on;
        paketCek.dispatchEvent(new Event('change', { bubbles: true }));
        form.dataset.mode = on ? 'paket' : 'satu';
        $$('.fb-pil [data-paket]').forEach(function (b) { b.setAttribute('aria-checked', (b.dataset.paket === '1') === on ? 'true' : 'false'); });
        F.kotor(true); hitungUlang(); jadwal();
    }
    $$('.fb-pil [data-paket]').forEach(function (b, i, semua) {
        b.addEventListener('click', function () {
            var on = b.dataset.paket === '1'; if (!paketCek || paketCek.checked === on) return;
            var n = on ? 0 : barisPaket().filter(terisi).length;
            if (!n) { terapkanPaket(on); return; }
            F.tanya('Hapus ' + n + ' lokasi dari penawaran ini?', 'Penawarannya menjadi satu lokasi. Harga, DP, dan deposit tiap lokasi ikut terhapus.', 'Hapus', 'Batal', true).then(function (ya) {
                if (!ya) return;
                // Dikosongkan dulu, supaya skrip bersama tidak bertanya lagi.
                $$('#bundle-body .bundle-row input').forEach(function (x) { x.value = ''; x.dataset.auto = ''; });
                terapkanPaket(false);
            });
        });
        b.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
            e.preventDefault(); semua[(i + 1) % semua.length].focus(); semua[(i + 1) % semua.length].click();
        });
    });
    form.addEventListener('click', function (e) {
        var t = e.target.closest('#bundle-add,#tier-tambah,#tahap-tambah');
        if (t) {
            F.kotor(true);
            var baris = $$('tbody tr', form.querySelector({ 'bundle-add': '#bundle-table', 'tier-tambah': '#tier-tabel', 'tahap-tambah': '#tahap-tabel' }[t.id])).pop();
            var kotak = baris && baris.querySelector(t.id === 'bundle-add' ? '.item-cari' : 'input:not([type=hidden])');
            if (kotak && t.id !== 'tahap-tambah') kotak.focus();
        }
        if (e.target.closest('.fb-hps')) F.kotor(true);
        if (e.target.closest('button')) jadwal();
    });

    // ── Keadaan formulir ─────────────────────────────────────────────────
    function barisTahap() {
        return $$('#tahap-tabel tbody tr').map(function (tr) {
            return { tr: tr, from: (tr.querySelector('input[name^="tahap_mulai"]') || {}).value || '', amount: angka((tr.querySelector('.tahap-nilai') || {}).value) };
        });
    }
    function barisTier() {
        return $$('#tier-tabel tbody tr').map(function (tr) {
            return { tr: tr, luas: Math.max(0, desimal(tr.querySelector('.tier-luas').value)), tarif: angka(tr.querySelector('.tier-tarif').value) };
        });
    }
    function baca() {
        var S = { paket: centang('is_bundle'), a: nilai('start_date'), b: nilai('end_date') };
        S.client = angka(nilai('client_id')); S.clientNama = S.client ? (nilai('cliSearch') || nilai('cliSearch-t')) : '';
        S.kontak = pilihan('contact_id'); S.pic = nilai('pic_name'); S.tpl = pilihan('template_id');
        S.balik = !!(S.a && S.b && S.b < S.a);
        S.hari = hariInkl(S.a, S.b); S.bulan = bulanSewa(S.a, S.b); S.lengkap = !!(S.a && S.b && !S.balik);
        S.cara = nilai('pricing_type') || 'daily_area';
        var bm = nilai('billing_method');
        S.spread = bm === 'spread' || (bm !== 'anchor_cycle' && S.bulan > 1); S.oto = bm === '';
        S.diAkhir = nilai('cycle_recognition') === 'cycle_end';
        S.prorata = !S.paket && centang('prorata_kalender') && (S.cara === 'monthly' || S.cara === 'monthly_area');
        S.unit = nilai('master_code');
        var teks = $('#sp-lokasi [data-f="master_code"] input'); S.unitNama = S.unit ? (teks.value.split(' — ')[1] || '') : '';
        S.luas = parseFloat(nilai('area_sqm')) || 0; S.ukuran = nilai('ukuran');
        S.slot = id('slots_wrap') && id('slots_wrap').style.display !== 'none' ? Math.max(1, parseFloat(nilai('slots_input')) || 1) : 0;

        // Harga satu lokasi: angkanya dari skrip bersama.
        var h = hit || {};
        S.harga = +nilai('unit_rate') || 0; S.hitungan = h.calc || 0; S.nego = h.override || 0; S.dasarBulan = h.dasarBulan || 0;
        S.tarif = h.rate || 0; S.total = Math.round(h.total || 0); S.dariTahap = false;
        S.perBulan = angka(nilai('monthly_disp'));
        S.diskon = !S.paket && centang('diskon_aktif'); S.hargaDiskon = angka(nilai('publish_fmt'));
        S.diskonSah = S.diskon && S.hargaDiskon > 0 && S.harga > 0 && S.hargaDiskon < S.harga;

        // Harga bertahap.
        S.tahapBaris = S.paket ? [] : barisTahap();
        S.tahap = S.tahapBaris.filter(function (t) { return t.from && t.amount > 0; }).sort(function (x, y) { return x.from < y.from ? -1 : 1; });
        S.tahapSebab = [];
        if (S.tahap.length) {
            if (S.cara !== 'monthly') S.tahapSebab.push('cara hitung harganya harus Per bulan');
            if (!S.spread) S.tahapSebab.push('income-nya harus dibagi rata tiap bulan');
        }
        S.tahapSah = S.tahap.length > 0 && !S.tahapSebab.length && S.lengkap;
        if (S.tahapSah) {
            S.tahapIsi = siklus(S.a, S.b, false).map(function (x) { return tahapUntuk(S.tahap, x.mulai); });
            S.total = S.tahapIsi.reduce(function (n, x) { return n + Math.round(x); }, 0); S.dariTahap = true;
        }

        // Paket.
        S.semua = S.paket ? barisPaket() : []; S.item = S.semua.filter(terisi);
        S.tier = S.paket && centang('pakai_tier'); S.tierBaris = S.tier ? barisTier() : [];
        S.tierSah = S.tierBaris.filter(function (t) { return t.luas > 0 && t.tarif > 0; });
        S.luasPaket = S.item.reduce(function (n, x) { return n + x.luas; }, 0);
        if (S.paket) {
            S.tierTotal = bulat(S.tierSah.reduce(function (n, t) { return n + Math.round(t.luas * 100) / 100 * t.tarif * S.hari; }, 0));
            S.pakaiTier = S.tierSah.length > 0 && S.tierTotal > 0 && S.item.length >= 2;
            if (S.pakaiTier) {
                var semuaLuas = S.item.every(function (x) { return x.luas > 0; }), jalan = 0, n = S.item.length;
                S.item.forEach(function (x, i) {
                    x.total = i === n - 1 ? bulat(S.tierTotal - jalan) : bulat(semuaLuas ? S.tierTotal * (x.luas / S.luasPaket) : S.tierTotal / n);
                    jalan += x.total; x.bln = bulat(x.total / S.bulan);
                });
            } else S.item.forEach(function (x) { x.bln = x.harga; x.total = x.harga * S.bulan; });
            S.total = S.item.reduce(function (t, x) { return t + x.total; }, 0);
            S.jmlBulan = S.item.reduce(function (t, x) { return t + x.bln; }, 0);
            if (S.pakaiTier) S.cara = 'daily_area';
        }

        // Biaya lain, dengan rumus yang sama seperti di surat.
        S.tarifPpn = w.claraPpnTarif ? w.claraPpnTarif() : 0.11;
        var o = id('template_id') && id('template_id').options[id('template_id').selectedIndex];
        S.persen = (o && o.dataset.persen) || '12';
        S.ppn = centang('ppn_flag');
        S.adaListrik = !!id('listrik_on'); S.listrikOn = S.adaListrik && centang('listrik_on');
        S.satuanOto = S.hari > 0 ? Math.max(1, Math.round(S.hari / 30)) : 1;
        S.satuan = angka(nilai('listrik_unit')) || S.satuanOto;
        S.listrikBln = angka(nilai('listrik_fmt')); S.listrikKetik = id('listrik_total') && id('listrik_total').dataset.manual === '1' ? angka(nilai('listrik_total')) : 0;
        S.listrik = S.listrikOn ? (S.listrikKetik || S.listrikBln * S.satuan) : 0;
        S.scOn = centang('sc_flag'); S.sc = S.scOn ? angka(nilai('sc_fmt')) : 0;
        S.dpAda = !S.paket && pakaiDp();
        S.dp = S.paket ? S.item.reduce(function (t, x) { return t + x.dp; }, 0) : (S.dpAda ? angka(nilai('dp_amount')) : 0);
        S.dep = S.paket ? S.item.reduce(function (t, x) { return t + x.dep; }, 0) : angka(nilai('deposit_amount'));
        S.lunas = centang('deposit_paid');
        S.ppnSewa = S.ppn ? bulat(S.total * S.tarifPpn) : 0; S.ppnListrik = S.ppn ? bulat(S.listrik * S.tarifPpn) : 0;
        S.scPpn = S.ppn ? bulat(S.sc * S.tarifPpn) : 0; S.scTotal = (S.sc + S.scPpn) * S.bulan;
        S.grand = S.total + S.listrik + S.ppnSewa + S.ppnListrik + S.scTotal + (S.lunas ? 0 : S.dep);
        if (S.diskonSah && S.total > 0 && h.tarifEfektif > 0 && !S.dariTahap) {
            var kali = S.total / Math.round(h.tarifEfektif), pakai = Math.round(h.tarifEfektif);
            if (S.harga > pakai) S.potongan = { persen: Math.round((S.harga - pakai) / S.harga * 10000) / 100, rp: bulat((S.harga - pakai) * kali), awal: bulat(S.harga * kali), pakai: pakai };
        }
        S.income = S.paket
            ? perBulan([].concat.apply([], S.item.map(function (x) { return income(S, x.total); })))
            : perBulan(income(S, S.total));
        S.kode = S.paket ? S.item.map(function (x) { return x.kode; }).filter(Boolean) : (S.unit ? [S.unit] : []);
        return S;
    }

    // ── Bentrok dan data dobel ───────────────────────────────────────────
    var cek = { kunci: '', keadaan: '', data: null }, riwayat = {}, jamCek = 0, batalCek = null;
    function kunciCek(S) { return S.kode.length && S.lengkap ? [S.client, S.kode.join('|'), S.a, S.b].join('~') : ''; }
    function periksaLokasi(S) {
        var k = kunciCek(S);
        if (k === cek.kunci) return;
        cek = { kunci: k, keadaan: k ? 'tunggu' : '', data: null };
        clearTimeout(jamCek); if (batalCek) batalCek.abort();
        if (!k || !B.bisa) return;
        jamCek = setTimeout(function () {
            var c = w.AbortController ? new AbortController() : null, habis = false; batalCek = c;
            var usai = function (keadaan, data) {
                if (habis || cek.kunci !== k) return;
                habis = true; clearTimeout(batas); cek.keadaan = keadaan; cek.data = data;
                if (data && data.riwayat) riwayat = data.riwayat;
                jadwal();
            };
            // Internet lambat tidak boleh menahan orang selamanya.
            var batas = setTimeout(function () { usai('gagal', null); if (c) c.abort(); }, 6000);
            fetch('?r=konfirmasi_cek&client_id=' + S.client + '&unit=' + encodeURIComponent(S.kode.join('|')) + '&mulai=' + S.a + '&selesai=' + S.b + '&offer_id=' + B.id,
                { cache: 'no-store', credentials: 'same-origin', signal: c ? c.signal : undefined })
                .then(function (r) { if (!r.ok || r.redirected) throw 0; return r.json(); })
                .then(function (j) { usai('ok', j); })
                .catch(function () { usai('gagal', null); });
        }, 400);
    }
    function cobaLagi() { cek.kunci = ''; cek.keadaan = ''; jadwal(); }
    d.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-coba]')) cobaLagi(); });
    function namaData(x) {
        var m = /^Transaksi #(\d+)$/.exec(x.nama); if (m) return 'transaksi nomor ' + m[1];
        return x.nama.charAt(0).toLowerCase() + x.nama.slice(1);
    }
    function pesanCek(S) {
        if (!cek.keadaan) return ['', ''];
        if (cek.keadaan === 'tunggu') return ['tunggu', 'Memeriksa lokasi dan tanggal.'];
        if (cek.keadaan === 'gagal') return ['kurang', 'Belum bisa memeriksa bentrok. Lihat sendiri di Kalender. <button type="button" class="fb-tx" data-coba>Coba lagi</button>'];
        var b = cek.data.bentrok || [], o = cek.data.dobel || [], isi = [];
        o.forEach(function (x) { isi.push(tebal('Mirip ' + esc(namaData(x)) + '.') + ' Client' + (S.paket ? ', lokasi ' + esc(x.unit) + ',' : ', lokasi,') + ' dan tanggalnya sama atau beririsan. Jangan dibuat dua kali.'); });
        if (b.length) isi.push(tebal('Sudah terisi:') + ' ' + b.map(function (x) { return (S.paket ? esc(x.unit) + ', ' : '') + esc(x.client) + ', ' + F.rentang(x.mulai, x.selesai) + ', PIC ' + esc(x.pic); }).join('<br>') + '.<br>Lanjutkan hanya kalau lokasinya memang dibagi.');
        if (isi.length) return ['kurang', isi.join('<br>')];
        return ['baik', S.paket ? 'Semua lokasi kosong pada tanggal yang dipilih.' : 'Lokasi ini kosong pada tanggal yang dipilih.'];
    }

    // ── Yang harus dibetulkan (merah) dan yang perlu dilihat (kuning) ────
    var kotakBentrok = id('fb-bentrok'), bentrokAwal = null;
    function periksa(S) {
        var merah = [], kuning = [];
        function m(n, ke, nama, pesan) { merah.push({ n: n, ke: ke, nama: nama, pesan: pesan }); }
        function k(n, kat, pesan, ke) { kuning.push({ n: n, kat: kat, pesan: pesan, ke: ke }); }
        // 1. Penyewa
        if (!S.client) m(1, 'client_id', 'Client', nilai('cliSearch') ? 'Client belum dipilih dari daftar.' : 'Client belum dipilih.');
        if (!S.pic) m(1, 'pic_name', 'PIC Sales', 'PIC belum diisi.');
        if (S.client && !S.kontak) k(1, 'client', 'Contact person belum diisi.', 'contact_id');
        if (!B.adaTemplate) k(1, '', 'Belum ada template surat. Buat dulu di Template Penawaran.', 'template_id');
        // 2. Lokasi dan tanggal
        if (!S.paket) {
            if (!S.unit) m(2, 'master_code', 'Lokasi', $('#masterSearch') && nilai('masterSearch') ? 'Lokasi belum dipilih dari daftar.' : 'Lokasi belum dipilih.');
            else if (!S.luas) k(2, 'unit', /area/.test(S.cara) ? 'Luasnya kosong, jadi harganya dihitung untuk 1 m² saja.' : 'Luasnya kosong.', 'area_sqm');
            var u = /(\d+(?:[.,]\d+)?)\s*(?:m\s*)?[x×]\s*(\d+(?:[.,]\d+)?)/i.exec(S.ukuran);
            var lu = u ? parseFloat(u[1].replace(',', '.')) * parseFloat(u[2].replace(',', '.')) : 0;
            if (S.luas && lu && Math.abs(lu - S.luas) > 0.05) k(2, 'unit', 'Ukuran ' + esc(S.ukuran) + ' tidak sama dengan luas ' + luasTeks(S.luas) + '.', 'ukuran');
        } else {
            var tanpa = S.semua.filter(function (x) { return !x.kode && (x.nama || x.cari); });
            if (tanpa.length) m(2, 'spk-lok', 'Unit / titik', tanpa.length + ' lokasi belum dipilih dari daftar.');
            else if (S.item.length < 2) m(2, 'spk-lok', 'Lokasi paket', 'Paket paling sedikit 2 lokasi.');
            var kembar = S.kode.filter(function (x, i) { return S.kode.indexOf(x) !== i; });
            if (kembar.length) k(2, 'dobel', esc(kembar[0]) + ' dipilih lebih dari sekali.', 'spk-lok');
        }
        if (!S.a) m(2, 'start_date', 'Tanggal mulai', 'Tanggal mulai belum diisi.');
        if (!S.b) m(2, 'end_date', 'Tanggal selesai', 'Tanggal selesai belum diisi.');
        if (S.balik) m(2, 'end_date', 'Tanggal selesai', 'Tanggal selesai lebih awal dari tanggal mulai.');
        else if (S.a) {
            var beda = Math.round((F.tgl(S.a) - new Date(new Date().setHours(0, 0, 0, 0))) / 864e5);
            if (Math.abs(beda) > 300) k(2, 'periode', 'Mulainya jauh dari hari ini. Periksa tahunnya.', 'start_date');
            else if (beda < 0 && !B.ubah) k(2, 'periode', 'Tanggal mulainya sudah lewat. Pastikan memang begitu.', 'start_date');
        }
        if (cek.keadaan === 'ok' || cek.keadaan === 'gagal') { var p = pesanCek(S); if (p[0] === 'kurang') k(2, 'dobel', p[1], ''); }
        if (kotakBentrok && S.paket) {
            if (bentrokAwal === null) bentrokAwal = [S.kode.join('|'), S.a, S.b].join('~');
            var tetapSama = bentrokAwal === [S.kode.join('|'), S.a, S.b].join('~');
            kotakBentrok.hidden = !tetapSama;
            if (tetapSama) {
                if (!centang('abaikan_bentrok')) m(2, 'abaikan_bentrok', 'Lokasi yang bentrok', 'Lokasinya bentrok dengan penawaran lain.');
                else if (!nilai('alasan_bentrok')) m(2, 'alasan_bentrok', 'Alasan tetap disimpan', 'Tulis alasannya dulu.');
            }
        }
        // Batas angka yang di formulir lama ditahan oleh peramban.
        if (!S.paket) [['area_sqm', 2, 'Luas'], ['slots_input', 2, 'Jumlah slot'], ['dp_months', 3, 'DP berapa bulan'], ['deposit_months', 3, 'Deposit berapa bulan']].forEach(function (x) {
            var e = id(x[0]), v = e && e.validity;
            if (!v || v.valid || e.type === 'hidden' || (x[0] === 'dp_months' && !S.dpAda) || (x[0] === 'slots_input' && !S.slot)) return;
            m(x[1], KUNCI[x[0]], x[2], v.badInput ? 'Isi dengan angka.' : v.rangeUnderflow ? (x[0] === 'area_sqm' ? 'Luasnya tidak boleh kurang dari nol.' : 'Paling sedikit ' + e.min + (x[0] === 'slots_input' ? ' slot.' : ' bulan.'))
                : x[0] === 'area_sqm' ? 'Paling banyak dua angka di belakang koma.' : 'Isi kelipatan setengah bulan, misalnya 1 atau 1,5.');
        });
        // 3. Harga
        if (S.paket) {
            if (S.tier) {
                if (!S.tierSah.length) m(3, 'pakai_tier', 'Tingkatan harga', 'Luas dan harga tingkatannya belum diisi.');
                var separuh = S.tierBaris.filter(function (t) { return (t.luas > 0) !== (t.tarif > 0); });
                if (S.tierSah.length && separuh.length) m(3, 'pakai_tier', 'Tingkatan harga', 'Ada tingkatan yang luas atau harganya masih kosong.');
                if (S.tierSah.length && S.item.some(function (x) { return !x.luas; })) k(3, 'unit', 'Ada lokasi tanpa luas, jadi harganya dibagi rata. Isi luasnya supaya tepat.', 'spk-lok');
            } else {
                var kosong = S.item.filter(function (x) { return !x.harga; });
                if (kosong.length) m(3, 'spk-harga', 'Harga tiap lokasi', kosong.length + ' lokasi harganya masih kosong.');
            }
        } else {
            if (S.lengkap && S.total <= 0) k(3, 'harga', 'Nilai sewanya masih nol, jadi suratnya tercetak Rp 0.', 'unit_rate');
            else if (!S.harga && S.total > 0 && !S.dariTahap) k(3, 'harga', 'Harga sewanya kosong, jadi tidak tercetak di surat.', 'unit_rate');
            if (S.cara === 'fixed' && S.harga) k(3, 'satuan', 'Harga paket atau borongan, jadi tidak ada harga per m² di surat.', 'pricing_type');
            if (S.perBulan > 0 && S.total > 0) {
                var kira = Math.max(1, Math.round(S.hari / 30.4));
                if (kira > 1 && S.perBulan >= S.total) k(3, 'harga', 'Harga per bulan sama dengan total kontrak. Isi harga untuk satu bulan saja.', 'monthly_amount');
                else if (Math.abs(S.perBulan * kira - S.total) > S.total * 0.1) k(3, 'harga', kira + ' bulan × ' + rp(S.perBulan) + ' tidak sama dengan totalnya.', 'monthly_amount');
            }
            if (S.diskon && !S.diskonSah) m(3, 'tarif_diskon', 'Harga setelah diskon', !S.harga ? 'Isi harga sewanya dulu.' : !S.hargaDiskon ? 'Harga setelah diskon belum diisi.' : 'Harga setelah diskon harus lebih kecil dari harga sewa.');
            if (S.tahapSebab.length) k(3, 'harga', 'Harga bertahap ini tidak akan tersimpan: ' + F.daftar(S.tahapSebab) + '.', 'sp-tahap');
        }
        if (S.listrikOn && S.listrik <= 0) m(3, 'electricity_monthly', 'Listrik per bulan', 'Listrik menyala, tetapi nominalnya kosong.');
        if (S.scOn && S.sc <= 0) m(3, 'sc_monthly', 'Service charge', 'Service charge menyala, tetapi nominalnya kosong.');
        if (S.adaListrik && !S.listrikOn) k(3, 'listrik', 'Listrik tidak dikenakan. Pastikan memang tidak ada.', 'electricity_flag');
        if (!S.ppn) k(3, 'ppn', 'Harga dianggap bersih tanpa PPN.', 'ppn_flag');
        if (S.total > 0 && !S.dep) k(3, 'deposit', 'Deposit kosong. Pastikan memang tidak dikenakan.', S.paket ? 'spk-harga' : 'deposit_amount');
        if (S.lengkap && !S.spread && S.a.slice(0, 7) !== S.b.slice(0, 7)) k(3, 'income', 'Sewanya melewati pergantian bulan. Pastikan bulan income-nya sudah benar.', 'billing_method');
        return { merah: merah, kuning: kuning };
    }

    // ── Menggambar ───────────────────────────────────────────────────────
    var dicoba = !!B.kotor;
    function isiHtml(el, html) { if (el && el._isi !== html) { el.innerHTML = html; el._isi = html; } }
    function teksEl(el, t) { if (el && el.textContent !== t) el.textContent = t; }

    function segarTanda(S, H) {
        function salah(k) { var x = H.merah.filter(function (y) { return y.ke === k; })[0]; return x ? x.pesan : ''; }
        // Isian yang belum disentuh cukup bertanda "Wajib diisi". Kalimat
        // merahnya baru keluar kalau isinya keliru, atau setelah mencoba menyimpan.
        function wajib(k, ada, oto, keliru) { F.tanda(k, ada ? (oto ? 'a' : 'k') : 'w', keliru || dicoba ? salah(k) : ''); }
        function bebas(k, ada, oto) { F.tanda(k, ada ? (oto ? 'a' : 'k') : 'o', salah(k)); }
        if (!B.bisa) { $$('.fb-f[data-f]', form).forEach(function (f) { F.tanda(f, ''); }); return; }
        wajib('client_id', S.client > 0, false, nilai('cliSearch') !== '' && d.activeElement !== id('cliSearch'));
        bebas('contact_id', S.kontak !== '', !ketik.contact_id);
        wajib('pic_name', S.pic !== '', id('pic_name').type === 'hidden' || (S.pic === picAwal && !ketik.pic_name));
        F.tanda('template_id', B.adaTemplate ? (ketik.template_id ? 'k' : 'a') : '');
        bebas('referrer_name', nilai('referrer_name') !== '');
        if (!S.paket) {
            wajib('master_code', S.unit !== '', false, nilai('masterSearch') !== '' && d.activeElement !== id('masterSearch'));
            bebas('area_sqm', S.luas > 0, !ketik.area_sqm);
            bebas('ukuran', S.ukuran !== ''); bebas('keterangan', nilai('keterangan') !== '');
            if (id('slots_wrap')) F.tanda('slots', ketik.slots ? 'k' : 'a', salah('slots'));
        }
        wajib('start_date', S.a !== '');
        wajib('end_date', S.b !== '', lama > 0, S.balik);
        F.tanda('pricing_type', ketik.pricing_type ? 'k' : 'a');
        F.tanda('unit_rate', S.harga > 0 ? (ketik.unit_rate ? 'k' : 'a') : S.total > 0 ? 'o' : '');
        F.tanda('total_calculated', 'q');
        bebas('override_amount', angka(nilai('override_fmt')) > 0); bebas('monthly_amount', S.perBulan > 0);
        if (S.adaListrik) {
            wajib('electricity_monthly', S.listrikBln > 0 || S.listrikKetik > 0, id('listrik_fmt').dataset.manual !== '1', S.listrikOn);
            F.tanda('electricity_units', S.listrikKetik ? 'q' : angka(nilai('listrik_unit')) ? 'k' : 'a');
            F.tanda('electricity_amount', S.listrikKetik ? 'k' : 'a');
        }
        wajib('sc_monthly', S.sc > 0); wajib('tarif_diskon', S.hargaDiskon > 0, false, S.hargaDiskon > 0);
        F.tanda('dp_months', ketik.dp_months ? 'k' : 'a', salah('dp_months')); F.tanda('deposit_months', ketik.deposit_months ? 'k' : 'a', salah('deposit_months'));
        F.tanda('dp_amount', id('dp_fmt').dataset.touched ? 'k' : 'a'); F.tanda('deposit_amount', id('dep_fmt').dataset.touched ? 'k' : 'a');
        F.tanda('billing_method', nilai('billing_method') ? 'k' : 'a'); F.tanda('cycle_recognition', S.diAkhir ? 'k' : 'a');
        bebas('rev_note', nilai('rev_note') !== '');
        if (kotakBentrok) { wajib('alasan_bentrok', nilai('alasan_bentrok') !== ''); pembungkusErr('abaikan_bentrok', dicoba && !!salah('abaikan_bentrok')); }
        $$('.fb select', d).forEach(function (s) { s.classList.toggle('kosong', s.value === ''); });
    }
    function pembungkusErr(k, on) { var f = F.pembungkus(k); if (f) f.classList.toggle('err', on); }

    function segarTeks(S, H) {
        var kunci = H.merah;
        teksEl(id('lb-harga'), S.cara === 'fixed' ? 'Harga untuk seluruh sewa' : 'Harga sewa ' + (SATUAN[S.cara] || ''));
        teksEl(id('fb-ppn-persen'), S.persen);
        form.dataset.dp = S.dpAda ? '1' : '0';
        id('dp_ketik').value = id('dp_fmt').dataset.touched ? '1' : ''; id('deposit_ketik').value = id('dep_fmt').dataset.touched ? '1' : '';

        // Lokasi dan tanggal.
        var p = B.bisa ? pesanCek(S) : ['', ''];
        F.setPsn(id('fb-cek-lokasi'), S.paket ? '' : p[0], S.paket ? '' : p[1]);
        F.setPsn(id('fb-cek-paket'), S.paket ? p[0] : '', S.paket ? p[1] : '');
        var pk = kunci.filter(function (x) { return x.ke === 'spk-lok'; })[0], pe = id('fb-pe-paket'), tampil = pk && (dicoba || S.semua.some(function (x) { return !x.kode && x.cari && x.tr.querySelector('.item-cari') !== d.activeElement; }));
        teksEl(pe, tampil ? pk.pesan : ''); pe.hidden = !tampil;
        S.semua.forEach(function (x) {
            x.tr.querySelector('.item-cari').closest('td').classList.toggle('err', !x.kode && (dicoba ? S.item.length < 2 || terisi(x) : !!x.cari && x.tr.querySelector('.item-cari') !== d.activeElement));
            x.tr.querySelector('.item-area').closest('td').classList.toggle('at', x.luasOto && x.luas > 0);
        });
        var tg = H.kuning.filter(function (x) { return x.kat === 'periode'; })[0];
        F.setPsn(id('fb-cek-tanggal'), 'kurang', B.bisa && tg ? tg.pesan : '');

        // Harga satu lokasi.
        var belumLengkap = (S.cara === 'fixed' || S.lengkap ? [] : ['tanggal']).concat(/area/.test(S.cara) && !S.luas ? ['luas'] : []);
        var ft = id('fb-total'); if (ft.value !== ribuan(S.hitungan)) ft.value = ribuan(S.hitungan);
        F.bawah('total_calculated', S.dariTahap ? 'Dipakai: ' + tebal(rp(S.total)) + ' (harga bertahap)'
            : S.nego > 0 ? 'Dipakai: ' + tebal(rp(S.nego)) + ' (hasil nego)'
            : S.harga > 0 && belumLengkap.length ? 'Isi ' + belumLengkap.join(' dan ') + 'nya dulu supaya totalnya terhitung.' : '');
        F.bawah('tarif_diskon', S.diskonSah && S.potongan
            ? 'Diskon ' + String(S.potongan.persen).replace('.', ',') + '%. ' + rp(S.potongan.awal) + ' dikurangi ' + rp(S.potongan.rp) + ' = ' + tebal(rp(S.total)) : '');

        // Listrik dan service charge.
        if (S.adaListrik) {
            var o0 = id('listrik_unit').options[0]; teksEl(o0, 'Otomatis' + (S.lengkap ? ', ' + S.satuanOto + ' ×' : ''));
            F.bawah('electricity_amount', !S.listrikOn || !S.listrik ? '' : (S.ppn ? 'Dengan PPN ' + rp(S.listrik + S.ppnListrik) + '.' : 'Tanpa PPN.')
                + (S.listrikKetik && B.bisa ? ' <button type="button" class="fb-tx" data-otomatis="listrik">Pakai hitungan otomatis</button>' : ''));
            F.bawah('electricity_units', S.listrikKetik ? 'Tidak dipakai, karena totalnya diketik sendiri.' : '');
        }
        F.bawah('sc_monthly', S.sc > 0 ? (S.ppn ? 'Dengan PPN ' + rp(S.sc + S.scPpn) + ' per bulan. ' : '') + S.bulan + ' bulan = ' + tebal(rp(S.scTotal)) : '');
        saklar('electricity_flag', S.listrikOn ? rp(S.listrik) : ''); saklar('ppn_flag', S.ppnSewa + S.ppnListrik > 0 ? rp(S.ppnSewa + S.ppnListrik) : '');
        saklar('sc_flag', S.scTotal > 0 ? rp(S.scTotal) : ''); saklar('diskon_aktif', S.diskonSah && S.potongan ? '-' + rp(S.potongan.rp) : '');
        saklar('deposit_paid', '');

        // DP dan deposit yang diketik, tetapi berbeda dari hitungannya.
        [['dp_amount', 'dp_fmt', 'dp_months'], ['deposit_amount', 'dep_fmt', 'deposit_months']].forEach(function (x) {
            var f = id(x[1]), harus = Math.round(S.dasarBulan * (parseFloat(nilai(x[2])) || 0)), kini = angka(f.value);
            F.bawah(x[0], B.bisa && f.dataset.touched && harus > 0 && harus !== kini
                ? 'Hitungan otomatisnya ' + rp(harus) + '. <button type="button" class="fb-tx" data-otomatis="' + x[0] + '">Pakai</button>' : '');
        });

        // Harga bertahap.
        var kt = '', jt = 'tahu', r = 'Tidak ada';
        if (S.tahap.length) {
            r = S.tahap.length + ' tahap' + (S.tahapSah ? ', total ' + rp(S.total) : '');
            if (S.tahapSebab.length) { jt = 'salah'; kt = tebal('Harga bertahap ini tidak akan tersimpan.') + ' Syaratnya: ' + F.daftar(S.tahapSebab) + '.' + ubah(S.cara !== 'monthly' ? 'pricing_type' : 'billing_method'); r += ', tidak akan tersimpan'; }
            else if (!S.lengkap) kt = 'Isi tanggalnya dulu supaya totalnya terhitung.';
            else {
                var g = []; S.tahapIsi.forEach(function (x) { var z = g[g.length - 1]; if (z && z[0] === x) z[1]++; else g.push([x, 1]); });
                kt = g.map(function (x) { return rp(x[0]) + ' × ' + x[1] + ' bulan'; }).join(', ') + ', total ' + S.tahapIsi.length + ' bulan = ' + tebal(rp(S.total)) + '.';
                var luar = S.tahap.filter(function (t) { return t.from > S.b; });
                if (luar.length) { jt = 'kurang'; kt += '<br>Tahap ' + F.tglTeks(luar[0].from) + ' tidak terpakai, karena di luar masa sewa.'; }
            }
        }
        F.setPsn(id('fb-tahap-ringkas'), jt, kt); ringkasLipat('sp-tahap', r);

        // Tingkatan harga paket.
        var tt = '';
        if (S.tier) {
            if (!S.tierSah.length) tt = 'Isi luas dan harganya untuk melihat nilai paket.';
            else if (!S.lengkap) tt = 'Isi tanggalnya dulu supaya totalnya terhitung.';
            else {
                tt = S.tierSah.map(function (t) { return luasTeks(t.luas) + ' × ' + rp(t.tarif); }).join(' + ') + ', dikali ' + S.hari + ' hari = ' + tebal(rp(S.tierTotal) + '.');
                var lt = S.tierSah.reduce(function (n, t) { return n + t.luas; }, 0);
                if (S.luasPaket > 0 && Math.abs(lt - S.luasPaket) >= 0.01) tt += ' Luasnya ' + luasTeks(lt) + ', sedangkan jumlah luas lokasi ' + luasTeks(S.luasPaket) + '. Boleh berbeda, misalnya kalau area sirkulasi ikut dihitung.';
            }
            S.tierBaris.forEach(function (t) {
                var x = (t.luas > 0) !== (t.tarif > 0) ? dicoba || !t.tr.contains(d.activeElement) : dicoba && !S.tierSah.length;
                t.tr.cells[0].classList.toggle('err', x && !t.luas); t.tr.cells[1].classList.toggle('err', x && !t.tarif);
            });
        }
        F.setPsn(id('fb-tier-ringkas'), 'tahu', tt);

        // Pencatatan income.
        var bl = S.income.map(function (x) { return x.bulan; });
        ringkasLipat('sp-income', (S.oto ? 'Otomatis' : 'Dipilih sendiri')
            + (!bl.length ? '' : bl.length > 1 ? ', dibagi ' + bl.length + ' bulan' : ', seluruhnya di ' + bulanTeks(bl[0]))
            + (S.prorata ? ', dihitung per hari' : '') + (centang('recurring_flag') ? ', kontrak berulang' : ''));
        isiHtml(id('fb-income'), !S.income.length ? '<p class="fb-inc-ksg">Terisi setelah tanggal dan harganya lengkap.</p>'
            : '<div class="fb-inc">' + S.income.map(function (x) { return '<div><span>' + bulanTeks(x.bulan) + '</span><b>' + rp(x.nilai) + '</b></div>'; }).join('')
              + (S.income.length > 1 ? '<div class="jml"><span>Jumlah</span><b>' + rp(S.total) + '</b></div>' : '') + '</div>');
        var bisaPro = S.cara === 'monthly' || S.cara === 'monthly_area', sw = F.pembungkus('prorata_kalender');
        if (sw) { var ket = sw.querySelector('.fb-ket'); teksEl(ket, bisaPro ? '' : 'Tidak dipakai, karena harganya sudah dihitung ' + (S.cara === 'fixed' ? 'untuk seluruh sewa' : 'per hari') + '.'); ket.hidden = bisaPro; sw.classList.toggle('mati', !bisaPro); }
    }
    function saklar(k, t) { var f = F.pembungkus(k), e = f && f.querySelector('.fb-ang'); teksEl(e, t); }
    function ringkasLipat(k, t) { teksEl($('[data-ringkas="' + k + '"]'), t); }

    // Harga tiap lokasi: kotaknya di bagian 3, tetapi yang terkirim kolom
    // tersembunyi di baris lokasinya, sama seperti formulir lama.
    var tabelHarga = id('fb-harga-lokasi'), pasangan = new WeakMap();
    function kolom(judul, nama) { return '<td data-j="' + judul + '"><div class="fb-in"><b class="pre">Rp</b><input type="text" inputmode="numeric" data-h="' + nama + '" placeholder="0" aria-label="' + judul + '"' + (B.bisa ? '' : ' disabled') + '></div></td>'; }
    function segarHarga(S) {
        if (!tabelHarga || !S.paket) return;
        var tb = tabelHarga.tBodies[0], urut = [];
        S.item.forEach(function (x) {
            var tr = pasangan.get(x.tr);
            if (!tr) {
                tr = d.createElement('tr'); tr.innerHTML = '<td class="tp"></td>' + kolom('Harga per bulan', 'hHarga') + kolom('DP', 'hDp') + kolom('Deposit', 'hDep');
                tr._asal = x.tr; pasangan.set(x.tr, tr);
            }
            var judul = x.kode || x.nama, bawah = x.kode && x.nama && x.nama !== x.kode ? x.nama : '';
            isiHtml(tr.cells[0], esc(judul) + (bawah ? '<small>' + esc(bawah) + '</small>' : ''));
            $$('input', tr).forEach(function (i) {
                var terkunci = S.pakaiTier && i.dataset.h === 'hHarga', v = terkunci ? ribuan(x.bln) : ribuan(angka(x[i.dataset.h].value));
                if (d.activeElement !== i && i.value !== v) i.value = v;
                i.readOnly = terkunci; i.closest('td').classList.toggle('kunci', terkunci);
                if (i.dataset.h === 'hHarga') i.closest('td').classList.toggle('err', !S.tier && dicoba && !x.harga);
            });
            urut.push(tr);
        });
        if (!urut.length) { isiKosong(tb); teksKaki(null); return; }
        $$('tr', tb).forEach(function (tr) { if (urut.indexOf(tr) < 0) tr.remove(); });
        urut.forEach(function (tr, i) { if (tb.rows[i] !== tr) tb.insertBefore(tr, tb.rows[i] || null); });
        teksKaki(S);
    }
    function isiKosong(tb) {
        if (tb.querySelector('.kosong')) return;
        tb.innerHTML = '<tr class="kosong"><td colspan="4">Pilih lokasinya dulu di bagian 2.' + ubah('2', 'Ke bagian 2') + '</td></tr>';
    }
    function teksKaki(S) {
        isiHtml(tabelHarga.tFoot, !S ? '' : '<tr><td>Jumlah</td><td data-j="Harga per bulan">' + rp(S.jmlBulan) + '</td><td data-j="DP">' + rp(S.dp) + '</td><td data-j="Deposit">' + rp(S.dep) + '</td></tr>');
    }
    if (tabelHarga) tabelHarga.addEventListener('input', function (e) {
        var i = e.target, tr = i.closest('tr'), asal = tr && tr._asal; if (!asal || !i.dataset.h || i.readOnly) return;
        var n = angka(i.value); i.value = ribuan(n);
        asal.querySelector({ hHarga: '.item-harga', hDp: '[name="item_dp[]"]', hDep: '[name="item_deposit[]"]' }[i.dataset.h]).value = ribuan(n);
    });

    // ── Ringkasan dan Periksa ────────────────────────────────────────────
    function pas(S) { return S.lengkap && selesaiDari(S.a, S.bulan) === S.b; }
    function lamaTeks(S) { return pas(S) ? S.bulan + ' bulan, ' + S.hari + ' hari' : S.hari + ' hari' + (S.bulan > 1 ? ', dihitung ' + S.bulan + ' bulan' : ''); }
    function lokasiTeks(S) {
        if (S.paket) return S.item.length ? S.item.length + ' lokasi' + (S.luasPaket > 0 ? ', ' + luasTeks(S.luasPaket) : '') : '';
        return S.unit ? S.unit + (S.unitNama ? ', ' + S.unitNama : '') + (S.luas > 0 ? ', ' + luasTeks(S.luas) : '') + (S.slot ? ', ' + S.slot + ' slot' : '') : '';
    }
    function segarRingkasan(S) {
        var o = '';
        function b(ke, judul, isi, n) { o += '<button type="button" data-ke="' + ke + '"' + (n ? ' class="n"' : '') + '><dt>' + judul + '</dt><dd' + (isi ? '' : ' class="ksg"') + '>' + (isi || 'Belum diisi') + '</dd></button>'; }
        b('client_id', 'Penyewa', esc(S.clientNama)); b('pic_name', 'PIC', esc(S.pic));
        b(S.paket ? 'spk-lok' : 'master_code', 'Lokasi', esc(lokasiTeks(S)));
        b('start_date', 'Tanggal', S.lengkap ? F.rentang(S.a, S.b, true) + '<br>' + lamaTeks(S) : S.a ? 'Mulai ' + F.tglTeks(S.a, true) : '');
        var ke = S.paket ? 'spk-harga' : 'unit_rate';
        if (S.potongan) { b(ke, 'Harga sebelum diskon', rp(S.potongan.awal), 1); b('tarif_diskon', 'Diskon ' + String(S.potongan.persen).replace('.', ',') + '%', '-' + rp(S.potongan.rp), 1); }
        b(ke, 'Sewa' + (S.lengkap ? ' ' + (pas(S) || S.bulan > 1 ? S.bulan + ' bulan' : S.hari + ' hari') : ''), S.total > 0 ? rp(S.total) : '', 1);
        // Selama harga sewanya belum ada, listrik bawaan tidak dijumlahkan di sini.
        // Kalau tidak, formulir yang masih kosong sudah menyebut total sendiri.
        var ada = S.total > 0;
        if (ada && S.listrik > 0) b('electricity_flag', 'Listrik' + (S.listrikKetik ? '' : ' ' + S.satuan + ' ×'), rp(S.listrik), 1);
        if (ada && S.ppnSewa + S.ppnListrik > 0) b('ppn_flag', 'PPN ' + S.persen + '%', rp(S.ppnSewa + S.ppnListrik), 1);
        if (ada && S.scTotal > 0) b('sc_flag', 'Service charge ' + S.bulan + ' bulan', rp(S.scTotal), 1);
        if (ada && S.dep > 0 && !S.lunas) b(S.paket ? 'spk-harga' : 'deposit_amount', 'Deposit', rp(S.dep), 1);
        isiHtml(id('fb-ring-isi'), o);
        teksEl(id('fb-grand'), rp(ada ? S.grand : 0)); teksEl(id('fb-grand2'), rp(ada ? S.grand : 0));
        var c = [];
        if (ada && S.scTotal > 0 && S.ppn) c.push('Service charge sudah termasuk PPN.');
        if (S.dp > 0) c.push(utuh('DP ' + rp(S.dp)) + ' adalah bagian dari total, bukan tambahan.');
        if (S.dep > 0 && S.lunas) c.push(utuh('Deposit ' + rp(S.dep)) + ' sudah dibayar, jadi di luar total.');
        if (!S.ppn) c.push('Harga bersih, tanpa baris PPN di surat.');
        var ct = id('fb-ring-catatan'); teksEl(ct, c.join(' ')); ct.hidden = !c.length;
    }
    function segarPeriksa(S, H) {
        var sudah = {};
        function kartu(n, judul, ke, baris) {
            var o = '<section class="fb-pr"><header><h3>' + judul + '</h3>' + (B.bisa ? '<button type="button" class="fb-tx" data-ke="' + ke + '" aria-label="Ubah ' + judul + '">Ubah</button>' : '') + '</header><dl>';
            baris.forEach(function (x) {
                if (!x) return;
                var kali = x[2] && riwayat[x[2]] >= 5 && !sudah[x[2]] ? riwayat[x[2]] : 0; if (kali) sudah[x[2]] = 1;
                o += '<div><dt>' + x[0] + '</dt><dd' + (x[1] ? '' : ' class="ksg"') + '>' + (x[1] || 'Belum diisi') + (kali && B.bisa && x[2] !== utama ? '<small>Pernah ' + kali + ' kali jadi alasan hapus, tolak, atau revisi</small>' : '') + '</dd></div>';
            });
            o += '</dl>';
            if (B.bisa) {
                H.merah.filter(function (x) { return x.n === n; }).forEach(function (x) { o += F.psn('salah', x.pesan + ubah(x.ke, 'Betulkan')); });
                if (n === 3 && utama === 'harga' && S.total > 0) o += F.psn('kurang', tebal('Harga paling sering salah.') + ' Sudah ' + riwayat.harga + ' kali jadi alasan hapus, tolak, atau revisi. Pastikan ' + (S.paket ? 'harga tiap lokasi itu harga per bulan' : S.harga ? rp(S.harga) + ' itu harga ' + SATUAN[S.cara] : 'nilainya benar') + (S.cara === 'fixed' && !S.paket ? '.' : ', bukan total.'));
                H.kuning.filter(function (x) { return x.n === n; }).forEach(function (x) { o += F.psn('kurang', x.pesan + (x.ke ? ubah(x.ke, 'Lihat') : '')); });
            }
            return o + '</section>';
        }
        // Alasan terbanyak ditulis sebagai kotak kuning, sisanya kecil di barisnya.
        var utama = riwayat.harga >= 5 && Object.keys(riwayat).every(function (k) { return riwayat[k] <= riwayat.harga; }) ? 'harga' : '';
        var isi = kartu(1, 'Penyewa', 'client_id', [['Client', esc(S.clientNama), 'client'], ['Contact person', esc(S.kontak)], ['PIC Sales', esc(S.pic)], ['Template surat', esc(S.tpl)],
            nilai('referrer_name') ? ['Referral karyawan', esc(nilai('referrer_name'))] : null]);
        var tgl = S.lengkap ? F.rentang(S.a, S.b, true) + ' (' + lamaTeks(S) + ')' : S.balik ? F.rentang(S.a, S.b, true) : S.a ? 'Mulai ' + F.tglTeks(S.a, true) : '';
        isi += S.paket
            ? kartu(2, 'Lokasi dan tanggal', 'spk-lok', [['Paket', lokasiTeks(S), 'unit']].concat(S.item.map(function (x) { return [esc(x.kode || x.nama), (x.kode && x.nama ? esc(x.nama) + ', ' : '') + (x.luas > 0 ? luasTeks(x.luas) : 'luas kosong')]; }), [['Tanggal', tgl, 'periode']]))
            : kartu(2, 'Lokasi dan tanggal', 'master_code', [['Lokasi', esc(lokasiTeks(S)), 'unit'], ['Ukuran di surat', S.ukuran ? esc(S.ukuran) : S.luas ? 'Tidak diisi, tercetak ' + luasTeks(S.luas) : 'Tidak diisi'],
                nilai('keterangan') ? ['Keterangan untuk tim', esc(nilai('keterangan'))] : null, ['Tanggal', tgl, 'periode']]);
        var bl = S.income, th = {}; bl.forEach(function (x) { th[x.bulan.slice(0, 4)] = 1; });
        var inc = !bl.length ? '' : bl.length === 1 ? 'Seluruhnya di ' + bulanTeks(bl[0].bulan)
            : bl.length > 4 ? 'Dibagi ' + bl.length + ' bulan, ' + bulanTeks(bl[0].bulan) + ' s/d ' + bulanTeks(bl[bl.length - 1].bulan)
            : 'Dibagi ke ' + (Object.keys(th).length > 1 ? F.daftar(bl.map(function (x) { return bulanTeks(x.bulan); })) : F.daftar(bl.map(function (x) { return F.BLN[+x.bulan.slice(5) - 1]; })) + ' ' + Object.keys(th)[0]);
        var harga = S.paket
            ? S.item.map(function (x) { return [esc(x.kode || x.nama), x.bln ? rp(x.bln) + ' per bulan' : '', '']; }).concat([S.pakaiTier ? ['Tingkatan harga', S.tierSah.length + ' tingkatan, nilai paket ' + rp(S.tierTotal)] : null, ['Jumlah harga', S.jmlBulan ? rp(S.jmlBulan) + (S.bulan > 1 ? ' per bulan, ' + S.bulan + ' bulan jadi ' + rp(S.total) : '') : '', 'harga']])
            : [['Cara hitung harga', esc(pilihan('pricing_type')), 'satuan'], [S.cara === 'fixed' ? 'Harga seluruh sewa' : 'Sewa ' + SATUAN[S.cara], S.harga ? rp(S.harga) + (S.diskonSah ? ', menjadi ' + rp(S.hargaDiskon) : '') : 'Tidak diisi'],
               S.dariTahap ? ['Harga bertahap', S.tahap.length + ' tahap'] : null,
               ['Total sewa' + (S.lengkap ? ' ' + (pas(S) || S.bulan > 1 ? S.bulan + ' bulan' : S.hari + ' hari') : ''), S.total > 0 ? rp(S.total) + (S.dariTahap ? ', harga bertahap' : S.nego > 0 ? ', hasil nego' : ', tanpa nego') : '', 'harga'],
               ['Harga per bulan di surat', S.perBulan ? rp(S.perBulan) : 'Tidak tercetak']];
        harga.push(S.adaListrik ? ['Listrik', !S.listrikOn ? 'Tidak dikenakan' : S.listrikKetik ? rp(S.listrikKetik) + ', diketik sendiri' : S.listrik ? rp(S.listrikBln) + ' per bulan, ' + S.satuan + ' ×, jadi ' + rp(S.listrik) : '', 'listrik'] : null,
            ['PPN ' + S.persen + '%', S.ppn ? 'Dikenakan, ' + rp(S.ppnSewa + S.ppnListrik) : 'Tidak dikenakan', 'ppn'],
            ['Service charge', !S.scOn ? 'Tidak dikenakan' : S.sc ? rp(S.sc) + ' per bulan, ' + S.bulan + ' bulan jadi ' + rp(S.scTotal) + (S.ppn ? ' termasuk PPN' : '') : '', 'sc'],
            S.paket || S.dpAda ? ['DP', S.dp ? rp(S.dp) : 'Tidak ada', ''] : ['DP', 'Tidak ada, mengikuti template'],
            ['Deposit', S.dep ? rp(S.dep) + (S.lunas ? ', sudah dibayar' : ', belum dibayar') : 'Tidak ada', 'deposit'],
            ['Income', inc + (S.prorata ? ', dihitung per hari' : ''), 'income'], centang('recurring_flag') ? ['Kontrak berulang', 'Ya'] : null, ['Total dibayar client', S.total > 0 ? rp(S.grand) : '']);
        isi += kartu(3, 'Harga', S.paket ? 'spk-harga' : 'unit_rate', harga);
        // Digambar ulang seluruhnya, jadi tombol yang sedang ditekan tidak boleh ikut hilang.
        isiHtml(id('fb-periksa'), isi);
    }

    // ── Nomor 1 sampai 4 ─────────────────────────────────────────────────
    function segarNav(S, H) {
        if (!B.bisa) { [1, 2, 3, 4].forEach(function (n) { F.statusBagian(n, '', '', 'Terkunci'); }); return; }
        var aktif = F.aktif();
        [1, 2, 3].forEach(function (n) {
            var m = H.merah.filter(function (x) { return x.n === n; }), nol = n === 3 && S.total <= 0 && !m.length;
            // "Belum diisi" belum tentu salah: baru merah kalau bagiannya sudah
            // pernah dilewati, atau setelah mencoba menyimpan.
            var keliru = m.filter(function (x) { return !/belum (diisi|dipilih)\.?$|masih kosong|paling sedikit/.test(x.pesan); });
            var jenis = !m.length ? (nol ? '' : 'ok') : (keliru.length || dicoba || (F.dibuka(n) && n < aktif)) ? 'krg' : '';
            var teks = !m.length ? (nol ? (S.lengkap ? 'Nilainya masih nol' : 'Belum diisi') : 'Lengkap') : keliru.length ? m.length + ' perlu dibereskan' : m.length + ' belum diisi';
            F.statusBagian(n, jenis, teks, n === aktif ? 'Sedang diisi' : teks);
        });
        F.statusBagian(4, centang('fb-sudah') && !H.merah.length ? 'ok' : '', 'Dibaca sekali lagi sebelum disimpan',
            aktif === 4 ? 'Sedang diperiksa' : H.merah.length ? (F.dibuka(4) ? H.merah.length + ' belum beres' : 'Belum dibuka') : centang('fb-sudah') ? 'Sudah diperiksa' : F.dibuka(4) ? 'Belum dicentang' : 'Belum dibuka');
        var bl = $('[data-bilah]'); if (bl) teksEl(bl, aktif === 4 ? 'Simpan' : 'Periksa');
    }

    F.cariDulu(function (k) {
        if (!S) return null;
        var x = null;
        if (k === 'spk-lok') { x = S.semua.filter(function (y) { return !y.kode; })[0]; return x ? x.tr.querySelector('.item-cari').closest('td') : null; }
        if (k === 'spk-harga') { x = S.item.filter(function (y) { return !y.harga; })[0]; x = x && !S.tier && pasangan.get(x.tr); return x ? x.cells[1] : null; }
        if (k === 'pakai_tier') { x = S.tierBaris.filter(function (y) { return !y.luas || !y.tarif; })[0]; return x ? x.tr.cells[x.luas ? 1 : 0] : null; }
        return null;
    });

    // ── Satu putaran ─────────────────────────────────────────────────────
    var S = null, H = { merah: [], kuning: [] }, terjadwal = 0, sidik = '', rusak = false;
    function segar() {
        terjadwal = 0;
        try {
            S = baca(); periksaLokasi(S); H = periksa(S);
            segarHarga(S); segarTeks(S, H); segarTanda(S, H); segarRingkasan(S); segarPeriksa(S, H); F.segarSaklar(); segarNav(S, H); segarBelum();
            // Yang dicentang adalah data yang dibaca saat itu. Datanya berganti,
            // centangnya dilepas supaya tidak mengesahkan angka yang belum dilihat.
            var kini = [S.client, S.kode.join('|'), S.a, S.b, S.total, S.grand].join('~');
            if (sidik && sidik !== kini && centang('fb-sudah')) { id('fb-sudah').checked = false; segarNav(S, H); }
            sidik = kini;
            if (rusak) { rusak = false; if (B.bisa) form.dataset.konfOk = '1'; }
        } catch (e) {
            // Pemeriksaannya gagal: isian tetap bisa dikirim, dan jendela
            // konfirmasi yang lama mengambil alih.
            rusak = true; delete form.dataset.konfOk; form.noValidate = false;
            if (w.console) console.error('form-baru-sp', e);
        }
    }
    function jadwal() { if (!terjadwal) terjadwal = w.requestAnimationFrame(segar); }
    form.addEventListener('input', jadwal); form.addEventListener('change', jadwal);
    form.addEventListener('focusout', function () { setTimeout(jadwal, 0); });
    F.saatPindah(jadwal);
    form.addEventListener('click', function (e) {
        var o = e.target.closest('[data-otomatis]'); if (!o) return;
        F.kotor(true);
        if (o.dataset.otomatis === 'listrik') {
            var t = id('listrik_total'); t.value = ''; t.dataset.manual = '';
            t.dispatchEvent(new Event('blur'));
            id('listrik_on').dispatchEvent(new Event('change', { bubbles: true }));
        } else { var f = id(o.dataset.otomatis === 'dp_amount' ? 'dp_fmt' : 'dep_fmt'); f.dataset.touched = ''; f.value = ''; }
        hitungUlang();
    });

    // ── Menyimpan ────────────────────────────────────────────────────────
    var belum = id('fb-belum'), mintaCentang = false, menunggu = false;
    function segarBelum() {
        if (!belum) return;
        var t = '';
        if (dicoba && H.merah.length) {
            var nama = H.merah.map(function (x) { return x.nama; }).filter(function (x, i, a) { return a.indexOf(x) === i; });
            t = tebal('Belum bisa disimpan: ' + esc(F.daftar(nama)) + '.') + ' Tekan di sini untuk melompat ke isiannya.'; belum.dataset.ke = H.merah[0].ke;
        } else if (mintaCentang && !centang('fb-sudah')) { t = tebal('Centang dulu kotak di atas') + ' kalau datanya sudah benar.'; belum.dataset.ke = 'fb-ck-periksa'; }
        F.setPsn(belum, 'salah', t);
        var ck = id('fb-ck-periksa'); if (ck) ck.classList.toggle('err', mintaCentang && !centang('fb-sudah') && !H.merah.length);
    }
    function tahan(e) { e.preventDefault(); e.stopPropagation(); }
    function tampak(e) { var k = e.getBoundingClientRect(); return k.top > 120 && k.bottom < w.innerHeight - 80; }
    function keMerah() { if (H.merah[0]) F.lompat(H.merah[0].ke); }
    form.addEventListener('click', function (e) {
        var t = e.target.closest('button[type=submit]'); if (!t || rusak) return;
        if (terjadwal) { w.cancelAnimationFrame(terjadwal); }
        segar(); if (rusak) return;
        if (t.hasAttribute('data-contoh')) {
            // Contoh surat cukup dengan client dan lokasi, sama seperti dulu.
            var kurang = H.merah.filter(function (x) { return x.ke === 'client_id' || (!S.paket && x.ke === 'master_code'); })[0];
            if (kurang) { tahan(e); F.galat(kurang.ke, kurang.pesan); F.lompat(kurang.ke); }
            return;
        }
        dicoba = true;
        if (H.merah.length) { tahan(e); segar(); keMerah(); return; }
        if (!centang('fb-sudah')) { tahan(e); mintaCentang = true; segar(); if (tampak(id('fb-ck-periksa'))) id('fb-sudah').focus({ preventScroll: true }); else F.lompat('fb-ck-periksa'); return; }
        if (cek.keadaan === 'tunggu') {
            // Pemeriksaan bentrok belum selesai: ditunggu, lalu disimpan sendiri
            // kalau ternyata bersih.
            tahan(e); if (menunggu) return; menunggu = true;
            var teks = t.textContent; t.disabled = true; t.textContent = 'Memeriksa lokasi…';
            var jam = setInterval(function () {
                if (cek.keadaan === 'tunggu') return;
                clearInterval(jam); menunggu = false; t.disabled = false; t.textContent = teks;
                segar();
                if (pesanCek(S)[0] === 'baik') { if (!H.merah.length && centang('fb-sudah')) form.requestSubmit(t); return; }
                id('fb-sudah').checked = false; mintaCentang = true; segar(); F.keBagian(4);
            }, 60);
        }
    }, true);
    // Setelah contoh surat dibuka di tab lain, formulir ini tetap dipakai:
    // pengunci dobel-klik dilepas dan tulisan tombolnya dikembalikan.
    form.addEventListener('submit', function (e) {
        var t = e.submitter; if (!t || !t.hasAttribute('data-contoh')) return;
        var semua = $$('button[type=submit]', form).map(function (b) { return [b, b.innerHTML]; });
        setTimeout(function () { delete form.dataset.submitted; semua.forEach(function (x) { x[0].disabled = false; if (x[0].innerHTML !== x[1]) x[0].innerHTML = x[1]; }); }, 10);
    });
    var bilah = $('[data-bilah]');
    if (bilah) bilah.addEventListener('click', function () {
        if (F.aktif() !== 4) { F.keBagian(4); return; }
        var s = $('[data-simpan]'); if (s) s.click();
    });

    // ── Mulai ────────────────────────────────────────────────────────────
    segarKontak(); bacaLama(); hitungUlang();
    if (terjadwal) w.cancelAnimationFrame(terjadwal);
    segar();
    if (!rusak && B.bisa) { form.noValidate = true; form.dataset.konfOk = '1'; }
    if (B.kotor) F.kotor(true);
    // Lipatan yang ada isinya dibuka, supaya tidak ada yang terlewat dibaca.
    if (S && S.tahap.length) F.lipat('sp-tahap', true);
    if (S && (!S.oto || S.prorata || centang('recurring_flag'))) F.lipat('sp-income', true);
    w.FB_SP.keadaan = function () { return { S: S, H: H, cek: cek, riwayat: riwayat, rusak: rusak }; };
})(window, document);
