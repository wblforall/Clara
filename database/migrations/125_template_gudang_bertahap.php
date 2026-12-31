<?php
/**
 * Template surat gudang berharga bertahap, satu untuk tiap mal. Disalin dari
 * template gudang yang sedang dipakai, jadi pembuka, peraturan, catatan PPN, dan
 * rekeningnya sama. Yang berbeda butir keterangan dan butir Security Deposit.
 *
 * Dokumen gudang memakainya selama saklar "Harga bertahap" menyala.
 */

$ket = [
    'Masa sewa {lama}', 'Periode sewa {periode}', 'Harga sewa belum termasuk biaya listrik',
    'Harga untuk 1 ruang gudang', 'Harga belum termasuk PPn 12%', 'Layout terlampir',
];
$deposit = 'Wajib membayar **Security Deposit senilai {deposit_persen} dari total sewa selama {lama}, {deposit}**';

$asal = $pdo->query("SELECT * FROM offer_templates WHERE module = 'gudang' AND unit_type = '' AND status = 'active' ORDER BY property_id, is_default DESC, id")->fetchAll(PDO::FETCH_ASSOC);
$ada  = $pdo->prepare("SELECT COUNT(*) FROM offer_templates WHERE property_id = ? AND module = 'gudang' AND unit_type = 'bertahap'");
foreach ($asal as $t) {
    $ada->execute([$t['property_id']]);
    if ((int) $ada->fetchColumn() > 0) continue;
    $butir = array_values(array_filter((array) json_decode((string) $t['terms_json'], true), fn($b) => !str_contains((string) $b, '{deposit}')));
    $extra = (array) json_decode((string) $t['extra_json'], true);
    $extra['keterangan_default'] = $ket;
    $baru = array_merge($t, [
        'unit_type'  => 'bertahap',
        'name'       => 'Sewa Gudang, Harga Bertahap',
        'is_default' => 0,
        'judul_json' => json_encode(['kolom_lokasi' => 'Lokasi', 'kolom_luas' => 'Luas', 'kolom_ket' => 'Keterangan'] + (array) json_decode((string) $t['judul_json'], true), JSON_UNESCAPED_UNICODE),
        'terms_json' => json_encode([...$butir, $deposit], JSON_UNESCAPED_UNICODE),
        'extra_json' => json_encode($extra, JSON_UNESCAPED_UNICODE),
        'sort_order' => (int) $t['sort_order'] + 1,
    ]);
    unset($baru['id'], $baru['created_at'], $baru['updated_at']);
    $kolom = array_keys($baru);
    $pdo->prepare('INSERT INTO offer_templates (' . implode(', ', $kolom) . ') VALUES (' . implode(', ', array_fill(0, count($kolom), '?')) . ')')->execute(array_values($baru));
    echo "\n     template #" . $pdo->lastInsertId() . ' Sewa Gudang, Harga Bertahap (' . ((int) $t['property_id'] === 1 ? 'e-Walk' : 'Pentacity') . ')';
}
echo "\n     ";
