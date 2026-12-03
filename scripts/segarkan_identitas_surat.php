<?php
/**
 * Menyegarkan IDENTITAS PENYEWA pada surat yang salinannya sudah dibekukan.
 *
 * Saat dokumen disetujui, CLARA membekukan salinan isinya (snapshot) supaya
 * surat yang sudah ditandatangani tidak berubah sendiri bila datanya diutak-atik
 * belakangan. Itu benar untuk angka dan tanggal — tetapi menjadi masalah ketika
 * yang dibetulkan adalah NAMA PERUSAHAAN penyewa: Master Client sudah dibetulkan,
 * layar "Lihat SKP" sudah menampilkan nama baru, namun surat cetaknya masih
 * menyebut nama lama dan tidak ada jalan dari layar untuk membetulkannya.
 *
 * Skrip ini hanya menyentuh kolom identitas — nama perusahaan, alamat, NPWP,
 * SIUP — dan menyalinnya dari Master Client. Nilai sewa, tanggal, rincian biaya,
 * nama penanggung jawab, nomor KTP, dan tanda tangan TIDAK disentuh sama sekali.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang diubah.
 *
 * Pakai:
 *   php scripts/segarkan_identitas_surat.php                    pindai semua dokumen
 *   php scripts/segarkan_identitas_surat.php --doc=524          lihat satu dokumen
 *   php scripts/segarkan_identitas_surat.php --doc=524 --terapkan
 *
 * Surat Penawaran yang menjadi lampiran dokumen itu ikut disegarkan, karena
 * nama lamanya juga tercetak di sana. Pakai --tanpa-penawaran untuk melewatinya.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg       = getopt('', ['doc:', 'tanpa-penawaran', 'terapkan']);
$terapkan  = array_key_exists('terapkan', $arg);
$ikutTawar = !array_key_exists('tanpa-penawaran', $arg);
$docId     = (int) ($arg['doc'] ?? 0);

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/** Kolom snapshot yang boleh disegarkan, dan asalnya di Master Client.
 *  Sengaja TIDAK memuat cp_name/ktp_pj/phone: itu data penanggung jawab per
 *  dokumen, bukan data perusahaan, dan sah berbeda dari Master Client. */
const KOLOM = [
    'company_name' => 'company_name',
    'address'      => 'address',
    'npwp'         => 'npwp',
    'npwp_no'      => 'npwp',
    'siup'         => 'siup',
];

$sql = "SELECT d.id, d.skp_no, d.doc_type, d.status, d.snapshot_json, d.offer_id,
               COALESCE(d.client_id, o.client_id, t.client_id) AS cid,
               o.id AS oid, o.offer_no, o.snapshot_json AS osnap
          FROM skp_documents d
          LEFT JOIN offers       o ON o.id = d.offer_id
          LEFT JOIN transactions t ON t.id = d.transaction_id
         WHERE d.deleted_at IS NULL
           AND d.snapshot_json IS NOT NULL AND d.snapshot_json <> ''";
if ($docId > 0) $sql .= ' AND d.id = ' . $docId;
$sql .= ' ORDER BY d.id';

$rows = $pdo->query($sql)->fetchAll();
if ($docId > 0 && !$rows) { fwrite(STDERR, "Dokumen #$docId tidak ada, sudah dihapus, atau belum punya salinan beku.\n"); exit(2); }

$cl = $pdo->prepare('SELECT id, company_name, address, npwp, siup FROM master_clients WHERE id = ?');
$uD = $pdo->prepare('UPDATE skp_documents SET snapshot_json = ? WHERE id = ?');
$uO = $pdo->prepare('UPDATE offers        SET snapshot_json = ? WHERE id = ?');

/** Beda antara salinan beku dan Master Client, untuk kolom yang boleh disegarkan. */
$bedanya = static function (array $snap, array $master): array {
    $out = [];
    foreach (KOLOM as $kunci => $asal) {
        if (!array_key_exists($kunci, $snap)) continue;      // surat ini memang tidak memuatnya
        $lama = trim((string) ($snap[$kunci] ?? ''));
        $baru = trim((string) ($master[$asal] ?? ''));
        if ($baru === '' || $lama === $baru) continue;       // kosong di master = jangan dihapus
        $out[$kunci] = [$lama, $baru];
    }
    return $out;
};

$jml = 0;

foreach ($rows as $r) {
    $cid = (int) ($r['cid'] ?? 0);
    if ($cid <= 0) {
        if ($docId > 0) echo "  Dokumen ini tidak tertaut ke Master Client mana pun — tidak ada sumber nama yang benar.\n";
        continue;
    }
    $cl->execute([$cid]);
    $master = $cl->fetch();
    if (!$master) continue;

    $snap = json_decode((string) $r['snapshot_json'], true);
    if (!is_array($snap)) continue;

    $beda  = $bedanya($snap, $master);
    $osnap = $ikutTawar && $r['osnap'] ? json_decode((string) $r['osnap'], true) : null;
    $obeda = is_array($osnap) ? $bedanya($osnap, $master) : [];

    if (!$beda && !$obeda) {
        if ($docId > 0) echo "  Sudah sama dengan Master Client — tidak ada yang perlu disegarkan.\n";
        continue;
    }

    $jml++;
    printf("\n  %-18s %s · %s · Master Client #%d\n",
        $r['skp_no'] ?: ('#' . $r['id']), strtoupper((string) $r['doc_type']), $r['status'], $cid);

    foreach ($beda as $k => [$lama, $baru]) printf("    surat     %-13s %s  →  %s\n", $k, $lama ?: '(kosong)', $baru);
    foreach ($obeda as $k => [$lama, $baru]) printf("    penawaran %-13s %s  →  %s   (%s)\n", $k, $lama ?: '(kosong)', $baru, $r['offer_no']);

    if ((string) $r['status'] === 'signed') {
        echo "    PERHATIAN: dokumen ini SUDAH DITANDATANGANI klien. Yang berubah hanya\n"
           . "    penulisan identitas penyewa; nilai, tanggal, dan tanda tangannya tetap.\n"
           . "    Pastikan nama baru itu memang badan hukum yang sama sebelum menerapkan.\n";
    }

    if (!$terapkan) continue;

    if ($beda) {
        foreach ($beda as $k => [, $baru]) $snap[$k] = $baru;
        $uD->execute([json_encode($snap, JSON_UNESCAPED_UNICODE), (int) $r['id']]);
        audit($pdo, 'update', 'skp_documents', (string) $r['id'],
            array_map(fn($v) => $v[1], $beda), array_map(fn($v) => $v[0], $beda), 'skp');
    }
    if ($obeda) {
        foreach ($obeda as $k => [, $baru]) $osnap[$k] = $baru;
        $uO->execute([json_encode($osnap, JSON_UNESCAPED_UNICODE), (int) $r['oid']]);
        audit($pdo, 'update', 'offers', (string) $r['oid'],
            array_map(fn($v) => $v[1], $obeda), array_map(fn($v) => $v[0], $obeda), 'offers');
    }

    // Dibaca ULANG dari basis data — yang dilaporkan hasil akhirnya, bukan niatnya.
    $u = $pdo->query('SELECT snapshot_json FROM skp_documents WHERE id = ' . (int) $r['id'])->fetchColumn();
    $u = json_decode((string) $u, true);
    printf("    TERSIMPAN — dibaca ulang: Nama Perusahaan di surat = %s\n", (string) ($u['company_name'] ?? '-'));
}

echo "\n";
if ($jml === 0) {
    echo "Tidak ada surat yang identitasnya tertinggal dari Master Client.\n";
} elseif ($terapkan) {
    echo "Selesai — $jml surat disegarkan. Buka ulang PDF-nya dengan Cmd/Ctrl+Shift+R.\n";
} else {
    echo "$jml surat akan disegarkan. Belum ada yang diubah; ulangi dengan --terapkan.\n";
}
