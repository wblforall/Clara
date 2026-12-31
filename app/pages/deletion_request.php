<?php

/**
 * Form Pengajuan Penghapusan Data.
 *
 * Satu halaman, tiga wajah — isinya menyesuaikan siapa yang membuka:
 *
 *   PIC         formulir pengajuan + daftar pengajuannya sendiri
 *   Pemutus     pengajuan yang menunggu keputusannya
 *   Superadmin  pengaturan siapa pemutusnya
 *   Semua       rekap per PIC dan riwayat
 *
 * Dibuat satu halaman, bukan tiga menu, karena tiap orang hanya memakai satu
 * bagian; tiga menu hanya memanjangkan sidebar tanpa guna.
 *
 * Alurnya DUA tangan: PIC mengajukan, pemutus menyetujui — dan persetujuan itu
 * langsung menghapus. Dulu ada tangan ketiga (superadmin menekan tombol hapus),
 * tetapi langkah itu tidak menambah pengamanan apa pun: keputusannya sudah
 * diambil, dan yang tersisa hanya penundaan. Pengamanannya dipindah ke arah
 * sebaliknya — tombol Pulihkan, yang mengembalikan dokumen, transaksi dan
 * alokasi income sekaligus.
 *
 * Penghapusannya sendiri memakai mekanisme yang sudah ada: transaksi
 * di-soft-delete (deleted_at) sehingga hilang dari Exhibition/Media/Gudang,
 * dan alokasi bulanannya dilepas sehingga income PIC berkurang persis sebesar
 * nilai dokumennya. Dokumennya tidak dibuang dari basis data — nomornya sudah
 * terbit dan pernah sampai ke client, jadi jejaknya harus tetap bisa dibuka.
 */

require_once dirname(__DIR__) . '/ApprovalLine.php';

/** Siapa pemutus penghapusan di properti ini. */
function _dr_pemutus(PDO $pdo, int $pid): array
{
    $st = $pdo->prepare('SELECT role_name, pic_name FROM deletion_approver WHERE property_id = ?');
    $st->execute([$pid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: ['role_name' => '', 'pic_name' => null];
}

/**
 * Apakah orang yang sedang masuk berhak memutuskan pengajuan di properti ini?
 *
 * Superadmin & admin selalu boleh — sama seperti perlakuan can() di seluruh
 * aplikasi. Selain itu jabatannya harus cocok dengan yang disetel, dan bila
 * pengaturannya menyebut nama tertentu, harus orang itu.
 */
function _dr_boleh_putus(PDO $pdo, int $pid): bool
{
    if (!can('approve_delete')) return false;
    $peran = current_role();
    if (in_array($peran, ['superadmin', 'admin'], true)) return true;

    $set = _dr_pemutus($pdo, $pid);
    if (($set['role_name'] ?? '') === '') return false;

    $jabatan = ApprovalLine::jabatan($pdo, $pid);
    if ($jabatan === '' || strcasecmp($jabatan, $set['role_name']) !== 0) return false;

    $khusus = trim((string) ($set['pic_name'] ?? ''));
    if ($khusus === '') return true;
    return strcasecmp(ApprovalLine::namaPic($pdo, $pid), $khusus) === 0;
}

/**
 * Dokumen yang boleh DIAJUKAN untuk dihapus oleh orang yang sedang masuk.
 *
 * Patokannya ATAS NAMA SIAPA, bukan siapa yang mengetik. Yang dihapus itu
 * income milik seseorang; yang berhak memintanya hilang adalah pemilik income
 * itu. Kalau patokannya "siapa yang membuat", seorang sales yang kebetulan
 * mengetikkan dokumen untuk rekannya bisa memotong income rekan itu — dan
 * rekannya tidak akan pernah tahu sampai laporannya berkurang.
 *
 * Dokumen yang PIC-nya belum terisi tetap bisa diajukan pembuatnya, karena
 * tidak ada orang lain yang bisa mengurusnya.
 *
 * Superadmin melihat semuanya. Dokumen yang pengajuannya masih berjalan atau
 * sudah dihapus tidak ikut, supaya tidak ada pengajuan ganda untuk satu berkas.
 */
function _dr_dokumen_saya(PDO $pdo, int $pid, array &$terpotong = []): array
{
    // Batas baris dibuat TERLIHAT. Batas diam adalah persis sebab Gudang pernah
    // hilang sama sekali dari daftar: datanya ada, hanya terpotong, dan tidak
    // ada satu pun tanda bahwa yang tampil belum lengkap.
    $batas = 1000;
    $terpotong = [];
    $peran = current_role();
    $uname = (string) ($_SESSION['user']['name'] ?? '');
    $pic   = ApprovalLine::namaPic($pdo, $pid);
    $semua = in_array($peran, ['superadmin', 'admin'], true);
    $akuPic = $pic !== '' ? $pic : "\0";   // "\0" = tidak mungkin cocok

    // ── A. Dokumen (SKP / SKS / Form Utilities) ──────────────────────────────
    $where = ['s.property_id = ?', 's.deleted_at IS NULL'];
    $par   = [$pid];
    if (!$semua) {
        // Pemilik income sesungguhnya ada di TRANSAKSINYA, bukan hanya di
        // dokumen. Banyak dokumen dibiarkan tanpa pic_name padahal transaksinya
        // jelas atas nama seseorang — kalau hanya kolom dokumen yang dicocokkan,
        // sebagian besar transaksi orang itu tidak pernah muncul di sini.
        $punyaTrx = "EXISTS (SELECT 1 FROM transactions tx
                              WHERE tx.property_id = s.property_id AND tx.deleted_at IS NULL
                                AND (tx.skp_id = s.id OR tx.id = s.transaction_id)
                                AND tx.pic_name = ?)";
        $where[] = "(s.pic_name = ? OR $punyaTrx OR (COALESCE(s.pic_name, '') = '' AND s.created_by = ?))";
        $par[] = $akuPic;
        $par[] = $akuPic;
        $par[] = $uname;
    }
    $where[] = "NOT EXISTS (SELECT 1 FROM deletion_requests d
                             WHERE d.skp_id = s.id AND d.status IN ('menunggu','disetujui','dihapus'))";

    // Kode unit, periode dan NILAI tidak selalu ada di baris dokumennya sendiri.
    // Dokumen Gudang/Media yang berdiri sendiri menyimpannya di sana, tetapi
    // dokumen perpanjangan dan dokumen dari Surat Penawaran menyimpannya di
    // transaksi / penawarannya — kolom di skp_documents dibiarkan kosong.
    //
    // Nilainya DIJUMLAHKAN dari transaksinya, bukan diambil satu: penawaran
    // paket melahirkan beberapa transaksi di bawah satu dokumen, dan yang akan
    // hilang dari income adalah jumlah semuanya.
    $nilaiSql = '(SELECT SUM(COALESCE(NULLIF(t2.final_amount, 0), t2.total_calculated))
                    FROM transactions t2
                   WHERE t2.property_id = s.property_id AND t2.deleted_at IS NULL
                     AND (t2.skp_id = s.id OR t2.id = s.transaction_id))';

    // Nilai kontrak BELUM TENTU sama dengan income yang sedang duduk di laporan.
    // Dokumen draft atau yang belum ditandatangani client memang belum punya
    // baris alokasi sama sekali — menghapusnya tidak mengurangi income siapa pun.
    $incomeSql = '(SELECT COALESCE(SUM(a.amount), 0)
                     FROM transaction_allocations a
                     JOIN transactions t3 ON t3.id = a.transaction_id
                    WHERE t3.property_id = s.property_id AND t3.deleted_at IS NULL
                      AND (t3.skp_id = s.id OR t3.id = s.transaction_id))';

    // Kolom PIC di dokumennya sering kosong; pemiliknya dibaca dari transaksi
    // atau penawarannya. Tanpa ini pengajuannya tercatat atas nama orang lain.
    $sql = "SELECT s.id, s.skp_no, s.doc_type, s.status, s.transaction_id, s.created_by,
                   COALESCE(NULLIF(s.pic_name, ''), NULLIF(t.pic_name, ''), NULLIF(o.pic_name, '')) AS pic_name," . '
                   COALESCE(s.module, t.module, o.module)                   AS module,
                   COALESCE(s.master_code, t.master_code, o.master_code)    AS master_code,
                   COALESCE(s.start_date, t.start_date, o.start_date)       AS start_date,
                   COALESCE(s.end_date, t.end_date, o.end_date)             AS end_date,
                   COALESCE(' . $nilaiSql . ', NULLIF(s.total_amount, 0),
                            NULLIF(o.total_calculated, 0), 0)               AS total_amount,
                   ' . $incomeSql . '                                       AS income_aktif,
                   o.id AS offer_id, o.offer_no,
                   ' . _dr_sql_ntrx('s') . '                                AS n_trx,
                   ' . _dr_sql_dibayar('s') . '                             AS dibayar,
                   k.company_name AS client_name, k.brand_name
              FROM skp_documents s
              LEFT JOIN transactions t   ON t.id = s.transaction_id
              LEFT JOIN offers o         ON o.id = s.offer_id AND o.deleted_at IS NULL
              LEFT JOIN master_clients k ON k.id = COALESCE(s.client_id, t.client_id, o.client_id)
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY s.id DESC LIMIT ' . ($batas + 1);
    $st = $pdo->prepare($sql);
    $st->execute($par);

    $hasil = [];
    $barisDok = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($barisDok) > $batas) { $terpotong['dok'] = $batas; $barisDok = array_slice($barisDok, 0, $batas); }
    foreach ($barisDok as $r) {
        $r['jenis_baris'] = 'dok';
        $r['grup']        = 'dok';
        $r['kunci']       = 's:' . (int) $r['id'];
        $r['trx_id']      = (int) ($r['transaction_id'] ?? 0);
        $hasil[] = $r;
    }

    // ── B. Transaksi yang BELUM punya dokumen sama sekali ────────────────────
    //
    // Inilah sebagian besar data yang sebenarnya perlu bisa dihapus: input
    // langsung dari menu Exhibition/Media/Gudang, tanpa pernah dibuatkan
    // SKP/SKS. Sebelum ini tidak ada satu pun cara mengajukannya — seluruh
    // Gudang, misalnya, tidak pernah muncul karena memang tidak berdokumen.
    $w2  = ['t.property_id = ?', 't.deleted_at IS NULL'];
    $p2  = [$pid];
    if (!$semua) {
        $w2[] = '(t.pic_name = ? OR (COALESCE(t.pic_name, \'\') = \'\' AND t.created_by = ?))';
        $p2[] = $akuPic;
        $p2[] = $uname;
    }
    // Tanpa dokumen: tidak ada skp_documents yang menunjuk transaksi ini, dan
    // transaksi ini tidak menunjuk dokumen mana pun.
    $w2[] = "NOT EXISTS (SELECT 1 FROM skp_documents s2
                          WHERE s2.property_id = t.property_id AND s2.deleted_at IS NULL
                            AND (s2.transaction_id = t.id OR s2.id = t.skp_id))";
    $w2[] = "NOT EXISTS (SELECT 1 FROM deletion_requests d2
                          WHERE d2.skp_id IS NULL AND d2.transaction_id = t.id
                            AND d2.status IN ('menunggu','disetujui','dihapus'))";

    // Diambil TERPISAH per modul, masing-masing dengan batasnya sendiri.
    // Sebelumnya satu batas dipakai bersama dan diurut dari ID terbesar —
    // akibatnya ratusan transaksi Exhibition yang ID-nya baru menenggelamkan
    // seluruh Gudang, yang ID-nya justru lama. Gudang jadi tidak pernah tampil.
    $sql2 = "SELECT t.id AS trx_id, t.module, t.master_code, t.start_date, t.end_date,
                    t.pic_name, COALESCE(NULLIF(t.final_amount, 0), t.total_calculated) AS total_amount,
                    (SELECT COALESCE(SUM(a2.amount), 0) FROM transaction_allocations a2
                      WHERE a2.transaction_id = t.id) AS income_aktif,
                    (SELECT COALESCE(SUM(pb.amount), 0) FROM transaction_payments pb
                      WHERE pb.transaction_id = t.id AND pb.deleted_at IS NULL) AS dibayar,
                    tc2.company_name AS client_name, tc2.brand_name
               FROM transactions t
               LEFT JOIN master_clients tc2 ON tc2.id = t.client_id
              WHERE " . implode(' AND ', $w2) . " AND t.module = ?
              ORDER BY t.id DESC LIMIT " . ($batas + 1);
    $st2 = $pdo->prepare($sql2);

    $baris2 = [];
    foreach (['cl', 'media', 'gudang'] as $mod) {
        $st2->execute(array_merge($p2, [$mod]));
        $ambil = $st2->fetchAll(PDO::FETCH_ASSOC);
        if (count($ambil) > $batas) { $terpotong[$mod] = $batas; $ambil = array_slice($ambil, 0, $batas); }
        foreach ($ambil as $r) { $r['grup'] = $mod; $baris2[] = $r; }
    }

    foreach ($baris2 as $r) {
        $hasil[] = [
            'grup'           => $r['grup'],
            'jenis_baris'    => 'trx',
            'kunci'          => 't:' . (int) $r['trx_id'],
            'id'             => (int) $r['trx_id'],
            'trx_id'         => (int) $r['trx_id'],
            'transaction_id' => (int) $r['trx_id'],
            'skp_no'         => null,
            'doc_type'       => null,
            // Transaksi tanpa dokumen tidak punya status approval — statusnya
            // memang "belum berdokumen", dan itu yang ditulis apa adanya.
            'status'         => 'tanpa_dokumen',
            'module'         => $r['module'],
            'master_code'    => $r['master_code'],
            'start_date'     => $r['start_date'],
            'end_date'       => $r['end_date'],
            'total_amount'   => $r['total_amount'],
            'income_aktif'   => $r['income_aktif'],
            'dibayar'        => $r['dibayar'],
            'client_name'    => $r['client_name'],
            'brand_name'     => $r['brand_name'],
            'pic_name'       => $r['pic_name'],
        ];
    }

    // ── C. Surat Penawaran yang belum melahirkan dokumen ────────────────────
    //
    // Penawaran adalah satu-satunya berkas yang tidak punya jalan keluar: tidak
    // ada tombol hapus di mana pun, dan begitu DEAL isinya terkunci. Yang salah
    // input menetap selamanya di daftar.
    //
    // Hanya yang BELUM punya SKP hidup. Kalau SKP-nya sudah terbit, yang diajukan
    // adalah SKP itu dan penawarannya ikut terhapus bersamanya.
    $w3 = ['o.property_id = ?', 'o.deleted_at IS NULL'];
    $p3 = [$pid];
    if (!$semua) {
        $w3[] = "(o.pic_name = ? OR (COALESCE(o.pic_name, '') = '' AND o.created_by = ?))";
        $p3[] = $akuPic;
        $p3[] = $uname;
    }
    $w3[] = "NOT EXISTS (SELECT 1 FROM skp_documents s3
                          WHERE s3.offer_id = o.id AND s3.deleted_at IS NULL)";
    $w3[] = "NOT EXISTS (SELECT 1 FROM deletion_requests d3
                          WHERE d3.offer_id = o.id AND d3.status IN ('menunggu','disetujui','dihapus'))";

    // income_aktif selalu 0: penawaran belum melahirkan transaksi, jadi belum
    // ada satu rupiah pun yang duduk di laporan. Ditulis tegas supaya kolom
    // "Income Berjalan" tidak menakut-nakuti orang yang mau membersihkan draft.
    $sql3 = 'SELECT o.id, o.offer_no, o.status, o.pic_name, o.module, o.master_code,
                    o.start_date, o.end_date,
                    COALESCE(NULLIF(o.override_amount, 0), o.total_calculated) AS total_amount,
                    0 AS income_aktif,
                    EXISTS (SELECT 1 FROM skp_documents sx
                             WHERE sx.offer_id = o.id AND sx.deleted_at IS NOT NULL) AS skp_dihapus,
                    oc3.company_name AS client_name, oc3.brand_name
               FROM offers o
               LEFT JOIN master_clients oc3 ON oc3.id = o.client_id
              WHERE ' . implode(' AND ', $w3) . '
              ORDER BY o.id DESC LIMIT ' . ($batas + 1);
    $st3 = $pdo->prepare($sql3);
    $st3->execute($p3);
    $baris3 = $st3->fetchAll(PDO::FETCH_ASSOC);
    if (count($baris3) > $batas) { $terpotong['penawaran'] = $batas; $baris3 = array_slice($baris3, 0, $batas); }
    foreach ($baris3 as $r) {
        $hasil[] = [
            'grup'           => 'penawaran',
            'jenis_baris'    => 'offer',
            'kunci'          => 'o:' . (int) $r['id'],
            'id'             => (int) $r['id'],
            'offer_id'       => (int) $r['id'],
            'trx_id'         => 0,
            'transaction_id' => null,
            'skp_no'         => $r['offer_no'],
            'doc_type'       => 'penawaran',
            'status'         => $r['status'],
            'module'         => $r['module'],
            'master_code'    => $r['master_code'],
            'start_date'     => $r['start_date'],
            'end_date'       => $r['end_date'],
            'total_amount'   => $r['total_amount'],
            'income_aktif'   => 0,
            'skp_dihapus'    => (int) $r['skp_dihapus'],
            'client_name'    => $r['client_name'],
            'brand_name'     => $r['brand_name'],
            'pic_name'       => $r['pic_name'],
        ];
    }

    // Urutan tampil: dokumen dulu, lalu penawaran, lalu transaksi tanpa dokumen;
    // masing-masing yang terbaru di atas karena itulah yang biasanya dikoreksi.
    $urutanGrup = ['dok' => 0, 'penawaran' => 1, 'cl' => 2, 'media' => 3, 'gudang' => 4];
    usort($hasil, fn(array $a, array $b) => [$urutanGrup[$a['grup']] ?? 9, -(int) $a['id']]
                                        <=> [$urutanGrup[$b['grup']] ?? 9, -(int) $b['id']]);
    return $hasil;
}

/**
 * Jenis alasan penghapusan.
 *
 * Dipilih dari daftar, bukan ditulis bebas, supaya rekap "siapa paling sering
 * bikin dobel" bisa dihitung. Teks alasannya tetap ada dan tetap wajib — itu
 * yang dibaca pemutus; jenis ini hanya untuk menghitung.
 */
function _dr_jenis_alasan(): array
{
    return [
        'dobel'       => 'Dobel / duplikat',
        'salah_input' => 'Salah input data',
        'batal'       => 'Client batal',
        'lainnya'     => 'Lainnya',
    ];
}

/**
 * Income yang SEDANG duduk di laporan untuk tiap dokumen — bukan nilai kontraknya.
 *
 * Dibaca dari baris alokasi, satu-satunya tempat income benar-benar dihitung.
 * Dokumen yang belum ditandatangani client tidak punya baris alokasi sama sekali,
 * jadi hasilnya 0: menghapusnya tidak mengurangi income siapa pun. Angka inilah
 * yang boleh dipakai untuk memperingatkan, bukan nilai kontrak.
 *
 * Menangani dua jenis pengajuan: yang menunjuk dokumen (beserta seluruh
 * transaksi di bawahnya) dan yang menunjuk satu transaksi tanpa dokumen.
 *
 * Mengembalikan [id pengajuan => jumlah rupiah].
 */
function _dr_income_berjalan(PDO $pdo, int $pid, array $baris): array
{
    $out = [];
    $dok = $pdo->prepare(
        "SELECT COALESCE(SUM(a.amount), 0)
           FROM transactions t
           LEFT JOIN transaction_allocations a ON a.transaction_id = t.id
          WHERE t.property_id = ? AND t.deleted_at IS NULL
            AND (t.skp_id = ? OR t.id = (SELECT s.transaction_id FROM skp_documents s WHERE s.id = ?))"
    );
    $trx = $pdo->prepare(
        "SELECT COALESCE(SUM(a.amount), 0) FROM transaction_allocations a
          WHERE a.property_id = ? AND a.transaction_id = ?"
    );
    foreach ($baris as $r) {
        $id    = (int) $r['id'];
        $skpId = (int) ($r['skp_id'] ?? 0);
        // Surat Penawaran belum melahirkan transaksi — tidak ada alokasi untuk
        // dijumlah, dan menanyakannya ke transaction_id NULL hanya kueri sia-sia.
        if ($skpId <= 0 && (int) ($r['offer_id'] ?? 0) > 0) { $out[$id] = 0.0; }
        elseif ($skpId > 0) { $dok->execute([$pid, $skpId, $skpId]); $out[$id] = (float) $dok->fetchColumn(); }
        else            { $trx->execute([$pid, (int) ($r['transaction_id'] ?? 0)]); $out[$id] = (float) $trx->fetchColumn(); }
    }
    return $out;
}

/** Nama modul sebagaimana dipakai di sidebar — bukan kode basis datanya. */
function _dr_modul(?string $m): string
{
    return match ((string) $m) {
        'cl'     => 'Exhibition',
        'gudang' => 'Gudang',
        'media'  => 'Media',
        default  => '—',
    };
}

/** Label jenis dokumen untuk ditampilkan. */
function _dr_jenis(?string $docType): string
{
    return match ((string) $docType) {
        'sks' => 'SKS', 'fu' => 'FU', 'penawaran' => 'Surat Penawaran', default => 'SKP' };
}

/** Penanda kecil jenis alasan, untuk ditempel di depan teks alasannya. */
function _dr_tanda_jenis(?string $jenis): string
{
    $label = $jenis === 'draft' ? 'Draft' : (_dr_jenis_alasan()[(string) $jenis] ?? 'Lainnya');
    $warna = ((string) $jenis) === 'dobel' ? ['#9a3412', '#ffedd5'] : ['#334155', '#f1f5f9'];
    return '<span style="background:' . $warna[1] . ';color:' . $warna[0]
         . ';padding:1px 6px;border-radius:8px;font-size:10px;font-weight:700;margin-right:4px">'
         . h($label) . '</span>';
}

/**
 * Status DOKUMEN SKP-nya (bukan status pengajuan) — ditampilkan di daftar
 * pilihan supaya PIC tahu apa yang sedang dia ajukan: dokumen draft yang belum
 * jalan ke mana-mana berbeda bobotnya dengan dokumen yang sudah diteken client.
 */
function _dr_badge_skp(string $status): string
{
    [$teks, $warna, $latar] = match ($status) {
        'draft'     => ['Draft', '#334155', '#f1f5f9'],
        'submitted' => ['Menunggu Approval', '#92400e', '#fef3c7'],
        'approved'  => ['Disetujui', '#065f46', '#d1fae5'],
        'signed'    => ['Ber-TTD Client', '#1d4ed8', '#dbeafe'],
        'rejected'  => ['Dikembalikan', '#991b1b', '#fee2e2'],
        'tanpa_dokumen' => ['Tanpa dokumen', '#5b21b6', '#ede9fe'],
        // Status Surat Penawaran — kosakatanya sendiri, bukan kosakata SKP.
        'sent'      => ['Terkirim', '#334155', '#f1f5f9'],
        'nego'      => ['Nego', '#92400e', '#fef3c7'],
        'deal'      => ['DEAL', '#065f46', '#d1fae5'],
        'cancelled' => ['Dibatalkan', '#991b1b', '#fee2e2'],
        default     => [$status !== '' ? $status : '—', '#334155', '#f1f5f9'],
    };
    return '<span class="dr-pil" style="background:' . $latar . ';color:' . $warna . '">' . h($teks) . '</span>';
}

/** Warna & label status pengajuan. */
function _dr_badge(string $status): string
{
    [$teks, $warna, $latar] = match ($status) {
        'menunggu'  => ['Menunggu Keputusan', '#92400e', '#fef3c7'],
        'disetujui' => ['Disetujui — sisa alur lama', '#065f46', '#d1fae5'],
        'batal'     => ['Ditolak', '#991b1b', '#fee2e2'],
        'dihapus'   => ['Sudah Dihapus', '#1e293b', '#e2e8f0'],
        'dipulihkan'=> ['Dipulihkan', '#1d4ed8', '#dbeafe'],
        default     => [$status, '#334155', '#f1f5f9'],
    };
    return '<span style="background:' . $latar . ';color:' . $warna
         . ';padding:2px 8px;border-radius:9px;font-size:11px;font-weight:700;white-space:nowrap">'
         . h($teks) . '</span>';
}

// ─── Halaman ────────────────────────────────────────────────────────────────

/**
 * Apa saja yang ikut terhapus bersama satu dokumen: Surat Penawaran asalnya,
 * seluruh transaksinya, serta pembayaran dan permintaan kontrak yang sudah
 * telanjur ada. Dibaca langsung saat ditampilkan, supaya pemutus melihat
 * keadaan sekarang dan bukan keadaan saat diajukan.
 */
function _dr_rantai(PDO $pdo, int $pid, int $skpId): array
{
    $kosong = ['offer_id' => 0, 'offer_no' => '', 'n_trx' => 0, 'dibayar' => 0.0, 'kontrak' => 0];
    if ($skpId <= 0) return $kosong;
    $st = $pdo->prepare('SELECT o.id AS offer_id, o.offer_no,
                                ' . _dr_sql_ntrx('s') . ' AS n_trx,
                                ' . _dr_sql_dibayar('s') . ' AS dibayar,
                                (SELECT COUNT(*) FROM contract_requests cr WHERE cr.skp_id = s.id) AS kontrak
                           FROM skp_documents s
                           LEFT JOIN offers o ON o.id = s.offer_id AND o.property_id = s.property_id AND o.deleted_at IS NULL
                          WHERE s.id = ? AND s.property_id = ?');
    $st->execute([$skpId, $pid]);
    return array_merge($kosong, $st->fetch(PDO::FETCH_ASSOC) ?: []);
}

/** Id client sebuah pengajuan; barisnya sendiri hanya menyimpan nama perusahaan. */
function _dr_sql_klien(string $d): string
{
    return "COALESCE((SELECT tk.client_id FROM transactions tk WHERE tk.id = $d.transaction_id),
                     (SELECT ok.client_id FROM offers ok WHERE ok.id = $d.offer_id),
                     (SELECT COALESCE(sk.client_id, st.client_id, so.client_id) FROM skp_documents sk
                        LEFT JOIN transactions st ON st.id = sk.transaction_id
                        LEFT JOIN offers so ON so.id = sk.offer_id WHERE sk.id = $d.skp_id))";
}

/** Jumlah transaksi hidup di bawah satu dokumen. */
function _dr_sql_ntrx(string $s): string
{
    return "(SELECT COUNT(*) FROM transactions tn
              WHERE tn.property_id = $s.property_id AND tn.deleted_at IS NULL
                AND (tn.skp_id = $s.id OR tn.id = $s.transaction_id))";
}

/** Pembayaran yang sudah tercatat pada transaksi di bawah satu dokumen. */
function _dr_sql_dibayar(string $s): string
{
    return "(SELECT COALESCE(SUM(pb.amount), 0) FROM transaction_payments pb
               JOIN transactions tb ON tb.id = pb.transaction_id
              WHERE pb.deleted_at IS NULL AND tb.property_id = $s.property_id AND tb.deleted_at IS NULL
                AND (tb.skp_id = $s.id OR tb.id = $s.transaction_id))";
}

/** Rantai dalam bentuk kalimat pendek, untuk konfirmasi dan ringkasan pilihan. */
function _dr_rantai_teks(array $r): string
{
    $b = [];
    if ((int) ($r['offer_id'] ?? 0) > 0) $b[] = 'Penawaran ' . (($r['offer_no'] ?? '') ?: 'draft #' . (int) $r['offer_id']);
    if ((int) ($r['n_trx'] ?? 0) > 0)    $b[] = (int) $r['n_trx'] . ' transaksi';
    return implode(' + ', $b);
}

function deletion_request_page(PDO $pdo): void
{
    require_permission('request_delete');
    $pid        = current_property_id();
    $bolehPutus = _dr_boleh_putus($pdo, $pid);
    $bolehHapus = can('manage_deleted');
    $bolehPulih = $bolehHapus || $bolehPutus;   // sama dengan deletion_request_restore()
    $uid        = (int) ($_SESSION['user']['id'] ?? 0);
    $set        = _dr_pemutus($pdo, $pid);

    $rs = $pdo->prepare(
        "SELECT COUNT(DISTINCT CASE WHEN status = 'menunggu'
                    THEN COALESCE(NULLIF(batch_no, ''), CONCAT('x', id)) END)      AS n_menunggu,
                SUM(status = 'menunggu')                                            AS dok_menunggu,
                SUM(status = 'dihapus')                                             AS dok_dihapus,
                SUM(status = 'dipulihkan')                                          AS dok_pulih,
                SUM(status = 'batal')                                               AS dok_tolak,
                SUM(status = 'disetujui')                                           AS dok_sisa,
                SUM(requested_user_id = ? AND jenis <> 'draft')                     AS dok_saya,
                COALESCE(SUM(CASE WHEN status = 'dihapus' THEN rupiah_dilepas END), 0) AS nilai_hilang,
                COALESCE(SUM(CASE WHEN status = 'dihapus' AND jenis <> 'draft' THEN nilai END), 0) AS kontrak_hilang
           FROM deletion_requests WHERE property_id = ?"
    );
    $rs->execute([$uid, $pid]);
    $stat = array_map('floatval', $rs->fetch(PDO::FETCH_ASSOC) ?: []);
    $nRiwayat = (int) ($stat['dok_dihapus'] + $stat['dok_pulih'] + $stat['dok_tolak']);

    // Satu tab satu pekerjaan. Yang tidak berhak tidak melihat tabnya.
    $tabs = [];
    if ($bolehPutus) $tabs['putus'] = ['Perlu keputusan', (int) $stat['n_menunggu']];
    $tabs['ajukan']  = ['Ajukan hapus', null];
    $tabs['saya']    = ['Pengajuan saya', (int) $stat['dok_saya']];
    $tabs['riwayat'] = ['Riwayat', $nRiwayat];
    $tabs['rekap']   = ['Rekap', null];
    if ($bolehHapus) $tabs['atur'] = ['Pengaturan', $stat['dok_sisa'] > 0 ? (int) $stat['dok_sisa'] : null];
    $tab = (string) getv('tab', '');
    if (!isset($tabs[$tab])) $tab = $bolehPutus && $stat['n_menunggu'] > 0 ? 'putus' : 'ajukan';

    $ambil = function (string $where, array $par, int $batas = 500) use ($pdo): array {
        $st = $pdo->prepare('SELECT d.*, (SELECT k.brand_name FROM master_clients k WHERE k.id = ' . _dr_sql_klien('d') . ') AS brand_name
                               FROM deletion_requests d WHERE ' . $where . ' ORDER BY d.id DESC LIMIT ' . $batas);
        $st->execute($par);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };

    // Hanya data tab yang dibuka yang diambil.
    $terpotong = $dokumen = $rows = $incomeKini = $rantai = $rekap = $jabatan = [];
    $q = trim((string) getv('q', ''));
    $fStatus = (string) getv('status', '');
    if (!in_array($fStatus, ['dihapus', 'batal', 'dipulihkan'], true)) $fStatus = '';
    $hal = 1; $nHal = 1; $nCocok = 0; $perHal = 10;

    if ($tab === 'ajukan') {
        $dokumen = _dr_dokumen_saya($pdo, $pid, $terpotong);
    } elseif ($tab === 'putus') {
        $rows = $ambil("property_id = ? AND status = 'menunggu'", [$pid]);
        // Dibaca sekarang, bukan dari salinan saat diajukan: di antaranya
        // dokumennya bisa saja baru ditandatangani client.
        $incomeKini = _dr_income_berjalan($pdo, $pid, $rows);
        foreach ($rows as $r) $rantai[(int) $r['id']] = _dr_rantai($pdo, $pid, (int) ($r['skp_id'] ?? 0));
    } elseif ($tab === 'saya') {
        $rows = $ambil("property_id = ? AND requested_user_id = ? AND jenis <> 'draft'", [$pid, $uid]);
    } elseif ($tab === 'riwayat') {
        // Dicari dan dipotong di basis data, jadi seluruh riwayat terjangkau.
        $w = "property_id = ? AND status IN ('dihapus','batal','dipulihkan')";
        $p = [$pid];
        if ($fStatus !== '') { $w .= ' AND status = ?'; $p[] = $fStatus; }
        if ($q !== '') {
            $w .= ' AND ' . cari_sql($q, [
                'd.doc_no', 'd.client_name', unit_cari('d.master_code'), 'd.periode', 'd.pic_name', 'd.alasan', 'd.requested_by', 'd.decided_by',
                'EXISTS (SELECT 1 FROM offers o WHERE o.id = d.offer_id AND o.offer_no LIKE ?)',
                'EXISTS (SELECT 1 FROM master_clients k WHERE k.id = ' . _dr_sql_klien('d') . ' AND k.brand_name LIKE ?)',
            ], $p);
        }
        $c = $pdo->prepare('SELECT COUNT(*) FROM deletion_requests d WHERE ' . $w);
        $c->execute($p);
        $nCocok = (int) $c->fetchColumn();
        $nHal   = max(1, (int) ceil($nCocok / $perHal));
        $hal    = min($nHal, max(1, (int) getv('hal', 1)));
        $st = $pdo->prepare('SELECT d.*, (SELECT o.offer_no FROM offers o WHERE o.id = d.offer_id) AS offer_no,
                                    (SELECT k.brand_name FROM master_clients k WHERE k.id = ' . _dr_sql_klien('d') . ') AS brand_name
                               FROM deletion_requests d WHERE ' . $w . '
                              ORDER BY d.id DESC LIMIT ' . $perHal . ' OFFSET ' . (($hal - 1) * $perHal));
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($tab === 'rekap') {
        // Per PENGAJU (requested_by, selalu terisi), bukan per pic_name yang
        // boleh kosong. Sengaja terlihat semua orang. Draft yang dibuang tidak
        // dihitung: itu bukan kesalahan input.
        $rk = $pdo->prepare(
            "SELECT COALESCE(NULLIF(TRIM(requested_by),''),'(tidak tercatat)') AS pengaju,
                    COUNT(*)                                                   AS total,
                    SUM(jenis = 'dobel')                                       AS dobel,
                    SUM(jenis = 'salah_input')                                 AS salah_input,
                    SUM(jenis = 'batal')                                       AS batal,
                    SUM(jenis = 'lainnya')                                     AS lainnya,
                    SUM(status = 'dihapus')                                    AS jadi_dihapus,
                    SUM(status = 'batal')                                      AS ditolak,
                    COALESCE(SUM(CASE WHEN status = 'dihapus' THEN nilai END), 0) AS nilai_dihapus
               FROM deletion_requests
              WHERE property_id = ? AND jenis <> 'draft'
              GROUP BY pengaju
              ORDER BY total DESC, nilai_dihapus DESC"
        );
        $rk->execute([$pid]);
        $rekap = $rk->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($tab === 'atur') {
        $jq = $pdo->prepare("SELECT DISTINCT role_name FROM master_pic
                              WHERE property_id = ? AND status = 'active'
                                AND COALESCE(role_name,'') <> '' ORDER BY role_name");
        $jq->execute([$pid]);
        $jabatan = $jq->fetchAll(PDO::FETCH_COLUMN);
        $rows = $ambil("property_id = ? AND status = 'disetujui'", [$pid]);
    }

    layout('Pengajuan Hapus Data', function () use (
        $tabs, $tab, $stat, $set, $bolehPulih, $dokumen, $terpotong, $rows, $incomeKini, $rantai,
        $rekap, $jabatan, $q, $fStatus, $hal, $nHal, $nCocok, $perHal
    ) {
        $tgl = function (?string $t): string {
            $t = trim((string) $t);
            return $t !== '' ? date('d/m/y H:i', strtotime($t)) : '—';
        };
        $selDok = function (array $d) use ($q): string {
            $no    = (string) ($d['doc_no'] ?? '');
            $skp   = (int) ($d['skp_id'] ?? 0);
            // Baris dokumen yang sudah dihapus juga menyimpan offer_id asalnya,
            // jadi yang menentukan jenisnya skp_id lebih dulu.
            $offer = $skp > 0 ? 0 : (int) ($d['offer_id'] ?? 0);
            if ($no === '') {
                if ($offer > 0)   $no = 'Penawaran draft #' . $offer;
                elseif ($skp > 0) $no = 'Draft #' . $skp;
                else              $no = 'Transaksi #' . (int) ($d['transaction_id'] ?? $d['id']);
            }
            $modul = _dr_modul($d['module'] ?? null);
            $sub   = ($offer > 0 ? 'Surat Penawaran · ' : '') . ($modul !== '—' ? $modul : '');
            return '<td class="dr-dok" data-urut="' . h($no) . '"><div class="dr-no">' . h($no) . '</div>'
                 . klien_html($d['brand_name'] ?? '', $d['client_name'], $q)
                 . (trim($sub, ' ·') !== '' ? '<div class="dr-sub">' . h(trim($sub, ' ·')) . '</div>' : '') . '</td>';
        };
        $selUnit = fn(array $d): string => '<td><div class="dr-kuat">' . unit_html($d['master_code'], $q) . '</div>'
            . '<div class="dr-sub dr-rapat">' . h($d['periode'] ?: '—') . '</div></td>';
        $url = fn(array $x): string => '?' . http_build_query(array_filter(
            array_merge(['r' => 'deletion_request', 'tab' => $tab, 'status' => $fStatus, 'q' => $q], $x), fn($v) => $v !== '' && $v !== null));
        $jenisUrut = ['dobel' => 'Dobel / duplikat', 'salah_input' => 'Salah input',
                      'batal' => 'Client batal',     'lainnya' => 'Lainnya'];
        ?>
        <style>
        /* Memakai token aplikasi (--line, --ink, --muted, --primary, --r). */
        .dr-kpi { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); background:#fff;
                  border:1px solid var(--line); border-radius:14px; margin-bottom:18px }
        .dr-kpi > div { padding:16px 20px; border-left:1px solid var(--line) }
        .dr-kpi > div:first-child { border-left:0 }
        .dr-kpi span { display:block; font-size:12.5px; color:var(--muted); font-weight:600 }
        .dr-kpi b { display:block; font-size:22px; line-height:1.25; color:var(--ink); margin:4px 0 2px;
                    font-variant-numeric:tabular-nums }
        .dr-kpi small { font-size:12px; color:var(--muted) }

        .dr-tabs { display:flex; gap:4px; border-bottom:1px solid var(--line); margin-bottom:16px; overflow-x:auto }
        .dr-tabs a { display:inline-flex; align-items:center; gap:7px; padding:10px 14px; font-size:13.5px; font-weight:600;
                     color:var(--ink2); text-decoration:none; white-space:nowrap; border-bottom:2px solid transparent; margin-bottom:-1px }
        .dr-tabs a:hover { color:var(--ink) }
        .dr-tabs a:focus-visible, .dr-seg a:focus-visible, .dr-seg button:focus-visible { outline:2px solid var(--primary); outline-offset:-2px }
        .dr-tabs a.aktif { color:var(--primary); border-bottom-color:var(--primary) }
        .dr-jml { font-size:11.5px; font-weight:700; padding:1px 7px; border-radius:9px; background:#E9EEF5; color:var(--ink2) }
        .dr-jml.penting { background:#dc2626; color:#fff }

        .dr-kepala { display:flex; gap:10px 16px; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; margin-bottom:14px }
        .dr-kepala h3 { margin:0 0 3px }
        .dr-kepala p, .dr-nota { font-size:13px; line-height:1.6; color:var(--muted); margin:0; max-width:72ch }
        .dr-alat { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:12px }
        .dr-alat form { display:flex; gap:8px; flex:1 1 260px; max-width:420px }
        .dr-cari { flex:1 1 260px; max-width:420px; height:38px; padding:0 12px }
        .dr-alat select { width:auto; height:38px; padding:0 32px 0 11px }
        .dr-seg { display:inline-flex; flex-wrap:wrap; gap:2px; background:#EEF2F7; border-radius:var(--r); padding:3px }
        .dr-seg a, .dr-seg button { border:0; background:none; box-shadow:none; color:var(--ink2); font-size:12.5px; font-weight:600;
                     padding:6px 11px; border-radius:8px; text-decoration:none; cursor:pointer; min-height:0; white-space:nowrap }
        .dr-seg a:hover, .dr-seg button:hover { color:var(--ink); box-shadow:none; opacity:1 }
        .dr-seg .aktif { background:#fff; color:var(--ink); box-shadow:0 1px 2px rgba(15,22,35,.12) }

        .dr-tabel { min-width:880px }
        .dr-tabel td, .dr-tabel th { padding:11px 14px; vertical-align:top }
        .dr-tabel th { text-transform:none; letter-spacing:0; font-size:12.5px }
        .dr-tabel th[data-sort] { cursor:pointer; user-select:none }
        .dr-tabel th[data-sort]:hover { background:#EEF2F7 }
        .dr-tabel .kanan { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums }
        .dr-no { font-weight:700; color:var(--ink); font-size:13.5px; overflow-wrap:anywhere }
        .dr-dok { min-width:176px }
        .dr-kuat { font-weight:600; color:var(--ink) }
        .dr-sub { font-size:12px; color:var(--muted); line-height:1.5 }
        .dr-rapat { white-space:nowrap }
        .dr-tabel .kanan .dr-sub { white-space:normal }
        .dr-pulih { margin-top:8px }
        .dr-pulih .btn { padding:5px 10px; min-height:30px; font-size:12.5px }
        .dr-merah { color:#991b1b; font-weight:700 }
        .dr-tabel tr:has(.dr-pick:checked) td { background:#FEF5F5 }
        .dr-pick, .dr-kotak { width:16px; height:16px; margin:2px 0 0; cursor:pointer; accent-color:#dc2626 }
        .dr-pil { display:inline-block; padding:3px 9px; border-radius:9px; font-size:11.5px; font-weight:700; white-space:nowrap }
        .dr-jejak { min-width:236px; max-width:400px; font-size:12.5px; line-height:1.55 }
        .dr-jejak ul { list-style:none; margin:6px 0 0; padding:0; color:var(--muted); font-size:12px }
        .dr-jejak ul b { color:var(--ink2) }
        .dr-awas { color:#92400e; font-size:12px; font-weight:600; line-height:1.5 }

        .dr-hal { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;
                  margin-top:12px; font-size:12.5px; color:var(--muted) }
        .dr-hal nav { display:flex; gap:4px; flex-wrap:wrap }
        .dr-hal nav > * { min-width:34px; height:34px; min-height:0; padding:0 10px; display:inline-flex; align-items:center; justify-content:center;
                  border:1px solid var(--line); border-radius:8px; background:#fff; color:var(--ink2); box-shadow:none;
                  font-size:12.5px; font-weight:600; text-decoration:none }
        .dr-hal nav > a:hover, .dr-hal nav > button:hover:not(:disabled) { border-color:var(--primary); color:var(--primary); box-shadow:none; opacity:1 }
        .dr-hal nav > .aktif { background:var(--primary); border-color:var(--primary); color:#fff }
        .dr-hal nav > .mati, .dr-hal nav > button:disabled { opacity:.4; cursor:default }
        .dr-hal nav > .titik { border:0; min-width:18px; padding:0 }

        .dr-kosong { padding:34px 16px; text-align:center; color:var(--muted); font-size:13.5px }
        .dr-kosong b { display:block; color:var(--ink); font-size:14.5px; margin-bottom:3px }

        .dr-ringkas { margin-top:14px; border:1px solid var(--line); border-radius:var(--r); padding:13px 15px; font-size:13px; line-height:1.6; background:#F8FAFC }
        .dr-ringkas[hidden] { display:none }
        .dr-ringkas.ada { background:#FEF2F2; border-color:#FECACA }
        .dr-ringkas header { display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; color:var(--ink) }
        .dr-ringkas ul { margin:8px 0 0; padding-left:18px; color:var(--ink2); max-height:150px; overflow:auto }
        .dr-tautan { border:0; background:none; box-shadow:none; color:var(--primary); padding:0; min-height:0; font-size:12.5px; font-weight:700; cursor:pointer }
        .dr-tautan:hover { box-shadow:none; text-decoration:underline }

        .dr-isian { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,2fr); gap:16px; margin-top:16px }
        .dr-isian.sama { grid-template-columns:repeat(2,minmax(0,1fr)); margin-top:0 }
        .dr-kaki { display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin-top:16px }
        .dr-hapus { background:#b91c1c; box-shadow:none }
        .dr-hapus:hover { background:#991b1b; box-shadow:none }

        .dr-kartu { border:1px solid var(--line); border-radius:12px; margin-top:14px }
        .dr-kartu > header { display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:14px 16px }
        .dr-kartu > .table-wrap { border-radius:0; border-width:1px 0 }
        .dr-kartu > form { display:flex; gap:8px; flex-wrap:wrap; align-items:center; padding:12px 16px }
        .dr-kartu > form input[name=catatan] { flex:1 1 220px; max-width:360px; height:38px }

        .dr-dialog { margin:auto; border:0; border-radius:14px; padding:0; width:min(460px, calc(100vw - 32px)); color:var(--ink2);
                     box-shadow:0 24px 60px rgba(15,22,35,.28) }
        .dr-dialog::backdrop { background:rgba(15,22,35,.45) }
        .dr-dialog > div { padding:22px }
        .dr-dialog h3 { margin:0 0 8px; color:var(--ink); font-size:17px }
        .dr-dialog p { margin:0; font-size:13.5px; line-height:1.65; white-space:pre-line }
        .dr-dialog label { margin:14px 0 6px }
        .dr-dialog footer { display:flex; justify-content:flex-end; gap:8px; margin-top:20px }

        /* Empat warna kategori; legenda & tabel wajib ada karena warna bukan satu-satunya penanda. */
        .dr-graf { --dr-dobel:#2a78d6; --dr-salah_input:#eb6834; --dr-batal:#1baf7a; --dr-lainnya:#eda100; margin-bottom:18px }
        .dr-grow { display:flex; align-items:center; gap:12px; margin-bottom:9px }
        .dr-nama { width:130px; flex:none; font-size:13px; font-weight:600; color:var(--ink2); overflow:hidden; text-overflow:ellipsis; white-space:nowrap }
        .dr-lintas { flex:1; min-width:0 }
        .dr-track { display:flex; gap:2px; height:18px; border-radius:5px; overflow:hidden }
        .dr-track i { min-width:3px }
        .dr-tot { font-size:13px; font-weight:700; color:var(--ink); width:28px; text-align:right }
        .dr-legenda { display:flex; gap:16px; flex-wrap:wrap; margin-bottom:14px; font-size:12.5px }
        .dr-legenda i { width:11px; height:11px; border-radius:3px; display:inline-block; margin-right:6px }

        @media (max-width:820px) {
            .dr-kpi { grid-template-columns:repeat(2,minmax(0,1fr)) }
            .dr-kpi > div:nth-child(3) { border-left:0 }
            .dr-kpi > div:nth-child(n+3) { border-top:1px solid var(--line) }
            .dr-isian, .dr-isian.sama { grid-template-columns:1fr }
            .dr-alat form, .dr-cari { max-width:none; flex-basis:100% }
        }
        @media (max-width:768px) {
            .dr-tabel.mobile-cards, .mobile-cards .dr-dok, .mobile-cards .dr-jejak { min-width:0; max-width:none }
            /* Sel berisi beberapa baris: label di atas, isinya utuh di bawahnya. */
            .main table.dr-tabel.mobile-cards tbody td { display:block; text-align:left; white-space:normal }
            .main table.dr-tabel.mobile-cards tbody td::before { display:block; margin-bottom:2px; text-align:left }
            .main table.dr-tabel.mobile-cards tbody td:empty { display:none }
            .dr-kpi b { font-size:17px }
        }
        </style>

        <div class="dr-kpi">
            <div><span>Menunggu keputusan</span><b><?= (int) $stat['n_menunggu'] ?></b><small><?= (int) $stat['dok_menunggu'] ?> dokumen</small></div>
            <div><span>Sudah dihapus</span><b><?= (int) $stat['dok_dihapus'] ?></b><small><?= (int) $stat['dok_tolak'] ?> pengajuan ditolak</small></div>
            <div><span>Dipulihkan</span><b><?= (int) $stat['dok_pulih'] ?></b><small>dikembalikan setelah dihapus</small></div>
            <div><span>Income yang lepas</span><b><?= h(money($stat['nilai_hilang'])) ?></b><small>nilai kontrak <?= h(money($stat['kontrak_hilang'])) ?></small></div>
        </div>

        <nav class="dr-tabs" aria-label="Bagian halaman">
            <?php foreach ($tabs as $k => [$label, $n]): ?>
            <a href="?r=deletion_request&amp;tab=<?= h($k) ?>" class="<?= $k === $tab ? 'aktif' : '' ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>>
                <?= h($label) ?><?php if ($n !== null): ?><span class="dr-jml<?= $k === 'putus' && $n > 0 ? ' penting' : '' ?>"><?= (int) $n ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if ($tab === 'putus'): ?>
        <?php
        // Satu pengajuan boleh berisi beberapa dokumen dengan satu keputusan.
        $grup = [];
        foreach ($rows as $d) {
            $k = trim((string) ($d['batch_no'] ?? '')) !== '' ? 'b' . $d['batch_no'] : 'x' . $d['id'];
            $grup[$k][] = $d;
        }
        ?>
        <div class="panel">
            <div class="dr-kepala"><div>
                <h3>Menunggu keputusan Anda</h3>
                <p>Menyetujui berarti dokumen beserta penawaran dan transaksinya langsung terhapus. Keliru bisa dipulihkan dari tab Riwayat.</p>
            </div></div>
            <?php if (!$grup): ?>
            <div class="dr-kosong"><b>Tidak ada yang menunggu</b>Pengajuan baru akan muncul di sini.</div>
            <?php endif; ?>
            <?php foreach ($grup as $isi): $u = $isi[0];
                $nilaiGrup  = array_sum(array_map(fn($r) => (float) $r['nilai'], $isi));
                $incomeGrup = array_sum(array_map(fn($r) => (float) ($incomeKini[(int) $r['id']] ?? 0), $isi));
                $bayarGrup  = array_sum(array_map(fn($r) => (float) ($rantai[(int) $r['id']]['dibayar'] ?? 0), $isi));
                $nOffer     = count(array_filter($isi, fn($r) => (int) ($rantai[(int) $r['id']]['offer_id'] ?? 0) > 0));
                $nTrx       = array_sum(array_map(fn($r) => (int) ($r['skp_id'] ?? 0) > 0
                                  ? (int) ($rantai[(int) $r['id']]['n_trx'] ?? 0) : ((int) ($r['offer_id'] ?? 0) > 0 ? 0 : 1), $isi));
                $tanya = count($isi) . ' data yang diajukan'
                       . ($nOffer ? "\n+ " . $nOffer . ' Surat Penawaran asalnya' : '')
                       . ($nTrx ? "\n+ " . $nTrx . ' transaksi' : '')
                       . "\n\nIncome berkurang " . money($incomeGrup) . '.'
                       . ($bayarGrup > 0 ? "\nPERHATIAN: sudah ada pembayaran tercatat " . money($bayarGrup) . '.' : '');
            ?>
            <section class="dr-kartu">
                <header>
                    <div>
                        <div class="dr-kuat"><?= h($u['requested_by']) ?> <span class="dr-sub">&middot; <?= h($tgl($u['requested_at'])) ?> &middot; <?= count($isi) ?> data</span></div>
                        <div style="margin-top:6px;font-size:13px"><?= _dr_tanda_jenis($u['jenis'] ?? '') ?><?= h($u['alasan']) ?></div>
                    </div>
                    <div class="kanan" style="text-align:right">
                        <div class="<?= $incomeGrup > 0 ? 'dr-merah' : 'dr-kuat' ?>">Income berkurang <?= h(money($incomeGrup)) ?></div>
                        <div class="dr-sub">nilai kontrak <?= h(money($nilaiGrup)) ?></div>
                    </div>
                </header>
                <div class="table-wrap">
                    <table class="dr-tabel">
                        <thead><tr><th>Dokumen</th><th>Unit &amp; periode</th><th>Ikut terhapus</th><th>PIC</th>
                            <th class="kanan">Nilai kontrak</th><th class="kanan">Income berjalan</th></tr></thead>
                        <tbody>
                        <?php foreach ($isi as $d): $inc = (float) ($incomeKini[(int) $d['id']] ?? 0); $rt = $rantai[(int) $d['id']] ?? []; ?>
                            <tr>
                                <?= $selDok($d) ?>
                                <?= $selUnit($d) ?>
                                <td><?= h(_dr_rantai_teks($rt) ?: '—') ?>
                                    <?php if ((float) ($rt['dibayar'] ?? 0) > 0): ?><div class="dr-awas">Sudah dibayar <?= h(money($rt['dibayar'])) ?></div><?php endif; ?>
                                    <?php if ((int) ($rt['kontrak'] ?? 0) > 0): ?><div class="dr-awas">Ada permintaan kontrak ke Legal</div><?php endif; ?></td>
                                <td><?= h($d['pic_name'] ?: '—') ?></td>
                                <td class="kanan"><?= h(money($d['nilai'])) ?></td>
                                <td class="kanan"><?= $inc > 0 ? '<span class="dr-merah">' . h(money($inc)) . '</span>' : '<span class="dr-sub">belum masuk</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <form method="post" action="?r=deletion_request_decide">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                    <input name="catatan" placeholder="Catatan (opsional)" aria-label="Catatan keputusan">
                    <button type="submit" name="putusan" value="tolak" class="btn light"
                            data-judul="Tolak pengajuan ini?" data-isi="Datanya tidak jadi dihapus." data-ya="Tolak">Tolak</button>
                    <button type="submit" name="putusan" value="setuju" class="btn dr-hapus"
                            data-judul="Setujui dan hapus sekarang?" data-isi="<?= h($tanya) ?>" data-ya="Setujui &amp; hapus" data-bahaya="1">Setujui &amp; hapus</button>
                </form>
            </section>
            <?php endforeach; ?>
        </div>

        <?php elseif ($tab === 'ajukan'): ?>
        <div class="panel">
            <div class="dr-kepala"><div>
                <h3>Ajukan penghapusan</h3>
                <p>Cukup pilih satu dokumennya. Surat Penawaran dan transaksi yang terkait ikut terhapus, jadi penawaran baru bisa langsung dibuat setelah disetujui.</p>
            </div></div>
            <?php if (!$dokumen): ?>
            <div class="dr-kosong"><b>Tidak ada data yang bisa diajukan</b>Yang sedang diajukan atau sudah dihapus tidak muncul di sini.</div>
            <?php else:
                $namaGrup = ['dok' => 'SKP / SKS / FU', 'penawaran' => 'Penawaran', 'cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];
                $jmlGrup  = array_count_values(array_map(fn($x) => (string) $x['grup'], $dokumen)); ?>
            <form method="post" action="?r=deletion_request_save" id="dr-form">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <div class="dr-alat">
                    <input class="dr-cari" type="search" data-cari placeholder="Cari nomor, client, atau unit" aria-label="Cari data">
                    <div class="dr-seg" data-saring role="group" aria-label="Golongan data">
                        <button type="button" class="aktif" data-nilai="">Semua <?= count($dokumen) ?></button>
                        <?php foreach ($namaGrup as $k => $label): if (empty($jmlGrup[$k])) continue; ?>
                        <button type="button" data-nilai="<?= h($k) ?>"<?= isset(['cl'=>1,'media'=>1,'gudang'=>1][$k]) ? ' title="Transaksi yang belum punya SKP/SKS"' : '' ?>><?= h($label) ?> <?= (int) $jmlGrup[$k] ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if ($terpotong): ?>
                <p class="dr-awas" style="margin:0 0 10px">Daftar terlalu panjang: <?= h(implode(', ', array_map(fn($k) => $namaGrup[$k] ?? $k, array_keys($terpotong)))) ?> hanya menampilkan 1.000 data terbaru.</p>
                <?php endif; ?>
                <div class="table-wrap" data-dr-tabel data-per="12">
                    <table class="dr-tabel">
                        <thead><tr>
                            <th style="width:40px"><input type="checkbox" id="dr-semua" class="dr-kotak" aria-label="Pilih semua di halaman ini" title="Pilih semua di halaman ini"></th>
                            <th data-sort="text">Dokumen <span class="dr-arr"></span></th>
                            <th data-sort="text">Unit &amp; periode <span class="dr-arr"></span></th>
                            <th>Ikut terhapus</th>
                            <th data-sort="num" class="kanan">Nilai kontrak <span class="dr-arr"></span></th>
                            <th data-sort="num" class="kanan">Income berjalan <span class="dr-arr"></span></th>
                            <th data-sort="text">Status <span class="dr-arr"></span></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($dokumen as $d):
                            $inc  = (float) ($d['income_aktif'] ?? 0);
                            $jb   = (string) $d['jenis_baris'];
                            $nama = match ($jb) {
                                'trx'   => 'Transaksi #' . (int) $d['trx_id'],
                                'offer' => $d['skp_no'] ?: 'Penawaran draft #' . (int) $d['id'],
                                default => $d['skp_no'] ?: _dr_jenis($d['doc_type']) . ' draft #' . (int) $d['id'],
                            };
                            $rt      = $jb === 'dok' ? _dr_rantai_teks($d) : '';
                            $dibayar = (float) ($d['dibayar'] ?? 0);
                            $periode = ($d['start_date'] && $d['end_date'])
                                ? date('d/m/y', strtotime($d['start_date'])) . ' – ' . date('d/m/y', strtotime($d['end_date'])) : '—'; ?>
                            <tr data-saring-nilai="<?= h((string) $d['grup']) ?>">
                                <td><input type="checkbox" name="pilih[]" value="<?= h((string) $d['kunci']) ?>" class="dr-pick"
                                           aria-label="Pilih <?= h($nama) ?>" data-nama="<?= h($nama) ?>" data-rantai="<?= h($rt) ?>"
                                           data-nilai="<?= (float) $d['total_amount'] ?>" data-income="<?= $inc ?>" data-dibayar="<?= $dibayar ?>"></td>
                                <td class="dr-dok" data-urut="<?= h($nama) ?>">
                                    <div class="dr-no"><?= h($nama) ?></div>
                                    <?= klien_html($d['brand_name'] ?? '', $d['client_name']) ?>
                                    <div class="dr-sub"><?= $jb === 'offer' ? 'Surat Penawaran · ' : '' ?><?= h(_dr_modul($d['module'] ?? null)) ?></div></td>
                                <td data-urut="<?= h((string) $d['start_date']) ?>">
                                    <div class="dr-kuat"><?= unit_html($d['master_code']) ?></div>
                                    <div class="dr-sub dr-rapat"><?= h($periode) ?></div></td>
                                <td><?= $rt !== '' ? h($rt) : '<span class="dr-sub">—</span>' ?>
                                    <?php if (!empty($d['skp_dihapus'])): ?><div class="dr-sub">SKP-nya sudah dihapus</div><?php endif; ?>
                                    <?php if ($dibayar > 0): ?><div class="dr-awas">Sudah dibayar <?= h(money($dibayar)) ?></div><?php endif; ?></td>
                                <td class="kanan" data-urut="<?= (float) $d['total_amount'] ?>"><?= h(money($d['total_amount'])) ?></td>
                                <td class="kanan" data-urut="<?= $inc ?>"><?= $inc > 0 ? '<span class="dr-merah">' . h(money($inc)) . '</span>' : '<span class="dr-sub">belum masuk</span>' ?></td>
                                <td><?= _dr_badge_skp((string) $d['status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div id="dr-ringkas" class="dr-ringkas" aria-live="polite" hidden></div>

                <div class="dr-isian">
                    <div>
                        <label for="dr-jenis">Jenis alasan <span style="color:#b91c1c">*</span></label>
                        <select name="jenis" id="dr-jenis" required>
                            <?php foreach (_dr_jenis_alasan() as $k => $v): ?><option value="<?= h($k) ?>"><?= h($v) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="dr-alasan">Alasan dihapus <span style="color:#b91c1c">*</span></label>
                        <textarea name="alasan" id="dr-alasan" rows="3" required placeholder="Contoh: salah input tanggal sewa, akan dibuat penawaran baru."></textarea>
                    </div>
                </div>
                <div class="dr-kaki">
                    <button type="submit" id="dr-kirim" data-judul="Kirim pengajuan hapus?" data-ya="Kirim pengajuan">Kirim pengajuan</button>
                    <span class="dr-nota">Diputuskan oleh <strong><?= h($set['role_name'] ?: 'belum disetel') ?><?= $set['pic_name'] ? ' — ' . h($set['pic_name']) : '' ?></strong>. Data belum terhapus sampai disetujui.</span>
                </div>
            </form>
            <?php endif; ?>
        </div>

        <?php elseif ($tab === 'saya'): ?>
        <div class="panel">
            <div class="dr-kepala"><h3>Pengajuan saya</h3></div>
            <?php if (!$rows): ?>
            <div class="dr-kosong"><b>Belum ada pengajuan</b>Yang Anda ajukan akan tercatat di sini beserta keputusannya.</div>
            <?php else: ?>
            <div class="dr-alat"><input class="dr-cari" type="search" data-cari placeholder="Cari dokumen atau alasan" aria-label="Cari pengajuan"></div>
            <div class="table-wrap" data-dr-tabel data-per="10">
                <table class="dr-tabel">
                    <thead><tr>
                        <th data-sort="text">Dokumen <span class="dr-arr"></span></th><th>Unit &amp; periode</th>
                        <th data-sort="num" class="kanan">Nilai <span class="dr-arr"></span></th>
                        <th data-sort="text">Status <span class="dr-arr"></span></th>
                        <th data-sort="text">Diajukan <span class="dr-arr"></span></th><th>Alasan</th><th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $d): ?>
                        <tr>
                            <?= $selDok($d) ?>
                            <?= $selUnit($d) ?>
                            <td class="kanan" data-urut="<?= (float) $d['nilai'] ?>"><?= h(money($d['nilai'])) ?></td>
                            <td><?= _dr_badge($d['status']) ?></td>
                            <td class="dr-rapat" data-urut="<?= h((string) $d['requested_at']) ?>"><?= h($tgl($d['requested_at'])) ?></td>
                            <td class="dr-jejak"><?= _dr_tanda_jenis($d['jenis'] ?? '') ?><?= h($d['alasan']) ?>
                                <?php if ($d['decision_note']): ?><ul><li>Catatan pemutus: <b><?= h($d['decision_note']) ?></b></li></ul><?php endif; ?></td>
                            <td><?php if ($d['status'] === 'menunggu'):
                                    $wa = rawurlencode('Mohon bantu putuskan pengajuan penghapusan data di CLARA.' . "\n\n"
                                        . 'Dokumen: ' . ($d['doc_no'] ?: 'draft #' . $d['skp_id']) . "\n"
                                        . 'Client: ' . klien_teks($d['brand_name'] ?? '', $d['client_name']) . "\n"
                                        . 'Nilai: ' . money($d['nilai']) . "\n"
                                        . 'Alasan: ' . $d['alasan'] . "\n\n"
                                        . 'Buka menu Pengajuan Hapus Data di CLARA. Terima kasih.'); ?>
                                <a class="btn light" target="_blank" rel="noopener" href="https://wa.me/?text=<?= $wa ?>">Ingatkan via WA</a>
                                <?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <?php elseif ($tab === 'riwayat'): ?>
        <div class="panel">
            <div class="dr-kepala"><div>
                <h3>Riwayat</h3>
                <p>Semua yang sudah dihapus, ditolak, atau dipulihkan. Jejaknya tidak pernah dibuang.</p>
            </div></div>
            <div class="dr-alat">
                <form method="get" role="search">
                    <input type="hidden" name="r" value="deletion_request"><input type="hidden" name="tab" value="riwayat">
                    <?php if ($fStatus !== ''): ?><input type="hidden" name="status" value="<?= h($fStatus) ?>"><?php endif; ?>
                    <input class="dr-cari" type="search" name="q" value="<?= h($q) ?>" placeholder="Cari dokumen, client, PIC, alasan" aria-label="Cari riwayat">
                    <button type="submit" class="btn light">Cari</button>
                </form>
                <div class="dr-seg" role="group" aria-label="Status">
                    <?php foreach (['' => 'Semua', 'dihapus' => 'Dihapus', 'batal' => 'Ditolak', 'dipulihkan' => 'Dipulihkan'] as $k => $label): ?>
                    <a href="<?= h($url(['status' => $k])) ?>" class="<?= $fStatus === $k ? 'aktif' : '' ?>"<?= $fStatus === $k ? ' aria-current="true"' : '' ?>><?= h($label) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if (!$rows): ?>
            <div class="dr-kosong"><b><?= $q !== '' || $fStatus !== '' ? 'Tidak ada yang cocok' : 'Riwayat masih kosong' ?></b>
                <?php if ($q !== '' || $fStatus !== ''): ?><a href="?r=deletion_request&amp;tab=riwayat">Tampilkan semua riwayat</a><?php endif; ?></div>
            <?php else: ?>
            <div class="table-wrap">
                <table class="dr-tabel">
                    <thead><tr><th>Dokumen</th><th>Unit &amp; periode</th><th class="kanan">Nilai</th><th>PIC</th><th>Status</th><th>Jejak</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $d): $ikutOffer = (int) ($d['skp_id'] ?? 0) > 0 && (int) ($d['offer_id'] ?? 0) > 0; ?>
                        <tr>
                            <?= $selDok($d) ?>
                            <?= $selUnit($d) ?>
                            <td class="kanan"><div class="dr-kuat"><?= h(money($d['nilai'])) ?></div>
                                <?php if ($d['executed_by']): ?><div class="dr-sub"><?= (float) $d['rupiah_dilepas'] > 0
                                    ? 'income lepas ' . h(money($d['rupiah_dilepas'])) : 'belum masuk income' ?></div><?php endif; ?></td>
                            <td><?= h($d['pic_name'] ?: '—') ?></td>
                            <td><?= _dr_badge($d['status']) ?>
                                <?php if ($bolehPulih && $d['status'] === 'dihapus'): ?>
                                <form method="post" action="?r=deletion_request_restore" class="dr-pulih">
                                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                                    <input type="hidden" name="catatan" value="">
                                    <button type="submit" class="btn light" data-judul="Pulihkan data ini?" data-ya="Pulihkan" data-catatan="Alasan dipulihkan (opsional)"
                                            data-isi="<?= h(($d['doc_no'] ?: 'Data ini') . ($ikutOffer ? ' beserta Surat Penawarannya' : '') . " kembali aktif.\n\nKalau penggantinya sudah dibuat, memulihkan akan membuat datanya dobel.") ?>">Pulihkan</button>
                                </form>
                                <?php endif; ?></td>
                            <td class="dr-jejak">
                                <?= _dr_tanda_jenis($d['jenis'] ?? '') ?><?= h($d['alasan']) ?>
                                <ul>
                                    <?php if (($d['jenis'] ?? '') !== 'draft'): ?><li>Diajukan <b><?= h($d['requested_by']) ?></b> &middot; <?= h($tgl($d['requested_at'])) ?></li><?php endif; ?>
                                    <?php if ($d['decided_by']): ?>
                                    <li><?= $d['status'] === 'batal' ? 'Ditolak' : 'Disetujui' ?> <b><?= h($d['decided_by']) ?></b> &middot; <?= h($tgl($d['decided_at'])) ?><?= $d['decision_note'] ? ' &middot; ' . h($d['decision_note']) : '' ?></li>
                                    <?php endif; ?>
                                    <?php if ($d['executed_by'] && ($d['executed_by'] !== $d['decided_by'] || substr((string) $d['executed_at'], 0, 16) !== substr((string) $d['decided_at'], 0, 16))): ?>
                                    <li>Dihapus <b><?= h($d['executed_by']) ?></b> &middot; <?= h($tgl($d['executed_at'])) ?></li>
                                    <?php endif; ?>
                                    <?php if ($ikutOffer): ?><li>Termasuk penawaran <b><?= h($d['offer_no'] ?: 'draft #' . (int) $d['offer_id']) ?></b></li><?php endif; ?>
                                    <?php if (!empty($d['restored_by'])): ?>
                                    <li>Dipulihkan <b><?= h($d['restored_by']) ?></b> &middot; <?= h($tgl($d['restored_at'])) ?>
                                        &middot; <?= (float) ($d['rupiah_pulih'] ?? 0) > 0 ? 'income kembali ' . h(money($d['rupiah_pulih'])) : 'tidak ada income yang kembali' ?>
                                        <?= !empty($d['restore_note']) ? '&middot; ' . h($d['restore_note']) : '' ?></li>
                                    <?php endif; ?>
                                </ul>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="dr-hal">
                <span><?= ($hal - 1) * $perHal + 1 ?>–<?= min($nCocok, $hal * $perHal) ?> dari <?= $nCocok ?> data</span>
                <?php if ($nHal > 1): ?>
                <nav aria-label="Halaman riwayat">
                    <?php if ($hal > 1): ?><a href="<?= h($url(['hal' => $hal - 1])) ?>">Sebelumnya</a><?php else: ?><span class="mati">Sebelumnya</span><?php endif; ?>
                    <?php $lalu = 0; for ($i = 1; $i <= $nHal; $i++):
                        if ($i !== 1 && $i !== $nHal && abs($i - $hal) > 1) continue;
                        if ($lalu && $i - $lalu > 1): ?><span class="titik">…</span><?php endif; $lalu = $i; ?>
                    <?php if ($i === $hal): ?><span class="aktif" aria-current="page"><?= $i ?></span><?php else: ?><a href="<?= h($url(['hal' => $i])) ?>"><?= $i ?></a><?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($hal < $nHal): ?><a href="<?= h($url(['hal' => $hal + 1])) ?>">Berikutnya</a><?php else: ?><span class="mati">Berikutnya</span><?php endif; ?>
                </nav>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php elseif ($tab === 'rekap'): ?>
        <div class="panel">
            <div class="dr-kepala"><div>
                <h3>Siapa yang paling sering mengajukan hapus</h3>
                <p>Dihitung dari jenis alasan yang dipilih saat mengajukan. Terlihat oleh semua orang.</p>
            </div></div>
            <?php if (!$rekap): ?>
            <div class="dr-kosong"><b>Belum ada pengajuan</b></div>
            <?php else: $maks = max(1, (int) $rekap[0]['total']); ?>
            <div class="dr-graf">
                <div class="dr-legenda"><?php foreach ($jenisUrut as $k => $label): ?><span><i style="background:var(--dr-<?= h($k) ?>)"></i><?= h($label) ?></span><?php endforeach; ?></div>
                <?php foreach (array_slice($rekap, 0, 8) as $r): ?>
                <div class="dr-grow">
                    <div class="dr-nama" title="<?= h($r['pengaju']) ?>"><?= h($r['pengaju']) ?></div>
                    <div class="dr-lintas"><div class="dr-track" style="width:<?= round((int) $r['total'] / $maks * 100, 1) ?>%">
                        <?php foreach ($jenisUrut as $k => $label): $n = (int) $r[$k]; if (!$n) continue; ?>
                        <i style="flex:<?= $n ?>;background:var(--dr-<?= h($k) ?>)" title="<?= h($label) ?>: <?= $n ?>"></i>
                        <?php endforeach; ?>
                    </div></div>
                    <div class="dr-tot"><?= (int) $r['total'] ?></div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="table-wrap" data-dr-tabel data-per="15">
                <table class="dr-tabel">
                    <thead><tr><th data-sort="text">Pengaju <span class="dr-arr"></span></th>
                        <?php foreach (array_merge(array_values($jenisUrut), ['Total', 'Jadi dihapus', 'Ditolak', 'Nilai kontrak dihapus']) as $label): ?>
                        <th data-sort="num" class="kanan"><?= h($label) ?> <span class="dr-arr"></span></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($rekap as $r): ?>
                        <tr><td class="dr-kuat"><?= h($r['pengaju']) ?></td>
                            <?php foreach (['dobel','salah_input','batal','lainnya','total','jadi_dihapus','ditolak'] as $k): ?><td class="kanan"><?= (int) $r[$k] ?></td><?php endforeach; ?>
                            <td class="kanan" data-urut="<?= (float) $r['nilai_dihapus'] ?>"><?= h(money($r['nilai_dihapus'])) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <?php elseif ($tab === 'atur'): ?>
        <div class="panel">
            <div class="dr-kepala"><h3>Siapa yang memutuskan</h3></div>
            <form method="post" action="?r=deletion_approver_save">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <div class="dr-isian sama">
                    <div>
                        <label for="dr-role">Jabatan pemutus</label>
                        <select name="role_name" id="dr-role" required>
                            <?php foreach ($jabatan as $j): ?><option value="<?= h($j) ?>" <?= ($set['role_name'] ?? '') === $j ? 'selected' : '' ?>><?= h($j) ?></option><?php endforeach; ?>
                            <?php if (($set['role_name'] ?? '') !== '' && !in_array($set['role_name'], $jabatan, true)): ?>
                            <option value="<?= h($set['role_name']) ?>" selected><?= h($set['role_name']) ?> &mdash; tidak ada di Master PIC aktif</option>
                            <?php endif; ?>
                        </select>
                        <span class="help">Tidak perlu diubah saat orangnya berganti.</span>
                    </div>
                    <div>
                        <label for="dr-orang">Khusus orang <span class="muted">(opsional)</span></label>
                        <input name="pic_name" id="dr-orang" value="<?= h($set['pic_name'] ?? '') ?>" placeholder="Kosongkan = semua yang berjabatan itu">
                    </div>
                </div>
                <div class="dr-kaki"><button type="submit">Simpan pemutus</button></div>
            </form>
        </div>
        <?php if ($rows): /* status 'disetujui' tidak terbit lagi; hanya sisa alur lama */ ?>
        <div class="panel">
            <div class="dr-kepala"><div><h3>Sisa pengajuan alur lama</h3><p>Sudah disetujui, tetapi belum pernah dijalankan.</p></div></div>
            <div class="table-wrap"><table class="dr-tabel">
                <thead><tr><th>Dokumen</th><th>Unit &amp; periode</th><th class="kanan">Nilai</th><th>Alasan</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $d): ?>
                    <tr><?= $selDok($d) ?><?= $selUnit($d) ?><td class="kanan"><?= h(money($d['nilai'])) ?></td>
                        <td class="dr-jejak"><?= _dr_tanda_jenis($d['jenis'] ?? '') ?><?= h($d['alasan']) ?></td>
                        <td><form method="post" action="?r=deletion_request_execute">
                            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                            <button type="submit" class="btn dr-hapus" data-judul="Hapus data ini sekarang?" data-isi="Penawaran dan transaksinya ikut terhapus. Masih bisa dipulihkan dari Riwayat." data-ya="Hapus" data-bahaya="1">Hapus</button>
                        </form></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <dialog class="dr-dialog" id="dr-dialog" aria-labelledby="dr-dj"><div>
            <h3 id="dr-dj"></h3><p id="dr-di"></p>
            <div id="dr-dc" hidden><label for="dr-dcat"></label><input id="dr-dcat"></div>
            <footer><button type="button" class="btn light" id="dr-tidak">Batal</button><button type="button" id="dr-ya"></button></footer>
        </div></dialog>

        <script>
        (function () {
            /* Tabel: cari, saring golongan, urut kolom, dan halaman. Baris yang
               dicentang tetap terkirim walau berada di halaman lain. */
            function pasang(wrap) {
                var tbl = wrap.querySelector('table'), tbody = tbl.tBodies[0];
                var baris = Array.prototype.slice.call(tbody.rows), per = parseInt(wrap.dataset.per, 10) || 10;
                var panel = wrap.closest('.panel'), cari = panel.querySelector('[data-cari]'), seg = panel.querySelector('[data-saring]');
                var hal = 1, gol = '';
                // Kode unit dan lokasi paket yang diringkas ada di title, ikut dicari.
                var teks = new Map(baris.map(function (r) {
                    var t = r.textContent;
                    r.querySelectorAll('.unit [title]').forEach(function (e) { t += ' ' + e.title; });
                    return [r, t.toLowerCase()];
                }));
                var kaki = document.createElement('div'); kaki.className = 'dr-hal'; wrap.after(kaki);

                function tombol(nav, label, ke, opsi) {
                    var b = document.createElement('button'); b.type = 'button'; b.textContent = label;
                    if (opsi.aktif) { b.className = 'aktif'; b.setAttribute('aria-current', 'page'); }
                    b.disabled = !!opsi.mati;
                    b.onclick = function () { hal = ke; gambar(); };
                    nav.appendChild(b);
                }
                function gambar() {
                    var kata = cari ? cari.value.toLowerCase().trim() : '';
                    var cocok = baris.filter(function (r) {
                        return (!gol || r.dataset.saringNilai === gol) && (!kata || teks.get(r).indexOf(kata) !== -1);
                    });
                    var n = Math.max(1, Math.ceil(cocok.length / per)); hal = Math.min(hal, n);
                    var awal = (hal - 1) * per, tampil = new Set(cocok.slice(awal, awal + per));
                    baris.forEach(function (r) { r.style.display = tampil.has(r) ? '' : 'none'; });
                    kaki.innerHTML = '';
                    var info = document.createElement('span');
                    info.textContent = cocok.length ? (awal + 1) + '–' + Math.min(cocok.length, awal + per) + ' dari ' + cocok.length + ' data' : 'Tidak ada data yang cocok';
                    kaki.appendChild(info);
                    if (n > 1) {
                        var nav = document.createElement('nav'); nav.setAttribute('aria-label', 'Halaman');
                        tombol(nav, 'Sebelumnya', hal - 1, { mati: hal === 1 });
                        for (var i = 1, lalu = 0; i <= n; i++) {
                            if (i !== 1 && i !== n && Math.abs(i - hal) > 1) continue;
                            if (lalu && i - lalu > 1) { var t = document.createElement('span'); t.className = 'titik'; t.textContent = '…'; nav.appendChild(t); }
                            tombol(nav, String(i), i, { aktif: i === hal }); lalu = i;
                        }
                        tombol(nav, 'Berikutnya', hal + 1, { mati: hal === n });
                        kaki.appendChild(nav);
                    }
                    var s = wrap.querySelector('#dr-semua'); if (s) s.checked = false;
                }
                if (cari) {
                    cari.addEventListener('input', function () { hal = 1; gambar(); });
                    // Enter di kotak cari jangan sampai mengirim pengajuan.
                    cari.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
                }
                if (seg) seg.addEventListener('click', function (e) {
                    var b = e.target.closest('button'); if (!b) return;
                    seg.querySelectorAll('button').forEach(function (x) { x.classList.toggle('aktif', x === b); });
                    gol = b.dataset.nilai; hal = 1; gambar();
                });
                tbl.querySelectorAll('th[data-sort]').forEach(function (th) {
                    th.addEventListener('click', function () {
                        var i = th.cellIndex, num = th.dataset.sort === 'num', k = th.dataset.arah === 'naik' ? -1 : 1;
                        function v(r) { var c = r.cells[i], x = c.getAttribute('data-urut'); if (x === null) x = c.textContent.trim(); return num ? parseFloat(x) || 0 : x; }
                        baris.sort(function (a, b) { return (num ? v(a) - v(b) : v(a).localeCompare(v(b), 'id', { numeric: true })) * k; });
                        baris.forEach(function (r) { tbody.appendChild(r); });
                        tbl.querySelectorAll('th[data-sort]').forEach(function (o) { delete o.dataset.arah; o.querySelector('.dr-arr').textContent = ''; });
                        th.dataset.arah = k === 1 ? 'naik' : 'turun'; th.querySelector('.dr-arr').textContent = k === 1 ? '▲' : '▼';
                        hal = 1; gambar();
                    });
                });
                gambar();
            }
            document.querySelectorAll('[data-dr-tabel]').forEach(pasang);

            /* Ringkasan pilihan: menyebut apa saja yang ikut terhapus. */
            var pick = document.querySelectorAll('.dr-pick'), ring = document.getElementById('dr-ringkas'),
                kirim = document.getElementById('dr-kirim'), semua = document.getElementById('dr-semua');
            function rp(n) { return 'Rp ' + n.toLocaleString('id-ID'); }
            function hitung() {
                var x = { n: 0, jml: 0, inc: 0, bayar: 0 }, ul = document.createElement('ul');
                pick.forEach(function (c) {
                    if (!c.checked) return;
                    x.n++; x.jml += +c.dataset.nilai; x.inc += +c.dataset.income; x.bayar += +c.dataset.dibayar;
                    var li = document.createElement('li');
                    li.textContent = c.dataset.nama + (c.dataset.rantai ? ' + ' + c.dataset.rantai : '');
                    ul.appendChild(li);
                });
                ring.hidden = !x.n; ring.innerHTML = '';
                x.teks = 'Nilai kontrak ' + rp(x.jml) + ', ' + (x.inc > 0 ? 'income berkurang ' + rp(x.inc) : 'tidak ada income yang berkurang') + '.'
                       + (x.bayar > 0 ? '\nPERHATIAN: sudah ada pembayaran tercatat ' + rp(x.bayar) + '.' : '');
                if (x.n) {
                    var h = document.createElement('header'), b = document.createElement('div'), t = document.createElement('button');
                    b.innerHTML = '<strong>' + x.n + ' data dipilih</strong><br>'; b.append(x.teks); b.style.whiteSpace = 'pre-line';
                    t.type = 'button'; t.className = 'dr-tautan'; t.textContent = 'Kosongkan pilihan';
                    t.onclick = function () { pick.forEach(function (c) { c.checked = false; }); if (semua) semua.checked = false; hitung(); };
                    h.append(b, t); ring.append(h, ul);
                    ring.classList.toggle('ada', x.inc > 0 || x.bayar > 0);
                }
                return x;
            }
            if (ring) {
                pick.forEach(function (c) { c.addEventListener('change', hitung); });
                semua.addEventListener('change', function () {
                    pick.forEach(function (c) { if (c.closest('tr').style.display !== 'none') c.checked = semua.checked; });
                    hitung();
                });
                hitung();
            }

            /* Satu dialog konfirmasi untuk semua tindakan. */
            var dlg = document.getElementById('dr-dialog'), ya = document.getElementById('dr-ya'), wc = document.getElementById('dr-dc'),
                ic = document.getElementById('dr-dcat'), form = null, tekan = null;
            document.addEventListener('submit', function (e) {
                var b = e.submitter;
                if (!b || !b.dataset.judul) return;
                if (e.target.dataset.ok) { delete e.target.dataset.ok; return; }
                e.preventDefault();
                var isi = b.dataset.isi || '', judul = b.dataset.judul, bisa = true;
                if (b === kirim) {
                    var x = hitung(); bisa = x.n > 0;
                    if (bisa) isi = x.n + ' data beserta penawaran dan transaksi terkaitnya.\n' + x.teks + '\n\nData belum dihapus sampai disetujui pemutus.';
                    else { judul = 'Belum ada data yang dipilih'; isi = 'Centang dulu data yang mau dihapus.'; }
                }
                form = e.target; tekan = b;
                document.getElementById('dr-dj').textContent = judul;
                document.getElementById('dr-di').textContent = isi;
                ya.textContent = b.dataset.ya; ya.hidden = !bisa; ya.className = b.dataset.bahaya ? 'btn dr-hapus' : '';
                document.getElementById('dr-tidak').textContent = bisa ? 'Batal' : 'Tutup';
                wc.hidden = !b.dataset.catatan; ic.value = ''; wc.querySelector('label').textContent = b.dataset.catatan || '';
                dlg.showModal();
            });
            document.getElementById('dr-tidak').onclick = function () { dlg.close(); };
            ya.onclick = function () {
                if (tekan.dataset.catatan) form.querySelector('[name=catatan]').value = ic.value;
                form.dataset.ok = '1'; dlg.close(); form.requestSubmit(tekan);
            };
        })();
        </script>
        <?php
    });
}

// ─── Tindakan ───────────────────────────────────────────────────────────────

/**
 * Nomor batch untuk satu pengajuan berisi beberapa dokumen.
 *
 * Dipakai supaya pemutus memutuskan sekali untuk seluruh dokumen yang diajukan
 * bersamaan, sementara barisnya tetap satu per dokumen — rekap per PIC
 * menghitung dokumen, bukan pengajuan, jadi barisnya tidak boleh digabung.
 */
function _dr_batch_baru(): string
{
    return date('ymdHis') . substr((string) random_int(10, 99), 0, 2);
}

/** PIC mengirim pengajuan — boleh beberapa dokumen sekaligus. */
function deletion_request_save(PDO $pdo): void
{
    require_permission('request_delete');
    verify_csrf();
    $pid    = current_property_id();
    $alasan = trim((string) post('alasan'));
    $jenis  = array_key_exists((string) post('jenis'), _dr_jenis_alasan()) ? (string) post('jenis') : 'lainnya';
    $uname  = clara_pelaku();

    // pilih[] berisi kunci "s:<id dokumen>" atau "t:<id transaksi>" — satu daftar
    // untuk dua jenis baris. skp_id[] lama tetap diterima supaya tautan atau
    // halaman yang belum dimuat ulang tidak mendadak berhenti bekerja.
    $minta = $_POST['pilih'] ?? [];
    if (!is_array($minta)) $minta = [$minta];
    foreach ((array) ($_POST['skp_id'] ?? []) as $lamaId) {
        if ((int) $lamaId > 0) $minta[] = 's:' . (int) $lamaId;
    }
    $minta = array_values(array_unique(array_filter(array_map('strval', $minta))));

    if ($alasan === '') { flash('Alasan penghapusan wajib diisi.'); redirect_to('deletion_request'); }
    if (!$minta)        { flash('Pilih dulu data yang mau dihapus.'); redirect_to('deletion_request'); }

    // Dokumennya harus benar-benar boleh diajukan orang ini. Diperiksa ulang di
    // sini, bukan percaya isian formulir — isian formulir bisa diubah.
    $boleh = [];
    foreach (_dr_dokumen_saya($pdo, $pid) as $d) $boleh[(string) $d['kunci']] = $d;

    $sah = $tolak = [];
    foreach ($minta as $kunci) {
        if (isset($boleh[$kunci])) $sah[] = $boleh[$kunci];
        else                       $tolak[] = $kunci;
    }
    if (!$sah) {
        flash('Data itu tidak bisa Anda ajukan — bukan milik Anda, atau pengajuannya sudah ada.');
        redirect_to('deletion_request');
    }

    // Nomor batch hanya diberikan bila memang lebih dari satu dokumen; pengajuan
    // tunggal tetap tanpa batch, sama seperti baris-baris sebelumnya.
    $batch = count($sah) > 1 ? _dr_batch_baru() : null;

    $ins = $pdo->prepare('INSERT INTO deletion_requests
        (property_id, skp_id, transaction_id, offer_id, doc_no, doc_type, module, client_name, master_code,
         periode, nilai, pic_name, alasan, jenis, status, batch_no, requested_by, requested_user_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'menunggu\',?,?,?)');

    $ids = [];
    $nilaiTotal = 0.0;
    foreach ($sah as $dok) {
        $periode = ($dok['start_date'] ?? '') && ($dok['end_date'] ?? '')
            ? date('d/m/Y', strtotime($dok['start_date'])) . ' s/d ' . date('d/m/Y', strtotime($dok['end_date']))
            : '';
        // Tiga jenis baris, tiga kolom penunjuk yang berbeda — dan hanya SATU
        // yang boleh terisi. Dulu id baris selalu ditulis ke skp_id; untuk
        // penawaran itu akan menunjuk dokumen SKP milik orang lain yang
        // kebetulan ber-id sama.
        $jenisBaris = (string) ($dok['jenis_baris'] ?? 'dok');
        $trxOnly    = $jenisBaris === 'trx';
        $offerOnly  = $jenisBaris === 'offer';
        $noDok = match ($jenisBaris) {
            'trx'   => 'Transaksi #' . (int) $dok['trx_id'],
            default => ($dok['skp_no'] ?: null),
        };
        $ins->execute([
            $pid,
            ($trxOnly || $offerOnly) ? null : (int) $dok['id'],
            $dok['transaction_id'] ?: null,
            $offerOnly ? (int) $dok['id'] : null,
            $noDok,
            $dok['doc_type'] ?: null, $dok['module'] ?: null,
            $dok['client_name'] ?: null, $dok['master_code'] ?: null,
            $periode, (float) ($dok['total_amount'] ?? 0), $dok['pic_name'] ?: null,
            // Mengajukan penghapusan melekat pada PEMILIK datanya. Bila operator
            // yang mengirimkannya atas nama PIC, yang tercatat tetap PIC itu;
            // siapa yang menekan tombolnya tersimpan di audit_logs.
            $alasan, $jenis, $batch,
            clara_pelaku('system', null, (string) (($dok['pic_name'] ?? '') ?: ($dok['created_by'] ?? ''))),
            (int) ($_SESSION['user']['id'] ?? 0),
        ]);
        $ids[] = (int) $pdo->lastInsertId();
        $nilaiTotal += (float) ($dok['total_amount'] ?? 0);
    }
    audit($pdo, 'create', 'deletion_requests', implode(',', $ids),
        ['dokumen' => count($ids), 'batch_no' => $batch, 'alasan' => $alasan, 'nilai' => $nilaiTotal]);

    $set = _dr_pemutus($pdo, $pid);
    $pesan = count($ids) === 1
        ? 'Pengajuan terkirim ke ' . ($set['role_name'] ?: 'pemutus') . '. Datanya BELUM dihapus.'
        : count($ids) . ' dokumen diajukan dalam satu pengajuan (batch ' . $batch . ') ke '
          . ($set['role_name'] ?: 'pemutus') . '. Datanya BELUM dihapus.';
    if ($tolak) $pesan .= ' ' . count($tolak) . ' data dilewati karena bukan milik Anda atau sudah pernah diajukan.';
    flash($pesan);
    redirect_to('deletion_request', ['tab' => 'saya']);
}

/**
 * Hapus satu pengajuan — dipakai bersama oleh persetujuan pemutus dan oleh
 * panel sisa alur lama.
 *
 * HARUS dipanggil dari dalam transaksi basis data. Tiga hal terjadi bersamaan
 * dan harus bersamaan: alokasi dilepas, transaksi ditandai terhapus, dan
 * dokumennya ditandai terhapus. Kalau transaksinya hilang tetapi alokasinya
 * tertinggal, ada angka di laporan yang transaksinya tak bisa ditemukan di mana
 * pun.
 *
 * Mengembalikan [jumlah transaksi, jumlah baris alokasi, rupiah yang dilepas].
 */
function _dr_hapus_satu(PDO $pdo, int $pid, array $d, string $uname, bool $ikutPenawaran = true): array
{
    $skpId   = (int) ($d['skp_id'] ?? 0);
    $offerId = (int) ($d['offer_id'] ?? 0);
    $id      = (int) $d['id'];

    // Surat Penawaran: berdiri sendiri. Yang masuk daftar hanya penawaran yang
    // belum punya SKP hidup, jadi tidak ada transaksi maupun alokasi yang
    // menggantung padanya — tidak ada satu rupiah pun yang lepas dari laporan.
    // Ditandai terhapus, tidak dibuang: nomornya sudah terbit dan bisa saja
    // sudah sampai ke client.
    if ($skpId <= 0 && $offerId > 0) {
        $pdo->prepare('UPDATE offers SET deleted_at = NOW(), deleted_by = ?
                        WHERE id = ? AND property_id = ? AND deleted_at IS NULL')
            ->execute([$uname, $offerId, $pid]);
        return [0, 0, 0.0];
    }

    if ($skpId > 0) {
        // Semua transaksi yang dipayungi dokumen ini — penawaran paket bisa
        // melahirkan beberapa transaksi dari satu dokumen.
        $tq = $pdo->prepare('SELECT id FROM transactions
                              WHERE property_id = ? AND deleted_at IS NULL
                                AND (skp_id = ? OR id = (SELECT s.transaction_id FROM skp_documents s WHERE s.id = ?))');
        $tq->execute([$pid, $skpId, $skpId]);
    } else {
        // Pengajuan atas transaksi yang tidak berdokumen — hanya transaksi itu.
        $tq = $pdo->prepare('SELECT id FROM transactions
                              WHERE property_id = ? AND deleted_at IS NULL AND id = ?');
        $tq->execute([$pid, (int) ($d['transaction_id'] ?? 0)]);
    }
    $trxIds = array_map('intval', $tq->fetchAll(PDO::FETCH_COLUMN));

    $nAlok = 0;
    $rpAlok = 0.0;
    foreach ($trxIds as $tid) {
        // Jumlahnya dibaca SEBELUM dihapus — sesudahnya tidak ada lagi yang bisa
        // dijumlah, padahal angka itu yang dilaporkan ke pengguna dan disimpan
        // di riwayat sebagai "sekian income lepas".
        $sum = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM transaction_allocations
                               WHERE transaction_id = ? AND property_id = ?');
        $sum->execute([$tid, $pid]);
        $rpAlok += (float) $sum->fetchColumn();

        $del = $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?');
        $del->execute([$tid, $pid]);
        $nAlok += $del->rowCount();
        $pdo->prepare('UPDATE transactions SET deleted_at = NOW(), deleted_by = ?, cancel_reason = ?
                        WHERE id = ? AND property_id = ?')
            ->execute([$uname, mb_substr('Pengajuan hapus #' . $id . ': ' . $d['alasan'], 0, 255), $tid, $pid]);
    }

    // Dokumennya ditandai terhapus, bukan dibuang. Nomornya sudah terbit dan
    // pernah sampai ke client — jejaknya harus tetap bisa dibuka.
    if ($skpId > 0) {
        $pdo->prepare('UPDATE skp_documents SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND property_id = ?')
            ->execute([$uname, $skpId, $pid]);

        // Surat Penawaran asalnya ikut. Penawaran yang SKP-nya sudah pernah ada
        // tidak bisa melahirkan SKP lagi (uniq_skp_offer), jadi kalau ditinggal
        // ia hanya jadi sisa yang harus dihapus sekali lagi. offer_id dicatat di
        // pengajuannya HANYA bila memang dihapus di sini, supaya Pulihkan tidak
        // menghidupkan penawaran yang dihapus oleh pengajuan lain.
        $oq = $pdo->prepare('SELECT offer_id FROM skp_documents WHERE id = ? AND property_id = ?');
        $oq->execute([$skpId, $pid]);
        if ($ikutPenawaran && ($asal = (int) $oq->fetchColumn()) > 0) {
            $uo = $pdo->prepare('UPDATE offers SET deleted_at = NOW(), deleted_by = ?
                                  WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
            $uo->execute([$uname, $asal, $pid]);
            if ($uo->rowCount() > 0) {
                $pdo->prepare('UPDATE deletion_requests SET offer_id = ? WHERE id = ? AND property_id = ?')
                    ->execute([$asal, $id, $pid]);
            }
        }
    }

    return [count($trxIds), $nAlok, $rpAlok];
}

/**
 * Hapus satu draft langsung, tanpa menunggu persetujuan. Mengembalikan alasan
 * penolakannya, atau null bila berhasil. Kepemilikan diperiksa pemanggilnya.
 *
 * Yang boleh hanya draft yang belum jadi apa-apa: lihat draft_tertahan(), dan
 * transaksinya belum menyumbang income maupun menerima pembayaran. Jalurnya
 * sama dengan Pengajuan Hapus yang disetujui, jadi tercatat di Riwayat dan bisa
 * dipulihkan. Penawaran asal sebuah SKP sengaja tidak ikut: client sudah
 * menyepakatinya, dan SKP penggantinya dibuat lagi dari sana.
 */
function draft_hapus(PDO $pdo, int $pid, string $jenis, int $id): ?string
{
    $skp    = $jenis === 'skp';
    $pelaku = current_role() === 'superadmin' && !clara_pelaku_terdaftar()
        ? 'Super Admin' : trim((string) ($_SESSION['user']['name'] ?? ''));
    $pdo->beginTransaction();
    try {
        // Dikunci dulu: dokumennya bisa saja baru disubmit dari layar lain.
        $st = $pdo->prepare('SELECT id FROM ' . ($skp ? 'skp_documents' : 'offers') . '
                              WHERE id = ? AND property_id = ? AND deleted_at IS NULL FOR UPDATE');
        $st->execute([$id, $pid]);
        if (!$st->fetchColumn()) { $pdo->rollBack(); return 'draftnya sudah tidak ada'; }

        $st = $pdo->prepare($skp
            ? 'SELECT s.id, s.status, s.skp_no, s.revisi_ke, s.signed_at, s.doc_type, s.transaction_id, s.offer_id,
                      COALESCE(s.module, t.module, o.module) module, COALESCE(s.master_code, t.master_code, o.master_code) master_code,
                      COALESCE(s.start_date, t.start_date, o.start_date) start_date, COALESCE(s.end_date, t.end_date, o.end_date) end_date,
                      COALESCE(NULLIF(s.pic_name, \'\'), NULLIF(t.pic_name, \'\'), NULLIF(o.pic_name, \'\'), s.created_by) pic_name,
                      ' . clara_nilai_dokumen_sql() . ' nilai, k.company_name
                 FROM skp_documents s
                 LEFT JOIN transactions t ON t.id = s.transaction_id
                 LEFT JOIN offers o ON o.id = s.offer_id
                 LEFT JOIN master_clients k ON k.id = COALESCE(s.client_id, t.client_id, o.client_id)
                WHERE s.id = ?'
            : "SELECT o.id, o.status, o.offer_no, o.signed_at, 'penawaran' doc_type, NULL transaction_id, o.module, o.start_date, o.end_date,
                      (SELECT s.id FROM skp_documents s WHERE s.offer_id = o.id AND s.deleted_at IS NULL LIMIT 1) skp_id,
                      COALESCE((SELECT GROUP_CONCAT(i.master_code ORDER BY i.sort_order, i.id SEPARATOR ', ') FROM offer_items i WHERE i.offer_id = o.id), o.master_code) master_code,
                      COALESCE(NULLIF(o.pic_name, ''), o.created_by) pic_name,
                      COALESCE(NULLIF(o.override_amount, 0), o.total_calculated, 0) nilai, k.company_name
                 FROM offers o LEFT JOIN master_clients k ON k.id = o.client_id WHERE o.id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $alasan = draft_tertahan($jenis, $r);
        if ($alasan === null && $skp) {
            $a = $pdo->prepare('SELECT COALESCE(SUM((SELECT SUM(a.amount) FROM transaction_allocations a WHERE a.transaction_id = t.id)), 0) income,
                                       COALESCE(SUM((SELECT SUM(b.amount) FROM transaction_payments b WHERE b.transaction_id = t.id AND b.deleted_at IS NULL)), 0) dibayar
                                  FROM transactions t WHERE t.property_id = ? AND t.deleted_at IS NULL AND (t.skp_id = ? OR t.id = ?)');
            $a->execute([$pid, $id, (int) $r['transaction_id']]);
            $a = $a->fetch(PDO::FETCH_ASSOC);
            if ((float) $a['income'] > 0)      $alasan = 'transaksinya sudah menyumbang ke laporan';
            elseif ((float) $a['dibayar'] > 0) $alasan = 'client sudah membayar';
        }
        if ($alasan !== null) { $pdo->rollBack(); return $alasan; }

        // Pengajuan hapus yang masih menunggu untuk draft ini ikut selesai.
        $w = $pdo->prepare("SELECT * FROM deletion_requests WHERE property_id = ? AND status = 'menunggu' AND "
            . ($skp ? 'skp_id = ?' : 'skp_id IS NULL AND offer_id = ?') . ' ORDER BY id LIMIT 1 FOR UPDATE');
        $w->execute([$pid, $id]);
        $aju = $w->fetch(PDO::FETCH_ASSOC);
        if (!$aju) {
            $pdo->prepare("INSERT INTO deletion_requests
                (property_id, skp_id, offer_id, transaction_id, doc_no, doc_type, module, client_name, master_code,
                 periode, nilai, pic_name, alasan, jenis, status, requested_by, requested_user_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'draft','menunggu',?,?)")
                ->execute([
                    $pid, $skp ? $id : null, $skp ? null : $id, (int) $r['transaction_id'] ?: null,
                    $skp ? _dr_jenis($r['doc_type']) . ' draft #' . $id : ($r['offer_no'] ?: null), $r['doc_type'], $r['module'],
                    $r['company_name'] ?: null, mb_substr((string) $r['master_code'], 0, 60),
                    $r['start_date'] ? date('d/m/Y', strtotime($r['start_date'])) . ' s/d ' . date('d/m/Y', strtotime((string) $r['end_date'])) : null,
                    (float) $r['nilai'], $r['pic_name'] ?: null, 'Dihapus sebelum diajukan', $pelaku,
                    (int) ($_SESSION['user']['id'] ?? 0),
                ]);
            $aju = ['id' => (int) $pdo->lastInsertId(), 'skp_id' => $skp ? $id : null, 'offer_id' => $skp ? null : $id,
                    'transaction_id' => $r['transaction_id'], 'alasan' => 'Dihapus sebelum diajukan'];
        }
        [$nTrx, $nAlok, $rp] = _dr_hapus_satu($pdo, $pid, $aju, $pelaku, false);
        $pdo->prepare("UPDATE deletion_requests SET status = 'dihapus', executed_by = ?, executed_at = NOW(),
                              alokasi_dilepas = ?, rupiah_dilepas = ? WHERE id = ?")
            ->execute([$pelaku, $nAlok, $rp, (int) $aju['id']]);
        audit($pdo, 'buang_draft', $skp ? 'skp_documents' : 'offers', (string) $id,
            ['pengajuan' => (int) $aju['id'], 'transaksi' => $nTrx]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('hapus draft gagal (' . $jenis . ' ' . $id . '): ' . $e->getMessage());
        return 'ada gangguan di sistem, dan tidak ada yang berubah';
    }
    return null;
}

/**
 * Pemutus menyetujui atau menolak — dan persetujuan LANGSUNG menghapus.
 *
 * Tidak ada lagi langkah superadmin menekan tombol kedua: keputusannya sudah
 * diambil di sini, dan langkah tambahan itu hanya menunda tanpa menambah
 * pengamanan. Yang menggantinya adalah tombol Pulihkan di Riwayat — kalau
 * keputusannya keliru, dikembalikan, bukan dicegah dari awal.
 */
function deletion_request_decide(PDO $pdo): void
{
    require_permission('approve_delete');
    verify_csrf();
    $pid = current_property_id();
    if (!_dr_boleh_putus($pdo, $pid)) { flash('Anda bukan pemutus pengajuan penghapusan di properti ini.'); redirect_to('deletion_request'); }

    $id      = (int) post('id');
    $setuju  = post('putusan') === 'setuju';
    $catatan = trim((string) post('catatan'));
    // Memutus & menghapus adalah wewenang PEMUTUS yang disetel di Master Data.
    // Dialah yang tertulis di riwayat, juga ketika operator menjalankannya.
    $pemutus = _dr_pemutus($pdo, $pid);
    $uname   = clara_pelaku('system', (string) ($pemutus['role_name'] ?? ''), (string) ($pemutus['pic_name'] ?? ''));
    $jab     = ApprovalLine::jabatan($pdo, $pid) ?: (string) ($pemutus['role_name'] ?? '');

    $st = $pdo->prepare("SELECT * FROM deletion_requests WHERE id = ? AND property_id = ? AND status = 'menunggu'");
    $st->execute([$id, $pid]);
    $awal = $st->fetch(PDO::FETCH_ASSOC);
    if (!$awal) { flash('Pengajuan itu sudah diputuskan orang lain.'); redirect_to('deletion_request'); }

    // Satu pengajuan bisa berisi beberapa dokumen. Keputusannya berlaku untuk
    // seluruh batch — pemutus membaca satu alasan, jadi memutus sebagian saja
    // akan meninggalkan dokumen yang tak pernah dijawab.
    $batch = trim((string) ($awal['batch_no'] ?? ''));
    if ($batch !== '') {
        $bq = $pdo->prepare("SELECT * FROM deletion_requests
                              WHERE property_id = ? AND batch_no = ? AND status = 'menunggu' ORDER BY id");
        $bq->execute([$pid, $batch]);
        $rows = $bq->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rows = [$awal];
    }

    if (!$setuju) {
        $upd = $pdo->prepare("UPDATE deletion_requests
                                 SET status = 'batal', decided_by = ?, decided_role = ?,
                                     decided_at = NOW(), decision_note = ?
                               WHERE id = ? AND property_id = ? AND status = 'menunggu'");
        $n = 0;
        foreach ($rows as $r) { $upd->execute([$uname, $jab ?: null, $catatan ?: null, (int) $r['id'], $pid]); $n += $upd->rowCount(); }
        audit($pdo, 'reject', 'deletion_requests', (string) $id, ['dokumen' => $n, 'catatan' => $catatan]);
        flash('Pengajuan ditolak (' . $n . ' dokumen). Datanya tidak jadi dihapus.');
        redirect_to('deletion_request');
    }

    $pdo->beginTransaction();
    try {
        $tutup = $pdo->prepare("UPDATE deletion_requests
                                   SET status = 'dihapus', decided_by = ?, decided_role = ?, decided_at = NOW(),
                                       decision_note = ?, executed_by = ?, executed_at = NOW(),
                                       alokasi_dilepas = ?, rupiah_dilepas = ?
                                 WHERE id = ? AND property_id = ? AND status = 'menunggu'");
        $nDok = $nTrx = $nAlok = 0; $rpAlok = 0.0;
        foreach ($rows as $r) {
            [$t, $a, $rp] = _dr_hapus_satu($pdo, $pid, $r, $uname);
            $rpAlok += $rp;
            $tutup->execute([$uname, $jab ?: null, $catatan ?: null, $uname, $a, $rp, (int) $r['id'], $pid]);
            // rowCount 0 = keduluan orang lain; batalkan seluruhnya daripada
            // menghapus data yang keputusannya tidak tercatat.
            if ($tutup->rowCount() === 0) throw new RuntimeException('Pengajuan #' . (int) $r['id'] . ' sudah diputuskan orang lain.');
            $nDok++; $nTrx += $t; $nAlok += $a;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Gagal menghapus: ' . $e->getMessage() . ' Tidak ada perubahan disimpan.');
        redirect_to('deletion_request');
    }

    audit($pdo, 'delete', 'deletion_requests', (string) $id,
        ['dokumen' => $nDok, 'batch_no' => $batch ?: null, 'transaksi' => $nTrx,
         'alokasi_dilepas' => $nAlok, 'rupiah_dilepas' => $rpAlok]);
    flash('Disetujui dan langsung dihapus: ' . $nDok . ' dokumen, ' . $nTrx . ' transaksi keluar dari laporan, beserta penawaran asalnya bila ada. '
        . ($rpAlok > 0
            ? 'Income berkurang Rp ' . number_format($rpAlok, 0, ',', '.') . ' (' . $nAlok . ' baris).'
            : 'Income tidak berkurang — dokumen ini memang belum pernah masuk laporan.')
        . ' Keliru? Ada tombol Pulihkan di Riwayat.');
    redirect_to('deletion_request');
}

/**
 * Bangun kembali alokasi income satu transaksi yang baru dipulihkan.
 *
 * Mengikuti aturan alur yang berlaku: income baru masuk laporan setelah client
 * menandatangani. Jadi dokumen yang dipulihkan tetapi belum ber-TTD sengaja
 * dibiarkan tanpa alokasi — dibangun nanti saat tanda tangan masuk. Transaksi
 * lama (dibuat sebelum aturan itu berlaku) tidak ikut aturan tersebut: sebelum
 * dihapus nilainya memang duduk di laporan, jadi dikembalikan apa adanya.
 *
 * Mengembalikan jumlah baris alokasi yang dibuat.
 */
function _dr_bangun_income(PDO $pdo, int $pid, array $trx, string $statusDok): int
{
    require_once dirname(__DIR__) . '/AllocationService.php';
    $wajibTtd = ttd_wajib_untuk($pdo, (string) ($trx['created_at'] ?? ''));
    if ($wajibTtd && $statusDok !== 'signed') return 0;

    // anchor_cycle: seluruh nilai diakui pada satu periode saja — sama persis
    // dengan perilaku saat transaksinya dibuat.
    if (($trx['billing_method'] ?? '') !== 'spread') $trx['recognition_period'] = $trx['period_key'];
    AllocationService::saveAllocations($pdo, (int) $trx['id'], $trx);

    $c = $pdo->prepare('SELECT COUNT(*) FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?');
    $c->execute([(int) $trx['id'], $pid]);
    return (int) $c->fetchColumn();
}

/**
 * Pulihkan data yang sudah dihapus.
 *
 * Bisa dilakukan karena penghapusannya memang hanya penandaan: barisnya tidak
 * pernah dibuang. Yang dikembalikan tiga-tiganya — dokumen, transaksi, dan
 * alokasi income — supaya tidak ada separuh data yang hidup sendiri.
 *
 * Boleh dilakukan oleh pemutus (yang memutuskan penghapusannya) dan oleh
 * superadmin. Keduanya tercatat di riwayat, dan pengajuannya tidak dibuang:
 * statusnya menjadi 'dipulihkan' supaya rekap tetap menyimpan bahwa pernah ada
 * permintaan hapus untuk dokumen itu.
 */
function deletion_request_restore(PDO $pdo): void
{
    verify_csrf();
    $pid   = current_property_id();
    $id    = (int) post('id');
    $pem   = _dr_pemutus($pdo, $pid);
    $uname = clara_pelaku('system', (string) ($pem['role_name'] ?? ''), (string) ($pem['pic_name'] ?? ''));
    $nota  = trim((string) post('catatan'));

    if (!can('manage_deleted') && !_dr_boleh_putus($pdo, $pid)) {
        flash('Hanya pemutus pengajuan atau superadmin yang bisa memulihkan data.');
        redirect_to('deletion_request');
    }

    $st = $pdo->prepare("SELECT * FROM deletion_requests WHERE id = ? AND property_id = ? AND status = 'dihapus'");
    $st->execute([$id, $pid]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) { flash('Pengajuan tidak ditemukan, atau datanya tidak dalam keadaan terhapus.'); redirect_to('deletion_request'); }

    $skpId   = (int) ($d['skp_id'] ?? 0);
    $trxId   = (int) ($d['transaction_id'] ?? 0);
    $offerId = (int) ($d['offer_id'] ?? 0);

    // Data yang sudah dipakai pengajuan lain yang masih berjalan tidak boleh
    // dipulihkan diam-diam — nanti ada dua pengajuan hidup untuk satu berkas
    // dan keputusan keduanya saling membatalkan.
    if ($skpId <= 0 && $offerId > 0) {
        $bentrok = $pdo->prepare("SELECT id FROM deletion_requests
                                   WHERE property_id = ? AND offer_id = ? AND id <> ? AND status = 'menunggu' LIMIT 1");
        $bentrok->execute([$pid, $offerId, $id]);
    } elseif ($skpId > 0) {
        $bentrok = $pdo->prepare("SELECT id FROM deletion_requests
                                   WHERE property_id = ? AND skp_id = ? AND id <> ? AND status = 'menunggu' LIMIT 1");
        $bentrok->execute([$pid, $skpId, $id]);
    } else {
        $bentrok = $pdo->prepare("SELECT id FROM deletion_requests
                                   WHERE property_id = ? AND skp_id IS NULL AND transaction_id = ?
                                     AND id <> ? AND status = 'menunggu' LIMIT 1");
        $bentrok->execute([$pid, $trxId, $id]);
    }
    if ($lain = $bentrok->fetchColumn()) {
        flash('Data ini punya pengajuan lain yang masih menunggu keputusan (#' . (int) $lain . '). Putuskan dulu yang itu.');
        redirect_to('deletion_request');
    }

    // Setelah dokumen ini dihapus, penawarannya bisa sudah dibuatkan SKP baru.
    // Memulihkan yang lama berarti dua dokumen untuk satu kesepakatan, dan
    // nilainya masuk laporan dua kali.
    $dok = [];
    $offerAsal = 0;
    if ($skpId > 0) {
        $sq = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ?');
        $sq->execute([$skpId, $pid]);
        $dok = $sq->fetch(PDO::FETCH_ASSOC) ?: [];
        $offerAsal = (int) (($dok['offer_id'] ?? 0) ?: ($dok['offer_id_lama'] ?? 0));
        $ganti = skp_aktif_id($pdo, $pid, $offerAsal) ?: skp_aktif_id($pdo, $pid, 0, $trxId);
        if ($ganti && $ganti !== $skpId) {
            $gq = $pdo->prepare('SELECT skp_no FROM skp_documents WHERE id = ?');
            $gq->execute([$ganti]);
            flash('Tidak dipulihkan: kesepakatan ini sudah punya dokumen baru (' . ((string) $gq->fetchColumn() ?: 'draft #' . $ganti)
                . '). Hapus dulu yang baru kalau yang lama memang mau dipakai lagi, supaya nilainya tidak terhitung dua kali.');
            redirect_to('deletion_request', ['tab' => 'riwayat']);
        }
    }

    $pdo->beginTransaction();
    try {
        // Tanpa dokumen tidak ada status TTD yang bisa dibaca. Transaksi seperti
        // itu memang tidak pernah melewati alur tanda tangan, jadi alokasinya
        // dibangun apa adanya — persis keadaan sebelum dihapus.
        $statusDok = $skpId > 0 ? (string) ($dok['status'] ?? '') : 'signed';

        // Transaksi yang ikut terhapus oleh pengajuan INI — dikenali dari
        // cancel_reason yang ditulis saat penghapusan, supaya transaksi yang
        // sudah dibatalkan lebih dulu karena sebab lain tidak ikut dihidupkan.
        $tanda = 'Pengajuan hapus #' . $id . ':%';
        if ($skpId > 0) {
            $tq = $pdo->prepare('SELECT * FROM transactions
                                  WHERE property_id = ? AND deleted_at IS NOT NULL AND cancel_reason LIKE ?
                                    AND (skp_id = ? OR id = (SELECT s.transaction_id FROM skp_documents s WHERE s.id = ?))');
            $tq->execute([$pid, $tanda, $skpId, $skpId]);
        } else {
            $tq = $pdo->prepare('SELECT * FROM transactions
                                  WHERE property_id = ? AND deleted_at IS NOT NULL AND cancel_reason LIKE ? AND id = ?');
            $tq->execute([$pid, $tanda, $trxId]);
        }
        $trxs = $tq->fetchAll(PDO::FETCH_ASSOC);

        $nAlok = 0; $rpPulih = 0.0;
        foreach ($trxs as $t) {
            $pdo->prepare('UPDATE transactions SET deleted_at = NULL, deleted_by = NULL, cancel_reason = NULL
                            WHERE id = ? AND property_id = ?')
                ->execute([(int) $t['id'], $pid]);
            $t['deleted_at'] = null;
            $nAlok += _dr_bangun_income($pdo, $pid, $t, $statusDok);
            $jm = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM transaction_allocations
                                  WHERE transaction_id = ? AND property_id = ?');
            $jm->execute([(int) $t['id'], $pid]);
            $rpPulih += (float) $jm->fetchColumn();
        }

        if ($skpId > 0) {
            $pdo->prepare('UPDATE skp_documents SET deleted_at = NULL, deleted_by = NULL WHERE id = ? AND property_id = ?')
                ->execute([$skpId, $pid]);
            // Penawarannya sempat dilepas untuk dokumen lain yang kini juga
            // sudah terhapus: dikembalikan ke dokumen yang dipulihkan ini.
            if ($offerAsal > 0 && empty($dok['offer_id'])) {
                skp_lepas_terhapus($pdo, $pid, $offerAsal);
                $pdo->prepare('UPDATE skp_documents SET offer_id = ?, offer_id_lama = NULL WHERE id = ? AND property_id = ?')
                    ->execute([$offerAsal, $skpId, $pid]);
            }
        }
        if ($offerId > 0) {
            $pdo->prepare('UPDATE offers SET deleted_at = NULL, deleted_by = NULL WHERE id = ? AND property_id = ?')
                ->execute([$offerId, $pid]);
        }

        $upd = $pdo->prepare("UPDATE deletion_requests
                                 SET status = 'dipulihkan', restored_by = ?, restored_at = NOW(),
                                     restore_note = ?, alokasi_pulih = ?, rupiah_pulih = ?
                               WHERE id = ? AND property_id = ? AND status = 'dihapus'");
        $upd->execute([$uname, $nota ?: null, $nAlok, $rpPulih, $id, $pid]);
        if ($upd->rowCount() === 0) throw new RuntimeException('Pengajuan ini sudah dipulihkan orang lain.');

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Gagal memulihkan: ' . $e->getMessage() . ' Tidak ada perubahan disimpan.');
        redirect_to('deletion_request');
    }

    audit($pdo, 'restore', 'deletion_requests', (string) $id,
        ['skp_id' => $skpId, 'transaksi' => count($trxs), 'alokasi_pulih' => $nAlok]);

    if (($d['jenis'] ?? '') === 'draft' && $skpId > 0) {
        flash('Draft dipulihkan dan kembali tampil di daftar dokumennya.');
        redirect_to('deletion_request', ['tab' => 'riwayat']);
    }
    if ($skpId <= 0 && $offerId > 0) {
        flash('Surat Penawaran dipulihkan dan kembali tampil di daftar Penawaran.');
        redirect_to('deletion_request', ['tab' => 'riwayat']);
    }

    $pesan = 'Data dipulihkan: ' . count($trxs) . ' transaksi kembali ke Exhibition/Media/Gudang'
           . ($offerId > 0 ? ', beserta Surat Penawarannya.' : '.');
    $pesan .= $rpPulih > 0
        ? ' Income kembali masuk laporan Rp ' . number_format($rpPulih, 0, ',', '.') . ' (' . $nAlok . ' baris).'
        : ' Income BELUM masuk laporan karena dokumennya belum ditandatangani client — akan masuk setelah TTD.';
    flash($pesan);
    redirect_to('deletion_request', ['tab' => 'riwayat']);
}

/**
 * Sisa alur lama: pengajuan yang sudah disetujui tetapi belum pernah
 * dieksekusi. Alur sekarang menghapus langsung saat disetujui, jadi status ini
 * tidak terbit lagi — fungsinya tetap ada hanya untuk menuntaskan baris lama.
 */
function deletion_request_execute(PDO $pdo): void
{
    require_permission('manage_deleted');
    verify_csrf();
    $pid   = current_property_id();
    $id    = (int) post('id');
    $pem   = _dr_pemutus($pdo, $pid);
    $uname = clara_pelaku('system', (string) ($pem['role_name'] ?? ''), (string) ($pem['pic_name'] ?? ''));

    $st = $pdo->prepare("SELECT * FROM deletion_requests WHERE id = ? AND property_id = ? AND status = 'disetujui'");
    $st->execute([$id, $pid]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) { flash('Pengajuan tidak ditemukan atau sudah tidak dalam keadaan menunggu dieksekusi.'); redirect_to('deletion_request'); }

    $pdo->beginTransaction();
    try {
        [$nTrx, $nAlok, $rpAlok] = _dr_hapus_satu($pdo, $pid, $d, $uname);
        $upd = $pdo->prepare("UPDATE deletion_requests
                                 SET status = 'dihapus', executed_by = ?, executed_at = NOW(),
                                     alokasi_dilepas = ?, rupiah_dilepas = ?
                               WHERE id = ? AND property_id = ? AND status = 'disetujui'");
        $upd->execute([$uname, $nAlok, $rpAlok, $id, $pid]);
        if ($upd->rowCount() === 0) throw new RuntimeException('Pengajuan ini sudah dieksekusi orang lain.');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Gagal menghapus: ' . $e->getMessage() . ' Tidak ada perubahan disimpan.');
        redirect_to('deletion_request');
    }

    audit($pdo, 'delete', 'deletion_requests', (string) $id,
        ['skp_id' => (int) $d['skp_id'], 'transaksi' => $nTrx, 'alokasi_dilepas' => $nAlok]);
    flash('Data dihapus. ' . $nTrx . ' transaksi keluar dari laporan. '
        . ($rpAlok > 0 ? 'Income berkurang Rp ' . number_format($rpAlok, 0, ',', '.') . ' (' . $nAlok . ' baris).'
                       : 'Income tidak berkurang — belum pernah masuk laporan.'));
    redirect_to('deletion_request');
}

/** Superadmin menyetel siapa pemutusnya. */
function deletion_approver_save(PDO $pdo): void
{
    require_permission('manage_deleted');
    verify_csrf();
    $pid  = current_property_id();
    $role = trim((string) post('role_name'));
    $pic  = trim((string) post('pic_name'));
    if ($role === '') { flash('Jabatan pemutus wajib dipilih.'); redirect_to('deletion_request'); }

    $pdo->prepare('INSERT INTO deletion_approver (property_id, role_name, pic_name, updated_by)
                   VALUES (?,?,?,?)
                   ON DUPLICATE KEY UPDATE role_name = VALUES(role_name), pic_name = VALUES(pic_name),
                                           updated_by = VALUES(updated_by)')
        ->execute([$pid, $role, $pic !== '' ? $pic : null, clara_pelaku()]);

    audit($pdo, 'update', 'deletion_approver', (string) $pid, ['role_name' => $role, 'pic_name' => $pic]);
    flash('Pemutus pengajuan penghapusan disimpan: ' . $role . ($pic !== '' ? ' — ' . $pic : '') . '.');
    redirect_to('deletion_request');
}
