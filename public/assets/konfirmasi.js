/**
 * Konfirmasi sebelum dokumen dikirim: ringkasan isian yang paling sering jadi
 * alasan dokumen dihapus atau ditolak, dengan tanda pada yang janggal.
 *
 * Satu berkas untuk semua formulir (Penawaran, SKP, SKS, FU, Transaksi,
 * Perpanjangan, Permintaan Kontrak). Formulirnya dikenali dari action-nya.
 * Tidak menghitung ulang harga dan tidak menggantikan pemeriksaan server.
 */
(function () {
    'use strict';
    var JENIS = {
        offer_save: 'penawaran', skp_save: 'dokumen', transaction_save: 'transaksi',
        transaction_update: 'transaksi', transaction_renew_group: 'perpanjang', contract_request_save: 'kontrak'
    };
    var BULAN = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function rp(n) { return 'Rp ' + Math.round(n || 0).toLocaleString('id-ID'); }
    /** Rupiah dari kotak berformat ("7.500.000") maupun angka murni ("7500000.00"). */
    function uang(v) {
        v = String(v == null ? '' : v).trim();
        if (/^\d+\.\d{1,2}$/.test(v)) return parseFloat(v) || 0;
        return parseInt(v.replace(/,\d*$/, '').replace(/\D/g, ''), 10) || 0;
    }
    function tgl(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
        return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
    }
    function tglTeks(s) { var d = tgl(s); return d ? d.getDate() + ' ' + BULAN[d.getMonth()] + ' ' + d.getFullYear() : '-'; }
    function bulanTeks(s) { var d = tgl(s); return d ? BULAN[d.getMonth()] + ' ' + d.getFullYear() : '-'; }
    function hari(a, b) { a = tgl(a); b = tgl(b); return a && b ? Math.round((b - a) / 864e5) + 1 : 0; }
    function lintasBulan(a, b) { return !!a && !!b && a.slice(0, 7) !== b.slice(0, 7); }

    function ringkas(form, jenis) {
        var tetap = {};
        try { tetap = JSON.parse(form.getAttribute('data-konf') || '{}') || {}; } catch (e) { tetap = {}; }
        var baris = [];
        function el(n) { return form.querySelector('[name="' + n + '"]'); }
        function nilai(n) { var e = el(n); return e ? String(e.value || '').trim() : ''; }
        function cek(n) { var e = form.querySelector('input[type="checkbox"][name="' + n + '"]'); return !!e && e.checked; }
        function pilih(n) {
            var e = el(n);
            return e && e.tagName === 'SELECT' && e.selectedIndex >= 0 && e.value !== ''
                ? e.options[e.selectedIndex].textContent.trim() : '';
        }
        function teks(id) { var e = document.getElementById(id); return e ? String(e.value || '').trim() : ''; }
        /** tanda: '' wajar, 'cek' perlu dilihat, 'salah' hampir pasti keliru. */
        function tambah(kat, label, isi, tanda, pesan, ke) {
            baris.push({ kat: kat, label: label, isi: isi || '-', tanda: tanda || '', pesan: pesan || '', ke: ke || null });
        }
        function periode(a, b, ke) {
            var h = hari(a, b), t = '', p = '', kini = new Date();
            var d = tgl(a);
            if (!d || !tgl(b)) { t = 'salah'; p = 'Tanggalnya belum lengkap.'; }
            else if (h < 1) { t = 'salah'; p = 'Tanggal selesai mendahului tanggal mulai.'; }
            else if (Math.abs(d - kini) > 300 * 864e5) { t = 'salah'; p = 'Mulainya jauh dari hari ini. Periksa tahunnya.'; }
            else if (!(+nilai('id') > 0 && jenis === 'transaksi') && d < new Date(kini.getFullYear(), kini.getMonth(), kini.getDate())) { t = 'cek'; p = 'Tanggal mulainya sudah lewat.'; }
            tambah('periode', 'Masa sewa', tglTeks(a) + ' s/d ' + tglTeks(b) + (h > 0 ? ' (' + h + ' hari)' : ''), t, p, ke);
        }
        function income(metode, siklusAkhir, a, b, ke, bulanan) {
            var h = hari(a, b), isi, t = '', p = '';
            if (!lintasBulan(a, b)) isi = 'Seluruhnya di ' + bulanTeks(a);
            else if (metode === 'spread' || (metode === '' && h > 31)) isi = 'Dibagi per bulan, ' + bulanTeks(a) + ' s/d ' + bulanTeks(b);
            else if (h > 31 && bulanan) isi = 'Per siklus, di bulan ' + (siklusAkhir ? 'akhir' : 'awal') + ' tiap siklus';
            else isi = 'Seluruhnya di ' + bulanTeks(siklusAkhir ? b : a);
            if (lintasBulan(a, b)) { t = 'cek'; p = 'Sewanya melewati pergantian bulan. Pastikan bulan income-nya sudah benar.'; }
            tambah('income', 'Income diakui', isi, t, p, ke);
        }
        function client(nama, id, kontak, ke) {
            var t = '', p = '';
            if (!id) { t = 'salah'; p = 'Client belum dipilih dari daftar.'; }
            else if (!kontak) { t = 'cek'; p = 'Penanggung jawab belum diisi.'; }
            tambah('client', 'Client', nama + (kontak ? ', PJ ' + kontak : ''), t, p, ke);
        }
        function deposit(n, lunas, ke) {
            tambah('deposit', 'Security Deposit', n > 0 ? rp(n) + (lunas ? ' (sudah dibayar)' : '') : 'Tidak ada',
                n > 0 ? '' : 'cek', n > 0 ? '' : 'Deposit kosong. Pastikan memang tidak dikenakan.', ke);
        }
        function listrik(ke) {
            var on = cek('electricity_flag'), bln = uang(nilai('electricity_monthly')) || uang(teks('listrik_fmt')) || uang(teks('skp_listrik_tarif'));
            var tot = uang(nilai('electricity_amount')) || uang(teks('listrik_total')) || uang(teks('skp_listrik_total'));
            if (!el('electricity_flag')) { tambah('listrik', 'Biaya listrik', rp(tetap.listrik) + ' (dari penawaran)', '', '', ke); return; }
            if (!on) { tambah('listrik', 'Biaya listrik', 'Tidak ada', 'cek', 'Listrik tidak dikenakan. Pastikan memang tidak ada.', ke); return; }
            var isi = tot > 0 ? rp(tot) + ' total' : rp(bln) + ' per bulan';
            tambah('listrik', 'Biaya listrik', isi, bln + tot > 0 ? '' : 'salah', bln + tot > 0 ? '' : 'Dicentang, tetapi nominalnya kosong.', ke);
        }
        function ppn(ke) {
            var on = cek('ppn_flag');
            tambah('ppn', 'PPN 12%', on ? 'Dikenakan' : 'Tidak dikenakan', on ? '' : 'cek', on ? '' : 'Harga dianggap bersih tanpa PPN.', ke);
            if (cek('sc_flag')) {
                var sc = uang(nilai('sc_monthly'));
                tambah('sc', 'Service Charge', rp(sc) + ' per bulan', sc > 0 ? '' : 'salah', sc > 0 ? '' : 'Dicentang, tetapi nominalnya kosong.', el('sc_flag'));
            } else tambah('sc', 'Service Charge', 'Tidak dikenakan', '', '', el('sc_flag'));
        }
        function satuan(label, tipe, tarif, ke) {
            var borongan = tipe === 'fixed', t = '', p = '';
            if (borongan) { t = 'cek'; p = 'Harga paket/borongan: tidak ada tarif per m² di surat.'; }
            else if (!tarif) { t = 'cek'; p = 'Tarifnya kosong, jadi tidak tercetak di surat.'; }
            tambah('satuan', 'Dasar harga', label + (tarif ? ': ' + rp(tarif) : ''), t, p, ke);
        }
        function total(n, ke, catatan) {
            tambah('harga', 'Total nilai sewa', n > 0 ? rp(n) + (catatan || '') : 'Rp 0', n > 0 ? '' : 'salah', n > 0 ? '' : 'Nilai sewanya masih nol.', ke);
        }

        var cari = { client_id: 0, unit: '', mulai: '', selesai: '', offer_id: 0, trx_id: 0, skp_id: 0 };
        var judul = 'Periksa sebelum disimpan', lanjut = 'Data sudah benar, simpan';

        if (jenis === 'penawaran') {
            judul = 'Periksa penawaran ini';
            var a = nilai('start_date'), b = nilai('end_date'), paket = cek('is_bundle');
            client(teks('cliSearch'), nilai('client_id'), pilih('contact_id'), document.getElementById('cliSearch'));
            tambah('', 'PIC', pilih('pic_name') || nilai('pic_name'), '', '', el('pic_name'));
            if (paket) {
                var jml = 0, sum = 0, kosong = 0, daftar = [], kode = [];
                form.querySelectorAll('.bundle-row').forEach(function (tr) {
                    var k = (tr.querySelector('.item-kode') || {}).value || '', nm = (tr.querySelector('.item-nama') || {}).value || k;
                    var hg = uang((tr.querySelector('.item-harga') || {}).value);
                    if (!k && !nm && !hg) return;
                    jml++; sum += hg; if (!hg) kosong++;
                    if (k) kode.push(k);
                    daftar.push(nm + ' ' + rp(hg));
                });
                tambah('unit', 'Paket', jml + ' lokasi: ' + daftar.join('; '), jml < 2 ? 'cek' : '', jml < 2 ? 'Paket biasanya lebih dari satu lokasi.' : '', form.querySelector('.bundle-row .item-cari'));
                tambah('harga', 'Jumlah harga komponen', rp(sum), kosong || !sum ? 'salah' : '', kosong ? kosong + ' lokasi harganya masih kosong.' : '', form.querySelector('.bundle-row .item-harga'));
                cari.unit = kode.join('|');
            } else {
                var luas = parseFloat(nilai('area_sqm')) || 0, uk = nilai('ukuran'), t1 = '', p1 = '';
                var mu = /(\d+(?:[.,]\d+)?)\s*(?:m\s*)?[x×]\s*(\d+(?:[.,]\d+)?)/i.exec(uk);
                var luasUk = mu ? parseFloat(mu[1].replace(',', '.')) * parseFloat(mu[2].replace(',', '.')) : 0;
                if (!luas) { t1 = 'cek'; p1 = 'Luasnya kosong.'; }
                else if (luasUk && Math.abs(luasUk - luas) > 0.05) { t1 = 'cek'; p1 = 'Ukuran ' + uk + ' tidak sama dengan luas ' + luas.toLocaleString('id-ID') + ' m².'; }
                tambah('unit', 'Lokasi & ukuran', teks('masterSearch') + ', ' + (luas ? luas.toLocaleString('id-ID') + ' m²' : 'luas kosong') + (uk ? ' (' + uk + ')' : ''), t1, p1, document.getElementById('masterSearch'));
                cari.unit = nilai('master_code');
            }
            periode(a, b, el('start_date'));
            if (!paket) {
                var tot = uang(nilai('total_calculated')), nego = uang(nilai('override_amount')), bln = uang(nilai('monthly_amount'));
                satuan(pilih('pricing_type'), nilai('pricing_type'), uang(nilai('unit_rate')), document.getElementById('unit_rate_fmt'));
                total(tot, document.getElementById('override_fmt'), nego > 0 ? ' (harga nego)' : '');
                if (bln > 0) {
                    var perkiraan = Math.max(1, Math.round(hari(a, b) / 30.4)), t2 = '', p2 = '';
                    if (perkiraan > 1 && bln >= tot) { t2 = 'salah'; p2 = 'Sama dengan total kontrak. Isi harga untuk satu bulan saja.'; }
                    else if (Math.abs(bln * perkiraan - tot) > tot * 0.1) { t2 = 'cek'; p2 = perkiraan + ' bulan × ' + rp(bln) + ' tidak sama dengan total.'; }
                    tambah('harga', 'Harga per bulan', rp(bln), t2, p2, document.getElementById('monthly_disp'));
                }
            }
            listrik(document.getElementById('listrik_on'));
            if (!paket) deposit(uang(nilai('deposit_amount')) || uang(teks('dep_fmt')), cek('deposit_paid'), document.getElementById('dep_fmt'));
            ppn(el('ppn_flag'));
            income(nilai('billing_method'), nilai('cycle_recognition') === 'cycle_end', a, b, el('billing_method'), true);
            cari.client_id = nilai('client_id'); cari.mulai = a; cari.selesai = b; cari.offer_id = nilai('id');
        }

        if (jenis === 'dokumen') {
            var dok = nilai('doc_type'), sendiri = !!el('s_client_id');
            judul = 'Periksa ' + ({ sks: 'SKS Gudang', fu: 'Form Utilities' }[dok] || 'SKP') + ' ini';
            lanjut = 'Data sudah benar, kirim';
            var ubah = !!el('p_start_date');
            var am = nilai('s_start_date') || nilai('p_start_date') || tetap.mulai, ak = nilai('s_end_date') || nilai('p_end_date') || tetap.selesai;
            client(sendiri ? teks('s-client-cari') : tetap.client, sendiri ? nilai('s_client_id') : tetap.client_id, nilai('cp_name') || teks('s-kontak-cari'), el('cp_name'));
            tambah('', 'PIC', sendiri ? pilih('s_pic_name') : tetap.pic, (sendiri ? pilih('s_pic_name') : tetap.pic) ? '' : 'salah',
                (sendiri ? pilih('s_pic_name') : tetap.pic) ? '' : 'PIC belum diisi.', el('s_pic_name'));
            var luasT = teks('spec-luas');
            tambah('unit', 'Lokasi & ukuran', (sendiri ? teks('s-unit-cari') : teks('spec-lokasi') || tetap.unit) + (luasT && luasT !== '0' && dok !== 'fu' ? ', ' + luasT + ' m²' : '') + (tetap.paket > 1 ? ' (paket ' + tetap.paket + ' lokasi)' : ''), '', '', document.getElementById(sendiri ? 's-unit-cari' : 'spec-lokasi'));
            if (dok === 'sks' && el('d_lokasi_gudang')) tambah('unit', 'Lokasi gudang di surat', nilai('d_lokasi_gudang'), nilai('d_lokasi_gudang') ? '' : 'cek', nilai('d_lokasi_gudang') ? '' : 'Belum diisi, padahal tercetak di surat.', el('d_lokasi_gudang'));
            if (dok === 'fu' && el('d_lokasi_kegiatan')) tambah('unit', 'Lokasi kegiatan', nilai('d_lokasi_kegiatan'), nilai('d_lokasi_kegiatan') ? '' : 'cek', nilai('d_lokasi_kegiatan') ? '' : 'Belum diisi.', el('d_lokasi_kegiatan'));
            periode(am, ak, el('s_start_date') || el('p_start_date'));

            var usaha = nilai('d_jenis_usaha') || (teks('spec-usaha') === '-' ? '' : teks('spec-usaha')), prod = nilai('produk');
            tambah('usaha', 'Jenis usaha & produk', (usaha || 'jenis usaha kosong') + ' / ' + (prod || 'produk kosong'), usaha && prod ? '' : 'cek', usaha && prod ? '' : 'Lengkapi supaya tidak dikembalikan pemeriksa.', prod ? el('d_jenis_usaha') || el('produk') : el('produk'));

            var tipe = nilai('p_pricing_type') || tetap.tipe, tarif = uang(nilai('s_unit_rate')) || uang(nilai('p_unit_rate')) || (ubah ? 0 : tetap.tarif || 0);
            if (cek('diskon_aktif') && uang(nilai('tarif_diskon')) > 0) tarif = uang(nilai('tarif_diskon'));
            if (sendiri) tambah('satuan', 'Tarif', tarif ? rp(tarif) + (dok === 'sks' ? ' per bulan' : ' per hari/titik') : 'Kosong', tarif ? '' : 'cek', tarif ? '' : 'Tarifnya belum diisi.', el('s_unit_rate'));
            else if (!tetap.paket) satuan(pilih('p_pricing_type') || tetap.tipe_label || 'Harga sewa', tipe, tarif, el('p_unit_rate'));

            var tm = uang(nilai('p_total'));
            var diubah = ubah && ['p_start_date', 'p_end_date', 'p_pricing_type', 'p_unit_rate', 'p_total', 'p_contract_months'].some(function (n) {
                var e = el(n); if (!e) return false;
                if (e.tagName === 'SELECT') return Array.prototype.some.call(e.options, function (o) { return o.selected !== o.defaultSelected; });
                return e.value !== e.defaultValue;
            });
            if (el('s_total_amount')) total(uang(nilai('s_total_amount')), el('s_total_amount'));
            else if (tm > 0) total(tm, el('p_total'), ' (diketik sendiri)');
            else if (diubah) tambah('harga', 'Total nilai sewa', 'Dihitung ulang saat disimpan', 'cek', 'Tanggal atau tarif baru diubah. Lihat Contoh Surat dulu untuk memastikan totalnya.', el('p_total'));
            else total(tetap.total || 0, el('p_total'));

            if (dok === 'fu') {
                var isi = [], nol = 0, sembunyi = [];
                form.querySelectorAll('.fu-row').forEach(function (tr) {
                    var c = tr.querySelector('.fu-cek'); if (!c || !c.checked) return;
                    var nm = (tr.querySelector('.fu-nama-teks') || {}).textContent || '', by = tr.querySelector('input[name$="[biaya]"]');
                    var ket = tr.querySelector('input[name$="[ket]"]');
                    if (/^lainnya$/i.test(nm.trim()) && ket && ket.value.trim()) nm = ket.value.trim();
                    var n = by ? uang(by.value) : 0; if (by && !n) nol++;
                    isi.push(nm.trim() + (n ? ' ' + rp(n) : ''));
                });
                tambah('rincian', 'Item dipakai', isi.length ? isi.join('; ') : 'Belum ada yang dicentang', !isi.length || nol ? 'cek' : '', !isi.length ? 'Centang item yang disewa.' : nol ? nol + ' item belum ada biayanya.' : '', form.querySelector('.fu-cek'));
                var g = uang(nilai('d_grand')), harus = uang(nilai('s_total_amount')) + uang(nilai('d_ppn'));
                if (el('d_grand')) tambah('harga', 'Total + PPN', rp(g), Math.abs(g - harus) > 1 ? 'salah' : '', Math.abs(g - harus) > 1 ? 'Tidak sama dengan sewa + PPN (' + rp(harus) + ').' : '', el('d_grand'));
                form.querySelectorAll('input[name^="d_sembunyi"]:checked').forEach(function (e) { sembunyi.push(e.getAttribute('data-grup').replace('_', ' ')); });
                tambah('rincian', 'Harga di surat', sembunyi.length ? 'Disembunyikan: ' + sembunyi.join(', ') : 'Semua harga tampil', '', '', form.querySelector('input[name^="d_sembunyi"]'));
            }
            if (el('electricity_flag') || tetap.listrik > 0) listrik(document.getElementById('skp_listrik_on'));
            if (el('deposit_amount')) deposit(uang(nilai('deposit_amount')), cek('deposit_paid'), el('deposit_amount'));
            if (el('ppn_flag')) ppn(el('ppn_flag'));
            if (el('rincian_gaya') && hari(am, ak) > 45) {
                var gaya = form.querySelector('input[type="radio"][name="rincian_gaya"]:checked');
                var gt = gaya ? gaya.value : nilai('rincian_gaya'), jd = cek('jadwal_bayar') || (gt === 'bulanan' && +nilai('dp_periode') > 0);
                tambah('rincian', 'Rincian pembayaran', (gt === 'bulanan' ? 'Per bulan' : 'Ringkas') + (jd ? ', dengan jadwal bayar' : ', tanpa jadwal bayar'), jd ? '' : 'cek', jd ? '' : 'Kontrak lebih dari satu bulan. Pastikan jadwal pembayarannya memang tidak dicetak.', el('rincian_gaya'));
            }
            if (el('status_sewa')) tambah('status', 'Status sewa', pilih('status_sewa'), '', '', el('status_sewa'));
            if (el('s_billing_method')) income(nilai('s_billing_method'), nilai('s_cycle_recognition') === 'cycle_end', am, ak, el('s_billing_method'), true);
            var bagi = [];
            form.querySelectorAll('#bagi-tabel tbody tr').forEach(function (tr) {
                var s = tr.querySelector('select'), n = tr.querySelector('.bagi-nilai');
                if (s && s.value) bagi.push(s.value + ' ' + rp(uang(n && n.value)));
            });
            if (document.getElementById('bagi-tabel')) tambah('income', 'Income untuk', bagi.length ? bagi.join('; ') : 'Seluruhnya ' + ((sendiri ? pilih('s_pic_name') : tetap.pic) || '-'), '', '', el('bagi_pic[]'));
            if (el('note')) tambah('catatan', 'Catatan internal', nilai('note') ? nilai('note').slice(0, 140) : 'Kosong', nilai('note') ? '' : 'cek', nilai('note') ? '' : 'Tulis hal yang perlu diketahui pemeriksa, bila ada.', el('note'));

            cari.client_id = sendiri ? nilai('s_client_id') : tetap.client_id;
            cari.unit = sendiri ? nilai('s_master_code') : tetap.kode;
            cari.mulai = am; cari.selesai = ak;
            cari.offer_id = nilai('offer_id'); cari.trx_id = nilai('transaction_id'); cari.skp_id = nilai('id');
        }

        if (jenis === 'transaksi') {
            judul = 'Periksa transaksi ini';
            var ta = nilai('start_date'), tb = nilai('end_date') || ta, ov = uang(nilai('override_amount'));
            var kunci = form.getAttribute('data-locked') === '1';
            client(teks('cliSearch'), nilai('client_id'), pilih('contact_id'), document.getElementById('cliSearch'));
            tambah('', 'PIC', pilih('pic_name'), '', '', el('pic_name'));
            tambah('unit', 'Lokasi & ukuran', teks('masterSearch') + ', ' + (parseFloat(nilai('area_sqm')) || 0).toLocaleString('id-ID') + ' m²', '', '', document.getElementById('masterSearch'));
            periode(ta, tb, el('start_date'));
            var r = uang(nilai('unit_rate')), hasil = (document.getElementById('kalkulasi-nilai') || {}).textContent || '';
            tambah('satuan', 'Cara hitung harga', pilih('pricing_type') + (r ? ': ' + rp(r) : ''), r || ov ? '' : 'salah', r || ov ? '' : 'Harga sewa dan harga negonya sama-sama kosong.', el('pricing_type'));
            if (ov > 0) total(ov, document.getElementById('nego_fmt'), ' (harga nego)');
            else if (uang(hasil) > 0) total(uang(hasil), document.getElementById('harga_fmt'));
            else if (!kunci) tambah('harga', 'Total nilai sewa', 'Belum terhitung', 'cek', 'Isi harga, luas, dan tanggalnya supaya totalnya terhitung.', document.getElementById('harga_fmt'));
            var rm = el('recognition_month'), rw = document.getElementById('recognition_month_wrap');
            if (lintasBulan(ta, tb)) tambah('income', 'Income diakui', rm && rw && rw.style.display !== 'none' ? pilih('recognition_month') : 'Mengikuti periode sewa', 'cek', 'Sewanya melewati pergantian bulan. Pastikan bulan income-nya sudah benar.', rm);
            else tambah('income', 'Income diakui', 'Seluruhnya di ' + bulanTeks(ta), '', '', el('start_date'));
            cari.client_id = nilai('client_id'); cari.unit = nilai('master_code'); cari.mulai = ta; cari.selesai = tb; cari.trx_id = nilai('id');
        }

        if (jenis === 'perpanjang') {
            judul = 'Periksa perpanjangan ini'; lanjut = 'Data sudah benar, perpanjang';
            tambah('client', 'Client', tetap.client, '', '');
            tambah('unit', 'Lokasi', tetap.unit, '', '');
            tambah('periode', 'Periode lama', tglTeks(tetap.lama_mulai) + ' s/d ' + tglTeks(tetap.lama_selesai), '', '');
            periode(nilai('start_date'), nilai('end_date'), el('start_date'));
            total(tetap.total || 0, null, ' (sama dengan periode lama)');
            cari.client_id = tetap.client_id; cari.unit = tetap.kode; cari.mulai = nilai('start_date'); cari.selesai = nilai('end_date');
        }

        if (jenis === 'kontrak') {
            judul = 'Kirim ke Legal?'; lanjut = 'Data sudah benar, kirim';
            var f = el('att_bukti_transfer'), ada = tetap.bukti || (f && f.files && f.files.length);
            tambah('client', 'Client', tetap.client, '', '');
            tambah('', 'Nomor dokumen', tetap.skp_no, '', '');
            tambah('', 'Penanggung jawab', nilai('requester_name') + (nilai('requester_position') ? ', ' + nilai('requester_position') : ''), nilai('requester_position') ? '' : 'cek', nilai('requester_position') ? '' : 'Jabatannya belum diisi.', el('requester_position'));
            tambah('', 'Bukti transfer', ada ? 'Ada' : 'Belum ada', ada ? '' : 'salah', ada ? '' : 'Wajib sebelum dikirim ke Legal.', f);
            var dk = [['doc_ktp', 'KTP'], ['doc_npwp', 'NPWP'], ['doc_akta', 'Akta'], ['doc_surat_kuasa', 'Surat Kuasa']].filter(function (x) { return cek(x[0]); }).map(function (x) { return x[1]; });
            var kurang = !cek('doc_ktp') || !cek('doc_npwp');
            tambah('', 'Berkas legalitas', dk.join(', ') || 'Belum ada', kurang ? 'cek' : '', kurang ? 'KTP atau NPWP belum dicentang.' : '', el('doc_ktp'));
            tambah('', 'Poin penting kontrak', nilai('important_points').slice(0, 140) || 'Kosong', '', '', el('important_points'));
            cari = null;
        }
        return { judul: judul, lanjut: lanjut, baris: baris, cari: cari };
    }

    function gaya() {
        if (document.getElementById('konf-gaya')) return;
        var s = document.createElement('style'); s.id = 'konf-gaya';
        s.textContent = '.konf{margin:auto;border:0;border-radius:14px;padding:0;width:min(640px,calc(100vw - 24px));max-height:calc(100dvh - 24px);color:var(--ink2,#475569);background:#fff;box-shadow:0 24px 60px rgba(15,22,35,.28)}'
            + '.konf[open]{display:flex;flex-direction:column}.konf::backdrop{background:rgba(15,22,35,.45)}'
            + '.konf-atas{padding:20px 22px 12px}.konf-atas h3{margin:0 0 4px;font-size:18px;color:var(--ink,#0f172a)}.konf-atas p{margin:0;font-size:13px;line-height:1.55}'
            + '.konf-isi{overflow:auto;flex:1;min-height:0;border-top:1px solid var(--line,#e2e8f0);border-bottom:1px solid var(--line,#e2e8f0)}'
            + '.konf-brs{display:grid;grid-template-columns:150px minmax(0,1fr) auto;gap:4px 14px;align-items:start;padding:10px 22px;border-top:1px solid #f1f5f9;font-size:13.5px;line-height:1.45}'
            + '.konf-brs:first-child{border-top:0}.konf-brs>span{color:var(--muted,#64748b);font-size:12.5px;padding-top:1px}'
            + '.konf-brs b{color:var(--ink,#0f172a);font-weight:650;overflow-wrap:anywhere}.konf-brs small{display:block;font-size:12px;margin-top:3px;font-weight:400}'
            + '.konf-brs .konf-jejak{color:var(--muted,#64748b)}'
            + '.konf-brs.cek{background:#fffbeb}.konf-brs.cek .konf-psn{color:#92400e}.konf-brs.salah{background:#fef2f2}.konf-brs.salah .konf-psn{color:#b91c1c}'
            + '.konf .konf-ubah{border:0;background:none;box-shadow:none;color:var(--primary,#0d9488);font-size:12.5px;font-weight:700;padding:1px 0;min-height:0;height:auto;width:auto;cursor:pointer}.konf .konf-ubah:hover{text-decoration:underline}'
            + '.konf-bawah{padding:14px 22px 18px}.konf-bawah label{display:flex;gap:9px;align-items:flex-start;margin:0 0 12px;font-size:13px;font-weight:600;color:var(--ink,#0f172a);cursor:pointer}.konf-bawah label input{flex:none;margin:2px 0 0}'
            + '.konf-bawah footer{display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap}.konf-bawah button:disabled{opacity:.5;cursor:not-allowed}'
            + '@media(max-width:560px){.konf-brs{grid-template-columns:minmax(0,1fr) auto;padding:10px 16px}.konf-brs>span{grid-column:1/-1}.konf-atas,.konf-bawah{padding-left:16px;padding-right:16px}.konf-bawah footer button{flex:1 1 auto}}';
        document.head.appendChild(s);
    }

    /** Mengirim formulir ASLINYA, bukan salinan: seluruh isian & berkas ikut apa adanya. */
    function kirim(form, submitter) {
        form.dataset.konfOk = '1';
        try { if (submitter && submitter.form === form) form.requestSubmit(submitter); else form.requestSubmit(); }
        finally { delete form.dataset.konfOk; }
    }

    function buka(form, submitter, jenis) {
        gaya();
        var r = ringkas(form, jenis), d = document.createElement('dialog'), terkirim = false;
        d.className = 'konf'; d.setAttribute('aria-labelledby', 'konf-jdl');
        document.body.appendChild(d);
        // Selama jendela ini terbuka, isian belum terkirim ke mana pun: menutup
        // tab atau memuat ulang halaman ditanyakan dulu supaya tidak hilang.
        var jaga = function (e) { e.preventDefault(); e.returnValue = ''; };
        window.addEventListener('beforeunload', jaga);
        var tutup = function () { window.removeEventListener('beforeunload', jaga); if (d.open) d.close(); };
        d.addEventListener('close', function () {
            window.removeEventListener('beforeunload', jaga); d.remove();
            // Batal: tombol Submit tadi sudah menandai "ajukan". Dikembalikan ke
            // simpan biasa supaya tidak ada pengiriman yang tidak disengaja.
            var aksi = !terkirim && form.querySelector('input[type="hidden"][name="action"]');
            if (aksi) aksi.value = 'save';
        });

        function gambar(data, memuat) {
            var baris = r.baris.slice(), hit = (data && data.riwayat) || {};
            if (r.cari && data) {
                var tulis = function (x) { return x.nama + (x.client ? ' ' + x.client : '') + ', ' + x.unit + ', ' + tglTeks(x.mulai) + ' s/d ' + tglTeks(x.selesai) + ', PIC ' + x.pic; };
                if (data.dobel.length) baris.unshift({ kat: 'dobel', label: 'Kemungkinan dobel', isi: data.dobel.map(tulis).join('\n'), tanda: 'salah', pesan: 'Client ini sudah punya data di lokasi dan tanggal yang sama. Jangan dibuat dua kali.' });
                if (data.bentrok.length) baris.unshift({ kat: '', label: 'Lokasi sudah terisi', isi: data.bentrok.map(tulis).join('\n'), tanda: 'cek', pesan: 'Lanjutkan hanya bila lokasinya memang dibagi.' });
                if (!data.dobel.length && !data.bentrok.length) baris.push({ kat: 'dobel', label: 'Cek dobel', isi: 'Tidak ada data lain di lokasi dan tanggal ini', tanda: '', pesan: '' });
            } else if (r.cari && !memuat) baris.push({ kat: '', label: 'Cek dobel', isi: 'Tidak bisa diperiksa', tanda: 'cek', pesan: 'Koneksi terputus. Cek sendiri di Kalender.' });
            var n = baris.filter(function (b) { return b.tanda; }).length;
            var sudah = {};
            d.innerHTML = '<div class="konf-atas"><h3 id="konf-jdl">' + esc(r.judul) + '</h3><p>'
                + (n ? '<strong>' + n + ' bagian perlu dilihat lagi.</strong> ' : '')
                + 'Ini bagian yang paling sering membuat dokumen dihapus atau ditolak.</p></div><div class="konf-isi">'
                + baris.map(function (b, i) {
                    var jejak = b.kat && hit[b.kat] >= 5 && !sudah[b.kat] ? hit[b.kat] : 0; if (jejak) sudah[b.kat] = 1;
                    return '<div class="konf-brs ' + b.tanda + '"><span>' + esc(b.label) + '</span><div><b>' + esc(b.isi).replace(/\n/g, '<br>') + '</b>'
                        + (b.pesan ? '<small class="konf-psn">' + esc(b.pesan) + '</small>' : '')
                        + (jejak ? '<small class="konf-jejak">Pernah ' + jejak + ' kali jadi alasan hapus, tolak, atau revisi</small>' : '')
                        + '</div>' + (b.ke && !b.ke.disabled ? '<button type="button" class="konf-ubah" data-i="' + i + '" aria-label="Ubah ' + esc(b.label) + '">Ubah</button>' : '<i></i>') + '</div>';
                }).join('') + '</div><div class="konf-bawah">'
                + (n ? '<label><input type="checkbox" id="konf-cek"><span>Bagian yang ditandai sudah saya periksa dan memang benar</span></label>' : '')
                + '<footer><button type="button" class="btn secondary" id="konf-balik">Batal</button><button type="button" id="konf-ok"' + (n || memuat ? ' disabled' : '') + '>'
                + (memuat ? 'Memeriksa data dobel…' : esc(r.lanjut)) + '</button></footer></div>';
            var ok = d.querySelector('#konf-ok'), c = d.querySelector('#konf-cek');
            if (c) { c.disabled = memuat; c.addEventListener('change', function () { ok.disabled = !c.checked; }); }
            d.querySelector('#konf-balik').addEventListener('click', tutup);
            d.querySelectorAll('.konf-ubah').forEach(function (u) {
                u.addEventListener('click', function () {
                    var e = baris[+u.getAttribute('data-i')].ke; tutup();
                    e.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    setTimeout(function () { try { e.focus({ preventScroll: true }); } catch (x) { /* kolomnya tidak bisa difokus */ } }, 350);
                });
            });
            ok.addEventListener('click', function () {
                if (terkirim) return;
                terkirim = true; tutup(); kirim(form, submitter);
            });
        }

        gambar(null, true);
        d.showModal();
        var q = Object.keys(r.cari || {}).map(function (k) { return k + '=' + encodeURIComponent(r.cari[k] || ''); }).join('&');
        var batas = window.AbortController ? new AbortController() : null;
        var jam = setTimeout(function () { if (batas) batas.abort(); }, 6000);
        fetch('?r=konfirmasi_cek&_prop=' + (window.claraProp || '') + '&' + q, { cache: 'no-store', signal: batas ? batas.signal : undefined })
            .then(function (x) { if (!x.ok) throw 0; return x.json(); })
            .then(function (j) { if (d.open) gambar(j, false); })
            .catch(function () { if (d.open) gambar(null, false); })
            .then(function () { clearTimeout(jam); });
    }

    document.querySelectorAll('form[action]').forEach(function (form) {
        var m = /[?&]r=([a-z_]+)/.exec(form.getAttribute('action') || ''), jenis = m && JENIS[m[1]];
        if (!jenis || !window.HTMLDialogElement || !form.requestSubmit) return;
        // Dipasang di FORMULIR pada fase naik: sesudah penyelaras & penjaga milik
        // halamannya, sebelum pengunci anti-dobel-submit di document.
        form.addEventListener('submit', function (e) {
            if (e.defaultPrevented || form.dataset.konfOk || form.dataset.submitted) return;
            var s = e.submitter;
            // Lihat Contoh Surat, Buang Draft: bukan penyimpanan.
            if (s && (s.hasAttribute('formaction') || s.hasAttribute('formtarget'))) return;
            var aksi = form.querySelector('input[type="hidden"][name="action"]');
            // Simpan Draft tidak ditahan; yang ditahan pengirimannya.
            if (jenis === 'dokumen' && (!aksi || aksi.value !== 'submit')) return;
            if (jenis === 'kontrak' && (!aksi || aksi.value !== 'send')) return;
            e.preventDefault();
            try { buka(form, s, jenis); }
            catch (galat) {
                // Jendelanya gagal dibuat: jangan sampai orang tidak bisa mengirim.
                if (window.console) console.error('konfirmasi', galat);
                document.querySelectorAll('dialog.konf').forEach(function (x) { if (x.open) x.close(); x.remove(); });
                // Lewat setTimeout: peramban mengabaikan requestSubmit selama
                // peristiwa submit yang ini belum selesai.
                var nilaiAksi = aksi ? aksi.value : '';
                if (window.confirm('Kirim sekarang?\n\nPeriksa lagi client, lokasi, tanggal, dan nilainya.')) setTimeout(function () {
                    if (aksi) aksi.value = nilaiAksi;
                    kirim(form, s);
                }, 0);
                else if (aksi) aksi.value = 'save';
            }
        });
    });
})();
