<?php
/**
 * Pengajuan hapus yang dikirim operator untuk dokumen tanpa PIC dulu tercatat
 * atas nama Asst. Manager, padahal ia tidak pernah mengajukannya. Dibetulkan ke
 * pemilik datanya: PIC di transaksi/penawaran, atau pembuat dokumennya.
 * audit_logs tidak disentuh.
 */

$rows = $pdo->query(
    "SELECT d.id, d.requested_by,
            COALESCE(NULLIF(s.pic_name,''), NULLIF(t.pic_name,''), NULLIF(o.pic_name,'')) AS pic,
            COALESCE(NULLIF(s.created_by,''), NULLIF(t.created_by,''), NULLIF(o.created_by,'')) AS pembuat
       FROM deletion_requests d
       JOIN users u ON u.id = d.requested_user_id AND u.role = 'superadmin'
       LEFT JOIN skp_documents s ON s.id = d.skp_id
       LEFT JOIN transactions t  ON t.id = COALESCE(d.transaction_id, s.transaction_id)
       LEFT JOIN offers o        ON o.id = COALESCE(d.offer_id, s.offer_id)
      WHERE COALESCE(d.pic_name,'') = ''"
)->fetchAll(PDO::FETCH_ASSOC);
$upd = $pdo->prepare('UPDATE deletion_requests SET requested_by = ?, pic_name = ? WHERE id = ?');
foreach ($rows as $r) {
    $nama = trim((string) ($r['pic'] ?: $r['pembuat']));
    if ($nama === '') continue;
    $upd->execute([$nama, $r['pic'] ?: null, (int) $r['id']]);
    echo "\n     pengajuan hapus #{$r['id']}: {$r['requested_by']} -> $nama ... ";
}
