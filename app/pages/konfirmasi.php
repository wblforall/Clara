<?php
/**
 * Bahan jendela konfirmasi sebelum dokumen dikirim (public/assets/konfirmasi.js).
 *
 * Dua hal yang tidak bisa diketahui formulir sendiri:
 *   - seberapa sering tiap bagian jadi alasan dokumen dihapus / ditolak /
 *     direvisi, dibaca dari catatan aslinya, jadi angkanya ikut bertambah;
 *   - apakah client yang sama sudah punya dokumen di unit & tanggal itu.
 */
require_once __DIR__ . '/skp_tahap.php';

/** Bagian formulir yang disinggung sebuah alasan. Satu alasan boleh menyinggung beberapa. */
function konfirmasi_kategori(string $teks, string $jenis = ''): array
{
    $pola = [
        'satuan'  => '~satuan|/\s*m\b|/\s*m\s*/|per meter|harga paket~i',
        'listrik' => '~listrik~i',
        'deposit' => '~depo?sit~i',
        'ppn'     => '~\bppn\b~i',
        'sc'      => '~service charge~i',
        'income'  => '~income|terbagi|diakui|pembagian|pic penerima|tidak masuk periode~i',
        'periode' => '~tanggal|salah tahun|input periode|masa sewa~i',
        'client'  => '~memilih client|penanggung jawab|nama manager|nama perusahaan|atas nama~i',
        'unit'    => '~lokasi|ukuran|area|penambahan stand|terpisah~i',
        'usaha'   => '~produk|jenis usaha|kategori us~i',
        'status'  => '~status sewa~i',
        'catatan' => '~catatan internal~i',
        'rincian' => '~rincian|rincia\b~i',
        'harga'   => '~nilai|nominal|harga|biaya sewa|angka~i',
    ];
    $kena = [];
    foreach ($pola as $k => $p) if (preg_match($p, $teks)) $kena[] = $k;
    // "Harga listrik salah" soal listrik, "masukan harga /m" soal satuan —
    // bukan soal nominal sewanya.
    if (array_intersect($kena, ['satuan', 'listrik', 'income', 'rincian', 'deposit'])) {
        $kena = array_values(array_diff($kena, ['harga']));
    }
    $sebutDobel = preg_match('~dobel|double|duplikat|2 kali~i', $teks) && !preg_match('~biaya sewa~i', $teks);
    if ($sebutDobel || ($jenis === 'dobel' && !$kena)) $kena[] = 'dobel';
    return $kena;
}

/** @return array<string,int> jumlah kejadian tiap bagian */
function konfirmasi_riwayat(PDO $pdo): array
{
    $n = [];
    foreach ([
        "SELECT alasan AS teks, jenis FROM deletion_requests WHERE status <> 'ditolak' AND jenis <> 'draft'",
        "SELECT note AS teks, '' AS jenis FROM skp_approvals WHERE action = 'tolak' AND COALESCE(note,'') <> ''",
        "SELECT alasan AS teks, '' AS jenis FROM skp_revision_requests",
    ] as $sql) {
        try { $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $e) { continue; }
        foreach ($rows as $r) {
            foreach (konfirmasi_kategori((string) $r['teks'], (string) $r['jenis']) as $k) $n[$k] = ($n[$k] ?? 0) + 1;
        }
    }
    return $n;
}

function konfirmasi_cek(PDO $pdo): void
{
    header('Content-Type: application/json; charset=utf-8');
    $pid     = current_property_id();
    $client  = (int) getv('client_id', 0);
    $kode    = array_values(array_unique(array_filter(array_map('trim', explode('|', (string) getv('unit', ''))))));
    $kode    = array_slice($kode, 0, 30);
    $mulai   = (string) getv('mulai', '');
    $selesai = (string) getv('selesai', '') ?: $mulai;
    $offerId = (int) getv('offer_id', 0);
    $trxId   = (int) getv('trx_id', 0);
    $skpId   = (int) getv('skp_id', 0);

    $hasil = ['riwayat' => konfirmasi_riwayat($pdo), 'dobel' => [], 'bentrok' => []];
    $tgl = '~^\d{4}-\d{2}-\d{2}$~';
    if ($kode && preg_match($tgl, $mulai) && preg_match($tgl, $selesai)) {
        $in = implode(',', array_fill(0, count($kode), '?'));
        $st = $pdo->prepare(
            "SELECT t.id, t.client_id, t.master_code, t.start_date, t.end_date,
                    c.brand_name, c.company_name, COALESCE(t.pic_name, '-') AS pic
               FROM transactions t
               LEFT JOIN master_clients c ON c.id = t.client_id
              WHERE t.property_id = ? AND t.master_code IN ($in)
                AND " . transaksi_sah_sql('t') . "
                AND t.start_date <= ? AND t.end_date >= ?
                AND t.id <> ?
                AND NOT EXISTS (SELECT 1 FROM skp_documents s
                                 WHERE (s.transaction_id = t.id OR s.id = t.skp_id)
                                   AND ((? > 0 AND s.id = ?) OR (? > 0 AND s.offer_id = ?)))
              -- Client lain lebih dulu, supaya bentrok tidak tertutup deretan
              -- transaksi bulanan milik client yang sama.
              ORDER BY t.client_id = ?, t.start_date LIMIT 12"
        );
        $st->execute(array_merge([$pid], $kode, [$selesai, $mulai, $trxId, $skpId, $skpId, $offerId, $offerId, $client]));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sama = $client > 0 && (int) $r['client_id'] === $client;
            $hasil[$sama ? 'dobel' : 'bentrok'][] = [
                'nama' => 'Transaksi #' . $r['id'], 'client' => klien_teks($r['brand_name'], $r['company_name']), 'unit' => unit_nama($r['master_code'], $pid),
                'mulai' => $r['start_date'], 'selesai' => $r['end_date'], 'pic' => $r['pic'],
            ];
        }
        // Surat gudang berharga bertahap boleh melewati bulan yang sudah tercatat;
        // formulirnya lalu mencatat income sesudah bulan-bulan itu.
        if ($client > 0 && getv('tahap') && count($kode) === 1) {
            $hasil['tercatat'] = skp_tahap_tercatat($pdo, $pid, $client, $kode[0], $mulai, $selesai, $trxId, $skpId);
        }
        if ($client > 0) {
            // Penawaran yang masih berjalan. Yang sudah deal terwakili transaksinya.
            $st = $pdo->prepare(
                "SELECT o.id, o.offer_no, o.master_code, o.start_date, o.end_date, COALESCE(o.pic_name, '-') AS pic
                   FROM offers o
                  WHERE o.property_id = ? AND o.client_id = ? AND o.master_code IN ($in)
                    AND o.deleted_at IS NULL AND o.status NOT IN ('cancelled', 'deal')
                    AND o.start_date <= ? AND o.end_date >= ? AND o.id <> ?
                  ORDER BY o.id DESC LIMIT 5"
            );
            $st->execute(array_merge([$pid, $client], $kode, [$selesai, $mulai, $offerId]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $hasil['dobel'][] = [
                    'nama' => 'Penawaran ' . ($r['offer_no'] ?: '#' . $r['id']), 'client' => '', 'unit' => unit_nama($r['master_code'], $pid),
                    'mulai' => $r['start_date'], 'selesai' => $r['end_date'], 'pic' => $r['pic'],
                ];
            }
            // Dokumen yang belum melahirkan transaksi: Gudang/Media berdiri
            // sendiri, atau SKP dari penawaran yang masih menunggu.
            $st = $pdo->prepare(
                // Kolom teks dua tabel ini berbeda collation, jadi tidak
                // digabung di SQL; pilihannya dikerjakan di PHP.
                "SELECT s.id, s.skp_no, s.status, s.master_code AS unit_s, o.master_code AS unit_o,
                        COALESCE(s.start_date, o.start_date) AS mulai, COALESCE(s.end_date, o.end_date) AS selesai,
                        s.pic_name AS pic_s, o.pic_name AS pic_o, s.created_by
                   FROM skp_documents s
                   LEFT JOIN offers o ON o.id = s.offer_id
                  WHERE s.property_id = ? AND s.deleted_at IS NULL AND s.transaction_id IS NULL
                    AND s.status <> 'rejected' AND s.id <> ? AND (? = 0 OR COALESCE(s.offer_id, 0) <> ?)
                    AND COALESCE(s.client_id, o.client_id) = ?
                    AND (s.master_code IN ($in) OR o.master_code IN ($in))
                    AND COALESCE(s.start_date, o.start_date) <= ? AND COALESCE(s.end_date, o.end_date) >= ?
                  ORDER BY s.id DESC LIMIT 5"
            );
            $st->execute(array_merge([$pid, $skpId, $offerId, $offerId, $client], $kode, $kode, [$selesai, $mulai]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $hasil['dobel'][] = [
                    'nama' => 'Dokumen ' . ($r['skp_no'] ?: '#' . $r['id'] . ' (' . $r['status'] . ')'), 'client' => '',
                    'unit' => unit_nama($r['unit_s'] ?: $r['unit_o'], $pid), 'mulai' => $r['mulai'], 'selesai' => $r['selesai'],
                    'pic' => $r['pic_s'] ?: ($r['pic_o'] ?: ($r['created_by'] ?: '-')),
                ];
            }
        }
    }
    echo json_encode($hasil, JSON_UNESCAPED_UNICODE);
    exit;
}
