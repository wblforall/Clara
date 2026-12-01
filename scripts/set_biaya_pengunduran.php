<?php
/**
 * Mengubah biaya pengunduran jadwal pameran — angka yang tercetak di NOTE
 * butir 1 Surat Konfirmasi Pameran (SKP) dan di ketentuan Surat Penawaran.
 *
 * Angka itu hidup di DUA tempat yang berbeda sifatnya:
 *
 *   1. Kalimat NOTE pada SKP — satu kalimat baku di dalam kode, dipakai semua
 *      dokumen. Sejak sekarang angkanya dibaca dari tabel settings, jadi
 *      skrip ini cukup menulis satu baris di sana.
 *   2. Ketentuan pada Surat Penawaran — tersimpan per TEMPLATE di basis data
 *      (ADMIN → Kelola Template Penawaran). Tiap template menyimpan kalimatnya
 *      sendiri, dengan susunan kata yang berbeda-beda. Mengubah setelan saja
 *      tidak menyentuhnya; skrip ini menyuntingnya satu per satu.
 *
 * Mengubah satu saja membuat kedua surat bertengkar: client meneken penawaran
 * yang menyebut satu angka, lalu menerima SKP yang menyebut angka lain.
 *
 * Yang diganti hanya nominal di dalam kalimat pengunduran — beserta
 * terbilangnya bila kalimat itu memuatnya. Kalimat lain tidak disentuh, dan
 * nominal lain di kalimat yang sama (mis. denda Rp 250.000) tidak ikut.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang ditulis.
 *
 * Pakai:
 *   php scripts/set_biaya_pengunduran.php --nilai=2500000
 *   php scripts/set_biaya_pengunduran.php --nilai=2500000 --terapkan
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

/** Terbilang bahasa Indonesia, Title Case — dipakai mengganti "(Satu Juta Rupiah)". */
function bp_terbilang(int $n): string
{
    $a = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    $baca = function (int $x) use (&$baca, $a): string {
        if ($x < 12)     return $a[$x];
        if ($x < 20)     return $baca($x - 10) . ' belas';
        if ($x < 100)    return $baca(intdiv($x, 10)) . ' puluh' . ($x % 10 ? ' ' . $baca($x % 10) : '');
        if ($x < 200)    return 'seratus' . ($x % 100 ? ' ' . $baca($x % 100) : '');
        if ($x < 1000)   return $baca(intdiv($x, 100)) . ' ratus' . ($x % 100 ? ' ' . $baca($x % 100) : '');
        if ($x < 2000)   return 'seribu' . ($x % 1000 ? ' ' . $baca($x % 1000) : '');
        if ($x < 1000000) return $baca(intdiv($x, 1000)) . ' ribu' . ($x % 1000 ? ' ' . $baca($x % 1000) : '');
        if ($x < 1000000000) return $baca(intdiv($x, 1000000)) . ' juta' . ($x % 1000000 ? ' ' . $baca($x % 1000000) : '');
        return $baca(intdiv($x, 1000000000)) . ' miliar' . ($x % 1000000000 ? ' ' . $baca($x % 1000000000) : '');
    };
    $t = trim(preg_replace('/\s+/', ' ', $baca($n)));
    return mb_convert_case($t, MB_CASE_TITLE, 'UTF-8') . ' Rupiah';
}

$arg      = getopt('', ['nilai:', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$angka    = preg_replace('/[^0-9]/', '', (string) ($arg['nilai'] ?? ''));
if ($angka === '' || (int) $angka <= 0) {
    fwrite(STDERR, "Sebutkan nilainya: --nilai=2500000\n");
    exit(2);
}
$nilai = (int) $angka;
$rp    = number_format($nilai, 0, ',', '.');
$kata  = bp_terbilang($nilai);

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$lama = (string) ($pdo->query("SELECT value FROM settings WHERE `key` = 'biaya_pengunduran' LIMIT 1")
                      ->fetchColumn() ?: '');
$lamaRp = $lama !== '' ? number_format((int) $lama, 0, ',', '.') : '1.000.000 (bawaan — belum pernah disetel)';

echo "\nBIAYA PENGUNDURAN JADWAL PAMERAN\n" . str_repeat('=', 74) . "\n";
printf("  Sekarang : Rp %s\n  Menjadi  : Rp %s  (%s)\n\n", $lamaRp, $rp, $kata);

// ── 1. NOTE pada SKP ───────────────────────────────────────────────────────
echo "  1. NOTE butir 1 pada Surat Konfirmasi Pameran\n";
echo "     Jika penyewa melakukan pengunduran jadwal dari tanggal masa sewa yang\n"
   . "     tertulis di kontrak maka akan dikenakan biaya Rp $rp,- di luar total\n"
   . "     harga sewa pameran.\n";
echo "     Berlaku untuk SELURUH SKP yang dicetak sesudah ini, termasuk yang\n"
   . "     nomornya sudah terbit — kalimat NOTE memang dibaca saat mencetak.\n\n";

// ── 2. Ketentuan pada template Surat Penawaran ─────────────────────────────
// Kalimatnya dicari dari maknanya, bukan dari bunyinya: ada empat susunan kata
// yang berbeda di basis data, dan yang berikutnya pasti berbeda lagi.
$polaKalimat = '/pengundur|mengundurkan jadwal/i';
$gantiNominal = function (string $s) use ($rp, $kata): string {
    // Nominal + terbilang dalam kurung yang MENEMPEL di belakangnya.
    $s = preg_replace(
        '/Rp\s*[\d.,]+,-\s*\(\s*[^)]*Rupiah\s*\)/iu',
        'Rp ' . $rp . ',- (' . $kata . ')',
        $s, 1, $n
    );
    if ($n > 0) return $s;
    // Tanpa terbilang.
    return preg_replace('/Rp\s*[\d.,]+,-/u', 'Rp ' . $rp . ',-', $s, 1);
};

$rows = $pdo->query('SELECT id, property_id, name, status, terms_json FROM offer_templates ORDER BY property_id, id')
            ->fetchAll();
$prop = $pdo->query('SELECT id, name FROM properties')->fetchAll(PDO::FETCH_KEY_PAIR);

$ubah = [];
foreach ($rows as $r) {
    $terms = json_decode((string) $r['terms_json'], true);
    if (!is_array($terms)) continue;
    $baru = $terms; $kena = [];
    foreach ($terms as $i => $t) {
        if (!is_string($t) || !preg_match($polaKalimat, $t)) continue;
        if (!preg_match('/Rp\s*[\d.,]+,-/u', $t)) continue;
        $g = $gantiNominal($t);
        if ($g !== $t) { $baru[$i] = $g; $kena[] = [$i, $t, $g]; }
    }
    if ($kena) $ubah[] = ['row' => $r, 'terms' => $baru, 'kena' => $kena];
}

echo "  2. Ketentuan pada template Surat Penawaran — " . count($ubah) . " template\n";
if (!$ubah) {
    echo "     (tidak ada template yang memuat kalimat pengunduran dengan nominal)\n";
}
foreach ($ubah as $u) {
    printf("\n     [%d] %s · %s%s\n", $u['row']['id'],
        $prop[(int) $u['row']['property_id']] ?? ('properti ' . $u['row']['property_id']),
        $u['row']['name'], $u['row']['status'] === 'active' ? '' : ' (nonaktif)');
    foreach ($u['kena'] as [$i, $sebelum, $sesudah]) {
        echo "         sebelum : $sebelum\n";
        echo "         sesudah : $sesudah\n";
    }
}
echo "\n";

if (!$terapkan) {
    echo "  SIMULASI — belum ada yang diubah. Tambahkan --terapkan untuk menyimpan.\n\n";
    exit(1);
}

$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute(['biaya_pengunduran', (string) $nilai]);

    $up = $pdo->prepare('UPDATE offer_templates SET terms_json = ?, updated_at = NOW() WHERE id = ?');
    foreach ($ubah as $u) {
        $up->execute([json_encode($u['terms'], JSON_UNESCAPED_UNICODE), (int) $u['row']['id']]);
    }

    audit($pdo, 'update', 'settings', 'biaya_pengunduran',
        ['nilai' => $nilai, 'template_disunting' => count($ubah)],
        ['nilai' => $lama !== '' ? (int) $lama : 1000000], 'admin');
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'GAGAL: ' . $e->getMessage() . "\nTidak ada yang tersimpan.\n");
    exit(1);
}

// ── Dibaca ULANG dari basis data ───────────────────────────────────────────
$cek = (string) ($pdo->query("SELECT value FROM settings WHERE `key` = 'biaya_pengunduran' LIMIT 1")
                     ->fetchColumn() ?: '');
$sisa = (int) $pdo->query("SELECT COUNT(*) FROM offer_templates
                            WHERE terms_json REGEXP 'pengundur|mengundurkan jadwal'
                              AND terms_json LIKE '%1.000.000%'")->fetchColumn();

echo "  TERSIMPAN — dibaca ulang dari basis data:\n";
printf("    settings.biaya_pengunduran : %s\n", $cek !== '' ? 'Rp ' . number_format((int) $cek, 0, ',', '.') : '(kosong!)');
printf("    Template penawaran disunting: %d\n", count($ubah));
printf("    Template yang masih menyebut Rp 1.000.000 di kalimat pengunduran: %d\n", $sisa);
echo "\n  Buka pratinjau salah satu SKP untuk memastikan NOTE butir 1 sudah berubah.\n\n";
