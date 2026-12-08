/**
 * Penempatan daftar saran (dropdown) yang memakai position:fixed.
 *
 * Sebelumnya daftarnya selalu ditaruh tepat di bawah kotak ketik tanpa memeriksa
 * sisa ruang layar. Di layar pendek — laptop, jendela yang tidak dimaksimalkan —
 * bagian bawah daftarnya jatuh di luar jendela: tidak terlihat dan tidak bisa
 * digulir, karena daftarnya melayang (fixed) dan halaman di belakangnya tidak
 * ikut bergerak. Akibatnya daftar unit tampak "terpotong" di tengah — satu orang
 * melihat sampai FF-014, yang lain mentok di FF-009 pada data yang sama persis.
 *
 * Sekarang tingginya dibatasi oleh ruang yang benar-benar ada, dan daftarnya
 * pindah ke ATAS kotak ketik bila ruang di bawah terlalu sempit.
 */
(function (w, d) {
    'use strict';

    var JARAK = 2;      // jarak daftar ke kotak ketik
    var TEPI  = 8;      // sisa napas ke tepi jendela
    var MIN   = 120;    // di bawah ini daftar tidak lagi layak dibaca

    w.claraPosDrop = function (src, dd, tinggiMaks) {
        if (!src || !dd) return;

        var r       = src.getBoundingClientRect();
        var layar   = w.innerHeight || d.documentElement.clientHeight;
        var bawah   = layar - r.bottom - JARAK - TEPI;
        var atas    = r.top - JARAK - TEPI;
        var diminta = tinggiMaks || parseInt(dd.dataset.tinggiMaks || '0', 10) || 260;

        // Ruang di bawah dipakai selama masih layak; kalau tidak, pilih sisi
        // yang lebih lapang. Daftar pendek tidak perlu dipindah ke atas.
        var keAtas = bawah < Math.min(diminta, MIN) && atas > bawah;
        var ruang  = Math.max(MIN, keAtas ? atas : bawah);
        var tinggi = Math.min(diminta, ruang);

        dd.style.maxHeight = tinggi + 'px';
        dd.style.overflowY = 'auto';
        dd.style.left      = r.left + 'px';
        dd.style.width     = r.width + 'px';
        dd.style.top       = (keAtas ? Math.max(TEPI, r.top - JARAK - tinggi) : r.bottom + JARAK) + 'px';
    };
})(window, document);

/**
 * Batas jumlah baris saran, dengan sisanya DIKATAKAN.
 *
 * Daftar unit dulu dipotong diam-diam di baris ke-80 padahal Pentacity punya
 * 115 unit aktif: membuka kotaknya tidak pernah menampilkan semuanya, dan
 * satu-satunya cara memunculkan sisanya adalah menebak kata kunci — persis
 * keluhan "harus ketik ff dulu baru muncul semua". Pemotongan yang tak terlihat
 * seperti itu terbaca sebagai "memang cuma segitu unitnya".
 *
 * Sekarang batasnya jauh lebih longgar, dan ketika benar-benar terpotong
 * daftarnya memberi tahu berapa yang belum tampil.
 */
(function (w, d) {
    'use strict';

    w.claraBatasSaran = function (dd, jumlah, batas) {
        if (!dd || jumlah <= batas) return;
        var sisa = jumlah - batas;
        var n = d.createElement('div');
        n.style.cssText = 'padding:9px 14px;font-size:12px;color:#92400e;background:#fffbeb;'
            + 'border-top:1px solid #fcd34d;position:sticky;bottom:0';
        n.textContent = '+' + sisa + ' lainnya belum ditampilkan — ketik untuk menyaring.';
        dd.appendChild(n);
    };
})(window, document);
