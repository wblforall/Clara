<?php
/**
 * Cara Pembayaran di semua template: "N bulan sewa senilai ..." memakai harga
 * per bulan penawarannya ({harga_bulan} / {harga_2_bulan}), bukan {dp} atau
 * nominal yang diketik mati. Butir Security Deposit yang nominalnya diketik
 * mati memakai {deposit}. Surat yang sudah dibuat (letter_json) tidak disentuh.
 */

$nominal = 'Rp\.?\s*\d{1,3}(?:\.\d{3})+(?:,-)?';
$upd = $pdo->prepare('UPDATE offer_templates SET payment_json = ? WHERE id = ?');
foreach ($pdo->query("SELECT id, name, payment_json FROM offer_templates WHERE module = 'cl'")->fetchAll(PDO::FETCH_ASSOC) as $t) {
    $butir = json_decode((string) $t['payment_json'], true);
    if (!is_array($butir)) continue;
    $baru = [];
    foreach ($butir as $k => $b) {
        $b = (string) $b;
        if (preg_match('/security deposit|uang jaminan/i', $b)) {
            $baru[$k] = preg_replace('/(\d+ bulan sewa (?:senilai )?\**)' . $nominal . '/i', '$1{deposit}', $b);
            continue;
        }
        $baru[$k] = preg_replace_callback(
            '/\b(\d{1,2})( bulan sewa (?:senilai )?\**)(?:\{dp\}|' . $nominal . ')/i',
            fn($m) => (int) $m[1] < 1 || (int) $m[1] > 12 ? $m[0]
                : $m[1] . $m[2] . ((int) $m[1] === 1 ? '{harga_bulan}' : '{harga_' . (int) $m[1] . '_bulan}'),
            $b
        );
    }
    if ($baru === $butir) continue;
    $upd->execute([json_encode($baru, JSON_UNESCAPED_UNICODE), (int) $t['id']]);
    echo "\n     template #{$t['id']} {$t['name']}";
    foreach ($baru as $k => $b) if ($b !== (string) $butir[$k]) echo "\n       - " . mb_substr($b, 0, 110);
}
echo "\n     ";
