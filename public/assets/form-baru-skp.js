/**
 * SKP, SKS Gudang, dan Form Utilities, tampilan baru: isian otomatis,
 * Ringkasan, dan Periksa.
 *
 * Isian otomatis, listrik, dan biaya layanan tetap dikerjakan skrip bersama
 * (_skp_form_skrip() dan skp_standalone_skrip()). Di sini hasilnya ditampilkan
 * dan diperiksa. Rumus yang menyalin PHP, pasangannya harus ikut diubah:
 *   _skp_amounts, _skp_bulan, skp_listrik_satuan     (skp.php)
 *   skp_periode_akui, skp_sebar                      (skp_modules.php)
 *   AllocationService::totalCalculated
 *   skp_tahap_hitung, skp_tahap_catat, skp_tahap_akui   (skp_tahap.php)
 */
(function (w, d) {
    'use strict';
    var F = w.FB, B = w.FB_SKP;
    if (!F || !B) return;
    var form = F.form, $ = F.$, $$ = F.$$, id = F.id, esc = F.esc, rp = F.rp, angka = F.angka, ribuan = F.ribuan;
    var tebal = F.tebal, ubah = F.ubah, luasTeks = F.luasTeks, bulanTeks = F.bulanTeks, bulat = F.bulat;
    var SKP = B.doc === 'skp', SKS = B.doc === 'sks', FU = B.doc === 'fu';
    var ISI = B.mandiri && B.bisa;          // client, unit, dan tanggalnya diisi di sini
    var TGL = ISI ? ['s-mulai', 's-selesai'] : B.ubahPeriode ? ['p_start_date', 'p_end_date'] : null;
    var SATUAN = {
        daily_area: 'per m² per hari', monthly_area: 'per m² per bulan', daily_slot: 'per slot per hari',
        daily_point: 'per titik per hari', monthly: 'per bulan', fixed: 'untuk seluruh sewa'
    };

    function nilai(x) { var e = id(x); return e ? String(e.value || '').trim() : ''; }
    function centang(x) { var e = id(x); return !!(e && e.checked); }
    function isiHtml(el, html) { if (el && el._isi !== html) { el.innerHTML = html; el._isi = html; } }
    function teksEl(el, t) { if (el && el.textContent !== t) el.textContent = t; }
    function saklar(k, t) { var f = F.pembungkus(k); teksEl(f && f.querySelector('.fb-ang'), t); }
    function ringkasLipat(k, t) { teksEl($('[data-ringkas="' + k + '"]'), t); }
    function tombol(k, t) { return ' <button type="button" class="fb-tx" data-otomatis="' + k + '">' + t + '</button>'; }

    // ── Pilihan berdampingan, dan angka rupiah di SKP ────────────────────
    form.addEventListener('click', function (e) {
        var b = e.target.closest('.fb-pil>button'); if (!b || b.disabled) return;
        var kotak = id(b.parentNode.dataset.kotak); if (!kotak || kotak.value === b.dataset.nilai) return;
        kotak.value = b.dataset.nilai;
        kotak.dispatchEvent(new Event('change', { bubbles: true }));
        F.kotor(true);
    });
    form.addEventListener('keydown', function (e) {
        var b = e.target.closest('.fb-pil>button'); if (!b || !/^Arrow(Left|Right|Up|Down)$/.test(e.key)) return;
        e.preventDefault();
        var s = $$('button', b.parentNode), n = s[(s.indexOf(b) + (/Right|Down/.test(e.key) ? 1 : s.length - 1)) % s.length];
        n.focus(); n.click();
    });
    function segarPil() {
        $$('.fb-pil[data-kotak]', form).forEach(function (p) {
            var v = nilai(p.dataset.kotak);
            $$('button', p).forEach(function (b) {
                var on = b.dataset.nilai === v; b.setAttribute('aria-checked', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1;
            });
        });
    }
    // Dokumen Gudang dan Media memakai perapi angka dari skrip bersama.
    if (SKP) form.addEventListener('input', function (e) {
        if (e.target.classList.contains('rp-input')) e.target.value = ribuan(angka(e.target.value));
    }, true);

    // ── Yang terisi sendiri dari client dan kontaknya ────────────────────
    // Skrip bersama hanya mengisi kotak yang kosong. Tanpa ini, mengganti
    // client meninggalkan KTP dan NPWP client yang sebelumnya.
    var DARI_CLIENT = ['ktp_pj', 'npwp_no', 'siup_no', 'produk', 'cp_name', 'phone_pj'];
    DARI_CLIENT.forEach(function (k) { var e = id(k); if (e && e.value && e.value === (B.oto[k] || '')) e.dataset.oto = e.value; });
    function oto(k) { var e = id(k); return !!(e && e.value && (e.value === e.dataset.oto || e.value === e.dataset.auto)); }
    d.addEventListener('mousedown', function (e) {
        var x = e.target.closest && e.target.closest('.fb-sr>div'); if (!x) return;
        var drop = x.parentNode.id, ganti = drop === 's-client-drop' ? DARI_CLIENT : drop === 's-kontak-drop' ? ['cp_name', 'phone_pj'] : [];
        ganti.forEach(function (k) { var i = id(k); if (i && oto(k)) i.value = ''; });
        setTimeout(function () {      // sesudah skrip bersama mengisinya
            ganti.forEach(function (k) { var i = id(k); if (i && i.value && i.dataset.oto !== i.value && !i.dataset.ketik) i.dataset.oto = i.value; });
            jadwal();
        }, 0);
    }, true);
    form.addEventListener('input', function (e) {
        if (e.isTrusted && DARI_CLIENT.indexOf(e.target.id) >= 0) e.target.dataset.ketik = e.target.value ? '1' : '';
    });

    var cermin = $$('[data-cermin]', form);
    function segarCermin(S) {
        if (!ISI) return;
        cermin.forEach(function (b) {
            var k = b.dataset.cermin, ada = /^idn-|usaha$/.test(k) ? S.client : S.unit, v = ada ? nilai(k) : '';
            teksEl(b, !v || v === '-' ? '-' : k === 'spec-luas' ? v.replace(/,00$/, '') + ' m²' : v);
        });
    }

    // ── Lama sewa ────────────────────────────────────────────────────────
    var tombolLama = $$('#fb-lama button[data-bln]'), lama = null, sedangIsi = false;
    function tandaiLama(n) {
        lama = n;
        tombolLama.forEach(function (b) { b.setAttribute('aria-pressed', n !== null && +b.dataset.bln === n ? 'true' : 'false'); });
    }
    function bacaLama() {
        var a = nilai('s-mulai'), b = nilai('s-selesai');
        if (!a || !b) { if (b) tandaiLama(0); return; }
        tandaiLama(tombolLama.map(function (x) { return +x.dataset.bln; }).filter(function (n) { return n > 0 && F.selesaiDari(a, n) === b; })[0] || 0);
    }
    function isiSelesai() {
        var a = nilai('s-mulai'); if (!lama || !a) return;
        sedangIsi = true; F.setTgl(id('s-selesai'), F.selesaiDari(a, lama)); sedangIsi = false;
    }
    if (id('fb-lama')) {
        id('fb-lama').addEventListener('click', function (e) {
            var b = e.target.closest('button[data-bln]'); if (!b || b.disabled) return;
            tandaiLama(+b.dataset.bln); F.kotor(true); isiSelesai();
            if (lama === 0) F.lompat(nilai('s-mulai') ? 'selesai' : 'mulai');
            jadwal();
        });
        id('s-mulai').addEventListener('change', function () { if (!sedangIsi) { if (lama) isiSelesai(); else if (nilai('s-selesai')) bacaLama(); } });
        id('s-selesai').addEventListener('change', function () { if (!sedangIsi) bacaLama(); });
    }

    // ── Foto dokumen ─────────────────────────────────────────────────────
    var JENIS = { ktp: 'Scan KTP', npwp: 'Scan NPWP', siup: 'Scan SIUP', pengajuan: 'Surat pengajuan' };
    function ukuranTeks(n) { return (Math.round(n / 1048576 * 10) / 10 || 0.1).toLocaleString('id-ID') + ' MB'; }
    Object.keys(JENIS).forEach(function (j) {
        var i = id('att_' + j), f = F.pembungkus('att_' + j); if (!i || !f) return;
        var kotak = f.querySelector('.fb-bk'), awal = kotak.querySelector('span').innerHTML, sudah = kotak.classList.contains('ada');
        var ulang = f.querySelector('[name="reuse_' + j + '"]');
        i.addEventListener('change', function () {
            var x = i.files && i.files[0];
            kotak.classList.toggle('ada', !!x || sudah);
            kotak.querySelector('span').innerHTML = x ? '<b>' + esc(x.name) + '</b><small>' + ukuranTeks(x.size) + ', terunggah saat disimpan</small>' : awal;
            teksEl(kotak.querySelector('u'), x || sudah ? 'Ganti' : 'Pilih');
            if (ulang && x) ulang.checked = false;
        });
        if (ulang) ulang.addEventListener('change', function () {
            if (!ulang.checked || !i.value) return;
            i.value = ''; i.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });
    function bacaBerkas() {
        var o = { semua: 0 };
        Object.keys(JENIS).forEach(function (j) {
            var f = F.pembungkus('att_' + j), i = id('att_' + j), u = f && f.querySelector('[name="reuse_' + j + '"]'), x = i && i.files && i.files[0];
            o[j] = { baru: x || null, ada: !!(x || (u && u.checked) || (f && f.dataset.ada)) };
            if (x) o.semua += x.size;
        });
        return o;
    }

    // ── Hitungan ─────────────────────────────────────────────────────────
    /** Jumlah siklus sewa bulanan. Ekor yang tidak penuh dihitung per hari, kecuali jumlah bulannya ditentukan. */
    function siklusBulan(a, b, batas) {
        var kini = F.tgl(a), akhir = F.tgl(b), n = 0, i = 0;
        while (kini && akhir && kini <= akhir && i++ < (batas || 120)) {
            var lanjut = new Date(kini.getFullYear(), kini.getMonth() + 1, kini.getDate());
            var penuh = Math.round((lanjut - kini) / 864e5), pakai = Math.min(penuh, Math.round((akhir - kini) / 864e5) + 1);
            n += batas ? 1 : pakai / penuh;
            kini = new Date(kini.getFullYear(), kini.getMonth(), kini.getDate() + pakai);
        }
        return n;
    }
    function hitungSewa(S, tarif) {
        if (!S.lengkap || !(tarif > 0)) return 0;
        var luas = Math.max(1, B.luasHitung), jml = function (n, x) { return n + x; };
        if (S.cara === 'fixed') return Math.round(tarif);
        if (S.cara === 'monthly' || S.cara === 'monthly_area') {
            var per = tarif * (S.cara === 'monthly_area' ? luas : B.jumlah);
            if (B.prorata) return F.bulanKalender(S.a, S.b, per).map(function (x) { return x.nilai; }).reduce(jml, 0);
            // Exhibition: sisa harinya dibagi 30 (clara_nilai_sewa).
            if (B.modul === 'cl' && !S.bulanKontrak) { var l = F.lamaBulan(S.a, S.b); return bulat(per * (l[0] + Math.min(l[1], 30) / 30)); }
            return bulat(per * siklusBulan(S.a, S.b, S.bulanKontrak));
        }
        var kali = S.cara === 'daily_slot' ? B.jumlah * B.slot : S.cara === 'daily_area' ? luas : B.jumlah;
        return F.bulanKalender(S.a, S.b, 0).map(function (x) { return bulat(x.hari * tarif * kali); }).reduce(jml, 0);
    }
    function lamaTeks(S) { return F.pasBulan(S.a, S.b) ? F.lamaTeks(S.a, S.b) : S.hari + ' hari'; }
    function lamaPendek(S) {
        if (!S.lengkap) return '';
        var l = F.lamaBulan(S.a, S.b);
        return l[0] ? l[0] + ' bulan' + (l[1] ? ' ' + l[1] + ' hari' : '') : S.hari + ' hari';
    }

    /** Pembagian income dokumen Gudang dan Media, sama dengan skp_periode_akui(). */
    function income(S) {
        if (!S.lengkap || S.sewa <= 0) return [];
        if (S.bertahap) return F.perBulan(F.siklus(S.a, S.b, S.diAkhir).slice(S.catat.dari).map(function (x, i) { return { bulan: x.bulan, nilai: S.catat.isi[i] || 0 }; }));
        if (S.akui && S.akui.pakai) return S.akui.baris;
        if (!S.sebar) return [{ bulan: (S.diAkhir ? S.b : S.a).slice(0, 7), nilai: S.sewa }];
        var gd = B.modul === 'gudang', baris = gd && !S.prorata ? F.siklus(S.a, S.b, S.diAkhir) : F.bulanKalender(S.a, S.b, 0);
        if (gd && !S.prorata) return F.perBulan(F.isiSiklus(baris, 'monthly', S.tarif, 0, S.sewa, S.a, S.b));
        // Per bulan kalender: menurut jumlah harinya, atau satu bulan utuh bila penuh.
        var berat = gd ? F.bulanKalender(S.a, S.b, 1e6).map(function (x) { return x.nilai; }) : baris.map(function (x) { return x.hari; });
        var semua = berat.reduce(function (n, x) { return n + x; }, 0), jalan = 0;
        baris.forEach(function (x, i) { x.nilai = i === baris.length - 1 ? S.sewa - jalan : bulat(S.sewa * berat[i] / semua); jalan += x.nilai; });
        return baris;
    }

    // ── Harga bertahap gudang ────────────────────────────────────────────
    var swTahap = id('s-tahap'), tabelTahap = id('tahap-tabel'), publish = id('tahap_publish'), persenDep = id('tahap_deposit_persen'), catatMulai = id('tahap_catat_mulai');
    function persen(v) { return Math.round(Math.min(100, Math.max(0, parseFloat(String(v || '').replace(/[^0-9,.]/g, '').replace(',', '.')) || 0)) * 100) / 100; }
    function barisTahap() { return $$('tbody tr', tabelTahap); }
    function th(tr, k) { return tr.querySelector('.th-' + k); }
    /** "Tahun 1-2", "Tahun 3", atau "Bulan 13-18" kalau batasnya tidak genap setahun. */
    function labelTahap(dari, sampai) {
        if ((dari - 1) % 12 === 0 && sampai % 12 === 0) { var x = (dari - 1) / 12 + 1, y = sampai / 12; return 'Tahun ' + (x === y ? x : x + '-' + y); }
        return 'Bulan ' + (dari === sampai ? dari : dari + '-' + sampai);
    }
    function lamaTahap(n) { return n > 0 && n % 12 === 0 ? n / 12 + ' tahun' : n + ' bulan'; }
    /** Tanggal selesai yang membuat sewa n bulan genap. Yang pertama dipakai sebagai saran. */
    function selesaiGenap(a, n) {
        var t = F.tgl(a), akhir = new Date(t.getFullYear(), t.getMonth() + n + 1, 0), o = [F.selesaiDari(a, n)];
        if (t.getDate() > akhir.getDate()) o.push(F.iso(new Date(akhir.getFullYear(), akhir.getMonth(), akhir.getDate() - 1)));
        return o;
    }
    /** Pilihan masa mengikuti lama sewa dan tahap sebelumnya. Tahap terakhir selalu sampai sewanya selesai. */
    function susunMasa(s, dari, batas, terakhir, semua) {
        var html = '', pilih = 0, mau = +s.dataset.mau || 0, i;
        function o(x) { return '<option value="' + x + '">' + labelTahap(dari, x) + '</option>'; }
        if (!semua) html = '<option value="0">Isi tanggalnya dulu</option>';
        else if (terakhir) { pilih = semua; html = dari <= semua ? o(semua) : '<option value="' + semua + '">Tidak ada sisa bulan</option>'; }
        else if (batas < dari) html = '<option value="0">Tidak ada sisa bulan</option>';
        else {
            var th = '', bl = '', genap = (dari - 1) % 12 === 0;
            for (i = dari; i <= batas; i++) { if (genap && i % 12 === 0) th += o(i); else bl += o(i); }
            html = th && bl ? th + '<optgroup label="Berhenti di tengah tahun">' + bl + '</optgroup>' : th || bl;
            pilih = mau >= dari && mau <= batas ? mau : genap && dari + 11 <= batas ? dari + 11 : Math.min(batas, dari + 5);
        }
        isiHtml(s, html); s.value = String(pilih);
        if (B.bisa) s.disabled = terakhir || pilih === 0;
        s.closest('.fb-in').classList.toggle('diam', terakhir);
        return pilih;
    }
    /** Hitungan lengkap harga bertahap, sama dengan skp_tahap_hitung(). */
    function hitungTahap(S) {
        var g = S.rincian.filter(function (x) { return x.luas > 0 || x.lokasi; }), sik = S.lengkap ? F.siklus(S.a, S.b, false) : [];
        var o = { gudang: g, banyak: g.length > 1, siklus: sik, bulan: sik.length, baris: [], total: 0, galat: [] }, dari = 1, tr = barisTahap();
        if (o.bulan && selesaiGenap(S.a, o.bulan).indexOf(S.b) < 0) o.galat.push(['selesai', 'Harga bertahap butuh masa sewa yang genap per bulan, misalnya selesai ' + F.tglTeks(selesaiGenap(S.a, o.bulan)[0]) + '.']);
        tr.forEach(function (t, i) {
            var akhir = i === tr.length - 1, b = { tr: t, dari: dari, sampai: susunMasa(th(t, 'sampai'), dari, o.bulan - (tr.length - 1 - i), akhir, o.bulan) };
            b.dasar = o.banyak ? 'diskon' : th(t, 'dasar').value;
            var d = persen(th(t, 'diskon').value), m = angka(th(t, 'm2').value), h = angka(th(t, 'bulan').value);
            b.rinci = g.map(function (x) {
                if (b.dasar === 'bulan') return { diskon: null, m2: 0, bulan: h };
                if (b.dasar === 'm2') return { diskon: x.m2 > 0 && m < x.m2 ? Math.round((1 - m / x.m2) * 1e4) / 100 : 0, m2: m, bulan: bulat(x.luas * m) };
                var y = bulat(x.m2 * (100 - d) / 100); return { diskon: d, m2: y, bulan: bulat(x.luas * y) };
            });
            b.sebulan = b.rinci.reduce(function (n, x) { return n + x.bulan; }, 0);
            b.jumlah = Math.max(0, b.sampai - dari + 1); b.label = b.jumlah ? labelTahap(dari, b.sampai) : 'Tahap ' + (i + 1);
            if (b.jumlah) { b.mulai = sik[dari - 1].mulai; b.selesai = akhir ? S.b : F.iso(new Date(+F.tgl(sik[b.sampai].mulai) - 432e5)); }
            else if (o.bulan) o.galat.push(['skp-tahap', 'Tahapnya lebih banyak daripada bulan sewanya. Hapus salah satu.']);
            if (o.bulan && b.jumlah && (!g.length || b.rinci.some(function (x) { return x.bulan <= 0; }))) o.galat.push(['skp-tahap', 'Harga ' + b.label + ' belum lengkap.']);
            o.total += b.jumlah * b.sebulan; o.baris.push(b); dari = Math.max(dari, b.sampai + 1);
        });
        return o;
    }
    /** Bulan yang dicatat sebagai income. Yang sudah ada di transaksi lain dilewati, sama dengan skp_tahap_catat(). */
    function catatTahap(S, T) {
        var data = cek.data && cek.data.tercatat, pilih = catatMulai.value, tangan = catatMulai.dataset.tangan === '1', saran = -1;
        if (data) T.siklus.some(function (x, i) { if (x.mulai > data.selesai) { saran = i; return true; } return false; });
        T.tercatat = data || null; T.saran = saran;
        var ada = T.siklus.some(function (x) { return x.mulai === pilih; });
        // Pilihannya ikut hasil pemeriksaan selama belum diganti sendiri.
        if (T.bulan && ((tangan && !ada) || (!tangan && cek.keadaan === 'ok' && B.bisa))) {
            pilih = saran > 0 ? T.siklus[saran].mulai : ''; catatMulai.dataset.tangan = '';
        }
        if (T.bulan) {
            isiHtml(catatMulai, T.siklus.map(function (x, i) { return '<option value="' + (i ? x.mulai : '') + '">' + (i ? F.tglTeks(x.mulai) : 'Dari awal sewa, ' + F.tglTeks(x.mulai)) + '</option>'; }).join(''));
            catatMulai.value = pilih;
            if (catatMulai.selectedIndex < 0) catatMulai.value = '';
        }
        var dari = Math.max(0, catatMulai.selectedIndex), c = { dari: dari, total: 0, bulan: 0, mulai: (T.siklus[dari] || {}).mulai || S.a, isi: [] };
        T.baris.forEach(function (b) {
            var n = Math.max(0, b.sampai - Math.max(b.dari - 1, dari)); if (!b.jumlah || !n) return;
            c.total += n * b.sebulan; c.bulan += n;
        });
        T.baris.forEach(function (b) { for (var i = b.dari - 1; i < b.sampai; i++) if (i >= dari) c.isi.push(b.sebulan); });
        c.bentrok = !!(data && c.mulai <= data.selesai);
        return c;
    }
    if (tabelTahap && B.bisa) {
        var urutTahap = 100;
        tabelTahap.addEventListener('input', function (e) {
            var x = e.target, k = /th-(diskon|m2|bulan)/.exec(x.className); if (!k) return;
            // Yang diketik terakhir yang menentukan; kotak yang dikosongkan
            // kembali mengikuti diskonnya.
            th(x.closest('tr'), 'dasar').value = k[1] !== 'diskon' && angka(x.value) > 0 ? k[1] : 'diskon';
        });
        tabelTahap.addEventListener('change', function (e) { if (e.target.classList.contains('th-sampai')) e.target.dataset.mau = e.target.value; });
        tabelTahap.addEventListener('click', function (e) {
            var b = e.target.closest('.th-hapus'); if (!b || barisTahap().length < 2) return;
            b.closest('tr').remove(); F.kotor(true); jadwal();
        });
        id('tahap-tambah').addEventListener('click', function () {
            var tr = barisTahap().pop(), baru = tr.cloneNode(true), n = urutTahap++;
            $$('input,select', baru).forEach(function (x) {
                x.name = x.name.replace(/tahap\[\d+\]/, 'tahap[' + n + ']');
                if (x.classList.contains('th-dasar')) x.value = 'diskon'; else if (x.tagName === 'INPUT') x.value = '';
                delete x.dataset.mau; delete x._isi;
            });
            $$('td.at', baru).forEach(function (x) { x.classList.remove('at'); });
            delete th(tr, 'sampai').dataset.mau;
            tr.parentNode.appendChild(baru); F.kotor(true); segar();
            th(baru, 'diskon').focus();
        });
        publish.addEventListener('input', function () {
            var x = $('#sks-rows [name$="[harga_m2]"]'); if (x) { x.value = publish.value; delete x.dataset.auto; }
        });
        catatMulai.addEventListener('change', function () { catatMulai.dataset.tangan = '1'; });
        // Persen dan nominal deposit bergantian: yang diketik terakhir yang dipakai.
        id('deposit_amount').addEventListener('input', function (e) { if (e.isTrusted && swTahap.checked) persenDep.value = ''; });
        swTahap.addEventListener('change', function () {
            var bm = id('s-bm');
            if (swTahap.checked) {
                // Angka yang ada dititipkan, supaya kembali utuh kalau saklarnya dimatikan lagi.
                kotakHarga().forEach(function (x) { x._biasa = { v: x.value, auto: x.dataset.auto, manual: x.dataset.manual }; });
                // Isian lama bisa sudah harga hasil potongan, jadi data gudangnya didahulukan.
                publish.value = ribuan(m2Gudang() || angka(publish.value));
                publish.dispatchEvent(new Event('input', { bubbles: true }));
                if (bm) { bm.dataset.asal = bm.value; bm.value = 'spread'; bm.dispatchEvent(new Event('change', { bubbles: true })); }
                if (id('s-prorata')) id('s-prorata').checked = false;
                return;
            }
            // Kembali ke satu harga: rincian suratnya ikut kotak harga lagi.
            if (bm && bm.dataset.asal !== undefined) { bm.value = bm.dataset.asal; bm.dispatchEvent(new Event('change', { bubbles: true })); }
            if (persenDep.value) { persenDep.value = ''; isiDeposit(0); }
            // Dokumen yang tersimpan bertahap tidak punya titipan: angkanya hasil
            // tahap, jadi dikosongkan dan dihitung lagi dari harga sebulan.
            kotakHarga().forEach(function (x) {
                var t = x._biasa || { v: '' };
                x.value = t.v; x.dataset.manual = t.manual || '';
                if (t.auto !== undefined) x.dataset.auto = t.auto; else delete x.dataset.auto;
                delete x._biasa;
            });
            var t = id('s_unit_rate'); if (t) t.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }
    function kotakHarga() {
        return $$('#sks-rows [name$="[harga_m2]"],#sks-rows [name$="[harga_bulan]"],#sks-rows [name$="[total]"],#s_total_amount,#p_total');
    }
    function m2Gudang() { return (B.m2Gudang || {})[ISI ? nilai('s-unit') : B.kodeUnit] || 0; }
    function isiDeposit(n) { var x = id('deposit_amount'), y = $('.skp-dep-val'); x.value = ribuan(n); if (y) y.value = String(n || 0); }
    var unitTahap = null;
    /** Kotak bertahap yang mengikuti kotak lain: harga publish, deposit, dan butir keterangan. */
    function selarasTahap(S) {
        var unit = ISI ? nilai('s-unit') : B.kodeUnit, x = $('#sks-rows [name$="[harga_m2]"]');
        if (S.bertahap && B.bisa && x) {
            // Ganti gudang, harga per m²-nya ikut data gudang yang baru.
            if (unitTahap !== null && unit !== unitTahap && m2Gudang()) publish.value = ribuan(m2Gudang());
            if (d.activeElement !== publish && S.banyakBaris) publish.value = x.value;
            else if (x.value !== publish.value) { x.value = publish.value; delete x.dataset.auto; }
        }
        unitTahap = unit;
    }
    function ketTeks(butir, S) {
        return butir.map(function (t) { return t.replace('{hari}', S.hari).replace('{periode}', F.tglTeks(S.a) + ' s.d ' + F.tglTeks(S.b)).replace('{lama}', lamaTahap(F.siklus(S.a, S.b).length)); }).join('\n');
    }
    /** Butir keterangan di surat berganti sesuai saklarnya, selama belum ditulis sendiri. */
    function selarasKet(S) {
        var ta = $('#sks-rows textarea'), tpl = $('[name="d_ket_tpl"]'); if (!B.ketTpl || !B.bisa || !ta || !tpl) return;
        var kini = B.ketTpl[S.bertahap ? 'bertahap' : 'biasa'];
        if (S.bertahap !== ketAwal) tpl.value = JSON.stringify(kini);
        if (S.lengkap) {
            // Butir yang persis hasil susunan sendiri ikut berganti kalau tanggalnya berganti.
            if (ta.value === ketTeks(B.ketTpl.biasa, S) || ta.value === ketTeks(B.ketTpl.bertahap, S)) ta.dataset.auto = ta.value;
            if ((S.bertahap || S.bertahap !== ketAwal) && kini.length && (!ta.value.trim() || ta.dataset.auto === ta.value)) { ta.value = ketTeks(kini, S); ta.dataset.auto = ta.value; }
        }
        ketAwal = S.bertahap;
    }
    var ketAwal = !!(swTahap && swTahap.checked);
    /** Dokumen revisi yang tersimpan bertahap, lalu dikembalikan ke satu harga. */
    function lepasTahap() { return !!(B.ubahPeriode && B.bisa && swTahap && swTahap.defaultChecked && !swTahap.checked); }
    /** Angka tahapnya sudah dilepas dari rincian surat, jadi diisi dari harga yang sekarang. */
    function selarasLepas(S) {
        var tr = $('#sks-rows tbody tr'); if (!tr || S.banyakBaris || !lepasTahap()) return;
        var q = function (k) { return tr.querySelector('[name$="[' + k + ']"]'); }, luas = F.desimal(q('luas').value), perM2 = S.cara === 'monthly_area';
        var bulan = perM2 ? bulat(S.tarif * luas) : S.cara === 'monthly' ? S.tarif : 0;
        [['harga_m2', perM2 ? S.tarif : luas > 0 ? bulat(bulan / luas) : 0], ['harga_bulan', bulan], ['total', S.sewa]].forEach(function (x) {
            var e = q(x[0]), v = ribuan(x[1]);
            if (e && (!e.value || e.dataset.auto === e.value)) { e.value = v; e.dataset.auto = v; }
        });
    }

    // ── Layanan Form Utilities ───────────────────────────────────────────
    var ANGKA_FU = ['.fu-tarif', '.fu-titik-n', '.fu-hari-n', '.fu-biaya'];
    if (FU && B.bisa) {
        // Baris yang punya harga ikut dijumlahkan dan tercetak walau centangnya
        // dilepas. Jadi harganya dilepas juga, dan kembali kalau dicentang lagi.
        form.addEventListener('change', function (e) {
            var c = e.target; if (!c.classList.contains('fu-cek')) return;
            var tr = c.closest('tr');
            if (!c.checked) {
                tr._simpan = ANGKA_FU.map(function (s) { var i = tr.querySelector(s), v = i.value; i.value = ''; return v; });
                tr._tangan = tr.dataset.biayaManual || ''; tr.dataset.biayaManual = '';
            } else if (tr._simpan) {
                ANGKA_FU.forEach(function (s, n) { var i = tr.querySelector(s); if (!i.value) i.value = tr._simpan[n]; });
                tr.dataset.biayaManual = tr._tangan; tr._simpan = null;
            }
        });
        // Titik baru membawa harga, titik, dan hari yang sama, jadi biayanya
        // langsung terhitung. Skrip bersama mengosongkannya.
        d.addEventListener('click', function (e) {
            if (!e.target.classList || !e.target.classList.contains('fu-tambah-titik')) return;
            var item = e.target.closest('tr').dataset.item, baru = $$('tr.fu-row').filter(function (t) { return t.dataset.item === item; }).pop();
            if (!baru || angka(baru.querySelector('.fu-biaya').value)) return;
            baru.dataset.biayaManual = ''; baru.dataset.biayaAuto = '';
            baru.querySelector('.fu-tarif').dispatchEvent(new Event('input', { bubbles: true }));
            F.kotor(true); jadwal();
        });
    }
    function bacaLayanan() {
        return $$('tr.fu-row', form).map(function (tr) {
            var ket = tr.querySelector('.lb-nama input');
            var x = { tr: tr, grup: tr.dataset.grup, on: tr.querySelector('.fu-cek').checked, nama: (ket && ket.value.trim()) || tr.querySelector('.fu-nama-teks').textContent };
            ['tarif', 'titik', 'hari', 'biaya'].forEach(function (k, i) { x[k] = angka(tr.querySelector(ANGKA_FU[i]).value); });
            x.sembunyi = centang('fu-sbn-' + x.grup);
            return x;
        });
    }

    // ── Keadaan formulir ─────────────────────────────────────────────────
    function bacaBagi() {
        var o = { isi: [], total: 0, separuh: 0, ganda: false, luar: [] };
        $$('#bagi-tabel tbody tr').forEach(function (tr) {
            var s = tr.querySelector('select'), n = angka(tr.querySelector('.bagi-nilai').value), p = s.value;
            if (!p !== !n) o.separuh++;
            if (!p || !n) return;
            if (o.isi.some(function (x) { return x.pic === p; })) o.ganda = true;
            if (!s.options[s.selectedIndex].dataset.lapor) o.luar.push(p);
            o.isi.push({ pic: p, nilai: n }); o.total += n;
        });
        return o;
    }
    var akui = id('skp-akui'), akuiAwal = null;
    function bacaAkui(S) {
        if (!akui) return null;
        var kunci = [S.a, S.b, nilai('s-bm'), nilai('s-cr'), S.prorata].join('~');
        if (akuiAwal === null) akuiAwal = kunci;
        var o = { pakai: kunci === akuiAwal, baris: [], total: 0 };
        $$('.akui-nilai', akui).forEach(function (i) {
            var n = angka(i.value); o.total += n;
            o.baris.push({ bulan: i.closest('tr').dataset.pk, nilai: n });
        });
        return o;
    }
    function baca() {
        var S = {};
        S.client = ISI ? angka(nilai('s-client')) : B.client_id;
        S.clientNama = ISI ? (S.client ? nilai('idn-company') : '') : B.client;
        S.pic = ISI ? nilai('s_pic_name') : B.pic;
        S.cp = nilai('cp_name'); S.telepon = nilai('phone_pj');
        S.ktp = nilai('ktp_pj'); S.npwp = nilai('npwp_no'); S.siup = nilai('siup_no'); S.produk = nilai('produk');
        S.berkas = bacaBerkas();

        S.unit = ISI ? nilai('s-unit') : B.kodeUnit;
        S.unitNama = ISI ? (S.unit ? nilai('spec-lokasi') : '') : B.lokasi;
        S.luas = ISI ? (S.unit ? F.desimal(nilai('spec-luas')) : 0) : B.luas;
        S.paket = B.paket > 1;
        S.kode = ISI ? (S.unit ? [S.unit] : []) : String(B.kode || '').split('|').filter(Boolean);
        S.a = TGL ? nilai(TGL[0]) : B.mulai; S.b = TGL ? nilai(TGL[1]) : B.selesai;
        S.balik = !!(S.a && S.b && S.b < S.a); S.lengkap = !!(S.a && S.b && !S.balik);
        S.hari = F.hariInkl(S.a, S.b);
        S.bulan = TGL ? (S.lengkap ? Math.max(1, Math.round(siklusBulan(S.a, S.b))) : 1) : B.bulan;
        S.status = nilai('status_sewa'); S.seating = nilai('seating_area');

        S.dep = angka(nilai('deposit_amount')); S.lunas = centang('skp_dep_paid');
        if (!B.mandiri) bacaSewa(S);
        if (SKP) bacaBiayaSkp(S);
        else if (FU) {
            var kt = id('s_total_amount');
            if (B.ubahPeriode && angka(kt.value) !== S.sewa) {
                // PPN, total, dan terbilangnya dihitung skrip bersama dari kotak ini.
                kt.value = ribuan(S.sewa);
                id('skp_dep_paid').dispatchEvent(new Event('change', { bubbles: true }));
            }
            S.layanan = bacaLayanan();
            S.pakai = S.layanan.filter(function (x) { return x.on; });
            S.jmlLayanan = S.layanan.reduce(function (n, x) { return n + (x.sembunyi ? 0 : x.biaya); }, 0);
            if (B.mandiri) { S.sewa = angka(kt.value); S.tarif = angka(nilai('s_unit_rate')); }
            S.hitungan = B.mandiri ? S.jmlLayanan + S.tarif * S.hari : 0;
            S.ppnRp = angka(nilai('d_ppn')); S.jumlah = angka(nilai('d_grand')) || S.sewa + S.ppnRp;
            S.grand = S.jumlah + (S.lunas ? 0 : S.dep);
        } else {
            if (B.mandiri) {
                S.sewa = angka(nilai('s_total_amount')); S.tarif = angka(nilai('s_unit_rate'));
                S.hitungan = S.lengkap ? S.tarif * bulanGudang(S.a, S.b) : 0;
            }
            S.bertahap = !!(swTahap && swTahap.checked);
            S.banyakBaris = $$('#sks-rows tbody tr').length > 1;
            selarasTahap(S); selarasKet(S); selarasLepas(S);
            S.rincian = $$('#sks-rows tbody tr').map(function (tr) {
                var v = function (k) { var e = tr.querySelector('[name$="[' + k + ']"]'); return e ? e.value.trim() : ''; };
                return { lokasi: v('lokasi'), luas: F.desimal(v('luas')), m2: angka(v('harga_m2')), bulan: angka(v('harga_bulan')), total: angka(v('total')), ket: v('keterangan') };
            });
            if (S.bertahap) {
                S.tahap = hitungTahap(S); S.catat = catatTahap(S, S.tahap);
                S.sewa = S.hitungan = S.tahap.total; S.tarif = S.tahap.baris[0].sebulan; S.nego = 0;
                S.persenDep = persen(persenDep.value);
                if (S.persenDep > 0) { S.dep = bulat(S.sewa * S.persenDep / 100); if (B.bisa) isiDeposit(S.dep); }
            }
            S.grand = S.sewa;
        }
        if (B.mandiri) {
            var bm = nilai('s-bm');
            S.sebar = bm === 'spread' || (bm === '' && S.hari > 0 && Math.round(S.hari / 30) > 1);
            S.diAkhir = nilai('s-cr') === 'cycle_end'; S.prorata = centang('s-prorata'); S.otoIncome = bm === '';
            if (S.bertahap) { S.sebar = true; S.prorata = false; S.otoIncome = true; }
            S.akui = S.bertahap ? null : bacaAkui(S);
            S.income = income(S);
        }
        S.bagi = bacaBagi();
        // Income dibagi dari nilai sewanya saja, dan server membandingkannya
        // dengan nilai yang ikut terkirim, bukan yang tersimpan sebelumnya.
        S.acuan = S.bertahap ? S.catat.total : B.mandiri || B.ubahPeriode ? S.sewa : B.acuan;
        return S;
    }
    /** Lama sewa gudang dalam bulan, seperti durasi() di skrip bersama. */
    function bulanGudang(a, b) {
        var s = F.tgl(a), e = F.tgl(b); e = new Date(e.getFullYear(), e.getMonth(), e.getDate() + 1);
        var n = (e.getFullYear() - s.getFullYear()) * 12 + e.getMonth() - s.getMonth();
        return Math.max(1, e.getDate() < s.getDate() ? n - 1 : n);
    }
    /** Harga dan nilai sewa. Pada perpanjangan, keduanya diubah di formulir ini juga. */
    function bacaSewa(S) {
        S.cara = B.ubahPeriode ? nilai('p_pricing_type') : B.tipe;
        S.bulanKontrak = B.ubahPeriode && id('p_contract_months') ? Math.min(60, angka(nilai('p_contract_months'))) : B.bulanKontrak;
        S.diskon = centang('skp_diskon_on');
        S.harga = B.ubahPeriode ? angka(nilai('p_unit_rate')) : S.diskon ? B.publish : B.tarif;
        S.hargaDiskon = !S.diskon ? 0 : B.bisaTarif ? angka(nilai('skp_publish_rp')) : B.tarif;
        S.diskonSah = S.diskon && S.hargaDiskon > 0 && S.hargaDiskon < S.harga;
        S.tarif = B.ubahPeriode ? (S.diskonSah ? S.hargaDiskon : S.harga) : B.tarif;
        S.nego = B.ubahPeriode ? angka(nilai('p_total')) : 0;
        S.hitungan = B.ubahPeriode ? hitungSewa(S, S.tarif) : 0;
        // Selama tidak ada yang diubah, server mempertahankan nilai tersimpannya.
        S.tetap = !B.ubahPeriode || (!lepasTahap() && S.a === B.mulai && S.b === B.selesai && S.tarif === Math.round(B.tarif) && S.cara === B.tipe && S.bulanKontrak === B.bulanKontrak && S.nego === B.nego);
        S.sewa = S.tetap ? B.totalKini : S.nego || S.hitungan;
    }
    function bacaBiayaSkp(S) {
        var ppn = w.claraBulatPpn || bulat, tot = id('skp_listrik_total');
        S.listrikOn = centang('skp_listrik_on');
        S.listrikBln = angka(nilai('skp_listrik_tarif'));
        S.listrikKetik = tot && tot.dataset.manual === '1' ? angka(tot.value) : 0;
        S.satuanOto = Math.max(1, Math.round((S.hari || B.hari) / 30)) * Math.max(1, B.lokasiListrik);
        S.satuan = angka(nilai('skp_listrik_unit')) || S.satuanOto;
        S.listrik = !S.listrikOn ? 0 : S.listrikKetik || S.satuan * S.listrikBln;
        S.ppn = centang('skp_ppn');
        S.ppnSewa = S.ppn ? ppn(S.sewa * 11 / 12 * 0.12) : 0; S.ppnListrik = S.ppn ? ppn(S.listrik * 11 / 12 * 0.12) : 0;
        S.scOn = centang('skp_sc'); S.sc = S.scOn ? angka(nilai('skp_sc_rp')) : 0;
        S.scPpn = S.ppn ? ppn(S.sc * 11 / 12 * 0.12) : 0; S.scTotal = (S.sc + S.scPpn) * S.bulan;
        S.grand = S.sewa + S.listrik + S.ppnSewa + S.ppnListrik + S.scTotal + (S.lunas ? 0 : S.dep);
        if (S.diskonSah) {
            var kali = B.ubahPeriode ? hitungSewa(S, 1e6) / 1e6 : B.pengali || (S.tarif > 0 ? S.sewa / S.tarif : 0);
            var awal = kali > 0 ? Math.round(S.harga * kali) : 0;
            if (awal > S.sewa) S.potongan = { awal: awal, rp: awal - S.sewa, persen: Math.round((S.harga - S.sewa / kali) / S.harga * 1e4) / 100 };
        }
    }

    // ── Bentrok dan data dobel ───────────────────────────────────────────
    var cek = { kunci: '', keadaan: '', data: null }, riwayat = {}, jamCek = 0, batalCek = null;
    function periksaLokasi(S) {
        var k = S.kode.length && S.lengkap ? [S.client, S.kode.join('|'), S.a, S.b, S.bertahap ? 1 : 0].join('~') : '';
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
            fetch('?r=konfirmasi_cek&_prop=' + (window.claraProp || '') + '&client_id=' + S.client + '&unit=' + encodeURIComponent(S.kode.join('|')) + '&mulai=' + S.a + '&selesai=' + S.b
                + '&offer_id=' + B.offerId + '&trx_id=' + B.trxId + '&skp_id=' + B.id + (S.bertahap ? '&tahap=1' : ''), { cache: 'no-store', credentials: 'same-origin', signal: c ? c.signal : undefined })
                .then(function (r) { if (!r.ok || r.redirected) throw 0; return r.json(); })
                .then(function (j) { usai('ok', j); })
                .catch(function () { usai('gagal', null); });
        }, 400);
    }
    d.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-coba]')) { cek.kunci = ''; cek.keadaan = ''; jadwal(); } });
    function namaData(x) {
        var m = /^Transaksi #(\d+)$/.exec(x.nama); if (m) return 'transaksi nomor ' + m[1];
        return x.nama.charAt(0).toLowerCase() + x.nama.slice(1);
    }
    function pesanCek(S) {
        if (!cek.keadaan) return ['', ''];
        if (cek.keadaan === 'tunggu') return ['tunggu', 'Memeriksa lokasi dan tanggal.'];
        if (cek.keadaan === 'gagal') return ['kurang', 'Belum bisa memeriksa bentrok. Lihat sendiri di Kalender. <button type="button" class="fb-tx" data-coba>Coba lagi</button>'];
        var b = cek.data.bentrok || [], o = cek.data.dobel || [], isi = [], T = S.bertahap && cek.data.tercatat;
        // Surat bertahap boleh melewati bulan yang sudah tercatat, asal bulan itu
        // tidak dicatat lagi. Transaksinya cukup disebut sekali.
        if (T) o = o.filter(function (x) { return !/^Transaksi/.test(x.nama); });
        o.forEach(function (x) { isi.push(tebal('Mirip ' + esc(namaData(x)) + '.') + ' Client' + (S.paket ? ', lokasi ' + esc(x.unit) + ',' : ', lokasi,') + ' dan tanggalnya sama atau beririsan. Jangan dibuat dua kali.'); });
        if (b.length) isi.push(tebal('Sudah terisi:') + ' ' + b.map(function (x) { return (S.paket ? esc(x.unit) + ', ' : '') + esc(x.client) + ', ' + F.rentang(x.mulai, x.selesai) + ', PIC ' + esc(x.pic); }).join('<br>') + '.<br>Lanjutkan hanya kalau lokasinya memang dibagi.');
        if (T && !S.catat.bentrok) isi.unshift(tebal('Sebagian bulannya sudah tercatat.') + ' ' + T.n + ' transaksi client ini, ' + F.rentang(T.mulai, T.selesai) + ', tetap dipakai. Income dari surat ini dicatat mulai ' + F.tglTeks(S.catat.mulai) + '.');
        if (isi.length) return [T && isi.length === 1 && !S.catat.bentrok ? 'tahu' : 'kurang', isi.join('<br>')];
        return ['baik', S.paket ? 'Semua lokasi kosong pada tanggal ini.' : 'Lokasi ini kosong pada tanggal ini.'];
    }

    // ── Yang harus dibetulkan (merah) dan yang perlu dilihat (kuning) ────
    /** Merah menahan "Kirim ke atasan". Yang bertanda `draft` juga menahan "Simpan draft". */
    function periksa(S) {
        var merah = [], kuning = [];
        function m(n, ke, nama, pesan, draft) { merah.push({ n: n, ke: ke, nama: nama, pesan: pesan, draft: !!draft }); }
        function k(n, kat, pesan, ke) { kuning.push({ n: n, kat: kat, pesan: pesan, ke: ke }); }
        var digit = function (t) { return t.replace(/\D/g, '').length; }, Unit = B.modul === 'gudang' ? 'Gudang' : 'Titik media';

        // 1. Penyewa
        if (!S.client) m(1, ISI ? 's_client_id' : 'skp-penyewa', 'Client', !ISI ? 'Dokumen ini belum punya client.' : nilai('s-client-cari') ? 'Client belum dipilih dari daftar.' : 'Client belum dipilih.');
        if (ISI && !S.pic) m(1, 's_pic_name', 'PIC Sales', 'PIC belum dipilih.');
        if (!S.cp) k(1, 'client', 'Penanggung jawab kosong, jadi namanya tidak tercetak di surat.', 'cp_name');
        if (!S.ktp) m(1, 'ktp_pj', 'Nomor KTP', 'Nomor KTP belum diisi.');
        else if (digit(S.ktp) !== 16) k(1, 'client', 'Nomor KTP biasanya 16 angka, ini ' + digit(S.ktp) + ' angka.', 'ktp_pj');
        if (!S.npwp) m(1, 'npwp_no', 'Nomor NPWP', 'Nomor NPWP belum diisi.');
        else if (digit(S.npwp) !== 15 && digit(S.npwp) !== 16) k(1, 'client', 'Nomor NPWP biasanya 15 atau 16 angka, ini ' + digit(S.npwp) + ' angka.', 'npwp_no');
        Object.keys(JENIS).forEach(function (j) {
            var x = S.berkas[j];
            if (x.baru && B.batas && x.baru.size > B.batas) m(1, 'att_' + j, JENIS[j], JENIS[j] + ' ' + ukuranTeks(x.baru.size) + ', paling besar ' + B.batasTeks + '.', true);
            else if (!x.ada && (j === 'ktp' || j === 'npwp')) m(1, 'att_' + j, JENIS[j], JENIS[j] + ' belum diunggah.');
        });
        if (B.batasSemua && S.berkas.semua > B.batasSemua && !merah.some(function (x) { return x.draft; }))
            m(1, 'skp-foto', 'Foto dokumen', 'Semua fotonya ' + ukuranTeks(S.berkas.semua) + ', terlalu besar untuk sekali kirim. Unggah sebagian dulu, lalu simpan draft.', true);

        // 2. Lokasi dan tanggal
        if (ISI && !S.unit) m(2, 's_master_code', Unit, Unit + (nilai('s-unit-cari') ? ' belum dipilih dari daftar.' : ' belum dipilih.'));
        if (TGL) {
            if (!S.a) m(2, 'mulai', 'Tanggal mulai', 'Tanggal mulai belum diisi.', true);
            if (!S.b) m(2, 'selesai', 'Tanggal selesai', 'Tanggal selesai belum diisi.', true);
            if (S.balik) m(2, 'selesai', 'Tanggal selesai', 'Tanggal selesai lebih awal dari tanggal mulai.', true);
            else if (S.a) {
                var beda = Math.round((F.tgl(S.a) - new Date(new Date().setHours(0, 0, 0, 0))) / 864e5);
                if (Math.abs(beda) > 300) k(2, 'periode', 'Mulainya jauh dari hari ini. Periksa tahunnya.', 'mulai');
                else if (beda < 0 && !B.id) k(2, 'periode', 'Tanggal mulainya sudah lewat. Pastikan memang begitu.', 'mulai');
            }
        } else if (S.balik) m(2, 'skp-lokasi', 'Masa sewa', 'Masa sewanya terbalik: selesai ' + F.tglTeks(S.b, true) + ', mulai ' + F.tglTeks(S.a, true) + '. Betulkan di ' + (B.offerId ? 'penawarannya' : 'transaksinya') + '.', true);
        if (cek.keadaan === 'ok' || cek.keadaan === 'gagal') { var p = pesanCek(S); if (p[0] === 'kurang') k(2, 'dobel', p[1], ''); }
        if (!S.produk) k(2, 'usaha', 'Produk kosong, jadi tidak tercetak di surat.', 'produk');
        if (SKS && !nilai('d_lokasi_gudang')) k(2, 'unit', 'Lokasi gudang di surat masih kosong.', 'd_lokasi_gudang');
        if (FU && !nilai('d_lokasi_kegiatan')) k(2, 'unit', 'Lokasi kegiatan di surat masih kosong.', 'd_lokasi_kegiatan');

        // 3. Harga
        var keHarga = B.ubahPeriode ? 'p_unit_rate' : B.mandiri ? 's_total_amount' : 'skp-harga';
        if (S.bertahap) {
            S.tahap.galat.forEach(function (x) { m(x[0] === 'selesai' ? 2 : 3, x[0], x[0] === 'selesai' ? 'Tanggal selesai' : 'Harga bertahap', x[1], B.ubahPeriode); });
            if (S.catat.bentrok) m(3, 'tahap_catat_mulai', 'Income dicatat mulai', S.tahap.saran < 0 ? 'Semua bulannya sudah tercatat di ' + S.tahap.tercatat.n + ' transaksi lain.'
                : 'Bulan sampai ' + F.tglTeks(S.tahap.tercatat.selesai) + ' sudah tercatat di transaksi lain. Pilih mulai ' + F.tglTeks(S.tahap.siklus[S.tahap.saran].mulai) + ' supaya tidak terhitung dua kali.');
            S.tahap.baris.forEach(function (b, i) { var x = S.tahap.baris[i - 1]; if (x && b.sebulan > 0 && b.sebulan === x.sebulan) k(3, 'harga', 'Harga ' + x.label + ' dan ' + b.label + ' sama. Pastikan memang begitu.', 'skp-tahap'); });
        } else if (S.sewa <= 0) {
            if (B.ubahPeriode) m(3, keHarga, 'Harga sewa', 'Isi harga sewanya, atau isi Total sewa.', true);
            else if (B.mandiri) m(3, keHarga, FU ? 'Total biaya' : 'Total sewa', (FU ? 'Total biaya' : 'Total sewa') + ' belum diisi.');
            else k(3, 'harga', 'Nilai sewanya masih nol, jadi suratnya tercetak Rp 0.', keHarga);
        } else if (B.ubahPeriode && !S.harga) k(3, 'harga', 'Harga sewanya kosong, jadi tidak tercetak di surat.', keHarga);
        if (SKP) {
            if (S.diskon && !S.diskonSah) {
                if (B.bisaTarif) m(3, 'tarif_diskon', 'Harga setelah diskon', !S.harga ? 'Isi harga sewanya dulu.' : !S.hargaDiskon ? 'Harga setelah diskon belum diisi.' : 'Harga setelah diskon harus lebih kecil dari harga sewa.');
                else k(3, 'harga', 'Diskonnya tidak akan tercetak, karena di ' + (B.offerId ? 'penawarannya' : 'transaksinya') + ' tidak ada harga diskon.', 'diskon_aktif');
            }
            if (S.cara === 'fixed' && S.harga) k(3, 'satuan', 'Harga paket atau borongan, jadi tidak ada harga per m² di surat.', B.ubahPeriode ? 'p_pricing_type' : keHarga);
            if (S.listrikOn && S.listrik <= 0) m(3, 'electricity_monthly', 'Listrik per bulan', 'Listrik menyala, tetapi nominalnya kosong.');
            if (!S.listrikOn) k(3, 'listrik', 'Listrik tidak dikenakan. Pastikan memang tidak ada.', 'electricity_flag');
            if (S.scOn && S.sc <= 0) m(3, 'sc_monthly', 'Service charge', 'Service charge menyala, tetapi nominalnya kosong.');
            if (!S.ppn) k(3, 'ppn', 'Harga dianggap bersih tanpa PPN.', 'ppn_flag');
        }
        if (FU) {
            if (!S.pakai.length) k(3, 'rincian', 'Belum ada layanan yang dicentang.', 'fu-layanan');
            var tanpa = S.pakai.filter(function (x) { return x.biaya > 0 && !x.sembunyi && !(x.tarif && x.titik && x.hari); });
            if (tanpa.length) k(3, 'rincian', esc(F.daftar(tanpa.slice(0, 3).map(function (x) { return x.nama; }))) + (tanpa.length > 3 ? ' dan ' + (tanpa.length - 3) + ' lainnya' : '') + ' hanya tercetak satu angka, tanpa harga × titik × hari.', 'fu-layanan');
            if (B.mandiri ? S.sewa > 0 && S.hitungan > 0 && S.hitungan !== S.sewa : S.jmlLayanan > S.sewa && S.sewa > 0)
                k(3, 'harga', 'Jumlah layanannya ' + rp(B.mandiri ? S.hitungan : S.jmlLayanan) + ', sedangkan total biayanya ' + rp(S.sewa) + '.', 's_total_amount');
            if (S.sewa > 0 && S.sewa + S.ppnRp !== S.jumlah) k(3, 'harga', 'Penjumlahannya tidak cocok: total biaya + PPN seharusnya ' + rp(S.sewa + S.ppnRp) + '.', 'd_grand');
            if (S.sewa > 0 && !S.ppnRp) k(3, 'ppn', 'PPN-nya nol. Pastikan memang tidak dikenakan.', 'd_ppn');
        }
        if (SKS) {
            var isi = S.rincian.filter(function (x) { return x.lokasi || x.luas || x.total; }), jml = isi.reduce(function (n, x) { return n + x.total; }, 0);
            if (!isi.length) k(3, 'rincian', 'Rincian yang tercetak di surat masih kosong.', 'skp-rincian');
            else {
                if (isi.some(function (x) { return !x.lokasi || !x.luas; })) k(3, 'rincian', 'Ada gudang yang lokasi atau luasnya masih kosong di rincian surat.', 'skp-rincian');
                if (!S.bertahap && S.sewa > 0 && jml !== S.sewa) k(3, 'rincian', 'Total di rincian surat ' + rp(jml) + ', sedangkan total sewanya ' + rp(S.sewa) + '.', 'skp-rincian');
            }
        }
        if (!S.dep) k(3, 'deposit', 'Deposit kosong. Pastikan memang tidak dikenakan.', 'deposit_amount');
        if (S.akui && S.akui.pakai && S.sewa > 0 && S.akui.total !== S.sewa) m(3, 'skp-income', 'Income per bulan', 'Income per bulan berjumlah ' + rp(S.akui.total) + ', sedangkan totalnya ' + rp(S.sewa) + '.');
        if (B.mandiri && S.lengkap && !S.sebar && S.a.slice(0, 7) !== S.b.slice(0, 7)) k(3, 'income', 'Sewanya melewati pergantian bulan. Pastikan bulan income-nya sudah benar.', 's_billing_method');
        var g = S.bagi;
        if (g.ganda) m(3, 'skp-bagi', 'Pembagian income', 'Ada PIC yang dipilih dua kali di pembagian income.');
        else if (g.separuh) m(3, 'skp-bagi', 'Pembagian income', 'Di pembagian income, ada PIC atau nominal yang belum diisi.');
        else if (g.isi.length && g.total !== S.acuan) m(3, 'skp-bagi', 'Pembagian income', 'Pembagian income ' + (g.total < S.acuan ? 'kurang ' : 'lebih ') + rp(Math.abs(S.acuan - g.total)) + '.');
        if (g.luar.length) k(3, 'income', esc(F.daftar(g.luar)) + ' tidak tampil di Laporan PIC. Nilainya tetap masuk pendapatan properti.', 'skp-bagi');
        return { merah: merah, kuning: kuning };
    }

    // ── Menggambar ───────────────────────────────────────────────────────
    var dicoba = false, picAwal = nilai('s_pic_name');
    function segarTanda(S, H) {
        function salah(k) { var x = H.merah.filter(function (y) { return y.ke === k; })[0]; return x ? x.pesan : ''; }
        // Isian yang belum disentuh cukup bertanda "Wajib diisi". Kalimat
        // merahnya baru keluar kalau isinya keliru, atau setelah mencoba mengirim.
        function wajib(k, ada, oto, keliru) { F.tanda(k, ada ? (oto ? 'a' : 'k') : 'w', keliru || dicoba ? salah(k) : ''); }
        function bebas(k, ada, oto) { F.tanda(k, ada ? (oto ? 'a' : 'k') : 'o', salah(k)); }
        if (!B.bisa) { $$('.fb-f[data-f]', form).forEach(function (f) { F.tanda(f, ''); }); return; }
        if (ISI) {
            wajib('s_client_id', S.client > 0, false, nilai('s-client-cari') !== '' && d.activeElement !== id('s-client-cari'));
            bebas('s_contact_id', nilai('s-contact') !== '');
            wajib('s_pic_name', S.pic !== '', id('s_pic_name').type === 'hidden' || S.pic === picAwal);
            wajib('s_master_code', S.unit !== '', false, nilai('s-unit-cari') !== '' && d.activeElement !== id('s-unit-cari'));
        }
        ['cp_name', 'phone_pj', 'siup_no', 'produk'].forEach(function (k) { bebas(k, nilai(k) !== '', oto(k)); });
        wajib('ktp_pj', S.ktp !== '', oto('ktp_pj')); wajib('npwp_no', S.npwp !== '', oto('npwp_no'));
        Object.keys(JENIS).forEach(function (j) {
            var x = S.berkas[j], perlu = j === 'ktp' || j === 'npwp', besar = x.baru && B.batas && x.baru.size > B.batas;
            F.tanda('att_' + j, x.ada ? 'k' : perlu ? 'w' : 'o', besar || dicoba ? salah('att_' + j) : '');
        });
        if (TGL) { wajib('mulai', S.a !== ''); wajib('selesai', S.b !== '', lama > 0, S.balik); }
        ['seating_area', 'd_nama_toko', 'd_lokasi_tenant', 'd_jenis_usaha', 'd_nama_event', 'd_plat_nomor', 'deposit_note', 'note'].forEach(function (k) { if (id(k)) bebas(k, nilai(k) !== ''); });
        ['d_lokasi_gudang', 'd_lokasi_kegiatan', 'd_tanggal_pemakaian'].forEach(function (k) { if (id(k)) bebas(k, nilai(k) !== '', oto(k)); });
        bebas('deposit_amount', S.dep > 0);
        if (B.ubahPeriode) {
            F.tanda('p_pricing_type', 'k'); F.tanda('p_unit_rate', S.harga ? 'k' : S.nego ? 'o' : 'w', dicoba ? salah('p_unit_rate') : '');
            bebas('p_total', S.nego > 0); if (id('p_contract_months')) bebas('p_contract_months', S.bulanKontrak > 0);
        }
        if (SKP) {
            wajib('electricity_monthly', S.listrikBln > 0 || S.listrikKetik > 0, S.listrikBln === 150000, S.listrikOn);
            F.tanda('electricity_units', S.listrikKetik ? 'q' : angka(nilai('skp_listrik_unit')) ? 'k' : 'a');
            F.tanda('electricity_amount', S.listrikKetik ? 'k' : 'a');
            wajib('sc_monthly', S.sc > 0);
            if (B.bisaTarif) wajib('tarif_diskon', S.hargaDiskon > 0, false, S.hargaDiskon > 0);
            F.tanda('dp_periode', angka(nilai('dp_periode')) ? 'k' : 'o');
        }
        if (S.bertahap) {
            wajib('tahap_publish', angka(publish.value) > 0, angka(publish.value) === m2Gudang());
            bebas('tahap_deposit_persen', S.persenDep > 0); F.tanda('deposit_amount', S.persenDep ? 'a' : S.dep ? 'k' : 'o');
            F.tanda('tahap_catat_mulai', catatMulai.dataset.tangan === '1' ? 'k' : 'a', S.catat.bentrok ? salah('tahap_catat_mulai') : '');
        }
        if (B.mandiri) {
            var t = id('s_total_amount'), tangan = t.dataset.manual === '1';
            bebas('s_unit_rate', S.tarif > 0, oto('s_unit_rate'));
            wajib('s_total_amount', S.sewa > 0, !tangan);
            F.tanda('s_billing_method', S.otoIncome ? 'a' : 'k'); F.tanda('s_cycle_recognition', S.diAkhir ? 'k' : 'a');
        }
        if (FU) ['d_ppn', 'd_grand', 'fu-terbilang'].forEach(function (x) {
            var e = id(x), k = x === 'fu-terbilang' ? 'd_terbilang' : x; F.tanda(k, !e.value ? 'o' : e.dataset.auto === e.value ? 'a' : 'k');
        });
        $$('select', form).forEach(function (s) { s.classList.toggle('kosong', s.value === ''); });
    }

    function segarTeks(S, H) {
        // 1. Penyewa
        F.bawah('ktp_pj', B.bisa && S.ktp && S.ktp.replace(/\D/g, '').length !== 16 ? 'Biasanya 16 angka, ini ' + S.ktp.replace(/\D/g, '').length + ' angka.' : '');
        var dn = S.npwp.replace(/\D/g, '').length; F.bawah('npwp_no', B.bisa && S.npwp && dn !== 15 && dn !== 16 ? 'Biasanya 15 atau 16 angka, ini ' + dn + ' angka.' : '');
        // 2. Lokasi dan tanggal
        var p = B.bisa ? pesanCek(S) : ['', '']; F.setPsn(id('fb-cek-lokasi'), p[0], p[1]);
        var tg = H.kuning.filter(function (x) { return x.kat === 'periode'; })[0]; F.setPsn(id('fb-cek-tanggal'), 'kurang', B.bisa && tg ? tg.pesan : '');
        if (B.ubahPeriode) teksSewa(S);
        if (tabelTahap) teksTahap(S);
        if (SKP) teksBiayaSkp(S);
        if (FU) teksFu(S, H);
        if (B.mandiri) {
            var tangan = id('s_total_amount').dataset.manual === '1';
            F.bawah('s_total_amount', !S.hitungan ? '' : tangan && S.hitungan !== S.sewa ? 'Hitungan otomatisnya ' + rp(S.hitungan) + '.' + (B.bisa ? tombol('total', 'Pakai') : '')
                : FU ? (S.tarif && S.hari ? rp(S.tarif) + ' × ' + S.hari + ' hari' + (S.jmlLayanan ? ' + layanan ' + rp(S.jmlLayanan) : '') : 'Jumlah layanan yang dicentang.')
                : rp(S.tarif) + ' × ' + bulanGudang(S.a, S.b) + ' bulan');
            teksIncome(S);
        }
        teksBagi(S);
    }
    function teksTahap(S) {
        var biasa = id('skp-harga-biasa'), rinci = $$('#sks-rows tbody tr'), T = S.tahap;
        if (biasa) biasa.hidden = S.bertahap;
        id('skp-dep-persen').hidden = !S.bertahap;
        // Harga per bulan dan total tiap gudang dihitung dari tahapnya.
        rinci.forEach(function (tr) {
            $$('.kr-rp', tr).forEach(function (td, i) { td.hidden = S.bertahap && (i > 0 || !S.banyakBaris); });
        });
        ['s_billing_method', 's_prorata_kalender'].forEach(function (k) { var f = F.pembungkus(k); if (f) f.hidden = S.bertahap; });
        saklar('tahap_aktif', S.bertahap && S.sewa ? S.tahap.baris.length + ' tahap' : '');
        if (!S.bertahap) return;
        id('tahap_luas').value = T.gudang.length ? F.teksAngka(T.gudang.reduce(function (n, x) { return n + x.luas; }, 0)) : '';
        ['tahap_publish', 'tahap_luas'].forEach(function (k) { F.pembungkus(k).hidden = T.banyak; });
        F.setPsn(id('fb-tahap-banyak'), 'tahu', T.banyak ? tebal(T.gudang.length + ' gudang, satu diskon.') + ' Harga per m² tiap gudang diisi di Rincian yang tercetak di surat.' + ubah('skp-rincian', 'Isi') : '');
        T.baris.forEach(function (b) {
            var r = b.rinci[0] || {}, isi = { diskon: r.diskon ? F.teksAngka(r.diskon) : '', m2: T.banyak ? '' : ribuan(r.m2), bulan: ribuan(b.sebulan) };
            teksEl(b.tr.querySelector('.th-tgl'), b.jumlah ? F.tglTeks(b.mulai, true) + ' s/d ' + F.tglTeks(b.selesai, true) : '');
            ['diskon', 'm2', 'bulan'].forEach(function (k) {
                var x = th(b.tr, k), oto = b.dasar !== k, sel = x.closest('td');
                if (oto && x !== d.activeElement && x.value !== isi[k]) x.value = isi[k];
                sel.classList.toggle('at', oto && isi[k] !== ''); x.readOnly = T.banyak && k !== 'diskon'; x.placeholder = b.dasar === 'bulan' && k !== 'bulan' ? '-' : '0';
            });
            var hps = th(b.tr, 'hapus'); if (hps) hps.hidden = T.baris.length < 2;
        });
        var tambah = id('tahap-tambah'); if (tambah) tambah.disabled = !T.bulan || T.bulan <= T.baris.length;
        var salah = T.galat.filter(function (x) { return x[0] === 'skp-tahap'; })[0], jelas = T.bulan > 0 && T.baris.every(function (b) { return b.sebulan > 0 && b.jumlah > 0; });
        F.setPsn(id('fb-tahap'), jelas ? 'baik' : dicoba && salah ? 'salah' : 'tahu', !T.bulan ? 'Isi tanggalnya dulu supaya totalnya terhitung.' : !jelas ? (salah ? salah[1] : '')
            : T.baris.map(function (b) { return F.utuh(b.jumlah + ' bulan × ' + rp(b.sebulan)); }).join(' + ') + ' = ' + tebal(rp(T.total)) + ', total ' + lamaTahap(T.bulan) + '.');
        F.bawah('deposit_amount', S.persenDep && S.sewa ? F.teksAngka(S.persenDep) + '% dari ' + rp(S.sewa) : '');
        var c = S.catat;
        F.bawah('tahap_catat_mulai', c.dari && c.total ? 'Yang masuk income ' + c.bulan + ' bulan = ' + tebal(rp(c.total)) + '.' + (T.tercatat && !c.bentrok ? ' Sampai ' + F.tglTeks(T.tercatat.selesai) + ' sudah tercatat di ' + T.tercatat.n + ' transaksi.' : '') : '');
    }
    function teksSewa(S) {
        teksEl(id('lb-tarif'), S.cara === 'fixed' ? 'Harga untuk seluruh sewa' : 'Harga sewa ' + (SATUAN[S.cara] || ''));
        var bk = F.pembungkus('p_contract_months'); if (bk) bk.hidden = S.cara !== 'monthly' && S.cara !== 'monthly_area';
        var ket = id('skp-gaya-ket'), l = F.lamaBulan(S.a, S.b);
        if (ket && S.lengkap) teksEl(ket, l[0] && l[1] ? 'Harga tiap periode, listrik dipisah' : 'Harga sebulan' + (l[0] ? ', total ' + l[0] + ' bulan,' : '') + ' dan listrik dipisah');
        F.bawah('p_total', S.nego ? (S.hitungan && S.hitungan !== S.nego ? 'Hitungan otomatisnya ' + rp(S.hitungan) + '.' + tombol('nego', 'Pakai') : '')
            : !S.lengkap ? 'Isi tanggalnya dulu supaya totalnya terhitung.' : S.sewa ? 'Terhitung otomatis ' + tebal(rp(S.sewa)) + ' untuk ' + lamaPendek(S) : '');
    }
    function teksBiayaSkp(S) {
        var kb = F.pembungkus('sc_bulan'); if (kb && B.ubahPeriode) kb.querySelector('input').value = S.bulan + ' bulan';
        // Tanggalnya boleh berubah di sini, sedangkan skrip bersama memakai
        // lama sewa yang tersimpan. Yang terkirim tetap tarif dan satuannya.
        var tl = id('skp_listrik_total');
        if (S.listrikOn && !S.listrikKetik && tl && d.activeElement !== tl && tl.value !== ribuan(S.listrik)) tl.value = ribuan(S.listrik);
        teksEl(id('skp_listrik_unit').options[0], 'Otomatis, ' + S.satuanOto + ' ×');
        F.bawah('electricity_units', S.listrikKetik ? 'Tidak dipakai, karena totalnya diketik sendiri.'
            : angka(nilai('skp_listrik_unit')) ? '' : B.lokasiListrik > 1 ? S.satuanOto / B.lokasiListrik + ' bulan × ' + B.lokasiListrik + ' lokasi' : '');
        F.bawah('electricity_amount', !S.listrik ? '' : (S.ppn ? 'Dengan PPN ' + rp(S.listrik + S.ppnListrik) + '.' : 'Tanpa PPN.') + (S.listrikKetik && B.bisa ? tombol('listrik', 'Pakai hitungan otomatis') : ''));
        F.bawah('sc_monthly', S.sc ? (S.ppn ? 'Dengan PPN ' + rp(S.sc + S.scPpn) + ' per bulan. ' : '') + S.bulan + ' bulan = ' + tebal(rp(S.scTotal)) : '');
        F.bawah('tarif_diskon', S.potongan ? 'Diskon ' + String(S.potongan.persen).replace('.', ',') + '%. ' + rp(S.potongan.awal) + ' dikurangi ' + rp(S.potongan.rp) + ' = ' + tebal(rp(S.sewa)) : '');
        saklar('electricity_flag', S.listrik ? rp(S.listrik) : ''); saklar('ppn_flag', S.ppnSewa + S.ppnListrik ? rp(S.ppnSewa + S.ppnListrik) : '');
        saklar('sc_flag', S.scTotal ? rp(S.scTotal) : ''); saklar('diskon_aktif', S.potongan ? '-' + rp(S.potongan.rp) : '');
    }
    function teksFu(S, H) {
        S.layanan.forEach(function (x) {
            var tr = x.tr, h = tr.querySelector('.fu-hint'), hps = tr.querySelector('.fu-hapus-titik');
            tr.classList.toggle('on', x.on); if (tr.style.background) tr.style.background = '';
            teksEl(tr.querySelector('.jml'), x.on && x.biaya ? (x.sembunyi ? 'Tidak dicetak' : rp(x.biaya)) : '');
            if (hps) teksEl(hps, 'Hapus titik ini');
            var t = !x.on || !B.bisa || x.sembunyi ? '' : !x.biaya ? 'Biayanya masih kosong.' : x.tarif && x.titik && x.hari ? '' : 'Di surat hanya tercetak satu angka. Isi harga, titik, dan hari supaya rinciannya ikut tercetak.';
            teksEl(h, t); h.style.display = t ? '' : 'none';
        });
        ['utilities', 'media_promo', 'parkir'].forEach(function (g) {
            var n = S.pakai.filter(function (x) { return x.grup === g; }), j = n.reduce(function (a, x) { return a + x.biaya; }, 0);
            saklar('sbn_' + g, n.length && j && !centang('fu-sbn-' + g) ? rp(j) : '');
        });
        id('fu-plat').hidden = !nilai('d_plat_nomor') && !S.pakai.some(function (x) { return x.grup === 'parkir'; });
        var beda = S.sewa > 0 && S.sewa + S.ppnRp !== S.jumlah;
        F.setPsn(id('fb-cek-rekap'), 'kurang', beda ? tebal('Penjumlahannya tidak cocok.') + ' ' + rp(S.sewa) + ' + ' + rp(S.ppnRp) + ' seharusnya ' + rp(S.sewa + S.ppnRp) + '.' + (B.bisa ? tombol('rekap', 'Kembalikan ke hitungan otomatis') : '') : '');
        id('fu-bayar').value = ribuan(S.grand);
    }
    function teksIncome(S) {
        var bl = S.income.map(function (x) { return x.bulan; });
        if (S.bertahap) {
            if (akui) { akui.hidden = true; if (B.bisa) $$('.akui-nilai', akui).forEach(function (i) { i.disabled = true; }); }
            ringkasLipat('skp-income', 'Mengikuti harga bertahap' + (bl.length ? ', ' + bl.length + ' bulan' : '') + ', recurring');
            F.setPsn(id('fb-akui-ket'), 'tahu', bl.length ? F.incomeTeks(S.income) + '. Nominal tiap bulannya mengikuti tahap harganya.' : '');
            return;
        }
        ringkasLipat('skp-income', (S.otoIncome ? 'Otomatis' : 'Dipilih sendiri') + (!bl.length ? '' : bl.length > 1 ? ', dibagi ' + bl.length + ' bulan' : ', seluruhnya di ' + bulanTeks(bl[0]))
            + (S.prorata ? ', dihitung per hari' : '') + (centang('s-recurring') ? ', recurring' : ''));
        if (!akui) { F.setPsn(id('fb-akui-ket'), 'tahu', S.income.length > 1 ? F.incomeTeks(S.income) + '. Nominal tiap bulannya bisa diatur setelah draftnya disimpan.' : ''); return; }
        akui.hidden = !S.akui.pakai;
        // Bulan yang sudah tidak berlaku tidak boleh ikut terkirim.
        if (B.bisa) $$('.akui-nilai', akui).forEach(function (i) { i.disabled = !S.akui.pakai; });
        F.setPsn(id('fb-akui-ket'), 'tahu', S.akui.pakai ? '' : 'Tanggal atau cara pencatatannya berubah, jadi income-nya dibagi ulang otomatis. Nominal tiap bulan bisa diatur lagi setelah draftnya disimpan.');
        var pas = S.akui.total === S.sewa;
        F.setPsn(id('fb-akui'), pas ? 'baik' : 'salah', !S.akui.pakai || !S.sewa ? '' : pas ? 'Pas. Jumlahnya sama dengan totalnya: ' + rp(S.sewa) + '.' : 'Jumlahnya ' + rp(S.akui.total) + ', sedangkan totalnya ' + rp(S.sewa) + '. Selisih ' + rp(Math.abs(S.akui.total - S.sewa)) + '.');
    }
    function teksBagi(S) {
        var kotak = id('bagi-box'), g = S.bagi; if (!kotak) return;
        if (kotak.dataset.acuan !== String(S.acuan)) {
            kotak.dataset.acuan = S.acuan;
            id('bagi-tabel').dispatchEvent(new Event('change'));     // penjaga kirim di skrip bersama ikut menghitung ulang
        }
        ringkasLipat('skp-bagi', g.isi.length ? 'Dibagi ke ' + F.daftar(g.isi.map(function (x) { return x.pic; })) : 'Tidak dibagi');
        var beda = S.acuan - g.total, jenis = 'baik', t = '';
        if (g.isi.length || g.separuh) {
            if (g.ganda) { jenis = 'salah'; t = 'Ada PIC yang dipilih dua kali.'; }
            else if (beda) { jenis = 'salah'; t = tebal((beda > 0 ? 'Kurang ' : 'Lebih ') + rp(Math.abs(beda)) + '.') + ' Terbagi ' + rp(g.total) + ' dari ' + rp(S.acuan) + '.'; }
            else t = 'Pas. Jumlahnya sama dengan nilai sewa: ' + rp(S.acuan) + '.';
            if (g.luar.length) t += '<br>' + esc(F.daftar(g.luar)) + ' tidak tampil di Laporan PIC.';
        }
        F.setPsn(id('fb-bagi'), jenis, B.bisa ? t : '');
    }

    // ── Ringkasan dan Periksa ────────────────────────────────────────────
    function lokasiTeks(S) {
        var nama = S.unitNama && S.unitNama !== '-' ? S.unitNama : S.unit;
        return (S.paket ? B.paket + ' lokasi' : nama) + (S.luas > 0 && !FU && (S.paket || nama) ? ', ' + luasTeks(S.luas) : '');
    }
    function tglRingkas(S, sambung) {
        return S.lengkap ? F.rentang(S.a, S.b, true) + sambung[0] + lamaTeks(S) + sambung[1] : S.balik ? F.rentang(S.a, S.b, true) : S.a ? 'Mulai ' + F.tglTeks(S.a, true) : '';
    }
    var KE_HARGA = B.ubahPeriode ? 'p_unit_rate' : B.mandiri ? 's_total_amount' : 'skp-harga';
    function segarRingkasan(S) {
        var o = '';
        function b(ke, judul, isi, n) { o += '<button type="button" data-ke="' + ke + '"' + (n ? ' class="n"' : '') + '><dt>' + judul + '</dt><dd' + (isi ? '' : ' class="ksg"') + '>' + (isi || 'Belum diisi') + '</dd></button>'; }
        if (B.penawaran) b('skp-lokasi', 'Diambil dari penawaran', esc(B.penawaran));
        b(ISI ? 's_client_id' : 'skp-penyewa', 'Penyewa', esc(S.clientNama)); b(ISI ? 's_pic_name' : 'skp-penyewa', 'PIC', esc(S.pic));
        b(ISI ? 's_master_code' : 'skp-lokasi', SKS ? 'Gudang' : FU ? 'Titik media' : 'Lokasi', esc(lokasiTeks(S)));
        b(TGL ? 'mulai' : 'skp-lokasi', 'Tanggal', tglRingkas(S, ['<br>', '']));
        var ada = S.sewa > 0, lm = lamaPendek(S);
        if (SKP) {
            if (S.potongan) { b(KE_HARGA, 'Harga sebelum diskon', rp(S.potongan.awal), 1); b('tarif_diskon', 'Diskon ' + String(S.potongan.persen).replace('.', ',') + '%', '-' + rp(S.potongan.rp), 1); }
            b(KE_HARGA, 'Sewa ' + lm, ada ? rp(S.sewa) : '', 1);
            if (S.listrik) b('electricity_flag', 'Listrik' + (S.listrikKetik ? '' : ' ' + S.satuan + ' ×'), rp(S.listrik), 1);
            if (S.ppnSewa + S.ppnListrik) b('ppn_flag', 'PPN 12%', rp(S.ppnSewa + S.ppnListrik), 1);
            if (S.scTotal) b('sc_flag', 'Service charge ' + S.bulan + ' bulan', rp(S.scTotal), 1);
        } else if (FU) {
            b('fu-layanan', 'Layanan', S.pakai.length ? S.pakai.length + ' dicentang' : '');
            b('s_total_amount', 'Total biaya', ada ? rp(S.sewa) : '', 1);
            if (S.ppnRp) b('d_ppn', 'PPN 12%', rp(S.ppnRp), 1);
        } else if (S.bertahap) S.tahap.baris.forEach(function (x) { b('skp-tahap', x.label + ', per bulan', x.sebulan ? rp(x.sebulan) : '', 1); });
        else if (S.tarif) b(B.mandiri ? 's_unit_rate' : KE_HARGA, B.mandiri || S.cara === 'monthly' ? 'Sewa per bulan' : S.cara === 'fixed' ? 'Harga seluruh sewa' : 'Harga ' + SATUAN[S.cara], rp(S.tarif), 1);
        if (S.dep && (!S.lunas || SKS)) b('deposit_amount', 'Deposit', rp(S.dep), 1);
        isiHtml(id('fb-ring-isi'), o);
        $$('.fb-tot>span,.fb-bt>small', form).forEach(function (x) { if (SKS && x.firstChild) x.firstChild.nodeValue = 'Total sewa ' + lm + ' '; });
        teksEl(id('fb-grand'), rp(ada ? S.grand : 0)); teksEl(id('fb-grand2'), rp(ada ? S.grand : 0));
        var c = [];
        if (S.scTotal && S.ppn) c.push('Service charge sudah termasuk PPN.');
        if (S.dep && S.lunas && !SKS) c.push(F.utuh('Deposit ' + rp(S.dep)) + ' sudah dibayar, jadi di luar total.');
        if (SKP && !S.ppn) c.push('Harga bersih, tanpa baris PPN di surat.');
        var ct = id('fb-ring-catatan'); teksEl(ct, c.join(' ')); ct.hidden = !c.length;
    }
    function segarPeriksa(S, H) {
        var sudah = {}, utama = riwayat.harga >= 5 && Object.keys(riwayat).every(function (k) { return riwayat[k] <= riwayat.harga; }) ? 'harga' : '';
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
                if (n === 3 && utama && S.sewa > 0) o += F.psn('kurang', tebal('Harga paling sering salah.') + ' Sudah ' + riwayat.harga + ' kali jadi alasan hapus, tolak, atau revisi. Pastikan ' + rp(S.sewa) + ' memang ' + (FU ? 'total biayanya' : 'total sewa untuk ' + (lamaPendek(S) || 'seluruh masa sewa')) + '.');
                H.kuning.filter(function (x) { return x.n === n; }).forEach(function (x) { o += F.psn('kurang', x.pesan + (x.ke ? ubah(x.ke, 'Lihat') : '')); });
            }
            return o + '</section>';
        }
        var foto = Object.keys(JENIS).filter(function (j) { return S.berkas[j].ada; }).map(function (j) { return JENIS[j].replace('Scan ', ''); });
        var isi = kartu(1, 'Penyewa', ISI ? 's_client_id' : 'cp_name', [
            ['Client', esc(S.clientNama), 'client'], ['Penanggung jawab', esc(S.cp) + (S.cp && S.telepon ? ', ' : '') + esc(S.telepon)], ['Nomor KTP', esc(S.ktp)], ['Nomor NPWP', esc(S.npwp)],
            S.siup ? ['Nomor SIUP', esc(S.siup)] : null, ['PIC Sales', esc(S.pic)],
            SKS && nilai('d_nama_toko') ? ['Toko', esc([nilai('d_nama_toko'), nilai('d_lokasi_tenant')].filter(Boolean).join(', '))] : null,
            ['Foto dokumen', foto.length ? esc(F.daftar(foto)) : '']]);

        var usaha = ISI ? nilai('spec-usaha').replace(/^-$/, '') : B.usaha;
        isi += kartu(2, SKS ? 'Gudang dan tanggal' : FU ? 'Acara dan tanggal' : 'Lokasi dan tanggal', ISI ? 's_master_code' : TGL ? 'mulai' : SKS ? 'd_lokasi_gudang' : FU ? 'd_nama_event' : 'produk', [
            [SKS ? 'Gudang' : FU ? 'Titik media' : 'Lokasi', esc(lokasiTeks(S)), 'unit'], S.paket ? ['Isi paket', esc(B.lokasi)] : null,
            SKS ? ['Lokasi di surat', esc(nilai('d_lokasi_gudang'))] : null,
            FU ? ['Nama acara', esc(nilai('d_nama_event')) || 'Tidak diisi'] : null, FU ? ['Lokasi di surat', esc(nilai('d_lokasi_kegiatan'))] : null,
            ['Tanggal', tglRingkas(S, [' (', ')']), 'periode'], FU && nilai('d_tanggal_pemakaian') ? ['Tanggal di surat', esc(nilai('d_tanggal_pemakaian'))] : null,
            ['Status sewa', esc(S.status), 'status'], ['Jenis usaha dan produk', esc([usaha, S.produk].filter(Boolean).join(', ')), 'usaha'],
            S.seating ? ['Seating area', esc(S.seating) + ' m²'] : null]);

        var depo = ['Deposit', S.dep ? rp(S.dep) + (SKS ? '' : S.lunas ? ', sudah dibayar' : ', belum dibayar') : 'Tidak ada', 'deposit'];
        var bagi = S.bagi.isi.length ? ['Income dibagi ke', S.bagi.isi.map(function (x) { return esc(x.pic) + ' ' + rp(x.nilai); }).join('<br>'), 'income'] : null;
        var inc = !B.mandiri ? [] : [['Income', F.incomeTeks(S.income) + (S.prorata ? ', dihitung per hari' : ''), 'income'], ['Recurring', centang('s-recurring') ? (S.sebar ? 'Ya, karena dibagi rata tiap bulan' : 'Ya') : 'Tidak']];
        var harga;
        if (SKP) {
            var bentuk = nilai('skp_rincian_gaya') === 'bulanan', muka = angka(nilai('dp_periode'));
            harga = [S.paket ? null : [S.cara === 'fixed' ? 'Harga seluruh sewa' : 'Harga ' + (SATUAN[S.cara] || 'sewa'), S.harga ? rp(S.harga) + (S.diskonSah ? ', menjadi ' + rp(S.hargaDiskon) : '') : 'Tidak tercetak', 'satuan'],
                ['Total sewa ' + lamaPendek(S), S.sewa ? rp(S.sewa) + (S.nego ? ', hasil nego' : '') : '', 'harga'],
                ['Listrik', !S.listrikOn ? 'Tidak dikenakan' : S.listrikKetik ? rp(S.listrikKetik) + ', diketik sendiri' : S.listrik ? rp(S.listrikBln) + ' × ' + S.satuan + ' = ' + rp(S.listrik) : '', 'listrik'],
                ['PPN 12%', S.ppn ? 'Dikenakan, ' + rp(S.ppnSewa + S.ppnListrik) + (centang('skp_ppn_bawah') ? ', dibulatkan ke bawah' : '') : 'Tidak dikenakan', 'ppn'],
                ['Service charge', !S.scOn ? 'Tidak dikenakan' : S.sc ? rp(S.sc) + ' per bulan, ' + S.bulan + ' bulan jadi ' + rp(S.scTotal) + (S.ppn ? ' termasuk PPN' : '') : '', 'sc'], depo,
                ['Rincian di surat', (bentuk ? 'Per bulan' : 'Ringkas') + (muka && (bentuk || centang('skp_jadwal_bayar')) ? ', dibayar di muka ' + muka + ' bulan' : ', tanpa jadwal pembayaran'), 'rincian'],
                bagi, ['Total dibayar client', S.sewa ? rp(S.grand) : '']];
        } else if (FU) {
            harga = S.pakai.map(function (x) {
                var lok = x.tr.querySelector('.lb-lokasi input'); lok = lok ? lok.value.trim() : '';
                return [esc(x.nama) + (lok ? '<small>' + esc(lok) + '</small>' : ''), x.sembunyi ? 'Harganya tidak dicetak' : x.biaya ? (x.tarif && x.titik && x.hari ? rp(x.tarif) + ' × ' + x.titik + ' titik × ' + x.hari + ' hari = ' : '') + rp(x.biaya) : 'Tanpa biaya'];
            }).concat([S.tarif ? ['Sewa titik per hari', rp(S.tarif)] : null, ['Total biaya', S.sewa ? rp(S.sewa) : '', 'harga'], ['PPN 12%', S.ppnRp ? rp(S.ppnRp) : 'Tidak dikenakan', 'ppn'], depo], inc, [bagi, ['Total dibayar client', S.sewa ? rp(S.grand) : '']]);
        } else if (S.bertahap) {
            harga = S.tahap.baris.map(function (x) {
                var y = x.rinci[0] || {};
                return [x.label, x.sebulan ? rp(x.sebulan) + ' per bulan' + (y.diskon ? ', diskon ' + F.teksAngka(y.diskon) + '%' : '') + '<small>' + F.rentang(x.mulai, x.selesai, true) + ', ' + x.jumlah + ' bulan</small>' : '', 'satuan'];
            }).concat([['Total sewa ' + lamaTahap(S.tahap.bulan), S.sewa ? rp(S.sewa) : '', 'harga'], S.persenDep && S.dep ? ['Deposit', rp(S.dep) + ', ' + F.teksAngka(S.persenDep) + '% dari total sewa', 'deposit'] : depo,
                S.catat.dari ? ['Income dicatat mulai', F.tglTeks(S.catat.mulai) + ', ' + S.catat.bulan + ' bulan, ' + rp(S.catat.total)] : null]).concat(inc, [bagi]);
        } else {
            harga = [[B.mandiri || S.cara === 'monthly' ? 'Harga per bulan' : S.cara === 'fixed' ? 'Harga seluruh sewa' : 'Harga ' + (SATUAN[S.cara] || 'sewa'), S.tarif ? rp(S.tarif) : 'Tidak diisi', 'satuan'], ['Total sewa ' + lamaPendek(S), S.sewa ? rp(S.sewa) : '', 'harga'], depo,
                ['Rincian di surat', S.rincian.filter(function (x) { return x.lokasi || x.luas; }).map(function (x) { return esc(x.lokasi || 'Tanpa lokasi') + (x.luas ? ', ' + luasTeks(x.luas) : '') + (x.total ? ', ' + rp(x.total) : ''); }).join('<br>'), 'rincian']].concat(inc, [bagi]);
        }
        isi += kartu(3, FU ? 'Layanan dan harga' : 'Harga', FU ? 'fu-layanan' : S.bertahap ? 'skp-tahap' : KE_HARGA, harga);
        isiHtml(id('fb-periksa'), isi);
    }

    // ── Nomor 1 sampai 4 ─────────────────────────────────────────────────
    function segarNav(S, H) {
        if (!B.bisa) { [1, 2, 3, 4].forEach(function (n) { F.statusBagian(n, '', '', 'Terkunci'); }); return; }
        var aktif = F.aktif();
        [1, 2, 3].forEach(function (n) {
            var m = H.merah.filter(function (x) { return x.n === n; });
            // "Belum diisi" belum tentu salah: baru merah kalau bagiannya sudah
            // pernah dilewati, atau setelah mencoba mengirim.
            var keliru = m.filter(function (x) { return !/belum (diisi|dipilih|diunggah)\.?$|^Isi harga sewanya, atau/.test(x.pesan); });
            var teks = !m.length ? 'Lengkap' : keliru.length ? m.length + ' perlu dibereskan' : m.length + ' belum diisi';
            F.statusBagian(n, !m.length ? 'ok' : keliru.length || dicoba || (F.dibuka(n) && n < aktif) ? 'krg' : '', teks, n === aktif ? 'Sedang diisi' : teks);
        });
        F.statusBagian(4, centang('fb-sudah') && !H.merah.length ? 'ok' : '', 'Dibaca sekali lagi sebelum dikirim',
            aktif === 4 ? 'Sedang diperiksa' : H.merah.length ? (F.dibuka(4) ? H.merah.length + ' belum beres' : 'Belum dibuka') : centang('fb-sudah') ? 'Sudah diperiksa' : F.dibuka(4) ? 'Belum dicentang' : 'Belum dibuka');
        teksEl($('[data-bilah]'), aktif === 4 ? 'Kirim' : 'Periksa');
    }

    // ── Satu putaran ─────────────────────────────────────────────────────
    var S = null, H = { merah: [], kuning: [] }, terjadwal = 0, sidik = '', rusak = false;
    function segar() {
        terjadwal = 0;
        try {
            S = baca(); periksaLokasi(S); H = periksa(S);
            segarCermin(S); segarPil(); segarTeks(S, H); segarTanda(S, H); segarRingkasan(S); segarPeriksa(S, H); F.segarSaklar(); segarNav(S, H); segarBelum();
            // Yang dicentang adalah data yang dibaca saat itu. Datanya berganti,
            // centangnya dilepas supaya tidak mengesahkan angka yang belum dilihat.
            var kini = [S.client, S.kode.join('|'), S.a, S.b, S.sewa, S.grand, S.ktp, S.npwp].join('~');
            if (sidik && sidik !== kini && centang('fb-sudah')) { id('fb-sudah').checked = false; segarNav(S, H); }
            sidik = kini;
            if (rusak) { rusak = false; if (B.bisa) form.dataset.konfOk = '1'; }
        } catch (e) {
            // Pemeriksaannya gagal: isian tetap bisa dikirim, dan jendela
            // konfirmasi yang lama mengambil alih.
            rusak = true; delete form.dataset.konfOk; form.noValidate = false;
            if (w.console) console.error('form-baru-skp', e);
        }
    }
    function jadwal() { if (!terjadwal) terjadwal = w.requestAnimationFrame(segar); }
    form.addEventListener('input', jadwal); form.addEventListener('change', jadwal);
    form.addEventListener('focusout', function () { setTimeout(jadwal, 0); });
    form.addEventListener('click', function (e) { if (e.target.closest('.fb-hps,.fb-b3,.fu-hapus-titik')) setTimeout(jadwal, 0); });
    F.saatPindah(jadwal);
    form.addEventListener('click', function (e) {
        var o = e.target.closest('[data-otomatis]'); if (!o) return;
        F.kotor(true);
        var k = o.dataset.otomatis, t;
        if (k === 'listrik') { t = id('skp_listrik_total'); t.value = ''; t.dispatchEvent(new Event('blur')); }
        else if (k === 'rekap') id('fu-reset').click();
        else { t = id(k === 'nego' ? 'p_total' : 's_total_amount'); t.value = ''; t.dispatchEvent(new Event('input', { bubbles: true })); }
        jadwal();
    });

    // ── Menyimpan dan mengirim ───────────────────────────────────────────
    var belum = id('fb-belum'), aksi = id('skp-action'), mintaCentang = false, menunggu = false;
    function segarBelum() {
        if (!belum) return;
        var t = '', kena = dicoba === 'save' ? H.merah.filter(function (x) { return x.draft; }) : dicoba ? H.merah : [];
        if (kena.length) {
            var nama = kena.map(function (x) { return x.nama; }).filter(function (x, i, a) { return a.indexOf(x) === i; });
            t = tebal('Belum bisa ' + (dicoba === 'save' ? 'disimpan' : 'dikirim') + ': ' + esc(F.daftar(nama)) + '.') + ' Tekan di sini untuk melompat ke isiannya.' + (dicoba === 'save' || kena.some(function (x) { return x.draft; }) ? '' : ' Draft tetap bisa disimpan.');
            belum.dataset.ke = kena[0].ke;
        } else if (mintaCentang && !centang('fb-sudah')) { t = tebal('Centang dulu kotak di atas') + ' kalau datanya sudah benar.'; belum.dataset.ke = 'fb-ck-periksa'; }
        F.setPsn(belum, 'salah', t);
        id('fb-ck-periksa').classList.toggle('err', mintaCentang && !centang('fb-sudah') && !kena.length);
    }
    function tahan(e) { e.preventDefault(); e.stopPropagation(); }
    function tampak(e) { var k = e.getBoundingClientRect(); return k.top > 120 && k.bottom < w.innerHeight - 80; }
    form.addEventListener('click', function (e) {
        var t = e.target.closest('button[type=submit]'); if (!t) return;
        if (t.hasAttribute('data-buang')) {
            tahan(e);
            F.tanya('Buang draft ini?', B.offerId ? 'Penawarannya tetap ada, jadi dokumennya bisa dibuat lagi kapan saja.' : B.trxId ? 'Transaksinya ikut dibuang. Belum ada income yang tercatat dari dokumen ini.' : 'Isiannya ikut hilang, dan dokumennya tidak tampil lagi di daftar.', 'Buang draft', 'Batal', true).then(function (ya) {
                if (!ya) return;
                F.kotor(false); aksi.value = 'save'; form.requestSubmit(t);
            });
            return;
        }
        if (rusak) return;
        if (terjadwal) w.cancelAnimationFrame(terjadwal);
        segar(); if (rusak) return;
        if (t.hasAttribute('data-contoh')) {
            // Contoh surat cukup dengan client, lokasi, dan tanggal yang benar.
            var kurang = H.merah.filter(function (x) { return x.ke === 's_client_id' || x.ke === 's_master_code' || x.ke === 'mulai' || x.ke === 'selesai'; })[0];
            if (kurang) { tahan(e); F.galat(kurang.ke, kurang.pesan); F.lompat(kurang.ke); return; }
            aksi.value = 'save'; return;
        }
        dicoba = t.dataset.simpan;
        var kena = dicoba === 'save' ? H.merah.filter(function (x) { return x.draft; }) : H.merah;
        if (kena.length) { tahan(e); segar(); F.lompat(kena[0].ke); return; }
        if (dicoba === 'save') { aksi.value = 'save'; return; }
        if (!centang('fb-sudah')) { tahan(e); mintaCentang = true; segar(); if (tampak(id('fb-ck-periksa'))) id('fb-sudah').focus({ preventScroll: true }); else F.lompat('fb-ck-periksa'); return; }
        if (cek.keadaan === 'tunggu') {
            // Pemeriksaan bentrok belum selesai: ditunggu, lalu dikirim sendiri
            // kalau ternyata bersih.
            tahan(e); if (menunggu) return; menunggu = true;
            var teks = t.textContent; t.disabled = true; t.textContent = 'Memeriksa lokasi…';
            var jam = setInterval(function () {
                if (cek.keadaan === 'tunggu') return;
                clearInterval(jam); menunggu = false; t.disabled = false; t.textContent = teks;
                segar();
                if (pesanCek(S)[0] === 'baik') { if (!H.merah.length && centang('fb-sudah')) { aksi.value = 'submit'; form.requestSubmit(t); } return; }
                id('fb-sudah').checked = false; mintaCentang = true; segar(); F.keBagian(4);
            }, 60);
            return;
        }
        aksi.value = 'submit';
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
        $('[data-simpan="submit"]').click();
    });

    // ── Mulai ────────────────────────────────────────────────────────────
    bacaLama();
    segar();
    if (!rusak && B.bisa) { form.noValidate = true; form.dataset.konfOk = '1'; }
    if (B.kotor) F.kotor(true);
    // Sebagian isian bersama baru terisi setelah halamannya siap.
    if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', jadwal);
    // Lipatan yang ada isinya dibuka, supaya tidak ada yang terlewat dibaca.
    if (S && S.bagi.isi.length) F.lipat('skp-bagi', true);
    if (S && B.mandiri && (!S.otoIncome || S.prorata || centang('s-recurring') || (S.akui && S.akui.total !== S.sewa))) F.lipat('skp-income', true);
    B.keadaan = function () { return { S: S, H: H, cek: cek, riwayat: riwayat, rusak: rusak }; };
})(window, document);
