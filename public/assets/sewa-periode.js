/**
 * Sewa yang bulan terakhirnya tidak penuh, dirinci tiap periode. Kembarannya di
 * server: AllocationService::siklusSewa() dan clara_sewa_per_periode(). Yang
 * tampil di layar harus sama dengan income yang nanti tertulis.
 *
 *   claraPerPeriode('monthly', 19710000, 14.6, 50864508, '2027-01-14', '2027-03-31')
 *     → [19710000, 19710000, 11444508]
 *
 * null = tidak ada sisa hari, atau harga sebulannya tidak diketahui: dibagi rata.
 */
window.claraPerPeriode = function (cara, tarif, luas, total, mulai, selesai) {
    'use strict';
    function tgl(s) { var p = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || ''); return p ? new Date(+p[1], p[2] - 1, +p[3]) : null; }
    function tambah(t, n) {   // clara_tambah_bulan: 31 Jan + 1 = 28 Feb
        var akhir = new Date(t.getFullYear(), t.getMonth() + n + 1, 0);
        return new Date(akhir.getFullYear(), akhir.getMonth(), Math.min(t.getDate(), akhir.getDate()));
    }
    function hari(x, y) { return Math.round((Date.UTC(y.getFullYear(), y.getMonth(), y.getDate()) - Date.UTC(x.getFullYear(), x.getMonth(), x.getDate())) / 864e5); }

    var a = tgl(mulai), b = tgl(selesai), penuh = 0, i, x;
    if (!a || !b || b < a || !(total > 0) || (cara !== 'monthly' && cara !== 'monthly_area')) return null;
    while (penuh < 119 && hari(tambah(a, penuh + 1), b) >= -1) penuh++;
    var ekor = hari(tambah(a, penuh), b) + 1;
    if (penuh < 1 || ekor < 1) return null;
    // Siklus income melangkah dari tanggal mulainya sendiri. Sewa yang mulai
    // tanggal 29-31 bisa meloncat, dan yang begitu tetap dibagi rata.
    for (i = 1, x = a; i <= penuh; i++) {
        x = new Date(x.getFullYear(), x.getMonth() + 1, x.getDate());
        if (hari(x, tambah(a, i)) !== 0) return null;
    }

    var bagi = [30, hari(tambah(a, penuh), tambah(a, penuh + 1))], bulan = cara === 'monthly_area' ? tarif * luas : tarif, sebulan = 0, sisa, kira, r;
    if (bulan > 0) {
        sisa = total - penuh * bulan;
        for (i = 0; i < 2 && !sebulan; i++) if (Math.abs(sisa - bulan * ekor / bagi[i]) <= Math.max(1, bulan * 0.0005)) sebulan = Math.round(bulan);
    }
    kira = bulan > 0 ? total / (bulan * (penuh + ekor / 30)) : 0;
    if (!sebulan && !(kira > 0.5 && kira < 2)) {
        for (i = 0; i < 2 && !sebulan; i++) {
            x = total / (penuh + ekor / bagi[i]); r = Math.round(x / 1000) * 1000;
            if (x >= 1000 && Math.abs(x - r) < 1) sebulan = r;
        }
    }
    if (!sebulan || total - penuh * sebulan <= 0) return null;
    var out = [];
    for (i = 0; i < penuh; i++) out.push(sebulan);
    out.push(Math.round(total - penuh * sebulan));
    return out;
};
