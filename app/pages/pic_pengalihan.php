<?php

/**
 * Pengalihan PIC Client — memindahkan kontrak berjalan antar sales.
 *
 * Susunan PIC Casual Leasing berubah: orang keluar, orang pindah mall. Kontrak
 * yang sedang berjalan ikut berpindah tangan, dan PIC barunya harus bisa
 * memperpanjangnya. Selama ini satu-satunya cara adalah mengetik ulang nama
 * PIC di transaksinya, dan itu merusak dua hal sekaligus:
 *
 *   1. Jejaknya hilang — tidak ada yang tahu kontrak itu dulu dipegang siapa,
 *      padahal formulir kertasnya ditandatangani Asisten Manager.
 *   2. Income bulan-bulan LAMPAU ikut berpindah, sehingga pencapaian dua orang
 *      bergeser surut sampai awal kontrak dan laporan bulan lalu yang sudah
 *      terbit berubah angkanya.
 *
 * Halaman ini memisahkan dua hal itu: yang berpindah adalah PEMEGANGNYA
 * (transactions.pic_name — penentu siapa yang boleh membuka & memperpanjang),
 * sedangkan income hanya berpindah SEJAK bulan yang ditetapkan. Bulan sebelum
 * itu tetap atas nama PIC lama, selamanya — termasuk bila alokasinya kelak
 * dihitung ulang, lihat AllocationService::picPeriode().
 *
 * Transaksi yang income-nya DIBAGI ke beberapa PIC sengaja dilewati: porsinya
 * punya aturan sendiri (transaction_pic_splits) dan tidak bisa dipindah dengan
 * satu nama tanpa menebak pembagian barunya.
 */

/** PIC yang boleh dipilih: master PIC properti ini + nama yang masih menempel di transaksi. */
function _pa_daftar_pic(PDO $pdo, int $pid): array
{
    $st = $pdo->prepare("SELECT name, status FROM master_pic WHERE property_id = ? ORDER BY status = 'active' DESC, name");
    $st->execute([$pid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $out[(string) $r['name']] = (string) $r['status'];
    }
    // Nama yang sudah tidak ada di Master PIC tetapi masih memegang transaksi
    // harus bisa dipilih sebagai PIC LAMA — kalau tidak, justru kontrak milik
    // orang yang sudah keluar yang tidak bisa dialihkan.
    $st = $pdo->prepare("SELECT DISTINCT pic_name FROM transactions
                          WHERE property_id = ? AND deleted_at IS NULL AND COALESCE(pic_name,'') <> ''");
    $st->execute([$pid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $n) {
        if (!isset($out[(string) $n])) $out[(string) $n] = 'luar-master';
    }
    ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/** Transaksi yang dipegang seorang PIC, lengkap dengan tanda "income dibagi". */
function _pa_transaksi_pic(PDO $pdo, int $pid, string $pic): array
{
    $st = $pdo->prepare(
        "SELECT t.id, t.module, t.master_code, t.start_date, t.end_date, t.final_amount, t.status,
                c.brand_name, COALESCE(c.company_name, t.content_note) AS perusahaan,
                (SELECT COUNT(*) FROM transaction_pic_splits s WHERE s.transaction_id = t.id) AS dibagi,
                (SELECT COUNT(*) FROM pic_pengalihan p WHERE p.transaction_id = t.id) AS pernah
           FROM transactions t
           LEFT JOIN master_clients c ON c.id = t.client_id
          WHERE t.property_id = ? AND t.deleted_at IS NULL AND t.pic_name = ?
          ORDER BY (t.end_date >= CURDATE()) DESC, t.end_date DESC, t.id DESC"
    );
    $st->execute([$pid, $pic]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Riwayat pengalihan terakhir di properti ini. */
function _pa_riwayat(PDO $pdo, int $pid, int $limit = 60): array
{
    $st = $pdo->prepare(
        "SELECT p.*, c.brand_name, COALESCE(c.company_name, t.content_note) AS perusahaan,
                t.master_code, t.module
           FROM pic_pengalihan p
           LEFT JOIN transactions t ON t.id = p.transaction_id
           LEFT JOIN master_clients c ON c.id = t.client_id
          WHERE p.property_id = ?
          ORDER BY p.id DESC LIMIT " . max(1, $limit)
    );
    $st->execute([$pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Pengalihan yang pernah terjadi pada satu transaksi — dipakai halaman
 * transaksi untuk menyebut asal-usulnya ("Dialihkan dari Zulfikar").
 */
function pic_pengalihan_jejak(PDO $pdo, int $trxId): array
{
    try {
        $st = $pdo->prepare('SELECT pic_lama, pic_baru, tanggal, bulan_mulai, alasan, created_by
                               FROM pic_pengalihan WHERE transaction_id = ? ORDER BY id');
        $st->execute([$trxId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];   // migrasi 120 belum jalan
    }
}

/**
 * Pengalihan TERAKHIR untuk banyak transaksi sekaligus: [id => baris].
 *
 * Dipakai daftar transaksi dan Monitoring, yang menampilkan puluhan baris
 * sekali muat — satu kueri untuk seluruh halaman, bukan satu per baris.
 */
function pic_pengalihan_peta(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    try {
        $tanda = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT transaction_id, pic_lama, pic_baru, tanggal, bulan_mulai
                               FROM pic_pengalihan
                              WHERE transaction_id IN ($tanda) ORDER BY id");
        $st->execute($ids);
        $out = [];
        // Ditimpa berurutan: yang tersisa adalah pengalihan TERAKHIR, yaitu
        // yang menjelaskan nama PIC yang tercetak di baris itu sekarang.
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int) $r['transaction_id']] = $r;
        }
        return $out;
    } catch (Throwable $e) {
        return [];   // migrasi 120 belum jalan
    }
}

function pic_pengalihan_page(PDO $pdo): void
{
    if (!can('manage_pic_target')) { flash('Halaman ini untuk Asisten Manager & Administrasi.'); redirect_to('dashboard'); }
    $pid = current_property_id();

    $semuaPic = _pa_daftar_pic($pdo, $pid);
    $dari     = trim((string) getv('dari', ''));
    $baris    = $dari !== '' ? _pa_transaksi_pic($pdo, $pid, $dari) : [];
    $riwayat  = _pa_riwayat($pdo, $pid);

    /* Bawaan: pengalihan hari ini, income pindah mulai BULAN INI. Kontrak yang
       berjalan atau diperpanjang di bulan pengalihan sudah dikerjakan PIC
       barunya, jadi income bulan itu memang miliknya. Bulan-bulan sebelumnya
       tetap milik PIC lama. Angkanya tetap bisa diubah di formulir. */
    $hariIni   = date('Y-m-d');
    $bulanDepan = date('Y-m');

    layout('Pengalihan PIC Client', function () use ($semuaPic, $dari, $baris, $riwayat, $hariIni, $bulanDepan) {
        ?>
        <div class="card" style="margin-bottom:14px">
            <h3 style="margin:0 0 6px">Pengalihan PIC Client</h3>
            <p class="muted" style="margin:0 0 12px;max-width:70ch">
                Memindahkan kontrak yang sedang berjalan ke PIC lain — PIC barunya langsung bisa
                membuka dan memperpanjangnya. <strong>Income bulan-bulan yang sudah lewat tetap
                tercatat atas nama PIC lama</strong>; yang berpindah hanya sejak bulan yang Anda
                tetapkan di bawah. Laporan bulan lalu tidak berubah.
            </p>
            <form method="get" class="form-grid" style="align-items:end">
                <input type="hidden" name="r" value="pic_pengalihan">
                <div>
                    <label>PIC Lama</label>
                    <select name="dari" onchange="this.form.submit()">
                        <option value="">— pilih PIC —</option>
                        <?php foreach ($semuaPic as $nama => $st): ?>
                        <option value="<?= h($nama) ?>" <?= $dari === $nama ? 'selected' : '' ?>>
                            <?= h($nama) ?><?= $st === 'active' ? '' : ' · ' . h($st) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        </div>

        <?php if ($dari !== ''): ?>
        <form method="post" action="?r=pic_pengalihan_save">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="dari" value="<?= h($dari) ?>">
            <div class="card" style="margin-bottom:14px">
                <div class="form-grid" style="align-items:end">
                    <div>
                        <label>PIC Baru <span class="muted" style="font-weight:400">(untuk yang dicentang)</span></label>
                        <select name="ke" required>
                            <option value="">— pilih —</option>
                            <?php foreach ($semuaPic as $nama => $st): if ($nama === $dari || $st === 'luar-master') continue; ?>
                            <option value="<?= h($nama) ?>"><?= h($nama) ?><?= $st === 'active' ? '' : ' · ' . h($st) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="help">Bisa dialihkan ke beberapa orang: centang sebagiannya, simpan, lalu ulangi.</div>
                    </div>
                    <div>
                        <label>Tanggal Pengalihan</label>
                        <input type="date" name="tanggal" value="<?= h($hariIni) ?>" required>
                        <div class="help">Tanggal formulir kertasnya ditandatangani.</div>
                    </div>
                    <div>
                        <label>Income Pindah Mulai Bulan</label>
                        <input type="month" name="bulan" value="<?= h($bulanDepan) ?>" required>
                        <div class="help">Bulan sebelum ini tetap milik <strong><?= h($dari) ?></strong>.</div>
                    </div>
                    <div class="wide">
                        <label>Keterangan</label>
                        <input type="text" name="alasan" maxlength="255" placeholder="mis. Zulfikar mengundurkan diri — formulir pengalihan 8 Des 2026">
                    </div>
                </div>
            </div>

            <div class="card">
                <h4 style="margin:0 0 8px">Transaksi yang dipegang <?= h($dari) ?> — <?= count($baris) ?> baris</h4>
                <?php if (!$baris): ?>
                <p class="muted" style="margin:0">Tidak ada transaksi aktif atas nama PIC ini.</p>
                <?php else: ?>
                <?= dft_cari_layar('#paTabel tbody tr', 'Cari client, perusahaan, atau unit') ?>
                <table class="dft" id="paTabel">
                    <thead><tr>
                        <th style="width:34px"><input type="checkbox" id="pa_semua"></th>
                        <th>No. TRX</th><th>Client</th><th>Unit</th><th>Periode</th>
                        <th class="angka">Nilai</th><th>Status</th><th>Catatan</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($baris as $b):
                        $aktif  = ($b['end_date'] ?? '') >= date('Y-m-d');
                        $dibagi = (int) $b['dibagi'] > 0;
                    ?>
                        <tr<?= $dibagi ? ' style="opacity:.55"' : '' ?>>
                            <td><input type="checkbox" name="trx[]" value="<?= (int) $b['id'] ?>" <?= $dibagi ? 'disabled' : '' ?>></td>
                            <td>#<?= (int) $b['id'] ?></td>
                            <td><?= klien_html($b['brand_name'], $b['perusahaan']) ?></td>
                            <td><?= unit_html((string) $b['master_code']) ?> <span class="muted"><?= h((string) $b['module']) ?></span></td>
                            <td><?= h(periode_teks($b['start_date'], $b['end_date'])) ?></td>
                            <td class="angka">Rp <?= number_format((float) $b['final_amount'], 0, ',', '.') ?></td>
                            <td><?= $aktif ? 'berjalan' : 'selesai' ?></td>
                            <td class="muted">
                                <?= $dibagi ? 'Income dibagi ke beberapa PIC — alihkan lewat dokumennya.' : '' ?>
                                <?= (int) $b['pernah'] > 0 ? 'Pernah dialihkan.' : '' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div style="margin-top:12px">
                    <button class="btn primary" type="submit">Alihkan yang Dicentang</button>
                </div>
                <?php endif; ?>
            </div>
        </form>
        <script>
        (function () {
            var all = document.getElementById('pa_semua');
            if (!all) return;
            all.addEventListener('change', function () {
                document.querySelectorAll('input[name="trx[]"]:not([disabled])')
                    .forEach(function (c) { if (!c.closest('tr').hidden) c.checked = all.checked; });
            });
        })();
        </script>
        <?php endif; ?>

        <div class="card" style="margin-top:14px">
            <h4 style="margin:0 0 8px">Riwayat Pengalihan</h4>
            <?php if (!$riwayat): ?>
            <p class="muted" style="margin:0">Belum ada pengalihan yang tercatat.</p>
            <?php else: ?>
            <?= dft_cari_layar('#paRiwayat tbody tr', 'Cari client, perusahaan, atau PIC') ?>
            <table class="dft" id="paRiwayat">
                <thead><tr><th>Tanggal</th><th>No. TRX</th><th>Client</th><th>Dari</th><th>Ke</th><th>Income sejak</th><th>Keterangan</th><th>Dicatat</th></tr></thead>
                <tbody>
                <?php foreach ($riwayat as $r): ?>
                    <tr>
                        <td><?= h((string) $r['tanggal']) ?></td>
                        <td>#<?= (int) $r['transaction_id'] ?></td>
                        <td><?= klien_html($r['brand_name'], $r['perusahaan']) ?></td>
                        <td><?= h((string) $r['pic_lama']) ?></td>
                        <td><strong><?= h((string) $r['pic_baru']) ?></strong></td>
                        <td><?= h((string) $r['bulan_mulai']) ?></td>
                        <td class="muted"><?= h((string) ($r['alasan'] ?? '')) ?></td>
                        <td class="muted"><?= h((string) ($r['created_by'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
        <?php
    });
}

/**
 * Menyimpan pengalihan.
 *
 * Satu transaksi basis data untuk semua baris: kalau ada satu yang gagal,
 * tidak ada yang berubah — pengalihan setengah jadi lebih sulit ditelusuri
 * daripada yang belum dikerjakan sama sekali.
 */
function pic_pengalihan_save(PDO $pdo): void
{
    verify_csrf();
    if (!can('manage_pic_target')) { flash('Anda tidak berhak mengalihkan PIC.'); redirect_to('dashboard'); }

    $pid     = current_property_id();
    $dari    = trim((string) post('dari', ''));
    $ke      = trim((string) post('ke', ''));
    $tanggal = trim((string) post('tanggal', ''));
    $bulan   = trim((string) post('bulan', ''));
    $alasan  = trim((string) post('alasan', ''));
    $ids     = array_values(array_unique(array_map('intval', (array) post('trx', []))));

    $kembali = ['dari' => $dari];
    if ($dari === '' || $ke === '')              { flash('PIC lama dan PIC baru harus dipilih.'); redirect_to('pic_pengalihan', $kembali); }
    if ($dari === $ke)                           { flash('PIC baru sama dengan PIC lama.'); redirect_to('pic_pengalihan', $kembali); }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) { flash('Tanggal pengalihan tidak sah.'); redirect_to('pic_pengalihan', $kembali); }
    if (!preg_match('/^\d{4}-\d{2}$/', $bulan))  { flash('Bulan mulai income tidak sah.'); redirect_to('pic_pengalihan', $kembali); }
    if (!$ids)                                   { flash('Centang dulu transaksi yang mau dialihkan.'); redirect_to('pic_pengalihan', $kembali); }

    $oleh = function_exists('clara_pelaku') ? clara_pelaku() : '';
    $n = 0; $lewat = [];

    $pdo->beginTransaction();
    try {
        $amb = $pdo->prepare("SELECT id, pic_name,
                                     (SELECT COUNT(*) FROM transaction_pic_splits s WHERE s.transaction_id = t.id) AS dibagi
                                FROM transactions t
                               WHERE t.id = ? AND t.property_id = ? AND t.deleted_at IS NULL");
        $ubahTrx = $pdo->prepare('UPDATE transactions SET pic_name = ? WHERE id = ?');
        // Hanya baris yang memang milik PIC lama (atau belum bernama) yang
        // berpindah — kalau sebagian bulan sudah dialihkan ke orang lain,
        // pengalihan ini tidak boleh ikut mencaploknya.
        $ubahAlo = $pdo->prepare("UPDATE transaction_allocations SET pic_name = ?
                                   WHERE transaction_id = ? AND period_key >= ?
                                     AND (pic_name = ? OR pic_name IS NULL OR pic_name = '')");
        $catat = $pdo->prepare('INSERT INTO pic_pengalihan
            (property_id, transaction_id, pic_lama, pic_baru, tanggal, bulan_mulai, alasan, created_by)
            VALUES (?,?,?,?,?,?,?,?)');

        foreach ($ids as $id) {
            $amb->execute([$id, $pid]);
            $t = $amb->fetch(PDO::FETCH_ASSOC);
            if (!$t)                                   { $lewat[] = "#$id tidak ditemukan"; continue; }
            if ((string) $t['pic_name'] !== $dari)     { $lewat[] = "#$id bukan lagi milik $dari"; continue; }
            if ((int) $t['dibagi'] > 0)                { $lewat[] = "#$id income-nya dibagi"; continue; }

            $ubahTrx->execute([$ke, $id]);
            $ubahAlo->execute([$ke, $id, $bulan, $dari]);
            $catat->execute([$pid, $id, $dari, $ke, $tanggal, $bulan, $alasan ?: null, $oleh ?: null]);
            $n++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash('Gagal mengalihkan: ' . $e->getMessage() . ' Tidak ada perubahan disimpan.');
        redirect_to('pic_pengalihan', $kembali);
    }

    log_activity($pdo, 'pic_pengalihan', 'transactions', null,
        ['dari' => $dari, 'ke' => $ke, 'jumlah' => $n, 'bulan_mulai' => $bulan]);

    $pesan = "$n transaksi dialihkan dari $dari ke $ke. Income sebelum $bulan tetap atas nama $dari.";
    if ($lewat) $pesan .= ' Dilewati: ' . implode('; ', array_slice($lewat, 0, 5))
                        . (count($lewat) > 5 ? ' (+' . (count($lewat) - 5) . ' lagi)' : '') . '.';
    flash($pesan);
    redirect_to('pic_pengalihan', $kembali);
}
