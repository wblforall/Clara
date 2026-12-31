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
        tandaiLama([1, 3, 6, 12].filter(function (n) { return F.selesaiDari(a, n) === b; })[0] || 0);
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
            S.grand = S.sewa;
            S.rincian = $$('#sks-rows tbody tr').map(function (tr) {
                var v = function (k) { var e = tr.querySelector('[name$="[' + k + ']"]'); return e ? e.value.trim() : ''; };
                return { lokasi: v('lokasi'), luas: F.desimal(v('luas')), bulan: angka(v('harga_bulan')), total: angka(v('total')), ket: v('keterangan') };
            });
        }
        if (B.mandiri) {
            var bm = nilai('s-bm');
            S.sebar = bm === 'spread' || (bm === '' && S.hari > 0 && Math.round(S.hari / 30) > 1);
            S.diAkhir = nilai('s-cr') === 'cycle_end'; S.prorata = centang('s-prorata'); S.otoIncome = bm === '';
            S.akui = bacaAkui(S);
            S.income = income(S);
        }
        S.bagi = bacaBagi();
        // Income dibagi dari nilai sewanya saja, dan server membandingkannya
        // dengan nilai yang ikut terkirim, bukan yang tersimpan sebelumnya.
        S.acuan = B.mandiri || B.ubahPeriode ? S.sewa : B.acuan;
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
        S.tetap = !B.ubahPeriode || (S.a === B.mulai && S.b === B.selesai && S.tarif === Math.round(B.tarif) && S.cara === B.tipe && S.bulanKontrak === B.bulanKontrak && S.nego === B.nego);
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
        var k = S.kode.length && S.lengkap ? [S.client, S.kode.join('|'), S.a, S.b].join('~') : '';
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
                + '&offer_id=' + B.offerId + '&trx_id=' + B.trxId + '&skp_id=' + B.id, { cache: 'no-store', credentials: 'same-origin', signal: c ? c.signal : undefined })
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
        var b = cek.data.bentrok || [], o = cek.data.dobel || [], isi = [];
        o.forEach(function (x) { isi.push(tebal('Mirip ' + esc(namaData(x)) + '.') + ' Client' + (S.paket ? ', lokasi ' + esc(x.unit) + ',' : ', lokasi,') + ' dan tanggalnya sama atau beririsan. Jangan dibuat dua kali.'); });
        if (b.length) isi.push(tebal('Sudah terisi:') + ' ' + b.map(function (x) { return (S.paket ? esc(x.unit) + ', ' : '') + esc(x.client) + ', ' + F.rentang(x.mulai, x.selesai) + ', PIC ' + esc(x.pic); }).join('<br>') + '.<br>Lanjutkan hanya kalau lokasinya memang dibagi.');
        if (isi.length) return ['kurang', isi.join('<br>')];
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
        if (S.sewa <= 0) {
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
                if (S.sewa > 0 && jml !== S.sewa) k(3, 'rincian', 'Total di rincian surat ' + rp(jml) + ', sedangkan total sewanya ' + rp(S.sewa) + '.', 'skp-rincian');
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
        } else if (S.tarif) b(B.mandiri ? 's_unit_rate' : KE_HARGA, B.mandiri || S.cara === 'monthly' ? 'Sewa per bulan' : S.cara === 'fixed' ? 'Harga seluruh sewa' : 'Harga ' + SATUAN[S.cara], rp(S.tarif), 1);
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
        } else {
            harga = [[B.mandiri || S.cara === 'monthly' ? 'Harga per bulan' : S.cara === 'fixed' ? 'Harga seluruh sewa' : 'Harga ' + (SATUAN[S.cara] || 'sewa'), S.tarif ? rp(S.tarif) : 'Tidak diisi', 'satuan'], ['Total sewa ' + lamaPendek(S), S.sewa ? rp(S.sewa) : '', 'harga'], depo,
                ['Rincian di surat', S.rincian.filter(function (x) { return x.lokasi || x.luas; }).map(function (x) { return esc(x.lokasi || 'Tanpa lokasi') + (x.luas ? ', ' + luasTeks(x.luas) : '') + (x.total ? ', ' + rp(x.total) : ''); }).join('<br>'), 'rincian']].concat(inc, [bagi]);
        }
        isi += kartu(3, FU ? 'Layanan dan harga' : 'Harga', FU ? 'fu-layanan' : KE_HARGA, harga);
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
