<?php
declare(strict_types=1);

/* Jejak pengalihan PIC dipakai di formulir Edit Transaksi (lihat PIC Dealing).
   Halamannya sendiri punya route terpisah; yang dibutuhkan di sini hanya
   fungsi pembacanya. */
require_once __DIR__ . '/pic_pengalihan.php';

/**
 * Siapa yang menginput sebuah transaksi. Transaksi terbitan dokumen ("Dari SKP
 * ...") dibuat sistem saat dokumennya disetujui; penginputnya pembuat dokumen.
 */
function trx_penginput(array $t): string
{
    $pembuat = trim((string) ($t['skp_pembuat'] ?? ''));
    $dariDok = preg_match('/^Dari (SKP|SKS|FU|Form)/i', (string) ($t['remarks'] ?? '')) === 1;
    return $dariDok && $pembuat !== '' ? $pembuat : (trim((string) ($t['created_by'] ?? '')) ?: '-');
}

function transactions_page(PDO $pdo): void
{
    $module     = getv('module', 'media');
    $search     = trim(getv('search', ''));
    $filterPic  = getv('pic', '');
    $dateFrom   = getv('date_from', '');
    $dateTo     = getv('date_to', '');

    $page    = max(1, (int) getv('page', 1));
    $perPage = 25;

    // Status dokumen TERAKHIR milik transaksi ini. Dipakai untuk menyaring di
    // WHERE sekaligus mengisi kolom keterangan di daftar.
    // Penawaran PAKET melahirkan beberapa transaksi dari satu dokumen: hanya
    // satu yang dicatat sebagai transaction_id dokumen (wakilnya), sisanya
    // menunjuk balik lewat transactions.skp_id. Mencari lewat transaction_id
    // saja membuat komponen lain dianggap "tanpa dokumen" — ikut tampil dan
    // ikut terhitung padahal dokumennya sedang direvisi.
    // Dokumen terakhir = id terbesar di antara (dokumen ber-transaction_id ini) dan
    // (dokumen yang ditunjuk skp_id). transaction_id unik, jadi tiap cabang paling
    // banyak satu baris dan keduanya memakai indeks. Bentuk lama "… OR …
    // ORDER BY id DESC LIMIT 1" memaksa pemindaian tabel per baris: ±350 ms
    // untuk satu bulan Kalender, hasilnya sama persis.
    $skpSub = fn(string $kol) => "(SELECT s2.$kol FROM skp_documents s2
                     WHERE s2.id = GREATEST(
                         COALESCE((SELECT x.id FROM skp_documents x WHERE x.transaction_id = t.id AND x.property_id = t.property_id), 0),
                         COALESCE((SELECT y.id FROM skp_documents y WHERE y.id = t.skp_id AND y.property_id = t.property_id), 0)))";

    $where  = ['t.module = :module', 't.deleted_at IS NULL', 't.property_id = :property_id'];
    $params = [':module' => $module, ':property_id' => current_property_id()];

    // Role 'sales' hanya melihat transaksi miliknya (PIC = dirinya, atau yang
    // ia buat) -- sama dengan Penawaran, SKP, dan laporan. Disaring di server:
    // menyembunyikan baris di tampilan saja tidak menutup ?pic=/export/URL.
    [$scopeSql, $scopeP] = current_sales_scope_sql_named($pdo, current_property_id());
    if ($scopeSql !== '') {
        $where[] = substr($scopeSql, 5);            // buang prefiks ' AND '
        $params  = array_merge($params, $scopeP);
    }

    // Daftar ini DIMAKSUDKAN sejajar dengan perhitungan income, dan sebagian
    // besar memang begitu — tetapi belum sepenuhnya, jadi jangan dibaca sebagai
    // jaminan. Laporan (app/pages/laporan.php) hanya membuang baris yang
    // dibatalkan; ia tidak melihat status dokumen sama sekali. Maka transaksi
    // yang alokasinya sudah terbentuk tetapi dokumennya ditolak, sedang
    // direvisi, atau belum diteken klien akan TETAP terhitung di laporan
    // sementara barisnya disaring keluar dari sini — persis gejala "angka
    // muncul di laporan sementara transaksinya tak bisa ditemukan di mana pun"
    // yang ingin dicegah komentar ini.
    //
    // Untuk melihat baris mana saja yang sedang dalam keadaan itu:
    //   php scripts/cek_tersembunyi.php --bulan=YYYY-MM
    // Kalau menutup celahnya, yang dibetulkan adalah ALOKASInya (jangan dibangun
    // sebelum diteken) — bukan saringan di bawah ini yang dilonggarkan.
    //
    // Kesepakatan BARU (sejak aturan tanda tangan berlaku) baru tampil setelah
    // diteken client; sebelum itu berkasnya tertahan di menu SKP, bukan hilang.
    // Kesepakatan LAMA tetap tampil apa adanya, karena angkanya pun masih
    // terhitung — memberlakukan aturan ini surut akan membuat ratusan transaksi
    // yang sedang berjalan lenyap dari layar padahal masih masuk laporan.
    //
    // Transaksi yang BELUM punya dokumen selalu ditampilkan: tombol "Buat SKP"
    // ada di daftar ini, jadi menyembunyikannya membuat dokumennya mustahil
    // dibuat — dan alokasinya memang sudah terhitung sejak transaksinya dibuat.
    // Dokumen yang SEDANG DIBONGKAR tidak pernah tampil, sekalipun kontraknya
    // lama. Yang ditolak maupun yang dibuka kembali untuk revisi berarti isinya
    // sedang dipertanyakan — menahannya tetap di daftar membuat angka yang belum
    // pasti terbaca seperti sudah pasti. Ia muncul lagi begitu dokumennya
    // selesai diperbaiki dan menempuh persetujuan ulang.
    // Mode "belum masuk laporan": justru menampilkan yang biasanya disembunyikan.
    //
    // Saringan di bawah ini menyembunyikan transaksi yang dokumennya ditolak,
    // sedang direvisi, atau belum diteken — itu benar untuk daftar sehari-hari.
    // Akibatnya transaksi semacam itu tidak terlihat DI MANA PUN: tidak di
    // daftar ini, tidak di laporan. Nilainya sudah terlanjur diinput orang,
    // lalu lenyap tanpa satu tempat pun yang menyebutnya. Mode ini tempat itu.
    $belum = getv('belum') === '1';
    if ($belum) {
        $where[] = "NOT EXISTS (SELECT 1 FROM transaction_allocations a WHERE a.transaction_id = t.id)";
    } else {
        $where[] = "COALESCE(" . $skpSub('status') . ", '') <> 'rejected'";
        $where[] = "NOT (COALESCE(" . $skpSub('status') . ", '') = 'draft'
                         AND COALESCE(" . $skpSub('revisi_ke') . ", 0) > 0)";

        $ttdMulai = ttd_wajib_mulai($pdo);
        if ($ttdMulai !== '') {
            $where[] = "(COALESCE(" . $skpSub('status') . ", '') IN ('', 'signed')
                         OR DATE(t.created_at) < :ttd_mulai)";
            $params[':ttd_mulai'] = $ttdMulai;
        }
    }
    // Tanpa batas tanggal, saringan "ditolak / sedang direvisi" di atas sudah
    // cukup — tidak ada aturan tambahan di sini.

    if ($search !== '') {
        $where[] = trx_cari_sql($search, $params);
    }
    if ($filterPic !== '') {
        $where[]           = 't.pic_name = :pic';
        $params[':pic']    = $filterPic;
    }
    if ($dateFrom !== '' && $dateTo !== '') {
        // Overlap: transaksi yang menyentuh range ini (termasuk recurring panjang)
        $where[]              = 't.start_date <= :date_to AND t.end_date >= :date_from';
        $params[':date_from'] = $dateFrom;
        $params[':date_to']   = $dateTo;
    } elseif ($dateFrom !== '') {
        $where[]              = 't.end_date >= :date_from';
        $params[':date_from'] = $dateFrom;
    } elseif ($dateTo !== '') {
        $where[]            = 't.start_date <= :date_to';
        $params[':date_to'] = $dateTo;
    }

    $whereStr = implode(' AND ', $where);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM transactions t LEFT JOIN master_clients c ON c.id = t.client_id WHERE ' . $whereStr);
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $sql  = 'SELECT t.*, c.company_name, c.brand_name, (' . recurring_match_sql('t') . ') AS is_recurring,
                    ' . pembayaran_select_sql('t') . ',
                    ' . $skpSub('id') . ' AS skp_id,
                    ' . $skpSub('skp_no') . ' AS skp_no,
                    ' . $skpSub('status') . ' AS skp_status,
                    ' . $skpSub('signed_at') . ' AS skp_signed_at,
                    ' . $skpSub('created_by') . ' AS skp_pembuat,
                    ' . $skpSub('approved_by') . ' AS skp_penyetuju,
                    -- Ada tidaknya alokasi bulanan. Transaksi tanpa alokasi
                    -- berdiri di daftar ini lengkap dengan nilainya, tetapi
                    -- TIDAK menyumbang serupiah pun ke laporan mana pun — dan
                    -- dari layar tidak ada bedanya dengan yang sudah jalan.
                    (SELECT COUNT(*) FROM transaction_allocations a WHERE a.transaction_id = t.id) AS alok_n
             FROM transactions t
             LEFT JOIN master_clients c ON c.id = t.client_id
             WHERE ' . $whereStr . '
             ORDER BY t.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $picsStmt = $pdo->prepare("SELECT name FROM master_pic WHERE status='active' AND property_id = ? ORDER BY name");
    $picsStmt->execute([current_property_id()]);
    $pics = $picsStmt->fetchAll();
    // Sales hanya punya datanya sendiri: pilihan PIC lain cuma menghasilkan
    // daftar kosong, jadi tidak ditawarkan.
    if (($scopeSaya = current_sales_scope($pdo, current_property_id())) !== null) {
        $pics = array_values(array_filter($pics, fn($p) => $p['name'] === $scopeSaya['pic']));
    }
    $moduleLabel = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];
    $isFiltered  = $search !== '' || $filterPic !== '' || $dateFrom !== '' || $dateTo !== '';

    // Berapa transaksi modul ini yang nilainya tidak masuk laporan mana pun.
    $belumN = ['n' => 0, 'nilai' => 0.0];
    try {
        // Ikut dibatasi per-sales: angka ringkasan tidak boleh membocorkan
        // jumlah/nilai transaksi milik sales lain.
        [$bSql, $bP] = current_sales_scope_sql($pdo, current_property_id(), 't.pic_name', 't.created_by');
        $bq = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(final_amount),0) nilai
                               FROM transactions t
                              WHERE t.module = ? AND t.property_id = ? AND t.deleted_at IS NULL
                                AND t.status <> 'cancelled'
                                AND NOT EXISTS (SELECT 1 FROM transaction_allocations a WHERE a.transaction_id = t.id)" . $bSql);
        $bq->execute(array_merge([$module, current_property_id()], $bP));
        $belumN = $bq->fetch(PDO::FETCH_ASSOC) ?: $belumN;
    } catch (Throwable $e) { /* ringkasan saja */ }

    $paginationBase = '?r=transactions&module=' . urlencode($module)
        . ($belum ? '&belum=1' : '')
        . ($search !== '' ? '&search=' . urlencode($search) : '')
        . ($filterPic !== '' ? '&pic=' . urlencode($filterPic) : '')
        . ($dateFrom !== '' ? '&date_from=' . urlencode($dateFrom) : '')
        . ($dateTo !== '' ? '&date_to=' . urlencode($dateTo) : '');

    /* Rombongan perpanjangan dihitung SEKALI di sini, bukan di dalam tabel:
       baris yang satu rombongan memakai hasil yang sama, jadi satu penawaran
       empat lokasi cukup satu kueri, bukan empat. */
    $grupPerpanjangan = [];
    $memoGrup = [];
    foreach ($rows as $r) {
        $kunci = trim((string) ($r['bundle_id'] ?? '')) !== ''
            ? 'b:' . $r['bundle_id']
            : 'k:' . ($r['client_id'] ?? '') . '|' . ($r['module'] ?? '') . '|'
                . ($r['start_date'] ?? '') . '|' . ($r['end_date'] ?? '') . '|' . ($r['pic_name'] ?? '');
        if (!array_key_exists($kunci, $memoGrup)) {
            $memoGrup[$kunci] = array_column(trx_grup_perpanjangan($pdo, $r, current_property_id()), 'master_code');
        }
        $grupPerpanjangan[(int) $r['id']] = $memoGrup[$kunci];
    }

    /* Keterangan pengalihan PIC untuk baris yang tampil — satu kueri untuk
       seluruh halaman, bukan satu per baris. Tanpa ini, PIC baru melihat
       namanya di kolom PIC tanpa tahu dari siapa kontrak itu berpindah. */
    $alihBaris = pic_pengalihan_peta($pdo, array_column($rows, 'id'));
    layout('Input Transaksi ' . ($moduleLabel[$module] ?? strtoupper($module)), function () use ($alihBaris, $module, $rows, $pics, $search, $filterPic, $dateFrom, $dateTo, $isFiltered, $page, $totalPages, $totalRows, $perPage, $paginationBase, $belum, $belumN, $grupPerpanjangan) {
        ?>
        <div class="dft-alat">
            <?php if (can('manage_transactions')): ?>
                <a class="btn" href="?r=transaction_form&module=<?= h($module) ?>">+ Tambah Transaksi</a>
            <?php endif; ?>
            <div class="kanan">
                <?php /* Modul yang sedang dibuka ikut terbawa — kalau tidak, orang
                         yang sedang menyisir Gudang disodori 500 pasang lintas modul. */ ?>
                <a class="btn light" href="?r=transaction_overlaps<?= $module ? '&module=' . h($module) : '' ?>" style="color:#92400e;border-color:#fcd34d">⚠ Cek Overlap</a>
                <?php /* Export ikut izin Export Laporan seperti tombol export lain; isinya
                         tetap disaring per PIC bila izin itu diberikan ke sales. */ ?>
                <?php if (can('export_reports')): ?><a class="btn light" href="?r=export_transactions_xlsx&module=<?= h($module) ?>&search=<?= urlencode($search) ?>&pic=<?= urlencode($filterPic) ?>&date_from=<?= h($dateFrom) ?>&date_to=<?= h($dateTo) ?>">⬇ Export Excel</a><?php endif; ?>
            </div>
        </div>
        <?php /* Transaksi yang nilainya tidak masuk laporan mana pun. Sebagian
                 memang disembunyikan dari daftar ini dengan sengaja (dokumennya
                 ditolak / sedang direvisi / belum diteken) — dan justru karena itu
                 tidak ada satu tempat pun yang menyebutkan keberadaannya. */ ?>
        <?php if ($belum): ?>
        <div class="dft-info merah">
            Menampilkan <strong>hanya transaksi yang nilainya belum masuk laporan</strong>, termasuk yang biasanya
            disembunyikan dari daftar ini. Alasannya tertulis di bawah nilai masing-masing.
            <a href="?r=transactions&module=<?= h($module) ?>"><u><strong>Kembali ke daftar biasa</strong></u></a>
        </div>
        <?php elseif (!empty($belumN['n'])): ?>
        <a href="?r=transactions&module=<?= h($module) ?>&belum=1" class="dft-info merah">
            <strong><?= (int) $belumN['n'] ?> transaksi &middot; <?= money((float) $belumN['nilai']) ?> belum masuk laporan mana pun.</strong>
            Sebagian disembunyikan dari daftar ini karena dokumennya ditolak, sedang direvisi, atau belum diteken client.
            <u>Lihat daftarnya</u>
        </a>
        <?php endif; ?>

        <form method="get" class="dft-saring">
            <input type="hidden" name="r" value="transactions">
            <input type="hidden" name="module" value="<?= h($module) ?>">
            <?php if ($belum): ?><input type="hidden" name="belum" value="1"><?php endif; ?>
            <?= dft_cari('search', $search, 'Cari client, perusahaan, unit, atau nomor dokumen', str_replace('&search=' . urlencode($search), '', $paginationBase)) ?>
            <select name="pic" aria-label="PIC dealing">
                <option value="">Semua PIC</option>
                <?php foreach ($pics as $p): ?>
                    <option value="<?= h($p['name']) ?>" <?= $filterPic === $p['name'] ? 'selected' : '' ?>><?= h($p['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <label>Berjalan <input type="date" name="date_from" value="<?= h($dateFrom) ?>" aria-label="Berjalan sejak" placeholder="dari"></label>
            <label>s/d <input type="date" name="date_to" value="<?= h($dateTo) ?>" aria-label="Berjalan sampai" placeholder="sampai"></label>
            <button type="submit">Cari</button>
            <?php if ($isFiltered): ?><a class="btn light" href="?r=transactions&module=<?= h($module) ?><?= $belum ? '&belum=1' : '' ?>">Reset</a><?php endif; ?>
        </form>

        <div class="table-wrap">
            <table class="dft">
                <thead>
                    <tr>
                        <th>Unit</th><th>Client / Perusahaan</th><th>Periode sewa</th>
                        <th class="angka">Nilai</th><th>PIC</th><th>Diinput</th><th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="7" class="dft-kosong"><b><?= $isFiltered ? 'Tidak ada yang cocok' : 'Belum ada transaksi' ?></b><?= $isFiltered ? 'Coba kata yang lebih pendek, atau tekan Reset.' : '' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= unit_html($row['master_code'], $search) ?><span class="kecil">#<?= (int) $row['id'] ?></span></td>
                        <td>
                            <?= klien_html($row['brand_name'], $row['company_name'], $search) ?>
                            <?= !empty($row['invoice_no']) ? '<span class="kecil">' . cari_tandai($row['invoice_no'], $search) . '</span>' : '' ?>
                            <?php if (can('view_payments') || can('manage_payments')): ?><a href="?r=payment_form&id=<?= (int) $row['id'] ?>" title="Invoice & pembayaran"><?= pembayaran_badge((string) $row['bayar_status'], (bool) $row['bayar_lewat']) ?></a><?php endif; ?>
                        </td>
                        <td><span class="rapat"><?= h(periode_teks($row['start_date'], $row['end_date'])) ?></span>
                            <?php if (($row['billing_method'] ?? '') === 'spread'): ?>
                                <br><span class="pil" style="background:#dbeafe;color:#1d4ed8">Recurring</span>
                            <?php elseif (!empty($row['recurring_flag'])): ?>
                                <br><span class="pil" title="Ditandai Recurring saat diinput" style="background:#dbeafe;color:#0369a1">Recurring</span>
                            <?php elseif (!empty($row['is_recurring'])): ?>
                                <br><span class="pil" title="Terdeteksi otomatis: client dan unit yang sama di bulan bersebelahan" style="background:#fef3c7;color:#92400e">Recurring otomatis</span>
                            <?php endif; ?>
                        </td>
                        <td class="angka"><?= money($row['final_amount']) ?><span class="kecil"><?= h(satuan_singkat($row['pricing_type'])) ?></span>
                            <?php /* Transaksi tanpa alokasi bulanan tidak menyumbang serupiah
                                     pun ke Dashboard maupun Laporan. Nilainya tetap tercetak di
                                     kolom ini, jadi tanpa penanda ini orang membaca daftarnya
                                     lalu mengira angkanya sudah masuk. Alasannya ikut disebut,
                                     karena yang menentukan tindakannya memang alasannya. */ ?>
                            <?php if ((int) ($row['alok_n'] ?? 0) === 0):
                                $ds = (string) ($row['skp_status'] ?? '');
                                $alasan = match (true) {
                                    $ds === 'draft'     => 'dokumennya masih draft',
                                    $ds === 'submitted' => 'menunggu persetujuan',
                                    $ds === 'rejected'  => 'dokumennya dikembalikan',
                                    $ds === 'approved' && empty($row['skp_signed_at']) => 'menunggu TTD client',
                                    $ds === ''          => 'belum pernah dihitung',
                                    default             => 'alokasinya belum dibangun',
                                }; ?>
                            <span class="awas merah" title="Nilai ini tidak muncul di Dashboard maupun Laporan mana pun">belum masuk laporan</span>
                            <span class="kecil"><?= h($alasan) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= h($row['pic_name'] ?? '-') ?>
                            <?php if (!empty($alihBaris[(int) $row['id']])): $al = $alihBaris[(int) $row['id']]; ?>
                            <span class="kecil">&#8644; dialihkan dari <?= h((string) $al['pic_lama']) ?>
                                <br><?= h(tgl_teks((string) $al['tanggal'])) ?> &middot; income sejak <?= h((string) $al['bulan_mulai']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php /* Transaksi terbitan dokumen lahir saat dokumennya disetujui,
                                     jadi created_by lama berisi nama PENYETUJU. Yang menginput
                                     adalah pembuat dokumennya. */
                            $penyetuju = trim((string) ($row['skp_penyetuju'] ?? ''));
                            $pengubah  = trim((string) ($row['updated_by'] ?? '')); ?>
                            <?= h(trx_penginput($row)) ?>
                            <span class="kecil rapat"><?= h(tgl_teks($row['created_at'] ?? null)) ?>, <?= h(substr((string) ($row['created_at'] ?? ''), 11, 5)) ?></span>
                            <?php if ($penyetuju !== ''): ?><span class="kecil">Disetujui: <?= h($penyetuju) ?></span><?php endif; ?>
                            <?php if ($pengubah !== ''): ?><span class="kecil">Diubah: <?= h($pengubah) ?></span><?php endif; ?>
                        </td>
                        <td><div class="dft-aksi">
                            <?php
                            /* Dokumen konfirmasi transaksi ini. Kalau belum ada → tombol Buat,
                               kalau sudah → tombol membuka dokumennya. Penting untuk
                               perpanjangan yang ditinggal sebelum SKP-nya dilengkapi:
                               transaksinya sudah terbit, jadi harus ada jalan kembali. */
                            $docBtn = ['cl' => 'SKP', 'gudang' => 'SKS', 'media' => 'Form Utilities'][$module] ?? 'SKP';
                            ?>
                            <?php if (can('manage_skp')): ?>
                                <?php if (!empty($row['skp_id'])): ?>
                                <a class="btn light utama" title="<?= h((string) ($row['skp_no'] ?: 'draft')) ?> · <?= h((string) $row['skp_status']) ?>"
                                   href="?r=skp_form&id=<?= (int) $row['skp_id'] ?>"><?= h($docBtn) ?> ✓</a>
                                <?php else: ?>
                                <a class="btn light" title="Transaksi ini belum punya dokumen konfirmasi — buat sekarang"
                                   href="?r=skp_form&transaction_id=<?= (int) $row['id'] ?>">Buat <?= h($docBtn) ?></a>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (can('manage_transactions')): ?><a class="btn light" href="?r=transaction_edit&id=<?= (int) $row['id'] ?>">Edit</a><?php endif; ?>
                            <a class="btn light" href="?r=allocation_detail&id=<?= (int) $row['id'] ?>">Alokasi</a>
                            <?php /* Perpanjangan TIDAK lewat Surat Penawaran: kontraknya sudah
                                     berjalan, jadi langsung periode baru lalu dokumen konfirmasi.
                                     Satu penawaran bisa menjual beberapa lokasi sekaligus; kalau
                                     baris ini satu rombongan dengan yang lain, tombolnya
                                     memperpanjang SEMUANYA sekali klik dan menyebut jumlahnya. */ ?>
                            <?php if (can('manage_transactions') && can('manage_skp')):
                                $grupRow = $grupPerpanjangan[(int) $row['id']] ?? []; ?>
                            <?php if (count($grupRow) >= 2): ?>
                            <a class="btn light" title="Perpanjang <?= count($grupRow) ?> lokasi sekaligus (<?= h(implode(', ', $grupRow)) ?>) — satu dokumen konfirmasi untuk semuanya"
                               href="?r=transaction_renew_group&id=<?= (int) $row['id'] ?>">Perpanjang <?= count($grupRow) ?> lokasi</a>
                            <?php else: ?>
                            <a class="btn light" title="Perpanjang kontrak ini — data tersalin, tinggal sesuaikan tanggal, lalu langsung ke dokumen konfirmasi (tanpa Surat Penawaran)"
                               href="?r=transaction_form&module=<?= h($module) ?>&renew_from=<?= (int) $row['id'] ?>&to_skp=1">Perpanjang</a>
                            <?php endif; ?>
                            <?php endif; ?>
                            <?php if (current_role() === 'superadmin'): ?>
                            <button type="button" class="btn bahaya" data-hapus="<?= (int) $row['id'] ?>">Hapus</button>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= dft_halaman($page, $totalPages, $totalRows, $perPage, fn(int $n) => $paginationBase . '&page=' . $n) ?>

        <?php if (current_role() === 'superadmin'): ?>
        <dialog class="dft-dialog" id="dlgHapus" aria-labelledby="dlgHapusJudul">
            <form method="post" action="?r=transaction_delete">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="module" value="<?= h($module) ?>">
                <input type="hidden" name="kembali" value="<?= h(substr($paginationBase, 1) . '&page=' . $page) ?>">
                <input type="hidden" name="id">
                <h3 id="dlgHapusJudul">Hapus sampai ke dokumennya?</h3>
                <p class="muted" data-isi="client"></p>
                <ul data-isi="isi"></ul>
                <div class="dft-info merah" data-isi="awas"></div>
                <label for="dlgJenis">Alasan</label>
                <select name="jenis" id="dlgJenis">
                    <option value="salah_input">Salah input</option>
                    <option value="dobel">Dobel / duplikat</option>
                    <option value="batal">Client batal</option>
                    <option value="lainnya">Lainnya</option>
                </select>
                <input name="alasan" maxlength="200" placeholder="Catatan (boleh kosong)" aria-label="Catatan" style="margin-top:8px">
                <p class="muted" style="margin-top:10px">Bisa dikembalikan utuh lewat Pengajuan Hapus Data, tab Riwayat.</p>
                <footer>
                    <button type="button" class="btn light" data-tutup>Batal</button>
                    <button type="submit" class="btn warn" disabled>Hapus semuanya</button>
                </footer>
            </form>
        </dialog>
        <script>
        (function () {
            var d = document.getElementById('dlgHapus'), f = d.querySelector('form'), kirim = f.querySelector('[type=submit]');
            var el = function (n) { return d.querySelector('[data-isi=' + n + ']'); }, urut = 0;
            document.addEventListener('click', function (e) {
                var b = e.target.closest('[data-hapus]');
                if (!b) return;
                var ini = ++urut;
                f.elements.id.value = b.dataset.hapus;
                f.elements.alasan.value = '';
                kirim.disabled = true;
                el('client').textContent = 'Memeriksa dokumen yang terkait…';
                el('isi').hidden = true; el('isi').textContent = ''; el('awas').textContent = '';
                d.showModal();
                fetch('?r=transaction_delete_info&id=' + b.dataset.hapus, { credentials: 'same-origin' })
                    .then(function (r) { if (!r.ok) throw 0; return r.json(); })
                    .then(function (j) {
                        if (ini !== urut) return;
                        el('client').textContent = j.client;
                        j.isi.forEach(function (x) {
                            var li = document.createElement('li'), k = document.createElement('span'), v = document.createElement('b');
                            k.textContent = x[0]; v.textContent = x[1]; li.append(k, v); el('isi').append(li);
                        });
                        el('isi').hidden = false;
                        el('awas').textContent = j.awas;
                        kirim.disabled = false;
                    })
                    .catch(function () {
                        if (ini === urut) el('client').textContent = 'Rinciannya gagal dimuat, jadi belum ada yang dihapus. Tutup lalu coba lagi.';
                    });
            });
            f.addEventListener('submit', function () { setTimeout(function () { kirim.disabled = true; }); });
            d.querySelector('[data-tutup]').addEventListener('click', function () { d.close(); });
        })();
        </script>
        <?php endif; ?>
        <?php
    });
}

/**
 * Apa saja yang ikut terhapus bila satu transaksi dihapus: dokumennya
 * (SKP / SKS / Form Utilities), Surat Penawaran asalnya, dan transaksi lain
 * yang dipayungi dokumen yang sama. Transaksi tanpa dokumen berdiri sendiri.
 */
function trx_rantai_hapus(PDO $pdo, int $pid, array $trx): array
{
    require_once __DIR__ . '/deletion_request.php';
    $id = (int) $trx['id'];
    $st = $pdo->prepare('SELECT id, skp_no, doc_type, transaction_id FROM skp_documents
                          WHERE property_id = ? AND deleted_at IS NULL AND (id = ? OR transaction_id = ?)
                          ORDER BY (id = ?) DESC, id DESC LIMIT 1');
    $st->execute([$pid, (int) ($trx['skp_id'] ?? 0), $id, (int) ($trx['skp_id'] ?? 0)]);
    $dok   = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $skpId = (int) ($dok['id'] ?? 0);

    $t = $pdo->prepare('SELECT t.id, t.master_code, COALESCE(SUM(a.amount), 0) AS income
                          FROM transactions t LEFT JOIN transaction_allocations a ON a.transaction_id = t.id
                         WHERE t.property_id = ? AND t.deleted_at IS NULL AND (t.id = ?' . ($skpId ? ' OR t.skp_id = ? OR t.id = ?' : '') . ')
                         GROUP BY t.id, t.master_code ORDER BY t.master_code');
    $t->execute($skpId ? [$pid, $id, $skpId, (int) $dok['transaction_id']] : [$pid, $id]);
    $semua = $t->fetchAll(PDO::FETCH_ASSOC);

    $r = _dr_rantai($pdo, $pid, $skpId);
    if (!$skpId) {
        $b = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM transaction_payments WHERE transaction_id = ? AND deleted_at IS NULL');
        $b->execute([$id]);
        $r['dibayar'] = (float) $b->fetchColumn();
    }
    $jenis = $dok ? _dr_jenis((string) $dok['doc_type']) : '';
    return [
        'skp_id'   => $skpId,
        'dok'      => $dok,
        'jenis'    => $jenis,
        'dok_nama' => $dok ? $jenis . ' ' . ($dok['skp_no'] ?: 'draft #' . $skpId) : '',
        'offer_no' => (int) $r['offer_id'] > 0 ? ((string) $r['offer_no'] ?: 'draft #' . (int) $r['offer_id']) : '',
        'trx'      => $semua,
        'income'   => array_sum(array_map(fn($x) => (float) $x['income'], $semua)),
        'dibayar'  => (float) $r['dibayar'],
        'kontrak'  => (int) $r['kontrak'],
    ];
}

/** Isi dialog hapus, dibaca saat tombolnya ditekan. */
function transaction_delete_info(PDO $pdo): void
{
    header('Content-Type: application/json; charset=utf-8');
    if (current_role() !== 'superadmin') { http_response_code(403); echo '{}'; return; }
    $pid = current_property_id();
    $st = $pdo->prepare('SELECT t.*, c.company_name, c.brand_name FROM transactions t
                         LEFT JOIN master_clients c ON c.id = t.client_id
                         WHERE t.id = ? AND t.property_id = ? AND t.deleted_at IS NULL');
    $st->execute([(int) getv('id', 0), $pid]);
    $trx = $st->fetch(PDO::FETCH_ASSOC);
    if (!$trx) { http_response_code(404); echo '{}'; return; }

    $r    = trx_rantai_hapus($pdo, $pid, $trx);
    $kode = array_column($r['trx'], 'master_code');
    $isi  = [];
    if ($r['dok'])             $isi[] = [$r['jenis'], $r['dok']['skp_no'] ?: 'draft #' . $r['skp_id']];
    if ($r['offer_no'] !== '') $isi[] = ['Surat Penawaran', $r['offer_no']];
    $isi[] = ['Transaksi', count($kode) > 1 ? count($kode) . ' lokasi: ' . implode(', ', $kode) : '#' . (int) $trx['id'] . ' · ' . $trx['master_code']];
    $isi[] = ['Keluar dari income', $r['income'] > 0 ? money($r['income']) : 'Rp 0 (belum masuk laporan)'];
    $awas = [];
    if ($r['dibayar'] > 0) $awas[] = 'Client sudah membayar ' . money($r['dibayar']) . '.';
    if ($r['kontrak'] > 0) $awas[] = 'Permintaan kontraknya sudah diajukan ke Legal.';
    echo json_encode([
        'client' => klien_teks($trx['brand_name'], $trx['company_name']) . ' · ' . periode_teks($trx['start_date'], $trx['end_date']),
        'isi'    => $isi,
        'awas'   => implode(' ', $awas),
    ], JSON_UNESCAPED_UNICODE);
}

/**
 * Super Admin menghapus transaksi sampai ke akarnya.
 *
 * Jalurnya sama dengan Pengajuan Hapus yang disetujui: tercatat di Riwayat dan
 * bisa dipulihkan utuh dari sana. Bila dokumennya sedang diajukan orang lain,
 * pengajuan itulah yang ditutup, supaya tidak ada yang tertinggal menunggu.
 */
function transaction_delete(PDO $pdo): void
{
    if (current_role() !== 'superadmin') {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    verify_csrf();
    $pid    = current_property_id();
    $id     = (int) post('id');
    $module = (string) post('module', 'cl');
    // Kembali ke daftar dengan saringan dan halaman yang tadi dibuka.
    parse_str((string) post('kembali'), $dari);
    $balik = array_filter(array_intersect_key($dari, array_flip(['search', 'pic', 'date_from', 'date_to', 'belum', 'page'])), 'is_string');

    $st = $pdo->prepare('SELECT t.*, c.company_name, c.brand_name FROM transactions t
                         LEFT JOIN master_clients c ON c.id = t.client_id
                         WHERE t.id = ? AND t.deleted_at IS NULL AND t.property_id = ?');
    $st->execute([$id, $pid]);
    $trx = $st->fetch(PDO::FETCH_ASSOC);
    if (!$trx) {
        flash('Transaksi tidak ditemukan atau sudah dihapus.');
        redirect_to('transactions', ['module' => $module] + $balik);
    }
    $rantai = trx_rantai_hapus($pdo, $pid, $trx);
    $skpId  = $rantai['skp_id'];
    $jenis  = array_key_exists((string) post('jenis'), _dr_jenis_alasan()) ? (string) post('jenis') : 'lainnya';
    $catat  = trim((string) post('alasan')) ?: 'Dihapus langsung oleh Super Admin';
    // Yang tertulis jabatannya, bukan nama operatornya dan bukan nama orang
    // yang tidak menghapus. Akun yang menekan tombolnya ada di Activity Log.
    $pelaku = clara_pelaku_terdaftar() ? trim((string) ($_SESSION['user']['name'] ?? '')) : 'Super Admin';

    $pdo->beginTransaction();
    try {
        $w = $pdo->prepare("SELECT * FROM deletion_requests WHERE property_id = ? AND status = 'menunggu' AND "
            . ($skpId ? 'skp_id = ?' : 'skp_id IS NULL AND transaction_id = ?') . ' ORDER BY id LIMIT 1 FOR UPDATE');
        $w->execute([$pid, $skpId ?: $id]);
        $aju = $w->fetch(PDO::FETCH_ASSOC);
        if (!$aju) {
            $nk = $pdo->prepare('SELECT COALESCE(SUM(final_amount), 0) FROM transactions WHERE id IN ('
                . implode(',', array_map(fn($x) => (int) $x['id'], $rantai['trx'])) . ')');
            $nk->execute();
            $pdo->prepare("INSERT INTO deletion_requests
                (property_id, skp_id, transaction_id, doc_no, doc_type, module, client_name, master_code,
                 periode, nilai, pic_name, alasan, jenis, status, requested_by, requested_user_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'menunggu',?,?)")
                ->execute([
                    $pid, $skpId ?: null, $id,
                    $skpId ? ($rantai['dok']['skp_no'] ?: null) : 'Transaksi #' . $id,
                    $rantai['dok']['doc_type'] ?? null, $trx['module'], $trx['company_name'] ?: null,
                    mb_substr(implode(', ', array_column($rantai['trx'], 'master_code')), 0, 60),
                    date('d/m/Y', strtotime($trx['start_date'])) . ' s/d ' . date('d/m/Y', strtotime($trx['end_date'])),
                    (float) $nk->fetchColumn(), $trx['pic_name'] ?: null, $catat, $jenis, $pelaku,
                    (int) ($_SESSION['user']['id'] ?? 0),
                ]);
            $aju = ['id' => (int) $pdo->lastInsertId(), 'skp_id' => $skpId, 'transaction_id' => $id, 'offer_id' => 0, 'alasan' => $catat];
        }
        [$nTrx, $nAlok, $rp] = _dr_hapus_satu($pdo, $pid, $aju, $pelaku);
        if ($nTrx === 0) throw new RuntimeException('Transaksi ini baru saja dihapus orang lain.');
        $pdo->prepare("UPDATE deletion_requests
                          SET status = 'dihapus', decided_by = ?, decided_role = 'Super Admin', decided_at = NOW(),
                              decision_note = ?, executed_by = ?, executed_at = NOW(), alokasi_dilepas = ?, rupiah_dilepas = ?
                        WHERE id = ? AND property_id = ?")
            ->execute([$pelaku, mb_substr($catat, 0, 500), $pelaku, $nAlok, $rp, (int) $aju['id'], $pid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Gagal menghapus: ' . $e->getMessage() . ' Tidak ada perubahan disimpan.');
        redirect_to('transactions', ['module' => $trx['module']] + $balik);
    }
    audit($pdo, 'soft_delete', 'transactions', (string) $id,
        ['pengajuan' => (int) $aju['id'], 'dokumen' => $rantai['dok_nama'], 'penawaran' => $rantai['offer_no'],
         'transaksi' => array_column($rantai['trx'], 'id'), 'rupiah_dilepas' => $rp], $trx);
    $hapus = array_filter([$rantai['dok_nama'], $rantai['offer_no'] !== '' ? 'Penawaran ' . $rantai['offer_no'] : '', $nTrx . ' transaksi']);
    flash('Terhapus: ' . implode(', ', $hapus) . '. '
        . ($rp > 0 ? 'Income berkurang ' . money($rp) . '. ' : 'Income tidak berubah. ')
        . 'Keliru? Pulihkan di Pengajuan Hapus Data, tab Riwayat.');
    redirect_to('transactions', ['module' => $trx['module']] + $balik);
}

/**
 * Batalkan SATU komponen paket (atau transaksi mana pun) — dipakai utk "batal
 * sebagian" paket bundling. Wajib oleh manajer (approve_skp) DENGAN ALASAN.
 * Soft-delete + simpan cancel_reason + hapus alokasi, atomik & ter-audit.
 * Komponen lain dalam paket tetap berjalan. Lihat [[project-bundling-package]].
 */
function transaction_cancel(PDO $pdo): void
{
    require_permission('approve_skp');   // gate manajer
    verify_csrf();
    $id     = (int) post('id');
    $reason = trim((string) post('reason'));
    $back   = post('return') ?: 'transactions';
    $backId = (int) post('return_id');
    if (!$id) { redirect_to('transactions'); }
    if ($reason === '') {
        flash('Alasan pembatalan wajib diisi.');
        $back === 'offer_view' && $backId ? redirect_to('offer_view', ['id' => $backId]) : redirect_to('transactions');
    }
    $pid = current_property_id();
    $st = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND deleted_at IS NULL AND property_id = ?');
    $st->execute([$id, $pid]);
    $trx = $st->fetch();
    if (!$trx) {
        flash('Transaksi tidak ditemukan atau sudah dibatalkan.');
        $back === 'offer_view' && $backId ? redirect_to('offer_view', ['id' => $backId]) : redirect_to('transactions');
    }
    // Khusus komponen PAKET (punya bundle_id). Transaksi tunggal dibatalkan lewat
    // jalur hapus standar (superadmin) — jaga pemisahan wewenang.
    if (empty($trx['bundle_id'])) {
        flash('Aksi ini hanya untuk komponen paket.');
        redirect_to('transactions', ['module' => $trx['module']]);
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE transactions SET deleted_at = ?, deleted_by = ?, cancel_reason = ? WHERE id = ? AND property_id = ?')
            ->execute([date('Y-m-d H:i:s'), $_SESSION['user']['email'] ?? 'system', $reason, $id, $pid]);
        $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?')->execute([$id, $pid]);
        $pdo->prepare('DELETE FROM transaction_pic_splits WHERE transaction_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM price_steps WHERE transaction_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    audit($pdo, 'cancel_component', 'transactions', (string) $id, ['reason' => $reason, 'bundle_id' => $trx['bundle_id'] ?? null], (array) $trx);
    flash('Komponen (transaksi #' . $id . ') dibatalkan. Alasan tercatat.');
    $back === 'offer_view' && $backId ? redirect_to('offer_view', ['id' => $backId]) : redirect_to('transactions', ['module' => $trx['module']]);
}

function deleted_transactions_page(PDO $pdo): void
{
    if (current_role() !== 'superadmin') {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    $pid = current_property_id();
    $q   = trim((string) getv('q', ''));
    $per = 25;
    $par = [$pid];
    $w   = 't.deleted_at IS NOT NULL AND t.property_id = ?';
    if ($q !== '') {
        $w .= ' AND ' . cari_sql($q, ['c.company_name', 'c.brand_name', 't.master_code', 't.pic_name', 't.cancel_reason', "CONCAT('#', t.id)"], $par);
    }
    $dari = 'FROM transactions t LEFT JOIN master_clients c ON c.id = t.client_id WHERE ' . $w;
    $n = $pdo->prepare("SELECT COUNT(*) $dari");
    $n->execute($par);
    $total = (int) $n->fetchColumn();
    $nHal  = max(1, (int) ceil($total / $per));
    $hal   = min($nHal, max(1, (int) getv('page', 1)));
    $stmt  = $pdo->prepare("SELECT t.*, c.company_name, c.brand_name $dari ORDER BY t.deleted_at DESC, t.id DESC LIMIT $per OFFSET " . (($hal - 1) * $per));
    $stmt->execute($par);
    $rows = $stmt->fetchAll();

    // Kolomnya kadang berisi e-mail, kadang nama. Akun operator ditulis
    // jabatannya; akun yang menekan tombolnya tetap ada di Activity Log.
    $orang = [];
    foreach ($pdo->query("SELECT u.email, u.name, u.role, EXISTS (SELECT 1 FROM master_pic p WHERE p.user_id = u.id AND p.status = 'active') AS pelaku FROM users u")->fetchAll() as $u) {
        $sebut = $u['role'] === 'superadmin' && !$u['pelaku'] ? 'Super Admin' : (string) $u['name'];
        $orang[mb_strtolower((string) $u['email'])] = $orang[mb_strtolower((string) $u['name'])] = $sebut;
    }

    layout('Transaksi Dihapus', function () use ($rows, $q, $total, $nHal, $hal, $per, $orang) {
        $modul = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];
        ?>
        <div class="dft-alat">
            <span class="muted">Transaksi di sini tidak lagi terhitung di laporan mana pun.</span>
            <div class="kanan"><a class="btn light" href="?r=deletion_request&tab=riwayat">Pulihkan lewat Riwayat Hapus</a></div>
        </div>
        <form method="get" class="dft-saring">
            <input type="hidden" name="r" value="deleted_transactions">
            <?= dft_cari('q', $q, 'Cari client, perusahaan, unit, PIC, atau alasan', '?r=deleted_transactions') ?>
            <button type="submit">Cari</button>
        </form>
        <div class="table-wrap">
            <table class="dft mobile-cards">
                <thead><tr><th>Unit</th><th>Client / Perusahaan</th><th>Periode sewa</th><th class="angka">Nilai</th><th>PIC</th><th>Alasan</th><th>Dihapus</th></tr></thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr class="mc-full"><td colspan="7" class="dft-kosong"><b><?= $q !== '' ? 'Tidak ada yang cocok' : 'Belum ada transaksi yang dihapus' ?></b><?= $q !== '' ? 'Coba kata yang lebih pendek.' : '' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $row): $oleh = trim((string) $row['deleted_by']); ?>
                    <tr>
                        <td data-label="Unit"><?= unit_html($row['master_code'], $q) ?><span class="kecil rapat"><?= h($modul[$row['module']] ?? $row['module']) ?> · #<?= (int) $row['id'] ?></span></td>
                        <td data-label="Client"><?= klien_html($row['brand_name'], $row['company_name'], $q) ?></td>
                        <td data-label="Periode sewa"><?= h(periode_teks($row['start_date'], $row['end_date'])) ?></td>
                        <td data-label="Nilai" class="angka"><?= money($row['final_amount']) ?></td>
                        <td data-label="PIC"><?= cari_tandai($row['pic_name'] ?: '—', $q) ?></td>
                        <td data-label="Alasan"><?= cari_tandai($row['cancel_reason'] ?: '—', $q) ?></td>
                        <td data-label="Dihapus"><?= h($orang[mb_strtolower($oleh)] ?? ($oleh ?: '—')) ?><span class="kecil rapat"><?= h(tgl_teks($row['deleted_at']) . date(' H:i', strtotime((string) $row['deleted_at']))) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= dft_halaman($hal, $nHal, $total, $per, fn(int $h) => '?' . http_build_query(array_filter(['r' => 'deleted_transactions', 'q' => $q, 'page' => $h > 1 ? $h : null]))) ?>
        <?php
    });
}

/**
 * Transaksi lain yang HARUS diperpanjang bersama baris ini.
 *
 * Satu penawaran bisa menjual beberapa lokasi sekaligus (mis. satu client
 * memegang GF-005 s.d GF-008 pada periode yang sama). Memperpanjangnya satu
 * per satu berarti empat kali mengisi formulir yang sama dan empat dokumen
 * terpisah — padahal bagi client itu satu kesepakatan.
 *
 * Dua cara mengenali satu rombongan:
 *   1. bundle_id sama — ikatan yang dibuat saat penawaran paket diterbitkan;
 *   2. tanpa bundle_id: client, modul, PIC, dan PERIODE persis sama, dengan
 *      kode lokasi yang berbeda-beda. Ini untuk transaksi yang diketik
 *      langsung, tanpa penawaran.
 *
 * Baris berkode SAMA yang berulang sengaja TIDAK digabungkan: itu pola atrium
 * yang dijual beberapa PIC untuk satu acara, bukan paket beberapa lokasi.
 *
 * Mengembalikan daftar transaksi (termasuk baris ini sendiri), terurut kode.
 */
/**
 * Periode berikutnya untuk sebuah kontrak: [mulai, akhir].
 *
 * Panjangnya mengikuti pola kontrak lama —
 *   1–31 Jan (bulan kalender penuh) → 1–28 Feb
 *   15 Jan–14 Feb (pas sebulan)     → 15 Feb–14 Mar
 *   25 Sep–4 Okt (tidak bulanan)    → 5–14 Okt (jumlah hari sama)
 */
function trx_periode_berikutnya(string $mulai, string $akhir): array
{
    if ($mulai === '' || $akhir === '') return ['', ''];
    $s0 = new DateTimeImmutable($mulai);
    $e0 = new DateTimeImmutable($akhir);
    $ns = $e0->modify('+1 day');
    $penuh = $s0->format('j') === '1'
        && $e0->format('Y-m-d') === $e0->modify('last day of this month')->format('Y-m-d');
    $bulanPas = 0;
    for ($i = 1; $i <= 24; $i++) {
        if ($s0->modify('+' . $i . ' month')->format('Y-m-d') === $ns->format('Y-m-d')) { $bulanPas = $i; break; }
    }
    if ($penuh) {
        $bulan = max(1, ((int) $e0->format('Y') - (int) $s0->format('Y')) * 12
            + ((int) $e0->format('n') - (int) $s0->format('n')) + 1);
        $ne = $ns->modify('+' . ($bulan - 1) . ' month')->modify('last day of this month');
    } elseif ($bulanPas > 0) {
        $ne = $ns->modify('+' . $bulanPas . ' month')->modify('-1 day');
    } else {
        $ne = $ns->modify('+' . max(0, (int) $s0->diff($e0)->days) . ' day');
    }
    return [$ns->format('Y-m-d'), $ne->format('Y-m-d')];
}

/**
 * Perpanjang SATU ROMBONGAN transaksi sekaligus.
 *
 * Satu penawaran bisa menjual beberapa lokasi; bagi client itu satu
 * kesepakatan, jadi perpanjangannya pun satu kali isi dan SATU dokumen
 * konfirmasi untuk semua lokasinya — tidak perlu kembali membuat Surat
 * Penawaran.
 *
 * Halaman ini memperlihatkan dulu apa saja yang akan ikut diperpanjang dan
 * periode barunya; baru setelah dikirim transaksinya dibuat.
 */
function transaction_renew_group(PDO $pdo): void
{
    require_permission('manage_transactions');
    if (!can('manage_skp')) { flash('Perpanjangan butuh izin Kelola SKP.'); redirect_to('transactions'); }
    $pid = current_property_id();
    $id  = (int) getv('id', post('id'));
    $st = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
    $st->execute([$id, $pid]);
    $asal = $st->fetch(PDO::FETCH_ASSOC);
    if (!$asal) { flash('Transaksi tidak ditemukan.'); redirect_to('transactions'); }
    trx_jaga_cakupan_sales($pdo, $asal);

    $grup = trx_grup_perpanjangan($pdo, $asal, $pid);
    [$mulaiBaru, $akhirBaru] = trx_periode_berikutnya((string) $asal['start_date'], (string) $asal['end_date']);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $mulai = (string) post('start_date', $mulaiBaru);
        $akhir = (string) post('end_date', $akhirBaru);
        if ($mulai === '' || $akhir === '' || $akhir < $mulai) {
            flash('Periode baru belum benar — tanggal akhir tidak boleh mendahului tanggal mulai.');
            redirect_to('transaction_renew_group', ['id' => $id]);
        }
        // Ikatan baru untuk rombongan ini. Dipakai juga oleh dokumen
        // konfirmasinya untuk menyusun daftar lokasinya.
        $bundleBaru = (int) ($pdo->query('SELECT COALESCE(MAX(bundle_id),0)+1 FROM transactions')->fetchColumn() ?: 1);
        $idBaru = [];
        $pdo->beginTransaction();
        try {
            foreach ($grup as $src) {
                $baris = $src;
                // Yang TIDAK ikut tersalin: identitas baris, ikatan dokumen &
                // penawaran lama, nomor/ tanggal invoice & kontrak, serta jejak
                // perubahan. Semuanya milik periode yang lama.
                foreach (['id', 'skp_id', 'offer_item_id', 'invoice_no', 'invoice_date', 'invoice_due',
                          'invoice_amount', 'contract_no', 'contract_date', 'renewal_status', 'renewal_note',
                          'renewal_updated_at', 'renewal_updated_by', 'created_at', 'updated_at', 'updated_by',
                          'deleted_at', 'deleted_by', 'cancel_reason'] as $k) unset($baris[$k]);
                $baris['bundle_id']  = $bundleBaru;
                $baris['start_date'] = $mulai;
                $baris['end_date']   = $akhir;
                $baris['period_key'] = substr($mulai, 0, 7);
                $baris['status']     = 'posted';
                $baris['created_by'] = clara_pelaku();
                $kolom = array_keys($baris);
                $pdo->prepare('INSERT INTO transactions (' . implode(', ', $kolom) . ') VALUES ('
                    . implode(', ', array_map(fn($k) => ':' . $k, $kolom)) . ')')->execute($baris);
                $baru = (int) $pdo->lastInsertId();
                $idBaru[] = $baru;
                audit($pdo, 'create', 'transactions', (string) $baru,
                    ['perpanjangan_dari' => (int) $src['id'], 'rombongan' => $bundleBaru]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            flash('Perpanjangan gagal disimpan: ' . $e->getMessage());
            redirect_to('transaction_renew_group', ['id' => $id]);
        }

        // Alokasi bulanan belum dihitung: periode baru masih harus lewat paraf,
        // persetujuan Manager, dan tanda tangan client. Dibangun saat dokumennya
        // diteken — sama seperti perpanjangan satu lokasi.
        $in = implode(',', array_fill(0, count($idBaru), '?'));
        $pdo->prepare("DELETE FROM transaction_allocations WHERE property_id = ? AND transaction_id IN ($in)")
            ->execute(array_merge([$pid], $idBaru));

        require_once __DIR__ . '/skp_modules.php';
        $docType = match ($asal['module'] ?? 'cl') { 'gudang' => 'sks', 'media' => 'fu', default => 'skp' };
        $nilai = 0.0;
        foreach ($grup as $src) $nilai += (float) ($src['final_amount'] ?? 0);
        $pdo->prepare(
            'INSERT INTO skp_documents (property_id, doc_type, module, client_id, contact_id, master_code,
                 start_date, end_date, unit_rate, total_amount, pic_name, transaction_id, status,
                 status_sewa, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,\'draft\',\'Perpanjangan\',?)'
        )->execute([
            $pid, $docType, $asal['module'] ?? 'cl',
            $asal['client_id'] ?: null, $asal['contact_id'] ?: null, $asal['master_code'] ?? null,
            $mulai, $akhir, (float) ($asal['unit_rate'] ?? 0), $nilai,
            $asal['pic_name'] ?? null, $idBaru[0], clara_pelaku(),
        ]);
        $skpId = (int) $pdo->lastInsertId();
        // SEMUA transaksi rombongan ini menunjuk ke dokumen yang sama.
        $pdo->prepare("UPDATE transactions SET skp_id = ? WHERE property_id = ? AND id IN ($in)")
            ->execute(array_merge([$skpId, $pid], $idBaru));
        audit($pdo, 'create', 'skp_documents', (string) $skpId,
            ['perpanjangan_rombongan' => $bundleBaru, 'lokasi' => count($idBaru)]);

        flash(count($idBaru) . ' lokasi diperpanjang ke periode ' . $mulai . ' s/d ' . $akhir
            . ' dan tercatat dalam SATU dokumen ' . skp_doc_short($docType)
            . '. Lengkapi isinya di bawah ini.');
        redirect_to('skp_form', ['id' => $skpId, 'renew' => 1]);
    }

    $rp = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $stClient = $pdo->prepare('SELECT company_name FROM master_clients WHERE id = ?');
    $stClient->execute([(int) $asal['client_id']]);
    $namaClient = (string) ($stClient->fetchColumn() ?: 'Client');
    layout('Perpanjang ' . count($grup) . ' Lokasi', function () use ($grup, $asal, $mulaiBaru, $akhirBaru, $id, $rp, $namaClient) {
        ?>
        <form class="panel" method="post" action="?r=transaction_renew_group" data-konf="<?= h(json_encode([
            'client_id' => (int) $asal['client_id'], 'client' => $namaClient,
            'unit' => implode(', ', array_column($grup, 'master_code')), 'kode' => implode('|', array_column($grup, 'master_code')),
            'lama_mulai' => (string) $asal['start_date'], 'lama_selesai' => (string) $asal['end_date'],
            'total' => array_sum(array_map(fn($g) => (float) ($g['final_amount'] ?? 0), $grup)),
        ], JSON_UNESCAPED_UNICODE)) ?>">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="id" value="<?= (int) $id ?>">
            <p style="margin-top:0">
                <strong><?= h($namaClient) ?></strong> &mdash;
                <?= count($grup) ?> lokasi berikut diperpanjang <strong>sekaligus</strong> dan masuk ke
                <strong>satu dokumen konfirmasi</strong>. Periode lama:
                <?= h((string) $asal['start_date']) ?> s/d <?= h((string) $asal['end_date']) ?>.
            </p>
            <div class="table-wrap">
                <table class="data" style="width:100%">
                    <thead><tr><th>Kode</th><th>Keterangan</th><th>Luas</th><th style="text-align:right">Nilai</th></tr></thead>
                    <tbody>
                    <?php foreach ($grup as $g): ?>
                        <tr>
                            <td><strong><?= h((string) $g['master_code']) ?></strong></td>
                            <td><?= h((string) ($g['content_note'] ?? '-')) ?></td>
                            <td><?= h((string) ($g['area_sqm'] ?? '-')) ?></td>
                            <td style="text-align:right"><?= $rp($g['final_amount'] ?? 0) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:14px">
                <div><label>Mulai periode baru</label><input type="date" name="start_date" required value="<?= h($mulaiBaru) ?>"></div>
                <div><label>Akhir periode baru</label><input type="date" name="end_date" required value="<?= h($akhirBaru) ?>"></div>
            </div>
            <div class="help" style="margin-top:8px">
                Tanggalnya sudah dimajukan mengikuti pola kontrak lama &mdash; <strong>periksa dulu</strong>,
                baru simpan. Nilainya masuk laporan setelah client menandatangani dokumennya.
            </div>
            <div style="display:flex;gap:10px;margin-top:14px">
                <button type="submit">Perpanjang <?= count($grup) ?> lokasi</button>
                <a class="btn secondary" href="?r=transactions&module=<?= h((string) $asal['module']) ?>">Batal</a>
            </div>
        </form>
        <?php
    });
}

function trx_grup_perpanjangan(PDO $pdo, array $row, int $pid): array
{
    $bundle = trim((string) ($row['bundle_id'] ?? ''));
    if ($bundle !== '') {
        $st = $pdo->prepare(
            'SELECT * FROM transactions
              WHERE property_id = ? AND bundle_id = ? AND deleted_at IS NULL
              ORDER BY master_code, id'
        );
        $st->execute([$pid, $bundle]);
        $grup = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($grup) >= 2) return $grup;
    }
    if (empty($row['client_id']) || empty($row['start_date']) || empty($row['end_date'])) return [$row];
    $st = $pdo->prepare(
        'SELECT * FROM transactions
          WHERE property_id = ? AND deleted_at IS NULL AND client_id = ? AND module = ?
            AND start_date = ? AND end_date = ? AND COALESCE(pic_name,\'\') = ?
          ORDER BY master_code, id'
    );
    $st->execute([$pid, (int) $row['client_id'], (string) $row['module'],
        (string) $row['start_date'], (string) $row['end_date'], (string) ($row['pic_name'] ?? '')]);
    $grup = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    // Harus benar-benar beberapa LOKASI, bukan satu lokasi yang terulang.
    $kode = array_unique(array_map(fn($t) => (string) $t['master_code'], $grup));
    return count($grup) >= 2 && count($kode) === count($grup) ? $grup : [$row];
}

function transaction_form(PDO $pdo): void
{
    $module = getv('module', 'media');
    // Offer-first: input transaksi manual baru dinonaktifkan — mulai dari Surat
    // Penawaran → DEAL → Buat Konfirmasi (approve = transaksi terbit). Perpanjangan
    // kontrak (renew_from) tetap diizinkan.
    if (!getv('renew_from') && get_setting($pdo, 'offer_first', '1') === '1') {
        flash('Input transaksi langsung dinonaktifkan (offer-first). Mulai dari Surat Penawaran → DEAL → Buat Konfirmasi.');
        redirect_to(can('manage_offers') ? 'offers' : 'dashboard');
    }
    $masters = masterOptions($pdo, $module);
    $clients = $pdo->query("SELECT id, company_name, brand_name FROM master_clients WHERE status='active' ORDER BY company_name")->fetchAll();
    $allContacts = $pdo->query("SELECT id, client_id, name FROM master_client_contacts WHERE status='active' ORDER BY name")->fetchAll();
    $picsStmt2 = $pdo->prepare("SELECT name FROM master_pic WHERE status='active' AND property_id = ? ORDER BY name");
    $picsStmt2->execute([current_property_id()]);
    $pics = $picsStmt2->fetchAll();
    $referrers = $pdo->query("SELECT name FROM master_referrer WHERE status='active' ORDER BY name")->fetchAll();
    $moduleLabel = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];
    $linkedPic = null;
    $uid = $_SESSION['user']['id'] ?? null;
    if ($uid) {
        $lpStmt = $pdo->prepare("SELECT name FROM master_pic WHERE user_id = ? AND status = 'active' AND property_id = ? LIMIT 1");
        $lpStmt->execute([$uid, current_property_id()]);
        $linkedPic = $lpStmt->fetchColumn() ?: null;
    }

    // Prefill perpanjangan kontrak (dari Papan Renewal): muat transaksi sumber
    $prefill = null;
    $renewFrom = (int) getv('renew_from', 0);
    if ($renewFrom) {
        $rfStmt = $pdo->prepare(
            "SELECT t.*, c.company_name, c.brand_name
             FROM transactions t
             LEFT JOIN master_clients c ON c.id = t.client_id
             WHERE t.id = ? AND t.property_id = ? AND t.deleted_at IS NULL LIMIT 1"
        );
        $rfStmt->execute([$renewFrom, current_property_id()]);
        if ($src = $rfStmt->fetch()) {
            $clientLabel = (string)($src['company_name'] ?? '');
            if (!empty($src['brand_name'])) $clientLabel .= ' (' . $src['brand_name'] . ')';
            $masterLabels = array_column($masters, 'label', 'code');
            // Periode baru: mulai sehari setelah kontrak lama berakhir. Panjangnya
            // mengikuti pola kontrak lama —
            //   1–31 Jan (bulan kalender penuh) → 1–28 Feb
            //   15 Jan–14 Feb (pas sebulan)     → 15 Feb–14 Mar
            //   25 Sep–4 Okt (tidak bulanan)    → 5–14 Okt (jumlah hari sama)
            $nextStart = $nextEnd = '';
            if (!empty($src['start_date']) && !empty($src['end_date'])) {
                $s0 = new DateTimeImmutable($src['start_date']);
                $e0 = new DateTimeImmutable($src['end_date']);
                $ns = $e0->modify('+1 day');
                $penuh = $s0->format('j') === '1'
                    && $e0->format('Y-m-d') === $e0->modify('last day of this month')->format('Y-m-d');
                $bulanPas = 0;
                for ($i = 1; $i <= 24; $i++) {
                    if ($s0->modify('+' . $i . ' month')->format('Y-m-d') === $ns->format('Y-m-d')) { $bulanPas = $i; break; }
                }
                if ($penuh) {
                    $bulan = max(1, ((int) $e0->format('Y') - (int) $s0->format('Y')) * 12
                        + ((int) $e0->format('n') - (int) $s0->format('n')) + 1);
                    $ne = $ns->modify('+' . ($bulan - 1) . ' month')->modify('last day of this month');
                } elseif ($bulanPas > 0) {
                    $ne = $ns->modify('+' . $bulanPas . ' month')->modify('-1 day');
                } else {
                    $ne = $ns->modify('+' . max(0, (int) $s0->diff($e0)->days) . ' day');
                }
                $nextStart = $ns->format('Y-m-d');
                $nextEnd   = $ne->format('Y-m-d');
            }
            $prefill = [
                'master_code'   => (string)$src['master_code'],
                'master_label'  => (string)($masterLabels[$src['master_code']] ?? $src['master_code']),
                'client_id'     => (string)($src['client_id'] ?? ''),
                'client_label'  => $clientLabel,
                'contact_id'    => (string)($src['contact_id'] ?? ''),
                'pic_name'      => (string)($src['pic_name'] ?? ''),
                'area_sqm'      => (string)($src['area_sqm'] ?? ''),
                'pricing_type'  => (string)($src['pricing_type'] ?? ''),
                'unit_rate'     => (string)($src['unit_rate'] ?? ''),
                'slots'         => (string)($src['slots'] ?? ''),
                'content_note'  => (string)($src['content_note'] ?? ''),
                'start_date'    => $nextStart,
                'end_date'      => $nextEnd,
                // Setelan yang STRUKTURAL — hampir selalu sama di siklus
                // berikutnya, dan kalau dibiarkan kosong orang harus menebak
                // ulang tiap kali. Inilah yang membuat perpanjangan sebelumnya
                // jatuh ke bulan yang salah: metode pengakuannya tidak ikut
                // terbawa, lalu dipilih seadanya.
                'referrer_name' => (string)($src['referrer_name'] ?? ''),
                'recurring_flag'=> !empty($src['recurring_flag']) ? '1' : '',
                'recognition_month' => ($src['billing_method'] ?? '') === 'spread'
                    ? 'spread'
                    : ((($src['cycle_recognition'] ?? '') === 'cycle_end') ? 'end' : 'start'),
                // Nilai siklus sebelumnya TIDAK diisikan ke kolom harga — harga
                // nego itu kesepakatan satu periode, bukan warisan. Tapi
                // ditampilkan sebagai petunjuk supaya tidak perlu membuka
                // kontrak lama hanya untuk membandingkan.
                'nilai_lama'    => (float)($src['final_amount'] ?: $src['total_calculated']),
            ];
        }
    }

    // Perpanjang dari daftar transaksi: setelah simpan, langsung ke form SKP.
    // Perpanjangan SELALU lewat SKP — penandanya melekat pada perpanjangannya,
    // bukan pada tautan yang dipakai membukanya. Dulu ini bergantung pada
    // parameter to_skp di URL, sehingga siapa pun yang membuka formulirnya
    // tanpa parameter itu (mis. mengetik alamatnya sendiri, atau tautan lama
    // yang tersimpan) membuat perpanjangan yang langsung masuk income tanpa
    // paraf, persetujuan, dan tanda tangan client.
    $toSkp = $renewFrom > 0;

    layout('Tambah Transaksi ' . ($moduleLabel[$module] ?? strtoupper($module)), function () use ($module, $masters, $clients, $allContacts, $pics, $linkedPic, $referrers, $prefill, $toSkp) {
        ?>
        <?php if ($prefill): ?>
        <div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:10px;padding:12px 16px;margin-bottom:14px;font-size:13px;color:#065f46">
            <strong>🔄 Perpanjangan kontrak</strong> — semua terisi dari kontrak sebelumnya, tanggal sudah dimajukan ke periode berikutnya. <strong>Periksa tanggalnya</strong>, lalu simpan.<?php
            if (!empty($prefill['nilai_lama'])): ?>
            <br><span style="color:#6d28d9">Siklus lalu <strong>Rp <?= number_format((float) $prefill['nilai_lama'], 0, ',', '.') ?></strong> — harga nego tidak diwariskan; isi <strong>Override Aktual</strong> hanya bila harga baru hasil nego.</span><?php endif; ?>
            <br><span style="color:#92400e">Belum masuk income sampai SKP-nya disetujui dan diteken client.</span>
            <?php if ($toSkp): ?><br>Setelah disimpan Anda langsung diarahkan ke <strong>form SKP</strong> untuk periode baru ini.<?php endif; ?>
        </div>
        <?php endif; ?>
        <form class="panel panel-anim" method="post" action="?r=transaction_save" style="animation-delay:.05s">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="module" value="<?= h($module) ?>">
            <?php if ($toSkp): ?><input type="hidden" name="to_skp" value="1"><?php endif; ?>
            <div class="form-grid form-anim">
                <div class="wide">
                    <label>Unit / Lokasi</label>
                    <div style="position:relative">
                        <input type="text" id="masterSearch" autocomplete="off" placeholder="Ketik nama unit..." value="<?= h($prefill['master_label'] ?? '') ?>">
                        <input type="hidden" name="master_code" id="master_code" required value="<?= h($prefill['master_code'] ?? '') ?>">
                        <div id="masterDrop"></div>
                    </div>
                </div>
                <div>
                    <label>Client / Perusahaan</label>
                    <div style="position:relative" id="cliPicker">
                        <input type="text" id="cliSearch" autocomplete="off" placeholder="Ketik nama client..." value="<?= h($prefill['client_label'] ?? '') ?>">
                        <input type="hidden" name="client_id" id="client_id" value="<?= h($prefill['client_id'] ?? '') ?>">
                        <div id="cliDrop" style="display:none;position:absolute;left:0;right:0;top:calc(100% + 2px);background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:500;max-height:220px;overflow-y:auto"></div>
                    </div>
                    <div class="help">Ketik nama atau brand untuk mencari, lalu pilih dari daftar.</div>
                </div>
                <div>
                    <label>Contact Person</label>
                    <select name="contact_id" id="contact_id" required>
                        <option value="">- Pilih Client dulu -</option>
                    </select>
                </div>
                <div><label>Luas m2</label><input type="number" step="0.01" name="area_sqm" id="area_sqm" value="<?= h(angka_input($prefill['area_sqm'] ?? 0)) ?>"></div>
                <div><label>Tanggal Mulai</label><input type="date" name="start_date" required value="<?= h($prefill['start_date'] ?? '') ?>"></div>
                <div><label>Tanggal Selesai</label><input type="date" name="end_date" value="<?= h($prefill['end_date'] ?? '') ?>" <?= $module === 'cl' ? 'required' : '' ?>></div>
                <?php if ($module === 'media'): ?>
                <div id="slots_wrap" style="display:none">
                    <label>Jumlah Slot</label>
                    <input type="number" name="slots" id="slots_input" min="1" value="<?= h($prefill['slots'] ?? '1') ?>">
                    <div class="help">1 media = 12 slot video. Isi jumlah slot yang dibeli.</div>
                </div>
                <?php endif; ?>
                <div>
                    <label>Pricing Type</label>
                    <select name="pricing_type" id="pricing_type">
                        <?php
                        $defaultPricing = $prefill['pricing_type'] ?? ($module === 'gudang' ? 'monthly' : 'daily_point');
                        foreach (['daily_point', 'daily_slot', 'daily_area', 'monthly', 'monthly_area', 'fixed'] as $opt): ?>
                            <option value="<?= h($opt) ?>" <?= $defaultPricing === $opt ? 'selected' : '' ?>><?= h($opt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Rate <span class="muted" style="font-weight:400">(Rp)</span></label>
                    <?php /* Bukan type=number: kotak angka ikut berubah kalau di-scroll,
                             dan nilai uang sempat berubah diam-diam karenanya. */ ?>
                    <div style="display:flex;align-items:stretch">
                        <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                        <input type="text" inputmode="numeric" class="override-fmt" data-init="<?= (float) ($prefill['unit_rate'] ?? 0) > 0 ? h($prefill['unit_rate']) : '' ?>"
                               style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right">
                        <input type="hidden" name="unit_rate" id="unit_rate" class="override-val" value="<?= h($prefill['unit_rate'] ?? '0') ?>">
                    </div>
                </div>
                <div><label>Override Aktual</label><input type="text" inputmode="numeric" class="override-fmt" placeholder="Opsional"><input type="hidden" name="override_amount" class="override-val"></div>
                <div>
                    <label>PIC Dealing <?php if ($linkedPic): ?><span style="font-size:11px;font-weight:400;color:var(--primary)">● auto</span><?php endif; ?></label>
                    <?php $picSelected = ($prefill['pic_name'] ?? '') !== '' ? $prefill['pic_name'] : $linkedPic; ?>
                    <select name="pic_name" required>
                        <option value="">- Pilih PIC -</option>
                        <?php foreach ($pics as $pic): ?>
                            <option <?= $pic['name'] === $picSelected ? 'selected' : '' ?>><?= h($pic['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Referral dari <span class="muted" style="font-weight:400">(opsional)</span></label>
                    <select name="referrer_name">
                        <option value="">- Tidak ada referral -</option>
                        <?php foreach ($referrers as $ref): ?>
                            <option><?= h($ref['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="help">Karyawan non-CL yang mereferensikan klien ini. Akan mendapat komisi 1% dari nilai dealing.</div>
                </div>
                <div id="recognition_month_wrap" style="display:none">
                    <label>Nilai Diakui di Bulan</label>
                    <select name="recognition_month" id="recognition_month">
                        <option value="start">Bulan Awal (bulan mulai)</option>
                        <option value="end">Bulan Akhir (bulan selesai)</option>
                        <option value="spread">Dibagi rata tiap bulan</option>
                    </select>
                    <div class="help" id="recognition_help">Transaksi lintas bulan — pilih bulan mana yang dicatat sebagai periode utama.</div>
                </div>
                <div id="peringatan_pricing" class="wide" style="display:none;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;font-size:12.5px;color:#92400e">
                    <strong>Perhatikan Pricing Type.</strong> Kontrak ini lintas bulan tapi pricing-nya harian, jadi nilainya dibagi menurut <strong>jumlah hari tiap bulan kalender</strong> &mdash; bukan satu nilai utuh per siklus bulanan. Untuk kontrak bulanan, pilih <strong>monthly</strong> lalu isi <strong>Rate</strong> dengan harga per bulan.
                </div>
                <div id="cycle_recognition_wrap" style="display:none">
                    <label>Pengakuan per Siklus</label>
                    <select name="cycle_recognition" id="cycle_recognition">
                        <option value="cycle_start">Bulan Awal siklus</option>
                        <option value="cycle_end">Bulan Akhir siklus</option>
                    </select>
                    <div class="help">Revenue tiap siklus diakui di bulan awal atau akhir siklus tersebut.</div>
                </div>
                <div class="wide" style="display:flex;align-items:flex-start;gap:10px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:11px 14px">
                    <input type="checkbox" name="recurring_flag" id="recurring_flag" value="1" style="width:18px;height:18px;flex-shrink:0;margin-top:1px" <?= !empty($prefill['recurring_flag']) ? 'checked' : '' ?>>
                    <label for="recurring_flag" style="margin:0;cursor:pointer">
                        <span style="font-weight:700;color:#0369a1">Recurring</span>
                        <span class="help" style="display:block;margin-top:2px;font-weight:400">Dihitung sebagai Recurring di Dashboard dan Laporan. Menyala sendiri kalau income-nya dibagi rata tiap bulan.</span>
                    </label>
                </div>
                <div class="wide"><label>Materi / Keterangan</label><textarea name="content_note"><?= h($prefill['content_note'] ?? '') ?></textarea></div>
                <div><label>No. Invoice Accurate <span class="muted" style="font-weight:400">(opsional)</span></label><input type="text" name="invoice_no" placeholder="cth. INV-2026/04/001"></div>
            </div>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:16px;animation:_fadeUp .35s cubic-bezier(.22,.68,0,1.2) both;animation-delay:.65s">
                <button type="button" class="btn light" onclick="kalkulasiTotal()" style="background:#0ea5e9;color:#fff">Kalkulasi Total</button>
                <div id="kalkulasi-result" style="display:none;background:#f0fdf4;border:1px solid #86efac;border-radius:8px;padding:10px 18px;font-size:15px">
                    <span style="color:#166534">Kalkulasi: <strong id="kalkulasi-nilai">-</strong> &nbsp;|&nbsp; <span id="kalkulasi-hari">-</span></span><span id="kalkulasi-override"></span>
                </div>
            </div>
            <div id="kalkulasi-spread" style="display:none;margin-top:8px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:10px 18px;font-size:13px;line-height:1.8"></div>
            <div id="overlap-warn" style="display:none;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;margin-top:12px;font-size:13px;color:#92400e"></div>
            <p style="margin-top:14px;animation:_fadeUp .35s cubic-bezier(.22,.68,0,1.2) both;animation-delay:.72s"><button type="submit">Simpan & Hitung Alokasi</button> <a class="btn secondary" href="?r=transactions&module=<?= h($module) ?>">Kembali</a></p>
        </form>
        <div style="margin-top:24px;background:#f8fafc;border:1px solid var(--line);border-radius:10px;padding:18px 22px;font-size:13px;color:#374151">
            <p style="font-weight:700;margin:0 0 10px;font-size:14px;color:#1e293b">Panduan Input Transaksi Recurring (Spread per Bulan)</p>
            <p style="margin:0 0 8px;color:#64748b">Gunakan mode ini untuk kontrak yang revenue-nya dibagi rata ke setiap bulan yang dicakup, bukan diakui sekaligus di satu bulan.</p>
            <ol style="margin:0 0 12px;padding-left:18px;line-height:2">
                <li>Isi <strong>Tanggal Mulai</strong> dan <strong>Tanggal Selesai</strong> — pastikan beda bulan agar opsi muncul.</li>
                <li>Di dropdown <strong>Nilai Diakui di Bulan</strong>, pilih <strong>Spread per Bulan (Recurring)</strong>.</li>
                <li>Isi <strong>Pricing Type</strong> dan <strong>Rate</strong> sesuai kontrak, lalu klik <strong>Kalkulasi Total</strong>.</li>
                <li>Panel estimasi akan tampil — menunjukkan nilai per bulan hasil pembagian rata.</li>
                <li>Jika nilai final berbeda dari kalkulasi (misal: ada diskon atau negosiasi), isi <strong>Override Aktual</strong> lalu klik Kalkulasi lagi untuk memperbarui estimasi.</li>
                <li>Klik <strong>Simpan</strong> — sistem akan membuat alokasi bulanan secara otomatis.</li>
            </ol>
            <p style="margin:0;color:#64748b"><strong>Catatan:</strong> Jika nilai tidak habis dibagi rata, selisih pembulatan dialokasikan ke bulan terakhir. Hasil alokasi final bisa dicek di halaman <em>Detail Alokasi</em> setelah disimpan.</p>
        </div>
        <script>
            // Override Aktual: format ribuan (titik) saat diketik + sinkron ke field
            // tersembunyi. Ditaruh paling awal agar tetap jalan walau ada error JS lain.
            (function () {
                document.querySelectorAll('.override-fmt').forEach(function (inp) {
                    var hidden = inp.parentNode.querySelector('.override-val');
                    var init = inp.dataset.init || '';
                    if (init) inp.value = parseFloat(init).toLocaleString('id-ID');
                    inp.addEventListener('input', function () {
                        var raw = this.value.replace(/\D/g, '');
                        this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                        if (hidden) hidden.value = raw;
                    });
                });
                // Jaring pengaman saat submit: field tersembunyi = nilai terlihat (digit saja).
                document.querySelectorAll('form').forEach(function (f) {
                    f.addEventListener('submit', function () {
                        f.querySelectorAll('.override-fmt').forEach(function (inp) {
                            var hidden = inp.parentNode.querySelector('.override-val');
                            if (hidden) hidden.value = (inp.value || '').replace(/\D/g, '');
                        });
                    });
                });
            })();
            // esc() didefinisikan global di assets/spread-table.js (M2).
            const masters =<?= json_encode($masters, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const byCode = Object.fromEntries(masters.map(m => [m.code, m]));
            const allContacts = <?= json_encode($allContacts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            function filterContacts(selectedContactId) {
                const clientId = document.getElementById('client_id').value;
                const sel = document.getElementById('contact_id');
                sel.innerHTML = '<option value="">- Pilih Contact Person -</option>';
                if (!clientId) return;
                allContacts.filter(c => String(c.client_id) === String(clientId)).forEach(c => {
                    const opt = document.createElement('option');
                    opt.value = c.id;
                    opt.textContent = c.name;
                    if (selectedContactId && String(c.id) === String(selectedContactId)) opt.selected = true;
                    sel.appendChild(opt);
                });
            }

            // Searchable master picker
            (function(){
                const src = document.getElementById('masterSearch');
                const hid = document.getElementById('master_code');
                const dd  = document.getElementById('masterDrop');
                document.body.appendChild(dd);
                dd.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:260px;overflow-y:auto';
                function pos() {
                    if (window.claraPosDrop) { window.claraPosDrop(src, dd, 260);
                        return;
                    }
                    var r = src.getBoundingClientRect();
                    dd.style.top = (r.bottom + 2) + 'px';
                    dd.style.left = r.left + 'px';
                    dd.style.width = r.width + 'px';
                }
                function render(q) {
                    pos();
                    const lq = q.toLowerCase().trim();
                    const list = lq ? masters.filter(m => m.label.toLowerCase().includes(lq) || m.code.toLowerCase().includes(lq)) : masters;
                    dd.innerHTML = '';
                    list.forEach(function(m) {
                        const d = document.createElement('div');
                        d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;gap:8px';
                        d.innerHTML = '<span style="font-weight:600">' + esc(m.label) + '</span><span style="color:var(--muted);font-size:11px;flex-shrink:0">' + esc(m.code) + '</span>';
                        d.addEventListener('mouseover', function(){ this.style.background='#f0fdf4'; });
                        d.addEventListener('mouseout',  function(){ this.style.background=''; });
                        d.addEventListener('mousedown', function(e){
                            e.preventDefault();
                            src.value = m.label; hid.value = m.code; src.style.outline = '';
                            dd.style.display = 'none';
                            hid.dispatchEvent(new Event('change'));
                        });
                        dd.appendChild(d);
                    });
                    if (!list.length) dd.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted)">Tidak ditemukan</div>';
                    dd.style.display = '';
                }
                src.addEventListener('input',  function(){ hid.value = ''; render(this.value); });
                src.addEventListener('focus',  function(){ render(this.value); });
                src.addEventListener('blur',   function(){ setTimeout(function(){ dd.style.display='none'; }, 200); });
                window.addEventListener('scroll', function(){ if (dd.style.display !== 'none') pos(); }, true);
                document.querySelectorAll('form button[type=submit]').forEach(function(btn){
                    btn.addEventListener('click', function(e){
                        if (!hid.value){ e.preventDefault(); e.stopImmediatePropagation(); src.style.outline='2px solid #EF4444'; src.focus(); }
                    });
                });
            })();

            // Searchable client picker
            (function(){
                const cliData = <?= json_encode(array_values($clients), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                const src = document.getElementById('cliSearch');
                const hid = document.getElementById('client_id');
                const dd  = document.getElementById('cliDrop');
                document.body.appendChild(dd);
                dd.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:220px;overflow-y:auto';
                function pos() {
                    if (window.claraPosDrop) { window.claraPosDrop(src, dd, 220);
                        return;
                    }
                    var r = src.getBoundingClientRect();
                    dd.style.top = (r.bottom + 2) + 'px';
                    dd.style.left = r.left + 'px';
                    dd.style.width = r.width + 'px';
                }
                function render(q) {
                    pos();
                    const lq = q.toLowerCase().trim();
                    const list = lq ? cliData.filter(c =>
                        c.company_name.toLowerCase().includes(lq) ||
                        (c.brand_name && c.brand_name.toLowerCase().includes(lq))
                    ) : cliData;
                    dd.innerHTML = '';
                    var BATAS_CLI = 200;
                    list.slice(0, BATAS_CLI).forEach(function(c) {
                        const d = document.createElement('div');
                        d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9';
                        d.innerHTML = '<strong>' + esc(c.company_name) + '</strong>' + (c.brand_name ? ' <span style="color:var(--muted);font-size:11px">(' + esc(c.brand_name) + ')</span>' : '');
                        d.addEventListener('mouseover', function(){ this.style.background='#f0fdf4'; });
                        d.addEventListener('mouseout',  function(){ this.style.background=''; });
                        d.addEventListener('mousedown', function(e){
                            e.preventDefault();
                            src.value = c.company_name + (c.brand_name ? ' (' + c.brand_name + ')' : '');
                            hid.value = c.id;
                            src.style.outline = '';
                            dd.style.display = 'none';
                            filterContacts();
                        });
                        dd.appendChild(d);
                    });
                    if (window.claraBatasSaran) window.claraBatasSaran(dd, list.length, BATAS_CLI);
                    if (!list.length) dd.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted)">Tidak ditemukan</div>';
                    dd.style.display = '';
                }
                src.addEventListener('input', function(){ hid.value = ''; render(this.value); });
                src.addEventListener('focus', function(){ render(this.value); });
                src.addEventListener('blur',  function(){ setTimeout(function(){ dd.style.display='none'; }, 200); });
                window.addEventListener('scroll', function(){ if (dd.style.display !== 'none') pos(); }, true);
                document.querySelectorAll('form button[type=submit]').forEach(function(btn){
                    btn.addEventListener('click', function(e){
                        if (!hid.value) {
                            e.preventDefault(); e.stopImmediatePropagation();
                            src.style.outline = '2px solid #EF4444';
                            src.focus();
                        }
                    });
                });
            })();

            <?php if ($module === 'media'): ?>
            function parseSizeM2(size) {
                const m = String(size).replace(/[mM²]/g, '').match(/(\d+\.?\d*)\s*[×xX×]\s*(\d+\.?\d*)/);
                return m ? parseFloat(m[1]) * parseFloat(m[2]) : 0;
            }
            <?php endif; ?>

            function fillMaster() {
                const m = byCode[document.getElementById('master_code').value];
                if (!m) return;
                claraSetRate(m.rate);
                document.getElementById('pricing_type').value = m.pricing_type || 'daily_point';
                document.getElementById('area_sqm').value = m.area_sqm || 0;
                <?php if ($module === 'media'): ?>
                const area = parseSizeM2(m.size);
                if (area > 0) document.getElementById('area_sqm').value = area.toFixed(2);
                const mt = (m.media_type || '').toLowerCase();
                const isSlotMedia = mt === 'tvc' || mt.startsWith('led');
                const slotsWrap = document.getElementById('slots_wrap');
                if (slotsWrap) {
                    slotsWrap.style.display = isSlotMedia ? '' : 'none';
                    if (isSlotMedia) {
                        const si = document.getElementById('slots_input');
                        if (!si.value || si.value == '1') si.value = m.slots || 1;
                    }
                }
                <?php endif; ?>
            }
            document.getElementById('master_code').addEventListener('change', fillMaster);
            fillMaster();

            <?php if ($prefill): ?>
            // Re-apply prefill perpanjangan SETELAH fillMaster (yang memakai default master),
            // supaya rate/pricing/luas mengikuti kontrak lama, bukan default unit.
            (function(){
                var p = <?= json_encode($prefill) ?>;
                if (p.pricing_type) document.getElementById('pricing_type').value = p.pricing_type;
                if (p.unit_rate !== '') claraSetRate(p.unit_rate);
                if (p.area_sqm !== '')  document.getElementById('area_sqm').value  = p.area_sqm;
                // Populate & pilih contact person dari client lama
                if (p.client_id) filterContacts(p.contact_id);
                // Setelan struktural ikut siklus sebelumnya.
                var ref = document.querySelector('[name="referrer_name"]');
                if (ref && p.referrer_name) ref.value = p.referrer_name;
                var rec = document.getElementById('recognition_month');
                if (rec && p.recognition_month) rec.value = p.recognition_month;
                var rf = document.querySelector('[name="recurring_flag"]');
                if (rf && p.recurring_flag) rf.checked = true;
                if (typeof checkRecognitionMonth === 'function') checkRecognitionMonth();
            })();
            <?php endif; ?>

            function checkRecognitionMonth() {
                const startVal = document.querySelector('[name=start_date]').value;
                const endVal   = document.querySelector('[name=end_date]').value;
                const wrap = document.getElementById('recognition_month_wrap');
                if (startVal && endVal && startVal.substring(0, 7) !== endVal.substring(0, 7)) {
                    wrap.style.display = '';
                } else {
                    wrap.style.display = 'none';
                }
            }
            function updateRecognitionHelp() {
                const val  = document.getElementById('recognition_month').value;
                const help = document.getElementById('recognition_help');
                const cycleWrap = document.getElementById('cycle_recognition_wrap');
                const pt   = (document.getElementById('pricing_type') || {}).value || '';
                // "Pengakuan per Siklus" hanya punya arti bila kontraknya memang
                // berjalan dalam SIKLUS BULANAN. Pada harga fixed/harian hanya ada
                // satu periode, jadi pilihan itu tidak mengubah apa pun — dan dulu
                // ia tetap tampil, membuat orang mengira sudah mengatur sesuatu
                // padahal nilainya tetap terbagi rata ke tiap bulan.
                const adaSiklus = (pt === 'monthly' || pt === 'monthly_area');
                help.textContent = val === 'spread'
                    ? (adaSiklus
                        ? 'Nilainya dibagi ke tiap siklus bulanan. Pilihan ini juga membuat kontraknya dihitung sebagai Recurring di Dashboard dan Laporan.'
                        : 'Nilainya dibagi rata ke setiap bulan yang dicakup kontrak. Kalau yang diinginkan seluruh nilai jatuh di SATU bulan, pilih Bulan Awal atau Bulan Akhir — bukan ini.')
                    : 'Satu acara dicatat utuh di satu bulan. Pilih bulan mana yang dipakai.';
                if (cycleWrap) cycleWrap.style.display = (val === 'spread' && adaSiklus) ? '' : 'none';
                peringatanPricing();
            }
            // Kontrak bulanan yang pricing-nya harian: "Spread per Bulan" membagi
            // nilai menurut jumlah HARI tiap bulan kalender, bukan satu nilai utuh
            // per siklus. Diingatkan sebelum tersimpan.
            function peringatanPricing() {
                var wrap = document.getElementById('peringatan_pricing');
                if (!wrap) return;
                var recog = document.getElementById('recognition_month');
                var pricing = document.getElementById('pricing_type');
                var s = (document.querySelector('[name=start_date]') || {}).value || '';
                var e = (document.querySelector('[name=end_date]') || {}).value || '';
                var lintas = s && e && s.substring(0, 7) !== e.substring(0, 7);
                var harian = pricing && pricing.value.indexOf('daily') === 0;
                wrap.style.display = (recog && recog.value === 'spread' && harian && lintas) ? '' : 'none';
            }
            document.getElementById('recognition_month').addEventListener('change', updateRecognitionHelp);
            // Dibagi rata tiap bulan = Recurring. Skripnya baru dimuat di kaki halaman.
            document.addEventListener('DOMContentLoaded', function () {
                var rm = document.getElementById('recognition_month');
                rm.addEventListener('change', claraRecurring(document.getElementById('recurring_flag'), function () { return rm.value === 'spread'; }));
            });
            document.getElementById('pricing_type').addEventListener('change', peringatanPricing);
            document.querySelector('[name=start_date]').addEventListener('change', checkRecognitionMonth);
            document.querySelector('[name=end_date]').addEventListener('change', checkRecognitionMonth);
            document.querySelector('[name=end_date]').addEventListener('change', peringatanPricing);

            const overlapWarn = document.getElementById('overlap-warn');
            let overlapTimer = null;
            function checkOverlap() {
                clearTimeout(overlapTimer);
                overlapTimer = setTimeout(async () => {
                    const code  = document.getElementById('master_code').value;
                    const start = document.querySelector('[name=start_date]').value;
                    const end   = document.querySelector('[name=end_date]').value;
                    if (!code || !start || !end) { overlapWarn.style.display = 'none'; return; }
                    try {
                        const r = await fetch(`?r=transaction_overlap_check&master_code=${encodeURIComponent(code)}&start_date=${encodeURIComponent(start)}&end_date=${encodeURIComponent(end)}`, { cache: 'no-store' });
                        const data = await r.json();
                        if (data.overlaps && data.overlaps.length) {
                            const rows = data.overlaps.map(o =>
                                `<li><strong>${o.company_name}</strong> · ${o.start_date} s/d ${o.end_date} · PIC: ${o.pic_name}</li>`
                            ).join('');
                            overlapWarn.innerHTML = `⚠ Unit ini sudah memiliki <strong>${data.overlaps.length}</strong> transaksi dengan tanggal yang overlap. Tetap bisa disimpan jika memang dibagi per slot/luasan.<ul style="margin:6px 0 0 16px">${rows}</ul>`;
                            overlapWarn.style.display = '';
                        } else {
                            overlapWarn.style.display = 'none';
                        }
                    } catch (_) {}
                }, 400);
            }
            document.getElementById('master_code').addEventListener('change', checkOverlap);
            document.querySelector('[name=start_date]').addEventListener('change', checkOverlap);
            document.querySelector('[name=end_date]').addEventListener('change', checkOverlap);

            // ── Spread table helpers ─────────────────────────────────────────
            var spreadOverrides = {};
            var spreadBaseTotal = 0, spreadBaseStart = '', spreadBaseEnd = '', spreadBasePricing = '', spreadBaseCycle = 'cycle_start';

            // Dicari saat submit, bukan saat baris ini dijalankan: assets/spread-table.js
            // dimuat di footer sehingga fungsinya belum ada di sini (ReferenceError,
            // dan akibatnya override alokasi bulanan tidak ikut terkirim).
            document.querySelector('form').addEventListener('submit', function (e) {
                if (typeof syncOvrInputs === 'function') syncOvrInputs(e);
            });
            // ─────────────────────────────────────────────────────────────────

            // Rate disimpan di field tersembunyi (angka murni) sementara kotak yang
            // terlihat menampilkan format ribuan — keduanya harus selalu seiring.
            function claraSetRate(v) {
                var h = document.getElementById('unit_rate');
                if (!h) return;
                h.value = v || 0;
                var f = h.parentNode.querySelector('.override-fmt');
                if (f) f.value = v ? parseFloat(v).toLocaleString('id-ID') : '';
            }
            function kalkulasiTotal() {
                const startVal = document.querySelector('[name=start_date]').value;
                const endVal   = document.querySelector('[name=end_date]').value;
                const rate     = parseFloat(document.getElementById('unit_rate').value) || 0;
                const area     = parseFloat(document.getElementById('area_sqm').value) || 0;
                const pricing  = document.getElementById('pricing_type').value;
                const slotsEl  = document.getElementById('slots_input');
                const slots    = slotsEl && slotsEl.closest('#slots_wrap') && slotsEl.closest('#slots_wrap').style.display !== 'none'
                    ? (parseFloat(slotsEl.value) || 1) : 1;

                let days = 0;
                if (startVal && endVal) {
                    days = Math.round((new Date(endVal) - new Date(startVal)) / 86400000) + 1;
                }

                let total = 0;
                switch (pricing) {
                    case 'daily_point': total = rate * days; break;
                    case 'daily_slot':  total = rate * slots * days; break;
                    case 'daily_area':  total = rate * Math.max(1, area) * days; break;
                    case 'monthly_area': total = rate * Math.max(1, area); break;   // sebulan, sama seperti 'monthly' di pratinjau ini
                    case 'monthly':     total = rate; break;
                    case 'fixed':       total = rate; break;
                }

                document.getElementById('kalkulasi-result').style.display = 'block';
                document.getElementById('kalkulasi-nilai').textContent = 'Rp ' + Math.round(total).toLocaleString('id-ID');
                document.getElementById('kalkulasi-hari').textContent = days + ' hari';
                const overrideRaw = document.querySelector('input[name=override_amount]');
                var _orVal = overrideRaw && overrideRaw.value ? (parseFloat(overrideRaw.value) || 0) : 0;
                var _orEl  = document.getElementById('kalkulasi-override');
                if (_orEl) {
                    _orEl.innerHTML = _orVal > 0
                        ? ' &nbsp;|&nbsp; <strong style="color:#b45309">Override Aktual: Rp ' + Math.round(_orVal).toLocaleString('id-ID') + '</strong> <span style="color:#64748b">(nilai final yang dipakai — bukan kalkulasi)</span>'
                        : '';
                }

                const recogEl   = document.getElementById('recognition_month');
                const spreadDiv = document.getElementById('kalkulasi-spread');
                if (spreadDiv && recogEl && recogEl.value === 'spread' && startVal && endVal) {
                    var finalAmount = _orVal > 0 ? _orVal : total;
                    spreadBaseStart   = startVal;
                    spreadBaseEnd     = endVal;
                    spreadBasePricing = pricing;
                    spreadBaseCycle   = (document.getElementById('cycle_recognition') || {value:'cycle_start'}).value;
                    // Monthly: total = rate × jumlah siklus jika tidak ada override
                    if (pricing === 'monthly' && _orVal <= 0) {
                        var _cycles = spreadMonths(startVal, endVal, pricing, spreadBaseCycle);
                        finalAmount = rate * _cycles.length;
                    }
                    spreadBaseTotal   = finalAmount;
                    renderSpreadTable();
                } else if (spreadDiv) {
                    spreadDiv.style.display = 'none';
                }
            }

            document.getElementById('pricing_type').addEventListener('change', kalkulasiTotal);
            var cycleEl = document.getElementById('cycle_recognition');
            if (cycleEl) cycleEl.addEventListener('change', kalkulasiTotal);
            var orInp = document.querySelector('input[name=override_amount]');
            if (orInp && orInp.previousElementSibling) {
                orInp.previousElementSibling.addEventListener('input', function () {
                    var rVal = this.value.replace(/\D/g, '');
                    orInp.value = rVal;
                    var rEl = document.getElementById('recognition_month');
                    if (rEl && rEl.value === 'spread') {
                        kalkulasiTotal();
                    }
                });
            }

        </script>
        <?php
    });
}

/**
 * Tanggal transaksi wajib benar sebelum apa pun dihitung.
 *
 * Tanpa penjagaan ini, form yang terkirim tanpa tanggal tersimpan sebagai
 * 0000-00-00 (MySQL non-strict), sementara AllocationService membaca string
 * kosong sebagai "hari ini" sehingga alokasinya jatuh di bulan berjalan —
 * nilainya ikut terhitung di dashboard padahal transaksinya tidak punya
 * periode. Ditemukan Juni 2026 pada transaksi #914 (P502): pencapaian PIC
 * kelebihan Rp 3.777.910 dan tidak bisa dicocokkan dengan file operasional.
 */
function transaction_date_ok(string $tanggal): bool
{
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $tanggal);
    return $d instanceof DateTimeImmutable && $d->format('Y-m-d') === $tanggal;
}

function transaction_save(PDO $pdo): void
{
    verify_csrf();
    $start = (string) post('start_date');
    $end = (string) post('end_date');
    $months = (int) post('contract_months', 0);
    $kembali = ['module' => (string) post('module', 'cl')];   // daftar transaksi modul terkait
    if (!transaction_date_ok($start)) {
        flash('Transaksi tidak disimpan: tanggal mulai wajib diisi dengan tanggal yang benar.');
        redirect_to('transactions', $kembali);
    }
    if (!$end && $months > 0) {
        $end = (new DateTimeImmutable($start))->modify('+' . $months . ' month')->modify('-1 day')->format('Y-m-d');
    }
    if (!$end) {
        $end = $start;
    }
    if (!transaction_date_ok($end) || $end < $start) {
        flash('Transaksi tidak disimpan: tanggal selesai tidak valid atau lebih awal dari tanggal mulai.');
        redirect_to('transactions', $kembali);
    }

    $clientId  = (int) post('client_id');
    $contactId = (int) post('contact_id');

    // Kembar persis ditolak di SINI, bukan cuma di peringatan JavaScript pada
    // formulir. Peringatan itu bisa dilewati — dan memang dilewati: 17 kontrak
    // senilai Rp 1,175 miliar masuk dua kali dengan cara ini.
    $kembar = transaksi_kembar(
        $pdo, current_property_id(), (string) post('module'), (string) post('master_code'),
        $clientId ?: null, $start, $end
    );
    if ($kembar) {
        flash(pesan_transaksi_kembar($kembar, (string) post('master_code'), $start, $end));
        redirect_to('transactions', $kembali);
    }

    $trx = [
        'module'       => post('module'),
        'master_code'  => post('master_code'),
        'content_note' => post('content_note'),
        'start_date'   => $start,
        'end_date'     => $end,
        'quantity'     => (float) post('quantity', 1),
        'slots'        => (float) post('slots', 1),
        'area_sqm'     => (float) post('area_sqm', 0),
        'pricing_type' => post('pricing_type'),
        'unit_rate'    => (float) post('unit_rate', 0),
        'contract_months' => $months ?: null,
        'billing_method'     => 'anchor_cycle',
        'recurring_flag'     => post('recurring_flag') ? 1 : 0,
        'cycle_recognition'  => post('cycle_recognition', 'cycle_start'),
        'pic_name'       => post('pic_name'),
        'referrer_name'  => trim((string) post('referrer_name')) ?: null,
        'remarks'        => post('remarks'),
        'invoice_no'     => trim((string) post('invoice_no')) ?: null,
    ];
    $calculated = AllocationService::totalCalculated($trx);
    $override = post('override_amount') !== '' ? (float) post('override_amount') : null;
    $trx['total_calculated'] = $calculated;
    $trx['override_amount']  = $override;
    $trx['final_amount']     = $override ?: $calculated;
    $recognitionMonth = post('recognition_month', 'start');
    if ($recognitionMonth === 'spread') {
        $trx['billing_method'] = 'spread';
        $trx['recurring_flag'] = 1;   // dibagi rata tiap bulan = Recurring
        $trx['period_key']     = substr($start, 0, 7);
    } else {
        $trx['period_key'] = $recognitionMonth === 'end' ? substr($end, 0, 7) : substr($start, 0, 7);
        if (substr($start, 0, 7) !== substr($end, 0, 7)) {
            $trx['recognition_period'] = $trx['period_key'];
        }
    }

    $createdBy = clara_pelaku();
    $stmt = $pdo->prepare(
        'INSERT INTO transactions
        (property_id, module, master_code, period_key, client_id, contact_id, content_note, start_date, end_date, quantity, slots, area_sqm,
         pricing_type, unit_rate, contract_months, billing_method, recurring_flag, cycle_recognition, total_calculated, override_amount, final_amount, pic_name, referrer_name, remarks, invoice_no, created_by)
         VALUES
        (:property_id, :module, :master_code, :period_key, :client_id, :contact_id, :content_note, :start_date, :end_date, :quantity, :slots, :area_sqm,
         :pricing_type, :unit_rate, :contract_months, :billing_method, :recurring_flag, :cycle_recognition, :total_calculated, :override_amount, :final_amount, :pic_name, :referrer_name, :remarks, :invoice_no, :created_by)'
    );
    $stmt->execute([
        ':property_id'       => current_property_id(),
        ':module'            => $trx['module'],
        ':master_code'       => $trx['master_code'],
        ':period_key'        => $trx['period_key'],
        ':client_id'         => $clientId ?: null,
        ':contact_id'        => $contactId ?: null,
        ':content_note'      => $trx['content_note'],
        ':start_date'        => $trx['start_date'],
        ':end_date'          => $trx['end_date'],
        ':quantity'          => $trx['quantity'],
        ':slots'             => $trx['slots'],
        ':area_sqm'          => $trx['area_sqm'],
        ':pricing_type'      => $trx['pricing_type'],
        ':unit_rate'         => $trx['unit_rate'],
        ':contract_months'   => $trx['contract_months'],
        ':billing_method'    => $trx['billing_method'],
        ':recurring_flag'    => $trx['recurring_flag'],
        ':cycle_recognition' => $trx['cycle_recognition'],
        ':total_calculated'  => $trx['total_calculated'],
        ':override_amount'   => $trx['override_amount'],
        ':final_amount'      => $trx['final_amount'],
        ':pic_name'          => $trx['pic_name'],
        ':referrer_name'     => $trx['referrer_name'],
        ':remarks'           => $trx['remarks'],
        ':invoice_no'        => $trx['invoice_no'],
        ':created_by'        => $createdBy,
    ]);
    $id = (int) $pdo->lastInsertId();
    $monthOverrides = [];
    foreach (($_POST['month_overrides'] ?? []) as $k => $v) {
        if (preg_match('/^\d{4}-\d{2}$/', (string) $k) && $v !== '') {
            $monthOverrides[(string) $k] = (float) $v;
        }
    }
    // Nominal per bulan yang diketik orang disimpan TERPISAH dari hasil
    // hitungannya. Baris alokasi selalu dihapus-tulis-ulang, jadi menaruh
    // niatnya di sana sama saja dengan membuangnya pada perhitungan berikutnya.
    // Penyesuaian final_amount dikerjakan AllocationService setelah menulis.
    AllocationService::simpanMonthOverrides($pdo, current_property_id(), $id, $monthOverrides, clara_pelaku(), true);
    AllocationService::saveAllocations($pdo, $id, $trx, $monthOverrides);
    audit($pdo, 'create', 'transactions', (string) $id, $trx);
    // Datang dari tombol "Perpanjang": lanjut langsung ke form SKP periode baru
    // (status sewa otomatis "Perpanjangan"), bukan ke detail alokasi.
    if (post('to_skp') === '1' && can('manage_skp')) {
        // Periode baru masih harus lewat paraf Asst. Manager, persetujuan
        // Manager, dan tanda tangan client. Alokasinya dilepas lagi supaya belum
        // terhitung; dibangun oleh _skp_bangun_alokasi() saat dokumennya diteken.
        // Aman dihapus di sini: transaksinya baru saja lahir pada baris-baris di
        // atas, jadi tidak ada angka lama milik siapa pun yang ikut hilang.
        // Hitungannya tetap dijalankan tadi karena final_amount memakai hasilnya.
        $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?')
            ->execute([$id, current_property_id()]);

        // Dokumen draftnya dibuatkan sekarang juga, bukan menunggu formulirnya
        // disimpan. Tanpa ini, perpanjangan yang ditinggal di tengah jalan tidak
        // tercatat di mana pun: transaksinya tidak tampil di daftar modul (karena
        // belum diteken) dan dokumennya belum ada di menu SKP. Dengan dibuat lebih
        // dulu, riwayat perpanjangan selalu terlihat di halaman SKP.
        require_once __DIR__ . '/skp_modules.php';
        $docType = match ($trx['module'] ?? 'cl') { 'gudang' => 'sks', 'media' => 'fu', default => 'skp' };
        $ada = $pdo->prepare('SELECT id FROM skp_documents WHERE transaction_id = ? AND property_id = ? LIMIT 1');
        $ada->execute([$id, current_property_id()]);
        $skpId = (int) ($ada->fetchColumn() ?: 0);
        if (!$skpId) {
            $pdo->prepare(
                'INSERT INTO skp_documents (property_id, doc_type, module, client_id, contact_id, master_code,
                     start_date, end_date, unit_rate, total_amount, pic_name, transaction_id, status,
                     status_sewa, created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,\'draft\',\'Perpanjangan\',?)'
            )->execute([
                current_property_id(), $docType, $trx['module'] ?? 'cl',
                $clientId ?: null, $contactId ?: null, $trx['master_code'] ?? null,
                $trx['start_date'] ?? null, $trx['end_date'] ?? null,
                (float) ($trx['unit_rate'] ?? 0), (float) ($trx['final_amount'] ?? 0),
                $trx['pic_name'] ?? null, $id, clara_pelaku(),
            ]);
            $skpId = (int) $pdo->lastInsertId();
            audit($pdo, 'create', 'skp_documents', (string) $skpId, ['dari_perpanjangan' => $id]);
        }
        flash('Periode baru tersimpan dan sudah tercatat di menu ' . skp_doc_short($docType)
            . '. Lengkapi isinya di bawah ini — nilainya masuk laporan setelah client menandatangani.');
        redirect_to('skp_form', ['id' => $skpId, 'renew' => 1]);
    }
    flash('Transaksi tersimpan dan alokasi bulanan sudah dihitung.');
    redirect_to('allocation_detail', ['id' => $id]);
}

/**
 * Dokumen bertanda tangan yang mengunci transaksi ini — null bila belum ada.
 *
 * Kuncinya baru berlaku setelah CLIENT MENANDATANGANI. Selama dokumennya baru
 * sampai Manager, kesepakatannya belum final: nilainya masih boleh diperbaiki
 * dan masih boleh direvisi. Begitu diteken, isinya tidak boleh berubah lagi —
 * yang dipegang client dan yang ada di laporan harus sama.
 */
function _trx_locking_skp(PDO $pdo, int $trxId, int $pid): ?array
{
    if ($trxId <= 0) return null;
    $st = $pdo->prepare(
        "SELECT skp_no, status, doc_type, snapshot_json FROM skp_documents
         WHERE transaction_id = ? AND property_id = ? AND status = 'signed'
         ORDER BY id DESC LIMIT 1"
    );
    $st->execute([$trxId, $pid]);
    return $st->fetch() ?: null;
}

/**
 * Apakah jadwal harga kontrak sekarang BERBEDA dari yang tercetak di dokumen
 * bertanda tangan?
 *
 * Jadwal yang memang ikut terbit bersama suratnya (kasus Mr. Donut: dua harga
 * sudah tercantum sejak Surat Penawaran) BUKAN penyimpangan — peringatannya
 * tidak boleh muncul di situ, kalau tidak sales akan terbiasa mengabaikannya.
 * Pembanding diambil dari snapshot dokumen yang dibekukan saat disetujui.
 */
function _trx_tahap_beda_dari_surat(?array $lockSkp, array $tahap): bool
{
    if (!$lockSkp || !$tahap) return false;
    $snap = json_decode((string) ($lockSkp['snapshot_json'] ?? ''), true);
    // Dokumen lama tanpa snapshot jadwal → tidak bisa dibandingkan; anggap beda
    // supaya tetap ada peringatan, bukan diam-diam dianggap sama.
    if (!is_array($snap) || !array_key_exists('tahap_harga', $snap)) return true;
    $ringkas = fn(array $rows) => array_map(
        fn($r) => [(string) ($r['from'] ?? ''), round((float) ($r['amount'] ?? 0))],
        array_values($rows)
    );
    return $ringkas((array) ($snap['tahap_harga'] ?: [])) !== $ringkas($tahap);
}

function transaction_edit(PDO $pdo): void
{
    $id = (int) getv('id');
    // deleted_at IS NULL: transaksi yang sudah dibatalkan jangan bisa diedit —
    // menyimpannya akan menerbitkan ulang alokasinya & menghidupkan kembali
    // pendapatan yang sudah dinyatakan batal.
    $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
    $stmt->execute([$id, current_property_id()]);
    $trx = $stmt->fetch();
    if (!$trx) {
        flash('Transaksi tidak ditemukan atau sudah dibatalkan.');
        redirect_to('dashboard');
    }
    trx_jaga_cakupan_sales($pdo, $trx);

    $masters = masterOptions($pdo, $trx['module']);
    $clients = $pdo->query("SELECT id, company_name, brand_name FROM master_clients WHERE status='active' ORDER BY company_name")->fetchAll();
    $allContacts = $pdo->query("SELECT id, client_id, name FROM master_client_contacts WHERE status='active' ORDER BY name")->fetchAll();
    $picsStmt3 = $pdo->prepare("SELECT name FROM master_pic WHERE status='active' AND property_id = ? ORDER BY name");
    $picsStmt3->execute([current_property_id()]);
    $pics = $picsStmt3->fetchAll();
    $referrers = $pdo->query("SELECT name FROM master_referrer WHERE status='active' ORDER BY name")->fetchAll();
    $moduleLabel = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];

    // Detect recognition_month from billing_method or existing allocations
    $startMonth = substr($trx['start_date'], 0, 7);
    $endMonth   = substr($trx['end_date'], 0, 7);
    $recognitionMonth = 'start';
    // Yang dimuat ke tabel per bulan hanyalah bulan yang NOMINALNYA DITENTUKAN
    // ORANG, bukan seluruh hasil hitungan.
    //
    // Dulu seluruh baris alokasi dimuat sebagai "nilai khusus" — pengganti
    // penyimpanan yang waktu itu memang belum ada. Akibatnya menyimpan formulir
    // sekali saja memaku kedua belas bulannya, dan mengubah pengakuan ke
    // "sekaligus" tidak lagi berpengaruh: tidak tersisa satu bulan pun yang
    // boleh diatur aturan itu. Sekarang niatnya punya tempat sendiri
    // (transaction_month_overrides), jadi dibaca dari sana.
    require_once dirname(__DIR__) . '/AllocationService.php';
    $existingAllocations = [];
    foreach (AllocationService::monthOverrides($pdo, $id) as $pk => $nilai) {
        $existingAllocations[$pk] = (int) round((float) $nilai);
    }
    if (($trx['billing_method'] ?? '') === 'spread') {
        $recognitionMonth = 'spread';
    } elseif ($startMonth !== $endMonth) {
        $allocRows = $pdo->prepare('SELECT period_key, SUM(amount) amt FROM transaction_allocations WHERE transaction_id = ? AND property_id = ? GROUP BY period_key');
        $allocRows->execute([$id, current_property_id()]);
        $amtByPeriod = [];
        foreach ($allocRows->fetchAll() as $a) {
            $amtByPeriod[$a['period_key']] = (float) $a['amt'];
        }
        $endAmt   = $amtByPeriod[$endMonth] ?? 0;
        $otherAmt = array_sum(array_diff_key($amtByPeriod, [$endMonth => 0]));
        if ($endAmt > 0 && $otherAmt == 0) {
            $recognitionMonth = 'end';
        }
    }

    // Apakah transaksi ini TERDETEKSI recurring otomatis (pola berulang bulan
    // bersebelahan)? Dipakai untuk menampilkan checkbox sebagai checked+terkunci.
    $autoRecurring = false;
    if (($trx['billing_method'] ?? '') === 'anchor_cycle' && empty($trx['recurring_flag'])) {
        $arStmt = $pdo->prepare(
            "SELECT EXISTS(
                SELECT 1 FROM transactions rt2
                WHERE rt2.deleted_at IS NULL AND rt2.billing_method='anchor_cycle'
                  AND rt2.master_code=? AND rt2.client_id=? AND rt2.property_id=? AND rt2.id<>?
                  AND ABS(PERIOD_DIFF(REPLACE(rt2.period_key,'-',''), REPLACE(?, '-',''))) = 1)"
        );
        $arStmt->execute([$trx['master_code'], $trx['client_id'], current_property_id(), $id, $trx['period_key']]);
        $autoRecurring = (bool) $arStmt->fetchColumn();
    }

    $lockSkp = _trx_locking_skp($pdo, $id, current_property_id());

    /* Jejak pengalihan PIC dibaca di luar closure: $pdo tidak ikut masuk
       ke dalamnya, dan menambahkannya hanya untuk satu kueri kecil
       membuat daftar use-nya makin panjang. */
    $jejakPic = pic_pengalihan_jejak($pdo, (int) $id);
    layout('Edit Transaksi #' . $id . ' — ' . ($moduleLabel[$trx['module']] ?? strtoupper($trx['module'])), function () use ($jejakPic, $id, $trx, $masters, $clients, $allContacts, $pics, $referrers, $recognitionMonth, $startMonth, $endMonth, $existingAllocations, $autoRecurring, $lockSkp) {
        ?>
        <?php if ($lockSkp): $docL = $lockSkp['doc_type'] === 'sks' ? 'SKS' : 'SKP'; ?>
        <div class="panel" style="background:#fffbeb;border:1px solid #fcd34d;color:#92400e;margin-bottom:12px">
            🔒 <strong>Nilai transaksi terkunci.</strong> Transaksi ini terbit dari <?= $docL ?> <strong>No. <?= h($lockSkp['skp_no']) ?></strong> yang sudah disetujui &amp; ditandatangani.
            Yang dikunci adalah yang <strong>tercetak di surat</strong>: harga, tanggal, unit, luas, tarif, dan nilai kontrak. Untuk mengubahnya, revisi/batalkan <?= $docL ?>-nya terlebih dahulu.
            <br>Yang <strong>masih bisa diubah</strong>: PIC, Referrer, No. Invoice, Catatan &mdash; dan <strong>Nilai Diakui di Bulan</strong> beserta nominal tiap bulannya,
            karena itu tidak ada di surat. Syaratnya jumlah seluruh bulan tetap <strong><?= money($trx['final_amount']) ?></strong>; kalau meleset, pembagiannya dikembalikan seperti semula.
        </div>
        <?php endif; ?>
        <form class="panel" method="post" action="?r=transaction_update" id="trx-edit-form" data-locked="<?= $lockSkp ? '1' : '0' ?>">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="id" value="<?= h((string) $id) ?>">
            <input type="hidden" name="module" value="<?= h($trx['module']) ?>">
            <div class="form-grid">
                <div class="wide">
                    <?php
                    $currentMasterLabel = '';
                    foreach ($masters as $_m) {
                        if ($_m['code'] === $trx['master_code']) { $currentMasterLabel = $_m['label']; break; }
                    }
                    ?>
                    <label>Unit / Lokasi</label>
                    <div style="position:relative">
                        <input type="text" id="masterSearch" autocomplete="off" placeholder="Ketik nama unit..." value="<?= h($currentMasterLabel) ?>">
                        <input type="hidden" name="master_code" id="master_code" value="<?= h($trx['master_code']) ?>">
                        <div id="masterDrop"></div>
                    </div>
                </div>
                <div>
                    <label>Client / Perusahaan</label>
                    <?php
                    $editCli = array_values(array_filter($clients, fn($c) => (int)$c['id'] === (int)$trx['client_id']));
                    $editCli = $editCli[0] ?? [];
                    $editCliLabel = $editCli ? ($editCli['company_name'] . ($editCli['brand_name'] ? ' (' . $editCli['brand_name'] . ')' : '')) : '';
                    ?>
                    <div style="position:relative" id="cliPicker">
                        <input type="text" id="cliSearch" autocomplete="off" placeholder="Ketik nama client..." value="<?= h($editCliLabel) ?>">
                        <input type="hidden" name="client_id" id="client_id" value="<?= h((string)($trx['client_id'] ?? '')) ?>">
                        <div id="cliDrop" style="display:none;position:absolute;left:0;right:0;top:calc(100% + 2px);background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:500;max-height:220px;overflow-y:auto"></div>
                    </div>
                    <div class="help">Ketik nama atau brand untuk mencari, lalu pilih dari daftar.</div>
                </div>
                <div>
                    <label>Contact Person</label>
                    <select name="contact_id" id="contact_id" required>
                        <option value="">- Pilih Contact Person -</option>
                        <?php foreach ($allContacts as $ct): ?>
                            <?php if ((int) $ct['client_id'] === (int) $trx['client_id']): ?>
                            <option value="<?= h((string) $ct['id']) ?>" <?= (int) $trx['contact_id'] === (int) $ct['id'] ? 'selected' : '' ?>><?= h($ct['name']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Tanggal Mulai</label><input type="date" name="start_date" id="start_date" required value="<?= h($trx['start_date']) ?>"></div>
                <div><label>Tanggal Selesai</label><input type="date" name="end_date" id="end_date" value="<?= h($trx['end_date']) ?>" <?= $trx['module'] === 'cl' ? 'required' : '' ?>></div>
                <div><label>Luas m2</label><input type="number" step="0.01" name="area_sqm" id="area_sqm" value="<?= h(angka_input($trx['area_sqm'])) ?>"></div>
                <?php if ($trx['module'] === 'media'):
                    $currentMaster = array_filter($masters, fn($m) => $m['code'] === $trx['master_code']);
                    $currentMaster = reset($currentMaster);
                    $mt = strtolower($currentMaster['media_type'] ?? '');
                    $isSlotMedia = $currentMaster && ($mt === 'tvc' || str_starts_with($mt, 'led'));
                ?>
                <div id="slots_wrap" style="<?= $isSlotMedia ? '' : 'display:none' ?>">
                    <label>Jumlah Slot</label>
                    <input type="number" name="slots" id="slots_input" min="1" value="<?= h((string) max(1, (int) ($trx['slots'] ?? 1))) ?>">
                    <div class="help">1 media = 12 slot video. Isi jumlah slot yang dibeli.</div>
                </div>
                <?php endif; ?>
                <div>
                    <label>Pricing Type</label>
                    <select name="pricing_type" id="pricing_type">
                        <?php foreach (['daily_point', 'daily_slot', 'daily_area', 'monthly', 'monthly_area', 'fixed'] as $opt): ?>
                            <option value="<?= h($opt) ?>" <?= $opt === $trx['pricing_type'] ? 'selected' : '' ?>><?= h($opt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Rate <span class="muted" style="font-weight:400">(Rp)</span></label>
                    <?php /* Bukan type=number: kotak angka ikut berubah kalau di-scroll,
                             dan nilai uang sempat berubah diam-diam karenanya. */ ?>
                    <div style="display:flex;align-items:stretch">
                        <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                        <input type="text" inputmode="numeric" class="override-fmt" data-init="<?= (float) $trx['unit_rate'] > 0 ? h((string) $trx['unit_rate']) : '' ?>"
                               style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right">
                        <input type="hidden" name="unit_rate" id="unit_rate" class="override-val" value="<?= h((string) $trx['unit_rate']) ?>">
                    </div>
                </div>
                <div><label>Override Aktual</label><input type="text" inputmode="numeric" class="override-fmt" placeholder="Opsional" data-init="<?= h((string) ($trx['override_amount'] ?? '')) ?>"><input type="hidden" name="override_amount" class="override-val" value="<?= h((string) ($trx['override_amount'] ?? '')) ?>"></div>
                <div>
                    <label>PIC Dealing</label>
                    <select name="pic_name" required>
                        <option value="">- Pilih PIC -</option>
                        <?php foreach ($pics as $pic): ?>
                            <option <?= $pic['name'] === $trx['pic_name'] ? 'selected' : '' ?>><?= h($pic['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php /* Asal-usul: kontrak yang pernah pindah tangan harus
                             menyebutkannya di tempat PIC-nya terbaca, bukan hanya
                             di menu Pengalihan PIC. Tanpa ini, orang yang melihat
                             nama baru mengira transaksinya memang selalu miliknya,
                             dan income bulan lampau yang atas nama orang lain
                             terbaca sebagai kesalahan data. */
                    foreach ($jejakPic as $jj): ?>
                    <div class="help">
                        Dialihkan dari <strong><?= h((string) $jj['pic_lama']) ?></strong>
                        &rarr; <strong><?= h((string) $jj['pic_baru']) ?></strong>
                        &middot; <?= h((string) $jj['tanggal']) ?>
                        &middot; income pindah sejak <?= h((string) $jj['bulan_mulai']) ?>
                        <?= ($jj['alasan'] ?? '') !== '' ? '&middot; ' . h((string) $jj['alasan']) : '' ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php /* Referrer & Catatan sebelumnya TIDAK ADA di formulir ini,
                         padahal penyimpanannya tetap menulis keduanya dari isian
                         yang tak pernah terkirim. Membuka Edit lalu menekan Simpan
                         — tanpa mengubah apa pun — mengosongkannya, dan komisi 1%
                         referrer ikut hilang tanpa jejak. */ ?>
                <div>
                    <label>Referrer <span class="muted" style="font-weight:400">(opsional)</span></label>
                    <select name="referrer_name">
                        <option value="">- Tidak ada -</option>
                        <?php
                        // Referrer yang tersimpan tetapi sudah tidak aktif di master
                        // ikut ditampilkan. Kalau tidak, pilihannya jatuh ke
                        // "- Tidak ada -" dan namanya terhapus begitu disimpan.
                        $refKini = (string) ($trx['referrer_name'] ?? '');
                        $refNama = array_column($referrers, 'name');
                        if ($refKini !== '' && !in_array($refKini, $refNama, true)): ?>
                            <option selected><?= h($refKini) ?></option>
                        <?php endif; ?>
                        <?php foreach ($referrers as $rf): ?>
                            <option <?= ($rf['name'] === $refKini) ? 'selected' : '' ?>><?= h($rf['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="help">Karyawan non-CL yang mereferensikan klien ini &mdash; mendapat komisi 1% dari nilai dealing.</div>
                </div>
                <div class="wide"><label>Catatan</label><textarea name="remarks"><?= h($trx['remarks'] ?? '') ?></textarea></div>
                <div id="recognition_month_wrap" style="<?= $startMonth !== $endMonth ? '' : 'display:none' ?>">
                    <label>Nilai Diakui di Bulan</label>
                    <select name="recognition_month" id="recognition_month">
                        <option value="start"  <?= $recognitionMonth === 'start'  ? 'selected' : '' ?>>Bulan Awal (bulan mulai)</option>
                        <option value="end"    <?= $recognitionMonth === 'end'    ? 'selected' : '' ?>>Bulan Akhir (bulan selesai)</option>
                        <option value="spread" <?= $recognitionMonth === 'spread' ? 'selected' : '' ?>>Dibagi rata tiap bulan</option>
                    </select>
                    <div class="help" id="recognition_help">Transaksi lintas bulan — pilih bulan mana yang dicatat sebagai periode utama.</div>
                </div>
                <div id="peringatan_pricing" class="wide" style="display:none;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;font-size:12.5px;color:#92400e">
                    <strong>Perhatikan Pricing Type.</strong> Kontrak ini lintas bulan tapi pricing-nya harian, jadi nilainya dibagi menurut <strong>jumlah hari tiap bulan kalender</strong> &mdash; bukan satu nilai utuh per siklus bulanan. Untuk kontrak bulanan, pilih <strong>monthly</strong> lalu isi <strong>Rate</strong> dengan harga per bulan.
                </div>
                <?php $adaSiklusAwal = $recognitionMonth === 'spread'
                    && in_array($trx['pricing_type'] ?? '', ['monthly', 'monthly_area'], true); ?>
                <div id="cycle_recognition_wrap" style="<?= $adaSiklusAwal ? '' : 'display:none' ?>">
                    <label>Pengakuan per Siklus</label>
                    <select name="cycle_recognition" id="cycle_recognition">
                        <?php $cr = $trx['cycle_recognition'] ?? 'cycle_start'; ?>
                        <option value="cycle_start" <?= $cr === 'cycle_start' ? 'selected' : '' ?>>Bulan Awal siklus</option>
                        <option value="cycle_end"   <?= $cr === 'cycle_end'   ? 'selected' : '' ?>>Bulan Akhir siklus</option>
                    </select>
                    <div class="help">Revenue tiap siklus diakui di bulan awal atau akhir siklus tersebut.</div>
                </div>
                <div class="wide" style="display:flex;align-items:flex-start;gap:10px;background:<?= $autoRecurring ? '#fffbeb' : '#f0f9ff' ?>;border:1px solid <?= $autoRecurring ? '#fcd34d' : '#bae6fd' ?>;border-radius:8px;padding:11px 14px">
                    <input type="checkbox" name="recurring_flag" id="recurring_flag" value="1" style="width:18px;height:18px;flex-shrink:0;margin-top:1px" <?= (!empty($trx['recurring_flag']) || $autoRecurring) ? 'checked' : '' ?> <?= $autoRecurring ? 'disabled' : '' ?>>
                    <?php if ($autoRecurring): ?><input type="hidden" name="recurring_flag" value="0"><?php endif; ?>
                    <label for="recurring_flag" style="margin:0;cursor:pointer">
                        <span style="font-weight:700;color:<?= $autoRecurring ? '#92400e' : '#0369a1' ?>">Recurring<?= $autoRecurring ? ' — terdeteksi otomatis' : '' ?></span>
                        <span class="help" style="display:block;margin-top:2px;font-weight:400"><?= $autoRecurring
                            ? 'Transaksi ini sudah <strong>terdeteksi otomatis</strong> sebagai recurring (ada pengulangan di unit &amp; klien yang sama pada bulan bersebelahan), jadi sudah dihitung recurring tanpa perlu dicentang.'
                            : 'Dihitung sebagai Recurring di Dashboard dan Laporan. Menyala sendiri kalau income-nya dibagi rata tiap bulan.' ?></span>
                    </label>
                </div>
                <div class="wide"><label>Materi / Keterangan</label><textarea name="content_note"><?= h($trx['content_note'] ?? '') ?></textarea></div>
                <div><label>No. Invoice Accurate <span class="muted" style="font-weight:400">(opsional)</span></label><input type="text" name="invoice_no" value="<?= h($trx['invoice_no'] ?? '') ?>" placeholder="cth. INV-2026/04/001"></div>
            </div>
            <p class="help">Simpan akan menghapus dan menghitung ulang seluruh alokasi bulanan transaksi ini.</p>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:16px">
                <button type="button" class="btn light" onclick="kalkulasiTotal()" style="background:#0ea5e9;color:#fff">Kalkulasi Total</button>
                <div id="kalkulasi-result" style="display:none;background:#f0fdf4;border:1px solid #86efac;border-radius:8px;padding:10px 18px;font-size:15px">
                    <span style="color:#166534">Kalkulasi: <strong id="kalkulasi-nilai">-</strong> &nbsp;|&nbsp; <span id="kalkulasi-hari">-</span></span><span id="kalkulasi-override"></span>
                </div>
            </div>
            <div id="kalkulasi-spread" style="display:none;margin-top:8px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:10px 18px;font-size:13px;line-height:1.8"></div>
            <div id="overlap-warn" style="display:none;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;margin-top:12px;font-size:13px;color:#92400e"></div>
            <p style="margin-top:14px"><button type="submit"><?= $lockSkp ? 'Simpan (PIC, Catatan & Pengakuan Bulan)' : 'Simpan & Hitung Ulang Alokasi' ?></button> <a class="btn secondary" href="?r=allocation_detail&id=<?= h((string) $id) ?>">Kembali</a></p>
        </form>
        <?php if ($lockSkp): ?>
        <script>
        /* Lock offer-first: kunci field NILAI di form (UX). Enforcement utama tetap
           di server (transaction_update). Hanya PIC/referrer/invoice/catatan/kontak boleh diubah. */
        (function () {
            var f = document.getElementById('trx-edit-form');
            if (!f || f.getAttribute('data-locked') !== '1') return;
            // Bulan pengakuan dan nominal per bulan TIDAK ikut dikunci: keduanya
            // tidak tercetak di surat, dan jumlahnya tetap dijaga di server agar
            // sama persis dengan nilai kontrak.
            var allow = { '_csrf':1, 'id':1, 'module':1, 'pic_name':1, 'referrer_name':1, 'remarks':1,
                          'invoice_no':1, 'contact_id':1, 'recognition_month':1, 'cycle_recognition':1,
                          'recurring_flag':1 };
            var spreadBox = document.getElementById('kalkulasi-spread');
            f.querySelectorAll('input, select, textarea').forEach(function (e) {
                if (e.type === 'submit' || e.type === 'button') return;
                if (allow[e.name]) return;
                if (spreadBox && spreadBox.contains(e)) return;
                e.disabled = true; e.style.background = '#f1f5f9'; e.style.color = '#94a3b8';
            });
            f.querySelectorAll('.override-fmt').forEach(function (e) { e.disabled = true; e.style.background = '#f1f5f9'; });
        })();
        </script>
        <?php endif; ?>
        <div style="margin-top:24px;background:#f8fafc;border:1px solid var(--line);border-radius:10px;padding:18px 22px;font-size:13px;color:#374151">
            <p style="font-weight:700;margin:0 0 10px;font-size:14px;color:#1e293b">Panduan Input Transaksi Recurring (Spread per Bulan)</p>
            <p style="margin:0 0 8px;color:#64748b">Gunakan mode ini untuk kontrak yang revenue-nya dibagi rata ke setiap bulan yang dicakup, bukan diakui sekaligus di satu bulan.</p>
            <ol style="margin:0 0 12px;padding-left:18px;line-height:2">
                <li>Isi <strong>Tanggal Mulai</strong> dan <strong>Tanggal Selesai</strong> — pastikan beda bulan agar opsi muncul.</li>
                <li>Di dropdown <strong>Nilai Diakui di Bulan</strong>, pilih <strong>Spread per Bulan (Recurring)</strong>.</li>
                <li>Isi <strong>Pricing Type</strong> dan <strong>Rate</strong> sesuai kontrak, lalu klik <strong>Kalkulasi Total</strong>.</li>
                <li>Panel estimasi akan tampil — menunjukkan nilai per bulan hasil pembagian rata.</li>
                <li>Jika nilai final berbeda dari kalkulasi (misal: ada diskon atau negosiasi), isi <strong>Override Aktual</strong> lalu klik Kalkulasi lagi untuk memperbarui estimasi.</li>
                <li>Klik <strong>Simpan</strong> — sistem akan membuat alokasi bulanan secara otomatis.</li>
            </ol>
            <p style="margin:0;color:#64748b"><strong>Catatan:</strong> Jika nilai tidak habis dibagi rata, selisih pembulatan dialokasikan ke bulan terakhir. Hasil alokasi final bisa dicek di halaman <em>Detail Alokasi</em> setelah disimpan.</p>
        </div>
        <script>
            // Override Aktual: format ribuan (titik) saat diketik + sinkron ke field
            // tersembunyi. Ditaruh paling awal agar tetap jalan walau ada error JS lain.
            (function () {
                document.querySelectorAll('.override-fmt').forEach(function (inp) {
                    var hidden = inp.parentNode.querySelector('.override-val');
                    var init = inp.dataset.init || '';
                    if (init) inp.value = parseFloat(init).toLocaleString('id-ID');
                    inp.addEventListener('input', function () {
                        var raw = this.value.replace(/\D/g, '');
                        this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                        if (hidden) hidden.value = raw;
                    });
                });
                // Jaring pengaman saat submit: field tersembunyi = nilai terlihat (digit saja).
                document.querySelectorAll('form').forEach(function (f) {
                    f.addEventListener('submit', function () {
                        f.querySelectorAll('.override-fmt').forEach(function (inp) {
                            var hidden = inp.parentNode.querySelector('.override-val');
                            if (hidden) hidden.value = (inp.value || '').replace(/\D/g, '');
                        });
                    });
                });
            })();
            // esc() didefinisikan global di assets/spread-table.js (M2).
            const masters =<?= json_encode($masters, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const byCode = Object.fromEntries(masters.map(m => [m.code, m]));
            const allContacts = <?= json_encode($allContacts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const currentContactId = <?= (int) ($trx['contact_id'] ?? 0) ?>;

            // Searchable master picker (edit form)
            (function(){
                const src = document.getElementById('masterSearch');
                const hid = document.getElementById('master_code');
                const dd  = document.getElementById('masterDrop');
                document.body.appendChild(dd);
                dd.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:260px;overflow-y:auto';
                function pos() {
                    if (window.claraPosDrop) { window.claraPosDrop(src, dd, 260);
                        return;
                    }
                    var r = src.getBoundingClientRect();
                    dd.style.top = (r.bottom + 2) + 'px';
                    dd.style.left = r.left + 'px';
                    dd.style.width = r.width + 'px';
                }
                function render(q) {
                    pos();
                    const lq = q.toLowerCase().trim();
                    const list = lq ? masters.filter(m => m.label.toLowerCase().includes(lq) || m.code.toLowerCase().includes(lq)) : masters;
                    dd.innerHTML = '';
                    list.forEach(function(m) {
                        const d = document.createElement('div');
                        d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;gap:8px';
                        d.innerHTML = '<span style="font-weight:600">' + esc(m.label) + '</span><span style="color:var(--muted);font-size:11px;flex-shrink:0">' + esc(m.code) + '</span>';
                        d.addEventListener('mouseover', function(){ this.style.background='#f0fdf4'; });
                        d.addEventListener('mouseout',  function(){ this.style.background=''; });
                        d.addEventListener('mousedown', function(e){
                            e.preventDefault();
                            src.value = m.label; hid.value = m.code; src.style.outline = '';
                            dd.style.display = 'none';
                            hid.dispatchEvent(new Event('change'));
                        });
                        dd.appendChild(d);
                    });
                    if (!list.length) dd.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted)">Tidak ditemukan</div>';
                    dd.style.display = '';
                }
                src.addEventListener('input',  function(){ hid.value = ''; render(this.value); });
                src.addEventListener('focus',  function(){ render(this.value); });
                src.addEventListener('blur',   function(){ setTimeout(function(){ dd.style.display='none'; }, 200); });
                window.addEventListener('scroll', function(){ if (dd.style.display !== 'none') pos(); }, true);
            })();

            function filterContacts() {
                const clientId = document.getElementById('client_id').value;
                const sel = document.getElementById('contact_id');
                const prev = sel.value || currentContactId;
                sel.innerHTML = '<option value="">- Pilih Contact Person -</option>';
                if (!clientId) return;
                allContacts.filter(c => String(c.client_id) === String(clientId)).forEach(c => {
                    const opt = document.createElement('option');
                    opt.value = c.id;
                    opt.textContent = c.name;
                    if (String(c.id) === String(prev)) opt.selected = true;
                    sel.appendChild(opt);
                });
            }

            // Searchable client picker
            (function(){
                const cliData = <?= json_encode(array_values($clients), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                const src = document.getElementById('cliSearch');
                const hid = document.getElementById('client_id');
                const dd  = document.getElementById('cliDrop');
                document.body.appendChild(dd);
                dd.style.cssText = 'display:none;position:fixed;background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,.12);z-index:9000;max-height:220px;overflow-y:auto';
                function pos() {
                    if (window.claraPosDrop) { window.claraPosDrop(src, dd, 220);
                        return;
                    }
                    var r = src.getBoundingClientRect();
                    dd.style.top = (r.bottom + 2) + 'px';
                    dd.style.left = r.left + 'px';
                    dd.style.width = r.width + 'px';
                }
                function render(q) {
                    pos();
                    const lq = q.toLowerCase().trim();
                    const list = lq ? cliData.filter(c =>
                        c.company_name.toLowerCase().includes(lq) ||
                        (c.brand_name && c.brand_name.toLowerCase().includes(lq))
                    ) : cliData;
                    dd.innerHTML = '';
                    var BATAS_CLI = 200;
                    list.slice(0, BATAS_CLI).forEach(function(c) {
                        const d = document.createElement('div');
                        d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9';
                        d.innerHTML = '<strong>' + esc(c.company_name) + '</strong>' + (c.brand_name ? ' <span style="color:var(--muted);font-size:11px">(' + esc(c.brand_name) + ')</span>' : '');
                        d.addEventListener('mouseover', function(){ this.style.background='#f0fdf4'; });
                        d.addEventListener('mouseout',  function(){ this.style.background=''; });
                        d.addEventListener('mousedown', function(e){
                            e.preventDefault();
                            src.value = c.company_name + (c.brand_name ? ' (' + c.brand_name + ')' : '');
                            hid.value = c.id;
                            src.style.outline = '';
                            dd.style.display = 'none';
                            filterContacts();
                        });
                        dd.appendChild(d);
                    });
                    if (window.claraBatasSaran) window.claraBatasSaran(dd, list.length, BATAS_CLI);
                    if (!list.length) dd.innerHTML = '<div style="padding:10px 14px;font-size:13px;color:var(--muted)">Tidak ditemukan</div>';
                    dd.style.display = '';
                }
                src.addEventListener('input', function(){ hid.value = ''; render(this.value); });
                src.addEventListener('focus', function(){ render(this.value); });
                src.addEventListener('blur',  function(){ setTimeout(function(){ dd.style.display='none'; }, 200); });
                window.addEventListener('scroll', function(){ if (dd.style.display !== 'none') pos(); }, true);
                document.querySelectorAll('form button[type=submit]').forEach(function(btn){
                    btn.addEventListener('click', function(e){
                        if (!hid.value) {
                            e.preventDefault(); e.stopImmediatePropagation();
                            src.style.outline = '2px solid #EF4444';
                            src.focus();
                        }
                    });
                });
            })();

            <?php if ($trx['module'] === 'media'): ?>
            function parseSizeM2(size) {
                const m = String(size).replace(/[mM²]/g, '').match(/(\d+\.?\d*)\s*[×xX×]\s*(\d+\.?\d*)/);
                return m ? parseFloat(m[1]) * parseFloat(m[2]) : 0;
            }
            <?php endif; ?>

            function fillMaster() {
                const m = byCode[document.getElementById('master_code').value];
                if (!m) return;
                claraSetRate(m.rate);
                document.getElementById('pricing_type').value = m.pricing_type || 'daily_point';
                document.getElementById('area_sqm').value = m.area_sqm || 0;
                <?php if ($trx['module'] === 'media'): ?>
                const area = parseSizeM2(m.size);
                if (area > 0) document.getElementById('area_sqm').value = area.toFixed(2);
                const mt = (m.media_type || '').toLowerCase();
                const isSlotMedia = mt === 'tvc' || mt.startsWith('led');
                const slotsWrap = document.getElementById('slots_wrap');
                if (slotsWrap) {
                    slotsWrap.style.display = isSlotMedia ? '' : 'none';
                    if (isSlotMedia) {
                        const si = document.getElementById('slots_input');
                        if (!si.value || si.value == '1') si.value = m.slots || 1;
                    }
                }
                <?php endif; ?>
            }
            document.getElementById('master_code').addEventListener('change', fillMaster);

            function checkRecognitionMonth() {
                const startVal = document.getElementById('start_date').value;
                const endVal   = document.getElementById('end_date').value;
                const wrap = document.getElementById('recognition_month_wrap');
                if (startVal && endVal && startVal.substring(0, 7) !== endVal.substring(0, 7)) {
                    wrap.style.display = '';
                } else {
                    wrap.style.display = 'none';
                }
            }
            function updateRecognitionHelp() {
                const val  = document.getElementById('recognition_month').value;
                const help = document.getElementById('recognition_help');
                const cycleWrap = document.getElementById('cycle_recognition_wrap');
                const pt   = (document.getElementById('pricing_type') || {}).value || '';
                // "Pengakuan per Siklus" hanya punya arti bila kontraknya memang
                // berjalan dalam SIKLUS BULANAN. Pada harga fixed/harian hanya ada
                // satu periode, jadi pilihan itu tidak mengubah apa pun — dan dulu
                // ia tetap tampil, membuat orang mengira sudah mengatur sesuatu
                // padahal nilainya tetap terbagi rata ke tiap bulan.
                const adaSiklus = (pt === 'monthly' || pt === 'monthly_area');
                help.textContent = val === 'spread'
                    ? (adaSiklus
                        ? 'Nilainya dibagi ke tiap siklus bulanan. Pilihan ini juga membuat kontraknya dihitung sebagai Recurring di Dashboard dan Laporan.'
                        : 'Nilainya dibagi rata ke setiap bulan yang dicakup kontrak. Kalau yang diinginkan seluruh nilai jatuh di SATU bulan, pilih Bulan Awal atau Bulan Akhir — bukan ini.')
                    : 'Satu acara dicatat utuh di satu bulan. Pilih bulan mana yang dipakai.';
                if (cycleWrap) cycleWrap.style.display = (val === 'spread' && adaSiklus) ? '' : 'none';
                peringatanPricing();
            }
            // Kontrak bulanan yang pricing-nya harian: "Spread per Bulan" membagi
            // nilai menurut jumlah HARI tiap bulan kalender, bukan satu nilai utuh
            // per siklus. Diingatkan sebelum tersimpan.
            function peringatanPricing() {
                var wrap = document.getElementById('peringatan_pricing');
                if (!wrap) return;
                var recog = document.getElementById('recognition_month');
                var pricing = document.getElementById('pricing_type');
                var s = (document.querySelector('[name=start_date]') || {}).value || '';
                var e = (document.querySelector('[name=end_date]') || {}).value || '';
                var lintas = s && e && s.substring(0, 7) !== e.substring(0, 7);
                var harian = pricing && pricing.value.indexOf('daily') === 0;
                wrap.style.display = (recog && recog.value === 'spread' && harian && lintas) ? '' : 'none';
            }
            document.getElementById('recognition_month').addEventListener('change', updateRecognitionHelp);
            // Dibagi rata tiap bulan = Recurring. Skripnya baru dimuat di kaki halaman.
            document.addEventListener('DOMContentLoaded', function () {
                var rm = document.getElementById('recognition_month');
                rm.addEventListener('change', claraRecurring(document.getElementById('recurring_flag'), function () { return rm.value === 'spread'; }));
            });
            document.getElementById('pricing_type').addEventListener('change', peringatanPricing);
            updateRecognitionHelp();
            document.getElementById('start_date').addEventListener('change', checkRecognitionMonth);
            document.getElementById('end_date').addEventListener('change', checkRecognitionMonth);
            document.getElementById('end_date').addEventListener('change', peringatanPricing);

            const overlapWarn = document.getElementById('overlap-warn');
            let overlapTimer = null;
            function checkOverlap() {
                clearTimeout(overlapTimer);
                overlapTimer = setTimeout(async () => {
                    const code  = document.getElementById('master_code').value;
                    const start = document.getElementById('start_date').value;
                    const end   = document.getElementById('end_date').value;
                    if (!code || !start || !end) { overlapWarn.style.display = 'none'; return; }
                    try {
                        const r = await fetch(`?r=transaction_overlap_check&master_code=${encodeURIComponent(code)}&start_date=${encodeURIComponent(start)}&end_date=${encodeURIComponent(end)}&exclude_id=<?= $id ?>`, { cache: 'no-store' });
                        const data = await r.json();
                        if (data.overlaps && data.overlaps.length) {
                            const rows = data.overlaps.map(o =>
                                `<li><strong>${o.company_name}</strong> · ${o.start_date} s/d ${o.end_date} · PIC: ${o.pic_name}</li>`
                            ).join('');
                            overlapWarn.innerHTML = `⚠ Unit ini sudah memiliki <strong>${data.overlaps.length}</strong> transaksi dengan tanggal yang overlap. Tetap bisa disimpan jika memang dibagi per slot/luasan.<ul style="margin:6px 0 0 16px">${rows}</ul>`;
                            overlapWarn.style.display = '';
                        } else {
                            overlapWarn.style.display = 'none';
                        }
                    } catch (_) {}
                }, 400);
            }
            document.getElementById('master_code').addEventListener('change', checkOverlap);
            document.getElementById('start_date').addEventListener('change', checkOverlap);
            document.getElementById('end_date').addEventListener('change', checkOverlap);
            checkOverlap();

            // ── Spread table helpers ─────────────────────────────────────────
            // Pre-load existing allocations sebagai initial overrides (untuk transaksi spread)
            var spreadOverrides = <?= json_encode($existingAllocations) ?>;
            var spreadBaseTotal = 0, spreadBaseStart = '', spreadBaseEnd = '', spreadBasePricing = '', spreadBaseCycle = 'cycle_start';

            // Dicari saat submit, bukan saat baris ini dijalankan: assets/spread-table.js
            // dimuat di footer sehingga fungsinya belum ada di sini (ReferenceError,
            // dan akibatnya override alokasi bulanan tidak ikut terkirim).
            document.querySelector('form').addEventListener('submit', function (e) {
                if (typeof syncOvrInputs === 'function') syncOvrInputs(e);
            });
            // ─────────────────────────────────────────────────────────────────

            // Rate disimpan di field tersembunyi (angka murni) sementara kotak yang
            // terlihat menampilkan format ribuan — keduanya harus selalu seiring.
            function claraSetRate(v) {
                var h = document.getElementById('unit_rate');
                if (!h) return;
                h.value = v || 0;
                var f = h.parentNode.querySelector('.override-fmt');
                if (f) f.value = v ? parseFloat(v).toLocaleString('id-ID') : '';
            }
            function kalkulasiTotal() {
                const startVal = document.getElementById('start_date').value;
                const endVal   = document.getElementById('end_date').value;
                const rate     = parseFloat(document.getElementById('unit_rate').value) || 0;
                const area     = parseFloat(document.getElementById('area_sqm').value) || 0;
                const pricing  = document.getElementById('pricing_type').value;
                const slotsEl  = document.getElementById('slots_input');
                const slots    = slotsEl && slotsEl.closest('#slots_wrap') && slotsEl.closest('#slots_wrap').style.display !== 'none'
                    ? (parseFloat(slotsEl.value) || 1) : 1;
                let days = 0;
                if (startVal && endVal) {
                    days = Math.round((new Date(endVal) - new Date(startVal)) / 86400000) + 1;
                }
                let total = 0;
                switch (pricing) {
                    case 'daily_point': total = rate * days; break;
                    case 'daily_slot':  total = rate * slots * days; break;
                    case 'daily_area':  total = rate * Math.max(1, area) * days; break;
                    case 'monthly_area': total = rate * Math.max(1, area); break;   // sebulan, sama seperti 'monthly' di pratinjau ini
                    case 'monthly':     total = rate; break;
                    case 'fixed':       total = rate; break;
                }
                document.getElementById('kalkulasi-result').style.display = 'block';
                document.getElementById('kalkulasi-nilai').textContent = 'Rp ' + Math.round(total).toLocaleString('id-ID');
                document.getElementById('kalkulasi-hari').textContent = days + ' hari';
                const overrideRaw = document.querySelector('input[name=override_amount]');
                var _orVal = overrideRaw && overrideRaw.value ? (parseFloat(overrideRaw.value) || 0) : 0;
                var _orEl  = document.getElementById('kalkulasi-override');
                if (_orEl) {
                    _orEl.innerHTML = _orVal > 0
                        ? ' &nbsp;|&nbsp; <strong style="color:#b45309">Override Aktual: Rp ' + Math.round(_orVal).toLocaleString('id-ID') + '</strong> <span style="color:#64748b">(nilai final yang dipakai — bukan kalkulasi)</span>'
                        : '';
                }

                const recogEl   = document.getElementById('recognition_month');
                const spreadDiv = document.getElementById('kalkulasi-spread');
                if (spreadDiv && recogEl && recogEl.value === 'spread' && startVal && endVal) {
                    var finalAmount = _orVal > 0 ? _orVal : total;
                    spreadBaseStart   = startVal;
                    spreadBaseEnd     = endVal;
                    spreadBasePricing = pricing;
                    spreadBaseCycle   = (document.getElementById('cycle_recognition') || {value:'cycle_start'}).value;
                    // Monthly: total = rate × jumlah siklus jika tidak ada override
                    if (pricing === 'monthly' && _orVal <= 0) {
                        var _cycles = spreadMonths(startVal, endVal, pricing, spreadBaseCycle);
                        finalAmount = rate * _cycles.length;
                    }
                    spreadBaseTotal   = finalAmount;
                    renderSpreadTable();
                } else if (spreadDiv) {
                    spreadDiv.style.display = 'none';
                }
            }

            document.getElementById('pricing_type').addEventListener('change', kalkulasiTotal);
            var cycleEl = document.getElementById('cycle_recognition');
            if (cycleEl) cycleEl.addEventListener('change', kalkulasiTotal);
            var orInp = document.querySelector('input[name=override_amount]');
            if (orInp && orInp.previousElementSibling) {
                orInp.previousElementSibling.addEventListener('input', function () {
                    var rVal = this.value.replace(/\D/g, '');
                    orInp.value = rVal;
                    var rEl = document.getElementById('recognition_month');
                    if (rEl && rEl.value === 'spread') {
                        kalkulasiTotal();
                    }
                });
            }


            // Auto-tampilkan tabel nominal per bulan saat form edit dibuka.
            //
            // DITUNDA sampai seluruh halaman termuat. assets/spread-table.js
            // disisipkan di kaki halaman, jadi saat baris ini dijalankan
            // renderSpreadTable() belum ada — dan ReferenceError-nya mematikan
            // kalkulasiTotal() di tengah jalan. Akibatnya tabel per bulan tidak
            // pernah muncul di form Edit, dan nominal khusus yang sudah
            // tersimpan tidak ikut terkirim waktu disimpan.
            <?php if (($trx['billing_method'] ?? '') === 'spread'): ?>
            if (document.readyState === 'complete') kalkulasiTotal();
            else window.addEventListener('load', kalkulasiTotal);
            <?php endif; ?>
        </script>
        <?php
    });
}

function transaction_update(PDO $pdo): void
{
    verify_csrf();
    $id = (int) post('id');
    $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
    $stmt->execute([$id, current_property_id()]);
    $existing = $stmt->fetch();
    if (!$existing) {
        flash('Transaksi tidak ditemukan atau sudah dibatalkan.');
        redirect_to('dashboard');
    }
    trx_jaga_cakupan_sales($pdo, $existing);

    // Transaksi yang terbit dari dokumen bertanda tangan: formulirnya mematikan
    // seluruh kolom nilai demi kejelasan — dan kolom yang disabled TIDAK ikut
    // terkirim. Tanggalnya lalu terbaca kosong dan penyimpanan ditolak dengan
    // "tanggal mulai wajib diisi", padahal yang hendak diubah cuma PIC atau
    // nomor invoice. Akibatnya kontrak yang sudah diteken tidak pernah bisa
    // diperbarui sama sekali. Nilai lamanya dipakai di sini, dan toh di bawah
    // seluruh field nilai ditimpa lagi dari baris yang tersimpan.
    $lockSkp = _trx_locking_skp($pdo, $id, current_property_id());
    $start  = (string) post('start_date');
    $end    = (string) post('end_date');
    $months = (int) post('contract_months', 0);
    if ($lockSkp) {
        $start  = (string) $existing['start_date'];
        $end    = (string) $existing['end_date'];
        $months = (int) $existing['contract_months'];
    }
    if (!transaction_date_ok($start)) {
        flash('Perubahan tidak disimpan: tanggal mulai wajib diisi dengan tanggal yang benar.');
        redirect_to('transaction_edit', ['id' => $id]);
    }
    if (!$end && $months > 0) {
        $end = (new DateTimeImmutable($start))->modify('+' . $months . ' month')->modify('-1 day')->format('Y-m-d');
    }
    if (!$end) {
        $end = $start;
    }
    if (!transaction_date_ok($end) || $end < $start) {
        flash('Perubahan tidak disimpan: tanggal selesai tidak valid atau lebih awal dari tanggal mulai.');
        redirect_to('transaction_edit', ['id' => $id]);
    }

    $clientId  = (int) post('client_id');
    $contactId = (int) post('contact_id');

    // Menyunting baris B sampai persis sama dengan baris A menghasilkan kembar
    // yang sama saja — jadi diperiksa di sini juga, dengan baris ini sendiri
    // dikecualikan (menyimpan tanpa mengubah apa pun tidak boleh ditolak).
    // Transaksi terkunci tidak mungkin berubah jadi kembar: unit, client, dan
    // tanggalnya tidak ikut terkirim dan memang tidak boleh berubah.
    $kembar = $lockSkp ? [] : transaksi_kembar(
        $pdo, current_property_id(), (string) $existing['module'], (string) post('master_code'),
        $clientId ?: null, $start, $end, $id
    );
    if ($kembar) {
        flash(pesan_transaksi_kembar($kembar, (string) post('master_code'), $start, $end));
        redirect_to('transaction_edit', ['id' => $id]);
    }

    $trx = [
        'module'          => $existing['module'],
        'master_code'     => post('master_code'),
        'content_note'    => post('content_note'),
        'start_date'      => $start,
        'end_date'        => $end,
        'quantity'        => (float) post('quantity', 1),
        'slots'           => (float) post('slots', 1),
        'area_sqm'        => (float) post('area_sqm', 0),
        'pricing_type'    => post('pricing_type'),
        'unit_rate'       => (float) post('unit_rate', 0),
        'contract_months' => $months ?: null,
        'billing_method'     => 'anchor_cycle',
        'recurring_flag'     => post('recurring_flag') ? 1 : 0,
        'cycle_recognition'  => post('cycle_recognition', 'cycle_start'),
        'pic_name'           => post('pic_name'),
        // Kolom yang TIDAK ADA di formulir harus mempertahankan isinya, bukan
        // ditimpa string kosong. post() tidak bisa membedakan "dikosongkan
        // orang" dari "tidak pernah dikirim" — pembedanya ada di $_POST.
        'referrer_name'      => array_key_exists('referrer_name', $_POST)
                                ? (trim((string) post('referrer_name')) ?: null)
                                : $existing['referrer_name'],
        'remarks'            => array_key_exists('remarks', $_POST) ? post('remarks') : $existing['remarks'],
        'invoice_no'         => array_key_exists('invoice_no', $_POST)
                                ? (trim((string) post('invoice_no')) ?: null)
                                : $existing['invoice_no'],
    ];
    // ── LOCK offer-first ─────────────────────────────────────────────────────
    // Transaksi yang terbit dari SKP approved/signed → field NILAI dikunci agar
    // tak menyimpang dari dokumen bertanda tangan. Hanya PIC / referrer / no.
    // invoice / catatan / kontak yang boleh berubah. Paksa nilai lama (server-
    // side; tak percaya form). Alokasi bulanan TIDAK disentuh.
    //
    // Nilai lama dipasang SEBELUM apa pun dihitung. Dulu totalCalculated()
    // dipanggil lebih dulu atas isian formulir — dan karena formulir mematikan
    // kolom nilai, pricing_type-nya null dan permintaannya mati dengan fatal
    // error, bukan tersimpan.
    if ($lockSkp) {
        // Yang dikunci adalah apa yang TERCETAK di surat: nilai, tanggal, unit,
        // luas, tarif. Cara nilainya dibukukan ke bulan — sekaligus atau dibagi
        // per bulan, dan berapa tiap bulannya — tidak ada di surat mana pun,
        // jadi tetap boleh diatur. Syaratnya satu: jumlah seluruh bulan harus
        // tetap persis sama dengan nilai yang terkunci. Itu diperiksa di bawah.
        foreach (['master_code', 'content_note', 'start_date', 'end_date', 'quantity', 'slots',
                  'area_sqm', 'pricing_type', 'unit_rate', 'contract_months',
                  'total_calculated', 'override_amount', 'final_amount'] as $f) {
            $trx[$f] = $existing[$f];
        }
        $clientId = (int) $existing['client_id'];
    } else {
        $calculated = AllocationService::totalCalculated($trx);
        $override = post('override_amount') !== '' ? (float) post('override_amount') : null;
        $trx['total_calculated'] = $calculated;
        $trx['override_amount']  = $override;
        $trx['final_amount']     = $override ?: $calculated;
    }

    // Bulan pengakuan dibaca dari formulir, terkunci maupun tidak.
    // Bawaannya mengikuti baris yang tersimpan — bukan 'start' — supaya kontrak
    // yang pilihannya sedang disembunyikan (mulai & selesai di bulan yang sama)
    // tidak diam-diam berpindah metode, yang ikut menggeser angkanya di
    // pembagian Recurring/Non-Recurring pada Dashboard.
    $bawaanRecog = ($existing['billing_method'] ?? '') === 'spread'
        ? 'spread'
        : ((($existing['cycle_recognition'] ?? '') === 'cycle_end') ? 'end' : 'start');
    $recognitionMonth = post('recognition_month', $bawaanRecog);
    if ($recognitionMonth === 'spread') {
        $trx['billing_method'] = 'spread';
        $trx['recurring_flag'] = 1;   // dibagi rata tiap bulan = Recurring
        $trx['period_key']     = substr($start, 0, 7);
    } else {
        $trx['billing_method'] = 'anchor_cycle';
        $trx['period_key'] = $recognitionMonth === 'end' ? substr($end, 0, 7) : substr($start, 0, 7);
        if (substr($start, 0, 7) !== substr($end, 0, 7)) {
            $trx['recognition_period'] = $trx['period_key'];
        }
    }

    $pdo->prepare(
        'UPDATE transactions SET master_code=:master_code, period_key=:period_key,
         client_id=:client_id, contact_id=:contact_id,
         content_note=:content_note, start_date=:start_date, end_date=:end_date, quantity=:quantity, slots=:slots,
         area_sqm=:area_sqm, pricing_type=:pricing_type, unit_rate=:unit_rate, contract_months=:contract_months,
         billing_method=:billing_method, recurring_flag=:recurring_flag, cycle_recognition=:cycle_recognition,
         total_calculated=:total_calculated, override_amount=:override_amount, final_amount=:final_amount,
         pic_name=:pic_name, referrer_name=:referrer_name, remarks=:remarks, invoice_no=:invoice_no,
         updated_at=CURRENT_TIMESTAMP, updated_by=:updated_by WHERE id=:id AND property_id=:property_id'
    )->execute([
        ':master_code'       => $trx['master_code'],
        ':period_key'        => $trx['period_key'],
        ':client_id'         => $clientId ?: null,
        ':contact_id'        => $contactId ?: null,
        ':content_note'      => $trx['content_note'],
        ':start_date'        => $trx['start_date'],
        ':end_date'          => $trx['end_date'],
        ':quantity'          => $trx['quantity'],
        ':slots'             => $trx['slots'],
        ':area_sqm'          => $trx['area_sqm'],
        ':pricing_type'      => $trx['pricing_type'],
        ':unit_rate'         => $trx['unit_rate'],
        ':contract_months'   => $trx['contract_months'],
        ':billing_method'    => $trx['billing_method'],
        ':recurring_flag'    => $trx['recurring_flag'],
        ':cycle_recognition' => $trx['cycle_recognition'],
        ':total_calculated'  => $trx['total_calculated'],
        ':override_amount'   => $trx['override_amount'],
        ':final_amount'      => $trx['final_amount'],
        ':pic_name'          => $trx['pic_name'],
        ':referrer_name'     => $trx['referrer_name'],
        ':remarks'           => $trx['remarks'],
        ':invoice_no'        => $trx['invoice_no'],
        ':updated_by'        => clara_pelaku(),
        ':id'                => $id,
        ':property_id'       => current_property_id(),
    ]);

    $monthOverrides = [];
    foreach (($_POST['month_overrides'] ?? []) as $k => $v) {
        if (preg_match('/^\d{4}-\d{2}$/', (string) $k) && $v !== '') {
            $monthOverrides[(string) $k] = (float) $v;
        }
    }
    // Lihat catatan di transaction_save(): niatnya disimpan terpisah.
    AllocationService::simpanMonthOverrides($pdo, current_property_id(), $id, $monthOverrides, clara_pelaku(), true);
    // Nilai kontrak baru saja mungkin bergeser (rate, luas, periode, Override
    // Aktual). Pembagian income yang masih memakai angka lama akan dianggap
    // tidak pas lalu DIBUANG oleh picSplits(), dan seluruh income menempel ke
    // PIC dokumen — Alfa jadi nol, Shinta dapat semuanya. Porsinya diskalakan
    // dulu supaya pembagiannya selamat melewati perhitungan ini.
    AllocationService::skalakanPembagian($pdo, $id, (float) ($trx['final_amount'] ?: $trx['total_calculated']));
    AllocationService::saveAllocations($pdo, $id, $trx, $monthOverrides);

    // Penjaga terakhir untuk kontrak berdokumen tanda tangan: jumlah seluruh
    // bulan WAJIB sama dengan nilai yang terkunci. Diperiksa dari baris yang
    // benar-benar tertulis, bukan dari niat — jadi tidak ada jalur perhitungan
    // yang bisa lolos tanpa ketahuan. Kalau meleset, pembagiannya dikembalikan
    // ke keadaan semula dan orangnya diberi tahu selisihnya berapa.
    if ($lockSkp) {
        $cek = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM transaction_allocations
                               WHERE transaction_id = ? AND property_id = ?');
        $cek->execute([$id, current_property_id()]);
        $jumlahBulan = (float) $cek->fetchColumn();
        $nilaiKunci  = (float) $existing['final_amount'];
        if (abs($jumlahBulan - $nilaiKunci) > 0.5) {
            $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ?')->execute([$id]);
            $pdo->prepare('UPDATE transactions SET final_amount = ?, override_amount = ? WHERE id = ?')
                ->execute([$nilaiKunci, $existing['override_amount'], $id]);
            AllocationService::saveAllocations($pdo, $id, $trx);
            flash('Pembagian per bulan TIDAK disimpan: jumlahnya Rp ' . number_format($jumlahBulan, 0, ',', '.')
                . ', sedangkan nilai kontrak yang terkunci ' . ($lockSkp['doc_type'] === 'sks' ? 'SKS' : 'SKP')
                . ' No. ' . $lockSkp['skp_no'] . ' adalah Rp ' . number_format($nilaiKunci, 0, ',', '.')
                . ' (selisih Rp ' . number_format(abs($jumlahBulan - $nilaiKunci), 0, ',', '.')
                . '). Pembagiannya dikembalikan seperti semula.');
            redirect_to('allocation_detail', ['id' => $id]);
        }
    }
    audit($pdo, 'update', 'transactions', (string) $id, $trx, (array) $existing);
    flash($lockSkp
        ? ('Transaksi diperbarui. Nilai kontrak tetap ' . money($existing['final_amount']) . ' sesuai '
           . ($lockSkp['doc_type'] === 'sks' ? 'SKS' : 'SKP') . ' No. ' . $lockSkp['skp_no'] . '; pembagian per bulan dihitung ulang.')
        : 'Transaksi diperbarui dan alokasi dihitung ulang.');
    redirect_to('allocation_detail', ['id' => $id]);
}

/**
 * Tambah satu tahap harga pada kontrak berjalan, lalu terapkan HANYA ke bulan
 * yang belum lewat. Bulan yang sudah ditutup tidak boleh bergeser karena
 * laporannya sudah dipakai & diaudit.
 */
function price_step_save(PDO $pdo): void
{
    require_permission('approve_skp');
    verify_csrf();
    $pid  = current_property_id();
    $id   = (int) post('id');
    $mulai = trim((string) post('effective_from'));
    $nilai = (float) preg_replace('/\D/', '', (string) post('monthly_amount'));
    $label = trim((string) post('label')) ?: null;
    $alasan = trim((string) post('alasan'));
    $kembali = ['allocation_detail', ['id' => $id]];

    $st = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
    $st->execute([$id, $pid]);
    $trx = $st->fetch();
    if (!$trx) { flash('Transaksi tidak ditemukan.'); redirect_to('transactions'); }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $mulai)) { flash('Tanggal berlaku belum benar.'); redirect_to(...$kembali); }
    if ($nilai <= 0) { flash('Harga per bulan harus diisi.'); redirect_to(...$kembali); }
    if (($trx['billing_method'] ?? '') !== 'spread' || ($trx['pricing_type'] ?? '') !== 'monthly') {
        flash('Jadwal harga hanya untuk kontrak bulanan dengan pengakuan Spread per Bulan.');
        redirect_to(...$kembali);
    }
    // Bulan yang sudah lewat laporannya sudah terbit; menaikkan harga ke belakang
    // akan menulis ulang angka yang sudah dipakai & diaudit.
    $awalBulanIni = date('Y-m-01');
    if ($mulai < $awalBulanIni) {
        flash('Tanggal berlaku tidak boleh di bulan yang sudah lewat (paling awal ' . date('d/m/Y', strtotime($awalBulanIni)) . ').');
        redirect_to(...$kembali);
    }
    if ($mulai < (string) $trx['start_date'] || $mulai > (string) $trx['end_date']) {
        flash('Tanggal berlaku harus berada di dalam masa kontrak (' . $trx['start_date'] . ' s/d ' . $trx['end_date'] . ').');
        redirect_to(...$kembali);
    }

    // Menaikkan harga kontrak yang surat/SKS-nya sudah bertanda tangan memang
    // dibutuhkan (kasus kenaikan harga di tengah jalan), tapi nilainya jadi
    // berbeda dari kertas yang dipegang client — jadi alasannya wajib dicatat
    // dan nomor dokumennya ikut masuk audit, setara pembatalan transaksi.
    $lockSkp = _trx_locking_skp($pdo, $id, $pid);
    if ($lockSkp && $alasan === '') {
        flash('Alasan perubahan wajib diisi: nilai kontrak akan berbeda dari '
            . ($lockSkp['doc_type'] === 'sks' ? 'SKS' : 'SKP') . ' No. ' . $lockSkp['skp_no'] . '.');
        redirect_to(...$kembali);
    }

    require_once dirname(__DIR__) . '/AllocationService.php';
    $uname = clara_pelaku();
    $pdo->beginTransaction();
    try {
        // Tahap pertama = harga yang berlaku sekarang, supaya bulan sebelum
        // tanggal berlaku tetap punya acuan bila alokasinya dihitung ulang.
        if (!AllocationService::priceSteps($pdo, $id)) {
            // Dijumlah per siklus: satu siklus bisa punya beberapa baris bila
            // income-nya dibagi ke beberapa PIC.
            $awal = $pdo->prepare('SELECT SUM(amount) FROM transaction_allocations WHERE transaction_id = ?
                                   GROUP BY allocation_start ORDER BY allocation_start LIMIT 1');
            $awal->execute([$id]);
            $lama = (float) ($awal->fetchColumn() ?: 0);
            if ($lama > 0) {
                $pdo->prepare('INSERT INTO price_steps (property_id, transaction_id, effective_from, monthly_amount, label, created_by) VALUES (?,?,?,?,?,?)')
                    ->execute([$pid, $id, $trx['start_date'], $lama, 'Harga awal', $uname]);
            }
        }
        $pdo->prepare('DELETE FROM price_steps WHERE transaction_id = ? AND effective_from = ?')->execute([$id, $mulai]);
        $pdo->prepare('INSERT INTO price_steps (property_id, transaction_id, effective_from, monthly_amount, label, created_by) VALUES (?,?,?,?,?,?)')
            ->execute([$pid, $id, $mulai, $nilai, $label, $uname]);
        $hasil = AllocationService::terapkanTahapKeDepan($pdo, $id, $mulai);
        // Alokasinya sudah dibangun ulang dengan porsi tiap PIC yang terjaga,
        // tetapi nilai kontraknya ikut berubah — pembagian yang masih berangka
        // lama akan dibuang pada perhitungan berikutnya. Disamakan sekarang.
        AllocationService::selaraskanPembagian($pdo, $id, $pid);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit($pdo, 'price_step', 'transactions', (string) $id, [
        'mulai' => $mulai, 'nilai' => $nilai, 'label' => $label,
        'melampaui_dokumen' => $lockSkp['skp_no'] ?? null, 'alasan' => $alasan ?: null,
        'total_baru' => $hasil['total'], 'baris_diubah' => $hasil['diubah'],
    ]);
    flash('Harga baru berlaku mulai ' . date('d/m/Y', strtotime($mulai)) . '. '
        . $hasil['diubah'] . ' baris bulan disesuaikan; nilai kontrak kini ' . money($hasil['total']) . '.');
    redirect_to(...$kembali);
}

/**
 * Ubah pembagian income satu transaksi dari halaman Detail Alokasi.
 *
 * Form SKP terkunci begitu dokumen disubmit, padahal pembagian income kadang
 * baru disepakati sesudahnya. Nominal per bulan TIDAK dihitung ulang di sini —
 * hanya dipecah ulang menurut porsi baru, sehingga bulan yang sudah ditutup
 * nilainya tetap. Aturannya sama dengan di SKP: jumlah pembagian wajib PAS
 * dengan nilai kontrak; kosong = seluruh income kembali ke PIC transaksi.
 */
function pic_split_save(PDO $pdo): void
{
    require_permission('approve_skp');
    verify_csrf();
    $pid = current_property_id();
    $id  = (int) post('id');
    $kembali = ['allocation_detail', ['id' => $id]];

    $st = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
    $st->execute([$id, $pid]);
    $trx = $st->fetch();
    if (!$trx) { flash('Transaksi tidak ditemukan atau sudah dibatalkan.'); redirect_to('transactions'); }

    // PIC ganda digabung; nama di luar master_pic aktif ditolak terang-terangan
    // karena tidak akan pernah muncul di laporan per PIC.
    $pic = (array) ($_POST['bagi_pic'] ?? []);
    $rp  = (array) ($_POST['bagi_nominal'] ?? []);
    $jml = [];
    foreach ($pic as $i => $nama) {
        $nama = trim((string) $nama);
        $n = (float) preg_replace('/\D/', '', (string) ($rp[$i] ?? '0'));
        if ($nama === '' || $n <= 0) continue;
        $jml[$nama] = ($jml[$nama] ?? 0) + $n;
    }
    if ($jml) {
        $sah = $pdo->prepare("SELECT name FROM master_pic WHERE property_id = ? AND status = 'active'");
        $sah->execute([$pid]);
        $sah = $sah->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $salah = array_diff(array_keys($jml), $sah);
        if ($salah) {
            flash('PIC tidak dikenal / tidak aktif: ' . implode(', ', $salah) . '. Pembagian tidak disimpan.');
            redirect_to(...$kembali);
        }
        $acuan = round((float) ($trx['final_amount'] ?: $trx['total_calculated']));
        $total = round(array_sum($jml));
        if ($total !== $acuan) {
            $selisih = $acuan - $total;
            flash('Pembagian income ' . ($selisih > 0 ? 'kurang ' : 'lebih ') . money(abs($selisih))
                . ' (terbagi ' . money($total) . ' dari ' . money($acuan) . '). Tidak disimpan.');
            redirect_to(...$kembali);
        }
    }

    $lama = $pdo->prepare('SELECT pic_name, amount FROM transaction_pic_splits WHERE transaction_id = ? ORDER BY id');
    $lama->execute([$id]);
    $lama = $lama->fetchAll(PDO::FETCH_ASSOC) ?: [];

    require_once dirname(__DIR__) . '/AllocationService.php';
    $uname = clara_pelaku();
    $skpId = $pdo->prepare('SELECT id FROM skp_documents WHERE transaction_id = ? AND property_id = ? ORDER BY id DESC LIMIT 1');
    $skpId->execute([$id, $pid]);
    $skpId = (int) ($skpId->fetchColumn() ?: 0);

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM transaction_pic_splits WHERE transaction_id = ?')->execute([$id]);
        if ($jml) {
            $ins = $pdo->prepare('INSERT INTO transaction_pic_splits (property_id, transaction_id, skp_id, pic_name, amount, created_by) VALUES (?,?,?,?,?,?)');
            foreach ($jml as $nama => $n) $ins->execute([$pid, $id, $skpId ?: null, $nama, $n, $uname]);
        }
        AllocationService::terapkanPembagian($pdo, $id, $trx['pic_name'] ?: null);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit($pdo, 'pic_split', 'transactions', (string) $id,
        ['bagi' => $jml], ['bagi' => array_column($lama, 'amount', 'pic_name')]);
    flash($jml
        ? 'Pembagian income disimpan untuk ' . count($jml) . ' PIC. Alokasi bulanan dipecah ulang.'
        : 'Pembagian income dikosongkan — seluruh income kembali ke ' . ($trx['pic_name'] ?: 'PIC transaksi') . '.');
    redirect_to(...$kembali);
}

function allocation_detail(PDO $pdo): void
{
    $id = (int) getv('id');
    $stmt = $pdo->prepare(
        'SELECT t.*, (' . recurring_match_sql('t') . ') AS is_recurring,
                c.company_name, c.brand_name, cc.name cp_name, cc.phone cp_phone
         FROM transactions t
         LEFT JOIN master_clients c ON c.id = t.client_id
         LEFT JOIN master_client_contacts cc ON cc.id = t.contact_id
         WHERE t.id = ? AND t.property_id = ?'
    );
    $stmt->execute([$id, current_property_id()]);
    $trx = $stmt->fetch();
    if (!$trx) {
        flash('Transaksi tidak ditemukan.');
        redirect_to('dashboard');
    }
    trx_jaga_cakupan_sales($pdo, $trx);
    $alloc = $pdo->prepare('SELECT * FROM transaction_allocations WHERE transaction_id = ? AND property_id = ? ORDER BY allocation_start, period_key, id');
    $alloc->execute([$id, current_property_id()]);
    $allocRows = $alloc->fetchAll();
    // Income yang dibagi ke beberapa PIC membuat satu bulan punya beberapa baris.
    // Tanpa kolom PIC barisnya terlihat kembar; dengan kolom ini jelas baris mana
    // milik siapa, dan subtotal per bulan menunjukkan nilai siklus seutuhnya.
    $picBaris = array_values(array_unique(array_filter(array_column($allocRows, 'pic_name'))));
    $adaBagi  = count($picBaris) > 1;
    // Pembagian income tersimpan + daftar PIC untuk mengubahnya di sini.
    // Form SKP terkunci begitu dokumen disubmit, jadi tanpa panel ini
    // pembagian tidak bisa dilihat maupun dikoreksi lagi.
    $bq = $pdo->prepare('SELECT pic_name, amount FROM transaction_pic_splits WHERE transaction_id = ? ORDER BY id');
    $bq->execute([$id]);
    $bagiTrx = $bq->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $pq = $pdo->prepare("SELECT name, (show_achievement = 1 AND target_share > 0) AS di_laporan
                         FROM master_pic WHERE property_id = ? AND status = 'active' ORDER BY name");
    $pq->execute([current_property_id()]);
    $picPilihan = $pq->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $bisaUbahBagi = can('approve_skp');
    // Nominal satu bulan boleh disetel sendiri bila kontraknya memang menyentuh
    // lebih dari satu bulan — bukan hanya bila metodenya Spread. Kontrak yang
    // diakui sekaligus pun bisa punya beberapa baris bulan, dan sebelumnya
    // baris-baris itu tampil di layar tanpa satu pun cara mengubahnya.
    // Satu bulan saja tidak diberi tombol: mengubahnya sama dengan mengubah
    // nilai kontrak, dan itu sudah ada tempatnya di "Override Aktual".
    $acuanBagiTrx = round((float) ($trx['final_amount'] ?: $trx['total_calculated']));
    $lockSkp = _trx_locking_skp($pdo, $id, current_property_id());
    // Dihitung dari bulan yang BERNILAI, bukan dari jumlah baris. Kontrak yang
    // diakui sekaligus punya beberapa baris bulan tetapi hanya satu yang berisi
    // — di situ tidak ada pembagian yang bisa diatur, dan tombolnya hanya akan
    // mengundang orang mengisi bulan yang memang harus nol.
    $bulanTersentuh = count(array_unique(array_column(
        array_filter($allocRows, fn($r) => (float) $r['amount'] > 0), 'period_key')));
    // Dokumen bertanda tangan TIDAK menghalangi pengaturan nominal per bulan:
    // pembagian ke bulan tidak tercetak di surat. Nilai kontraknya yang dijaga
    // — server menolak dan mengembalikan pembagiannya bila jumlahnya meleset.
    $bisaUbahBulan  = can('manage_transactions') && $bulanTersentuh > 1;
    $nilaiTerkunci  = $lockSkp ? round((float) ($trx['final_amount'] ?: $trx['total_calculated'])) : 0.0;
    $ovrTersimpan   = AllocationService::monthOverrides($pdo, $id);
    // Jadwal harga bertahap kontrak ini (kosong = harga tunggal).
    require_once dirname(__DIR__) . '/AllocationService.php';
    $tahap = AllocationService::priceSteps($pdo, $id);
    $bisaUbahHarga = can('approve_skp') && ($trx['billing_method'] ?? '') === 'spread' && ($trx['pricing_type'] ?? '') === 'monthly';
    // Transaksi yang terbit dari dokumen bertanda tangan tetap boleh dinaikkan —
    // itu memang kebutuhannya — tapi harus terbaca jelas bahwa nilainya lalu
    // berbeda dari surat yang dipegang client.
    $bedaDariSurat = _trx_tahap_beda_dari_surat($lockSkp, $tahap);
    // ── Kenapa nilainya belum terhitung di laporan mana pun? ────────────────
    // Tanpa baris alokasi, transaksi ini menyumbang Rp 0 ke Dashboard, Laporan
    // PIC, dan papan Achievement — sementara halaman ini tetap memperlihatkan
    // nilai kontraknya utuh dan menyebut nama PIC-nya. Dua kalimat yang
    // bertentangan, dan yang membaca menyimpulkan "income saya hilang".
    // Sebabnya hampir selalu sama dan bisa disebutkan: dokumennya belum diteken
    // client. Dikatakan di sini, bukan dibiarkan ditebak.
    $sebabNol = null;
    if (!$allocRows) {
        $dq = $pdo->prepare(
            "SELECT id, skp_no, doc_type, status, revisi_ke, signed_at FROM skp_documents
              WHERE property_id = ? AND (transaction_id = ? OR id = ?) AND deleted_at IS NULL
              ORDER BY id DESC LIMIT 1"
        );
        $dq->execute([current_property_id(), $id, (int) ($trx['skp_id'] ?? 0)]);
        $dok     = $dq->fetch() ?: null;
        $ttdDari = ttd_wajib_mulai($pdo);
        $kena    = ttd_wajib_untuk($pdo, (string) ($trx['created_at'] ?? ''));
        // Nomor dokumen baru terbit saat disetujui, jadi draft & submitted belum
        // punya satu pun — disebut tanpa nomor, bukan dengan tempelan janggal.
        $noDok   = trim((string) ($dok['skp_no'] ?? ''));
        $sebut   = $noDok !== '' ? 'Dokumen ' . $noDok : 'Dokumen transaksi ini';
        // 'judul' dicetak lewat h(); 'isi' dicetak apa adanya karena memuat
        // penekanan — jadi nomor dokumen yang masuk ke 'isi' diamankan di sini.
        $sebutH  = h($sebut);
        $labelSt = ['draft' => 'masih draft', 'submitted' => 'sudah disubmit, menunggu approval',
                    'approved' => 'sudah disetujui manager', 'rejected' => 'DITOLAK', 'signed' => 'sudah diteken'];

        if (!$dok) {
            $sebabNol = ['nada' => 'amber', 'judul' => 'Belum ada dokumen untuk transaksi ini',
                'isi' => 'Alokasi bulanan terbentuk dari dokumen (SKP / SKS / Form Utilities). Selama dokumennya belum dibuat, nilai kontrak ini tidak masuk ke laporan mana pun.',
                'aksi' => null];
        } elseif (($dok['status'] ?? '') === 'rejected') {
            $sebabNol = ['nada' => 'merah', 'judul' => $sebut . ' ditolak',
                'isi' => 'Selama dokumennya ditolak, nilainya sengaja tidak diakui. Perbaiki dokumennya lalu ajukan ulang.',
                'aksi' => ['Buka dokumen', '?r=skp_form&id=' . (int) $dok['id']]];
        } elseif (empty($dok['signed_at']) && $kena) {
            $sebabNol = ['nada' => 'amber', 'judul' => $sebut . ' belum ditandatangani client',
                'isi' => 'Sejak ' . h(date('d/m/Y', strtotime($ttdDari))) . ', income baru diakui setelah client meneken dokumennya. '
                       . 'Dokumen ini ' . ($labelSt[$dok['status'] ?? ''] ?? (string) ($dok['status'] ?? '')) . ', jadi belum ada alokasi bulanan '
                       . 'dan nilainya Rp 0 di Dashboard, Laporan PIC, maupun papan Achievement. '
                       . 'Kirim tautan tanda tangan ke client, atau unggah surat yang sudah diteken.',
                'aksi' => ['Buka dokumen', '?r=skp_form&id=' . (int) $dok['id']]];
        } else {
            $sebabNol = ['nada' => 'merah', 'judul' => 'Alokasi bulanan tidak terbentuk',
                'isi' => $sebutH . ' sudah selesai, tetapi baris alokasinya tidak ada &mdash; ini bukan keadaan yang wajar. '
                       . 'Nilainya Rp 0 di semua laporan sampai alokasinya dibangun ulang. Laporkan ke IT dengan menyebut nomor transaksi ini.',
                'aksi' => null];
        }
    }
    // ── Kalau income-nya MEMANG sudah masuk, katakan juga ──────────────────
    // Tidak adanya peringatan bukan jawaban: orang yang bertanya "income saya
    // sudah masuk belum?" tetap harus pergi ke Laporan PIC untuk memastikan,
    // dan kalau di sana angkanya tidak dicari-cari sampai ketemu ia pulang
    // dengan dugaan yang sama. Jadi dijawab di tempat ia bertanya.
    $sudahMasuk = null;
    if ($allocRows) {
        $blnIni   = date('Y-m');
        $porsiIni = 0.0;
        $jumlah   = 0.0;
        $bulanSet = [];
        foreach ($allocRows as $r) {
            $jumlah += (float) $r['amount'];
            $bulanSet[(string) $r['period_key']] = true;
            if ((string) $r['period_key'] === $blnIni) $porsiIni += (float) $r['amount'];
        }
        $kunciBulan = array_keys($bulanSet);
        sort($kunciBulan);
        $sudahMasuk = [
            'bulan_ini'  => $blnIni,
            'porsi_ini'  => $porsiIni,
            'punya_ini'  => array_key_exists($blnIni, $bulanSet),
            'jumlah'     => $jumlah,
            'n_bulan'    => count($kunciBulan),
            'dari'       => $kunciBulan[0] ?? '',
            'sampai'     => $kunciBulan[count($kunciBulan) - 1] ?? '',
            'atas_nama'  => $picBaris,
        ];
    }
    /* Jejak pengalihan PIC: halaman INILAH yang memperlihatkan nama PIC
       bulan per bulan. Tanpa keterangan di sini, PIC baru membaca nama
       orang lain di bulan-bulan lampau dan mengiranya kesalahan data. */
    $jejakAlih = pic_pengalihan_jejak($pdo, (int) $id);
    layout('Detail Alokasi Transaksi #' . $id, function () use ($jejakAlih, $trx, $allocRows, $adaBagi, $picBaris, $sebabNol, $sudahMasuk, $lockSkp, $tahap, $bisaUbahHarga, $bedaDariSurat, $bagiTrx, $picPilihan, $bisaUbahBagi, $acuanBagiTrx, $bisaUbahBulan, $nilaiTerkunci, $ovrTersimpan) {
        ?>
        <?php foreach ($jejakAlih as $jj): ?>
        <div class="panel" style="background:#eff6ff;border-color:#bfdbfe;color:#1e3a8a;margin-bottom:12px">
            <div style="display:flex;gap:12px;align-items:flex-start">
                <span style="font-size:20px;line-height:1.3;flex-shrink:0">&#8644;</span>
                <div style="font-size:13px;line-height:1.75">
                    <div style="font-weight:800;font-size:15px;margin-bottom:5px">
                        Transaksi ini dialihkan dari <?= h((string) $jj['pic_lama']) ?>
                        ke <?= h((string) $jj['pic_baru']) ?>
                    </div>
                    Berdasarkan Formulir Pengalihan PIC Client tanggal
                    <strong><?= h((string) $jj['tanggal']) ?></strong>.
                    Income bulan <strong>sebelum <?= h((string) $jj['bulan_mulai']) ?></strong>
                    tetap tercatat atas nama <strong><?= h((string) $jj['pic_lama']) ?></strong> &mdash;
                    itu sudah masuk laporan bulan yang bersangkutan dan tidak diubah.
                    Sejak <strong><?= h((string) $jj['bulan_mulai']) ?></strong> income-nya
                    menjadi milik <strong><?= h((string) $jj['pic_baru']) ?></strong>.
                    <?= ($jj['alasan'] ?? '') !== '' ? '<br>' . h((string) $jj['alasan']) : '' ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php /* Peringatan ini berdiri PALING ATAS, sebelum nilai kontraknya
                 terbaca. Urutannya disengaja: angka besar yang dibaca lebih
                 dulu akan tetap diingat sebagai "income saya", berapa pun
                 penjelasan yang menyusul di bawahnya. */ ?>
        <?php if ($sebabNol): $nd = $sebabNol['nada'] === 'merah'
                ? ['#fef2f2', '#fecaca', '#991b1b'] : ['#fffbeb', '#fde68a', '#92400e']; ?>
        <div class="panel" style="background:<?= $nd[0] ?>;border-color:<?= $nd[1] ?>;color:<?= $nd[2] ?>;margin-bottom:12px">
            <div style="display:flex;gap:12px;align-items:flex-start">
                <span style="font-size:20px;line-height:1.3;flex-shrink:0">&#9888;&#65039;</span>
                <div>
                    <div style="font-weight:800;font-size:15px;margin-bottom:5px">Income transaksi ini belum masuk laporan mana pun &mdash; <?= h($sebabNol['judul']) ?></div>
                    <div style="font-size:13px;line-height:1.75"><?= $sebabNol['isi'] ?></div>
                    <?php if ($sebabNol['aksi']): ?>
                    <div style="margin-top:11px"><a class="btn" href="<?= h($sebabNol['aksi'][1]) ?>"><?= h($sebabNol['aksi'][0]) ?></a></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($sudahMasuk): ?>
        <div class="panel" style="background:#f0fdf4;border-color:#bbf7d0;color:#166534;margin-bottom:12px">
            <div style="display:flex;gap:12px;align-items:flex-start">
                <span style="font-size:20px;line-height:1.3;flex-shrink:0">&#10003;</span>
                <div style="font-size:13px;line-height:1.75">
                    <div style="font-weight:800;font-size:15px;margin-bottom:5px">Income transaksi ini sudah masuk laporan</div>
                    <?php if ($sudahMasuk['punya_ini']): ?>
                        Bulan ini (<strong><?= h(pembayaran_nama_bulan($sudahMasuk['bulan_ini'])) ?></strong>) terhitung
                        <strong><?= money($sudahMasuk['porsi_ini']) ?></strong><?php
                        if ($sudahMasuk['atas_nama']): ?> atas nama <strong><?= h(implode(', ', $sudahMasuk['atas_nama'])) ?></strong><?php endif; ?>.
                    <?php else: ?>
                        Bulan ini (<strong><?= h(pembayaran_nama_bulan($sudahMasuk['bulan_ini'])) ?></strong>) tidak ada porsinya &mdash;
                        masa sewanya memang tidak menyentuh bulan ini.
                    <?php endif; ?>
                    <div style="margin-top:4px">
                        Seluruhnya <strong><?= money($sudahMasuk['jumlah']) ?></strong> tersebar di
                        <strong><?= (int) $sudahMasuk['n_bulan'] ?> bulan</strong>
                        (<?= h(pembayaran_nama_bulan($sudahMasuk['dari'])) ?> &ndash; <?= h(pembayaran_nama_bulan($sudahMasuk['sampai'])) ?>),
                        persis seperti rincian di bawah.
                    </div>
                    <?php if ($sudahMasuk['punya_ini']): ?>
                    <div style="margin-top:11px">
                        <a class="btn light" href="?r=pic_report&period=<?= h($sudahMasuk['bulan_ini']) ?>">Lihat di Laporan PIC <?= h(pembayaran_nama_bulan($sudahMasuk['bulan_ini'])) ?></a>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <div class="panel">
            <?php $moduleLabel = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang']; ?>
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
                <div>
                    <h2><?= h(klien_teks($trx['brand_name'], $trx['company_name'])) ?> <span class="badge"><?= h($moduleLabel[$trx['module']] ?? $trx['module']) ?></span><?php
                        if (($trx['billing_method'] ?? '') === 'spread' || !empty($trx['recurring_flag'])): ?> <span class="badge" style="background:var(--accent-light,#e8f4ff);color:var(--accent,#2563eb)">Recurring</span><?php
                        elseif (!empty($trx['is_recurring'])): ?> <span class="badge" title="Terdeteksi otomatis: client dan unit yang sama di bulan bersebelahan" style="background:#fef3c7;color:#92400e">Recurring otomatis</span><?php
                        endif; ?></h2>
                    <p><?= h($trx['master_code']) ?> | <?= h($trx['start_date'] . ' s/d ' . $trx['end_date']) ?> | <?= h($trx['pricing_type']) ?></p>
                    <p>CP: <strong><?= h($trx['cp_name'] ?? '-') ?></strong><?= $trx['cp_phone'] ? ' · <a href="tel:' . h($trx['cp_phone']) . '">' . h($trx['cp_phone']) . '</a>' : '' ?></p>
                    <p>Total hitung: <strong><?= money($trx['total_calculated']) ?></strong> | Final: <strong><?= money($trx['final_amount']) ?></strong><?= $trx['invoice_no'] ? ' | No. Invoice: <strong>' . h($trx['invoice_no']) . '</strong>' : '' ?></p>
                </div>
                <div style="display:flex;gap:8px">
                    <?php if (can('manage_transactions')): ?>
                    <a class="btn light" href="?r=transaction_edit&id=<?= h((string) $trx['id']) ?>"><?= $lockSkp ? '🔒 Edit (PIC/Invoice/Catatan)' : 'Edit Transaksi' ?></a>
                    <?php endif; ?>
                    <a class="btn light" href="?r=transaction_history&id=<?= h((string) $trx['id']) ?>">Riwayat</a>
                    <?php if (($trx['module'] ?? '') === 'cl' && can('manage_skp')): ?>
                    <a class="btn" href="?r=skp_form&transaction_id=<?= h((string) $trx['id']) ?>" style="background:#0369a1">Buat / Lihat SKP</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php /* Jadwal harga bertahap: satu kontrak, harga berubah mulai bulan
                 tertentu. Perubahan hanya menyentuh bulan yang BELUM lewat —
                 bulan yang sudah ditutup tidak boleh bergeser. */ ?>
        <?php if ($tahap || $bisaUbahHarga): ?>
        <div class="panel" style="margin-top:14px">
            <h2>Jadwal Harga</h2>
            <?php if ($bedaDariSurat): ?>
            <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;margin-bottom:10px;font-size:12.5px;color:#92400e">
                <strong>Nilai transaksi berbeda dari dokumen yang sudah ditandatangani</strong> (<?= h((string) ($lockSkp['skp_no'] ?? '')) ?>).
                Surat yang dipegang client masih memuat harga lama &mdash; untuk dasar penagihan, terbitkan dokumen penyesuaian harga.
            </div>
            <?php endif; ?>
            <?php if ($tahap): ?>
            <div class="table-wrap">
                <table style="max-width:640px">
                    <thead><tr><th>Berlaku Mulai</th><th>Harga / Bulan</th><th>Keterangan</th></tr></thead>
                    <tbody>
                    <?php foreach ($tahap as $t): ?>
                    <tr>
                        <td><?= h(date('d/m/Y', strtotime($t['from']))) ?></td>
                        <td style="text-align:right;font-weight:700"><?= money($t['amount']) ?></td>
                        <td><?= h($t['label'] ?: '—') ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <p class="muted" style="margin-top:0">Kontrak ini memakai satu harga untuk seluruh periode.</p>
            <?php endif; ?>

            <?php if ($bisaUbahHarga): ?>
            <form method="post" action="?r=price_step_save" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-top:12px;background:#f8fafc;border:1px solid var(--border,#e2e8f0);border-radius:10px;padding:12px 14px"
                  onsubmit="return confirm('Terapkan harga baru mulai bulan yang dipilih?\n\nBulan yang sudah lewat tidak akan berubah.')">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="id" value="<?= (int) $trx['id'] ?>">
                <div>
                    <label style="font-size:12px;font-weight:700;display:block;margin-bottom:3px">Berlaku Mulai</label>
                    <input type="date" name="effective_from" required value="<?= h(date('Y-m-01', strtotime('+1 month'))) ?>" style="width:auto">
                </div>
                <div>
                    <label style="font-size:12px;font-weight:700;display:block;margin-bottom:3px">Harga / Bulan</label>
                    <div style="display:flex;align-items:stretch">
                        <span style="display:flex;align-items:center;padding:0 9px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:12.5px;font-weight:700;color:#475569">Rp</span>
                        <input type="text" inputmode="numeric" name="monthly_amount" required placeholder="0"
                               style="border-top-left-radius:0;border-bottom-left-radius:0;width:150px;text-align:right">
                    </div>
                </div>
                <div style="flex:1;min-width:180px">
                    <label style="font-size:12px;font-weight:700;display:block;margin-bottom:3px">Keterangan</label>
                    <input name="label" placeholder="mis. penyesuaian harga 2027" style="width:100%">
                </div>
                <?php if ($lockSkp): ?>
                <div style="flex:1 1 100%;min-width:240px">
                    <label style="font-size:12px;font-weight:700;display:block;margin-bottom:3px;color:#92400e">Alasan perubahan <span style="font-weight:400">(wajib &mdash; nilai kontrak akan berbeda dari <?= h($lockSkp['doc_type'] === 'sks' ? 'SKS' : 'SKP') ?> No. <?= h($lockSkp['skp_no']) ?>)</span></label>
                    <input name="alasan" required placeholder="mis. kesepakatan kenaikan harga per telepon 1 Okt 2026 dengan PIC client" style="width:100%">
                </div>
                <?php endif; ?>
                <button type="submit" class="btn" style="background:#0369a1">Terapkan</button>
            </form>
            <p class="help" style="margin-top:7px">Bulan sebelum tanggal berlaku tidak disentuh. Nilai kontrak ikut
               disesuaikan menjadi jumlah seluruh bulannya. Surat yang sudah ditandatangani tidak berubah &mdash;
               untuk itu terbitkan dokumen baru.</p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php /* ── Pembagian Income per PIC ──────────────────────────────
                 Form SKP terkunci setelah disubmit, jadi di sinilah pembagian
                 bisa dilihat & dikoreksi manajer. Aturannya sama: jumlahnya
                 WAJIB pas dengan nilai kontrak. */ ?>
        <div class="panel" style="margin-top:14px">
            <h2>Pembagian Income per PIC</h2>
            <?php if (!$bagiTrx): ?>
                <?php /* Dulu kalimat ini selalu menyebut PIC TRANSAKSI, bahkan
                         ketika tidak ada satu pun baris alokasi — jadi layar
                         menyatakan nilainya "tercatat atas nama X" padahal tidak
                         tercatat di mana pun. Yang disebut sekarang adalah nama
                         yang benar-benar menempel di baris alokasinya. */ ?>
                <?php if (!$allocRows): ?>
                <p class="muted" style="margin-top:0">Belum ada alokasi bulanan &mdash; nilai transaksi ini
                   <strong>belum tercatat atas nama siapa pun</strong>. Lihat keterangan di bagian atas halaman.</p>
                <?php else: ?>
                <p class="muted" style="margin-top:0">Belum dibagi &mdash; seluruh nilai tercatat atas nama
                   <strong><?= h($picBaris[0] ?? ($trx['pic_name'] ?: 'PIC transaksi')) ?></strong>.</p>
                <?php endif; ?>
            <?php else: ?>
            <div class="table-wrap">
                <table style="max-width:560px">
                    <thead><tr><th>PIC</th><th style="text-align:right">Nominal</th></tr></thead>
                    <tbody>
                    <?php foreach ($bagiTrx as $b): ?>
                    <tr><td><?= h($b['pic_name']) ?></td><td style="text-align:right;font-weight:700"><?= money($b['amount']) ?></td></tr>
                    <?php endforeach; ?>
                    <tr style="background:#f8fafc;font-weight:700">
                        <td style="text-align:right">Jumlah</td>
                        <td style="text-align:right"><?= money(array_sum(array_map(fn($x) => (float) $x['amount'], $bagiTrx))) ?></td>
                    </tr>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <?php if ($bisaUbahBagi): ?>
            <form method="post" action="?r=pic_split_save" id="bagi-trx-form" style="margin-top:12px;background:#f8fafc;border:1px solid var(--border,#e2e8f0);border-radius:10px;padding:12px 14px">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="id" value="<?= (int) $trx['id'] ?>">
                <div id="bagi-box" data-acuan="<?= (int) $acuanBagiTrx ?>">
                    <table class="data" id="bagi-tabel" style="width:100%;max-width:620px">
                        <thead><tr><th style="width:54%">PIC Penerima</th><th style="width:36%">Nominal</th><th style="width:10%"></th></tr></thead>
                        <tbody>
                        <?php foreach (($bagiTrx ?: [['pic_name' => '', 'amount' => '']]) as $b): ?>
                        <tr>
                            <td>
                                <select name="bagi_pic[]">
                                    <option value="">&mdash; pilih PIC &mdash;</option>
                                    <?php foreach ($picPilihan as $pRow): ?>
                                    <option value="<?= h($pRow['name']) ?>" data-lapor="<?= $pRow['di_laporan'] ? '1' : '' ?>" <?= ($b['pic_name'] ?? '') === $pRow['name'] ? 'selected' : '' ?>><?= h($pRow['name']) ?><?= $pRow['di_laporan'] ? '' : ' — tidak tampil di Laporan PIC' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <div style="display:flex;align-items:stretch">
                                    <span style="display:flex;align-items:center;padding:0 9px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:12.5px;font-weight:700;color:#475569">Rp</span>
                                    <input type="text" inputmode="numeric" class="bagi-nilai" value="<?= (float) ($b['amount'] ?? 0) > 0 ? number_format((float) $b['amount'], 0, ',', '.') : '' ?>"
                                           style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right">
                                    <input type="hidden" name="bagi_nominal[]" value="<?= (int) ($b['amount'] ?? 0) ?>">
                                </div>
                            </td>
                            <td style="text-align:center"><button type="button" class="btn warn bagi-hapus" style="padding:4px 9px;font-size:12px">&times;</button></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p style="margin:8px 0 0"><button type="button" class="btn light" id="bagi-tambah" style="font-size:12.5px">+ Tambah PIC</button></p>
                    <div id="bagi-ringkas" style="margin-top:9px;font-size:13px"></div>
                </div>
                <p style="margin:10px 0 0;display:flex;gap:9px;flex-wrap:wrap;align-items:center">
                    <button type="submit" class="btn" style="background:#0369a1">Simpan Pembagian</button>
                    <span class="muted" style="font-size:12px">Nominal per bulan tidak dihitung ulang &mdash; hanya dipecah menurut porsi ini. Kosongkan semua baris untuk mengembalikan seluruh income ke PIC transaksi.</span>
                </p>
            </form>
            <script>
            (function () {
                var box = document.getElementById('bagi-box');
                if (!box) return;
                var ACUAN = parseInt(box.dataset.acuan, 10) || 0;
                var tabel = document.getElementById('bagi-tabel');
                var ringkas = document.getElementById('bagi-ringkas');
                function rp(x) { return 'Rp ' + Math.round(x || 0).toLocaleString('id-ID'); }
                function hitung() {
                    var total = 0, terisi = 0, pakai = [], luar = [];
                    tabel.querySelectorAll('tbody tr').forEach(function (tr) {
                        var pic = tr.querySelector('select'), nilai = tr.querySelector('.bagi-nilai'),
                            hid = tr.querySelector('input[type=hidden]');
                        var n = parseInt((nilai.value || '').replace(/\D/g, ''), 10) || 0;
                        if (hid) hid.value = n;
                        if (pic && pic.value && n > 0) {
                            total += n; terisi++; pakai.push(pic.value);
                            var op = pic.options[pic.selectedIndex];
                            if (op && !op.dataset.lapor) luar.push(pic.value);
                        }
                    });
                    var selisih = ACUAN - total, ganda = pakai.length !== new Set(pakai).size, pesan;
                    if (terisi === 0) pesan = '<span class="muted">Kosong &mdash; seluruh income kembali ke PIC transaksi.</span>';
                    else if (ganda) pesan = '<span style="color:#b91c1c;font-weight:700">Ada PIC yang dipilih dua kali.</span>';
                    else if (selisih === 0) pesan = '<span style="color:#15803d;font-weight:700">&#10003; Pas: ' + rp(total) + ' dari ' + rp(ACUAN) + '</span>';
                    else if (selisih > 0) pesan = '<span style="color:#b45309;font-weight:700">Kurang ' + rp(selisih) + '</span> <span class="muted">&mdash; terbagi ' + rp(total) + ' dari ' + rp(ACUAN) + '</span>';
                    else pesan = '<span style="color:#b91c1c;font-weight:700">Lebih ' + rp(-selisih) + '</span> <span class="muted">&mdash; terbagi ' + rp(total) + ' dari ' + rp(ACUAN) + '</span>';
                    if (luar.length) pesan += '<div style="margin-top:5px;color:#92400e">Catatan: <strong>' + luar.join(', ') + '</strong> tidak muncul di Laporan PIC (pengaturan master PIC).</div>';
                    ringkas.innerHTML = pesan;
                    box.dataset.sah = (terisi === 0 || (selisih === 0 && !ganda)) ? '1' : '';
                    return box.dataset.sah === '1';
                }
                tabel.addEventListener('input', function (e) {
                    if (e.target.classList.contains('bagi-nilai')) {
                        var raw = e.target.value.replace(/\D/g, '');
                        e.target.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                    }
                    hitung();
                });
                tabel.addEventListener('change', hitung);
                tabel.addEventListener('click', function (e) {
                    if (!e.target.classList.contains('bagi-hapus')) return;
                    var rows = tabel.querySelectorAll('tbody tr');
                    if (rows.length > 1) e.target.closest('tr').remove();
                    else {
                        e.target.closest('tr').querySelector('select').value = '';
                        e.target.closest('tr').querySelector('.bagi-nilai').value = '';
                    }
                    hitung();
                });
                document.getElementById('bagi-tambah').addEventListener('click', function () {
                    var tr = tabel.querySelector('tbody tr').cloneNode(true);
                    tr.querySelector('select').value = '';
                    tr.querySelector('.bagi-nilai').value = '';
                    tr.querySelector('input[type=hidden]').value = '0';
                    tabel.querySelector('tbody').appendChild(tr);
                    hitung();
                });
                document.getElementById('bagi-trx-form').addEventListener('submit', function (e) {
                    if (!hitung()) { e.preventDefault(); alert('Pembagian income belum pas dengan nilai kontrak ' + rp(ACUAN) + '.'); }
                });
                hitung();
            })();
            </script>
            <?php endif; ?>
        </div>

        <div class="panel" style="margin-top:14px">
            <h2>Breakdown Bulanan</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr>
                        <th>Bulan</th><th>Periode Alokasi</th><?php if ($adaBagi): ?><th>PIC</th><?php endif; ?><th>Hari</th><th>Capacity-days</th><th>Aktual</th><th>Income</th>
                        <?php if ($bisaUbahBulan): ?><th></th><?php endif; ?>
                    </tr></thead>
                    <tbody>
                    <?php
                    $isSpreadEditable = $bisaUbahBulan;
                    $csrfToken = csrf_token();
                    $kolom = $adaBagi ? 8 : 7;
                    // Bulan berjalan jadi garis batas: bulan ini dan sebelumnya
                    // sudah ikut terhitung di Dashboard & Laporan PIC, bulan
                    // sesudahnya baru masuk saat bulannya tiba. Tanpa ini,
                    // kontrak 12 bulan terbaca seolah seluruh Rp 201 juta sudah
                    // jadi achievement bulan ini.
                    $blnBerjalan = date('Y-m');
                    /*
                     * Satu bulan = satu baris per PIC.
                     *
                     * Kontrak yang diakui per siklus memecah tiap bulan jadi dua
                     * potongan — mis. 1–14 Agustus milik siklus Juli dan 15–31
                     * Agustus milik siklus Agustus. Dicetak apa adanya, layar
                     * memuat "Agustus 2026" DUA KALI, sering dengan nominal
                     * sama-sama Rp 0, dan terbaca sebagai data kembar. Di
                     * database memang begitu bentuknya (tiap potongan punya
                     * rentang tanggalnya sendiri), tetapi yang dibaca orang
                     * adalah bulannya.
                     *
                     * Potongannya disambung di sini: nominal dijumlah, hari
                     * dijumlah, rentang tanggalnya digabung. TIDAK ada baris
                     * alokasi yang diubah — penggabungan ini hanya untuk
                     * tampilan, sehingga income tetap sama persis.
                     */
                    $perBulan = [];
                    foreach ($allocRows as $r) {
                        $k = $r['period_key'] . '|' . (string) ($r['pic_name'] ?? '');
                        if (!isset($perBulan[$k])) {
                            $perBulan[$k] = $r;
                            $perBulan[$k]['amount']         = 0.0;
                            $perBulan[$k]['allocated_days'] = 0;
                            $perBulan[$k]['capacity_days']  = 0.0;
                            $perBulan[$k]['potongan']       = 0;
                        }
                        $perBulan[$k]['amount']         += (float) $r['amount'];
                        $perBulan[$k]['allocated_days'] += (int) $r['allocated_days'];
                        $perBulan[$k]['capacity_days']  += (float) $r['capacity_days'];
                        $perBulan[$k]['allocation_start'] = min($perBulan[$k]['allocation_start'], $r['allocation_start']);
                        $perBulan[$k]['allocation_end']   = max($perBulan[$k]['allocation_end'], $r['allocation_end']);
                        $perBulan[$k]['potongan']++;
                    }
                    $barisTampil = array_values($perBulan);
                    // Subtotal dicetak saat satu bulan punya lebih dari satu PIC.
                    $perSiklus = [];
                    foreach ($barisTampil as $b) $perSiklus[$b['period_key']][] = $b;
                    foreach ($barisTampil as $i => $row):
                        $barisSiklus = $perSiklus[$row['period_key']];
                        $awalSiklus  = $barisSiklus[0]['id'] === $row['id'];
                        $akhirSiklus = $barisSiklus[count($barisSiklus) - 1]['id'] === $row['id'];
                    ?>
                        <tr id="row-<?= (int)$row['id'] ?>">
                            <td><?= $awalSiklus ? h(period_label($row['period_key'])) : '' ?></td>
                            <td><?= $awalSiklus ? h($row['allocation_start'] . ' s/d ' . $row['allocation_end'])
                                    . ((int) ($row['potongan'] ?? 1) > 1
                                        ? ' <span class="muted" style="font-size:11px">(' . (int) $row['potongan'] . ' potongan siklus)</span>' : '') : '' ?></td>
                            <?php if ($adaBagi): ?><td><?= h($row['pic_name'] ?: '—') ?></td><?php endif; ?>
                            <td><?= h((string) $row['allocated_days']) ?></td>
                            <td><?= h((string) $row['capacity_days']) ?></td>
                            <td id="amt-<?= (int)$row['id'] ?>"><?= money($row['amount']) ?></td>
                            <td style="white-space:nowrap">
                                <?php if (!$awalSiklus): ?>
                                <?php elseif ((float) $row['amount'] <= 0): ?>
                                    <span class="badge" style="background:#f1f5f9;color:#64748b">tidak ada porsi</span>
                                <?php elseif ((string) $row['period_key'] < $blnBerjalan): ?>
                                    <span class="badge" style="background:#dcfce7;color:#166534" title="Sudah terhitung di Dashboard dan Laporan PIC bulan itu">&#10003; sudah masuk</span>
                                <?php elseif ((string) $row['period_key'] === $blnBerjalan): ?>
                                    <span class="badge" style="background:#dcfce7;color:#166534;font-weight:800" title="Bulan yang sedang berjalan — sudah terhitung">&#10003; sudah masuk &middot; bulan ini</span>
                                <?php else: ?>
                                    <span class="badge" style="background:#f1f5f9;color:#64748b" title="Masuk otomatis saat bulannya tiba — tidak perlu diinput lagi">belum &mdash; menyusul</span>
                                <?php endif; ?>
                            </td>
                            <?php if ($isSpreadEditable): ?>
                            <td style="white-space:nowrap">
                                <button type="button" class="btn light" style="font-size:11px;padding:2px 8px" onclick="toggleEditRow(<?= (int)$row['id'] ?>, <?= (int)$row['amount'] ?>)">Edit</button>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php if ($isSpreadEditable): ?>
                        <tr id="edit-<?= (int)$row['id'] ?>" style="display:none;background:#f0f9ff">
                            <td colspan="<?= $kolom ?>" style="padding:8px 12px">
                                <form method="post" action="?r=allocation_amount_override" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="alloc_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="transaction_id" value="<?= (int)$trx['id'] ?>">
                                    <label style="font-size:12px;font-weight:600;color:#0369a1"><?= h(period_label($row['period_key'])) ?><?= $adaBagi ? ' · porsi ' . h($row['pic_name'] ?: '—') : '' ?> — Special Price:</label>
                                    <input type="text" inputmode="numeric" id="edit-fmt-<?= (int)$row['id'] ?>"
                                        style="width:150px;font-size:13px"
                                        value="<?= number_format((int)$row['amount'], 0, ',', '.') ?>"
                                        oninput="syncAmt(this, 'edit-raw-<?= (int)$row['id'] ?>')">
                                    <input type="hidden" name="new_amount" id="edit-raw-<?= (int)$row['id'] ?>" value="<?= (int)$row['amount'] ?>">
                                    <button type="submit" style="font-size:12px">Simpan</button>
                                    <button type="button" class="btn secondary" style="font-size:12px" onclick="toggleEditRow(<?= (int)$row['id'] ?>)">Batal</button>
                                    <?php if (isset($ovrTersimpan[$row['period_key']])): ?>
                                    <button type="submit" name="reset" value="1" class="btn warn" style="font-size:12px"
                                            onclick="return confirm('Kembalikan <?= h(period_label($row['period_key'])) ?> ke pembagian otomatis?')">Reset</button>
                                    <?php endif; ?>
                                    <span style="font-size:11px;color:#6b7280"><?= $nilaiTerkunci > 0
                                        ? 'Nilai kontrak tetap ' . money($nilaiTerkunci) . ' &mdash; bulan lain menyesuaikan.'
                                        : 'Total transaksi akan dihitung ulang dari jumlah semua bulan.' ?></span>
                                </form>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($adaBagi && $akhirSiklus && count($barisSiklus) > 1): ?>
                        <tr style="background:#f8fafc;font-weight:700">
                            <td colspan="<?= $adaBagi ? 3 : 2 ?>" style="text-align:right;font-size:12px;color:#475569">Jumlah <?= h(period_label($row['period_key'])) ?></td>
                            <td colspan="2"></td>
                            <td><?= money(array_sum(array_map(fn($x) => (float) $x['amount'], $barisSiklus))) ?></td>
                            <td></td>
                            <?php if ($isSpreadEditable): ?><td></td><?php endif; ?>
                        </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($allocRows): ?>
            <p class="help" style="margin-top:7px">
                Kolom <strong>Income</strong>: bulan yang sudah lewat dan bulan yang sedang berjalan
                <strong>sudah terhitung</strong> di Dashboard, Laporan PIC, dan papan Achievement bulan itu
                masing-masing. Bulan sesudahnya masuk <strong>otomatis saat bulannya tiba</strong> &mdash; tidak
                perlu diinput ulang.
            </p>
            <?php endif; ?>
            <?php if ($adaBagi): ?>
            <p class="help" style="margin-top:7px">Income kontrak ini dibagi ke <strong><?= count(array_unique(array_filter(array_column($allocRows, 'pic_name')))) ?> PIC</strong>, jadi tiap bulan punya satu baris per PIC. <strong>Special Price</strong> mengubah porsi satu PIC saja &mdash; nominal pembagiannya ikut disesuaikan otomatis.</p>
            <?php endif; ?>
        </div>
        <?php if ($bisaUbahBulan): ?>
        <script>
        function toggleEditRow(id, currentAmt) {
            var editRow = document.getElementById('edit-' + id);
            var isHidden = editRow.style.display === 'none';
            // tutup semua edit row lain
            document.querySelectorAll('tr[id^="edit-"]').forEach(function(r) { r.style.display = 'none'; });
            if (isHidden) {
                editRow.style.display = '';
                if (currentAmt !== undefined) {
                    var fmt = document.getElementById('edit-fmt-' + id);
                    var raw = document.getElementById('edit-raw-' + id);
                    fmt.value = currentAmt.toLocaleString('id-ID');
                    raw.value = currentAmt;
                }
            }
        }
        function syncAmt(input, rawId) {
            var raw = input.value.replace(/\D/g, '');
            input.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
            document.getElementById(rawId).value = raw;
        }
        </script>
        <?php endif; ?>
        <?php
    });
}

function allocation_amount_override(PDO $pdo): void
{
    if (!can('manage_transactions')) {
        http_response_code(403); exit('Akses ditolak.');
    }
    verify_csrf();

    $allocId = (int) post('alloc_id');
    $trxId   = (int) post('transaction_id');
    $newAmt  = (float) post('new_amount');
    $reset   = post('reset') === '1';
    $pid     = current_property_id();

    require_once dirname(__DIR__) . '/AllocationService.php';

    // Syarat "harus spread" dicabut. Kontrak yang diakui sekaligus pun bisa
    // menyentuh lebih dari satu bulan, dan bulan-bulan itu dulu tampil di layar
    // tanpa satu pun cara mengubahnya.
    // Kolom baris alokasi diberi nama sendiri. Tanpa itu ta.period_key tertimpa
    // t.period_key oleh t.* — PDO menyimpan yang terakhir — sehingga bulan yang
    // disunting selalu terbaca sebagai bulan pengakuan transaksi, bukan bulan
    // baris yang ditekan.
    $q = $pdo->prepare(
        'SELECT ta.id AS alok_id, ta.period_key AS alok_period, ta.amount AS alok_amount,
                ta.pic_name AS alok_pic, t.*
           FROM transaction_allocations ta
           JOIN transactions t ON t.id = ta.transaction_id
          WHERE ta.id = ? AND ta.transaction_id = ? AND ta.property_id = ? AND t.deleted_at IS NULL'
    );
    $q->execute([$allocId, $trxId, $pid]);
    $row = $q->fetch();
    if (!$row) {
        flash('Alokasi tidak ditemukan.');
        redirect_to('allocation_detail', ['id' => $trxId]);
    }
    trx_jaga_cakupan_sales($pdo, $row);
    $periode  = (string) $row['alok_period'];
    // Nilai LAMA diambil dari SELURUH potongan bulan itu milik PIC yang sama,
    // bukan dari satu baris saja.
    //
    // Layar menggabungkan potongan siklus menjadi satu baris per bulan (1–14
    // Agustus + 15–31 Agustus tampil sebagai satu "Agustus"), sehingga angka
    // yang dikirim dari kotak Special Price adalah nilai SEBULAN. Kalau yang
    // dikurangkan hanya potongan pertama, bulan itu akan bertambah sendiri
    // sebesar potongan kedua setiap kali disimpan.
    $lamaQ = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM transaction_allocations
                             WHERE transaction_id = ? AND property_id = ? AND period_key = ?
                               AND COALESCE(pic_name,'') = ?");
    $lamaQ->execute([$trxId, $pid, $periode, (string) ($row['alok_pic'] ?? '')]);
    $nilaiLama = (float) $lamaQ->fetchColumn();

    // Dokumen bertanda tangan TIDAK lagi menghalangi: yang dikunci nilai
    // kontraknya, bukan cara nilainya dibukukan ke bulan. Penjaganya di bawah —
    // jumlah seluruh bulan harus tetap sama persis.
    $lockSkp    = _trx_locking_skp($pdo, $trxId, $pid);
    $nilaiKunci = round((float) ($row['final_amount'] ?: $row['total_calculated']));

    // Nilai BARU untuk seluruh bulan itu (bukan untuk satu baris saja): baris
    // lain di bulan yang sama — porsi PIC lain — tetap seperti adanya.
    $bulanQ = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM transaction_allocations
                              WHERE transaction_id = ? AND property_id = ? AND period_key = ?');
    $bulanQ->execute([$trxId, $pid, $periode]);
    $bulanLama  = (float) $bulanQ->fetchColumn();
    $bulanBaru  = $bulanLama - $nilaiLama + $newAmt;

    // Baris transaksi untuk perhitungan ulang. recognition_period dipasang
    // dengan aturan yang sama seperti di formulir — tanpa itu kontrak yang
    // diakui sekaligus akan terbagi per hari kalender saat dibangun ulang.
    $trx = $row;
    if (($trx['billing_method'] ?? '') !== 'spread'
        && substr((string) $trx['start_date'], 0, 7) !== substr((string) $trx['end_date'], 0, 7)) {
        $trx['recognition_period'] = (string) $trx['period_key'];
    }

    $pdo->beginTransaction();
    try {
        if ($reset) {
            $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ? AND period_key = ?')
                ->execute([$trxId, $periode]);
        } else {
            AllocationService::simpanMonthOverrides($pdo, $pid, $trxId, [$periode => $bulanBaru], clara_pelaku());
        }

        // Kontrak tanpa dokumen tanda tangan: nilai kontrak MENGIKUTI jumlah
        // bulan, seperti yang tertulis di layar. Dipasang lebih dulu supaya
        // pembagian ulang berangkat dari angka yang benar.
        if (!$lockSkp) {
            $totalQ = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM transaction_allocations
                                      WHERE transaction_id = ? AND property_id = ?');
            $totalQ->execute([$trxId, $pid]);
            $finalBaru = $reset ? $nilaiKunci : ((float) $totalQ->fetchColumn() - $nilaiLama + $newAmt);
            $pdo->prepare('UPDATE transactions SET final_amount = ?, override_amount = ?, updated_by = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$finalBaru, $finalBaru, clara_pelaku(), $trxId]);
            $trx['final_amount'] = $finalBaru;
        }

        AllocationService::saveAllocations($pdo, $trxId, $trx);

        // Penjaga: dibaca dari baris yang BENAR-BENAR tertulis, bukan dari niat.
        $cek = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM transaction_allocations
                               WHERE transaction_id = ? AND property_id = ?');
        $cek->execute([$trxId, $pid]);
        $jumlahBulan = (float) $cek->fetchColumn();

        if ($lockSkp && abs($jumlahBulan - $nilaiKunci) > 0.5) {
            $pdo->rollBack();
            flash('Tidak disimpan: jumlah seluruh bulan jadi Rp ' . number_format($jumlahBulan, 0, ',', '.')
                . ', sedangkan nilai kontrak yang terkunci ' . ($lockSkp['doc_type'] === 'sks' ? 'SKS' : 'SKP')
                . ' No. ' . $lockSkp['skp_no'] . ' adalah Rp ' . number_format($nilaiKunci, 0, ',', '.')
                . '. Sisakan setidaknya satu bulan yang tidak ditentukan sendiri, atau pastikan jumlahnya pas.');
            redirect_to('allocation_detail', ['id' => $trxId]);
        }

        // Pembagian income ke beberapa PIC disamakan dengan alokasi yang baru.
        // Tanpa ini jumlah pembagian tak lagi sama dengan nilai kontrak, dan
        // pembagiannya akan diabaikan (lalu hilang) pada perhitungan berikutnya.
        AllocationService::selaraskanPembagian($pdo, $trxId, $pid);

        audit($pdo, $reset ? 'allocation_override_reset' : 'allocation_override',
              'transaction_allocations', (string) $allocId, [
            'transaction_id' => $trxId, 'period_key' => $periode,
            'new_amount' => $reset ? null : $bulanBaru, 'jumlah_bulan' => $jumlahBulan,
            'terkunci' => $lockSkp['skp_no'] ?? null,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Gagal simpan: ' . $e->getMessage());
        redirect_to('allocation_detail', ['id' => $trxId]);
    }

    flash($reset
        ? (period_label($periode) . ' dikembalikan ke pembagian otomatis.')
        : (period_label($periode) . ' disetel ke Rp ' . number_format($bulanBaru, 0, ',', '.')
           . ($lockSkp ? ' — nilai kontrak tetap Rp ' . number_format($nilaiKunci, 0, ',', '.') . '.'
                       : ' — nilai kontrak kini Rp ' . number_format($jumlahBulan, 0, ',', '.') . '.')));
    redirect_to('allocation_detail', ['id' => $trxId]);
}

function transaction_history_page(PDO $pdo): void
{
    $id = (int) getv('id');
    $stmt = $pdo->prepare(
        'SELECT t.*, c.company_name, c.brand_name FROM transactions t
         LEFT JOIN master_clients c ON c.id = t.client_id WHERE t.id = ? AND t.property_id = ?'
    );
    $stmt->execute([$id, current_property_id()]);
    $trx = $stmt->fetch();
    if (!$trx) { flash('Transaksi tidak ditemukan.'); redirect_to('dashboard'); }
    trx_jaga_cakupan_sales($pdo, $trx);

    $logs = $pdo->prepare(
        "SELECT * FROM audit_logs WHERE table_name = 'transactions' AND record_id = ? ORDER BY id ASC"
    );
    $logs->execute([(string) $id]);
    $logs = $logs->fetchAll();

    $moduleLabel = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];
    $fieldLabel  = [
        'master_code' => 'Kode Unit', 'start_date' => 'Tgl Mulai', 'end_date' => 'Tgl Selesai',
        'pricing_type' => 'Tipe Harga', 'unit_rate' => 'Rate', 'quantity' => 'Qty',
        'slots' => 'Slots', 'area_sqm' => 'Area (m²)', 'final_amount' => 'Final Amount',
        'total_calculated' => 'Total Hitung', 'override_amount' => 'Override',
        'pic_name' => 'PIC', 'invoice_no' => 'No. Invoice', 'remarks' => 'Catatan',
        'content_note' => 'Ket. Konten', 'period_key' => 'Periode', 'contract_months' => 'Durasi (bln)',
        'client_id' => 'Client ID', 'contact_id' => 'Contact ID',
    ];
    $skip = ['id', 'deleted_at', 'created_at', 'updated_at', 'updated_by', 'recognition_period', 'billing_method', 'module'];

    layout('Riwayat Transaksi #' . $id, function () use ($trx, $logs, $moduleLabel, $fieldLabel, $skip, $id) {
        ?>
        <div class="panel" style="margin-bottom:14px">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px">
                <div>
                    <h2><?= h(klien_teks($trx['brand_name'], $trx['company_name'])) ?> <span class="badge"><?= h($moduleLabel[$trx['module']] ?? $trx['module']) ?></span></h2>
                    <p class="muted"><?= h($trx['master_code']) ?> · <?= h($trx['start_date'] . ' s/d ' . $trx['end_date']) ?></p>
                </div>
                <a class="btn light" href="?r=allocation_detail&id=<?= $id ?>">← Kembali ke Detail</a>
            </div>
        </div>

        <?php if (empty($logs)): ?>
        <div class="panel"><p class="muted">Belum ada riwayat perubahan.</p></div>
        <?php else: ?>
        <div style="position:relative">
            <?php foreach ($logs as $i => $log):
                $after  = $log['after_json']  ? json_decode($log['after_json'],  true) : [];
                $before = $log['before_json'] ? json_decode($log['before_json'], true) : [];
                $actionCfg = match($log['action']) {
                    'create'      => ['Dibuat',    '#0D9488'],
                    'update'      => ['Diperbarui','#0891B2'],
                    'soft_delete' => ['Dihapus',   '#EF4444'],
                    default       => [h($log['action']), '#6B7280'],
                };
                // Compute changed fields for updates
                $diffs = [];
                if ($log['action'] === 'update' && $after) {
                    foreach ($after as $k => $v) {
                        if (in_array($k, $skip)) continue;
                        $old = $before[$k] ?? null;
                        if ((string)$old !== (string)$v) {
                            $diffs[$k] = ['before' => $old, 'after' => $v];
                        }
                    }
                }
            ?>
            <div style="display:flex;gap:16px;margin-bottom:16px">
                <div style="display:flex;flex-direction:column;align-items:center;min-width:40px">
                    <div style="width:12px;height:12px;border-radius:50%;background:<?= $actionCfg[1] ?>;margin-top:4px;flex-shrink:0"></div>
                    <?php if ($i < count($logs) - 1): ?>
                    <div style="width:2px;flex:1;background:#E5E7EB;margin-top:4px"></div>
                    <?php endif; ?>
                </div>
                <div class="panel" style="flex:1;margin:0;padding:14px 16px">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:4px;margin-bottom:8px">
                        <span style="font-weight:700;color:<?= $actionCfg[1] ?>"><?= $actionCfg[0] ?></span>
                        <span class="muted" style="font-size:12px"><?= h($log['created_at']) ?></span>
                    </div>
                    <p style="margin-bottom:<?= ($diffs || ($log['action'] === 'create' && $after)) ? '10px' : '0' ?>">
                        <strong><?= h($log['user_name'] ?? '-') ?></strong>
                        <span class="muted"> (<?= h($log['actor'] ?? '-') ?>)</span>
                        <?php if ($log['ip_address']): ?>
                        <span class="muted"> · IP <?= h($log['ip_address']) ?></span>
                        <?php endif; ?>
                    </p>

                    <?php if ($log['action'] === 'create' && $after): ?>
                    <div class="table-wrap" style="margin:0">
                        <table style="font-size:12px">
                            <thead><tr><th>Field</th><th>Nilai</th></tr></thead>
                            <tbody>
                            <?php foreach ($after as $k => $v):
                                if (in_array($k, $skip) || ($v === null || $v === '')) continue; ?>
                            <tr>
                                <td style="color:var(--muted)"><?= h($fieldLabel[$k] ?? $k) ?></td>
                                <td><?= h((string) $v) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php elseif ($log['action'] === 'update'): ?>
                    <?php if ($diffs): ?>
                    <div class="table-wrap" style="margin:0">
                        <table style="font-size:12px">
                            <thead><tr><th>Field</th><th>Sebelum</th><th>Sesudah</th></tr></thead>
                            <tbody>
                            <?php foreach ($diffs as $k => $d): ?>
                            <tr>
                                <td style="color:var(--muted)"><?= h($fieldLabel[$k] ?? $k) ?></td>
                                <td style="color:#EF4444"><?= h((string) ($d['before'] ?? '-')) ?></td>
                                <td style="color:#0D9488;font-weight:600"><?= h((string) ($d['after'] ?? '-')) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                    <p class="muted" style="font-size:12px;margin:0">Tidak ada perubahan data yang terdeteksi (data sebelum belum direkam).</p>
                    <?php endif; ?>

                    <?php elseif ($log['action'] === 'soft_delete'): ?>
                    <p class="muted" style="font-size:12px;margin:0">Transaksi dipindahkan ke Transaksi Dihapus.</p>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php
    });
}

function transaction_overlaps_page(PDO $pdo): void
{
    $pid          = current_property_id();
    $moduleFilter = getv('module', '');
    $periodFilter = periode_bulan('period', '');  // YYYY-MM
    $picFilter    = trim((string) getv('pic', ''));
    $moduleLabel  = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];

    $params = [$pid];
    $extraWhere = '';
    if ($moduleFilter) {
        $extraWhere .= ' AND t1.module = ?';
        $params[] = $moduleFilter;
    }
    // Satu PIC biasanya hanya mencari barisnya sendiri. Tanpa saringan ini
    // Oktober 2026 memberi 99 pasang — Main Atrium memang berisi banyak tenant
    // sekaligus — dan dua baris yang benar-benar dobel tenggelam di antaranya.
    if ($picFilter !== '') {
        $extraWhere .= ' AND (t1.pic_name = ? OR t2.pic_name = ?)';
        $params[] = $picFilter;
        $params[] = $picFilter;
    }
    if ($periodFilter) {
        // overlap window [GREATEST(start1,start2), LEAST(end1,end2)] harus menyentuh bulan yang dipilih
        $extraWhere .= ' AND GREATEST(t1.start_date, t2.start_date) <= LAST_DAY(?)
                         AND LEAST(t1.end_date, t2.end_date) >= ?';
        $params[] = $periodFilter . '-01';
        $params[] = $periodFilter . '-01';
    }

    // Saringan versi satu-tabel, dipakai kueri kelompok "kembar persis".
    $grupWhere = ''; $grupParams = [$pid];
    if ($moduleFilter)     { $grupWhere .= ' AND t.module = ?';   $grupParams[] = $moduleFilter; }
    if ($picFilter !== '') { $grupWhere .= ' AND t.pic_name = ?'; $grupParams[] = $picFilter; }
    if ($periodFilter) {
        $grupWhere .= ' AND t.start_date <= LAST_DAY(?) AND t.end_date >= ?';
        $grupParams[] = $periodFilter . '-01';
        $grupParams[] = $periodFilter . '-01';
    }

    $stmt = $pdo->prepare(
        "SELECT t1.id id1, t1.module, t1.master_code,
                t1.start_date start1, t1.end_date end1,
                c1.company_name client1, c1.brand_name brand1, COALESCE(t1.pic_name, '-') pic1,
                t2.id id2,
                t2.start_date start2, t2.end_date end2,
                c2.company_name client2, c2.brand_name brand2, COALESCE(t2.pic_name, '-') pic2,
                -- Lama tabrakannya: yang bertabrakan 3 bulan jelas bukan unit
                -- yang kebetulan dibagi slot, dan harus ditangani lebih dulu.
                DATEDIFF(LEAST(t1.end_date, t2.end_date), GREATEST(t1.start_date, t2.start_date)) + 1 hari_tabrak,
                GREATEST(t1.start_date, t2.start_date) tabrak_mulai,
                LEAST(t1.end_date, t2.end_date)        tabrak_akhir
         FROM transactions t1
         JOIN transactions t2 ON t2.master_code = t1.master_code
             AND t2.property_id = t1.property_id
             AND t2.id > t1.id
             AND t1.start_date <= t2.end_date
             AND t1.end_date   >= t2.start_date
         LEFT JOIN master_clients c1 ON c1.id = t1.client_id
         LEFT JOIN master_clients c2 ON c2.id = t2.client_id
         WHERE " . transaksi_sah_sql('t1') . "
           AND " . transaksi_sah_sql('t2') . "
           AND t1.property_id = ?
           $extraWhere
         ORDER BY hari_tabrak DESC, t1.master_code, t1.start_date
         LIMIT 500"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // ── Sewa yang tercatat lebih dari sekali ─────────────────────────────────
    // Unit sama, client sama, tanggal mulai DAN selesai sama, nilai sama. Unit
    // yang dibagi per slot tidak pernah berbentuk begitu: slot yang berbeda
    // dijual ke client yang berbeda. Jadi bentuk ini hampir selalu satu
    // kesepakatan yang terinput berulang — dan incomenya ikut terhitung ulang.
    //
    // Dikelompokkan, BUKAN dipasang-pasangkan. Satu sewa yang terinput tiga
    // kali menghasilkan tiga pasang (A-B, A-C, B-C): terbaca seperti tiga
    // masalah berbeda, dan kelebihannya ikut terhitung tiga kali padahal yang
    // berlebih hanya dua baris. Satu kelompok = satu kasus = satu kotak.
    $grupSql = "SELECT t.master_code, t.module, t.client_id, t.start_date, t.end_date,
                       ROUND(COALESCE(t.final_amount, t.total_calculated)) nilai,
                       COUNT(*) n, GROUP_CONCAT(t.id ORDER BY t.id) ids
                  FROM transactions t
                 WHERE " . transaksi_sah_sql('t') . "
                   AND t.property_id = ? AND t.client_id IS NOT NULL
                   $grupWhere
                 GROUP BY t.master_code, t.module, t.client_id, t.start_date, t.end_date, nilai
                HAVING n > 1
                 ORDER BY (COUNT(*) - 1) * ROUND(COALESCE(t.final_amount, t.total_calculated)) DESC
                 LIMIT 100";
    $grupSt = $pdo->prepare($grupSql);
    $grupSt->execute($grupParams);
    $grup = $grupSt->fetchAll();

    // Anggota tiap kelompok — PIC, dokumen, dan kapan diinput. Diambil sekali
    // untuk seluruh kelompok, bukan satu kueri per kelompok.
    $semuaId = [];
    foreach ($grup as $g) foreach (explode(',', (string) $g['ids']) as $x) $semuaId[] = (int) $x;
    $anggota = [];
    if ($semuaId) {
        $tanda = implode(',', array_fill(0, count($semuaId), '?'));
        $aSt = $pdo->prepare("SELECT t.id, COALESCE(t.pic_name, '—') pic, t.created_at,
                                     t.created_by, t.remarks,
                                     (SELECT s.created_by FROM skp_documents s
                                       WHERE (s.id = t.skp_id OR s.transaction_id = t.id) AND s.property_id = t.property_id
                                       ORDER BY s.id DESC LIMIT 1) skp_pembuat,
                                     (SELECT s.skp_no FROM skp_documents s
                                       WHERE s.transaction_id = t.id AND s.deleted_at IS NULL
                                       ORDER BY s.id DESC LIMIT 1) skp_no,
                                     (SELECT s.id FROM skp_documents s
                                       WHERE s.transaction_id = t.id AND s.deleted_at IS NULL
                                       ORDER BY s.id DESC LIMIT 1) skp_id
                                FROM transactions t WHERE t.id IN ($tanda) ORDER BY t.id");
        $aSt->execute($semuaId);
        foreach ($aSt->fetchAll() as $a) $anggota[(int) $a['id']] = $a + ['oleh' => trx_penginput($a)];
    }

    // Nama unit & client, supaya kartunya terbaca tanpa harus hafal kode.
    $namaUnit = []; $namaClient = [];
    if ($grup) {
        foreach ([['cl', 'master_cl_units', 'location_name'], ['gudang', 'master_gudang', 'name']] as [$mod, $tbl, $kol]) {
            $kode = array_values(array_unique(array_map(fn($g) => (string) $g['master_code'],
                array_filter($grup, fn($g) => $g['module'] === $mod))));
            if (!$kode) continue;
            $st = $pdo->prepare("SELECT code, $kol nm FROM $tbl WHERE property_id = ? AND code IN ("
                . implode(',', array_fill(0, count($kode), '?')) . ")");
            $st->execute(array_merge([$pid], $kode));
            foreach ($st->fetchAll() as $u) $namaUnit[$mod . '|' . $u['code']] = (string) $u['nm'];
        }
        $cid = array_values(array_unique(array_map(fn($g) => (int) $g['client_id'], $grup)));
        $st = $pdo->prepare("SELECT id, company_name, COALESCE(brand_name,'') brand FROM master_clients WHERE id IN ("
            . implode(',', array_fill(0, count($cid), '?')) . ")");
        $st->execute($cid);
        foreach ($st->fetchAll() as $c) $namaClient[(int) $c['id']] = $c;
    }

    layout('Cek Overlap Transaksi', function () use ($rows, $grup, $anggota, $namaUnit, $namaClient,
                                                    $moduleFilter, $periodFilter, $picFilter, $moduleLabel) {
        ?>
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-bottom:14px">
            <a class="btn secondary" href="?r=transactions">← Kembali</a>
            <form method="get" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0">
                <input type="hidden" name="r" value="transaction_overlaps">
                <div>
                    <label style="font-size:12px;color:var(--muted);display:block;margin-bottom:3px">Bulan</label>
                    <input type="month" name="period" value="<?= h($periodFilter) ?>" style="width:160px">
                </div>
                <div>
                    <label style="font-size:12px;color:var(--muted);display:block;margin-bottom:3px">Modul</label>
                    <select name="module" style="width:auto">
                        <option value="">Semua Modul</option>
                        <?php foreach (['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'] as $k => $v): ?>
                            <option value="<?= h($k) ?>" <?= $moduleFilter === $k ? 'selected' : '' ?>><?= h($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="font-size:12px;color:var(--muted);display:block;margin-bottom:3px">PIC</label>
                    <input type="text" name="pic" value="<?= h($picFilter) ?>" placeholder="mis. Zulfikar" style="width:150px">
                </div>
                <div style="align-self:flex-end;display:flex;gap:6px">
                    <button type="submit">Cari</button>
                    <?php if ($moduleFilter || $periodFilter || $picFilter !== ''): ?>
                        <a class="btn secondary" href="?r=transaction_overlaps">Reset</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <?php
        // Tanggal gaya Indonesia, supaya kartunya terbaca seperti kalimat.
        $tglID = function (?string $d): string {
            $t = strtotime((string) $d);
            if (!$t) return '—';
            $b = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
            return (int) date('j', $t) . ' ' . $b[(int) date('n', $t)] . ' ' . date('Y', $t);
        };
        ?>
        <?php if ($grup): ?>
            <?php $totalLebih = array_sum(array_map(fn($g) => ((int) $g['n'] - 1) * (float) $g['nilai'], $grup)); ?>
            <div class="panel" style="border-color:#DC2626;margin-bottom:18px">
                <div style="background:#FEE2E2;margin:-16px -16px 14px;padding:12px 16px;border-radius:8px 8px 0 0">
                    <div style="font-weight:700;color:#991B1B;font-size:14.5px">
                        <?= count($grup) ?> sewa tercatat lebih dari sekali &mdash; income terhitung berulang
                        <?= $periodFilter ? ' di ' . h(period_label($periodFilter)) : '' ?>
                    </div>
                    <div style="font-size:12.5px;color:#7F1D1D;margin-top:4px">
                        Kelebihan hitungnya <strong>Rp <?= number_format($totalLebih, 0, ',', '.') ?></strong>.
                        Tiap kotak di bawah adalah <strong>satu sewa</strong> &mdash; lengkap dengan semua
                        barisnya, siapa PIC-nya, dan siapa yang menginput. Tidak perlu bolak-balik.
                    </div>
                </div>

                <?php foreach ($grup as $g):
                    $n     = (int) $g['n'];
                    $nilai = (float) $g['nilai'];
                    $lebih = ($n - 1) * $nilai;
                    $unit  = $namaUnit[$g['module'] . '|' . $g['master_code']] ?? '';
                    $cl    = $namaClient[(int) $g['client_id']] ?? [];
                    $ids   = array_map('intval', explode(',', (string) $g['ids']));
                    // Siapa saja yang terlibat — inilah "antara siapa dengan siapa".
                    $pics  = [];
                    foreach ($ids as $tid) { $pp = $anggota[$tid]['pic'] ?? ''; if ($pp !== '' && !in_array($pp, $pics, true)) $pics[] = $pp; }
                    ?>
                <div style="border:1px solid #FCA5A5;border-radius:10px;padding:13px 15px;margin-bottom:12px;background:#FFFBFB">
                    <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:baseline;justify-content:space-between">
                        <div style="font-size:14px;font-weight:700;color:#0F2A3F">
                            <?= h(klien_teks($cl['brand'] ?? '', $cl['company_name'] ?? '', '—')) ?>
                        </div>
                        <div style="font-size:12.5px;font-weight:800;color:#991B1B;white-space:nowrap">
                            tercatat <?= $n ?>&times; &middot; kelebihan Rp <?= number_format($lebih, 0, ',', '.') ?>
                        </div>
                    </div>
                    <div style="font-size:12.5px;color:#475569;margin-top:3px">
                        <strong><?= h($g['master_code']) ?></strong><?= $unit !== '' ? ' &middot; ' . h($unit) : '' ?>
                        &middot; <?= h($moduleLabel[$g['module']] ?? $g['module']) ?>
                        &middot; <?= h($tglID($g['start_date'])) ?> &ndash; <?= h($tglID($g['end_date'])) ?>
                        &middot; Rp <?= number_format($nilai, 0, ',', '.') ?> per baris
                    </div>
                    <?php if (count($pics) > 1): ?>
                    <div style="font-size:12.5px;margin-top:6px;color:#92400E;background:#FEF3C7;border-radius:6px;padding:5px 9px;display:inline-block">
                        <?php // "A dan B", atau "A, B, dan C" — jumlahnya ikut isinya.
                        $nama = array_map('h', $pics);
                        $akhir = array_pop($nama);
                        $gabung = $nama ? implode('</strong>, <strong>', $nama) . '</strong> dan <strong>' . $akhir : $akhir; ?>
                        Antara <strong><?= $gabung ?></strong>
                        &mdash; <?= count($pics) ?> PIC menginput sewa yang sama.
                    </div>
                    <?php else: ?>
                    <div style="font-size:12.5px;margin-top:6px;color:#92400E;background:#FEF3C7;border-radius:6px;padding:5px 9px;display:inline-block">
                        Semuanya atas nama <strong><?= h($pics[0] ?? '—') ?></strong> &mdash; satu orang menginput <?= $n ?> kali.
                    </div>
                    <?php endif; ?>

                    <div class="table-wrap" style="margin-top:9px">
                        <table style="font-size:12px;background:#fff">
                            <thead><tr>
                                <th style="width:12%">Transaksi</th><th style="width:16%">PIC</th>
                                <th style="width:22%">Dokumen SKP</th><th style="width:24%">Diinput</th>
                                <th style="width:26%">Buka</th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($ids as $i => $tid): $a = $anggota[$tid] ?? null; if (!$a) continue; ?>
                                <tr>
                                    <td style="font-weight:700">#<?= $tid ?>
                                        <?php if ($i === 0): ?><br><span style="font-size:10.5px;color:#047857;font-weight:600">paling awal</span><?php endif; ?></td>
                                    <td><?= h($a['pic']) ?></td>
                                    <td><?= $a['skp_no'] ? h($a['skp_no']) : '<span style="color:var(--muted)">belum ada</span>' ?></td>
                                    <td style="white-space:nowrap"><?= h($tglID(substr((string) $a['created_at'], 0, 10))) ?>
                                        <br><span style="color:var(--muted);font-size:11px">oleh <?= h($a['oleh']) ?></span></td>
                                    <td style="white-space:nowrap">
                                        <a class="btn light" style="padding:3px 9px;font-size:11.5px" href="?r=allocation_detail&amp;id=<?= $tid ?>">Transaksi</a>
                                        <?php if ($a['skp_id']): ?>
                                        <a class="btn light" style="padding:3px 9px;font-size:11.5px" href="?r=skp_form&amp;id=<?= (int) $a['skp_id'] ?>">Dokumen</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div style="font-size:11.5px;color:#7F1D1D;margin-top:8px;line-height:1.55">
                        <strong>Kenapa ditandai:</strong> <?= $n ?> baris di atas sama persis pada
                        <strong>unit, client, tanggal mulai, tanggal selesai, dan nilainya</strong>.
                        Satu penyewa tidak mungkin menyewa unit yang sama untuk tanggal yang sama lebih dari sekali.<br>
                        <strong>Langkah:</strong> buka tiap barisnya lewat tombol di atas &rarr; pastikan dokumen mana
                        yang benar-benar dipegang client &rarr; ajukan
                        <a href="?r=deletion_request" style="color:#991B1B;font-weight:700">Pengajuan Hapus Data</a>
                        untuk sisanya. <strong>Jangan</strong> diubah nilainya jadi nol &mdash; barisnya tetap ada
                        dan tetap mengganggu laporan.
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if (empty($rows)): ?>
            <div class="panel" style="text-align:center;padding:40px;color:var(--muted)">
                <div style="font-size:32px;margin-bottom:10px">✅</div>
                <div style="font-weight:600;color:var(--ink)">Tidak ada overlap ditemukan</div>
                <div style="margin-top:6px;font-size:13px">
                    Semua transaksi<?= $moduleFilter ? ' (' . h($moduleLabel[$moduleFilter]) . ')' : '' ?>
                    <?= $periodFilter ? ' di bulan ' . h(period_label($periodFilter)) : '' ?>
                    tidak saling tumpang tindih tanggalnya.
                </div>
            </div>
        <?php else: ?>
            <div style="margin-bottom:12px;padding:10px 14px;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;font-size:13px;color:#92400e">
                Ditemukan <strong><?= count($rows) ?></strong> pasang transaksi dengan tanggal yang overlap
                <?= $periodFilter ? 'di bulan <strong>' . h(period_label($periodFilter)) . '</strong>' : '' ?>.
                Ini bisa wajar jika unit memang bisa dibagi per slot/luasan — mis. Main Atrium yang berisi
                beberapa tenant sekaligus. Yang perlu ditindak ada di blok merah di atas.
            </div>
            <div class="table-wrap">
                <table style="font-size:12px">
                    <thead>
                        <tr>
                            <th style="width:16%">Unit</th>
                            <th style="width:19%">Bentrok pada</th>
                            <th style="width:32%">Pihak pertama</th>
                            <th style="width:33%">Pihak kedua</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): $ht = (int) ($row['hari_tabrak'] ?? 0); ?>
                        <tr>
                            <td>
                                <span style="font-weight:700"><?= h($row['master_code']) ?></span><br>
                                <span style="font-size:11px;color:var(--muted);text-transform:uppercase;font-weight:600"><?= h($moduleLabel[$row['module']] ?? $row['module']) ?></span>
                            </td>
                            <?php /* Yang dicari orang bukan "berapa hari", tapi "tanggal berapa
                                     saja yang bentrok" — itulah yang dipakai memutuskan. */ ?>
                            <td style="white-space:nowrap">
                                <span style="font-weight:700;color:<?= $ht >= 15 ? '#b91c1c' : ($ht >= 2 ? '#b45309' : '#64748b') ?>"><?= $ht ?> hari</span><br>
                                <span style="font-size:11.5px;color:#475569"><?= h($tglID($row['tabrak_mulai'] ?? '')) ?> &ndash; <?= h($tglID($row['tabrak_akhir'] ?? '')) ?></span>
                            </td>
                            <?php foreach ([['id1','client1','brand1','pic1','start1','end1'], ['id2','client2','brand2','pic2','start2','end2']] as [$ki,$kc,$kb,$kp,$ks,$ke]): ?>
                            <td>
                                <?= klien_html($row[$kb], $row[$kc]) ?>
                                <div style="font-size:11.5px;color:#475569">PIC <strong><?= h($row[$kp]) ?></strong>
                                    &middot; <?= h($tglID($row[$ks])) ?> &ndash; <?= h($tglID($row[$ke])) ?></div>
                                <a class="btn light" style="padding:2px 8px;font-size:11px;margin-top:4px;display:inline-block"
                                   href="?r=allocation_detail&amp;id=<?= (int) $row[$ki] ?>">Buka #<?= (int) $row[$ki] ?></a>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php
    });
}

function transaction_overlap_check(PDO $pdo): void
{
    header('Content-Type: application/json; charset=utf-8');
    $masterCode = (string) getv('master_code', '');
    $startDate  = (string) getv('start_date', '');
    $endDate    = (string) getv('end_date', '');
    $excludeId  = (int)   getv('exclude_id', 0);
    $pid        = current_property_id();

    if (!$masterCode || !$startDate || !$endDate) {
        echo json_encode(['overlaps' => []]);
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT t.id, t.start_date, t.end_date, c.company_name, c.brand_name, COALESCE(t.pic_name, '-') pic_name
         FROM transactions t
         LEFT JOIN master_clients c ON c.id = t.client_id
         WHERE t.master_code = ?
           AND t.property_id = ?
           AND " . transaksi_sah_sql('t') . "
           AND t.start_date <= ?
           AND t.end_date   >= ?
           AND (? = 0 OR t.id != ?)
         ORDER BY t.start_date
         LIMIT 10"
    );
    $stmt->execute([$masterCode, $pid, $endDate, $startDate, $excludeId, $excludeId]);
    $bentrok = array_map(fn($o) => ['company_name' => klien_teks($o['brand_name'], $o['company_name'])] + $o, $stmt->fetchAll());
    echo json_encode(['overlaps' => $bentrok]);
    exit;
}
