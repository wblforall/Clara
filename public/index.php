<?php
declare(strict_types=1);

define('APP_PUBLIC', __DIR__);
define('APP_ROOT',   dirname(__DIR__));
define('CSS_VER',    filemtime(__DIR__ . '/assets/app.css'));

require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/AiNarasi.php';
require_once __DIR__ . '/../app/ViewAs.php';
require_once __DIR__ . '/../app/AllocationService.php';
require_once __DIR__ . '/../app/Pembayaran.php';
require_once __DIR__ . '/../app/DashboardService.php';
require_once __DIR__ . '/../app/pages/bootstrap.php';

$config = require __DIR__ . '/../app/config.php';
date_default_timezone_set($config['timezone'] ?? 'Asia/Makassar');
if ($config['app_debug']) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    // Di server, galat yang tak tertangani sebelumnya berakhir sebagai layar
    // kosong "HTTP ERROR 500" — pemakai tidak tahu apa yang salah dan kita tak
    // tahu harus melihat ke mana. Sekarang pesannya terbaca, lengkap dengan
    // kode rujukan yang sama persis dengan yang tercatat di error log, jadi
    // satu laporan dari pemakai cukup untuk menemukan barisnya.
    set_exception_handler(static function (Throwable $e): void {
        $kode = strtoupper(substr(md5($e->getFile() . $e->getLine() . $e->getMessage()), 0, 6))
            . '-' . date('Hi');
        error_log('[CLARA ' . $kode . '] ' . get_class($e) . ': ' . $e->getMessage()
            . ' di ' . $e->getFile() . ':' . $e->getLine()
            . ' | rute=' . (string) ($_GET['r'] ?? '-')
            . ' id=' . (string) ($_GET['id'] ?? '-')
            . "\n" . $e->getTraceAsString());

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!doctype html><meta charset="utf-8"><title>Halaman gagal dibuka — CLARA</title>'
            . '<div style="max-width:640px;margin:14vh auto;padding:0 24px;'
            . 'font:15px/1.6 system-ui,-apple-system,Segoe UI,sans-serif;color:#1e293b">'
            . '<h1 style="font-size:20px;margin:0 0 10px;color:#0d9488">Halaman ini gagal dibuka</h1>'
            . '<p style="margin:0 0 14px">Data yang dibuka tidak bisa diproses. Pekerjaan lain tidak '
            . 'terpengaruh — halaman lain tetap bisa dipakai seperti biasa.</p>'
            . '<p style="margin:0 0 20px">Sampaikan kode ini ke IT supaya bisa langsung ditelusuri:<br>'
            . '<b style="font-family:ui-monospace,Menlo,monospace;font-size:17px;letter-spacing:1px">'
            . htmlspecialchars($kode, ENT_QUOTES) . '</b></p>'
            . '<p style="margin:0"><a href="?r=dashboard" style="color:#0d9488">&larr; Kembali ke Dashboard</a></p>'
            . '</div>';
    });
}
ini_set('serialize_precision', '-1');

$route          = getv('r', 'dashboard');
$isDisplayRoute = in_array($route, ['display', 'display_data'], true);

if (!$isDisplayRoute && session_status() !== PHP_SESSION_ACTIVE) {
    $sessionPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'clara-sessions';
    if ((is_dir($sessionPath) || @mkdir($sessionPath, 0775, true)) && is_writable($sessionPath)) {
        ini_set('session.save_path', $sessionPath);
    }
    // Bawaan PHP membuang sesi yang diam 24 menit, lebih cepat dari batas 30 menit kita.
    ini_set('session.gc_maxlifetime', '3600');
    // Harden cookie sesi: HttpOnly (anti pencurian via XSS), SameSite=Lax (anti
    // CSRF lintas situs), Secure otomatis saat HTTPS (di lokal HTTP tetap jalan).
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'samesite' => 'Lax',
    ]);
    session_name('CLARA');
    session_start();
}

define('SESSION_TIMEOUT', 1800);
if (!$isDisplayRoute && isset($_SESSION['user'])) {
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_TIMEOUT) {
        session_unset();
        session_destroy();
        session_start();
        flash('Sesi Anda telah berakhir. Silakan masuk kembali.');
        header('Location: ?r=login');
        exit;
    }
    // sesi_cek&intip hanya melihat sisa waktunya; tab yang didiamkan tidak memperpanjang sesi.
    $intip = $route === 'sesi_cek' && isset($_GET['intip']);
    if (!$intip && (!isset($_SESSION['last_activity']) || (time() - $_SESSION['last_activity']) > 60)) {
        $_SESSION['last_activity'] = time();
    }
}

// Mode "Lihat sebagai": koneksi dibuat baca-saja SEBELUM dipakai siapa pun,
// supaya tidak ada satu pun jalur yang sempat menulis (lihat app/ViewAs.php).
if (!empty($_SESSION['view_as'])) {
    Database::bacaSaja();
}

try {
    $pdo = Database::connect();
} catch (Throwable $e) {
    http_response_code(500);
    echo '<h1>Koneksi database gagal</h1>';
    echo '<p>Cek file .env dan pastikan database sudah dibuat.</p>';
    if ($config['app_debug']) {
        echo '<pre>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</pre>';
    }
    exit;
}

// ─── Refresh nama properti dari DB (supaya perubahan nama langsung efektif tanpa re-login) ──
if (!$isDisplayRoute && !empty($_SESSION['allowed_properties'])
    && (time() - ($_SESSION['_prop_refresh_at'] ?? 0)) > 300) {
    try {
        $ids   = array_map('intval', array_column($_SESSION['allowed_properties'], 'id'));
        $ph    = implode(',', $ids);
        $fresh = $pdo->query("SELECT id, name FROM properties WHERE id IN ($ph)")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($_SESSION['allowed_properties'] as &$_ap) {
            if (isset($fresh[(int)$_ap['id']])) $_ap['name'] = $fresh[(int)$_ap['id']];
        }
        $_SESSION['_prop_refresh_at'] = time();
        unset($_ap, $fresh, $ids, $ph);
    } catch (Throwable $_e) {}
}

// ─── masterConfig for master.php ─────────────────────────────────────────────
$masterConfig = [
    'media' => [
        'title'     => 'Master Media',
        'table'     => 'master_media',
        'key'       => 'code',
        'sortable'  => true,
        'columns'   => ['code', 'media_type', 'location', 'point', 'size', 'quantity', 'slots', 'rate', 'pricing_type', 'projection_monthly', 'status'],
        'fields'    => [
            'code' => 'Kode', 'media_type' => 'Jenis Media', 'location' => 'Lokasi', 'point' => 'Titik',
            'size' => 'Ukuran', 'quantity' => 'Qty', 'slots' => 'Slot per Hari', 'rate' => 'Tarif',
            'pricing_type' => 'Pricing Type', 'package_note' => 'Paket/Keterangan',
            'projection_monthly' => 'Potensi Bulanan', 'status' => 'Status',
        ],
        'order'     => 'sort_order ASC, code ASC',
        'search'    => ['code', 'media_type', 'location', 'point', 'size', 'package_note'],
    ],
    'cl' => [
        'title'     => 'Master Exhibition',
        'table'     => 'master_cl_units',
        'key'       => 'code',
        'sortable'  => true,
        'columns'   => ['code', 'floor', 'location_name', 'unit_type', 'area_sqm', 'rate', 'projection_monthly', 'status'],
        'fields'    => [
            'code' => 'Kode', 'floor' => 'Lantai', 'location_name' => 'Nama Lokasi', 'unit_type' => 'Tipe Unit',
            'area_sqm' => 'Luas m²', 'rate' => 'Tarif per Hari / m²', 'projection_monthly' => 'Potensi Bulanan',
            'status' => 'Status',
        ],
        'order'     => "sort_order ASC, CASE floor WHEN 'LG' THEN 1 WHEN 'GF' THEN 2 WHEN 'UG' THEN 3 WHEN 'FF' THEN 4 WHEN 'SF' THEN 5 ELSE 6 END, code",
        'search'    => ['code', 'floor', 'location_name', 'unit_type'],
    ],
    'cl_unit_type' => [
        'title'     => 'Master Tipe Unit',
        'table'     => 'master_cl_unit_types',
        'key'       => 'name',
        'sortable'  => true,
        'columns'   => ['name', 'status'],
        'fields'    => ['name' => 'Nama Tipe', 'status' => 'Status'],
        'order'     => 'sort_order ASC, name ASC',
        'search'    => ['name'],
    ],
    'gudang' => [
        'title'     => 'Master Gudang',
        'table'     => 'master_gudang',
        'key'       => 'code',
        'sortable'  => true,
        'columns'   => ['code', 'location', 'name', 'area_sqm', 'monthly_rate', 'projection_monthly', 'status'],
        'fields'    => [
            'code' => 'Kode', 'location' => 'Lokasi', 'name' => 'Nama Gudang/Tenant', 'area_sqm' => 'Luas m²',
            'monthly_rate' => 'Tarif per m² / Bulan', 'projection_monthly' => 'Potensi Bulanan', 'status' => 'Status',
        ],
        'order'     => 'sort_order ASC, code ASC',
        'search'    => ['code', 'location', 'name'],
    ],
    'pic' => [
        'title'         => 'Master PIC',
        'table'         => 'master_pic',
        'key'           => 'name',
        'columns'       => ['name', 'full_name', 'color', 'role_name', 'email', 'phone', 'commission_cat', 'show_achievement', 'target_share', 'user_id', 'status'],
        'column_labels' => ['user_id' => 'User Akun', 'commission_cat' => 'Kategori Komisi', 'show_achievement' => 'Achievement', 'phone' => 'WhatsApp', 'color' => 'Warna', 'full_name' => 'Nama Lengkap'],
        'fields'        => [
            // Nama PIC dipakai sebagai KUNCI di transaksi, alokasi, dan laporan —
            // jangan diubah jadi nama lengkap. Nama lengkapnya ditulis terpisah
            // di bawah ini, dan hanya itu yang tercetak di surat.
            'name' => 'Nama PIC', 'full_name' => 'Nama Lengkap (dicetak di surat)', 'role_name' => 'Jabatan',
            // Warna ini yang mewarnai kotak di Kalender Pameran — satu orang satu
            // warna, seperti di spreadsheet yang dipakai tim selama ini.
            'color' => 'Warna di Kalender',
            'email' => 'Email (untuk surat penawaran)', 'phone' => 'No. WhatsApp (untuk surat penawaran)',
            'commission_cat' => 'Kategori Komisi', 'show_achievement' => 'Tampil di Achievement PIC',
            'show_in_offer' => 'Tampil di pilihan Penawaran',
            'target_share' => 'Porsi Target', 'user_id' => 'User Akun', 'status' => 'Status',
        ],
        'search'        => ['name', 'full_name', 'role_name', 'email', 'phone'],
    ],
    'holiday' => [
        'title'         => 'Hari Libur',
        'table'         => 'holidays',
        'key'           => 'holiday_date',
        'order'         => 'holiday_date DESC',
        'columns'       => ['holiday_date', 'name', 'status'],
        'column_labels' => ['holiday_date' => 'Tanggal', 'name' => 'Keterangan'],
        'fields'        => [
            // Ditandai di Kalender Pameran, dan didaftar di bawahnya seperti
            // blok "KET : HARI LIBUR" di lembar kerja tim.
            'holiday_date' => 'Tanggal', 'name' => 'Keterangan', 'status' => 'Status',
        ],
        'search'        => ['name'],
    ],
    'target' => [
        'title'   => 'Target Bulanan',
        'table'   => 'targets_monthly',
        'key'     => 'period_key',
        'columns' => ['period_key', 'target_amount'],
        'fields'  => [
            'period_key' => 'Periode YYYY-MM', 'target_amount' => 'Target Amount',
        ],
    ],
];

// ─── Routes that bypass login ─────────────────────────────────────────────────
if ($route === 'login') {
    require_once APP_ROOT . '/app/pages/auth.php';
    login_page($pdo);
    exit;
}

// API baca-saja daftar gudang untuk OpsJobs (penautan meteran) — token header.
if ($route === 'api_gudang') {
    require_once APP_ROOT . '/app/pages/api_gudang.php';
    api_gudang($pdo);
}

if (in_array($route, ['display', 'display_data'], true)) {
    require_once APP_ROOT . '/app/pages/dashboard.php';
    if (!display_authorized($config)) {
        http_response_code(403);
        exit('Display token tidak valid.');
    }
    if ($route === 'display_data') {
        display_json($pdo);
    }
    display_page($pdo, $config);
    exit;
}

if ($route === 'logout') {
    // Menekan Logout selagi meminjam sudut pandang orang lain hampir selalu
    // berarti "sudahi modenya", bukan "keluarkan saya dari CLARA".
    if (ViewAs::aktif()) {
        ViewAs::selesai();
        redirect_to('users');
    }
    if (!$isDisplayRoute) {
        audit($pdo, 'logout', 'users', isset($_SESSION['user']['id']) ? (string)$_SESSION['user']['id'] : null, [], [], 'auth');
    }
    session_destroy();
    redirect_to('login');
}

// ─── Property selector ────────────────────────────────────────────────────────
if ($route === 'select_property') {
    require_once APP_ROOT . '/app/pages/auth.php';
    if (empty($_SESSION['user'])) redirect_to('login');
    select_property_page();
    exit;
}

if ($route === 'change_password') {
    require_once APP_ROOT . '/app/pages/auth.php';
    if (empty($_SESSION['user'])) redirect_to('login');
    change_password_page($pdo);
    exit;
}

if ($route === 'switch_property') {
    if (empty($_SESSION['user'])) redirect_to('login');
    $to  = (int)getv('to', 0);
    $ids = array_map('intval', array_column(allowed_properties(), 'id'));
    if ($to > 0 && in_array($to, $ids, true)) {
        $_SESSION['current_property_id'] = $to;
    }
    $back = getv('back', '?r=dashboard');
    header('Location: ' . $back);
    exit;
}

// ─── SKP: tanda tangan customer (publik, akses via sign_token, tanpa login) ───
if (in_array($route, ['skp_sign', 'skp_sign_save'], true)) {
    require_once APP_ROOT . '/app/pages/skp.php';
    if ($route === 'skp_sign_save') skp_sign_save($pdo);
    skp_sign_page($pdo);
    exit;
}

// ─── Validasi dokumen via QR (publik, read-only, akses via token) ─────────────
if ($route === 'doc_verify') {
    require_once APP_ROOT . '/app/pages/skp.php';
    skp_verify_page($pdo);
    exit;
}

// ─── Permintaan Kontrak: link ke Legal (publik read-only, via share_token) ────
// contract_legal_approve SENGAJA tidak di sini — ia mengubah state (status=approved)
// sehingga harus berjalan di area terautentikasi (lihat pageFiles/dispatch di bawah).
if ($route === 'contract_legal' || $route === 'contract_legal_print') {
    require_once APP_ROOT . '/app/pages/contract_request.php';
    if ($route === 'contract_legal_print') contract_legal_print($pdo);
    contract_legal_page($pdo);
    exit;
}

// ─── Validasi Surat Penawaran via QR (publik, read-only, via sign_token) ──────
if ($route === 'offer_verify') {
    require_once APP_ROOT . '/app/pages/offers.php';
    offer_verify_page($pdo);
    exit;
}

// ─── Penyaji berkas unggahan ber-gerbang (temuan H2): sesi login ATAU share_token ─
// Tidak require_login agar halaman Legal publik (share_token) bisa memuat lampiran,
// tapi akses tanpa sesi dibatasi ke berkas milik token tsb (lihat secure_file()).
if ($route === 'file') {
    require_once APP_ROOT . '/app/pages/contract_request.php';
    secure_file($pdo);
    exit;
}

// ─── Penawaran: tanda tangan customer (publik, via sign_token, tanpa login) ───
if (in_array($route, ['offer_sign', 'offer_sign_save'], true)) {
    require_once APP_ROOT . '/app/pages/offers.php';
    if ($route === 'offer_sign_save') offer_sign_save($pdo);
    offer_sign_page($pdo);
    exit;
}

// ─── Authenticated area ───────────────────────────────────────────────────────
require_login();
properti_ikut_formulir();

// ─── Lihat sebagai: masuk & keluar ───────────────────────────────────────────
// Diletakkan sebelum pemeriksaan izin rute: saat mode aktif, izin yang berlaku
// adalah milik orang yang dilihat, dan dia tentu tidak punya izin untuk rute
// ini — pintu keluarnya tidak boleh ikut terkunci.
if ($route === 'view_as') {
    verify_csrf();
    $alasan = ViewAs::mulai($pdo, (int) post('user_id', getv('user_id', '0')));
    if ($alasan !== '') {
        flash($alasan);
        redirect_to('users');
    }
    // Dicatat atas nama yang MEMINJAM, bukan yang dipinjam sudut pandangnya —
    // audit() membaca sesi, dan sesinya sudah berganti pada titik ini. Tanpa
    // penukaran sementara ini, log berbunyi "Yusri mulai melihat sebagai
    // Yusri", yang justru menyembunyikan satu-satunya hal yang perlu dicatat.
    $_dilihat = $_SESSION['user'];
    $_SESSION['user'] = ViewAs::asli();
    audit($pdo, 'view_as_start', 'users', (string) ($_dilihat['id'] ?? ''),
        ['dilihat' => $_dilihat['name'] ?? '', 'role' => $_dilihat['role'] ?? ''], [], 'auth');
    $_SESSION['user'] = $_dilihat;
    unset($_dilihat);
    flash('Mode lihat-sebagai aktif: ' . ViewAs::nama() . '. Tidak ada tindakan yang bisa dilakukan.');
    redirect_to('dashboard');
}
if ($route === 'view_as_exit') {
    if (ViewAs::aktif()) {
        $_dilihat = $_SESSION['user'];
        ViewAs::selesai();                    // kembalikan dulu, baru catat —
        audit($pdo, 'view_as_end', 'users', (string) ($_dilihat['id'] ?? ''),
            ['dilihat' => $_dilihat['name'] ?? ''], [], 'auth');
        flash('Mode lihat-sebagai selesai.');
        unset($_dilihat);
    }
    redirect_to('users');
}

if (!empty($_SESSION['_must_change_pw'])) {
    redirect_to('change_password');
}

// Dipakai sesi.js: sesinya masih hidup atau tidak, milik siapa, dan berapa detik lagi.
if ($route === 'sesi_cek') {
    if (!$intip) unset($_SESSION['_show_welcome']);   // baru masuk lagi dari tengah formulir
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'akun' => (int) (ViewAs::asli() ?? $_SESSION['user'])['id'],
        'csrf' => explode('.', csrf_token())[0],
        'sisa' => max(0, SESSION_TIMEOUT - (time() - (int) ($_SESSION['last_activity'] ?? time()))),
    ]);
    exit;
}

// Permission matrix — cached 5 min in session
if (!isset($_SESSION['_perm_matrix']) || (time() - ($_SESSION['_perm_cache_at'] ?? 0)) > 300) {
    try {
        $_permRows   = $pdo->query('SELECT role, permission FROM role_permissions')->fetchAll();
        $_permMatrix = [];
        foreach ($_permRows as $_r) {
            $_permMatrix[$_r['role']][] = $_r['permission'];
        }
        $_SESSION['_perm_matrix']   = $_permMatrix;
        // Izin tambahan milik orang ini sendiri, di luar izin perannya.
        // Dibungkus sendiri: kalau tabelnya belum ada (migrasi belum jalan),
        // izin peran tetap terpasang dan halaman tidak ikut jatuh.
        $_SESSION['_perm_user'] = [];
        try {
            $_permUser = $pdo->prepare('SELECT permission FROM user_permissions WHERE user_id = ?');
            $_permUser->execute([(int) ($_SESSION['user']['id'] ?? 0)]);
            $_SESSION['_perm_user'] = $_permUser->fetchAll(PDO::FETCH_COLUMN) ?: [];
            unset($_permUser);
        } catch (Throwable $e) {}
        $_SESSION['_perm_cache_at'] = time();
        unset($_permRows, $_permMatrix, $_r);
    } catch (Throwable $e) {}
}
if (!empty($_SESSION['_perm_matrix'])) {
    permission_matrix($_SESSION['_perm_matrix']);
}
user_permissions_extra($_SESSION['_perm_user'] ?? []);

$permission = permission_for_route($route);
if (!can($permission)) {
    audit($pdo, 'access_denied', module_from_request($route), getv('id'), ['route' => $route, 'permission' => $permission], [], module_from_request($route));
    require_permission($permission);
}

// ─── Mobile view: toggle eksplisit + auto-route HP ke beranda mobile ──────────
if (isset($_GET['view'])) {
    $v = $_GET['view'] === 'mobile' ? 'mobile' : 'desktop';
    setcookie('clara_view', $v, ['expires' => time() + 86400 * 365, 'path' => '/', 'samesite' => 'Lax']);
    $_COOKIE['clara_view'] = $v;
    redirect_to($v === 'mobile' ? 'm_home' : 'dashboard');
}
if (mobile_view_active()) {
    if ($route === 'dashboard')      redirect_to('m_home');
    if ($route === 'exec_dashboard') redirect_to('m_exec', isset($_GET['period']) ? ['period' => (string) $_GET['period']] : []);
    if (mobile2_aktif()) {
        // Tampilan mobile baru: daftar-daftar utama punya layar sendiri.
        $teruskan = array_intersect_key($_GET, array_flip(['giliran', 'status', 'module', 'tab']));
        if ($route === 'offers' || $route === 'm_offers') redirect_to('m2_offers', $teruskan);
        if ($route === 'skp' || $route === 'm_skp')       redirect_to('m2_skp', $teruskan);
        if ($route === 'prospects')                       redirect_to('m2_pipeline');
        if ($route === 'clients')                         redirect_to('m2_klien', isset($_GET['q']) ? ['q' => (string) $_GET['q']] : []);
        if ($route === 'calendar')                        redirect_to('m2_kalender');
        if ($route === 'allocation_detail' && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['full'])) redirect_to('m2_alokasi', ['id' => (int) ($_GET['id'] ?? 0)]);
    } else {
        if ($route === 'offers')         redirect_to('m_offers');
        if ($route === 'skp')            redirect_to('m_skp');
    }
}


$pageFiles = [
    'dashboard'                   => 'dashboard.php',
    'exec_dashboard'              => 'exec_dashboard.php',
    'exec_narasi_ai'              => 'exec_dashboard.php',
    'master'                      => 'master.php',
    'master_form'                 => 'master.php',
    'master_save'                 => 'master.php',
    'generate_periods'            => 'master.php',
    'transactions'                => 'transactions.php',
    'transaction_form'            => 'transactions.php',
    'transaction_save'            => 'transactions.php',
    'transaction_edit'            => 'transactions.php',
    'transaction_renew_group'     => 'transactions.php',
    'transaction_update'          => 'transactions.php',
    'transaction_delete'          => 'transactions.php',
    'transaction_delete_info'     => 'transactions.php',
    'transaction_cancel'          => 'transactions.php',
    'deleted_transactions'        => 'transactions.php',
    'deletion_request'            => 'deletion_request.php',
    'deletion_request_save'       => 'deletion_request.php',
    'deletion_request_decide'     => 'deletion_request.php',
    'deletion_request_execute'    => 'deletion_request.php',
    'deletion_request_restore'    => 'deletion_request.php',
    'deletion_approver_save'      => 'deletion_request.php',
    'allocation_detail'           => 'transactions.php',
    'allocation_amount_override'  => 'transactions.php',
    'price_step_save'             => 'transactions.php',
    'pic_split_save'              => 'transactions.php',
    'transaction_history'         => 'transactions.php',
    'transaction_overlap_check'   => 'transactions.php',
    'konfirmasi_cek'              => 'konfirmasi.php',
    'transaction_overlaps'        => 'transactions.php',
    'calendar'                    => 'calendar.php',
    'payments'                    => 'payments.php',
    'payments_csv'                => 'payments.php',
    'payments_xlsx'               => 'payments.php',
    'payment_form'                => 'payments.php',
    'payment_invoice_save'        => 'payments.php',
    'payment_add'                 => 'payments.php',
    'payment_edit'                => 'payments.php',
    'payment_delete'              => 'payments.php',
    'import_media'                => 'import.php',
    'import_template'             => 'import.php',
    'export_summary'              => 'print_export.php',
    'print_dashboard'             => 'print_export.php',
    'print_exec'                  => 'print_export.php',
    'print_exec_summary'          => 'print_export.php',
    'print_trend'                 => 'print_export.php',
    'export_transactions_xlsx'    => 'print_export.php',
    'export_pic_report_xlsx'      => 'print_export.php',
    'export_client_analysis_xlsx' => 'print_export.php',
    'pic_report'                  => 'laporan.php',
    'pic_report_print'            => 'laporan.php',
    'pic_pengalihan'              => 'pic_pengalihan.php',
    'pic_pengalihan_save'         => 'pic_pengalihan.php',
    'pic_reward'                  => 'laporan_reward.php',
    'pic_reward_save'             => 'laporan_reward.php',
    'commission_sim'              => 'commission_sim.php',
    'pic_performance'             => 'pic_performance.php',
    'pic_pipeline'                => 'pic_performance.php',
    'my_signature'                => 'signature.php',
    'my_signature_save'           => 'signature.php',
    'my_paraf'                    => 'paraf.php',
    'my_paraf_save'               => 'paraf.php',
    'my_paraf_reset'              => 'paraf.php',
    'master_sort_save'            => 'master.php',
    'clients'                     => 'clients.php',
    'client_form'                 => 'clients.php',
    'client_save'                 => 'clients.php',
    'client_analysis'             => 'clients.php',
    'client_profile'              => 'clients.php',
    'skp'                         => 'skp.php',
    'skp_pick'                    => 'skp.php',
    'skp_form'                    => 'skp.php',
    'skp_save'                    => 'skp.php',
    'skp_sign_token_baru'         => 'skp.php',
    'skp_approve'                 => 'skp.php',
    'skp_reject'                  => 'skp.php',
    'skp_cancel_deal'             => 'skp.php',
    'skp_revision_request'        => 'skp.php',
    'skp_discard'                 => 'skp.php',
    'skp_revision_decide'         => 'skp.php',
    'skp_print'                   => 'skp.php',
    'skp_sign_upload'             => 'skp.php',
    'calendar_detail'             => 'calendar.php',
    'calendar_forecast_save'      => 'calendar.php',
    'prospects'                   => 'prospects.php',
    'prospect_form'               => 'prospects.php',
    'prospect_save'               => 'prospects.php',
    'prospect_delete'             => 'prospects.php',
    'contract_requests'           => 'contract_request.php',
    'contract_request_form'       => 'contract_request.php',
    'contract_request_save'       => 'contract_request.php',
    'contract_request_print'      => 'contract_request.php',
    'contract_legal_approve'      => 'contract_request.php',
    'offers'                      => 'offers.php',
    'offer_preview'               => 'offer_preview.php',
    'offer_view'                  => 'offers.php',
    'offer_form'                  => 'offers.php',
    'offer_save'                  => 'offers.php',
    'offer_templates'             => 'offers.php',
    'offer_template_form'         => 'offers.php',
    'offer_template_save'         => 'offers.php',
    'offer_template_rule'         => 'offers.php',
    'offer_template_preview'      => 'offers.php',
    'offer_template_duplicate'    => 'offers.php',
    'offer_status'                => 'offers.php',
    'offer_close'                 => 'offers.php',
    'offer_sign_upload'           => 'offers.php',
    'offer_discard'               => 'offers.php',
    'offer_print'                 => 'offers.php',
    'users'                       => 'users.php',
    'approval_flow'               => 'approval_flow.php',
    'approval_flow_save'          => 'approval_flow.php',
    'user_form'                   => 'users.php',
    'user_save'                   => 'users.php',
    'user_created'                => 'users.php',
    'roles'                       => 'users.php',
    'roles_save'                  => 'users.php',
    'audit'                       => 'users.php',
    'master_referrer'             => 'master_referrer.php',
    'lookup_manage'               => 'lookup.php',
    'lookup_save'                 => 'lookup.php',
    'lookup_delete'               => 'lookup.php',
    'trend'                       => 'analytics.php',
    'performance'                 => 'performance.php',
    'print_performance'           => 'performance.php',
    'unit_analysis'               => 'unit_analysis.php',
    'unit_analysis_detail'        => 'unit_analysis.php',
    'unit_analysis_csv'           => 'unit_analysis.php',
    'unit_analysis_ai'            => 'unit_analysis.php',
    'comparison'                  => 'analytics.php',
    'daily_occupancy'             => 'daily_occupancy.php',
    'recurring_candidates'        => 'recurring_candidates.php',
    'recurring_merge_execute'     => 'recurring_candidates.php',
    'renewals'                    => 'renewals.php',
    'monitoring'                  => 'monitoring.php',
    'monitoring_tindak'           => 'monitoring.php',
    'm_home'                      => 'mobile.php',
    'm_transactions'              => 'mobile.php',
    'm_exec'                      => 'mobile.php',
    'm_offers'                    => 'mobile.php',
    'm_skp'                       => 'mobile.php',
    'm2_unit'                     => 'mobile2.php',
    'm2_kalender'                 => 'mobile2.php',
    'm2_unit_detail'              => 'mobile2.php',
    'm2_alokasi'                  => 'mobile2b.php',
    'm2_profil'                   => 'mobile2.php',
    'm2_offers'                   => 'mobile2.php',
    'm2_skp'                      => 'mobile2.php',
    'm2_pipeline'                 => 'mobile2.php',
    'm2_klien'                    => 'mobile2.php',
];
// Gerbang pertama mode lihat-sebagai: apa pun yang bukan permintaan baca
// ditolak dengan penjelasan, bukan dengan error. Gerbang keduanya ada di
// koneksi database (PdoBacaSaja), untuk rute yang luput dari daftar ini.
if (ViewAs::aktif()) {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        ViewAs::tolak('kiriman formulir ke ' . $route);
    }
    if (ViewAs::rutePengubah($route)) {
        ViewAs::tolak($route);
    }
    ob_start();                       // supaya halaman separuh jadi tidak ikut tercetak
}

require_once APP_ROOT . '/app/pages/' . ($pageFiles[$route] ?? 'dashboard.php');
try {
match ($route) {
    'dashboard'                   => dashboard($pdo),
    'exec_dashboard'              => exec_dashboard($pdo),
    'exec_narasi_ai'              => exec_narasi_ai($pdo),
    'master'                      => master_page($pdo, $masterConfig),
    'master_form'                 => master_form($pdo, $masterConfig),
    'master_save'                 => master_save($pdo, $masterConfig),
    'generate_periods'            => generate_periods($pdo),
    'clients'                     => clients_page($pdo),
    'client_form'                 => client_form($pdo),
    'client_save'                 => client_save($pdo),
    'client_analysis'             => client_analysis_page($pdo),
    'client_profile'              => client_profile_page($pdo),
    'skp'                         => skp_list_page($pdo),
    'skp_pick'                    => skp_pick($pdo),
    'skp_form'                    => skp_form($pdo),
    'skp_save'                    => skp_save($pdo),
    'skp_sign_token_baru'         => skp_sign_token_baru($pdo),
    'skp_approve'                 => skp_approve($pdo),
    'skp_reject'                  => skp_reject($pdo),
    'skp_cancel_deal'             => skp_cancel_deal($pdo),
    'skp_revision_request'        => skp_revision_request($pdo),
    'skp_discard'                 => skp_discard($pdo),
    'skp_revision_decide'         => skp_revision_decide($pdo),
    'skp_print'                   => skp_print($pdo),
    'skp_sign_upload'             => skp_sign_upload($pdo),
    'calendar_detail'             => calendar_detail($pdo),
    'calendar_forecast_save'      => calendar_forecast_save($pdo),
    'prospects'                   => prospects_page($pdo),
    'prospect_form'               => prospect_form($pdo),
    'prospect_save'               => prospect_save($pdo),
    'prospect_delete'             => prospect_delete($pdo),
    'contract_requests'           => contract_request_list($pdo),
    'contract_request_form'       => contract_request_form($pdo),
    'contract_request_save'       => contract_request_save($pdo),
    'contract_request_print'      => contract_request_print($pdo),
    'contract_legal_approve'      => contract_legal_approve($pdo),
    'offers'                      => offers_list_page($pdo),
    'offer_preview'               => offer_preview($pdo),
    'offer_view'                  => offer_view($pdo),
    'offer_form'                  => offer_form($pdo),
    'offer_save'                  => offer_save($pdo),
    'offer_templates'             => offer_templates_page($pdo),
    'offer_template_form'         => offer_template_form($pdo),
    'offer_template_save'         => offer_template_save($pdo),
    'offer_template_rule'         => offer_template_rule($pdo),
    'offer_template_preview'      => offer_template_preview($pdo),
    'offer_template_duplicate'    => offer_template_duplicate($pdo),
    'offer_status'                => offer_status($pdo),
    'offer_close'                 => offer_close($pdo),
    'offer_sign_upload'           => offer_sign_upload($pdo),
    'offer_discard'               => offer_discard($pdo),
    'offer_print'                 => offer_print($pdo),
    'export_client_analysis_xlsx' => export_client_analysis_xlsx($pdo),
    'pic_report'                  => pic_report_page($pdo),
    'pic_report_print'            => pic_report_print($pdo),
    'export_pic_report_xlsx'      => export_pic_report_xlsx($pdo),
    'pic_pengalihan'              => pic_pengalihan_page($pdo),
    'pic_pengalihan_save'         => pic_pengalihan_save($pdo),
    'pic_reward'                  => pic_reward_page($pdo),
    'pic_reward_save'             => pic_reward_save($pdo),
    'commission_sim'              => commission_sim($pdo),
    'pic_performance'             => pic_performance_page($pdo),
    'pic_pipeline'                => pic_pipeline_page($pdo),
    'monitoring'                  => monitoring_page($pdo),
    'monitoring_tindak'           => monitoring_tindak($pdo),
    'my_signature'                => my_signature_page($pdo),
    'my_paraf'                    => my_paraf_page($pdo),
    'my_paraf_save'               => my_paraf_save($pdo),
    'my_paraf_reset'              => my_paraf_reset($pdo),
    'my_signature_save'           => my_signature_save($pdo),
    'master_sort_save'            => master_sort_save($pdo, $masterConfig),
    'master_referrer'             => master_referrer_page($pdo),
    'lookup_manage'               => lookup_manage_page($pdo),
    'lookup_save'                 => lookup_save($pdo),
    'lookup_delete'               => lookup_delete($pdo),
    'transactions'                => transactions_page($pdo),
    'export_transactions_xlsx'    => export_transactions_xlsx($pdo),
    'transaction_form'            => transaction_form($pdo),
    'transaction_save'            => transaction_save($pdo),
    'transaction_edit'            => transaction_edit($pdo),
    'transaction_renew_group'     => transaction_renew_group($pdo),
    'transaction_update'          => transaction_update($pdo),
    'transaction_delete'          => transaction_delete($pdo),
    'transaction_delete_info'     => transaction_delete_info($pdo),
    'transaction_cancel'          => transaction_cancel($pdo),
    'deleted_transactions'        => deleted_transactions_page($pdo),
    'deletion_request'            => deletion_request_page($pdo),
    'deletion_request_save'       => deletion_request_save($pdo),
    'deletion_request_decide'     => deletion_request_decide($pdo),
    'deletion_request_execute'    => deletion_request_execute($pdo),
    'deletion_request_restore'    => deletion_request_restore($pdo),
    'deletion_approver_save'      => deletion_approver_save($pdo),
    'allocation_detail'           => allocation_detail($pdo),
    'allocation_amount_override'  => allocation_amount_override($pdo),
    'price_step_save'             => price_step_save($pdo),
    'pic_split_save'              => pic_split_save($pdo),
    'transaction_history'         => transaction_history_page($pdo),
    'transaction_overlap_check'   => transaction_overlap_check($pdo),
    'konfirmasi_cek'              => konfirmasi_cek($pdo),
    'transaction_overlaps'        => transaction_overlaps_page($pdo),
    'calendar'                    => calendar_page($pdo),
    'payments'                    => payments_page($pdo),
    'payments_csv'                => payments_csv($pdo),
    'payments_xlsx'               => payments_xlsx($pdo),
    'payment_form'                => payment_form($pdo),
    'payment_invoice_save'        => payment_invoice_save($pdo),
    'payment_add'                 => payment_add($pdo),
    'payment_edit'                => payment_edit($pdo),
    'payment_delete'              => payment_delete($pdo),
    'import_media'                => import_media($pdo),
    'import_template'             => import_template($pdo),
    'export_summary'              => export_summary($pdo),
    'print_dashboard'             => print_dashboard($pdo),
    'print_exec'                  => print_exec($pdo),
    'print_exec_summary'          => print_exec_summary($pdo),
    'print_trend'                 => print_trend($pdo),
    'users'                       => users_page($pdo),
    'approval_flow'               => approval_flow_page($pdo),
    'approval_flow_save'          => approval_flow_save($pdo),
    'user_form'                   => user_form($pdo),
    'user_save'                   => user_save($pdo),
    'user_created'                => user_created_page($pdo),
    'roles'                       => roles_page($pdo),
    'roles_save'                  => roles_save($pdo),
    'audit'                       => audit_page($pdo),
    'trend'                       => trend_page($pdo),
    'performance'                 => performance_page($pdo),
    'print_performance'           => print_performance($pdo),
    'unit_analysis'               => unit_analysis_page($pdo),
    'unit_analysis_detail'        => unit_analysis_detail_page($pdo),
    'unit_analysis_csv'           => unit_analysis_csv($pdo),
    'unit_analysis_ai'            => unit_analysis_ai($pdo),
    'comparison'                  => comparison_page($pdo),
    'daily_occupancy'             => daily_occupancy_page($pdo),
    'recurring_candidates'        => recurring_candidates_page($pdo),
    'recurring_merge_execute'     => recurring_merge_execute($pdo),
    'renewals'                    => renewals_page($pdo),
    'm_home'                      => mobile_home_page($pdo),
    'm_transactions'              => mobile_transactions_page($pdo),
    'm_exec'                      => mobile_exec_page($pdo),
    'm_offers'                    => mobile_offers_page($pdo),
    'm_skp'                       => mobile_skp_page($pdo),
    'm2_unit'                     => m2_unit_page($pdo),
    'm2_kalender'                 => m2_kalender_page($pdo),
    'm2_unit_detail'              => m2_unit_detail_page($pdo),
    'm2_alokasi'                  => m2_alokasi_page($pdo),
    'm2_profil'                   => m2_profil_page($pdo),
    'm2_offers'                   => m2_offers_page($pdo),
    'm2_skp'                      => m2_skp_page($pdo),
    'm2_pipeline'                 => m2_pipeline_page($pdo),
    'm2_klien'                    => m2_klien_page($pdo),
    default                       => dashboard($pdo),
};
} catch (ViewAsTulisDitolak $e) {
    // Gerbang kedua mode lihat-sebagai berbunyi: ada jalur yang mencoba menulis
    // walau rutenya tidak terdaftar sebagai pengubah. Halaman separuh jadi
    // dibuang, lalu penjelasannya yang ditampilkan — bukan error 500.
    while (ob_get_level() > 0) ob_end_clean();
    ViewAs::tolak('perintah tulis ke database pada ' . $route);
}
if (ViewAs::aktif() && ob_get_level() > 0) {
    ob_end_flush();
}
