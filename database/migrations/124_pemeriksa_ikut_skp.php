<?php
/**
 * Pemeriksa SKS Gudang dan Form Utilities disamakan dengan SKP Pameran.
 *
 * Alur approval tersimpan per jenis dokumen. Saat orangnya diganti di tab SKP
 * Pameran, dua jenis lainnya tertinggal memegang nama yang lama: dokumennya
 * menunggu orang yang sudah tidak memeriksa mal itu, dan penggantinya tidak
 * mendapat tombol paraf.
 *
 * Hanya NAMA orangnya yang disalin, dan hanya bila jabatan tiap tahapnya sama.
 * Alur yang memang disusun berbeda tidak disentuh, dan paraf yang sudah masuk
 * tetap berlaku.
 */

$jenisDok = ['skp' => 'SKP Pameran', 'sks' => 'SKS Gudang', 'fu' => 'Form Utilities'];
$baca = function (string $tabel, string $urut, int $pid, string $jenis) use ($pdo): array {
    $st = $pdo->prepare("SELECT id, role_name, pic_name FROM $tabel
                          WHERE property_id = ? AND is_active = 1
                            AND (doc_type = ? OR (COALESCE(doc_type, '') = '' AND ? = 'skp'))
                          ORDER BY $urut");
    $st->execute([$pid, $jenis, $jenis]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$siapa   = fn(array $r): string => trim((string) $r['pic_name']) ?: 'semua ' . $r['role_name'];
$jabatan = fn(array $rows): array => array_column($rows, 'role_name');
$menunggu = $pdo->prepare("SELECT COUNT(*) FROM skp_documents
                            WHERE property_id = ? AND doc_type = ? AND status = 'submitted'
                              AND approval_level = ? AND deleted_at IS NULL");
$ganti = 0;

foreach ($pdo->query('SELECT id, name FROM properties ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $prop) {
    $pid   = (int) $prop['id'];
    $mal   = html_entity_decode((string) $prop['name'], ENT_QUOTES);
    $acuan = $baca('skp_approval_flow', 'step_no, id', $pid, 'skp');
    if (!$acuan) continue;
    $revSkp   = $baca('skp_revision_flow', 'id', $pid, 'skp')[0] ?? null;
    $pemutus  = $revSkp ?: $acuan[0];

    foreach (['sks', 'fu'] as $jenis) {
        $alur = $baca('skp_approval_flow', 'step_no, id', $pid, $jenis);
        if ($alur && $jabatan($alur) === $jabatan($acuan)) {
            foreach ($alur as $i => $t) {
                if ((string) $t['pic_name'] === (string) $acuan[$i]['pic_name']) continue;
                $pdo->prepare('UPDATE skp_approval_flow SET pic_name = ? WHERE id = ?')->execute([$acuan[$i]['pic_name'], $t['id']]);
                $menunggu->execute([$pid, $jenis, $i]);
                echo "\n     $mal · {$jenisDok[$jenis]} · {$t['role_name']}: " . $siapa($t) . ' → ' . $siapa($acuan[$i])
                   . ' (' . (int) $menunggu->fetchColumn() . ' dokumen yang menunggu ikut pindah)';
                $ganti++;
            }
        }
        foreach ($baca('skp_revision_flow', 'id', $pid, $jenis) as $r) {
            if ($r['role_name'] !== $pemutus['role_name'] || (string) $r['pic_name'] === (string) $pemutus['pic_name']) continue;
            $pdo->prepare('UPDATE skp_revision_flow SET pic_name = ? WHERE id = ?')->execute([$pemutus['pic_name'], $r['id']]);
            echo "\n     $mal · {$jenisDok[$jenis]} · pemutus revisi: " . $siapa($r) . ' → ' . $siapa($pemutus);
            $ganti++;
        }
    }
}
if (!$ganti) echo "\n     Semua jenis dokumen sudah memakai pemeriksa yang sama.";

echo "\n     Yang berlaku sekarang:";
foreach ($pdo->query('SELECT id, name FROM properties ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $prop) {
    foreach ($jenisDok as $jenis => $sebut) {
        $alur = $baca('skp_approval_flow', 'step_no, id', (int) $prop['id'], $jenis);
        echo "\n       " . html_entity_decode((string) $prop['name'], ENT_QUOTES) . " · $sebut: "
           . ($alur ? implode(' → ', array_map($siapa, $alur)) : 'langsung ke pemegang izin');
    }
}
echo "\n     ";
