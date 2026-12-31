<?php
/** Halaman publik tanda tangan customer. Vars: $skp, $d, $a, $signed, $rp, $h, $token. */
if (!isset($skp)) { http_response_code(400); exit('Konteks tidak valid.'); }
// Judul, rincian, dan ketentuan mengikuti jenis dokumennya — Gudang (SKS) dan
// Media (Form Utilities) punya isi sendiri, bukan ketentuan pameran.
if (!function_exists('skp_doc_title')) require_once __DIR__ . '/skp_modules.php';
$sgTipe  = (string) ($skp['doc_type'] ?? 'skp');
$docTitle = skp_doc_title($sgTipe);
$sgTpl   = $d['tpl'] ?? [];
$sgDet   = $d['detail'] ?? [];
// Ketentuan: dokumen modul memakai teks templatenya sendiri.
$sgTerms = $sgTipe === 'skp' ? skp_terms() : (array) ($sgTpl['terms'] ?? []);
// Media boleh menimpa PPN & total akhir dari formulirnya.
$sgPpn   = (float) ($sgDet['ppn'] ?? 0) > 0 ? (float) $sgDet['ppn'] : (float) ($a['ppn'] ?? 0);
$sgGrand = (float) ($sgDet['grand'] ?? 0) > 0 ? (float) $sgDet['grand'] : (float) ($a['total'] ?? 0) + $sgPpn;
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
<title>Tanda Tangan — <?= $h($skp['skp_no']) ?></title>
<link rel="icon" type="image/png" href="assets/clara-logo.png">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:Helvetica, Arial, sans-serif;background:#eef2f6;color:#111;font-size:14px;padding:16px}
.wrap{max-width:680px;margin:0 auto}
.card{background:#fff;border-radius:14px;box-shadow:0 2px 10px rgba(16,24,40,.06);padding:20px 22px;margin-bottom:14px}
.hdr{display:flex;align-items:center;justify-content:space-between;border-bottom:2px solid #0D9488;padding-bottom:10px;margin-bottom:6px}
.hdr img{height:34px;width:auto;object-fit:contain}
.title{text-align:center;font-size:16px;font-weight:800;text-transform:uppercase;margin-top:10px}
.no{text-align:center;color:#64748b;font-size:12px;margin-bottom:4px}
.sec{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:#0D9488;margin:14px 0 6px;border-bottom:1px solid #e5e7eb;padding-bottom:3px}
table.kv{width:100%;border-collapse:collapse}
table.kv td{padding:3px 0;vertical-align:top;font-size:13px}
table.kv td.l{width:42%;color:#475569}
table.kv td.v{font-weight:600}
table.pay{width:100%;border-collapse:collapse;margin-top:4px;font-size:13px}
table.pay td{padding:5px 8px;border:1px solid #e5e7eb}
table.pay td.amt{text-align:right;font-weight:600;white-space:nowrap}
table.pay tr.grand td{background:#f0fdfa;font-weight:800;color:#0f766e}
.pad-wrap{border:2px dashed #94a3b8;border-radius:12px;background:#fff;touch-action:none}
canvas{display:block;width:100%;height:200px;border-radius:12px}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:10px}
input[type=text]{flex:1;min-width:200px;padding:10px 12px;border:1px solid #cbd5e1;border-radius:9px;font-size:14px}
.btn{padding:11px 18px;border:none;border-radius:9px;font-weight:700;font-size:14px;cursor:pointer}
.btn-primary{background:#0D9488;color:#fff}.btn-clear{background:#f1f5f9;color:#334155}
.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;padding:14px;border-radius:10px;text-align:center;font-weight:600}
.muted{color:#64748b;font-size:12px}
.consent{font-size:12px;color:#475569;margin-top:10px;line-height:1.5}
ol.tnc{margin:4px 0 0 18px;padding:0}
ol.tnc li{font-size:12px;color:#374151;margin-bottom:4px;line-height:1.5;text-align:justify}
/* Surat gudang di layar HP: nama PT tidak menimpa kolom di sebelahnya, dan tabel
   harga bertahap dibuat muat selebar kartu dengan keterangannya di bawah tabel. */
@media (max-width:600px){
.wrap .skpdoc.kertas table.sign td.peran.kiri,.wrap .skpdoc.bertahap table.idn td.l{white-space:normal}
.wrap .skpdoc.kertas table.tahap{display:block;border:none}
.wrap .skpdoc.kertas table.tahap tbody{display:grid;padding:0 1px 1px 0}
.wrap .skpdoc.kertas table.kol-5 tbody{grid-template-columns:auto auto auto 1fr auto}
.wrap .skpdoc.kertas table.kol-7 tbody{grid-template-columns:auto auto auto 1fr auto 1fr auto}
.wrap .skpdoc.kertas table.kol-9 tbody{grid-template-columns:auto auto auto auto auto 1fr auto 1fr auto}
.wrap .skpdoc.kertas table.tahap tr{display:contents}
.wrap .skpdoc.kertas table.tahap th,.wrap .skpdoc.kertas table.tahap td{display:flex;align-items:center;justify-content:center;width:auto!important;margin:0 -1px -1px 0;padding:5px 3px;font-size:10px;line-height:1.3;text-align:center}
.wrap .skpdoc.kertas table.tahap th[colspan="2"]{grid-column:span 2}
.wrap .skpdoc.kertas table.tahap th:last-child{grid-column:span 1;font-size:0}
.wrap .skpdoc.kertas table.tahap th:last-child::after{content:"Masa";font-size:10px}
.wrap .skpdoc.kertas table.tahap td.rp{padding-right:2px;margin-right:0}
.wrap .skpdoc.kertas table.tahap td.nom{padding-left:0;justify-content:flex-end}
.wrap .skpdoc.kertas table.tahap td.ket{order:1;grid-column:1/-1;display:block;padding:8px 10px;font-size:12px;line-height:1.5;text-align:left}
<?php for ($n = 2; $n <= 12; $n++) echo '.wrap .skpdoc.kertas table.tahap td.n[rowspan="' . $n . '"]{grid-row:span ' . $n . '}' . "\n"; ?>
}
</style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <div class="hdr"><img src="assets/skp/logo2.png" alt="e-Walk"><img src="assets/skp/logo1.png" alt="Pentacity"></div>
        <div class="title"><?= $h($docTitle) ?></div>
        <div class="no">No. <?= $h($skp['skp_no']) ?></div>

        <?php /* Isi dokumen di bawah ini DIRENDER dari berkas yang sama dengan
                 PDF-nya (skp_print_body.php). Sebelumnya halaman ini menyusun
                 ringkasannya sendiri, sehingga yang ditandatangani client tidak
                 selengkap dokumen yang dibaca pemeriksa: ketentuan, rincian
                 pembayaran, dan komponen paketnya tidak ikut tampil. */ ?>
        <?php include __DIR__ . '/skp_print_body.php'; ?>
    </div>

    <div class="card">
        <div class="sec" style="margin-top:0">Tanda Tangan Penyewa</div>
        <?php if ($signed): ?>
            <div class="ok">✓ Dokumen ini sudah ditandatangani oleh <strong><?= $h($skp['sign_name']) ?></strong><br>pada <?= $h(substr($skp['signed_at'], 0, 16)) ?>. Terima kasih.</div>
            <?php if (!empty($skp['signature_data'])): ?><div style="text-align:center;margin-top:12px"><img src="<?= $h($skp['signature_data']) ?>" alt="TTD" style="max-width:240px;border:1px solid #e5e7eb;border-radius:8px"></div><?php endif; ?>
        <?php else: ?>
            <p class="muted">Mohon bubuhkan tanda tangan Anda di kotak bawah ini (gunakan jari di HP atau mouse di komputer).</p>
            <form method="post" action="?r=skp_sign_save" id="sign-form" style="margin-top:10px">
                <input type="hidden" name="token" value="<?= $h($token) ?>">
                <input type="hidden" name="signature" id="sig-data">
                <div class="pad-wrap"><canvas id="pad"></canvas></div>
                <div class="row">
                    <button type="button" class="btn btn-clear" id="clear">Hapus</button>
                    <span class="muted" id="hint">Tanda tangan di kotak di atas</span>
                </div>
                <div class="row">
                    <input type="text" name="sign_name" id="sign-name" placeholder="Nama lengkap penanda tangan" required>
                </div>
                <div class="consent">Dengan menekan tombol di bawah, saya menyatakan <strong>menyetujui</strong> isi <?= $h($docTitle) ?> ini. Tanda tangan elektronik ini sah dan mengikat sesuai UU ITE. Sistem mencatat nama, waktu, dan alamat IP Anda.</div>
                <div class="row"><button type="submit" class="btn btn-primary" id="submit" style="width:100%">Setujui & Tanda Tangani</button></div>
            </form>
        <?php endif; ?>
    </div>
    <p style="text-align:center" class="muted">Casual Leasing — e-Walk &amp; Pentacity Mall Balikpapan</p>
</div>

<?php if (!$signed): ?>
<script>
(function(){
    var canvas=document.getElementById('pad'),ctx=canvas.getContext('2d'),drawing=false,dirty=false,last=null;
    function resize(){var r=canvas.getBoundingClientRect(),dpr=window.devicePixelRatio||1;canvas.width=r.width*dpr;canvas.height=r.height*dpr;ctx.scale(dpr,dpr);ctx.lineWidth=2.2;ctx.lineCap='round';ctx.strokeStyle='#0f172a';}
    resize();
    // Layar diputar / jendela diubah ukurannya: kanvas ikut diatur ulang dan itu
    // MENGHAPUS isinya — coretan yang sudah dibuat dipasang kembali supaya tidak
    // hilang di tengah jalan.
    window.addEventListener('resize',function(){
        var img=canvas.toDataURL(),ada=dirty;resize();
        if(!ada)return;
        var g=new Image();g.onload=function(){ctx.drawImage(g,0,0,canvas.width/(window.devicePixelRatio||1),canvas.height/(window.devicePixelRatio||1));dirty=true;};g.src=img;
    });
    // Kanvas diekspor UTUH akan membawa serta ruang kosong di sekelilingnya, dan
    // ukuran kanvas itu sendiri mengikuti lebar layar penandatangan. Akibatnya
    // tanda tangan yang sama tampil besar di satu dokumen dan kecil di dokumen
    // lain, tergantung alat yang dipakai saat menandatangani. Dipangkas sampai
    // batas coretannya supaya tingginya seragam di semua dokumen.
    function potong(){
        var w=canvas.width,h=canvas.height;
        var d;
        try{ d=ctx.getImageData(0,0,w,h).data; }catch(err){ return canvas.toDataURL('image/png'); }
        var x1=w,y1=h,x2=0,y2=0,ada=false;
        for(var y=0;y<h;y++)for(var x=0;x<w;x++){
            if(d[(y*w+x)*4+3]>8){ ada=true;
                if(x<x1)x1=x; if(x>x2)x2=x; if(y<y1)y1=y; if(y>y2)y2=y; }
        }
        if(!ada) return canvas.toDataURL('image/png');
        var m=Math.round(Math.max(6,h*0.04));
        x1=Math.max(0,x1-m); y1=Math.max(0,y1-m);
        x2=Math.min(w-1,x2+m); y2=Math.min(h-1,y2+m);
        var c=document.createElement('canvas');
        c.width=x2-x1+1; c.height=y2-y1+1;
        c.getContext('2d').drawImage(canvas,x1,y1,c.width,c.height,0,0,c.width,c.height);
        return c.toDataURL('image/png');
    }
    function pos(e){var r=canvas.getBoundingClientRect();var t=e.touches?e.touches[0]:e;return{x:t.clientX-r.left,y:t.clientY-r.top};}
    function start(e){drawing=true;last=pos(e);e.preventDefault();}
    function move(e){if(!drawing)return;var p=pos(e);ctx.beginPath();ctx.moveTo(last.x,last.y);ctx.lineTo(p.x,p.y);ctx.stroke();last=p;dirty=true;e.preventDefault();}
    function end(){drawing=false;}
    canvas.addEventListener('mousedown',start);canvas.addEventListener('mousemove',move);window.addEventListener('mouseup',end);
    canvas.addEventListener('touchstart',start,{passive:false});canvas.addEventListener('touchmove',move,{passive:false});canvas.addEventListener('touchend',end);
    document.getElementById('clear').addEventListener('click',function(){ctx.clearRect(0,0,canvas.width,canvas.height);dirty=false;});
    document.getElementById('sign-form').addEventListener('submit',function(e){
        if(!dirty){e.preventDefault();alert('Mohon bubuhkan tanda tangan terlebih dahulu.');return;}
        if(!document.getElementById('sign-name').value.trim()){e.preventDefault();alert('Mohon isi nama.');return;}
        document.getElementById('sig-data').value=potong();
    });
})();
</script>
<?php endif; ?>
<?php /* QR "Scan untuk validasi" di dalam dokumen digambar di sisi browser —
         halaman ini memakai isi dokumen yang sama dengan cetakannya. */ ?>
<script src="assets/qrcode.min.js"></script>
<script>
(function () {
    if (typeof qrcode !== 'function') return;
    document.querySelectorAll('.qrbox[data-qr]').forEach(function (box) {
        try {
            var qr = qrcode(0, 'M');
            qr.addData(box.getAttribute('data-qr'));
            qr.make();
            box.innerHTML = qr.createSvgTag({ cellSize: 2, margin: 0, scalable: true });
        } catch (e) {}
    });
})();
</script>
</body>
</html>
<?php exit; ?>
