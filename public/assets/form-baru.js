/**
 * Formulir tampilan baru: cara kerja yang sama untuk semua dokumen.
 *
 * Tanda i, lipatan, saklar, nomor 1 sampai 4, tanda tiap isian, penjaga agar
 * isian tidak hilang, papan ketik, dan hitungan tanggal. Hitungan harga milik
 * masing-masing dokumen: form-baru-sp.js untuk Surat Penawaran, form-baru-skp.js
 * untuk SKP, SKS Gudang, dan Form Utilities.
 */
(function (w, d) {
    'use strict';
    var form = d.querySelector('form.fb');
    if (!form) return;

    var BLN = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    var BLN3 = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    function $(s, k) { return (k || d).querySelector(s); }
    function $$(s, k) { return Array.prototype.slice.call((k || d).querySelectorAll(s)); }
    function id(x) { return d.getElementById(x); }
    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function rp(n) { n = Math.round(n || 0); return (n < 0 ? '-Rp ' : 'Rp ') + Math.abs(n).toLocaleString('id-ID'); }
    function angka(v) { return parseInt(String(v == null ? '' : v).replace(/\D/g, ''), 10) || 0; }
    /** Bilangan berkoma seperti yang dibaca PHP: titik pemisah ribuan. */
    function desimal(v) { return parseFloat(String(v || '').replace(/\./g, '').replace(',', '.')) || 0; }
    function teksAngka(n) { return (Math.round((n || 0) * 100) / 100).toLocaleString('id-ID'); }
    function tgl(s) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || ''); return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null; }
    function iso(t) { return t.getFullYear() + '-' + ('0' + (t.getMonth() + 1)).slice(-2) + '-' + ('0' + t.getDate()).slice(-2); }
    function tglTeks(s, pendek) { var t = tgl(s); return t ? t.getDate() + ' ' + (pendek ? BLN3 : BLN)[t.getMonth()] + ' ' + t.getFullYear() : '-'; }
    /** "1 Feb 2027 s/d 30 Apr 2027", tahun yang sama tetap ditulis dua kali supaya tidak perlu ditebak. */
    function rentang(a, b, pendek) { return tglTeks(a, pendek) + ' s/d ' + tglTeks(b, pendek); }
    /** "A, B, dan C" */
    function daftar(a) {
        return a.length < 2 ? (a[0] || '') : a.length === 2 ? a[0] + ' dan ' + a[1] : a.slice(0, -1).join(', ') + ', dan ' + a[a.length - 1];
    }
    /** Pembulatan seperti round() PHP: sisa pecahan biner tidak ikut terbaca. */
    function bulat(x) { return Math.round(Number((x || 0).toPrecision(15))); }
    function ribuan(n) { return n > 0 ? Math.round(n).toLocaleString('id-ID') : ''; }
    // Angka dan satuannya tidak boleh terbelah di ujung baris.
    function utuh(t) { return t.replace(/ /g, '\u00a0'); }
    function luasTeks(n) { return utuh(teksAngka(n) + ' m²'); }
    function tebal(t) { return '<b>' + t + '</b>'; }
    function ubah(k, teks) { return ' <button type="button" class="fb-tx" data-ke="' + k + '">' + (teks || 'Ubah') + '</button>'; }

    // ── Masa sewa dan pembagian bulan ────────────────────────────────────
    function hariInkl(a, b) { a = tgl(a); b = tgl(b); return a && b && b >= a ? Math.round((b - a) / 864e5) + 1 : 0; }
    function bulanSewa(a, b) {
        a = tgl(a); b = tgl(b); if (!a || !b || b < a) return 1;
        var n = (b.getFullYear() - a.getFullYear()) * 12 + b.getMonth() - a.getMonth();
        if (b.getDate() >= a.getDate()) n++;
        return Math.max(1, n);
    }
    /** Sewa n bulan berakhir sehari sebelum tanggal yang sama. Tanggal yang tidak ada = hari terakhir bulannya. */
    function selesaiDari(a, n) {
        var t = tgl(a); if (!t) return '';
        var y = t.getFullYear(), m = t.getMonth() + n, akhir = new Date(y, m + 1, 0).getDate();
        return iso(t.getDate() > akhir ? new Date(y, m, akhir) : new Date(y, m, t.getDate() - 1));
    }
    /** Bulan penuh dari tanggal ke tanggal dan sisa harinya: 14 Jan s/d 31 Mar = [2, 18] (clara_lama_bulan). */
    function lamaBulan(a, b) {
        var t = tgl(a), h = hariInkl(a, b), n = 0;
        // Hari dari tanggal mulai sampai sehari sebelum tanggal yang sama n bulan lagi. 31 Jan + 1 bulan = 28 Feb.
        function ke(n) { var akhir = new Date(t.getFullYear(), t.getMonth() + n + 1, 0); akhir.setDate(Math.min(t.getDate(), akhir.getDate())); return Math.round((akhir - t) / 864e5); }
        while (h && n < 240 && ke(n + 1) <= h) n++;
        return [n, h && n ? h - ke(n) : h];
    }
    /** Sewanya pas sekian bulan, misalnya 1 Feb s/d 30 Apr. */
    function pasBulan(a, b) { return hariInkl(a, b) > 0 && selesaiDari(a, bulanSewa(a, b)) === b; }
    /** "3 bulan, 89 hari", atau "40 hari, dihitung 2 bulan" kalau tidak pas. */
    function lamaTeks(a, b) {
        var h = hariInkl(a, b), n = bulanSewa(a, b);
        return pasBulan(a, b) ? n + ' bulan, ' + h + ' hari' : h + ' hari' + (n > 1 ? ', dihitung ' + n + ' bulan' : '');
    }
    function ym(t) { return t.getFullYear() + '-' + ('0' + (t.getMonth() + 1)).slice(-2); }
    function bulanTeks(k) { return BLN[+k.slice(5) - 1] + ' ' + k.slice(0, 4); }
    function siklus(a, b, diAkhir) {
        var out = [], k = tgl(a), e = tgl(b), n = 0;
        while (k && e && k <= e && n++ < 120) {
            var s = new Date(k.getFullYear(), k.getMonth() + 1, k.getDate()); s.setDate(s.getDate() - 1);
            if (s > e) s = e;
            out.push({ bulan: ym(diAkhir ? s : k), mulai: iso(k), nilai: 0 });
            k = new Date(s.getFullYear(), s.getMonth(), s.getDate() + 1);
        }
        return out;
    }
    function bulanKalender(a, b, tarif) {
        var out = [], s = tgl(a), e = tgl(b); if (!s || !e) return out;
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
    /** Beberapa baris di bulan yang sama dijadikan satu, urut bulan. */
    function perBulan(daftar) {
        var j = {}; daftar.forEach(function (x) { j[x.bulan] = (j[x.bulan] || 0) + x.nilai; });
        return Object.keys(j).sort().map(function (k) { return { bulan: k, nilai: j[k] }; });
    }
    /** "Dibagi ke Februari, Maret, dan April 2027" */
    function incomeTeks(bl) {
        if (!bl.length) return '';
        if (bl.length === 1) return 'Seluruhnya di ' + bulanTeks(bl[0].bulan);
        if (bl.length > 4) return 'Dibagi ' + bl.length + ' bulan, ' + bulanTeks(bl[0].bulan) + ' s/d ' + bulanTeks(bl[bl.length - 1].bulan);
        var th = {}; bl.forEach(function (x) { th[x.bulan.slice(0, 4)] = 1; }); th = Object.keys(th);
        return 'Dibagi ke ' + (th.length > 1 ? daftar(bl.map(function (x) { return bulanTeks(x.bulan); })) : daftar(bl.map(function (x) { return BLN[+x.bulan.slice(5) - 1]; })) + ' ' + th[0]);
    }

    var IKON = {
        ok: '<path d="M5 12.5l4.5 4.5L19 7.5"/>', awas: '<path d="M12 4l9 16H3z"/><path d="M12 10v4M12 17v.1"/>',
        tahu: '<circle cx="12" cy="12" r="8.5"/><path d="M12 11.5v4.5M12 8v.1"/>', jam: '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>',
        kunci: '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 018 0v3"/>'
    };
    function ikon(n, u) {
        return '<svg width="' + (u || 22) + '" height="' + (u || 22) + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + IKON[n] + '</svg>';
    }
    var IKON_PSN = { baik: 'ok', kurang: 'awas', salah: 'awas', tahu: 'tahu', tunggu: 'jam', kunci: 'kunci' };
    function psn(jenis, isi) { return '<div class="fb-psn ' + jenis + '">' + ikon(IKON_PSN[jenis]) + '<span>' + isi + '</span></div>'; }
    /** Mengisi kotak pesan yang sudah ada di halaman. isi kosong = disembunyikan. */
    function setPsn(el, jenis, isi) {
        if (!el) return;
        if (!isi) { el.hidden = true; el.innerHTML = ''; el.dataset.isi = ''; return; }
        var kunci = jenis + '|' + isi;
        if (el.dataset.isi !== kunci) {
            ['baik', 'kurang', 'salah', 'tahu', 'tunggu'].forEach(function (k) { el.classList.toggle(k, k === jenis); });
            el.innerHTML = ikon(IKON_PSN[jenis]) + '<span>' + isi + '</span>';
            el.dataset.isi = kunci;
            if (el.tagName !== 'BUTTON') el.setAttribute('role', jenis === 'salah' ? 'alert' : 'status');
        }
        el.hidden = false;
    }
    function hp() { return w.matchMedia('(max-width:719px)').matches; }
    function terlihat(el) { return !!(el && el.getClientRects().length && w.getComputedStyle(el).visibility !== 'hidden'); }

    // ── Jarak dari atas: banner "Lihat sebagai" dan nomor 1 sampai 4 ─────
    var nav = $('.fb-nav', form);
    function ukur() {
        var ban = 0;
        Array.prototype.forEach.call(d.body.children, function (e) {
            if (e !== form && w.getComputedStyle(e).position === 'sticky') ban = Math.max(ban, e.offsetHeight);
        });
        d.documentElement.style.setProperty('--fb-atas', ban + 'px');
        // Di dalam kerangka CLARA yang menempel hanya nomor 1 sampai 4; kepala
        // halamannya ikut bergulir, jadi tidak dihitung.
        if (nav) d.documentElement.style.setProperty('--fb-tnav', nav.offsetHeight + 'px');
        return ban + (nav ? nav.offsetHeight : 0);
    }
    var tinggiAtas = ukur();
    w.addEventListener('resize', function () { tinggiAtas = ukur(); ukurRingkasan(); });

    // ── Lapisan di atas halaman: pertanyaan dan lembar bawah di HP ───────
    function lapis(isi, bawah, saatTutup) {
        var asal = d.activeElement, l = d.createElement('div');
        l.className = 'fb-lapis' + (bawah ? ' bwh' : '');
        l.innerHTML = isi;
        d.body.appendChild(l);
        d.documentElement.style.overflow = 'hidden';
        void l.offsetWidth; l.classList.add('on');
        var tutup = function (hasil) {
            if (!l.parentNode || l.dataset.usai) return;
            l.dataset.usai = '1'; l.classList.remove('on');
            d.removeEventListener('keydown', tombol, true);
            d.documentElement.style.overflow = '';
            setTimeout(function () { l.remove(); }, 200);
            if (asal && asal.focus && asal !== d.body) try { asal.focus({ preventScroll: true }); } catch (e) { /* sudah tidak ada */ }
            if (saatTutup) saatTutup(hasil);
        };
        function tombol(e) {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); tutup(false); return; }
            if (e.key !== 'Tab') return;
            var f = $$('button', l); if (!f.length) return;
            var i = f.indexOf(d.activeElement);
            e.preventDefault();
            f[(i + (e.shiftKey ? -1 : 1) + f.length) % f.length].focus();
        }
        d.addEventListener('keydown', tombol, true);
        l.addEventListener('mousedown', function (e) { if (e.target === l) { e.preventDefault(); tutup(false); } });
        var utama = $('[data-utama]', l) || $('button', l);
        if (utama) utama.focus({ preventScroll: true });
        return { el: l, tutup: tutup };
    }
    /** Pertanyaan ya/tidak. Batal, Esc, dan menekan luarnya sama-sama berarti tidak. */
    function tanya(judul, isi, ya, tidak, bahaya) {
        return new Promise(function (selesai) {
            var l = lapis('<div class="fb-dlg fb" role="alertdialog" aria-modal="true"><h4>' + esc(judul) + '</h4><p>' + isi + '</p><footer>'
                + '<button type="button" class="fb-b2" data-utama>' + esc(tidak || 'Batal') + '</button>'
                + '<button type="button" class="' + (bahaya ? 'fb-b6' : 'fb-b1') + '" data-ya>' + esc(ya) + '</button></footer></div>', false, function (h) { selesai(!!h); });
            $('[data-ya]', l.el).addEventListener('click', function () { l.tutup(true); });
            $('[data-utama]', l.el).addEventListener('click', function () { l.tutup(false); });
        });
    }

    // ── Tanda i ──────────────────────────────────────────────────────────
    var pop = null;
    function tutupPop() {
        if (!pop) return;
        pop.tombol.classList.remove('on'); pop.tombol.removeAttribute('aria-describedby');
        pop.el.remove(); pop = null;
    }
    function bukaPop(b) {
        var judul = b.dataset.judul || '', isi = b.dataset.isi || '';
        // Judul yang berganti (misalnya kotak harga) dibaca dari judulnya sekarang.
        var lb = b.parentNode.querySelector('label'); if (lb && lb.id) judul = lb.textContent;
        if (hp()) {
            var l = lapis('<div class="fb-lembar fb" role="dialog" aria-modal="true"><h4>' + esc(judul) + '</h4><p>' + esc(isi) + '</p><button type="button" class="fb-b1" data-utama>Mengerti</button></div>', true);
            $('[data-utama]', l.el).addEventListener('click', function () { l.tutup(true); });
            return;
        }
        var el = d.createElement('div');
        el.className = 'fb-pop'; el.id = 'fb-pop'; el.setAttribute('role', 'tooltip');
        el.innerHTML = '<b>' + esc(judul) + '</b>' + esc(isi);
        d.body.appendChild(el);
        var r = b.getBoundingClientRect(), t = el.offsetHeight, l2 = el.offsetWidth, tengah = r.left + r.width / 2;
        var kiri = Math.min(Math.max(12, tengah - l2 / 2), d.documentElement.clientWidth - l2 - 12);
        var atas = r.top - tinggiAtas > t + 16;
        el.classList.add(atas ? 'atas' : 'bawah');
        el.style.left = kiri + 'px'; el.style.top = (atas ? r.top - t - 12 : r.bottom + 12) + 'px';
        el.style.setProperty('--px', (tengah - kiri) + 'px');
        b.classList.add('on'); b.setAttribute('aria-describedby', 'fb-pop');
        void el.offsetWidth; el.classList.add('on');
        pop = { el: el, tombol: b };
    }
    d.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('.fb-i');
        var sama = pop && b === pop.tombol;
        tutupPop();
        if (b && !sama) { e.preventDefault(); bukaPop(b); }
    });
    w.addEventListener('scroll', tutupPop, { passive: true });
    w.addEventListener('resize', tutupPop);
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') tutupPop(); });

    // ── Saklar dan lipatan ───────────────────────────────────────────────
    function diamkan(panel, buka) {
        if (!panel) return;
        clearTimeout(panel._jam);
        if (!buka) { panel.classList.remove('diam'); return; }
        panel._jam = setTimeout(function () { panel.classList.add('diam'); }, 260);
    }
    /** Menyamakan rupa saklar dengan centangnya, termasuk yang diubah skrip lain. */
    function segarSaklar() {
        $$('.fb-sw', form).forEach(function (s) {
            var c = $('.fb-tg input', s); if (!c) return;
            // Saklar yang menyala sendiri menyebut sebabnya, misalnya Recurring.
            if (c.dataset.sebab !== undefined) {
                var k = $('.fb-ket', s); s.classList.toggle('pasti', !!c.dataset.sebab);
                if (k && k.textContent !== c.dataset.sebab) { k.textContent = c.dataset.sebab; k.hidden = !c.dataset.sebab; }
            }
            if (s.classList.contains('on') === c.checked) return;
            s.classList.toggle('on', c.checked);
            diamkan(s.querySelector('.fb-si'), c.checked);
        });
    }
    function lipat(kartu, buka) {
        if (typeof kartu === 'string') kartu = id(kartu);
        if (!kartu || kartu.classList.contains('buka') === buka) return;
        kartu.classList.toggle('buka', buka);
        $$('.fb-lt', kartu).forEach(function (b) { b.setAttribute('aria-expanded', buka ? 'true' : 'false'); });
        diamkan(kartu.querySelector('.fb-li'), buka);
    }
    form.addEventListener('click', function (e) {
        var kepala = e.target.closest('.fb-lh');
        if (kepala && !e.target.closest('.fb-i')) { var k = kepala.parentNode; lipat(k, !k.classList.contains('buka')); return; }
        // Menekan "Rp", "m²", atau tepi kotak sama dengan menekan kotaknya.
        var kotak = e.target.closest('.fb-in');
        if (e.target.closest('.fb-ubah')) { fokus(kotak.parentNode, true); return; }
        if (kotak && (e.target === kotak || e.target.closest('.pre,.suf'))) fokus(kotak.parentNode);
        // Kotak tanggal yang asli disembunyikan kalendernya, jadi judulnya
        // diarahkan ke kotak yang terlihat.
        var lb = e.target.closest('label[for]'), tuju = lb && id(lb.getAttribute('for'));
        if (tuju && tuju._flatpickr) { e.preventDefault(); tuju._flatpickr.open(); }
    });
    form.addEventListener('change', segarSaklar);

    // ── Tanda di atas kotak ──────────────────────────────────────────────
    var TANDA = {
        w: ['Wajib diisi', 'w'], o: ['Boleh kosong', 'o'], a: ['Terisi otomatis', 'a', 'Otomatis'], q: ['Dihitung CLARA', 'q', 'Dihitung'],
        k: [ikon('ok', 15), 'k'], '': ['', '']
    };
    function pembungkus(k) { return form.querySelector('[data-f="' + k + '"]'); }
    /**
     * Keadaan satu isian. s: w wajib, o boleh kosong, a otomatis, q dihitung,
     * k sudah terisi, '' tanpa tanda. salah: kalimat merah di bawah kotaknya.
     */
    function tanda(k, s, salah) {
        var f = typeof k === 'string' ? pembungkus(k) : k; if (!f) return;
        var em = f.querySelector('.fb-lb .fb-st'), t = TANDA[s] || TANDA[''];
        if (em && em.dataset.kini !== s) {
            em.dataset.kini = s; em.className = 'fb-st' + (t[1] ? ' ' + t[1] : '');
            em.innerHTML = t[2] && f.closest('.tiga') ? t[2] : t[0];   // tiga kolom sejajar: tandanya disingkat
            if (s === 'k') em.setAttribute('aria-label', 'Sudah terisi'); else em.removeAttribute('aria-label');
        }
        f.classList.toggle('auto', s === 'a'); f.classList.toggle('terk', s === 'q');
        galat(f, salah || '');
    }
    function galat(f, teks) {
        if (typeof f === 'string') f = pembungkus(f); if (!f) return;
        var p = f.querySelector('.fb-pe');
        f.classList.toggle('err', !!teks);
        if (p && p.textContent !== teks) p.textContent = teks;
        if (p) p.hidden = !teks;
        var c = f.querySelector('input:not([type=hidden]),select,textarea');
        if (c) { if (teks) c.setAttribute('aria-invalid', 'true'); else c.removeAttribute('aria-invalid'); }
    }
    function bawah(k, html) {
        var f = pembungkus(k); if (!f) return;
        var b = f.querySelector('.fb-bw');
        if (!b) { if (!html) return; b = d.createElement('div'); b.className = 'fb-bw'; f.insertBefore(b, f.querySelector('.fb-pe')); }
        if (b._isi !== html) { b.innerHTML = html; b._isi = html; }
    }

    // ── Melompat ke isian ────────────────────────────────────────────────
    function setelahGulir(jalan) {
        var y = -1, n = 0;
        (function tunggu() {
            var kini = w.pageYOffset;
            if ((kini === y && n > 2) || n > 60) { jalan(); return; }
            y = kini; n++; setTimeout(tunggu, 30);
        })();
    }
    function kotakPertama(f) {
        return $$('input:not([type=hidden]),select,textarea,button:not(.fb-i):not(.fb-ubah)', f).filter(function (e) { return !e.disabled && terlihat(e); })[0]
            || $$('.fb-tg input,.fb-ck input', f)[0];
    }
    function fokus(f, pilih) {
        var e = f && kotakPertama(f); if (!e) return;
        e.focus({ preventScroll: true });
        if (pilih && e.select && !e.readOnly) e.select();
    }
    var pencari = null;
    function lompat(k) {
        // Dokumennya boleh menunjuk kotak yang lebih tepat, misalnya baris paket yang masih kosong.
        var f = typeof k === 'string' ? ((pencari && pencari(k)) || pembungkus(k) || id(k)) : k; if (!f) return;
        var lp = f.closest('.fb-lp'); if (lp) lipat(lp, true);
        tutupRingkas();
        setTimeout(function () {
            var r = f.getBoundingClientRect(), ruang = w.innerHeight - tinggiAtas;
            var y = w.pageYOffset + r.top - tinggiAtas - Math.max(20, Math.min(ruang * 0.3, (ruang - r.height) / 2));
            gulir(y); setelahGulir(function () { fokus(f); });
        }, lp ? 40 : 0);
    }
    function gulir(y) {
        var halus = !w.matchMedia('(prefers-reduced-motion:reduce)').matches;
        try { w.scrollTo({ top: Math.max(0, y), behavior: halus ? 'smooth' : 'auto' }); } catch (e) { w.scrollTo(0, y); }
    }

    // ── Nomor 1 sampai 4 ─────────────────────────────────────────────────
    var bagian = $$('.fb-bag', form), aktif = 1, kunciNav = 0, dibuka = { 1: true }, saatPindah = [];
    function setAktif(n) {
        dibuka[n] = true;
        if (n === aktif) return;
        aktif = n;
        $$('.fb-nav li', form).forEach(function (li) {
            var on = +li.dataset.n === n; li.classList.toggle('on', on);
            var b = li.querySelector('button'); if (on) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current');
        });
        saatPindah.forEach(function (j) { j(n); });
    }
    function bacaGulir() {
        if (Date.now() < kunciNav) return;
        var n = 1, batas = tinggiAtas + Math.min(170, w.innerHeight * 0.25);
        bagian.forEach(function (b) { if (b.getBoundingClientRect().top <= batas) n = +b.dataset.n; });
        // Bagian terakhir sering lebih pendek dari layar, jadi ujung halaman
        // selalu berarti bagian terakhir.
        if (w.innerHeight + w.pageYOffset >= d.documentElement.scrollHeight - 4 && w.pageYOffset > 0) n = bagian.length;
        setAktif(n);
    }
    var gulirJadwal = 0;
    w.addEventListener('scroll', function () {
        if (gulirJadwal) return;
        gulirJadwal = w.requestAnimationFrame(function () { gulirJadwal = 0; ukurRingkasan(); bacaGulir(); });
    }, { passive: true });
    function keBagian(n) {
        var b = id('fb-' + n); if (!b) return;
        tutupRingkas(); setAktif(n); kunciNav = Date.now() + 900;
        gulir(n === 1 ? 0 : w.pageYOffset + b.getBoundingClientRect().top - tinggiAtas - 18);
    }
    form.addEventListener('click', function (e) {
        var b = e.target.closest('.fb-nav button'); if (b) { keBagian(+b.parentNode.dataset.n); return; }
        var k = e.target.closest('[data-ke]'); if (k) { e.preventDefault(); if (/^\d$/.test(k.dataset.ke)) keBagian(+k.dataset.ke); else lompat(k.dataset.ke); }
    });
    /** Keadaan satu bagian: jenis '' | ok | krg, dan teksnya. */
    function statusBagian(n, jenis, teks, teksNav) {
        var li = $('.fb-nav li[data-n="' + n + '"]', form), em = $('#fb-' + n + ' .fb-bs');
        if (li) { li.classList.toggle('ok', jenis === 'ok'); li.classList.toggle('krg', jenis === 'krg'); var sm = $('small', li), t = teksNav == null ? teks : teksNav; if (sm.textContent !== t) sm.textContent = t; }
        if (em) {
            var isi = (jenis === 'ok' ? ikon('ok', 19) : jenis === 'krg' ? ikon('awas', 19) : '') + esc(teks);
            if (em._isi !== isi) { em.innerHTML = isi; em._isi = isi; }
            em.classList.toggle('ok', jenis === 'ok'); em.classList.toggle('krg', jenis === 'krg');
        }
    }

    // ── Ringkasan di HP: naik dari bawah ─────────────────────────────────
    var ring = id('fb-ring'), tirai = id('fb-tirai');
    // Di laptop, tinggi panelnya mengikuti sisa layar yang benar-benar ada.
    // Sebelum halaman digulir, kepala halaman masih ikut memakan tempat.
    function ukurRingkasan() {
        if (!ring) return;
        if (w.getComputedStyle(ring).position === 'fixed') { ring.style.maxHeight = ''; return; }
        var atas = Math.max(ring.getBoundingClientRect().top, tinggiAtas + 14);
        ring.style.maxHeight = Math.max(300, Math.round(w.innerHeight - atas - 16)) + 'px';
    }
    ukurRingkasan();
    function tutupRingkas() { if (!form.classList.contains('ringkas')) return; form.classList.remove('ringkas'); if (tirai) tirai.hidden = true; d.documentElement.style.overflow = ''; }
    form.addEventListener('click', function (e) {
        if (e.target.closest('.fb-bt')) { form.classList.add('ringkas'); if (tirai) tirai.hidden = false; d.documentElement.style.overflow = 'hidden'; var t = $('.fb-tutup', ring); if (t) t.focus({ preventScroll: true }); }
        else if (e.target.closest('.fb-tutup') || e.target === tirai) tutupRingkas();
    });
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') tutupRingkas(); });

    // ── Papan ketik ──────────────────────────────────────────────────────
    function saranMilik(el) {
        var x = el.classList.contains('item-cari') ? id('bundleDrop') : id({
            cliSearch: 'cliDrop', masterSearch: 'masterDrop', 's-client-cari': 's-client-drop', 's-kontak-cari': 's-kontak-drop', 's-unit-cari': 's-unit-drop'
        }[el.id] || '-');
        return x && x.style.display !== 'none' && x.childElementCount ? x : null;
    }
    form.addEventListener('keydown', function (e) {
        var el = e.target, daftarSaran = el.tagName === 'INPUT' ? saranMilik(el) : null;
        if (daftarSaran && (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === 'Escape')) {
            var baris = $$('div', daftarSaran).filter(function (x) { return x.parentNode === daftarSaran && x.style.cursor === 'pointer'; });
            var i = baris.findIndex(function (x) { return x.classList.contains('kini'); });
            e.preventDefault();
            if (e.key === 'Escape') { daftarSaran.style.display = 'none'; return; }
            if (e.key === 'Enter') {
                var pilihan = i >= 0 ? baris[i] : (baris.length === 1 ? baris[0] : null);
                if (pilihan) pilihan.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
                return;
            }
            if (!baris.length) return;
            if (i >= 0) baris[i].classList.remove('kini');
            i = e.key === 'ArrowDown' ? (i + 1) % baris.length : (i <= 0 ? baris.length - 1 : i - 1);
            baris[i].classList.add('kini'); baris[i].scrollIntoView({ block: 'nearest' });
            return;
        }
        // Enter di dalam kotak berarti "berikutnya", bukan mengirim formulir.
        if (e.key === 'Enter' && (el.tagName === 'SELECT' || (el.tagName === 'INPUT' && el.type !== 'checkbox'))) {
            e.preventDefault();
            if (el.classList.contains('tgl-alt')) return;
            var semua = $$('.fb-isi input:not([type=hidden]),.fb-isi select,.fb-isi button:not(.fb-i):not(.fb-ubah)', form).filter(function (x) { return !x.disabled && !x.readOnly && terlihat(x); });
            semua = semua.filter(function (x) { return x.tagName !== 'BUTTON' || x === el; });
            var n = semua.indexOf(el); if (n >= 0 && semua[n + 1]) semua[n + 1].focus();
        }
    });

    // ── Isian tidak boleh hilang ─────────────────────────────────────────
    var kotor = false, pergi = false;
    function ketik(e) { if (e.isTrusted && !(e.target.closest && e.target.closest('#fb-ck-periksa'))) { kotor = true; hidupkanSesi(); } }
    form.addEventListener('input', ketik); form.addEventListener('change', ketik);
    d.addEventListener('mousedown', function (e) {
        if (e.isTrusted && e.target.closest && e.target.closest('.fb-sr>div,.flatpickr-day')) kotor = true;
    }, true);
    w.addEventListener('beforeunload', function (e) {
        if (!kotor || pergi || w.claraSesiHabis || form.dataset.submitted) return;
        e.preventDefault(); e.returnValue = '';
    });
    function keluar(url) {
        if (!kotor) { pergi = true; w.location.href = url; return Promise.resolve(true); }
        return tanya('Keluar tanpa menyimpan?', 'Isian yang belum disimpan akan hilang.', 'Keluar', 'Tetap di sini', true)
            .then(function (ya) { if (ya) { pergi = true; w.location.href = url; } return ya; });
    }
    // Dijaga di seluruh halaman: menu samping, ganti properti, dan tautan di
    // kepala halaman sama-sama bisa membuat isiannya hilang.
    d.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a[href]');
        if (!a || !kotor || e.defaultPrevented || a.target === '_blank' || a.hasAttribute('download') || e.metaKey || e.ctrlKey || e.shiftKey) return;
        if (/^(#|javascript:|mailto:|tel:)/i.test(a.getAttribute('href'))) return;
        e.preventDefault(); keluar(a.href);
    });
    var prop = $('.fb-prop', form);
    if (prop) prop.addEventListener('change', function (e) {
        e.stopPropagation();
        var tuju = prop.value, awal = $$('option', prop).filter(function (o) { return o.defaultSelected; })[0];
        keluar(tuju).then(function (ya) { if (!ya && awal) prop.value = awal.value; });
    });

    // Sesi diperpanjang selama formulirnya memang sedang diisi. Tanpa ini sesi
    // berakhir di menit ke-30 walau orangnya masih mengetik.
    var pingAkhir = Date.now();
    function ping() {
        pingAkhir = Date.now();
        return fetch('?r=offer_template_rule&master_code=-', { cache: 'no-store', credentials: 'same-origin' })
            .then(function (r) { if (!r.ok || r.redirected) throw 0; return r.json(); })
            .then(function () { if (w.claraSesiUlang) w.claraSesiUlang(); return true; });
    }
    function hidupkanSesi() { if (Date.now() - pingAkhir > 3e5) ping().catch(function () { }); }
    w.claraTetapMasuk = function () {
        ping().catch(function () {
            tanya('Sesi Anda sudah berakhir', 'Isian di layar ini masih ada, tetapi belum bisa disimpan. Catat dulu yang penting, lalu masuk lagi.', 'Masuk lagi', 'Tetap di sini')
                .then(function (ya) { if (ya) { pergi = true; w.location.reload(); } });
        });
    };

    // Dokumen yang hanya bisa dibaca: contoh isian tidak boleh terbaca seolah isinya.
    if (form.classList.contains('baca')) $$('input,textarea', form).forEach(function (x) { if (x.placeholder) x.placeholder = '-'; });

    segarSaklar();
    w.FB = {
        form: form, $: $, $$: $$, id: id, esc: esc, rp: rp, angka: angka, desimal: desimal, teksAngka: teksAngka, tgl: tgl, iso: iso, tglTeks: tglTeks,
        bulat: bulat, ribuan: ribuan, utuh: utuh, luasTeks: luasTeks, tebal: tebal, ubah: ubah,
        hariInkl: hariInkl, bulanSewa: bulanSewa, selesaiDari: selesaiDari, lamaBulan: lamaBulan, pasBulan: pasBulan, lamaTeks: lamaTeks, bulanTeks: bulanTeks,
        siklus: siklus, bulanKalender: bulanKalender, bagiRata: bagiRata, perBulan: perBulan, incomeTeks: incomeTeks,
        rentang: rentang, daftar: daftar, BLN: BLN, BLN3: BLN3, ikon: ikon, psn: psn, setPsn: setPsn, hp: hp, terlihat: terlihat, tanya: tanya,
        segarSaklar: segarSaklar, lipat: lipat, tanda: tanda, galat: galat, bawah: bawah, pembungkus: pembungkus, lompat: lompat, cariDulu: function (j) { pencari = j; }, fokus: fokus, keBagian: keBagian,
        statusBagian: statusBagian, aktif: function () { return aktif; }, dibuka: function (n) { return !!dibuka[n]; }, saatPindah: function (j) { saatPindah.push(j); },
        kotor: function (v) { if (v !== undefined) kotor = !!v; return kotor; }, bacaGulir: bacaGulir,
        /** Mengisi tanggal lewat kalendernya, supaya teks "1 Februari 2027" ikut berganti. */
        setTgl: function (el, nilai) {
            if (!el || el.value === nilai) return;
            if (el._flatpickr) el._flatpickr.setDate(nilai, true);
            else { el.value = nilai; el.dispatchEvent(new Event('change', { bubbles: true })); }
        }
    };
})(window, document);
