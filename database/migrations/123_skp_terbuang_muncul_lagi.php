<?php
/**
 * SKP yang sudah dibuang lalu dikerjakan lagi lewat tombol "Buat SKP".
 *
 * Tombol itu dulu membuka kembali draft yang sudah dibuang. Dokumennya bisa
 * disubmit, tetapi daftar SKP dan antrean pemeriksa menyaringnya: menunggu
 * paraf tanpa pernah terlihat siapa pun. Di sini dokumen seperti itu
 * dimunculkan lagi, hanya bila terbukti disimpan atau disubmit SESUDAH dibuang
 * dan penawarannya masih ada. Sisanya disebut saja, tidak diubah.
 *
 * offer_id_lama mencatat penawaran asal dokumen terhapus yang tempatnya sudah
 * dipakai dokumen penggantinya (skp_lepas_terhapus di app/helpers.php).
 */

if (!$pdo->query("SHOW COLUMNS FROM skp_documents LIKE 'offer_id_lama'")->fetch()) {
    $pdo->exec('ALTER TABLE skp_documents ADD COLUMN offer_id_lama INT UNSIGNED NULL AFTER offer_id');
}

$rows = $pdo->query(
    "SELECT s.id, s.property_id, s.doc_type, s.status, s.transaction_id, s.deleted_at, s.deleted_by,
            s.submitted_at, s.pic_name, s.created_by, o.offer_no, o.pic_name AS pic_penawaran, t.id AS trx_hidup
       FROM skp_documents s
       JOIN offers o ON o.id = s.offer_id AND o.property_id = s.property_id AND o.deleted_at IS NULL
       LEFT JOIN transactions t ON t.id = s.transaction_id AND t.deleted_at IS NULL
      WHERE s.deleted_at IS NOT NULL
      ORDER BY s.id"
)->fetchAll(PDO::FETCH_ASSOC);

// Jejak formulirnya disimpan lagi setelah dokumennya dibuang. Dibatasi ke rute
// skp_save: skrip perbaikan surat juga menulis 'update' untuk dokumen terhapus.
$log = $pdo->prepare(
    "SELECT MAX(IF(action = 'buang_draft', id, 0)) AS buang,
            MAX(IF(action <> 'buang_draft' AND route = 'skp_save', id, 0)) AS isi,
            MAX(IF(action <> 'buang_draft' AND route = 'skp_save' AND created_at > ?, id, 0)) AS sesudah
       FROM audit_logs
      WHERE action IN ('buang_draft', 'update', 'submit') AND table_name = 'skp_documents' AND record_id = ?"
);
$ajuan = $pdo->prepare(
    "SELECT COUNT(*) FROM deletion_requests
      WHERE skp_id = ? AND requested_at > ? AND status IN ('menunggu', 'disetujui', 'dihapus')"
);
$pulih = $pdo->prepare('UPDATE skp_documents SET deleted_at = NULL, deleted_by = NULL WHERE id = ?');
// Pengajuan lamanya ditutup sebagai dipulihkan. Dibiarkan "dihapus", dokumen
// yang sudah hidup lagi ini tidak akan pernah bisa diajukan hapus lagi.
$tutup = $pdo->prepare(
    "UPDATE deletion_requests
        SET status = 'dipulihkan', restored_by = 'System', restored_at = NOW(),
            restore_note = 'Dokumennya dikerjakan lagi setelah dihapus.'
      WHERE skp_id = ? AND status = 'dihapus'"
);
$catat = $pdo->prepare(
    "INSERT INTO audit_logs (property_id, actor, user_name, user_role, action, module, table_name, record_id,
                             route, method, before_json, after_json)
     VALUES (?, 'system', 'System', 'system', 'restore', 'skp', 'skp_documents', ?, 'db_migrate', 'CLI', ?, ?)"
);
$ket = ['draft' => 'masih draft', 'submitted' => 'menunggu persetujuan', 'rejected' => 'ditolak, menunggu perbaikan',
        'approved' => 'sudah disetujui', 'signed' => 'sudah ditandatangani'];

$jumlah = 0;
$sisa = [];
foreach ($rows as $r) {
    $id      = (int) $r['id'];
    $dibuang = trim((string) $r['deleted_by']) === '';
    $log->execute([$r['deleted_at'], (string) $id]);
    $j = $log->fetch(PDO::FETCH_ASSOC) ?: [];
    // Hanya draft yang bisa dibuang, jadi status selain draft pada dokumen yang
    // dibuang berarti disubmit sesudahnya — tetap terbaca walau log sudah habis.
    $lanjut = ($r['submitted_at'] !== null && $r['submitted_at'] > $r['deleted_at'])
           || ($dibuang && $r['status'] !== 'draft')
           || ($dibuang && (int) ($j['buang'] ?? 0) > 0 && (int) ($j['isi'] ?? 0) > (int) $j['buang'])
           || (int) ($j['sesudah'] ?? 0) > 0;
    $ajuan->execute([$id, $r['deleted_at']]);

    $nama = strtoupper((string) $r['doc_type']) . " #$id · " . ($r['offer_no'] ?: 'penawaran tanpa nomor')
          . ' · ' . ($r['pic_name'] ?: $r['pic_penawaran'] ?: $r['created_by']);
    if (!$lanjut || (int) $ajuan->fetchColumn() > 0 || ($r['transaction_id'] && !$r['trx_hidup'])) {
        $sisa[] = $nama . ' · ' . ($dibuang ? 'dibuang ' : 'dihapus lewat pengajuan ')
                . date('d/m/Y', strtotime((string) $r['deleted_at']));
        continue;
    }

    $pdo->beginTransaction();
    try {
        $pulih->execute([$id]);
        $tutup->execute([$id]);
        $catat->execute([(int) $r['property_id'], (string) $id,
            json_encode(['deleted_at' => $r['deleted_at'], 'deleted_by' => $r['deleted_by']]),
            json_encode(['sebab' => 'dikerjakan lagi setelah dibuang'])]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    echo "\n     DIPULIHKAN  $nama · " . ($ket[$r['status']] ?? $r['status']);
    $jumlah++;
}
echo $jumlah ? "\n     $jumlah dokumen tampil lagi di daftar SKP dan antrean pemeriksanya." : "\n     Tidak ada dokumen yang perlu dipulihkan.";
if ($sisa) {
    echo "\n     Tetap terhapus; tombol Buat SKP di penawarannya sekarang membuat dokumen baru:";
    foreach ($sisa as $s) echo "\n       - $s";
}
echo "\n     ";
