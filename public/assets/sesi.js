/*
 * sesi.js — sesi login yang berakhir tidak boleh menghapus isian.
 *
 * Dulu tab yang didiamkan 30 menit membuka ?r=logout: isiannya hilang, dan
 * seluruh tab lain yang masih dipakai ikut keluar. Sekarang tab yang diam
 * bertanya dulu ke server. Kalau sesinya memang berakhir selagi ada isian,
 * orangnya masuk lagi di tempat lalu pengirimannya dilanjutkan.
 */
(function (w, d) {
    'use strict';
    var diri = d.currentScript; if (!diri || !w.fetch) return;
    var AKUN = diri.dataset.akun, EMAIL = diri.dataset.email || '', LAMA = (+diri.dataset.detik || 1800) * 1000, INGAT = 120000;
    var akhir = Date.now(), dicoba = akhir, basi = false, mati = false, sentuh = false, kotor = false, menahan = false, lolos = false;
    var jam, detak, tirai = null, masuk = null;
    // Properti tempat halaman ini dibuka; pemeriksaan di latar menyebutkannya.
    w.claraProp = diri.dataset.prop || '';

    function kotorkah() { return kotor || !!(w.claraKotor && w.claraKotor()); }
    function berCsrf(f) { return !!f && (f.getAttribute('method') || '').toLowerCase() === 'post' && !!f.querySelector('input[name="_csrf"]'); }

    /** intip: hanya melihat sisa waktunya, tidak memperpanjang sesi.
        Gagalnya: 'sesi' berakhir, 'akun' berganti orang, 'putus' internet, 'server' lainnya. */
    function tanya(intip) {
        var batas = w.AbortController ? new AbortController() : null, lambat = false;
        var habis = setTimeout(function () { lambat = true; if (batas) batas.abort(); }, 8000);
        return fetch('?r=sesi_cek' + (intip ? '&intip=1' : ''), { cache: 'no-store', credentials: 'same-origin', redirect: 'manual', signal: batas ? batas.signal : undefined })
            .then(function (r) {
                // Dialihkan ke halaman masuk. Tidak diikuti, supaya keterangannya masih
                // ada saat orangnya sendiri yang membuka halaman itu.
                if (r.type === 'opaqueredirect') throw 'sesi';
                if (!r.ok) throw 'server';
                return r.json();
            }, function () { throw lambat ? 'server' : 'putus'; })
            .then(function (j) {
                clearTimeout(habis);
                if (String(j.akun) !== AKUN) throw 'akun';
                return j;
            }, function (e) { clearTimeout(habis); throw typeof e === 'string' ? e : 'server'; });
    }

    function hidup(j) {
        akhir = Date.now(); basi = mati = false;
        // Masuk lagi berarti token baru. Bagian belakangnya (properti tempat
        // formulir ini dibuka) dibiarkan.
        d.querySelectorAll('input[name="_csrf"]').forEach(function (x) {
            var p = x.value.split('.');
            if (p[0] !== j.csrf) x.value = j.csrf + (p[1] ? '.' + p[1] : '');
        });
        jadwal(j.sisa * 1000);
        return true;
    }
    function jadwal(sisa) {
        clearTimeout(jam);
        if (tirai) tirai.tutup();
        jam = setTimeout(periksa, Math.max(0, sisa - INGAT));
    }
    /** Tab ini diam, tetapi tab lain mungkin sedang dipakai: server yang tahu. */
    function periksa() {
        tanya(true).then(function (j) {
            if (j.sisa * 1000 > INGAT + 1000) hidup(j); else ingatkan(j.sisa);
        }, function (e) {
            if (e === 'sesi' || e === 'akun') return berakhir(e);
            clearTimeout(jam); jam = setTimeout(periksa, 60000);
        });
    }
    function berakhir(sebab) {
        mati = true;
        if (kotorkah()) return masukLagi(sebab);
        w.claraSesiHabis = true;
        w.location.href = sebab === 'akun' ? '?r=dashboard' : '?r=login';
        return Promise.resolve(false);
    }

    /** Ditutup lewat .tutup(), bukan menunggu peristiwa 'close': peramban
        menundanya selama tab ini tertutup tab lain. */
    function kotak(isi, saatTutup) {
        var k = d.createElement('dialog');
        k.className = 'dft-dialog'; k.innerHTML = isi;
        k.tutup = function () {
            if (!k.isConnected) return;
            if (k.open) k.close();
            k.remove(); saatTutup();
        };
        k.addEventListener('close', k.tutup);
        d.body.appendChild(k); k.showModal();
        return k;
    }
    function ingatkan(sisa) {
        if (tirai || masuk) return;
        if (!w.HTMLDialogElement) { jam = setTimeout(periksa, (sisa + 2) * 1000); return; }
        var habis = Date.now() + sisa * 1000;
        tirai = kotak('<h3>Sesi hampir berakhir</h3><p>CLARA akan keluar sendiri dalam <b data-d></b> detik.</p>'
            + '<p class="dft-info merah" role="alert"></p><footer><button type="button">Tetap masuk</button></footer>', function () { tirai = null; clearInterval(detak); });
        var b = tirai.querySelector('[data-d]');
        function hitung() {
            var s = Math.round((habis - Date.now()) / 1000); b.textContent = Math.max(0, s);
            if (s < -1) { tirai.tutup(); periksa(); }
        }
        hitung(); detak = setInterval(hitung, 1000);
        function tetap() {
            tanya(false).then(hidup, function (e) {
                if (!tirai) return;
                if (e === 'sesi' || e === 'akun') { tirai.tutup(); berakhir(e); }
                else tirai.querySelector('.dft-info').textContent = 'Internet terputus. Coba tekan lagi sebentar.';
            });
        }
        tirai.querySelector('button').addEventListener('click', tetap);
        tirai.addEventListener('cancel', function (e) { e.preventDefault(); tetap(); });
    }

    /** Janji: true bila sudah masuk lagi dengan akun yang sama. */
    function masukLagi(sebab) {
        if (masuk) return masuk;
        if (!w.HTMLDialogElement) {
            w.alert('Sesi Anda sudah berakhir. Isian di layar ini masih ada.\n\nBuka CLARA di tab lain, masuk lagi, lalu kirim ulang dari tab ini.');
            return Promise.resolve(false);
        }
        masuk = new Promise(function (selesai) {
            var berhasil = false;
            if (tirai) tirai.tutup();
            var k = kotak('<form novalidate><h3>Masuk lagi untuk melanjutkan</h3><p>'
                + (sebab === 'akun' ? 'CLARA sekarang terbuka dengan akun lain, sedangkan isian ini milik akun di bawah.' : 'Sesi Anda berakhir karena lama tidak dipakai.')
                + ' Isian di layar ini masih utuh.</p>'
                + '<label for="sesi-email" style="margin-top:16px">Email</label><input id="sesi-email" type="email" autocomplete="username" readonly>'
                + '<label for="sesi-sandi" style="margin-top:12px">Kata sandi</label><input id="sesi-sandi" type="password" autocomplete="current-password">'
                + '<p class="dft-info merah" role="alert" style="margin:12px 0 0"></p>'
                + '<footer><button type="button" class="btn light">Nanti</button><button type="submit">Masuk</button></footer></form>',
                function () { masuk = null; w.removeEventListener('focus', cek); selesai(berhasil); });
            var f = k.querySelector('form'), sandi = k.querySelector('#sesi-sandi'), psn = k.querySelector('.dft-info'), ok = k.querySelector('[type=submit]');
            k.querySelector('#sesi-email').value = EMAIL; sandi.focus();
            function beres(j) { hidup(j); berhasil = true; k.tutup(); }
            // Sudah masuk lewat tab lain: tidak perlu mengetik kata sandi lagi.
            function cek() { tanya(true).then(beres, function () { }); }
            w.addEventListener('focus', cek);
            k.querySelector('.light').addEventListener('click', k.tutup);
            f.addEventListener('submit', function (e) {
                e.preventDefault(); if (ok.disabled) return;
                if (!sandi.value) { psn.textContent = 'Isi kata sandinya dulu.'; sandi.focus(); return; }
                ok.disabled = true; psn.textContent = '';
                fetch('?r=login', { cache: 'no-store', credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (h) {
                    var m = /name="_csrf" value="([^"]+)"/.exec(h), b = new FormData();
                    b.append('_csrf', m ? m[1] : ''); b.append('email', EMAIL); b.append('password', sandi.value);
                    return fetch('?r=login', { method: 'POST', body: b, credentials: 'same-origin', headers: { 'X-Login-Ajax': '1', 'X-Login-Pesan': '1', 'Accept': 'application/json' } });
                }).then(function (r) { return r.json(); }).then(function (j) {
                    if (!j.ok) throw j.pesan || 'Belum berhasil masuk. Periksa kata sandinya.';
                    return tanya(false).then(beres, function () { throw 'Buka CLARA di tab baru dan selesaikan masuknya di sana, lalu kembali ke tab ini.'; });
                }).catch(function (e) {
                    ok.disabled = false; psn.textContent = typeof e === 'string' ? e : 'Internet terputus. Coba lagi sebentar.';
                    sandi.value = ''; sandi.focus();
                });
            });
        });
        return masuk;
    }
    function putus() {
        if (!w.HTMLDialogElement) return Promise.resolve(w.confirm('Internet terputus. Isian Anda masih ada di layar ini.\n\nCoba kirim lagi?'));
        return new Promise(function (selesai) {
            var ya = false, k = kotak('<h3>Internet terputus</h3><p>Isian Anda masih ada di layar ini dan belum terkirim.</p>'
                + '<footer><button type="button" class="btn light">Tutup</button><button type="button" data-ya>Coba lagi</button></footer>', function () { selesai(ya); });
            k.querySelector('.light').addEventListener('click', k.tutup);
            var b = k.querySelector('[data-ya]'); b.focus();
            b.addEventListener('click', function () { ya = true; k.tutup(); });
        });
    }
    function pastikan() {
        return tanya(false).then(hidup, function (e) {
            if (e === 'server') return true;      // jawaban yang tidak dikenal jangan sampai menghalangi pengiriman
            if (e === 'putus') return putus().then(function (ya) { return ya ? pastikan() : false; });
            mati = true; return masukLagi(e);
        });
    }

    // Sesi diperpanjang selama formulirnya memang sedang diisi. Pemilih tanggal
    // dan daftar pilihan mengubah isian lewat skrip, jadi yang dipegang: orangnya
    // sudah menyentuh halaman ini, bukan sekadar penyiapan saat halaman dibuka.
    ['pointerdown', 'keydown'].forEach(function (n) { d.addEventListener(n, function (e) { if (e.isTrusted) sentuh = true; }, true); });
    function ketik(e) {
        if (!sentuh || !berCsrf(e.target.form)) return;
        kotor = true;
        if (mati || Date.now() - dicoba < 300000) return;
        dicoba = Date.now();
        tanya(false).then(hidup, function (x) { basi = true; if (x === 'sesi' || x === 'akun') berakhir(x); });
    }
    d.addEventListener('input', ketik, true); d.addEventListener('change', ketik, true);

    // Kembali dari tab lain: di sana orangnya bisa saja sudah keluar atau berganti akun.
    function kembali() {
        if (d.visibilityState === 'hidden') return;
        basi = true;
        if (!masuk && !mati && Date.now() - akhir > LAMA - INGAT) periksa();
    }
    w.addEventListener('focus', kembali); d.addEventListener('visibilitychange', kembali); w.addEventListener('pageshow', function (e) { if (e.persisted) kembali(); });

    /* Pengiriman ditahan sebentar hanya bila sesinya patut diragukan: baru
       kembali dari tab lain, sudah lama tidak menyentuh server, atau internet
       terputus. Selain itu formulirnya terkirim seperti biasa. */
    d.addEventListener('submit', function (e) {
        var f = e.target, t = e.submitter || null;
        if (lolos) { lolos = false; return; }
        if (!f.requestSubmit || !berCsrf(f)) return;
        var tab = (t && t.getAttribute('formtarget')) || f.getAttribute('target');
        if (tab && tab !== '_self') return;
        if (!mati && !basi && w.navigator.onLine !== false && Date.now() - akhir < 600000) return;
        e.preventDefault(); e.stopImmediatePropagation();
        if (menahan) return;
        menahan = true;
        var konf = f.dataset.konfOk;            // sudah dikonfirmasi: jangan ditanya dua kali
        pastikan().then(function (boleh) {
            menahan = false;
            if (!boleh) return;
            var pasang = konf && !f.dataset.konfOk;
            if (pasang) f.dataset.konfOk = konf;
            lolos = true;
            try { f.requestSubmit(t || undefined); } finally { lolos = false; if (pasang) delete f.dataset.konfOk; }
        });
    }, true);

    jam = setTimeout(periksa, LAMA - INGAT);
})(window, document);
