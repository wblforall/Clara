<?php
require_once __DIR__ . '/daftar.php';

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Daftar baku Tipe Unit (Exhibition/Casual Leasing) — controlled vocabulary
 * untuk dropdown di Master Unit. Mengganti input teks bebas (sumber typo &
 * variasi: "Puschart", "Island L1/L2", singkatan "FC/SC/PC"). Per-properti,
 * dikelola lewat Master Tipe Unit (tabel master_cl_unit_types, migrasi 034).
 * Fallback ke daftar statis bila tabel belum ada/kosong (aman sebelum migrasi).
 * Acuan tunggal; dipakai juga utk template Surat Penawaran per tipe unit.
 */
function cl_unit_types(?PDO $pdo = null, ?int $propertyId = null): array
{
    $fallback = [
        'Fashion Booth', 'Food Stall', 'Food Court', 'Snack Corner', 'Pushcart',
        'Island', 'Circle', 'Free Standing', 'Atrium', 'Playground', 'Photobox',
        'Leasable Area', 'Parking Area',
    ];
    if (!$pdo) return $fallback;
    try {
        $pid = $propertyId ?? (function_exists('current_property_id') ? current_property_id() : 0);
        $st = $pdo->prepare("SELECT name FROM master_cl_unit_types WHERE property_id = ? AND status = 'active' ORDER BY sort_order ASC, name ASC");
        $st->execute([(int) $pid]);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
        return $rows ?: $fallback;
    } catch (Throwable $e) {
        return $fallback;
    }
}

/**
 * Daftar lantai baku per properti — dipakai Lantai Exhibition dan Lokasi Gudang.
 * Sumbernya master_lookup_options kategori 'floor' (bisa diubah admin di Kelola
 * Opsi Dropdown), urut dari lantai terbawah. Fallback hanya bila tabel belum diisi.
 */
function floor_options(?PDO $pdo = null, ?int $propertyId = null): array
{
    $fallback = ['LG', 'GF', 'UG', 'FF', 'SF'];
    if (!$pdo) return $fallback;
    try {
        $pid = $propertyId ?? (function_exists('current_property_id') ? current_property_id() : 0);
        $st = $pdo->prepare("SELECT value FROM master_lookup_options WHERE property_id = ? AND category = 'floor' AND status = 'active' ORDER BY sort_order ASC, value ASC");
        $st->execute([(int) $pid]);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
        return $rows ?: $fallback;
    } catch (Throwable $e) {
        return $fallback;
    }
}

/**
 * Potensi bulanan satu unit master — SATU-SATUNYA rumus proyeksi. Master adalah angka
 * proyeksi (realisasi datang dari transaksi), jadi potensi tidak diketik melainkan
 * diturunkan dari tarif. Rumus Media mengikuti AllocationService (qty × slot).
 *
 *   Exhibition : tarif/hari/m² × luas × 30
 *   Gudang     : tarif/m²/bulan × luas
 *   Media      : daily_point tarif × qty × 30 · daily_slot tarif × qty × slot × 30
 *                monthly tarif × qty · fixed tarif
 */
function master_projection(string $type, array $r): float
{
    $num = fn(string $k, float $d = 0.0) => (float) ($r[$k] ?? $d);
    $v = match ($type) {
        'cl'     => $num('rate') * max(1.0, $num('area_sqm')) * 30,
        'gudang' => $num('monthly_rate') * $num('area_sqm'),
        'media'  => match ((string) ($r['pricing_type'] ?? '')) {
            'daily_slot' => $num('rate') * $num('quantity', 1) * $num('slots', 1) * 30,
            'monthly'    => $num('rate') * $num('quantity', 1),
            'fixed'      => $num('rate'),
            default      => $num('rate') * $num('quantity', 1) * 30,
        },
        default  => 0.0,
    };
    return round($v);
}

/**
 * Batas wajar tarif per m² di master. Di atas angka ini hampir pasti yang diketik adalah
 * total sewa, bukan tarif per m² (Gudang nyata Rp70–220 ribu/m²/bulan, Exhibition
 * Rp150–165 ribu/m²/hari). Tidak menolak simpan — hanya peringatan + notifikasi.
 */
function master_rate_limit(string $type): ?array
{
    return [
        'gudang' => ['kolom' => 'monthly_rate', 'maks' => 500000,  'label' => 'Tarif per m² / bulan', 'saran' => 'isi total sewa sebulan ÷ luas.'],
        'cl'     => ['kolom' => 'rate',         'maks' => 1000000, 'label' => 'Tarif per hari / m²',  'saran' => 'isi tarif per hari per m².'],
    ][$type] ?? null;
}

/**
 * Tarif acuan per properti = tarif yang paling banyak dipakai unit aktif (modus).
 * Unit yang tarifnya berbeda ditandai di notifikasi — bisa salah ketik, bisa juga
 * harga khusus yang perlu disamakan atau dikonfirmasi tim.
 */
function master_rate_reference(array $rows, string $rateCol): ?float
{
    $hitung = [];
    foreach ($rows as $r) {
        $t = round((float) $r[$rateCol], 2);
        if ($t > 0) $hitung[(string) $t] = ($hitung[(string) $t] ?? 0) + 1;
    }
    if (!$hitung) return null;
    arsort($hitung);
    return (float) array_key_first($hitung);
}

/**
 * Data master aktif yang salah isi — untuk notifikasi dashboard. Semuanya berpengaruh
 * ke proyeksi: tarif/luas kosong atau menyimpang, slot/qty keliru, potensi tak sesuai
 * rumus, dan lantai/tipe di luar daftar baku (laporan per lantai/tipe jadi terpecah).
 * Dicocokkan di PHP, bukan JOIN, karena kolom-kolomnya beda collation di produksi.
 *
 * @return list<array{judul:string, type:string, rows:list<array{id:int, code:string, nilai:string}>}>
 */
function master_data_issues(PDO $pdo, int $pid): array
{
    $ambil = function (string $tabel) use ($pdo, $pid): array {
        $st = $pdo->prepare("SELECT * FROM `$tabel` WHERE property_id = ? AND status = 'active' ORDER BY sort_order, code");
        $st->execute([$pid]);
        return $st->fetchAll();
    };
    $rp = fn($v) => 'Rp' . number_format((float) $v, 0, ',', '.');
    $floors = floor_options($pdo, $pid);
    $units  = cl_unit_types($pdo, $pid);

    $data = [
        'cl'     => $ambil('master_cl_units'),
        'gudang' => $ambil('master_gudang'),
        'media'  => $ambil('master_media'),
    ];
    $acuan = [
        'cl'     => master_rate_reference($data['cl'], 'rate'),
        'gudang' => master_rate_reference($data['gudang'], 'monthly_rate'),
    ];
    $rateCol = ['cl' => 'rate', 'gudang' => 'monthly_rate', 'media' => 'rate'];
    $nama    = ['cl' => 'Exhibition', 'gudang' => 'Gudang', 'media' => 'Media'];

    // [judul => [type, rows]] — urutan judul = urutan tampil
    $hasil = [];
    $catat = function (string $judul, string $type, array $r, string $nilai) use (&$hasil) {
        $hasil[$judul]['type'] = $type;
        $hasil[$judul]['rows'][] = ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'nilai' => $nilai];
    };

    foreach ($data as $type => $rows) {
        $n = $nama[$type];
        foreach ($rows as $r) {
            $tarif = (float) $r[$rateCol[$type]];
            $batas = master_rate_limit($type);
            if ($tarif <= 0) {
                $catat("Tarif $n kosong", $type, $r, 'Rp0');
            } elseif ($batas && $tarif > $batas['maks']) {
                $catat("Tarif $n tidak wajar (di atas " . $rp($batas['maks']) . ' — kemungkinan total sewa)', $type, $r, $rp($tarif));
            } elseif (isset($acuan[$type]) && abs($tarif - $acuan[$type]) >= 0.01) {
                $catat("Tarif $n berbeda dari acuan " . $rp($acuan[$type]) . ($type === 'cl' ? '/hari/m²' : '/m²'), $type, $r, $rp($tarif));
            }
            if ($type !== 'media' && (float) $r['area_sqm'] <= 0) {
                $catat("Luas $n kosong", $type, $r, '0 m²');
            }
            if ($type === 'media' && $r['pricing_type'] === 'daily_slot' && (float) $r['slots'] <= 1) {
                $catat('Slot per hari Media belum diisi (tarif per slot)', $type, $r, (float) $r['slots'] . ' slot');
            }
            if ($type === 'media' && $r['pricing_type'] !== 'fixed' && (float) $r['quantity'] <= 0) {
                $catat('Qty Media kosong', $type, $r, '0');
            }
            $rumus = master_projection($type, $r);
            if (abs((float) $r['projection_monthly'] - $rumus) >= 1) {
                $catat("Potensi $n tidak sesuai rumus (terhitung ulang saat disimpan)", $type, $r,
                    $rp($r['projection_monthly']) . ' → ' . $rp($rumus));
            }
        }
    }
    foreach ($data['cl'] as $r) {
        if (!in_array((string) $r['floor'], $floors, true)) $catat('Lantai Exhibition di luar daftar baku', 'cl', $r, (string) $r['floor']);
        if (!in_array((string) $r['unit_type'], $units, true)) $catat('Tipe Unit Exhibition di luar daftar baku', 'cl', $r, (string) ($r['unit_type'] ?? ''));
    }
    foreach ($data['gudang'] as $r) {
        if (!in_array((string) $r['location'], $floors, true)) $catat('Lokasi Gudang di luar daftar baku', 'gudang', $r, (string) $r['location']);
    }

    // Porsi target PIC: target per PIC = porsi × target bulanan, jadi jumlah porsi PIC
    // yang tampil di Achievement harus 100% — kalau tidak, target terbagi kurang/lebih.
    $st = $pdo->prepare("SELECT id, name AS code, target_share FROM master_pic WHERE property_id = ? AND status = 'active' AND show_achievement = 1 AND target_share > 0 ORDER BY target_share DESC, name");
    $st->execute([$pid]);
    $pics = $st->fetchAll();
    $jumlah = array_sum(array_map(fn($r) => (float) $r['target_share'], $pics));
    if ($pics && abs($jumlah - 1) >= 0.0001) {
        $persen = fn($v) => rtrim(rtrim(number_format((float) $v * 100, 2, ',', '.'), '0'), ',') . '%';
        foreach ($pics as $r) {
            $catat('Porsi target PIC berjumlah ' . $persen($jumlah) . ' (seharusnya 100%)', 'pic', $r, $persen($r['target_share']));
        }
    }

    $keluar = [];
    foreach ($hasil as $judul => $isi) {
        $keluar[] = ['judul' => $judul, 'type' => $isi['type'], 'rows' => $isi['rows']];
    }
    return $keluar;
}

function money($value): string
{
    return 'Rp ' . number_format((float) $value, 0, ',', '.');
}

/**
 * Angka BUKAN uang (luas, jumlah bulan, slot, qty) untuk ditampilkan.
 *
 * Kolom luas di database bertipe decimal(12,2), sehingga PDO memulangkannya
 * sebagai "4.00". Dicetak apa adanya ia jadi "4,00 m²" — dibaca orang sebagai
 * ketelitian yang tidak pernah diukur, dan di surat ke client terbaca seolah
 * luasnya hasil pengukuran dua angka di belakang koma. Yang benar: 4 m².
 *
 * Desimal hanya dicetak bila memang ADA isinya — 4,5 tetap 4,5. Pemangkasan
 * nol aman karena koma selalu menghadang rtrim sebelum ia sampai ke pemisah
 * ribuan: "1.000,00" → "1.000", bukan "1.".
 */
function angka($value, int $desimalMaks = 2): string
{
    if ($value === null || $value === '') return '';
    if (!is_numeric($value)) return (string) $value;
    $s = number_format((float) $value, max(0, $desimalMaks), ',', '.');
    if ($desimalMaks > 0 && strpos($s, ',') !== false) {
        $s = rtrim(rtrim($s, '0'), ',');
    }
    return $s;
}

/**
 * Angka rapi untuk ISI KOTAK ISIAN (<input type="number">).
 *
 * Bedanya dengan angka(): pemisah desimalnya TITIK dan tanpa pemisah ribuan,
 * karena itulah satu-satunya bentuk yang diterima <input type="number"> —
 * "4,00" membuat kotaknya tampil kosong di browser.
 *
 * Dipakai supaya kotak Luas tidak lagi menyodorkan "4.00" kepada sales yang
 * cuma mengetik 4.
 */
function angka_input($value, int $desimalMaks = 2): string
{
    if ($value === null || $value === '') return '';
    if (!is_numeric($value)) return (string) $value;
    $s = number_format((float) $value, max(0, $desimalMaks), '.', '');
    if ($desimalMaks > 0 && strpos($s, '.') !== false) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return $s === '' || $s === '-' ? '0' : $s;
}

/** Angka rapi + satuan, kosong bila nilainya nol/kosong. Mis. angka_satuan(4, 'm²'). */
function angka_satuan($value, string $satuan = 'm²', string $bilaKosong = '-'): string
{
    if ($value === null || $value === '' || (float) $value == 0.0) return $bilaKosong;
    return angka($value) . ' ' . $satuan;
}

/**
 * Buang baris rincian harga yang isinya terbaca dua kali.
 *
 * Tabel "Rincian Pembayaran Sewa" menurunkan satu nilai bertahap: tarif →
 * harga per bulan → nilai sewa → total. Pada kontrak 1 bulan tanpa listrik &
 * tanpa diskon, tahap-tahap itu nilainya PERSIS SAMA, sehingga surat mencetak
 * angka yang sama dua-tiga kali dengan nama berbeda:
 *
 *     b. Biaya Sewa / Bulan (4 m² x Rp 3.600.000) ... Rp 14.400.000
 *     c. Nilai Sewa                               ... Rp 14.400.000
 *
 * Client membaca dua baris itu sebagai dua tagihan, atau menghabiskan waktu
 * mencari bedanya — dan tidak ada bedanya. Baris turunan yang nilainya sama
 * dengan baris sesudahnya dilebur: barisnya hilang, keterangan dalam kurung
 * ("4 m² x Rp 3.600.000") pindah ke baris yang bertahan, sehingga tidak ada
 * keterangan yang ikut hilang.
 *
 * Yang DILEBUR hanya baris bertanda lebur = true (tarif / per bulan / nilai
 * sewa / total). Baris PPN, listrik, diskon, deposit, dan service charge tidak
 * pernah disentuh walau angkanya kebetulan sama.
 *
 * Tidak mengubah satu pun nominal — hanya memilih baris mana yang dicetak.
 * Jumlah yang ditagih tetap sama persis.
 *
 * @param array<int,array{label:string,note?:string,amount:float,lebur?:bool}> $baris
 * @return array<int,array{label:string,note:string,amount:float}>
 */
function clara_rincian_rapi(array $baris): array
{
    $baris = array_values($baris);
    $n = count($baris);
    $buang = [];

    for ($i = 0; $i < $n; $i++) {
        if (isset($buang[$i]) || empty($baris[$i]['lebur'])) continue;
        // Baris berikutnya yang juga boleh dilebur; baris lain (PPN, listrik)
        // memutus rantai supaya "Nilai Sewa" tidak dilebur ke "Total" yang
        // sudah ditambah listrik.
        $j = $i + 1;
        while ($j < $n && isset($buang[$j])) $j++;
        if ($j >= $n || empty($baris[$j]['lebur'])) continue;

        // Dibandingkan dalam rupiah bulat: selisih pembulatan setengah rupiah
        // bukan perbedaan yang berarti bagi pembaca surat.
        if (round((float) $baris[$i]['amount']) !== round((float) $baris[$j]['amount'])) continue;

        $catatan = trim((string) ($baris[$i]['note'] ?? ''));
        if ($catatan !== '' && trim((string) ($baris[$j]['note'] ?? '')) === '') {
            $baris[$j]['note'] = $catatan;
        }
        $buang[$i] = true;
    }

    $hasil = [];
    foreach ($baris as $i => $b) {
        if (isset($buang[$i])) continue;
        $b['note'] = (string) ($b['note'] ?? '');
        $hasil[] = $b;          // kunci lain (gaya warna, teks non-uang) ikut utuh
    }
    return $hasil;
}

/**
 * Parse input nominal rupiah dari form menjadi float, aman terhadap pemisah
 * ribuan & desimal. Konvensi Indonesia: titik = ribuan, koma = desimal.
 * Mengganti pola lama preg_replace('/\D/','',..) yang MEMBUANG titik desimal
 * sehingga "1500000.50" salah jadi 150000050 (~100x). Lihat temuan review #3/#5.
 */
function parse_rupiah($raw): float
{
    $s = trim((string) $raw);
    if ($s === '') return 0.0;
    // Buang semua kecuali digit, titik, koma, minus.
    $s = preg_replace('/[^\d.,\-]/', '', $s);
    if ($s === '' || $s === '-') return 0.0;
    if (strpos($s, ',') !== false) {
        // Ada koma → koma adalah desimal, titik adalah ribuan.
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } else {
        // Tanpa koma → titik dianggap pemisah ribuan (konvensi ID), buang.
        $s = str_replace('.', '', $s);
    }
    return is_numeric($s) ? (float) $s : 0.0;
}

/**
 * Ambil nomor urut berikutnya dari tabel counter (offer_counters / skp_counters
 * / contract_request_counters) secara ATOMIK. Mengganti pola lama:
 *   INSERT .. ON DUPLICATE KEY UPDATE last_no=last_no+1;  SELECT last_no ...
 * yang rawan duplikat nomor saat dua request bersamaan (temuan review #15).
 * LAST_INSERT_ID() membuat baca-nilai menyatu dengan increment per-koneksi.
 */
function next_seq_no(PDO $pdo, string $table, int $pid, int $year): int
{
    // $table dipanggil dengan literal di kode kami (bukan input user), namun
    // batasi tetap ke whitelist agar tidak pernah jadi vektor injeksi.
    $allowed = ['offer_counters', 'skp_counters', 'contract_request_counters'];
    if (!in_array($table, $allowed, true)) {
        throw new InvalidArgumentException("counter table tidak dikenal: $table");
    }
    $pdo->prepare(
        "INSERT INTO `$table` (property_id, year, last_no) VALUES (?, ?, LAST_INSERT_ID(1))
         ON DUPLICATE KEY UPDATE last_no = LAST_INSERT_ID(last_no + 1)"
    )->execute([$pid, $year]);
    return (int) $pdo->lastInsertId();
}

function pct($value): string
{
    return number_format(((float) $value) * 100, 1, ',', '.') . '%';
}

/**
 * Kondisi SQL "transaksi dihitung recurring" — dipakai SERAGAM di semua angka
 * recurring (dashboard, exec, occupancy, laporan, mobile). Recurring bila:
 *   1) billing_method = 'spread' (kontrak spread), ATAU
 *   2) ditandai manual oleh sales (recurring_flag = 1), ATAU
 *   3) anchor_cycle yang TERDETEKSI berulang (unit+klien sama pada bulan
 *      bersebelahan) — nominal & pricing_type per bulan boleh beda (diskon /
 *      metode hitung beda), karena tetap satu sewa berulang yang sama.
 * Murni pengukuran: TIDAK mengubah billing_method / nominal / meng-convert data.
 *
 * @param string $t alias tabel transactions di query pemanggil (default 't')
 */
function recurring_match_sql(string $t = 't'): string
{
    return "($t.billing_method = 'spread' OR $t.recurring_flag = 1 OR ($t.billing_method = 'anchor_cycle' AND EXISTS (
        SELECT 1 FROM transactions rt2
        WHERE rt2.deleted_at IS NULL
          AND rt2.billing_method = 'anchor_cycle'
          AND rt2.master_code  = $t.master_code
          AND rt2.client_id    = $t.client_id
          AND rt2.property_id  = $t.property_id
          AND rt2.id <> $t.id
          AND ABS(PERIOD_DIFF(REPLACE(rt2.period_key,'-',''), REPLACE($t.period_key,'-',''))) = 1
    )))";
}

function redirect_to(string $route, array $params = []): never
{
    $params = array_merge(['r' => $route], $params);
    header('Location: ?' . http_build_query($params));
    exit;
}

function post(string $key, $default = null)
{
    return $_POST[$key] ?? $default;
}

function getv(string $key, $default = null)
{
    return $_GET[$key] ?? $default;
}

/** Baca setting key/value (tabel settings). Default bila tidak ada. */
function get_setting(PDO $pdo, string $key, ?string $default = null): ?string
{
    static $cache = [];
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $st = $pdo->prepare('SELECT value FROM settings WHERE `key` = ? LIMIT 1');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $cache[$key] = ($v === false ? $default : (string) $v);
    } catch (Throwable $e) {
        return $default;
    }
}

// ─── Mobile view ─────────────────────────────────────────────────────────────

/** Deteksi perangkat HP dari User-Agent (tablet tetap dianggap desktop). */
function is_mobile_device(): bool
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (preg_match('/iPad|Tablet|PlayBook|Nexus 7|Nexus 10/i', $ua)) {
        return false;
    }
    return (bool) preg_match('/Android|iPhone|iPod|Mobile|Opera Mini|IEMobile|BlackBerry|webOS/i', $ua);
}

/**
 * Apakah tampilan mobile aktif. Override eksplisit (cookie clara_view) menang;
 * jika tidak ada, auto-deteksi dari User-Agent. User bisa paksa lewat
 * ?view=mobile / ?view=desktop (ditangani di index.php).
 */
function mobile_view_active(): bool
{
    $pref = $_COOKIE['clara_view'] ?? '';
    if ($pref === 'mobile')  return true;
    if ($pref === 'desktop') return false;
    return is_mobile_device();
}

/**
 * Tampilan mobile baru (mobile2.php) untuk semua peran di HP.
 */
function mobile2_aktif(): bool
{
    return mobile_view_active();
}

// ─── Property helpers ────────────────────────────────────────────────────────

function current_property_id(): int
{
    return (int)($GLOBALS['clara_properti'] ?? $_SESSION['current_property_id'] ?? 1);
}

/**
 * Formulir tersimpan ke properti tempat ia DIBUKA.
 *
 * Properti aktif disimpan di sesi. Formulir e-Walk yang masih terbuka lalu
 * tersimpan sebagai Pentacity bila propertinya sempat diganti di tab lain, dan
 * tidak ada yang menolaknya: 66 kode unit ada di kedua mal. Properti asal
 * formulirnya dibawa oleh csrf_token(), sehingga berlaku untuk semua formulir.
 * Pemeriksaan di latar (GET) menyebutnya lewat _prop, tanpa mengubah sesi.
 */
function properti_ikut_formulir(): void
{
    if (!empty($_SESSION['view_as'])) return;
    $kirim = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $asal  = $kirim ? ($_POST['_csrf'] ?? '') : getv('_prop', '');
    if (!is_string($asal) || ($kirim && !csrf_cocok($asal))) return;
    $pid   = (int) ($kirim ? (explode('.', $asal, 2)[1] ?? 0) : $asal);
    if ($pid < 1 || $pid === current_property_id() || !in_array($pid, array_map('intval', allowed_property_ids()), true)) return;
    if ($kirim) $_SESSION['current_property_id'] = $pid;
    else        $GLOBALS['clara_properti'] = $pid;
}

function allowed_properties(): array
{
    return $_SESSION['allowed_properties'] ?? [];
}

function allowed_property_ids(): array
{
    return array_column(allowed_properties(), 'id');
}

function current_property(): array
{
    $pid = current_property_id();
    foreach (allowed_properties() as $p) {
        if ((int)$p['id'] === $pid) return $p;
    }
    return ['id' => $pid, 'key' => 'unknown', 'name' => 'Property'];
}

function is_multi_property(): bool
{
    return count(allowed_properties()) > 1;
}

function prop_filter(): string
{
    return 'AND property_id = ' . current_property_id();
}

// ─── Auth ────────────────────────────────────────────────────────────────────

function require_login(): void
{
    if (empty($_SESSION['user'])) {
        redirect_to('login');
    }
    // If logged in but no property selected yet (multi-property user)
    if (empty($_SESSION['current_property_id']) && !empty($_SESSION['allowed_properties'])) {
        $allowed = $_SESSION['allowed_properties'];
        if (count($allowed) === 1) {
            $_SESSION['current_property_id'] = (int)$allowed[0]['id'];
        } else {
            $route = getv('r', '');
            if ($route !== 'select_property' && $route !== 'set_property') {
                redirect_to('select_property');
            }
        }
    }
}

function roles(): array
{
    return [
        'superadmin'   => 'Super Admin',
        'supervisor'   => 'Supervisor',
        'sales'        => 'Sales',
        'finance'      => 'Finance',
        'administrasi' => 'Administrasi',
        'asst_manager' => 'Asst. Manager',
        'viewer'       => 'Viewer',
    ];
}

/**
 * Semua izin yang bisa diatur di layar Hak Akses, dengan labelnya. SATU daftar
 * dipakai layar (roles_page) dan penyimpanan (roles_save): dulu keduanya punya
 * daftar sendiri, dan izin yang hanya ada di salah satunya (view_payments,
 * manage_prospects) terhapus diam-diam setiap kali tombol Simpan ditekan.
 */
function permission_labels(): array
{
    return [
        'view_dashboard'      => 'Lihat Dashboard',
        'view_exec_summary'   => 'Executive Summary',
        'view_transactions'   => 'Lihat Transaksi',
        'manage_transactions' => 'Kelola Transaksi',
        'manage_prospects'    => 'Kelola Prospek',
        'view_master'         => 'Lihat Master Data',
        'manage_clients'      => 'Ubah Client',
        'manage_units'        => 'Ubah Unit (Exhibition, Tipe Unit, Media, Gudang)',
        'manage_pic_target'   => 'Ubah PIC & Target Sales',
        'manage_master'       => 'Kelola Semua Master Data',
        'manage_offer_templates' => 'Kelola Template Penawaran',
        'import_master'       => 'Import Master',
        'export_reports'      => 'Export Laporan',
        'view_pic_report'     => 'Laporan PIC',
        'view_all_pic'        => 'Laporan PIC: lihat semua PIC',
        'view_commission_sim' => 'Simulasi Komisi',
        'view_renewals'       => 'Lihat Renewal',
        'manage_renewals'     => 'Kelola Renewal',
        'manage_offers'       => 'Kelola Surat Penawaran',
        'manage_skp'          => 'Kelola SKP',
        'approve_skp'         => 'Approve SKP',
        'view_logs'           => 'Activity Log',
        'manage_users'        => 'Kelola Users',
        'manage_deleted'      => 'Hapus Transaksi',
        'request_delete'      => 'Ajukan Hapus Data',
        'view_monitoring'     => 'Monitoring Transaksi',
        'view_payments'       => 'Lihat Invoice & Pembayaran',
        'manage_payments'     => 'Isi Invoice & Pembayaran',
        'approve_delete'      => 'Putuskan Pengajuan Hapus',
    ];
}

/** Peran yang izinnya diatur di layar Hak Akses (superadmin/admin selalu penuh). */
function editable_roles(): array
{
    return ['supervisor', 'sales', 'finance', 'administrasi', 'asst_manager', 'viewer'];
}

/**
 * Izin untuk MENGUBAH satu jenis master. Sales boleh merawat unit & client yang
 * memang ia kerjakan sehari-hari, tapi tidak PIC/target (penentu target dirinya
 * sendiri) maupun master lain.
 */
function master_edit_permission(string $type): string
{
    return match ($type) {
        'cl', 'cl_unit_type', 'media', 'gudang' => 'manage_units',
        'pic', 'target'                         => 'manage_pic_target',
        default                                 => 'manage_master',
    };
}

/** Tab Pencapaian PIC: Per Bulan (semua PIC satu bulan) / Per PIC (satu PIC beberapa bulan). */
function _pic_tabs(string $aktif): void
{
    echo '<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:16px">';
    foreach (['pic_report' => 'Per Bulan', 'pic_performance' => 'Per PIC'] as $r => $lbl) {
        $on = $r === $aktif;
        echo '<a href="?r=' . $r . '" style="padding:8px 16px;border-radius:999px;font-weight:700;font-size:13px;border:1px solid '
           . ($on ? 'var(--primary);background:var(--primary);color:#fff' : 'var(--line);background:#fff;color:var(--ink2)')
           . '"' . ($on ? ' aria-current="page"' : '') . '>' . $lbl . '</a>';
    }
    echo '</div>';
}

function can_edit_master(string $type): bool
{
    return can(master_edit_permission($type));
}

/**
 * Nama PIC yang boleh dilihat di laporan PIC. null = semua (pemegang
 * view_all_pic); selain itu hanya PIC yang tertaut ke akun ini di properti
 * tsb. — array kosong berarti akun belum tertaut ke PIC mana pun.
 *
 * @return string[]|null
 */
function pic_scope_names(PDO $pdo, int $pid): ?array
{
    if (can('view_all_pic')) return null;
    $uid = (int) ($_SESSION['user']['id'] ?? 0);
    if (!$uid) return [];
    $st = $pdo->prepare("SELECT name FROM master_pic WHERE user_id = ? AND property_id = ? AND status = 'active'");
    $st->execute([$uid, $pid]);
    return $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

function current_role(): string
{
    return $_SESSION['user']['role'] ?? 'guest';
}

/**
 * Jenis berkas yang boleh diunggah, beserta cara membuktikannya.
 *
 * Kuncinya ekstensi; nilainya daftar IMAGETYPE_* yang sah untuk ekstensi itu.
 * PDF tidak punya IMAGETYPE, jadi ditandai null dan diperiksa lewat tanda
 * pengenalnya sendiri.
 */
const CLARA_JENIS_UNGGAH = [
    'jpg'  => [IMAGETYPE_JPEG],
    'jpeg' => [IMAGETYPE_JPEG],
    'png'  => [IMAGETYPE_PNG],
    'webp' => [IMAGETYPE_WEBP],
    'pdf'  => null,
];

/**
 * ISI berkas unggahan benar-benar sesuai ekstensinya?
 *
 * Nama berkas selalu dibuat ulang oleh aplikasi dengan ekstensi dari daftar
 * putih, jadi muatan tidak mungkin tersimpan sebagai .php — dan .htaccess di
 * folder unggahan menolak menjalankan skrip apa pun. Yang selama ini TIDAK
 * diperiksa adalah isinya: berkas apa pun diterima asal namanya berakhiran
 * .jpg. Folder unggahan jadi tempat penitipan muatan, dan satu-satunya yang
 * menahannya adalah berlakunya .htaccess itu — yang bisa gagal diam-diam bila
 * konfigurasi server berubah (AllowOverride mati, pindah ke Nginx, pindah
 * hosting).
 *
 * Pemeriksaan ini lapisan terakhirnya, dan sengaja dibuat ketat: gambar harus
 * benar-benar gambar DENGAN JENIS YANG SAMA dengan ekstensinya, PDF harus
 * benar-benar diawali %PDF-. Berkas yang tidak bisa dibuktikan ditolak, bukan
 * diterima dengan syarat.
 */
function clara_isi_berkas_sah(string $tmp, string $ext): bool
{
    $ext = strtolower($ext);
    if (!array_key_exists($ext, CLARA_JENIS_UNGGAH)) return false;
    if (!is_file($tmp) || filesize($tmp) <= 0) return false;

    if ($ext === 'pdf') {
        // %PDF- boleh didahului beberapa byte sampah; pembaca PDF mencarinya di
        // 1 KB pertama, jadi batas yang sama dipakai di sini.
        $awal = (string) @file_get_contents($tmp, false, null, 0, 1024);
        return strpos($awal, '%PDF-') !== false;
    }

    $info = @getimagesize($tmp);
    return is_array($info) && in_array($info[2] ?? 0, CLARA_JENIS_UNGGAH[$ext], true);
}

/**
 * Nama pelaku untuk JEJAK dokumen — siapa yang membuat, mengubah, memaraf,
 * menolak, menyetujui, atau menghapus.
 *
 * Surat Penawaran, SKP, dan Pengajuan Hapus Data dibaca orang lain: client,
 * Finance, auditor. Yang pantas tertulis di situ adalah orang yang memang
 * BERTANGGUNG JAWAB atas langkah itu — Manager yang menyetujui, Asst. Manager
 * yang memaraf, PIC yang memiliki datanya — bukan nama operator yang kebetulan
 * menekan tombolnya atas nama mereka.
 *
 * Maka: orang yang terdaftar di Master PIC selalu tercatat atas namanya sendiri.
 * Operator yang TIDAK terdaftar (Super Admin, akun IT) tidak menitipkan namanya
 * ke dokumen — yang tertulis adalah yang bersangkutan, dibaca dari Alur
 * Approval dan Master PIC, sehingga ikut benar sendiri bila orangnya berganti.
 *
 * Ini BUKAN penghapusan jejak. Siapa yang sesungguhnya menekan tombolnya tetap
 * tercatat utuh di audit_logs — lengkap dengan id, email, peran, rute, dan IP —
 * karena audit() membaca sesi langsung dan tidak lewat fungsi ini.
 *
 * $jabatan  jabatan yang sedang dijalankan ("Manager", "Asst. Manager").
 * $picName  nama PIC pemilik data, untuk langkah yang melekat pada pemiliknya
 *           (mis. mengajukan penghapusan dokumennya sendiri).
 * $jenis    jenis dokumennya (skp/sks/fu): pemeriksanya ditunjuk per jenis.
 *
 * BUKAN untuk mencocokkan kepemilikan ("apakah dokumen ini milik saya").
 * Pencocokan memakai nama polos dari sesi.
 */
function clara_pelaku(string $bilaKosong = 'system', ?string $jabatan = null, ?string $picName = null, string $jenis = ''): string
{
    $nama = trim((string) ($_SESSION['user']['name'] ?? ''));
    if ($nama === '') return $bilaKosong;

    // Hanya akun OPERATOR yang digantikan: Super Admin, dan sesi "Lihat
    // sebagai". Akun lain — Legal, Admin, Finance — menandatangani pekerjaannya
    // sendiri dan namanya memang harus tertulis apa adanya, juga bila mereka
    // tidak terdaftar di Master PIC.
    $viewAs = class_exists('ViewAs') && ViewAs::asli();
    if (!$viewAs && current_role() !== 'superadmin') return $nama;

    // Super Admin yang kebetulan juga terdaftar sebagai pelaku di Master PIC
    // (mis. Manager yang diberi hak penuh) tetap tercatat atas namanya sendiri.
    if (!$viewAs && clara_pelaku_terdaftar()) return $nama;

    return clara_atas_nama($jabatan, $picName, 0, $jenis) ?: $nama;
}

/**
 * Benar bila orang yang sedang masuk punya baris Master PIC yang aktif — yakni
 * dia memang salah satu pelaku yang sah dalam alur, bukan operator sistem.
 */
function clara_pelaku_terdaftar(): bool
{
    static $ingat = [];
    $uid = (int) ($_SESSION['user']['id'] ?? 0);
    if ($uid <= 0) return false;
    if (array_key_exists($uid, $ingat)) return $ingat[$uid];
    try {
        $st = Database::connect()->prepare(
            "SELECT 1 FROM master_pic WHERE user_id = ? AND status = 'active' LIMIT 1");
        $st->execute([$uid]);
        return $ingat[$uid] = (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return $ingat[$uid] = false;   // basis data tak terbaca → jangan mengarang nama
    }
}

/**
 * Siapa "yang bersangkutan" saat operator mengerjakan atas nama orang lain.
 *
 * Alur Approval dibaca lebih dulu karena di situlah orangnya benar-benar
 * ditunjuk per properti — dan penunjukan itu bisa berbeda dari jabatan di
 * Master PIC. Mengembalikan '' bila tidak ada yang bisa ditunjuk; pemanggilnya
 * yang memutuskan apa yang dipakai sebagai gantinya.
 */
function clara_atas_nama(?string $jabatan = null, ?string $picName = null, int $pid = 0, string $jenis = ''): string
{
    $jabatan = trim((string) $jabatan);
    $picName = trim((string) $picName);
    if ($pid <= 0) $pid = current_property_id();

    try {
        $pdo  = Database::connect();
        $alur = $pdo->prepare("SELECT pic_name FROM skp_approval_flow
                                WHERE property_id = ? AND is_active = 1 AND role_name = ?
                                  AND COALESCE(pic_name,'') <> ''
                             ORDER BY (doc_type = ?) DESC, (COALESCE(doc_type, 'skp') = 'skp') DESC, step_no LIMIT 1");

        if ($jabatan !== '') {
            $alur->execute([$pid, $jabatan, $jenis]);
            $n = trim((string) ($alur->fetchColumn() ?: ''));
            if ($n !== '') return $n;

            $st = $pdo->prepare("SELECT name FROM master_pic
                                  WHERE status = 'active' AND role_name = ?
                               ORDER BY (property_id = ?) DESC, property_id, id LIMIT 1");
            $st->execute([$jabatan, $pid]);
            $n = trim((string) ($st->fetchColumn() ?: ''));
            if ($n !== '') return $n;
        }

        if ($picName !== '') return $picName;

        // Tanpa petunjuk apa pun, jejak dokumen mengikuti Asst. Manager properti
        // ini — konvensi yang sama dipakai scripts/ganti_nama_pelaku.php untuk
        // merapikan data lama, supaya yang lama dan yang baru tidak berselisih.
        $alur->execute([$pid, 'Asst. Manager', $jenis]);
        return trim((string) ($alur->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Pembatasan visibilitas per-sales. Role 'sales' hanya melihat data miliknya
 * (penawaran/SKP dengan PIC = dirinya, atau yang ia buat). Role lain → null
 * (lihat semua). Return ['pic'=>nama PIC tertaut|'', 'uname'=>nama user] atau null.
 */
function current_sales_scope(PDO $pdo, int $pid): ?array
{
    if (current_role() !== 'sales') return null;
    $uid   = (int) ($_SESSION['user']['id'] ?? 0);
    $uname = (string) ($_SESSION['user']['name'] ?? '');
    // Diingat per permintaan: halaman daftar (Occupancy, Profil Client)
    // memeriksa cakupan per baris lewat trx_dalam_cakupan_sales().
    static $ingat = [];
    $kunci = $uid . '|' . $pid;
    if (isset($ingat[$kunci])) return ['pic' => $ingat[$kunci], 'uname' => $uname];
    $pic = '';
    if ($uid) {
        $st = $pdo->prepare("SELECT name FROM master_pic WHERE user_id = ? AND status = 'active' AND property_id = ? LIMIT 1");
        $st->execute([$uid, $pid]);
        $pic = (string) ($st->fetchColumn() ?: '');
    }
    $ingat[$kunci] = $pic;
    return ['pic' => $pic, 'uname' => $uname];
}

/**
 * Fragmen WHERE untuk pembatasan per-sales, siap ditempel ke query.
 * Mengembalikan [sqlFragment, params].
 *
 * PENTING (temuan review #14): bila PIC tertaut kosong (''), JANGAN ikut
 * mencocokkan pic_name='' — itu membocorkan semua baris ber-PIC kosong milik
 * sales lain. Saat kosong, batasi HANYA ke created_by.
 *
 * @param string|string[] $picCol kolom pic (mis. 'o.pic_name' / beberapa kolom)
 * @param string $byCol  nama kolom pembuat (mis. 'o.created_by')
 */
function current_sales_scope_sql(PDO $pdo, int $pid, string|array $picCol = 'pic_name', string $byCol = 'created_by'): array
{
    $scope = current_sales_scope($pdo, $pid);
    if (!$scope) return ['', []];                       // bukan sales → tanpa batas
    if ($scope['pic'] === '') {
        return [" AND $byCol = ?", [$scope['uname']]]; // pic kosong → created_by saja
    }
    // Boleh beberapa kolom PIC sekaligus (mis. PIC dokumen, PIC penawaran, PIC
    // transaksi) supaya dokumen milik sales tetap terlihat walau yang membuatkan
    // orang lain (admin/manager).
    $or = []; $params = [];
    foreach ((array) $picCol as $kol) { $or[] = "$kol = ?"; $params[] = $scope['pic']; }
    $or[] = "$byCol = ?"; $params[] = $scope['uname'];
    return [' AND (' . implode(' OR ', $or) . ')', $params];
}

/**
 * Sama dengan current_sales_scope_sql, tetapi dengan parameter BERNAMA untuk
 * query yang sudah memakai :nama (PDO tidak boleh mencampur ? dan :nama).
 * Dipakai Daftar Transaksi & Export Excel-nya: role 'sales' hanya melihat
 * transaksi dengan PIC dirinya atau yang ia buat; role lain tanpa batas.
 *
 * @return array{0:string,1:array<string,string>} [' AND (...)' | '', params]
 */
function current_sales_scope_sql_named(PDO $pdo, int $pid, string $picCol = 't.pic_name', string $byCol = 't.created_by'): array
{
    $scope = current_sales_scope($pdo, $pid);
    if (!$scope) return ['', []];
    if ($scope['pic'] === '') {
        // PIC tertaut kosong: jangan cocokkan pic_name = '' (temuan review #14).
        return [" AND $byCol = :scope_by", [':scope_by' => $scope['uname']]];
    }
    return [
        " AND ($picCol = :scope_pic OR $byCol = :scope_by)",
        [':scope_pic' => $scope['pic'], ':scope_by' => $scope['uname']],
    ];
}

/**
 * Halaman satu transaksi (edit, rincian alokasi, riwayat, perpanjangan,
 * ubah nominal bulan) untuk role 'sales': aturannya sama dengan Daftar
 * Transaksi -- PIC dirinya atau transaksi yang ia buat. Tanpa ini daftar
 * sudah tersaring tetapi ?id= lewat URL langsung tetap terbuka.
 * Role lain: tanpa batas.
 */
function trx_dalam_cakupan_sales(PDO $pdo, array $trx): bool
{
    $scope = current_sales_scope($pdo, (int) ($trx['property_id'] ?? current_property_id()));
    if (!$scope) return true;
    if ($scope['pic'] !== '' && (string) ($trx['pic_name'] ?? '') === $scope['pic']) return true;
    return (string) ($trx['created_by'] ?? '') === $scope['uname'] && $scope['uname'] !== '';
}

/** Hentikan permintaan bila transaksi di luar cakupan sales (pesan sama dengan "tidak ditemukan"). */
function trx_jaga_cakupan_sales(PDO $pdo, array $trx): void
{
    if (trx_dalam_cakupan_sales($pdo, $trx)) return;
    flash('Transaksi tidak ditemukan atau bukan milik Anda.');
    redirect_to('transactions', ['module' => (string) ($trx['module'] ?? 'cl')]);
}

function permission_matrix(?array $set = null): array
{
    static $matrix = [];
    if ($set !== null) {
        $matrix = $set;
    }
    return $matrix;
}

/**
 * Izin tambahan milik SATU ORANG, di luar izin perannya.
 *
 * Ada kebutuhan yang tidak pas diwakili peran: satu sales dipercaya mengubah
 * template surat penawaran, sementara tujuh sales lain tidak. Menaikkan izin
 * perannya akan memberi wewenang itu ke semua sales; menaikkan perannya akan
 * melepas pembatasan "sales hanya melihat datanya sendiri". Jadi izinnya
 * dititipkan ke orangnya, dan HANYA bisa menambah — tidak pernah mencabut apa
 * yang sudah diberikan perannya.
 */
function user_permissions_extra(?array $set = null): array
{
    static $extra = [];
    if ($set !== null) $extra = $set;
    return $extra;
}

function can(string $permission): bool
{
    $role = current_role();
    if ($role === 'superadmin' || $role === 'admin') {
        return true;
    }
    if (in_array($permission, permission_matrix()[$role] ?? [], true)) return true;
    return in_array($permission, user_permissions_extra(), true);
}

function require_permission(string $permission): void
{
    if (!can($permission)) {
        http_response_code(403);
        exit('Akses ditolak untuk role Anda.');
    }
}

/**
 * Cetak tag <head> PWA (manifest, theme-color, ikon Apple) + registrasi service
 * worker. Dipanggil di tiap halaman yang punya <head> sendiri (layout utama &
 * halaman auth) agar aplikasi bisa di-install ke home screen HP.
 */
function pwa_head(): void
{
    ?>
        <meta name="theme-color" content="#0D9488">
        <link rel="manifest" href="manifest.webmanifest">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="CLARA">
        <link rel="apple-touch-icon" href="assets/icon-192.png">
        <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register('service-worker.js').catch(function () {});
            });
        }
        </script>
    <?php
}

/**
 * Periode bulanan dari URL, dipastikan berbentuk YYYY-MM yang masuk akal.
 *
 * Nilainya datang langsung dari alamat halaman dan selama ini dipakai apa
 * adanya. "?period=2026-13" membuat strtotime() mengembalikan false, lalu
 * date('t', false) melempar TypeError di PHP 8 — satu halaman penuh berubah
 * jadi layar putih hanya karena satu karakter di URL, dan siapa pun yang bisa
 * membuka halaman itu bisa memicunya.
 *
 * $bawaan '' dipakai untuk halaman yang memang boleh tanpa filter periode.
 */
function periode_bulan(string $kunci = 'period', ?string $bawaan = null): string
{
    $v = trim((string) getv($kunci, ''));
    if (preg_match('/^\d{4}-(\d{2})$/', $v, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 12) return $v;
    return $bawaan ?? date('Y-m');
}

function permission_for_route(string $route): string
{
    return match ($route) {
        'dashboard' => 'view_dashboard',
        'transactions', 'transaction_form', 'transaction_edit', 'allocation_detail' => 'view_transactions',
        'transaction_save', 'transaction_update', 'transaction_renew_group' => 'manage_transactions',
        'transaction_delete', 'transaction_delete_info', 'deleted_transactions' => 'manage_deleted',
        // Halaman pengajuan dibuka dengan request_delete; tiap tindakan di
        // dalamnya memeriksa izinnya sendiri (approve_delete / manage_deleted).
        'deletion_request', 'deletion_request_save' => 'request_delete',
        'deletion_request_decide' => 'approve_delete',
        'deletion_request_execute', 'deletion_approver_save' => 'manage_deleted',
        // Pulihkan sengaja TIDAK dikunci di sini. Yang berhak adalah pemutus
        // ATAU pemegang manage_deleted — dua himpunan yang tidak bisa diwakili
        // satu nama izin, dan gerbang yang memakai salah satunya akan menolak
        // orang yang sebenarnya berhak. Pemeriksaannya ada di dalam
        // deletion_request_restore(), satu tempat, tanpa dua aturan yang bisa
        // berbeda. Rute tanpa daftar jatuh ke default di bawah.
        'transaction_cancel', 'price_step_save', 'pic_split_save' => 'approve_skp',
        'transaction_history', 'calendar' => 'view_transactions',
        // Potensi per unit di kalender ikut izin merawat unit.
        'calendar_forecast_save' => 'manage_units',
        // Rincian "apa saja yang dijual" — gerbangnya sama dengan Laporan PIC,
        // yang memang sudah memperlihatkan angka tiap PIC kepada sales.
        'calendar_detail' => 'view_pic_report',
        // Prospek boleh DILIHAT siapa pun yang boleh membuka kalender — gunanya
        // memang untuk membandingkan posisi bersama; yang MENGISI dibatasi.
        'prospects' => 'view_transactions',
        'prospect_form', 'prospect_save', 'prospect_delete' => 'manage_prospects',
        // Membuka & mengunduh cukup izin lihat; yang MENGUBAH angka tetap
        // menuntut manage_payments. Pemegang manage_payments diberi
        // view_payments juga (migrasi 082), jadi tidak ada yang terkunci.
        'payments', 'payments_csv', 'payments_xlsx', 'payment_form' => 'view_payments',
        // Monitoring hanya MEMBACA keadaan dokumen/kontrak/tagihan, dan
        // mencatat jejak pengejaran — tidak pernah mengubah angka. Izinnya
        // sendiri supaya bisa diberikan ke PIC & Asisten Manager tanpa ikut
        // membuka layar pengisian tagihan.
        'monitoring', 'monitoring_tindak' => 'view_monitoring',
        'payment_invoice_save', 'payment_add', 'payment_edit', 'payment_delete' => 'manage_payments',
        'master' => 'view_master',
        // Mengubah master bergantung jenisnya (unit / PIC & target / lainnya).
        'master_form', 'master_save' => master_edit_permission((string) getv('type', 'media')),
        'generate_periods' => 'manage_master',
        'import_media', 'import_template' => 'import_master',
        'exec_dashboard', 'exec_narasi_ai', 'print_exec_summary', 'performance' => 'view_exec_summary',
        'export_summary', 'print_dashboard', 'print_exec', 'print_trend', 'print_performance' => 'export_reports',
        'export_transactions_xlsx', 'export_pic_report_xlsx', 'export_client_analysis_xlsx' => 'export_reports',
        'audit' => 'view_logs',
        'users', 'user_form', 'user_save', 'roles', 'roles_save',
        'approval_flow', 'approval_flow_save' => 'manage_users',
        'clients' => 'view_master',
        'client_form', 'client_save' => 'manage_clients',
        'client_analysis', 'client_profile' => 'view_master',
        'pic_report', 'pic_report_print' => 'view_pic_report',
        // Rekonsiliasi membaca angka yang sama dengan Laporan PIC, jadi izinnya
        // ikut yang itu — menambah nama izin baru berisiko terhapus sendiri
        // (daftarnya ada di dua tempat terpisah di users.php).
        'pic_pengalihan', 'pic_pengalihan_save' => 'manage_pic_target',
        'pic_reward', 'pic_reward_save'  => 'view_pic_report',
        'pic_performance', 'pic_pipeline' => 'view_pic_report',
        'offer_close', 'offer_sign_upload' => 'manage_offers',
        'renewals' => 'view_renewals',
        'skp', 'skp_pick', 'skp_form', 'skp_save', 'skp_discard', 'skp_print', 'skp_sign_upload',
        'contract_requests', 'contract_request_form', 'contract_request_save', 'contract_request_print' => 'manage_skp',
        'skp_approve', 'skp_reject', 'skp_cancel_deal', 'skp_revision_decide' => 'approve_skp',
        'skp_revision_request' => 'manage_skp',
        'my_paraf', 'my_paraf_save', 'my_paraf_reset' => 'approve_skp',
        'offers', 'offer_view', 'offer_form', 'offer_save', 'offer_status', 'offer_print', 'offer_template_rule', 'offer_discard' => 'manage_offers',
        'offer_templates' => 'view_master',
        // Template surat penawaran punya izinnya SENDIRI, bukan manage_master.
        // Yang perlu mengubah isi surat belum tentu boleh menyentuh unit, PIC,
        // target, atau client — dan sebaliknya.
        'offer_template_form', 'offer_template_save', 'offer_template_preview',
        'offer_template_duplicate' => 'manage_offer_templates',
        // Halamannya memeriksa superadmin sendiri; gerbang rute ini hanya
        // memastikan peran lain tidak lagi lolos lewat default view_dashboard.
        'recurring_candidates' => 'manage_users',
        'm_home' => 'view_dashboard',
        'm_transactions' => 'view_transactions',
        'm_exec' => 'view_exec_summary',
        'm_offers' => 'manage_offers',
        'm_skp' => 'manage_skp',
        'm2_unit', 'm2_kalender', 'm2_unit_detail', 'm2_alokasi' => 'view_transactions',
        'm2_profil' => 'view_dashboard',
        'm2_offers' => 'manage_offers',
        'm2_skp' => 'manage_skp',
        'm2_pipeline' => 'view_transactions',
        'm2_klien' => 'view_transactions',
        'lookup_manage', 'lookup_save', 'lookup_delete' => 'manage_master',
        'trend', 'comparison' => 'view_dashboard',
        'unit_analysis', 'unit_analysis_detail', 'unit_analysis_ai' => 'view_dashboard',
        'unit_analysis_csv' => 'export_reports',
        'switch_property', 'select_property', 'set_property' => 'view_dashboard',
        default => 'view_dashboard',
    };
}

function module_from_request(string $route): string
{
    if (in_array($route, ['master', 'master_form', 'master_save'], true)) {
        return 'master_' . (getv('type', post('type', 'general')));
    }
    if (in_array($route, ['transactions', 'transaction_form', 'transaction_save', 'transaction_edit', 'transaction_update'], true)) {
        return 'transaction_' . (getv('module', post('module', 'general')));
    }
    return match ($route) {
        'dashboard'                  => 'dashboard',
        'allocation_detail'          => 'allocation',
        'import_media', 'import_template' => 'master_media',
        'export_summary'             => 'reporting',
        'audit'                      => 'audit',
        'users', 'user_form', 'user_save' => 'users',
        'roles', 'roles_save'        => 'roles',
        'deleted_transactions', 'transaction_delete', 'transaction_delete_info' => 'deleted_transactions',
        'clients', 'client_form', 'client_save' => 'clients',
        'login', 'logout'            => 'auth',
        default                      => $route,
    };
}

/** Alamat formulir yang sedang dibuka, dengan tampilan lama atau baru. */
function tautan_tampilan(string $tampilan): string
{
    $q = $_GET;
    unset($q['tampilan']);
    if ($tampilan === 'lama') $q['tampilan'] = 'lama';
    return '?' . http_build_query($q);
}

function flash(?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'] = $message;
        return null;
    }
    $current = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $current;
}

/** Token formulir, diikuti properti tempat formulirnya dibuka: "a1b2….1". */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'] . '.' . current_property_id();
}

/**
 * Mulai kapan aturan "income masuk setelah client menandatangani" mengikat.
 *
 * Kesepakatan yang transaksinya dibuat SEBELUM tanggal ini tetap berperilaku
 * lama: angkanya terhitung sejak disetujui Manager dan barisnya tetap terlihat
 * di daftar modul. Yang dibuat sejak tanggal ini wajib lewat tanda tangan
 * client dulu.
 *
 * Batas ini ada supaya pergantian aturan tidak berlaku surut. Tanpanya, satu
 * kali deploy akan melepas miliaran rupiah dari laporan orang-orang yang
 * kesepakatannya sudah berjalan — dan itu pernah terjadi.
 *
 * Kosong = belum disetel; artinya aturan lama untuk semuanya.
 */
/**
 * Biaya pengunduran jadwal pameran yang tercetak di NOTE SKP dan di ketentuan
 * Surat Penawaran.
 *
 * Dulu angkanya ditulis langsung di dalam kalimatnya, di dua berkas berbeda.
 * Menaikkannya berarti menunggu rilis kode — padahal ini angka kebijakan yang
 * bisa berubah kapan saja dan yang menentukannya bukan orang yang menyentuh
 * kode. Jadi angkanya disimpan di tabel settings; kalimatnya tetap satu sumber.
 *
 * Bawaannya Rp 1.000.000 — nilai yang berlaku sebelum setelan ini ada, supaya
 * basis data yang belum punya barisnya tetap mencetak kalimat yang sama.
 * Diubah lewat scripts/set_biaya_pengunduran.php.
 */
function biaya_pengunduran(): int
{
    static $v = null;
    if ($v !== null) return $v;
    $v = 1000000;
    try {
        $x = Database::connect()
            ->query("SELECT value FROM settings WHERE `key` = 'biaya_pengunduran' LIMIT 1")
            ->fetchColumn();
        if ($x !== false && (int) $x > 0) $v = (int) $x;
    } catch (Throwable $e) {
        // Basis data belum siap (mis. dipanggil dari skrip CLI tanpa koneksi) —
        // kalimatnya tetap tercetak dengan angka bawaan, bukan error.
    }
    return $v;
}

/** Angka biaya pengunduran siap tempel di kalimat: "1.000.000". */
function biaya_pengunduran_rp(): string
{
    return number_format(biaya_pengunduran(), 0, ',', '.');
}

function ttd_wajib_mulai(PDO $pdo): string
{
    static $tgl = null;
    if ($tgl === null) {
        try {
            $tgl = (string) ($pdo->query("SELECT value FROM settings WHERE `key` = 'ttd_wajib_mulai' LIMIT 1")
                                 ->fetchColumn() ?: '');
        } catch (Throwable $e) {
            $tgl = '';
        }
    }
    return $tgl;
}

/** Apakah transaksi ini sudah terikat aturan tanda tangan? */
function ttd_wajib_untuk(PDO $pdo, ?string $dibuatPada): bool
{
    $mulai = ttd_wajib_mulai($pdo);
    if ($mulai === '' || !$dibuatPada) return false;
    return substr($dibuatPada, 0, 10) >= $mulai;
}

/**
 * Berapa pengajuan penghapusan yang menunggu keputusan ORANG INI.
 *
 * Dipakai untuk lencana angka di sidebar: sebelum ini pemutus hanya tahu ada
 * pengajuan kalau kebetulan membuka menunya, dan pengajuan bisa menggantung
 * berhari-hari tanpa ada yang salah.
 *
 * Satu pengajuan berisi beberapa dokumen dihitung SATU — yang diputuskan
 * pemutus memang satu keputusan, bukan sejumlah dokumennya.
 *
 * Dihitung di layout(), jadi berjalan di tiap halaman: semua kegagalan ditelan
 * dan menghasilkan 0. Tabelnya bisa belum ada (migrasi belum dijalankan), dan
 * sebuah angka hiasan di sidebar tidak boleh sampai mematikan aplikasi.
 */
function deletion_pending_count(PDO $pdo, int $pid): int
{
    if (!can('approve_delete')) return 0;
    try {
        // Jabatan pemutus harus cocok dengan yang disetel; superadmin & admin
        // selalu boleh, sama seperti perlakuan can() di seluruh aplikasi.
        if (!in_array(current_role(), ['superadmin', 'admin'], true)) {
            $set = $pdo->prepare('SELECT role_name, pic_name FROM deletion_approver WHERE property_id = ?');
            $set->execute([$pid]);
            $cfg = $set->fetch(PDO::FETCH_ASSOC);
            if (!$cfg || trim((string) $cfg['role_name']) === '') return 0;

            require_once __DIR__ . '/ApprovalLine.php';
            $jabatan = ApprovalLine::jabatan($pdo, $pid);
            if ($jabatan === '' || strcasecmp($jabatan, (string) $cfg['role_name']) !== 0) return 0;

            $khusus = trim((string) ($cfg['pic_name'] ?? ''));
            if ($khusus !== '' && strcasecmp(ApprovalLine::namaPic($pdo, $pid), $khusus) !== 0) return 0;
        }
        $q = $pdo->prepare("SELECT COUNT(DISTINCT COALESCE(NULLIF(batch_no, ''), CONCAT('x', id)))
                              FROM deletion_requests WHERE property_id = ? AND status = 'menunggu'");
        $q->execute([$pid]);
        return (int) $q->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Token kiriman cocok dengan token sesi. Token KOSONG di salah satu sisi
 * selalu ditolak: setelah token sesi dihapus (mis. sesudah satu kegagalan),
 * hash_equals('', '') bernilai true sehingga permintaan tanpa token lolos.
 */
function csrf_cocok(string $kiriman): bool
{
    $sesi = (string) ($_SESSION['csrf'] ?? '');
    if ($sesi === '' || $kiriman === '') return false;
    // hash_equals: perbandingan waktu-konstan (anti timing attack).
    return hash_equals($sesi, explode('.', $kiriman, 2)[0]);
}

function verify_csrf(): void
{
    if (!csrf_cocok((string) ($_POST['_csrf'] ?? ''))) {
        unset($_SESSION['csrf']);
        flash('Sesi form sudah kedaluwarsa. Silakan coba lagi.');
        redirect_to('login');
    }
}

function field(array $row, string $key, $default = ''): string
{
    return h((string) ($row[$key] ?? $default));
}

function period_label(string $periodKey): string
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $periodKey . '-01');
    $months = [
        '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
        '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
        '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember',
    ];
    if (!$dt) return $periodKey;
    return ($months[$dt->format('m')] ?? $dt->format('m')) . ' ' . $dt->format('Y');
}

/**
 * Pilihan periode untuk dropdown laporan: terbaru di atas, paling jauh 3 bulan ke depan.
 *
 * Batas depan wajib ada. Kontrak panjang punya alokasi sampai bertahun-tahun ke depan
 * (ada yang sampai 2030), sehingga "36 bulan terbaru" tanpa batas hanya berisi bulan
 * masa depan yang hampir kosong — dan bulan yang sudah lewat, yang justru dicari untuk
 * laporan dan komisi, tak bisa dipilih.
 */
function report_period_options(PDO $pdo, string $selected, int $limit = 36): array
{
    $batas = (new DateTimeImmutable('first day of this month'))->modify('+3 months')->format('Y-m');
    $s = $pdo->prepare(
        'SELECT DISTINCT period_key FROM transaction_allocations
         WHERE period_key <= ? ORDER BY period_key DESC LIMIT ' . (int) $limit
    );
    $s->execute([$batas]);
    $keys = $s->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array($selected, $keys, true)) {
        $keys[] = $selected;
        rsort($keys);
    }
    return $keys;
}

function audit(PDO $pdo, string $action, string $table, ?string $id, array $after = [], array $before = [], ?string $module = null): void
{
    $ip   = $_SERVER['REMOTE_ADDR'] ?? null;
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
         (property_id, user_id, actor, user_name, user_role, action, module, table_name, record_id,
          route, method, ip_address, computer_name, user_agent, before_json, after_json)
         VALUES
         (:property_id, :user_id, :actor, :user_name, :user_role, :action, :module, :table_name, :record_id,
          :route, :method, :ip_address, :computer_name, :user_agent, :before_json, :after_json)'
    );
    $user = $_SESSION['user'] ?? [];
    $stmt->execute([
        ':property_id'   => current_property_id(),
        ':user_id'       => $user['id'] ?? null,
        ':actor'         => $user['email'] ?? 'system',
        ':user_name'     => $user['name'] ?? 'System',
        ':user_role'     => $user['role'] ?? 'system',
        ':action'        => $action,
        ':module'        => $module ?? module_from_request(getv('r', 'system')),
        ':table_name'    => $table,
        ':record_id'     => $id,
        ':route'         => getv('r', 'system'),
        ':method'        => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
        ':ip_address'    => $ip,
        ':computer_name' => null,
        ':user_agent'    => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        ':before_json'   => $before ? json_encode($before) : null,
        ':after_json'    => $after  ? json_encode($after)  : null,
    ]);

    if (random_int(1, 100) === 1) {
        $pdo->prepare('DELETE FROM audit_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)')->execute();
    }
}

function log_activity(PDO $pdo, string $action, ?string $module = null, ?string $recordId = null, array $context = []): void
{
    audit($pdo, $action, $module ?? module_from_request(getv('r', 'system')), $recordId, $context, [], $module);
}

/**
 * Ambil total potensi per segmen untuk periode tertentu.
 * Prioritas: snapshot di period_potentials → fallback ke projection_monthly master.
 */
function get_projection(PDO $pdo, string $period, int $pid): array
{
    $map = [
        'cl'     => ['master_cl_units', 'exhibition'],
        'media'  => ['master_media',    'media'],
        'gudang' => ['master_gudang',   'gudang'],
    ];
    $result = [];
    foreach ($map as $key => [$table, $segment]) {
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(COALESCE(pp.potential_value, m.projection_monthly)), 0)
            FROM $table m
            LEFT JOIN period_potentials pp ON pp.slot_id = m.id AND pp.segment = ?
                AND pp.period_key = ? AND pp.property_id = ?
            WHERE m.status = 'active' AND m.property_id = ?
        ");
        $stmt->execute([$segment, $period, $pid, $pid]);
        $result[$key] = (float) $stmt->fetchColumn();
    }
    return $result;
}

function snapshot_potential(PDO $pdo, string $segment, int $slotId, string $slotCode, float $newValue, int $pid, ?float $priorMasterValue = null): void
{
    $periodKey = date('Y-m');
    $userId    = (int) ($_SESSION['user']['id'] ?? 0);

    $oldRow = $pdo->prepare(
        'SELECT potential_value FROM period_potentials
         WHERE property_id = ? AND period_key = ? AND segment = ? AND slot_id = ?'
    );
    $oldRow->execute([$pid, $periodKey, $segment, $slotId]);
    $oldValue = (float) ($oldRow->fetchColumn() ?: 0);

    // Freeze past months that have no snapshot yet so they are not affected by future master changes.
    // Only do this when we know what the slot's value was before this edit ($priorMasterValue).
    if ($priorMasterValue !== null) {
        $chk = $pdo->prepare(
            'SELECT COUNT(*) FROM period_potentials
             WHERE property_id = ? AND period_key = ? AND segment = ? AND slot_id = ?'
        );
        $ins = $pdo->prepare(
            'INSERT IGNORE INTO period_potentials
             (property_id, period_key, segment, slot_id, slot_code, potential_value)
             VALUES (?,?,?,?,?,?)'
        );
        for ($i = 1; $i <= 12; $i++) {
            $pastPeriod = date('Y-m', strtotime("-$i month"));
            $chk->execute([$pid, $pastPeriod, $segment, $slotId]);
            if ((int)$chk->fetchColumn() === 0) {
                $ins->execute([$pid, $pastPeriod, $segment, $slotId, $slotCode, $priorMasterValue]);
            }
        }
    }

    if (abs($newValue - $oldValue) < 0.01) return;

    $pdo->prepare(
        'INSERT INTO potential_history
         (property_id, period_key, segment, slot_id, slot_code, old_value, new_value, changed_by, change_source)
         VALUES (?,?,?,?,?,?,?,?,?)'
    )->execute([$pid, $periodKey, $segment, $slotId, $slotCode, $oldValue, $newValue, $userId, 'master_' . $segment]);

    $pdo->prepare(
        'INSERT INTO period_potentials
         (property_id, period_key, segment, slot_id, slot_code, potential_value)
         VALUES (?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE slot_code = VALUES(slot_code), potential_value = VALUES(potential_value)'
    )->execute([$pid, $periodKey, $segment, $slotId, $slotCode, $newValue]);
}

/**
 * URL aman untuk berkas unggahan (temuan H2). Mengganti link langsung ke
 * /uploads/... (yang world-readable & permanen). Semua berkas KTP/NPWP/akta/
 * surat-kuasa/TTD basah kini disajikan lewat route ?r=file yang mewajibkan
 * sesi login ATAU token share yang sah (lihat secure_file()). $rel = path
 * relatif tersimpan, mis. 'uploads/skp/skp1_ktp_xx.png'. $token opsional untuk
 * akses publik via share_token (halaman Legal).
 */
function upload_url(?string $rel, string $token = ''): string
{
    $rel = ltrim((string) $rel, '/');
    if ($rel === '') return '';
    $u = '?r=file&p=' . urlencode($rel);
    if ($token !== '') $u .= '&t=' . urlencode($token);
    return $u;
}

/**
 * Ekspresi SQL masa berlaku token tanda tangan customer (H3) — sumber tunggal
 * kebijakan 30 hari, dipakai di semua titik penerbitan token (offers & SKP) agar
 * tidak tercecer. Bukan input user (literal konstan), aman diinterpolasi ke SQL.
 */
function sign_token_expiry_sql(): string
{
    return 'DATE_ADD(NOW(), INTERVAL 30 DAY)';
}

/**
 * Token tanda tangan customer (sign_token offers/SKP) kedaluwarsa? (temuan H3)
 * NULL/kosong = legacy tanpa kedaluwarsa → dianggap masih berlaku agar link lama
 * tidak putus. Dipakai HANYA di halaman tanda tangan, bukan halaman validasi QR.
 */
function sign_token_expired(?string $expiresAt): bool
{
    if (empty($expiresAt)) return false;
    $ts = strtotime($expiresAt);
    return $ts !== false && $ts < time();
}

/**
 * Label satuan harga sesuai cara kontrak dihargai.
 *
 * Dipakai bersama oleh formulir, surat penawaran, SKP, halaman tanda tangan
 * client, dan PDF — supaya satu kontrak tidak pernah disebut "per m² per hari"
 * di satu tempat dan "per m² per bulan" di tempat lain. Dasar harganya DIPILIH,
 * bukan dipakai dua-duanya.
 */
/**
 * Nama lengkap seseorang untuk dicetak di surat.
 *
 * Di dalam aplikasi orang dipanggil nama pendeknya ("Sita", "Tengku") karena
 * nama itulah kunci yang menyambungkan PIC ke transaksi, alokasi, dan laporan.
 * Surat yang keluar ke penyewa adalah dokumen resmi, jadi yang tercetak di
 * bawah garis tanda tangan harus nama lengkapnya — disimpan terpisah di
 * master_pic.full_name / users.full_name (migrasi 093).
 *
 * Belum diisi → nama pendeknya dipakai apa adanya, persis seperti sebelum
 * kolom itu ada. Kolomnya pun dibaca dengan penjaga: server yang belum
 * menjalankan migrasinya tidak ikut mati.
 */
/**
 * Gabung penggal lokasi jadi satu label, tanpa penggal yang berulang.
 *
 * Label titik media dirangkai dari Jenis Media + Lokasi + Titik. Bila isinya
 * sudah saling memuat — mis. Jenis Media "Atrium - GF" dan Lokasi "Atrium - GF"
 * — rangkaian lugasnya mencetak "Atrium - GF - Atrium - GF" di Form Utilities.
 *
 * Pemisahnya HANYA " - " (spasi-strip-spasi), yaitu pemisah yang dipakai saat
 * merangkai. Strip tanpa spasi dibiarkan utuh, supaya "T-BANNER" tidak pecah
 * jadi "T" dan "BANNER".
 */
function clara_gabung_lokasi(...$bagian): string
{
    $ada = [];
    foreach ($bagian as $b) {
        foreach (preg_split('/\s+-\s+/', trim((string) $b)) as $penggal) {
            $penggal = trim($penggal);
            if ($penggal === '') continue;
            $kunci = mb_strtolower($penggal);
            if (isset($ada[$kunci])) continue;
            $ada[$kunci] = $penggal;
        }
    }
    return implode(' - ', $ada);
}

/**
 * Nilai sebuah dokumen (SKP/SKS/Form Utilities) sebagai ekspresi SQL.
 *
 * Nilainya bisa tinggal di tiga tempat tergantung asal dokumennya: di dokumen
 * sendiri (Gudang/Media), di transaksinya (Exhibition yang sudah terbit), atau
 * di penawarannya. Ditulis sekali di sini supaya dua halaman yang menyebut
 * "dokumen menunggu tanda tangan" tidak pernah menyebut dua angka berbeda
 * untuk kumpulan dokumen yang sama persis.
 *
 * Bukan input user (literal konstan), jadi aman diinterpolasi ke SQL. Alias
 * tabelnya: s = skp_documents, t = transactions, o = offers.
 */
/**
 * Berkas migrasi yang belum pernah dijalankan di database ini.
 *
 * Kode dan skema bisa berangkat sendiri-sendiri: `git pull` memperbarui kode,
 * sedangkan kolom barunya baru ada setelah `php db_migrate.php`. Di antara dua
 * langkah itu, setiap penyimpanan yang menyentuh kolom baru gagal dengan
 * HTTP 500 tanpa keterangan apa pun — dan dari layar tidak ada satu pun petunjuk
 * bahwa penyebabnya cuma satu perintah yang belum dijalankan.
 *
 * Hasilnya dipakai memasang peringatan untuk admin. Gagal membacanya tidak
 * menjatuhkan halaman: yang kembali daftar kosong, persis seperti sebelum ada
 * pemeriksaan ini.
 */
function clara_migrasi_tertunda(PDO $pdo): array
{
    static $sisa = null;
    if ($sisa !== null) return $sisa;
    $sisa = [];
    try {
        $berkas = glob(dirname(__DIR__) . '/database/migrations/*.php') ?: [];
        if (!$berkas) return $sisa;
        $sudah = $pdo->query('SELECT migration FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $sudah = array_flip($sudah);
        foreach ($berkas as $b) {
            $nama = basename($b);
            if (!isset($sudah[$nama])) $sisa[] = $nama;
        }
        sort($sisa);
    } catch (Throwable $e) {
        $sisa = [];   // tabel tracker belum ada / tak terbaca — diam saja
    }
    return $sisa;
}

function clara_nilai_dokumen_sql(string $s = 's', string $t = 't', string $o = 'o'): string
{
    return "COALESCE($s.total_amount, $t.final_amount, $t.total_calculated,"
         . " $o.override_amount, $o.total_calculated, 0)";
}

function clara_nama_lengkap(PDO $pdo, ?string $nama, int $pid = 0): string
{
    static $memo = [];
    $nama = trim((string) $nama);
    if ($nama === '') return '';
    $kunci = $pid . '/' . mb_strtolower($nama);
    if (array_key_exists($kunci, $memo)) return $memo[$kunci];
    $cari = static function (string $sql, array $par) use ($pdo): string {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($par);
            return trim((string) $st->fetchColumn());
        } catch (Throwable $e) {
            return '';
        }
    };
    $full = '';
    if ($pid > 0) {
        $full = $cari("SELECT full_name FROM master_pic
                        WHERE name = ? AND property_id = ? AND COALESCE(full_name,'') <> ''
                     ORDER BY (status = 'active') DESC, id LIMIT 1", [$nama, $pid]);
    }
    // Pemeriksa & manajer bisa terdaftar di properti lain, atau hanya punya
    // akun pengguna tanpa baris PIC sama sekali.
    if ($full === '') {
        $full = $cari("SELECT full_name FROM master_pic
                        WHERE name = ? AND COALESCE(full_name,'') <> ''
                     ORDER BY (status = 'active') DESC, id LIMIT 1", [$nama]);
    }
    if ($full === '') {
        $full = $cari("SELECT full_name FROM users WHERE name = ? AND COALESCE(full_name,'') <> '' LIMIT 1", [$nama]);
    }
    return $memo[$kunci] = ($full !== '' ? $full : $nama);
}

function clara_satuan_harga(string $pricingType): string
{
    return match ($pricingType) {
        'daily_area'   => 'Biaya Sewa / m² / hari',
        'monthly_area' => 'Biaya Sewa / m² / bulan',
        'daily_slot'   => 'Biaya Sewa / slot / hari',
        'daily_point'  => 'Biaya Sewa / titik / hari',
        'monthly'      => 'Biaya Sewa / bulan',
        'fixed'        => 'Nilai Kontrak (lump sum)',
        default        => 'Harga Sewa',
    };
}

/**
 * Nama lokasi untuk dokumen, dengan lantainya HANYA bila belum tersebut.
 *
 * Kode unit casual leasing hampir selalu sudah memuat lantainya — "33/GF
 * ISLAND", "01/LG LA (Funtastic Market)", "GF - Main Atrium". Menempelkan
 * "(Lt. GF)" di belakangnya membuat surat ke penyewa menyebut lantai yang sama
 * dua kali dalam satu tarikan napas.
 *
 * Tetapi tidak semua nama memuatnya: "Railing Lantai 1" ada di FF, "Atrium
 * Family" di LG, "PJU 1 A" di GF. Untuk yang begitu lantainya justru satu-
 * satunya petunjuk letak, jadi tetap ditempelkan.
 *
 * Pencocokannya pakai batas kata, bukan sekadar "ada huruf GF di dalamnya",
 * supaya nama yang kebetulan memuat potongan huruf itu tidak ikut tertelan.
 */
function clara_lokasi_lantai(string $nama, ?string $lantai, string $pola = ' (Lt. %s)'): string
{
    $nama   = trim($nama);
    $lantai = trim((string) $lantai);
    if ($lantai === '' || $lantai === '-') return $nama;

    $sudahAda = (bool) preg_match(
        '/(?<![A-Za-z0-9])' . preg_quote($lantai, '/') . '(?![A-Za-z0-9])/iu',
        $nama
    );
    return $sudahAda ? $nama : $nama . sprintf($pola, $lantai);
}

/** Cara hitung harga di formulir: Surat Penawaran, SKP, dan Transaksi memakai nama yang sama. */
function clara_cara_harga(): array
{
    return ['daily_area' => 'Per m² / hari', 'monthly_area' => 'Per m² / bulan', 'daily_slot' => 'Per slot / hari',
            'daily_point' => 'Per titik / hari', 'monthly' => 'Per bulan', 'fixed' => 'Satu nilai untuk seluruh sewa'];
}

/** Pilihan dasar harga untuk dropdown — bawaannya per m² per hari. */
function clara_pilihan_harga(): array
{
    return [
        'daily_area'   => 'Per m² / hari  (bawaan)',
        'monthly_area' => 'Per m² / bulan',
        'daily_slot'   => 'Per slot / hari',
        'daily_point'  => 'Per titik / hari',
        'monthly'      => 'Per bulan (tanpa hitungan luas)',
        'fixed'        => 'Lump sum (satu nilai)',
    ];
}

/**
 * Lama sewa dalam BULAN pecahan menurut bulan kalender — kembaran
 * AllocationService::monthlyCalendarAllocations().
 *
 * Bulan yang tercakup penuh bernilai 1; bulan yang tidak penuh bernilai
 * (jumlah hari terpakai / jumlah hari bulan ITU SENDIRI). Jadi 11 Nov 2026
 * s/d 10 Feb 2027 = 20/30 + 1 + 1 + 10/28 = 3,0238 bulan.
 *
 * Dipakai sebagai pengali harga pada kontrak yang diprorata, supaya tarif yang
 * diturunkan dari total kembali persis ke tarif yang disepakati.
 */
/**
 * Harga sewa SEBULAN PENUH untuk kontrak yang dihargai bulanan.
 *
 * Surat kertas yang dipakai selama ini memuat dua angka berurutan: harga sewa
 * satu bulan, lalu hasil prorata untuk masa sewa yang sebenarnya. Tanpa angka
 * sebulan, penyewa tidak punya cara memeriksa dari mana angka prorata datang.
 *
 * Kotak tarif di formulir BOLEH dikosongkan — sales yang menyepakati harga
 * borongan sering mengetik totalnya saja. Kalau begitu angka sebulan tidak
 * hilang, melainkan diturunkan dari nilai sewanya sendiri dibagi faktor
 * prorata; hasilnya sama persis dengan tarif yang seharusnya diketik.
 *
 * 0 = bukan kontrak bulanan, atau tidak cukup bahan untuk menurunkannya —
 * barisnya memang tidak dicetak, bukan dicetak "Rp 0".
 */
function clara_sewa_sebulan(string $pricingType, float $tarif, float $luas, float $sewa,
                            string $mulai, string $akhir): float
{
    $bulanan = in_array($pricingType, ['monthly', 'monthly_area'], true);
    if ($bulanan) {
        $perBulan = $pricingType === 'monthly_area' ? $tarif * $luas : $tarif;
        if ($perBulan > 0) return $perBulan;
    }
    $faktor = clara_bulan_prorata($mulai, $akhir);
    /*
     * Sewa BORONGAN hanya punya harga sebulan bila masa sewanya memang pas
     * sejumlah bulan penuh.
     *
     * Dulu syaratnya cuma "setengah bulan ke atas", dan pembaginya faktor
     * prorata yang berkoma. Kontrak 18/12/2026 s.d 10/01/2027 — 24 hari,
     * borongan Rp 21.500.000 — menghasilkan faktor 0,774 dan surat mencetak
     * "Biaya Sewa / Bulan Rp 27.770.833". Angka itu tidak ada di Surat
     * Penawaran, tidak ada di formulir SKP, tidak pernah diketik siapa pun,
     * dan lebih besar dari nilai kontraknya sendiri. Yang membaca surat
     * menyangka itu tagihan bulanan.
     *
     * Masa sewa 12 bulan pas tetap diturunkan: Rp 324.000.000 dibagi 12 =
     * Rp 27.000.000 adalah pembagian yang bisa dihitung ulang siapa saja, dan
     * memang itu yang ditanya client pada kontrak tahunan.
     *
     * Kontrak yang DIHARGAI per bulan tidak lewat sini — angkanya memang harga
     * sebulan, dan suratnya menyebut "prorate N hari" di sebelah nilainya.
     */
    if (!$bulanan) {
        if ($faktor < 1) return 0.0;
        if (abs($faktor - round($faktor)) > 0.0005) return 0.0;
    }
    return ($faktor > 0 && $sewa > 0) ? round($sewa / $faktor) : 0.0;
}

/** Tambah n bulan tanpa meloncat: 31 Januari + 1 bulan = 28/29 Februari. */
function clara_tambah_bulan(DateTimeImmutable $t, int $n): DateTimeImmutable
{
    $awal = $t->modify('first day of this month')->modify(($n >= 0 ? '+' : '') . $n . ' month');
    return $awal->setDate((int) $awal->format('Y'), (int) $awal->format('n'), min((int) $t->format('j'), (int) $awal->format('t')));
}

/**
 * Masa sewa sebagai bulan penuh ditambah sisa harinya: 14 Jan s/d 31 Mar 2027 = [2, 18].
 * Bulannya dari tanggal ke tanggal (14 ke 13), bukan bulan kalender.
 */
function clara_lama_bulan(DateTimeImmutable $a, DateTimeImmutable $b): array
{
    if ($b < $a) return [0, 0];
    $penuh = 0;
    while ($penuh < 240 && clara_tambah_bulan($a, $penuh + 1)->modify('-1 day') <= $b) $penuh++;
    return [$penuh, max(0, (int) clara_tambah_bulan($a, $penuh)->diff($b)->format('%r%a') + 1)];
}

/** "2 bulan 18 hari", "3 bulan", atau "18 hari". */
function clara_lama_teks(?string $mulai, ?string $akhir): string
{
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $mulai, 0, 10));
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $akhir, 0, 10));
    if (!$a || !$b || $b < $a) return '';
    [$bulan, $hari] = clara_lama_bulan($a, $b);
    return trim(($bulan ? $bulan . ' bulan ' : '') . ($hari ? $hari . ' hari' : ''));
}

/**
 * Nilai sewa dari harga yang diketik di formulir Transaksi dan SKP.
 *
 * Exhibition yang dihargai per bulan memprorata sisa harinya dengan sebulan 30
 * hari, seperti yang selama ini dihitung tim: Rp 18.250.000 sebulan, 14 Jan s/d
 * 31 Mar 2027 = 2 bulan + 18/30 bulan = Rp 47.450.000. AllocationService
 * membaginya dengan jumlah hari siklusnya (31), jadi selama ini totalnya harus
 * diketik sendiri. Gudang dan media tetap menurut AllocationService.
 */
function clara_nilai_sewa(array $trx): float
{
    require_once __DIR__ . '/AllocationService.php';
    $nilai = AllocationService::totalCalculated($trx);
    $cara  = (string) ($trx['pricing_type'] ?? '');
    if (($trx['module'] ?? '') !== 'cl' || !in_array($cara, ['monthly', 'monthly_area'], true)
        || !empty($trx['prorata_kalender']) || !empty($trx['contract_months'])) return $nilai;
    [$penuh, $ekor] = clara_lama_bulan(new DateTimeImmutable((string) $trx['start_date']), new DateTimeImmutable((string) $trx['end_date']));
    $sebulan = (float) $trx['unit_rate'] * max(1.0, (float) ($trx[$cara === 'monthly_area' ? 'area_sqm' : 'quantity'] ?? 1));
    return round($sebulan * ($penuh + min($ekor, 30) / 30));
}

/**
 * Harga nego yang perlu ditampilkan di formulir (Transaksi dan SKP), atau null.
 *
 * Kolom override_amount hampir selalu terisi, karena transaksi dari SKP menyimpan
 * totalnya di sana. Itu baru disebut nego kalau angkanya memang yang dipakai dan
 * berbeda dari hitungan harganya sendiri.
 */
function clara_nego_trx(array $trx): ?float
{
    $nego = (float) ($trx['override_amount'] ?? 0);
    if ($nego <= 0 || abs($nego - (float) $trx['final_amount']) >= 1) return null;
    try { return abs($nego - clara_nilai_sewa($trx)) < 1 ? null : $nego; } catch (Throwable $e) { return $nego; }
}

/**
 * Nilai transaksi dari isian formulir: [total_calculated, override_amount, final_amount].
 * Kembarannya di layar: assets/harga-transaksi.js dan assets/form-baru-skp.js.
 *
 * $lama = baris yang sedang diubah. Selama tanggal, luas, satuan, harga, dan slotnya
 * sama, nilai yang tersimpan tidak dihitung ulang. Dulu membuka Edit untuk membetulkan
 * catatan saja bisa mengubah nilai kontrak: angka lamanya tidak selalu hasil harga kali
 * masa sewa, dan formulirnya tidak pernah memberi tahu.
 */
function clara_nilai_trx(array $trx, float $nego, ?array $lama = null): array
{
    $nilai = clara_nilai_sewa($trx);
    if ($lama && clara_harga_sama($trx, $lama) && abs($nego - (float) clara_nego_trx($lama)) < 1) {
        return [(float) $lama['total_calculated'], $lama['override_amount'], (float) $lama['final_amount']];
    }
    if ($nego > 0) return [$nilai, $nego, $nego];
    // Sisa hari exhibition dibagi 30, sedangkan AllocationService membaginya dengan hari
    // siklus. Kalau hasilnya beda, totalnya ditulis juga sebagai override supaya bagian
    // yang menghitung lewat AllocationService memakai angka yang sama.
    return [$nilai, abs($nilai - AllocationService::totalCalculated($trx)) >= 1 ? $nilai : null, $nilai];
}

/** Isian yang menentukan nilai transaksi tidak berubah. */
function clara_harga_sama(array $a, array $b): bool
{
    foreach (['start_date', 'end_date', 'pricing_type'] as $k) if ((string) $a[$k] !== (string) $b[$k]) return false;
    foreach (['unit_rate', 'area_sqm', 'slots', 'contract_months'] as $k) if (abs((float) ($a[$k] ?? 0) - (float) ($b[$k] ?? 0)) >= 0.005) return false;
    return true;
}

/**
 * Sewa yang bulan terakhirnya TIDAK PENUH, dirinci tiap periode.
 *
 * 14 Jan s/d 31 Mar 2027 seharga Rp 47.450.000 adalah dua bulan penuh Rp
 * 18.250.000 lalu 18 hari Rp 10.950.000. Dulu suratnya membagi totalnya rata
 * dengan 3 dan menyebut "Harga Sewa / Bulan Rp 15.816.667", angka yang tidak
 * pernah disepakati siapa pun.
 *
 * Harga sebulannya, berurutan: tarif yang diketik bila memang menghasilkan
 * totalnya; kalau tarifnya kosong, diturunkan dari totalnya dengan sisa hari
 * dibagi 30 (kebiasaan tim menghitung prorate), lalu dibagi jumlah hari siklus.
 * Turunan hanya dipakai kalau hasilnya bulat ribuan. Selain itu 'baris' kosong
 * dan suratnya cukup menyebut totalnya, tanpa mengarang harga sebulan.
 *
 * null = tidak ada sisa hari, atau sewanya kurang dari sebulan.
 *
 * @return array{bulan:float,penuh:int,ekor:int,baris:array<int,array{dari:string,sampai:string,hari:int,nilai:float}>}|null
 */
function clara_sewa_per_periode(string $pricingType, float $tarif, float $luas, float $sewa, string $mulai, string $akhir): ?array
{
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', substr($mulai, 0, 10));
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', substr($akhir, 0, 10));
    if (!$a || !$b || $b < $a || $sewa <= 0) return null;
    $lama  = fn(DateTimeImmutable $x, DateTimeImmutable $y): int => (int) $x->diff($y)->format('%a') + 1;
    [$penuh, $ekor] = clara_lama_bulan($a, $b);
    if ($penuh < 1 || $penuh >= 240 || $ekor < 1) return null;
    $siklus = $lama(clara_tambah_bulan($a, $penuh), clara_tambah_bulan($a, $penuh + 1)->modify('-1 day'));
    $hasil  = ['bulan' => 0.0, 'penuh' => $penuh, 'ekor' => $ekor, 'baris' => []];

    $rentang = [];
    for ($k = 0; $k <= $penuh; $k++) {
        $x = clara_tambah_bulan($a, $k);
        $y = $k === $penuh ? $b : clara_tambah_bulan($a, $k + 1)->modify('-1 day');
        $rentang[] = ['dari' => $x->format('Y-m-d'), 'sampai' => $y->format('Y-m-d'), 'hari' => $lama($x, $y), 'nilai' => 0.0];
    }

    // Dihargai per hari: tiap periode senilai harinya sendiri.
    if ($tarif > 0 && in_array($pricingType, ['daily_area', 'daily_slot', 'daily_point'], true)) {
        $perHari = $sewa / $lama($a, $b);
        $kali    = $perHari / $tarif;
        if ($pricingType === 'daily_area' ? abs($kali - $luas) < 0.005 : ($kali > 0.999 && abs($kali - round($kali)) < 0.0005)) {
            $terpakai = 0.0;
            foreach ($rentang as $i => $r) {
                $rentang[$i]['nilai'] = $i === $penuh ? $sewa - $terpakai : round($perHari * $r['hari']);
                $terpakai += $rentang[$i]['nilai'];
            }
            $hasil['baris'] = $rentang;
            return $hasil;
        }
    }

    $sebulan = 0.0;
    $tarifBulan = $pricingType === 'monthly_area' ? $tarif * $luas : ($pricingType === 'monthly' ? $tarif : 0.0);
    if ($tarifBulan > 0) {
        $sisa = $sewa - $penuh * $tarifBulan;
        foreach ([30, $siklus] as $bagi) if (abs($sisa - $tarifBulan * $ekor / $bagi) <= max(1.0, $tarifBulan * 0.0005)) { $sebulan = round($tarifBulan); break; }
    }
    // Tarif yang diketik masuk akal tapi tidak menghasilkan totalnya berarti
    // totalnya hasil nego: jangan diganti dengan harga sebulan versi sendiri.
    $kira = $tarifBulan > 0 ? $sewa / ($tarifBulan * ($penuh + $ekor / 30)) : 0.0;
    if ($sebulan <= 0 && !($kira > 0.5 && $kira < 2)) {
        foreach ([30, $siklus] as $bagi) {
            $x = $sewa / ($penuh + $ekor / $bagi);
            if ($x >= 1000 && abs($x - round($x / 1000) * 1000) < 1) { $sebulan = round($x / 1000) * 1000; break; }
        }
    }
    if ($sebulan <= 0 || $sewa - $penuh * $sebulan <= 0) return $hasil;
    foreach ($rentang as $i => $r) $rentang[$i]['nilai'] = $i === $penuh ? $sewa - $penuh * $sebulan : $sebulan;
    $hasil['bulan'] = $sebulan;
    $hasil['baris'] = $rentang;
    return $hasil;
}

/** Jumlah bulan bila masa sewanya PAS bulan penuh (14 Jan – 13 Apr = 3), selain itu 0. */
function clara_bulan_pas(string $mulai, string $akhir): int
{
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', substr($mulai, 0, 10));
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', substr($akhir, 0, 10));
    if (!$a || !$b || $b < $a) return 0;
    $n = ((int) $b->format('Y') - (int) $a->format('Y')) * 12 + (int) $b->format('n') - (int) $a->format('n');
    foreach ([$n, $n + 1] as $k) if ($k > 0 && clara_tambah_bulan($a, $k)->modify('-1 day') == $b) return $k;
    return 0;
}

/** "14 Januari – 13 Februari 2027", "14 – 31 Maret 2027", "14 Desember 2026 – 13 Januari 2027". */
function clara_rentang_panjang(string $dari, string $sampai): string
{
    $bln = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $a = strtotime($dari); $b = strtotime($sampai);
    if ($a === false || $b === false) return '';
    $akhir = date('j', $b) . ' ' . $bln[(int) date('n', $b)] . ' ' . date('Y', $b);
    if (date('Y-m-d', $a) === date('Y-m-d', $b)) return $akhir;
    $awal = date('j', $a);
    if (date('Y-m', $a) !== date('Y-m', $b)) $awal .= ' ' . $bln[(int) date('n', $a)];
    if (date('Y', $a) !== date('Y', $b)) $awal .= ' ' . date('Y', $a);
    return $awal . ' – ' . $akhir;
}

/**
 * Jumlah hari yang dipakai sebagai dasar prorata — 0 bila masa sewanya pas
 * sejumlah bulan penuh, karena yang begitu tidak diprorata sama sekali.
 */
function clara_prorata_hari(string $pricingType, string $mulai, string $akhir): int
{
    $faktor = clara_bulan_prorata($mulai, $akhir);
    // Sama dengan clara_sewa_sebulan(): sewa pendek tidak punya dasar prorata
    // bulanan, jadi keterangannya pun tidak dicetak.
    if (!in_array($pricingType, ['monthly', 'monthly_area'], true) && $faktor < 0.5) return 0;
    if ($faktor <= 0 || abs($faktor - round($faktor)) <= 0.0005) return 0;
    $ts = strtotime($mulai); $te = strtotime($akhir);
    if ($ts === false || $te === false || $te < $ts) return 0;
    return (int) floor(($te - $ts) / 86400) + 1;
}

function clara_bulan_prorata(string $mulai, string $akhir): float
{
    if ($mulai === '' || $akhir === '') return 0.0;
    try {
        $s = new DateTimeImmutable($mulai);
        $e = new DateTimeImmutable($akhir);
    } catch (Throwable $x) { return 0.0; }
    if ($e < $s) return 0.0;

    $jml = 0.0;
    $kursor = $s->modify('first day of this month');
    while ($kursor <= $e) {
        $awalBulan  = $kursor;
        $akhirBulan = $kursor->modify('last day of this month');
        $a = $awalBulan  < $s ? $s : $awalBulan;
        $b = $akhirBulan > $e ? $e : $akhirBulan;
        if ($a <= $b) {
            $penuh = $a->format('Y-m-d') === $awalBulan->format('Y-m-d')
                  && $b->format('Y-m-d') === $akhirBulan->format('Y-m-d');
            $jml += $penuh
                ? 1.0
                : ((int) $a->diff($b)->format('%a') + 1) / (int) $akhirBulan->format('d');
        }
        $kursor = $kursor->modify('+1 month');
    }
    return $jml;
}

/**
 * Pengali harga sebuah penawaran/transaksi — berapa "satuan" yang dikalikan tarif.
 *
 *   daily_area  : luas × hari      daily_slot : slot × hari
 *   daily_point : hari             monthly    : jumlah bulan
 *   fixed       : 1
 *
 * Diturunkan dari STRUKTUR kontraknya, BUKAN dari total ÷ tarif.
 *
 * Membagi total dengan tarif kelihatan lebih mudah dan selalu "pas", tetapi
 * salah begitu nilainya di-override: tarif yang tersimpan tidak lagi
 * mencerminkan harga sebenarnya, dan baris diskon memakai pengali karangan.
 * Pernah mencetak "Harga Sewa sebelum diskon Rp 66.600.000" pada kontrak 3
 * bulan yang tarif publishnya Rp 3.700.000/bulan — mestinya Rp 11.100.000.
 */
function clara_pengali_harga(array $o, bool $transaksi = false): float
{
    // Transaksi tanpa jumlah bulan menghitung sisa harinya juga (2 bulan 18 hari = 2,6),
    // sedangkan Surat Penawaran membulatkannya ke atas. Pengalinya harus ikut nilainya,
    // kalau tidak baris harga sebelum diskon menyebut 3 bulan untuk sewa 2 bulan 18 hari.
    if ($transaksi && empty($o['contract_months']) && in_array($o['pricing_type'] ?? '', ['monthly', 'monthly_area'], true)
        && !empty($o['start_date']) && !empty($o['end_date']) && $o['end_date'] >= $o['start_date']) {
        return clara_nilai_sewa(['unit_rate' => 1000000] + $o) / 1000000;
    }
    $hari = 0;
    $s = $o['start_date'] ?? null;
    $e = $o['end_date'] ?? null;
    if ($s && $e) {
        $ts = strtotime((string) $s); $te = strtotime((string) $e);
        if ($ts !== false && $te !== false && $te >= $ts) $hari = (int) floor(($te - $ts) / 86400) + 1;
    }
    $bulan = (int) ($o['contract_months'] ?? 0);
    if ($bulan < 1 && $s && $e) {
        $ts = strtotime((string) $s); $te = strtotime((string) $e);
        if ($ts !== false && $te !== false && $te >= $ts) {
            $bulan = ((int) date('Y', $te) - (int) date('Y', $ts)) * 12
                   + ((int) date('n', $te) - (int) date('n', $ts));
            if ((int) date('j', $te) >= (int) date('j', $ts)) $bulan++;
        }
    }
    $bulan = max(1, $bulan);
    $luas  = max(1.0, (float) ($o['area_sqm'] ?? 0));
    $slot  = max(1.0, (float) ($o['slots'] ?? 0));
    // Kontrak prorata TIDAK dikalikan bulan bulat. Sewa 11 Nov s/d 10 Feb
    // yang diprorata bernilai 3,0238 bulan, bukan 3 — dan pengali inilah yang
    // dipakai menurunkan "tarif setelah diskon" dari total. Dengan 3, tarif
    // yang tercetak di surat jadi Rp 10.079.365 untuk harga yang disepakati
    // Rp 10.000.000: angka yang tidak pernah dinegosiasikan siapa pun.
    $pt = (string) ($o['pricing_type'] ?? '');
    if (!empty($o['prorata_kalender']) && in_array($pt, ['monthly', 'monthly_area'], true)) {
        $bulanPro = clara_bulan_prorata((string) ($o['start_date'] ?? ''), (string) ($o['end_date'] ?? ''));
        if ($bulanPro > 0) $bulan = $bulanPro;
    }

    return match ($pt) {
        'daily_point' => (float) $hari,
        'daily_slot'  => $slot * $hari,
        'daily_area'  => $luas * $hari,
        'monthly'     => (float) $bulan,
        'monthly_area' => $luas * $bulan,
        'fixed'       => 1.0,
        default       => 0.0,
    };
}

/**
 * Password sementara acak untuk akun baru / reset. Memenuhi validate_password(),
 * tanpa huruf/angka yang mirip (0 O 1 l I) karena sering diketik ulang dari WA.
 */
function password_sementara(int $panjang = 12): string
{
    $kelompok = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '!@#%&?'];
    $ambil    = static fn (string $s): string => $s[random_int(0, strlen($s) - 1)];
    $huruf    = array_map($ambil, $kelompok);
    $semua    = $kelompok[0] . $kelompok[1] . $kelompok[2];
    while (count($huruf) < max(8, $panjang)) {
        $huruf[] = $ambil($semua);
    }
    for ($i = count($huruf) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$huruf[$i], $huruf[$j]] = [$huruf[$j], $huruf[$i]];
    }
    return implode('', $huruf);
}

function validate_password(string $pw): ?string
{
    if (strlen($pw) < 8)                          return 'Password minimal 8 karakter.';
    if (!preg_match('/[A-Z]/', $pw))              return 'Password harus mengandung minimal 1 huruf besar.';
    if (!preg_match('/[a-z]/', $pw))              return 'Password harus mengandung minimal 1 huruf kecil.';
    if (!preg_match('/[0-9]/', $pw))              return 'Password harus mengandung minimal 1 angka.';
    if (!preg_match('/[^A-Za-z0-9]/', $pw))       return 'Password harus mengandung minimal 1 karakter spesial (!@#$%^&* dll).';
    if ($pw === '123456')                          return 'Gunakan password selain password default.';
    return null;
}

/** Formatter untuk mendukung **bold** dengan aman (pentest-safe karena di-escape dulu). */
function clara_format_bold(?string $text): string
{
    $escaped = h($text);
    return preg_replace('/\*\*(.*?)\*\*/s', '<strong>$1</strong>', $escaped);
}

/**
 * Cari transaksi KEMBAR PERSIS: properti, modul, unit, client, dan rentang
 * tanggal yang sama persis. Mengembalikan barisnya, atau null bila tidak ada.
 *
 * Dua baris seperti ini tidak pernah benar. Satu unit tidak bisa disewa oleh
 * client yang sama, untuk tanggal yang sama, dua kali — yang terjadi di
 * lapangan selalu salah satu dari ini:
 *
 *   - beberapa PIC sama-sama menginput satu deal supaya sama-sama kebagian
 *     achievement (yang mereka cari sebenarnya Pembagian PIC, bukan baris baru);
 *   - satu orang menekan Simpan dua kali;
 *   - transaksi sudah diinput manual, lalu dibuatkan penawaran + SKP untuk
 *     kesepakatan yang sama.
 *
 * Akibatnya nilainya terhitung PENUH dua kali di laporan, dashboard, dan
 * achievement — per 23 Oktober 2026 ada 17 kontrak seperti ini senilai
 * Rp 1,175 miliar, yang tertua sejak April 2026. Peringatan overlap di
 * formulir sudah ada sejak lama, tetapi ia hanya peringatan JavaScript yang
 * bisa dilewati; karena itu penjagaan ini ada di sisi server.
 *
 * Barisnya dikembalikan utuh (bukan sekadar true) supaya pesan penolakan bisa
 * menyebut nomor transaksi & PIC yang sudah ada — tanpa itu orang tidak tahu
 * harus mencari ke mana, dan akhirnya menginput ulang dengan tanggal digeser
 * sehari supaya lolos.
 *
 * Yang SENGAJA tidak dicakup: periode yang cuma bertindih sebagian. Itu bisa
 * sah (unit berganti penyewa di tengah bulan, kontrak diperpanjang dengan
 * tanggal menyambung) dan urusannya peringatan overlap, bukan penolakan.
 *
 * client_id dibandingkan dengan <=> supaya dua baris yang sama-sama tanpa
 * client (NULL) tetap terbaca kembar; dengan '=' biasa NULL tidak pernah sama
 * dengan apa pun, termasuk NULL lain.
 */
function transaksi_kembar(
    PDO $pdo,
    int $pid,
    string $module,
    string $masterCode,
    ?int $clientId,
    string $start,
    string $end,
    int $kecualiId = 0
): ?array {
    // Tanpa kode unit tidak ada yang bisa dibandingkan — modul Media lama
    // menyimpan baris tanpa master_code, dan menolaknya berdasar tanggal saja
    // akan memblokir pekerjaan yang sah.
    if (trim($masterCode) === '' || $start === '' || $end === '') return null;

    $q = $pdo->prepare(
        "SELECT t.id, t.pic_name, t.created_by, t.created_at,
                COALESCE(t.final_amount, t.total_calculated) nilai,
                COALESCE(c.company_name, c.brand_name, '') client_name
         FROM transactions t
         LEFT JOIN master_clients c ON c.id = t.client_id
         WHERE t.property_id = ? AND t.module = ? AND t.master_code = ?
           AND t.client_id <=> ?
           AND t.start_date = ? AND t.end_date = ?
           AND t.deleted_at IS NULL
           AND COALESCE(t.status, '') <> 'cancelled'
           AND (? = 0 OR t.id <> ?)
         ORDER BY t.id LIMIT 1"
    );
    $q->execute([$pid, $module, $masterCode, $clientId, $start, $end, $kecualiId, $kecualiId]);
    return $q->fetch() ?: null;
}

/**
 * Kalimat penolakan untuk transaksi kembar. Dipisah dari pencariannya supaya
 * formulir transaksi dan persetujuan SKP menyebut hal yang sama persis —
 * dua kalimat berbeda untuk satu aturan membuat orang mengira ada dua aturan.
 */
function pesan_transaksi_kembar(array $kembar, string $masterCode, string $start, string $end): string
{
    $pic = trim((string) ($kembar['pic_name'] ?? '')) ?: trim((string) ($kembar['created_by'] ?? '')) ?: 'PIC lain';
    return 'Transaksi tidak disimpan — kesepakatan ini SUDAH ada di sistem. '
        . 'Unit ' . unit_nama($masterCode) . ' untuk client yang sama, periode '
        . date('d/m/Y', strtotime($start)) . ' s/d ' . date('d/m/Y', strtotime($end)) . ', sudah tercatat sebagai '
        . 'transaksi #' . (int) $kembar['id'] . ' atas nama ' . $pic
        . ' senilai ' . money((float) $kembar['nilai']) . '. '
        . 'Kalau deal ini memang dikerjakan lebih dari satu PIC, JANGAN dibuat ulang — '
        . 'buka transaksi #' . (int) $kembar['id'] . ' lalu pakai Pembagian PIC, '
        . 'supaya nilainya dibagi, bukan dihitung dua kali.';
}

/**
 * Penyaring "transaksi ini benar-benar mengikat" untuk dipakai di WHERE.
 *
 * Tiga keadaan membuat sebuah baris transaksi TIDAK boleh lagi dianggap
 * mengunci unitnya:
 *
 *   - sudah dihapus (deleted_at);
 *   - dibatalkan (status 'cancelled');
 *   - dokumennya DITOLAK. Saat SKP ditolak, alokasi income-nya dilepas
 *     (lihat skp_reject) tetapi barisnya sengaja dibiarkan hidup supaya
 *     dokumennya masih bisa diperbaiki. Akibat sampingannya: unit itu tetap
 *     terbaca "terisi" di Occupancy Harian, jadi sales tidak menawarkannya
 *     padahal kosong. Per 23 Oktober 2026 ada 5 unit yang terkunci begini
 *     sampai Desember (UG-005, LG-005, LG-049, GF-019, GF-004).
 *
 * $alias selalu datang dari kode pemanggil (huruf alias tabel), tidak pernah
 * dari input user — karena itu aman diinterpolasi.
 */
function transaksi_sah_sql(string $alias = 't'): string
{
    $a = $alias;
    return "$a.deleted_at IS NULL
            AND COALESCE($a.status, '') <> 'cancelled'
            AND COALESCE((SELECT s9.status FROM skp_documents s9
                           WHERE s9.property_id = $a.property_id
                             AND (s9.transaction_id = $a.id OR s9.id = $a.skp_id)
                           ORDER BY s9.id DESC LIMIT 1), '') <> 'rejected'";
}

/**
 * Dokumen (SKP/SKS/Form Utilities) yang MASIH BERLAKU untuk satu penawaran atau
 * transaksi. 0 = belum ada.
 *
 * Dokumen yang dibuang atau dihapus hanya ditandai deleted_at; barisnya tetap
 * ada dan tetap menunjuk penawarannya. Pencarian yang lupa menyaringnya membuat
 * "Buat SKP" membuka kembali draft yang sudah dibuang: bisa diisi dan disubmit,
 * tetapi tidak pernah tampil di daftar SKP maupun di antrean pemeriksa.
 */
function skp_aktif_id(PDO $pdo, int $pid, int $offerId, int $trxId = 0): int
{
    $kolom = $offerId > 0 ? 'offer_id' : 'transaction_id';
    $nilai = $offerId > 0 ? $offerId : $trxId;
    if ($nilai <= 0) return 0;
    $st = $pdo->prepare("SELECT id FROM skp_documents
                          WHERE $kolom = ? AND property_id = ? AND deleted_at IS NULL
                          ORDER BY id DESC LIMIT 1");
    $st->execute([$nilai, $pid]);
    return (int) $st->fetchColumn();
}

/**
 * Lepaskan dokumen TERHAPUS dari penawaran/transaksinya supaya dokumen
 * penggantinya bisa dibuat. Mengembalikan id dokumen yang dilepas.
 *
 * offer_id dan transaction_id di skp_documents masing-masing unik, jadi dokumen
 * terhapus tetap menduduki tempatnya dan penggantinya ditolak basis data.
 * Penawaran asalnya disimpan di offer_id_lama (migrasi 123): dari situ
 * "Pulihkan" tahu bahwa penawaran itu sudah punya dokumen baru. Identitas yang
 * selama ini dibaca lewat penawarannya disalin ke barisnya sendiri, supaya
 * jejaknya tetap terbaca dan scan KTP/NPWP-nya masih bisa dipakai ulang.
 */
function skp_lepas_terhapus(PDO $pdo, int $pid, int $offerId, int $trxId = 0): array
{
    $kolom = $offerId > 0 ? 'offer_id' : 'transaction_id';
    $nilai = $offerId > 0 ? $offerId : $trxId;
    if ($nilai <= 0) return [];
    $st = $pdo->prepare("SELECT id FROM skp_documents
                          WHERE $kolom = ? AND property_id = ? AND deleted_at IS NOT NULL");
    $st->execute([$nilai, $pid]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) return [];

    $asal = $pdo->prepare('SELECT client_id, contact_id, master_code, start_date, end_date, pic_name
                             FROM ' . ($offerId > 0 ? 'offers' : 'transactions') . ' WHERE id = ? AND property_id = ?');
    $asal->execute([$nilai, $pid]);
    $a = $asal->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach ($ids as $id) {
        $pdo->prepare("UPDATE skp_documents
                          SET client_id = COALESCE(client_id, ?), contact_id = COALESCE(contact_id, ?),
                              master_code = COALESCE(master_code, ?), start_date = COALESCE(start_date, ?),
                              end_date = COALESCE(end_date, ?), pic_name = COALESCE(NULLIF(pic_name, ''), ?)
                        WHERE id = ?")
            ->execute([$a['client_id'] ?? null, $a['contact_id'] ?? null, $a['master_code'] ?? null,
                       $a['start_date'] ?? null, $a['end_date'] ?? null, $a['pic_name'] ?? null, $id]);
        if ($offerId <= 0) {
            $pdo->prepare('UPDATE skp_documents SET transaction_id = NULL WHERE id = ?')->execute([$id]);
            continue;
        }
        try {
            $pdo->prepare('UPDATE skp_documents SET offer_id_lama = offer_id, offer_id = NULL
                            WHERE id = ? AND offer_id IS NOT NULL')->execute([$id]);
        } catch (PDOException $e) {
            // Migrasi 123 belum dijalankan: kolom asalnya belum ada. Dokumen
            // barunya tetap harus bisa dibuat.
            if (($e->errorInfo[1] ?? 0) !== 1054) throw $e;
            $pdo->prepare('UPDATE skp_documents SET offer_id = NULL WHERE id = ?')->execute([$id]);
        }
    }
    return $ids;
}
