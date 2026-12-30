<?php
/**
 * Menambah akun sales baru dengan MENYALIN setelan orang yang sudah ada.
 *
 * Membuat satu akun sales menyentuh empat tabel sekaligus — users,
 * user_properties, master_pic, user_permissions — dan satu saja yang terlewat,
 * akibatnya baru ketahuan berhari-hari kemudian: namanya tidak muncul di
 * pilihan PIC Surat Penawaran, atau dokumennya terbit tapi income-nya tidak
 * masuk papan Achievement. Permintaan yang datang pun selalu berbunyi sama:
 * "buat persis seperti si anu". Jadi itulah yang dikerjakan skrip ini —
 * menyalin, bukan mengetik ulang.
 *
 * Yang DISALIN dari contoh : role, status, properti yang boleh diakses,
 *                            jabatan, kategori komisi, porsi target, tampil di
 *                            pilihan PIC & papan Achievement, izin tambahan.
 * Yang BARU untuk orang ini: nama, nama lengkap, email, nomor WhatsApp, warna.
 *
 * Password awalnya acak (dicetak sekali di akhir) dan wajib diganti saat login pertama — sama persis
 * dengan yang ditetapkan halaman Pengguna.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang ditulis.
 *
 * Pakai:
 *   php scripts/tambah_sales.php --contoh=Hanisah --nama=Maria \
 *       --email=christinmantiriwork@gmail.com
 *   php scripts/tambah_sales.php --contoh=Hanisah --nama=Maria \
 *       --email=christinmantiriwork@gmail.com --lengkap="Maria Christin Mantiri" \
 *       --wa=0812xxxxxxx --terapkan
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';

/** Daftar warna PIC — disalin dari app/pages/users.php supaya warnanya
 *  dipilih dengan aturan yang sama dengan halaman Pengguna. */
const TS_WARNA = ['#FBCFE8', '#D8DEE8', '#BBF7D0', '#FECACA', '#BFDBFE', '#DDD6FE', '#FED7AA', '#99F6E4'];

function ts_warna_bebas(PDO $pdo, int $pid): string
{
    $st = $pdo->prepare('SELECT color FROM master_pic WHERE property_id = ? AND color IS NOT NULL');
    $st->execute([$pid]);
    $pakai = array_map('strtoupper', array_filter((array) $st->fetchAll(PDO::FETCH_COLUMN)));
    foreach (TS_WARNA as $w) if (!in_array($w, $pakai, true)) return $w;
    return TS_WARNA[0];
}

$arg      = getopt('', ['contoh:', 'nama:', 'email:', 'lengkap:', 'wa:', 'target:', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$contoh   = trim((string) ($arg['contoh'] ?? ''));
$nama     = trim((string) ($arg['nama']   ?? ''));
$email    = trim((string) ($arg['email']  ?? ''));
$lengkap  = array_key_exists('lengkap', $arg) ? trim((string) $arg['lengkap']) : null;
$wa       = array_key_exists('wa', $arg) ? trim((string) $arg['wa']) : null;

if ($contoh === '' || $nama === '' || $email === '') {
    fwrite(STDERR, "Sebutkan ketiganya:\n"
        . "  php scripts/tambah_sales.php --contoh=Hanisah --nama=Maria --email=orang@contoh.com\n");
    exit(2);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Email \"$email\" tidak berbentuk alamat email yang sah.\n"); exit(2);
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$rp = static fn($v) => number_format((float) $v, 0, ',', '.');

// ── Contoh yang mau disalin ────────────────────────────────────────────────
$st = $pdo->prepare('SELECT id, name, full_name, email, role, status FROM users WHERE name = ? OR email = ? LIMIT 1');
$st->execute([$contoh, $contoh]);
$src = $st->fetch();
if (!$src) { fwrite(STDERR, "Contoh \"$contoh\" tidak ditemukan di daftar Pengguna.\n"); exit(2); }

$st = $pdo->prepare('SELECT property_id FROM user_properties WHERE user_id = ? ORDER BY property_id');
$st->execute([(int) $src['id']]);
$props = array_map('intval', (array) $st->fetchAll(PDO::FETCH_COLUMN));

$st = $pdo->prepare('SELECT * FROM master_pic WHERE user_id = ? ORDER BY property_id');
$st->execute([(int) $src['id']]);
$picSrc = $st->fetchAll();

$st = $pdo->prepare('SELECT permission FROM user_permissions WHERE user_id = ?');
$st->execute([(int) $src['id']]);
$izin = (array) $st->fetchAll(PDO::FETCH_COLUMN);

$namaProp = $pdo->query('SELECT id, name FROM properties')->fetchAll(PDO::FETCH_KEY_PAIR);

// ── Yang sudah ada tidak dibuat dua kali ───────────────────────────────────
$st = $pdo->prepare('SELECT id, name, email FROM users WHERE email = ?');
$st->execute([$email]);
if ($ada = $st->fetch()) {
    fwrite(STDERR, "BERHENTI: email itu sudah dipakai akun \"{$ada['name']}\" (id {$ada['id']}).\n"
                 . "Buka Pengguna dan perbaiki akun itu, jangan membuat akun kedua.\n");
    exit(2);
}
foreach ($props as $pid) {
    $st = $pdo->prepare('SELECT id, user_id FROM master_pic WHERE property_id = ? AND name = ?');
    $st->execute([$pid, $nama]);
    if ($p = $st->fetch()) {
        fwrite(STDERR, "BERHENTI: sudah ada Master PIC bernama \"$nama\" di "
            . ($namaProp[$pid] ?? "properti $pid") . " (id {$p['id']}).\n"
            . "Nama PIC adalah kunci pencocokan transaksi & laporan — dua baris dengan nama\n"
            . "sama akan memecah income orang yang sama jadi dua. Pakai nama lain, atau\n"
            . "tautkan baris yang sudah ada itu ke akun barunya lewat halaman Pengguna.\n");
        exit(2);
    }
}

// ── Laporan rencana ────────────────────────────────────────────────────────
echo "\nTAMBAH SALES BARU — menyalin setelan \"{$src['name']}\"\n" . str_repeat('=', 74) . "\n";
printf("  Akun          : %s <%s>\n", $nama, $email);
printf("  Nama lengkap  : %s\n", $lengkap !== null && $lengkap !== '' ? $lengkap : '(kosong — surat memakai "' . $nama . '")');
printf("  Role / status : %s / %s   (ikut %s)\n", $src['role'], $src['status'], $src['name']);
printf("  Password awal : acak, dicetak sekali setelah disimpan — wajib diganti saat login pertama\n");
printf("  Akses properti: %s\n", $props
    ? implode(', ', array_map(fn($p) => $namaProp[$p] ?? "#$p", $props)) : '(tidak ada!)');
if (!$picSrc) {
    echo "\n  PERHATIAN: contoh \"{$src['name']}\" tidak punya baris Master PIC, jadi akun baru\n"
       . "  ini pun tidak akan punya. Ia bisa login, tetapi namanya TIDAK muncul di pilihan\n"
       . "  PIC Surat Penawaran dan tidak ikut terhitung di Laporan PIC.\n";
}
foreach ($picSrc as $p) {
    $pid = (int) $p['property_id'];
    $tgt = array_key_exists('target', $arg) ? (float) $arg['target'] / 100 : (float) $p['target_share'];
    printf("\n  Master PIC — %s\n", $namaProp[$pid] ?? "properti $pid");
    printf("    Nama PIC          : %s\n", $nama);
    printf("    Jabatan           : %s\n", (string) $p['role_name']);
    printf("    Kategori komisi   : %s\n", (string) $p['commission_cat']);
    printf("    Porsi target      : %s%%\n", rtrim(rtrim(number_format($tgt * 100, 2, ',', '.'), '0'), ','));
    printf("    Nomor WhatsApp    : %s\n", $wa !== null && $wa !== '' ? $wa : '(kosong — bisa diisi nanti di Pengguna)');
    printf("    Muncul di pilihan PIC Surat Penawaran : %s\n", !empty($p['show_in_offer']) ? 'ya' : 'tidak');
    printf("    Tampil di papan Achievement           : %s\n", !empty($p['show_achievement']) ? 'ya' : 'tidak');
    printf("    Warna di kalender : %s\n", ts_warna_bebas($pdo, $pid));
}
printf("\n  Izin tambahan : %s\n\n", $izin ? implode(', ', $izin) : '(tidak ada — hanya izin bawaan peran)');

if (!$terapkan) {
    echo "  SIMULASI — belum ada yang dibuat. Tambahkan --terapkan untuk menyimpan.\n\n";
    exit(1);
}

// ── Tulis ──────────────────────────────────────────────────────────────────
$sandiAwal = password_sementara();
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO users (name, full_name, email, password_hash, role, status,
                                      must_change_password, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, 1, NOW(), NOW())')
        ->execute([$nama, ($lengkap !== null && $lengkap !== '') ? $lengkap : null, $email,
                   password_hash($sandiAwal, PASSWORD_DEFAULT), $src['role'], $src['status']]);
    $uid = (int) $pdo->lastInsertId();

    $insProp = $pdo->prepare('INSERT INTO user_properties (user_id, property_id) VALUES (?, ?)');
    foreach ($props as $pid) $insProp->execute([$uid, $pid]);

    foreach ($picSrc as $p) {
        $pid = (int) $p['property_id'];
        $tgt = array_key_exists('target', $arg) ? (float) $arg['target'] / 100 : (float) $p['target_share'];
        $pdo->prepare('INSERT INTO master_pic (property_id, name, full_name, role_name, email, phone,
                              commission_cat, show_achievement, target_share, color, status, user_id,
                              show_in_offer, created_at, updated_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')
            ->execute([$pid, $nama, ($lengkap !== null && $lengkap !== '') ? $lengkap : null,
                       $p['role_name'], $email, ($wa !== null && $wa !== '') ? $wa : null,
                       $p['commission_cat'], (int) $p['show_achievement'], $tgt,
                       ts_warna_bebas($pdo, $pid), $p['status'], $uid, (int) $p['show_in_offer']]);
    }

    $insIzin = $pdo->prepare('INSERT INTO user_permissions (user_id, permission) VALUES (?, ?)');
    foreach ($izin as $z) $insIzin->execute([$uid, $z]);

    audit($pdo, 'create', 'users', (string) $uid,
        ['nama' => $nama, 'email' => $email, 'role' => $src['role'],
         'disalin_dari' => $src['name'], 'properti' => $props], [], 'admin');
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "GAGAL: " . $e->getMessage() . "\nTidak ada yang tersimpan.\n");
    exit(1);
}

// ── Dibaca ULANG dari basis data — yang dilaporkan hasilnya, bukan niatnya ──
$st = $pdo->prepare('SELECT id, name, full_name, email, role, status, must_change_password FROM users WHERE id = ?');
$st->execute([$uid]);
$u = $st->fetch();
$st = $pdo->prepare('SELECT property_id, name, role_name, phone, target_share, color, show_in_offer,
                            show_achievement, status FROM master_pic WHERE user_id = ? ORDER BY property_id');
$st->execute([$uid]);
$pics = $st->fetchAll();

echo "  TERSIMPAN — dibaca ulang dari basis data:\n";
printf("    Pengguna #%d  %s <%s>  peran %s, %s\n", $u['id'], $u['name'], $u['email'], $u['role'], $u['status']);
printf("    Nama lengkap : %s\n", (string) ($u['full_name'] ?: '(kosong)'));
printf("    Password     : %s%s\n", $sandiAwal, $u['must_change_password'] ? ' — wajib diganti saat login pertama' : '');
foreach ($pics as $p) {
    printf("    Master PIC   : %s di %s · %s · target %s%% · warna %s%s%s\n",
        $p['name'], $namaProp[(int) $p['property_id']] ?? ('properti ' . $p['property_id']),
        $p['role_name'],
        rtrim(rtrim(number_format((float) $p['target_share'] * 100, 2, ',', '.'), '0'), ','),
        $p['color'],
        !empty($p['show_in_offer']) ? ' · muncul di pilihan PIC' : '',
        !empty($p['show_achievement']) ? ' · tampil di Achievement' : '');
}
echo "\n  Beri tahu yang bersangkutan: login dengan emailnya, password di atas,\n"
   . "  lalu ganti password saat diminta.\n\n";
