<?php
/**
 * Menata ulang PIC sebuah properti: memindahkan orang, lalu membagi porsi target.
 *
 * Porsi target menentukan berapa target tiap orang di papan Achievement dan
 * Laporan PIC — target properti DIKALIKAN porsinya. Jumlah porsi seluruh PIC
 * sebuah properti seharusnya pas 100%; kalau lebih, target tiap orang jadi
 * lebih besar daripada target propertinya sendiri dan tidak ada satu angka pun
 * di laporan yang bisa dipercaya. Itu yang terjadi saat skrip ini dibuat:
 * e-Walk berjumlah 135%, Pentacity 110%.
 *
 * Memindahkan orang TIDAK memindahkan barisnya. Baris Master PIC adalah kunci
 * pencocokan transaksi dan laporan di properti asalnya; kalau ia ikut pindah,
 * seluruh pencapaian lamanya hilang dari Laporan PIC properti itu. Jadi yang
 * dibuat baris BARU di properti tujuan, dan baris lamanya dinonaktifkan —
 * riwayatnya tetap utuh dan tetap bisa ditelusuri.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang ditulis.
 *
 * Pakai:
 *   php scripts/susun_pic.php \
 *       --pindah="Shinta:Pentacity>e-Walk" \
 *       --porsi="e-Walk:Muslimin=35,Rosita=35,Shinta=30" \
 *       --porsi="Pentacity:Sagap=35,Alfa=35,Evan=30"
 *   ... tambahkan --terapkan bila sudah cocok.
 *
 * Nama properti boleh disingkat ("ewalk", "pc") atau ditulis angkanya ("1").
 * Nama PIC dicocokkan dengan nama panggilan MAUPUN nama lengkapnya, jadi
 * "Rosita" menemukan PIC yang di sistem bernama "Sita".
 *
 * PIC lain di properti yang porsinya disebut akan dinolkan — porsinya memang
 * harus berjumlah 100%. Mereka tidak dihapus dan tidak dinonaktifkan: namanya
 * tetap bisa dipilih sebagai PIC dan transaksinya tetap terhitung, hanya tidak
 * lagi membawa target sendiri.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

$arg      = getopt('', ['pindah:', 'porsi:', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$pindahIn = (array) ($arg['pindah'] ?? []);
$porsiIn  = (array) ($arg['porsi']  ?? []);
if (isset($arg['pindah']) && is_string($arg['pindah'])) $pindahIn = [$arg['pindah']];
if (isset($arg['porsi'])  && is_string($arg['porsi']))  $porsiIn  = [$arg['porsi']];

if (!$pindahIn && !$porsiIn) {
    fwrite(STDERR, "Sebutkan --pindah dan/atau --porsi. Lihat keterangan di atas berkas ini.\n");
    exit(2);
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$props = $pdo->query('SELECT id, name FROM properties ORDER BY id')->fetchAll();
$namaProp = [];
foreach ($props as $p) $namaProp[(int) $p['id']] = (string) $p['name'];

/** "e-Walk", "ewalk", "pc", "2" → id properti. */
$cariProp = function (string $s) use ($props): int {
    $s = trim($s);
    if ($s === '') return 0;
    if (ctype_digit($s)) return (int) $s;
    $k = fn(string $v): string => strtolower(preg_replace('/[^a-z0-9]+/i', '', $v));
    foreach ($props as $p) if ($k((string) $p['name']) === $k($s)) return (int) $p['id'];
    foreach ($props as $p) if (str_contains($k((string) $p['name']), $k($s))) return (int) $p['id'];
    return 0;
};

/** Nama panggilan ATAU nama lengkap, huruf besar-kecil & tanda baca diabaikan. */
$cariPic = function (int $pid, string $nama) use ($pdo): ?array {
    $st = $pdo->prepare('SELECT * FROM master_pic WHERE property_id = ? ORDER BY (status = \'active\') DESC, id');
    $st->execute([$pid]);
    $k = fn(string $v): string => strtolower(preg_replace('/[^a-z0-9]+/i', '', $v));
    foreach ($st->fetchAll() as $r) {
        if ($k((string) $r['name']) === $k($nama)) return $r;
        if (trim((string) ($r['full_name'] ?? '')) !== '' && $k((string) $r['full_name']) === $k($nama)) return $r;
    }
    return null;
};

$persen = fn($v) => rtrim(rtrim(number_format((float) $v * 100, 2, ',', '.'), '0'), ',') . '%';

echo "\nSUSUN PIC\n" . str_repeat('=', 78) . "\n";
echo '  Mode : ' . ($terapkan ? 'TERAPKAN' : 'hanya melihat') . "\n";

// ── 1. Perpindahan orang ───────────────────────────────────────────────────
$rencanaPindah = [];
foreach ($pindahIn as $baris) {
    if (!preg_match('/^\s*([^:]+):\s*([^>]+)>\s*(.+)$/u', (string) $baris, $m)) {
        fwrite(STDERR, "Bentuk --pindah salah: \"$baris\". Contoh: --pindah=\"Shinta:Pentacity>e-Walk\"\n");
        exit(2);
    }
    [$nama, $dariS, $keS] = [trim($m[1]), trim($m[2]), trim($m[3])];
    $dari = $cariProp($dariS); $ke = $cariProp($keS);
    if (!isset($namaProp[$dari]) || !isset($namaProp[$ke])) {
        fwrite(STDERR, "Properti \"$dariS\" atau \"$keS\" tidak dikenal.\n"); exit(2);
    }
    $asal = $cariPic($dari, $nama);
    if (!$asal) { fwrite(STDERR, "PIC \"$nama\" tidak ada di {$namaProp[$dari]}.\n"); exit(2); }
    $sudah = $cariPic($ke, $nama);

    echo "\n  Pindah: {$asal['name']} — {$namaProp[$dari]} -> {$namaProp[$ke]}\n";
    if ($sudah) {
        echo "    sudah punya baris di {$namaProp[$ke]} (id {$sudah['id']}, {$sudah['status']})"
           . ((string) $sudah['status'] !== 'active' ? ' — akan diaktifkan' : ' — dipakai apa adanya') . "\n";
    } else {
        echo "    baris baru di {$namaProp[$ke]} : jabatan " . ((string) $asal['role_name'] ?: '-')
           . ', komisi ' . ((string) $asal['commission_cat'] ?: '-') . "\n";
    }
    echo "    baris {$namaProp[$dari]} (id {$asal['id']}) dinonaktifkan, porsinya jadi 0%"
       . " — transaksi & surat lamanya tetap utuh\n";
    if ((int) ($asal['user_id'] ?? 0) > 0) {
        $st = $pdo->prepare('SELECT 1 FROM user_properties WHERE user_id = ? AND property_id = ?');
        $st->execute([(int) $asal['user_id'], $ke]);
        echo '    akses login ke ' . $namaProp[$ke] . ' : '
           . ($st->fetchColumn() ? 'sudah ada' : 'ditambahkan') . "\n";
        echo '    akses login ke ' . $namaProp[$dari] . " : DIBIARKAN — bilang bila harus dicabut\n";
    } else {
        echo "    (baris ini tidak tertaut ke akun pengguna mana pun)\n";
    }
    $rencanaPindah[] = ['asal' => $asal, 'dari' => $dari, 'ke' => $ke, 'sudah' => $sudah];
}

// ── 2. Porsi target ────────────────────────────────────────────────────────
$rencanaPorsi = [];
foreach ($porsiIn as $baris) {
    $pos = strpos((string) $baris, ':');
    if ($pos === false) {
        fwrite(STDERR, "Bentuk --porsi salah: \"$baris\". Contoh: --porsi=\"e-Walk:Muslimin=35,Rosita=35\"\n");
        exit(2);
    }
    $pid = $cariProp(substr((string) $baris, 0, $pos));
    if (!isset($namaProp[$pid])) {
        fwrite(STDERR, "Properti pada \"$baris\" tidak dikenal.\n"); exit(2);
    }
    $mau = [];
    foreach (explode(',', substr((string) $baris, $pos + 1)) as $bagian) {
        if (trim($bagian) === '') continue;
        [$n, $v] = array_pad(explode('=', $bagian, 2), 2, null);
        if ($v === null) { fwrite(STDERR, "Porsi \"$bagian\" harus berbentuk Nama=35.\n"); exit(2); }
        $mau[trim($n)] = (float) str_replace(',', '.', trim((string) $v)) / 100;
    }
    $jml = array_sum($mau);
    $rencanaPorsi[] = ['pid' => $pid, 'mau' => $mau];

    echo "\n  Porsi target — {$namaProp[$pid]}\n";
    if (abs($jml - 1.0) > 0.0001) {
        echo '    PERHATIAN: jumlahnya ' . $persen($jml) . ", seharusnya 100%.\n";
    }
}

/** Keadaan satu properti setelah seluruh rencana dijalankan, untuk ditampilkan. */
$tabel = function (int $pid, array $mau) use ($pdo, $cariPic, $persen, $rencanaPindah, $namaProp): void {
    $st = $pdo->prepare("SELECT id, name, full_name, role_name, target_share, status
                           FROM master_pic WHERE property_id = ? ORDER BY name");
    $st->execute([$pid]);
    $rows = $st->fetchAll();

    // PIC yang baru pindah ke sini belum ada barisnya — ditampilkan sebagai baris baru.
    foreach ($rencanaPindah as $pd) {
        if ($pd['ke'] !== $pid || $pd['sudah']) continue;
        $rows[] = ['id' => 0, 'name' => $pd['asal']['name'], 'full_name' => $pd['asal']['full_name'],
                   'role_name' => $pd['asal']['role_name'], 'target_share' => 0, 'status' => 'active'];
    }

    $cocok = function (array $r) use ($mau): ?float {
        $k = fn(string $v): string => strtolower(preg_replace('/[^a-z0-9]+/i', '', $v));
        foreach ($mau as $n => $v) {
            if ($k((string) $r['name']) === $k($n)) return $v;
            if (trim((string) ($r['full_name'] ?? '')) !== '' && $k((string) $r['full_name']) === $k($n)) return $v;
        }
        return null;
    };
    $nonaktif = [];
    foreach ($rencanaPindah as $pd) if ($pd['dari'] === $pid) $nonaktif[(int) $pd['asal']['id']] = true;

    printf("    %-16s %-16s %-10s %s\n", 'PIC', 'Jabatan', 'sekarang', 'menjadi');
    foreach ($rows as $r) {
        $lama = (float) $r['target_share'];
        $baru = $cocok($r);
        $mati = isset($nonaktif[(int) $r['id']]);
        if ($mati) $baru = 0.0;
        elseif ($baru === null) $baru = ((string) $r['status'] === 'active' && $lama > 0) ? 0.0 : $lama;
        $tanda = $mati ? '  (dinonaktifkan)'
               : ((int) $r['id'] === 0 ? '  (baris baru)'
               : ((string) $r['status'] !== 'active' ? '  (nonaktif)' : ''));
        if (abs($lama - $baru) < 0.00001 && $tanda === '') continue;
        printf("    %-16s %-16s %-10s %s%s\n", mb_substr((string) $r['name'], 0, 16),
               mb_substr((string) ($r['role_name'] ?: '-'), 0, 16), $persen($lama), $persen($baru), $tanda);
    }
};

foreach ($rencanaPorsi as $r) { echo "\n  Rincian — {$namaProp[$r['pid']]}\n"; $tabel($r['pid'], $r['mau']); }

if (!$terapkan) {
    echo "\n  Belum ada yang diubah; ulangi dengan --terapkan.\n\n";
    exit(0);
}

// ── Tulis ──────────────────────────────────────────────────────────────────
$pdo->beginTransaction();
try {
    foreach ($rencanaPindah as $pd) {
        $asal = $pd['asal'];
        if ($pd['sudah']) {
            $pdo->prepare("UPDATE master_pic SET status = 'active', updated_at = NOW() WHERE id = ?")
                ->execute([(int) $pd['sudah']['id']]);
        } else {
            $pdo->prepare('INSERT INTO master_pic (property_id, name, full_name, role_name, email, phone,
                                  commission_cat, show_achievement, target_share, color, status, user_id,
                                  show_in_offer, created_at, updated_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, \'active\', ?, ?, NOW(), NOW())')
                ->execute([$pd['ke'], $asal['name'], $asal['full_name'], $asal['role_name'],
                           $asal['email'], $asal['phone'], $asal['commission_cat'],
                           (int) $asal['show_achievement'], $asal['color'],
                           ($asal['user_id'] ?: null), (int) $asal['show_in_offer']]);
        }
        $pdo->prepare("UPDATE master_pic SET status = 'inactive', target_share = 0, updated_at = NOW() WHERE id = ?")
            ->execute([(int) $asal['id']]);
        if ((int) ($asal['user_id'] ?? 0) > 0) {
            $pdo->prepare('INSERT IGNORE INTO user_properties (user_id, property_id) VALUES (?, ?)')
                ->execute([(int) $asal['user_id'], $pd['ke']]);
        }
        audit($pdo, 'update', 'master_pic', (string) $asal['id'],
            ['pindah' => $asal['name'], 'dari' => $pd['dari'], 'ke' => $pd['ke']], [], 'admin');
    }

    foreach ($rencanaPorsi as $r) {
        $pid = $r['pid'];
        // Semua yang aktif dinolkan dulu, lalu yang disebut diisi — dengan begitu
        // jumlahnya tidak mungkin melebihi 100% gara-gara nama yang terlewat.
        $pdo->prepare("UPDATE master_pic SET target_share = 0, updated_at = NOW()
                        WHERE property_id = ? AND status = 'active' AND target_share > 0")
            ->execute([$pid]);
        foreach ($r['mau'] as $nama => $v) {
            $pic = $cariPic($pid, $nama);
            if (!$pic) throw new RuntimeException("PIC \"$nama\" tidak ada di {$namaProp[$pid]}.");
            $pdo->prepare('UPDATE master_pic SET target_share = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$v, (int) $pic['id']]);
        }
        audit($pdo, 'update', 'master_pic', 'porsi-' . $pid, ['porsi' => $r['mau']], [], 'admin');
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'GAGAL: ' . $e->getMessage() . "\nTidak ada yang tersimpan.\n");
    exit(1);
}

// ── Dibaca ULANG dari basis data ───────────────────────────────────────────
echo "\n  TERSIMPAN — dibaca ulang dari basis data:\n";
foreach ($namaProp as $pid => $nm) {
    $st = $pdo->prepare("SELECT name, role_name, target_share FROM master_pic
                          WHERE property_id = ? AND status = 'active' AND target_share > 0
                       ORDER BY target_share DESC, name");
    $st->execute([$pid]);
    $rows = $st->fetchAll();
    if (!$rows) continue;
    $jml = 0.0;
    echo "\n    $nm\n";
    foreach ($rows as $r) {
        $jml += (float) $r['target_share'];
        printf("      %-16s %-16s %s\n", $r['name'], (string) ($r['role_name'] ?: '-'), $persen($r['target_share']));
    }
    printf("      %-33s %s%s\n", 'JUMLAH', $persen($jml), abs($jml - 1.0) > 0.0001 ? '   <- bukan 100%!' : '');
}
echo "\n  Selesai.\n\n";
