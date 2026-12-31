/**
 * Kotak harga di formulir Transaksi (baru dan Edit), pasangan _trx_kotak_harga().
 *
 * Satuan dipilih, harganya diketik, totalnya terhitung sendiri beserta rincian
 * tiap periodenya. Hitungannya kembaran clara_nilai_trx() di transactions.php: yang
 * tampil di sini harus sama dengan yang tersimpan.
 *
 * Dimuat SEBELUM skrip formulirnya, karena fillMaster() memanggil claraSetRate()
 * saat halaman masih dibaca. Tabel pembagian per bulan (spread-table.js) baru ada
 * di kaki halaman, jadi hitungan pertamanya menunggu DOMContentLoaded.
 */
(function (w, d) {
    'use strict';
    var kotak = d.getElementById('hrg');
    if (!kotak) return;

    var LABEL = {
        daily_area: 'Harga sewa per m² per hari', monthly_area: 'Harga sewa per m² per bulan',
        daily_slot: 'Harga sewa per slot per hari', daily_point: 'Harga sewa per titik per hari',
        monthly: 'Harga sewa per bulan', fixed: 'Harga untuk seluruh sewa'
    };
    var BLN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    var modul = kotak.getAttribute('data-modul');
    var simpan = JSON.parse(kotak.getAttribute('data-simpan') || 'null');   // baris tersimpan, hanya di Edit
    var cara = d.getElementById('pricing_type'), form = kotak.closest('form');

    function el(n) { return form.querySelector('[name="' + n + '"]'); }
    function isi(n) { var e = el(n); return e ? String(e.value || '') : ''; }
    function num(n) { return parseFloat(isi(n)) || 0; }
    function rb(n) { return Math.round(n).toLocaleString('id-ID'); }
    function rp(n) { return 'Rp ' + rb(n); }

    // ── Tanggal ──────────────────────────────────────────────────────────
    function tgl(s) { var p = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s); return p ? new Date(+p[1], p[2] - 1, +p[3]) : null; }
    function geser(t, n) { return new Date(t.getFullYear(), t.getMonth(), t.getDate() + n); }
    function hari(a, b) { return Math.round((Date.UTC(b.getFullYear(), b.getMonth(), b.getDate()) - Date.UTC(a.getFullYear(), a.getMonth(), a.getDate())) / 864e5) + 1; }
    /** Tambah n bulan tanpa meloncat: 31 Jan + 1 = 28 Feb (clara_tambah_bulan). */
    function tambahBulan(t, n) {
        var akhir = new Date(t.getFullYear(), t.getMonth() + n + 1, 0);
        return new Date(akhir.getFullYear(), akhir.getMonth(), Math.min(t.getDate(), akhir.getDate()));
    }
    function rentang(a, b) {
        var th = a.getFullYear() !== b.getFullYear(), bl = th || a.getMonth() !== b.getMonth();
        return (+a === +b ? '' : a.getDate() + (bl ? ' ' + BLN[a.getMonth()] : '') + (th ? ' ' + a.getFullYear() : '') + ' – ')
            + b.getDate() + ' ' + BLN[b.getMonth()] + ' ' + b.getFullYear();
    }

    // ── Hitungan ─────────────────────────────────────────────────────────
    /** Sewa bulanan: [{dari, sampai, hari, penuh, nilai}] menurut modulnya. */
    function periodeBulanan(a, b, sebulan, bulanKontrak) {
        var out = [], k, x, y, z, n = hari(a, b);
        // Gudang, media, dan kontrak berjumlah bulan: AllocationService::monthlyCycles().
        if (modul !== 'cl' || bulanKontrak > 0) {
            for (x = a, k = bulanKontrak > 0 ? bulanKontrak : 120; x <= b && k > 0; k--, x = geser(y, 1)) {
                z = geser(new Date(x.getFullYear(), x.getMonth() + 1, x.getDate()), -1);
                y = z > b ? b : z;
                out.push({ dari: x, sampai: y, hari: hari(x, y), penuh: +y === +z, nilai: bulanKontrak > 0 ? sebulan : sebulan * (hari(x, y) / hari(x, z)) });
            }
            return out;
        }
        // Exhibition: bulan dari tanggal ke tanggal, sisa harinya dibagi 30 (clara_nilai_sewa).
        for (k = 0; k < 240 && geser(tambahBulan(a, k + 1), -1) <= b; k++) {
            x = tambahBulan(a, k); y = geser(tambahBulan(a, k + 1), -1); n -= hari(x, y);
            out.push({ dari: x, sampai: y, hari: hari(x, y), penuh: true, nilai: sebulan });
        }
        if (n > 0) out.push({ dari: tambahBulan(a, k), sampai: b, hari: n, penuh: false,
                              nilai: Math.round(sebulan * (k + Math.min(n, 30) / 30)) - k * sebulan });
        return out;
    }
    /** Bulan kalender, sisa harinya menurut hari bulan itu (monthlyCalendarAllocations). */
    function periodeKalender(a, b, sebulan) {
        var out = [], x = a, y, akhir;
        while (x <= b) {
            akhir = new Date(x.getFullYear(), x.getMonth() + 1, 0); y = akhir > b ? b : akhir;
            var h = hari(x, y), penuh = h === akhir.getDate();
            out.push({ dari: x, sampai: y, hari: h, penuh: penuh, nilai: penuh ? sebulan : Math.round(sebulan * h / akhir.getDate()) });
            x = geser(y, 1);
        }
        return out;
    }
    function hitung() {
        var S = { cara: cara.value, harga: num('unit_rate'), nego: num('override_amount'), luas: num('area_sqm'),
                  a: tgl(isi('start_date')), b: tgl(isi('end_date') || isi('start_date')), slot: 1, baris: [], total: 0 };
        var bungkus = d.getElementById('slots_wrap');
        if (bungkus && bungkus.style.display !== 'none') S.slot = Math.max(1, num('slots'));
        S.balik = !!(S.a && S.b && S.b < S.a); S.lengkap = !!(S.a && S.b && !S.balik);
        S.hari = S.lengkap ? hari(S.a, S.b) : 0;
        S.bulanan = S.cara === 'monthly' || S.cara === 'monthly_area';

        var dariHarga = 0;
        if (S.cara === 'fixed') dariHarga = S.harga;
        else if (S.bulanan && S.lengkap) {
            S.sebulan = S.harga * (S.cara === 'monthly_area' ? Math.max(1, S.luas) : 1);
            S.baris = kotak.getAttribute('data-prorata') === '1' ? periodeKalender(S.a, S.b, S.sebulan) : periodeBulanan(S.a, S.b, S.sebulan, bulanKontrak());
            dariHarga = Math.round(S.baris.reduce(function (n, x) { return n + x.nilai; }, 0));
        } else if (S.lengkap) {
            // Dibulatkan per bulan kalender, sama dengan alokasinya.
            S.kali = S.cara === 'daily_area' ? Math.max(1, S.luas) : S.cara === 'daily_slot' ? S.slot : 1;
            for (var x = S.a; x <= S.b;) {
                var y = new Date(x.getFullYear(), x.getMonth() + 1, 0); if (y > S.b) y = S.b;
                dariHarga += Math.round(hari(x, y) * S.harga * S.kali); x = geser(y, 1);
            }
        }
        S.hitungan = dariHarga;
        // Tidak ada yang disentuh: nilainya tetap yang tersimpan, walau hitungannya kini lain.
        S.tetap = !S.nego && !!simpan && !simpan.nego && utuh() && Math.abs(simpan.total - dariHarga) >= 1;
        S.total = S.nego || (S.tetap ? simpan.total : dariHarga);
        return S;
    }
    /** Isian yang menentukan nilai masih sama dengan yang tersimpan (clara_nilai_trx). */
    function utuh() {
        return simpan.a === isi('start_date') && simpan.b === (isi('end_date') || isi('start_date')) && simpan.cara === cara.value
            && Math.abs(simpan.harga - num('unit_rate')) < 0.005 && Math.abs(simpan.luas - num('area_sqm')) < 0.005
            && (!el('slots') || Math.abs(simpan.slot - num('slots')) < 0.005);
    }
    /** Jumlah bulan kontrak hanya berlaku selama tanggalnya tidak diganti. */
    function bulanKontrak() {
        return simpan && simpan.bulan && simpan.a === isi('start_date') && simpan.b === isi('end_date') ? simpan.bulan : 0;
    }

    // ── Tampilan ─────────────────────────────────────────────────────────
    function lama(S) {
        var p = S.baris.filter(function (x) { return x.penuh; }).length, sisa = S.baris.filter(function (x) { return !x.penuh; });
        if (!S.baris.length) return S.hari + ' hari';
        return (p ? p + ' bulan' : '') + (sisa.length ? (p ? ' ' : '') + sisa.reduce(function (n, x) { return n + x.hari; }, 0) + ' hari' : '');
    }
    function tulis(id, teks) { var e = d.getElementById(id); if (e && e.textContent !== teks) e.textContent = teks; }
    function rinci(S) {
        var t = d.getElementById('hrg-rinci'), baris = [];
        if (!S.nego && !S.tetap && S.bulanan && S.harga > 0 && S.baris.length > 1) {
            var penuh = S.baris.filter(function (x) { return x.penuh; }), sisa = S.baris.filter(function (x) { return !x.penuh; });
            if (penuh.length > 6) {
                baris.push([rentang(penuh[0].dari, penuh[penuh.length - 1].sampai) + ' (' + penuh.length + ' bulan × ' + rp(S.sebulan) + ')', penuh.length * S.sebulan]);
                S.baris = sisa;
            }
            S.baris.forEach(function (x) { baris.push([rentang(x.dari, x.sampai) + (x.penuh ? '' : ' (prorate ' + x.hari + ' hari)'), x.nilai]); });
        }
        t.textContent = '';
        baris.forEach(function (x) {
            var tr = t.insertRow(); tr.insertCell().textContent = x[0]; tr.insertCell().textContent = rp(x[1]);
        });
        t.hidden = !baris.length;
    }
    function segar() {
        var S = hitung();
        tulis('lb-harga', LABEL[S.cara] || 'Harga sewa');
        var kurang = [];
        if (!S.lengkap && S.cara !== 'fixed') kurang.push('tanggal');
        if (/area/.test(S.cara) && !S.luas) kurang.push('luas');
        if (!S.harga) kurang.push('harga');
        var ada = S.total > 0 && (S.nego > 0 || S.tetap || !kurang.length);
        // Mengosongkan harga di Edit tidak boleh diam-diam menjadikan kontraknya nol.
        harga.setCustomValidity(simpan && simpan.total > 0 && !ada ? 'Isi dulu ' + (kurang.join(' dan ') || 'harga') + 'nya. Nilai transaksi ini tidak boleh menjadi nol.' : '');
        kotak.classList.toggle('ada', ada);
        tulis('kalkulasi-nilai', ada ? rp(S.total) : '–');
        var penuh = S.baris.filter(function (x) { return x.penuh; }).length;
        tulis('kalkulasi-hari', S.nego > 0 && penuh > 1 && Math.abs(S.nego - S.sebulan) < 1
            ? 'Harga negonya sama dengan harga sebulan, padahal sewanya ' + lama(S) + '. Kosongkan kalau tidak ada nego.'
            : S.nego > 0
            ? 'Memakai harga nego' + (S.lengkap ? ' untuk ' + lama(S) : '') + '.' + (S.hitungan > 0 && !kurang.length && Math.abs(S.hitungan - S.nego) >= 1 ? ' Menurut hitungan harga: ' + rp(S.hitungan) + '.' : '')
            : S.tetap && S.total > 0 ? 'Nilai yang tersimpan. Dihitung ulang kalau harga, luas, atau tanggalnya diganti.'
            : S.balik ? 'Tanggal selesainya lebih awal dari tanggal mulai.'
            : kurang.length ? 'Isi ' + kurang.join(' dan ') + 'nya dulu supaya totalnya terhitung.'
            : S.cara === 'fixed' ? 'Satu nilai untuk seluruh masa sewa.'
            : S.bulanan ? lama(S) + ' × ' + rp(S.sebulan) + (S.cara === 'monthly_area' ? ' (' + S.luas.toLocaleString('id-ID') + ' m² × ' + rp(S.harga) + ')' : '')
            : S.hari + ' hari × ' + (S.cara === 'daily_area' ? S.luas.toLocaleString('id-ID') + ' m² × ' : S.slot > 1 && S.cara === 'daily_slot' ? S.slot + ' slot × ' : '') + rp(S.harga));
        rinci(S);
        sebar(S);
    }
    /** Tabel pembagian income per bulan (spread-table.js). */
    function sebar(S) {
        var pilih = d.getElementById('recognition_month'), t = d.getElementById('kalkulasi-spread');
        if (!t || typeof w.renderSpreadTable !== 'function') return;
        var a = isi('start_date'), b = isi('end_date') || a, khusus = Object.keys(w.spreadOverrides || {}).length > 0;
        if (!pilih || pilih.value !== 'spread' || !S.lengkap || !(S.total > 0) || (a.slice(0, 7) === b.slice(0, 7) && !khusus)) { t.style.display = 'none'; return; }
        w.spreadBaseStart = a; w.spreadBaseEnd = b; w.spreadBasePricing = S.cara;
        w.spreadBaseCycle = isi('cycle_recognition') || 'cycle_start'; w.spreadBaseTotal = S.total;
        w.spreadBasePer = kotak.getAttribute('data-prorata') === '1' ? null : w.claraPerPeriode(S.cara, S.harga, S.luas, S.total, a, b);
        w.renderSpreadTable();
    }
    var nanti = 0;
    function jadwal() { clearTimeout(nanti); nanti = setTimeout(segar, 0); }

    // ── Kotak rupiah ─────────────────────────────────────────────────────
    // Yang terkirim ada di kotak tersembunyinya. Ia hanya ditulis ulang bila
    // tulisannya memang diubah orang: harga 7.000.000,01 yang tidak disentuh dulu
    // terkirim sebagai 700.000.001 karena komanya ikut dibuang.
    function pasang(f, n) {
        var h = f.parentNode.parentNode.querySelector('.override-val');
        n = parseFloat(n) || 0; h.value = n > 0 ? String(n) : ''; f.value = n > 0 ? rb(n) : ''; f.dataset.tampil = f.value;
    }
    function baca(f) {
        if (f.value === f.dataset.tampil) return;
        var kanan = f.value.length - (f.selectionStart || 0), raw = f.value.replace(/,\d{1,2}$/, '').replace(/\D/g, '').replace(/^0+/, '');
        pasang(f, raw);
        if (d.activeElement === f) try { var p = Math.max(0, f.value.length - kanan); f.setSelectionRange(p, p); } catch (e) {}
    }
    var harga = d.getElementById('harga_fmt'), nego = d.getElementById('nego_fmt');
    [harga, nego].forEach(function (f) {
        pasang(f, f.parentNode.parentNode.querySelector('.override-val').value);
        f.addEventListener('input', function () { baca(f); jadwal(); });
    });
    form.addEventListener('submit', function () { baca(harga); baca(nego); }, true);

    // Harga berlaku untuk satuannya sendiri. Ganti satuan sebelum harganya diketik
    // mengosongkannya; kembali ke satuan semula, harganya kembali.
    var asal = { cara: cara.value, harga: num('unit_rate') }, diketik = false;
    harga.addEventListener('input', function () { diketik = harga.value !== ''; });
    cara.addEventListener('change', function () {
        if (!diketik) pasang(harga, cara.value === asal.cara ? asal.harga : 0);
        jadwal();
    });
    /** Harga bawaan unit atau kontrak lama. false = harga yang sudah ada dipertahankan, satuannya juga. */
    w.claraSetRate = function (n, satuan) {
        if (diketik || (simpan && simpan.harga > 0)) return false;
        asal = { cara: satuan, harga: parseFloat(n) || 0 };
        pasang(harga, n); jadwal();
        return true;
    };
    w.kalkulasiTotal = segar;

    ['area_sqm', 'slots', 'start_date', 'end_date', 'recognition_month', 'cycle_recognition'].forEach(function (n) {
        var e = el(n); if (e) { e.addEventListener('input', jadwal); e.addEventListener('change', jadwal); }
    });
    var unit = d.getElementById('master_code'); if (unit) unit.addEventListener('change', jadwal);
    if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', segar); else segar();
})(window, document);
