<?php
declare(strict_types=1);

function master_page(PDO $pdo, array $masterConfig): void
{
    $type = getv('type', 'media');
    $cfg = $masterConfig[$type] ?? $masterConfig['media'];
    $orderBy = isset($cfg['order']) ? $cfg['order'] : 'id DESC';
    $pid = current_property_id();
    $picStatus = ($type === 'pic') ? getv('pic_status', 'active') : '';
    // Pencarian: data master sudah menumpuk, mencari manual jadi sulit. Kolom
    // yang boleh dicari ditetapkan per jenis di $masterConfig['search'] — bukan
    // dari input user — supaya tidak ada nama kolom liar yang masuk query.
    $q = trim((string) getv('q', ''));
    $cariKol = $cfg['search'] ?? [];
    // Dua bentuk: tanpa alias (tabel master biasa) dan ber-alias p. (query PIC
    // yang mengandung JOIN), masing-masing dibangun utuh — jangan menambal
    // alias dengan str_replace, backtick penutupnya ikut tergantikan.
    $cariSql = ''; $cariSqlPic = ''; $cariPar = [];
    if ($q !== '' && $cariKol) {
        $polos = []; $beralias = [];
        foreach ($cariKol as $kol) {
            $polos[]    = "`$kol` LIKE ?";
            $beralias[] = "p.`$kol` LIKE ?";
            $cariPar[]  = '%' . addcslashes($q, '%_\\') . '%';
        }
        $cariSql    = ' AND (' . implode(' OR ', $polos) . ')';
        $cariSqlPic = ' AND (' . implode(' OR ', $beralias) . ')';
    }
    if ($type === 'pic') {
        // Nilai pic_status di luar daftar (mis. diketik sendiri di alamat halaman)
        // dianggap "semua". Dulu nilai asing menjatuhkan halaman ini ke kueri
        // SELECT * yang TIDAK punya kolom user_name, sehingga kolom "User Akun"
        // salah isi DAN PHP menerbitkan satu peringatan per baris — tercetak di
        // badan halaman begitu APP_DEBUG menyala.
        if (!in_array($picStatus, ['active', 'inactive', 'archived'], true)) $picStatus = '';
        $statusWhere = $picStatus !== '' ? ' AND p.status = ' . $pdo->quote($picStatus) : '';
        $stmt = $pdo->prepare(
            "SELECT p.*, u.name AS user_name FROM master_pic p
             LEFT JOIN users u ON u.id = p.user_id
             WHERE p.property_id = ? $statusWhere $cariSqlPic ORDER BY p.$orderBy LIMIT 300"
        );
        $stmt->execute(array_merge([$pid], $cariPar));
        $rows = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare('SELECT * FROM ' . $cfg['table'] . ' WHERE property_id = ?' . $cariSql . ' ORDER BY ' . $orderBy . ' LIMIT 300');
        $stmt->execute(array_merge([$pid], $cariPar));
        $rows = $stmt->fetchAll();
    }
    layout($cfg['title'], function () use ($type, $cfg, $rows, $picStatus, $pdo, $pid, $q) {
        ?>
        <?php /* Nama lengkap PIC dipakai surat resmi yang keluar ke penyewa. Yang
                 belum diisi tetap tercetak nama pendeknya — dan tidak ada satu pun
                 tanda bahwa itu sedang terjadi. Disebut di sini, di tempat
                 mengisinya, lengkap dengan siapa saja yang masih kosong. */ ?>
        <?php if ($type === 'pic'):
            $belumLengkap = [];
            foreach ($rows as $pr) {
                if (($pr['status'] ?? '') !== 'active') continue;
                if (trim((string) ($pr['full_name'] ?? '')) === '') $belumLengkap[] = (string) $pr['name'];
            }
            if ($belumLengkap): ?>
        <div style="margin-bottom:12px;padding:10px 14px;border-radius:8px;border:1px solid #fcd34d;background:#fffbeb;color:#92400e;font-size:12.5px;line-height:1.55">
            <strong><?= count($belumLengkap) ?> PIC belum punya Nama Lengkap</strong> &mdash; surat resmi untuk penyewa
            (Penawaran, SKP, SKS, Form Utilities) masih mencetak nama pendeknya di bawah garis tanda tangan.<br>
            <?= h(implode(', ', $belumLengkap)) ?> &mdash; klik <strong>Edit</strong> pada barisnya lalu isi kotak
            <strong>Nama Lengkap</strong>.
        </div>
        <?php endif; endif; ?>
        <div class="toolbar">
            <?php if (can_edit_master($type)): ?><a class="btn" href="?r=master_form&type=<?= h($type) ?>">Tambah Data</a><?php endif; ?>
            <?php if ($type === 'target' && can('manage_master')): ?>
                <form method="post" action="?r=generate_periods" style="display:inline-flex;align-items:center;gap:6px">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <select name="gen_year" style="width:auto">
                        <?php foreach (range((int)date('Y') - 1, (int)date('Y') + 2) as $gy): ?>
                            <option value="<?= $gy ?>" <?= $gy == (int)date('Y') ? 'selected' : '' ?>><?= $gy ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn light">Generate 12 Periode</button>
                </form>
            <?php endif; ?>
            <?php if ($type === 'media' && can('import_master')): ?>
                <a class="btn light" href="?r=import_media">Import CSV Media</a>
                <a class="btn" style="background:#28a745" href="?r=import_template">Import Master Template (Excel)</a>
            <?php endif; ?>
            <?php /* Pencarian: data master sudah banyak, mencari dengan mata jadi
                     lambat. Kolom yang dicari ditentukan per jenis master. */ ?>
            <?php if (!empty($cfg['search'])): ?>
            <form method="get" style="display:flex;gap:6px;align-items:center;margin-left:auto">
                <input type="hidden" name="r" value="master">
                <input type="hidden" name="type" value="<?= h($type) ?>">
                <?php if ($type === 'pic'): ?><input type="hidden" name="pic_status" value="<?= h($picStatus) ?>"><?php endif; ?>
                <input type="search" name="q" value="<?= h($q) ?>" placeholder="Cari <?= h(strtolower(implode(', ', array_map(fn($k) => $cfg['fields'][$k] ?? $k, array_slice($cfg['search'], 0, 3))))) ?>…"
                       style="width:260px;max-width:48vw;font-size:13px">
                <button type="submit" class="btn light" style="font-size:12px">Cari</button>
                <?php if ($q !== ''): ?><a class="btn light" style="font-size:12px" href="?r=master&type=<?= h($type) ?>">Reset</a><?php endif; ?>
            </form>
            <?php endif; ?>
        </div>
        <?php if ($q !== ''): ?>
        <div style="margin-bottom:10px;font-size:12.5px;color:var(--muted)">
            <?= count($rows) ?> hasil untuk &ldquo;<strong><?= h($q) ?></strong>&rdquo;<?= count($rows) >= 300 ? ' (ditampilkan 300 teratas — persempit kata kuncinya)' : '' ?>.
            <?php if (!empty($cfg['sortable'])): ?> Urutan seret-geser dimatikan selama pencarian aktif.<?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($type === 'pic'): ?>
        <div style="display:flex;gap:6px;margin-bottom:12px">
            <?php foreach (['active' => 'Aktif', 'inactive' => 'Tidak Aktif', 'archived' => 'Arsip', '' => 'Semua'] as $sv => $sl): ?>
                <a class="btn <?= $picStatus === $sv ? '' : 'light' ?>" href="?r=master&type=pic&pic_status=<?= h($sv) ?>"><?= $sl ?></a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="table-wrap">
            <table id="master-table">
                <thead><tr>
                    <?php $bolehUrut = !empty($cfg['sortable']) && can_edit_master($type) && $q === ''; ?>
                    <?php if ($bolehUrut): ?><th style="width:32px"></th><?php endif; ?>
                    <?php foreach ($cfg['columns'] as $col): ?><th><?= h($cfg['column_labels'][$col] ?? $cfg['fields'][$col] ?? $col) ?></th><?php endforeach; ?>
                    <th>Aksi</th>
                </tr></thead>
                <tbody id="master-tbody">
                <?php foreach ($rows as $row): ?>
                    <tr data-id="<?= (int)$row['id'] ?>">
                        <?php if ($bolehUrut): ?>
                        <td class="drag-handle" title="Drag untuk atur urutan" style="cursor:grab;text-align:center;color:#cbd5e1;font-size:16px;user-select:none">⠿</td>
                        <?php endif; ?>
                        <?php foreach ($cfg['columns'] as $col): ?>
                            <?php $isMoney = is_numeric($row[$col] ?? null) && (str_contains($col, 'amount') || str_contains($col, 'rate') || str_contains($col, 'projection')); ?>
                            <?php $isShare = $col === 'target_share'; ?>
                            <?php $isUserId = $col === 'user_id'; ?>
                            <?php /* Kolom ukuran bertipe decimal(12,2): tanpa ini daftar master
                                     mencetak "4.00 m²" — ketelitian yang tak pernah diukur. */ ?>
                            <?php $isAngka = in_array($col, ['area_sqm', 'quantity', 'slots', 'seating_area'], true); ?>
                            <td><?php
                                if ($col === 'color') {
                                    // Warna lebih cepat dibaca sebagai kotak daripada sebagai kode heksa.
                                    $w = trim((string) ($row[$col] ?? ''));
                                    echo $w !== ''
                                        ? '<span style="display:inline-block;width:34px;height:16px;border-radius:4px;border:1px solid #E2E8F0;background:' . h($w) . '" title="' . h($w) . '"></span>'
                                        : '<span style="color:var(--muted)">—</span>';
                                } elseif ($isUserId) {
                                    echo !empty($row['user_name']) ? '<span class="badge" style="background:#e0f2fe;color:#0369a1">' . h($row['user_name']) . '</span>' : '<span style="color:var(--muted)">—</span>';
                                } elseif ($isShare) {
                                    echo pct((float)($row[$col] ?? 0));
                                } elseif ($isMoney) {
                                    echo money($row[$col]);
                                } elseif ($isAngka) {
                                    echo h(angka($row[$col] ?? ''));
                                } else {
                                    echo h((string)($row[$col] ?? ''));
                                }
                            ?></td>
                        <?php endforeach; ?>
                        <td><?php if (can_edit_master($type)): ?><a class="btn light" href="?r=master_form&type=<?= h($type) ?>&id=<?= h((string) $row['id']) ?>">Edit</a><?php else: ?><span class="muted">Read only</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php /* Skrip urut-seret hanya dimuat bila tidak sedang menyaring. */ ?>
        <?php if ($bolehUrut): ?>
        <script src="assets/sortable.min.js"></script>
        <script>
        (function() {
            var tbody = document.getElementById('master-tbody');
            if (!tbody) return;
            var saveEl = null;
            Sortable.create(tbody, {
                handle: '.drag-handle',
                animation: 150,
                ghostClass: 'sortable-ghost',
                onStart: function() {
                    if (!saveEl) {
                        saveEl = document.createElement('div');
                        saveEl.style.cssText = 'position:fixed;bottom:20px;right:20px;background:#0d9488;color:#fff;padding:8px 16px;border-radius:8px;font-size:13px;font-weight:700;z-index:999;opacity:0;transition:opacity .2s';
                        saveEl.textContent = 'Menyimpan urutan…';
                        document.body.appendChild(saveEl);
                    }
                },
                onEnd: function() {
                    var ids = Array.from(tbody.querySelectorAll('tr[data-id]')).map(function(r) {
                        return parseInt(r.dataset.id, 10);
                    });
                    saveEl.textContent = 'Menyimpan urutan…';
                    saveEl.style.opacity = '1';
                    fetch('?r=master_sort_save&type=<?= h($type) ?>', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({ids: ids})
                    })
                    .then(function(r) { return r.json(); })
                    .then(function(d) {
                        saveEl.textContent = d.ok ? '✓ Urutan tersimpan' : '✗ Gagal simpan';
                        setTimeout(function() { saveEl.style.opacity = '0'; }, 1500);
                    })
                    .catch(function() {
                        saveEl.textContent = '✗ Gagal simpan';
                        setTimeout(function() { saveEl.style.opacity = '0'; }, 1500);
                    });
                }
            });
        })();
        </script>
        <style>
        .sortable-ghost { opacity:.4; background:#e0f2fe !important; }
        #master-tbody tr { transition: background .15s; }
        .drag-handle:hover { color:#0d9488 !important; }
        </style>
        <?php endif; ?>

        <?php if ($type === 'target'): ?>
        <?php
            $histori = $pdo->prepare(
                "SELECT h.changed_at, h.period_key, h.segment, h.slot_code,
                        h.old_value, h.new_value, u.name AS user_name
                 FROM potential_history h
                 LEFT JOIN users u ON u.id = h.changed_by
                 WHERE h.property_id = ?
                 ORDER BY h.changed_at DESC
                 LIMIT 100"
            );
            $histori->execute([$pid]);
            $histRows = $histori->fetchAll();
            $segLabel = ['exhibition' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'];
        ?>
        <div style="margin-top:24px">
            <h3 style="font-size:14px;font-weight:700;color:var(--text);margin-bottom:12px">Histori Perubahan Potensi</h3>
            <?php if (empty($histRows)): ?>
                <p style="color:var(--muted);font-size:13px">Belum ada perubahan potensi tercatat. Histori akan muncul setelah ada perubahan di Master Exhibition, Media, atau Gudang.</p>
            <?php else: ?>
            <div class="table-wrap">
                <table style="font-size:12px">
                    <thead>
                        <tr>
                            <th>Waktu</th>
                            <th>Periode</th>
                            <th>Segmen</th>
                            <th>Slot</th>
                            <th style="text-align:right">Nilai Lama</th>
                            <th style="text-align:right">Nilai Baru</th>
                            <th style="text-align:right">Selisih</th>
                            <th>Diubah Oleh</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($histRows as $h): ?>
                        <?php $diff = (float)$h['new_value'] - (float)$h['old_value']; ?>
                        <tr>
                            <td style="white-space:nowrap;color:var(--muted)"><?= h(date('d/m/Y H:i', strtotime($h['changed_at']))) ?></td>
                            <td><?= h($h['period_key']) ?></td>
                            <td><?= h($segLabel[$h['segment']] ?? $h['segment']) ?></td>
                            <td><code><?= h($h['slot_code']) ?></code></td>
                            <td style="text-align:right"><?= money($h['old_value']) ?></td>
                            <td style="text-align:right"><?= money($h['new_value']) ?></td>
                            <td style="text-align:right;font-weight:700;color:<?= $diff >= 0 ? '#16a34a' : '#dc2626' ?>">
                                <?= ($diff >= 0 ? '+' : '') . money($diff) ?>
                            </td>
                            <td><?= h($h['user_name'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php
    });
}

function master_form(PDO $pdo, array $masterConfig): void
{
    $type = getv('type', 'media');
    $cfg = $masterConfig[$type] ?? $masterConfig['media'];
    $pid = current_property_id();
    $id = getv('id');
    $row = [];
    if ($id) {
        $stmt = $pdo->prepare('SELECT * FROM ' . $cfg['table'] . ' WHERE id = ? AND property_id = ?');
        $stmt->execute([$id, $pid]);
        $row = $stmt->fetch() ?: [];
    }
    // Baris baru: tampilkan bawaan kolom (Qty 1, Slot 1, Status aktif, dst)
    // supaya kotaknya tidak kosong dan maksudnya jelas sejak awal.
    if (!$id && !empty($cfg['table'])) {
        foreach (master_kolom($pdo, $cfg['table']) as $nama => $k) {
            $bawaan = $k['Default'] ?? null;
            if ($bawaan !== null && $bawaan !== '' && isset($cfg['fields'][$nama])) {
                $row[$nama] = $bawaan;
            }
        }
    }

    $periodYears = [];
    if ($type === 'target') {
        $stmt = $pdo->prepare("SELECT DISTINCT substr(period_key,1,4) y FROM periods WHERE property_id = ? ORDER BY y");
        $stmt->execute([$pid]);
        $existingYears = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $curYear = (int) date('Y');
        $allYears = array_unique(array_merge($existingYears, [
            (string)($curYear - 1), (string)$curYear, (string)($curYear + 1), (string)($curYear + 2),
        ]));
        sort($allYears);
        $periodYears = $allYears;
    }
    $periodMonthNames = ['01'=>'Januari','02'=>'Februari','03'=>'Maret','04'=>'April','05'=>'Mei','06'=>'Juni','07'=>'Juli','08'=>'Agustus','09'=>'September','10'=>'Oktober','11'=>'November','12'=>'Desember'];
    $users = $type === 'pic'
        ? $pdo->query("SELECT id, name FROM users WHERE status='active' ORDER BY name")->fetchAll()
        : [];

    // Kode yang sudah ada — untuk auto-generate di form tambah baru
    $existingCodes = [];
    if (!$id && in_array($type, ['cl', 'gudang', 'media'], true)) {
        $s = $pdo->prepare("SELECT code FROM {$cfg['table']} WHERE property_id = ?");
        $s->execute([$pid]);
        $existingCodes = $s->fetchAll(PDO::FETCH_COLUMN);
    }

    // Daftar baku Tipe Unit (dropdown) — per properti, dari master_cl_unit_types.
    $unitTypes = $type === 'cl' ? cl_unit_types($pdo, $pid) : [];
    // Daftar baku lantai — Lantai Exhibition dan Lokasi Gudang, per properti.
    $floors = in_array($type, ['cl', 'gudang'], true) ? floor_options($pdo, $pid) : [];

    layout(($id ? 'Edit ' : 'Tambah ') . $cfg['title'], function () use ($type, $cfg, $row, $id, $periodYears, $periodMonthNames, $users, $existingCodes, $unitTypes, $floors) {
        ?>
        <?php if (!$id && !empty($existingCodes)): ?>
        <script>
        var _existingCodes = <?= json_encode($existingCodes) ?>;
        var _masterType    = <?= json_encode($type) ?>;

        function _nextCode() {
            var type = _masterType;
            if (type === 'cl') {
                var floor = (document.getElementById('floor') || {}).value || '';
                if (!floor) return '';
                var prefix = floor.toUpperCase() + '-';
                var max = 0;
                _existingCodes.forEach(function(c) {
                    if (c.toUpperCase().startsWith(prefix)) {
                        var n = parseInt(c.slice(prefix.length), 10);
                        if (!isNaN(n) && n > max) max = n;
                    }
                });
                return prefix + String(max + 1).padStart(3, '0');
            } else {
                var prefix = type === 'gudang' ? 'Guda-' : 'Medi-';
                var max = 0;
                _existingCodes.forEach(function(c) {
                    if (c.startsWith(prefix)) {
                        var n = parseInt(c.slice(prefix.length), 10);
                        if (!isNaN(n) && n > max) max = n;
                    }
                });
                return prefix + String(max + 1).padStart(3, '0');
            }
        }

        function generateCode() {
            var code = _nextCode();
            if (code) document.getElementById('field-code').value = code;
        }

        // CL: regenerate saat lantai berubah (sebelum user isi kode)
        document.addEventListener('DOMContentLoaded', function() {
            var floorEl = document.getElementById('floor');
            if (floorEl) {
                floorEl.addEventListener('change', function() {
                    var codeEl = document.getElementById('field-code');
                    if (codeEl && codeEl.value === '') generateCode();
                });
            }
        });
        </script>
        <?php endif; ?>

        <form class="panel" method="post" action="?r=master_save&type=<?= h($type) ?>" id="master-form">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="id" value="<?= h((string) $id) ?>">
            <div class="form-grid">
                <?php foreach ($cfg['fields'] as $name => $label): ?>
                    <div>
                        <label><?= h($label) ?></label>
                        <?php if ($name === 'period_key' && $type === 'target'): ?>
                            <?php
                                $pkVal  = $row['period_key'] ?? date('Y-m');
                                $pkYear = substr($pkVal, 0, 4);
                                $pkMonth = substr($pkVal, 5, 2);
                            ?>
                            <input type="hidden" name="period_key" id="period_key_hidden" value="<?= h($pkVal) ?>">
                            <div style="display:flex;gap:8px">
                                <select id="pk-year" onchange="syncPeriodKey()" style="flex:1">
                                    <?php foreach ($periodYears as $y): ?>
                                        <option value="<?= h($y) ?>" <?= $pkYear === $y ? 'selected' : '' ?>><?= h($y) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select id="pk-month" onchange="syncPeriodKey()" style="flex:1">
                                    <?php foreach ($periodMonthNames as $m => $mLabel): ?>
                                        <?php $mStr = sprintf('%02d', $m); ?>
                                        <option value="<?= h($mStr) ?>" <?= $pkMonth === $mStr ? 'selected' : '' ?>><?= h($mLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <script>
                            function syncPeriodKey() {
                                var y = document.getElementById('pk-year').value;
                                var m = document.getElementById('pk-month').value;
                                document.getElementById('period_key_hidden').value = y + '-' + m;
                            }
                            </script>
                        <?php elseif ($name === 'pricing_type'): ?>
                            <select name="<?= h($name) ?>">
                                <?php foreach (['daily_point', 'daily_slot', 'daily_area', 'monthly', 'monthly_area', 'fixed'] as $opt): ?>
                                    <option value="<?= h($opt) ?>" <?= ($row[$name] ?? '') === $opt ? 'selected' : '' ?>><?= h($opt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($name === 'user_id'): ?>
                            <select name="user_id">
                                <option value="">— Tidak ada —</option>
                                <?php foreach ($users as $u): ?>
                                    <option value="<?= h((string)$u['id']) ?>" <?= (string)($row['user_id'] ?? '') === (string)$u['id'] ? 'selected' : '' ?>>
                                        <?= h($u['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="help">Hubungkan ke akun login untuk auto-select saat input transaksi.</div>
                        <?php elseif ($name === 'commission_cat'): ?>
                            <select name="commission_cat">
                                <?php
                                $commCats = [
                                    ''             => '— Tidak Dapat Komisi —',
                                    'sales'        => 'Sales',
                                    'manager'      => 'Manager',
                                    'asst_manager' => 'Asst. Manager',
                                    'admin'        => 'Admin',
                                    'other'        => 'Other',
                                ];
                                $curCat = $row['commission_cat'] ?? '';
                                foreach ($commCats as $val => $lbl): ?>
                                    <option value="<?= h($val) ?>" <?= $curCat === $val ? 'selected' : '' ?>><?= h($lbl) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="help">Kosong = tidak masuk perhitungan komisi (contoh: WBL Unit).</div>
                        <?php elseif ($name === 'show_achievement'): ?>
                            <select name="show_achievement">
                                <option value="1" <?= ($row['show_achievement'] ?? 1) == 1 ? 'selected' : '' ?>>Ya — Tampil di Achievement PIC</option>
                                <option value="0" <?= ($row['show_achievement'] ?? 1) == 0 ? 'selected' : '' ?>>Tidak — Sembunyikan</option>
                            </select>
                            <div class="help">Sembunyikan dari tabel Achievement di Dashboard, Exec Summary, dan Laporan PIC.</div>
                        <?php elseif ($name === 'show_in_offer'): ?>
                            <select name="show_in_offer">
                                <option value="1" <?= ($row['show_in_offer'] ?? 1) == 1 ? 'selected' : '' ?>>Ya — Muncul di dropdown PIC Penawaran</option>
                                <option value="0" <?= ($row['show_in_offer'] ?? 1) == 0 ? 'selected' : '' ?>>Tidak — Sembunyikan dari pilihan</option>
                            </select>
                            <div class="help">Hanya yang dicentang "Ya" yang muncul saat memilih PIC di Surat Penawaran.</div>
                        <?php elseif ($name === 'status'): ?>
                            <select name="<?= h($name) ?>">
                                <?php foreach (['active', 'inactive', 'archived'] as $opt): ?>
                                    <option value="<?= h($opt) ?>" <?= ($row[$name] ?? 'active') === $opt ? 'selected' : '' ?>><?= h($opt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($name === 'color'): ?>
                            <?php /* Warna lembut: yang dipakai sebagai LATAR kotak kalender,
                                     tulisannya tetap gelap supaya terbaca. */ ?>
                            <?php $wNow = trim((string) ($row['color'] ?? '')) ?: '#E2E8F0'; ?>
                            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                                <input type="color" name="color" id="pic-color" value="<?= h($wNow) ?>" style="width:58px;height:38px;padding:2px">
                                <span id="pic-color-prev" style="display:inline-block;padding:3px 14px;border-radius:5px;font-weight:700;font-size:12px;background:<?= h($wNow) ?>;color:#1F2937">Contoh kotak</span>
                                <?php foreach (['#FBCFE8' => 'pink', '#D8DEE8' => 'abu', '#BBF7D0' => 'hijau', '#FECACA' => 'merah',
                                                '#BFDBFE' => 'biru', '#DDD6FE' => 'ungu', '#FED7AA' => 'oranye', '#99F6E4' => 'toska'] as $wk => $wl): ?>
                                    <button type="button" class="btn light" style="padding:3px 10px;font-size:11px;background:<?= h($wk) ?>"
                                            onclick="document.getElementById('pic-color').value='<?= h($wk) ?>';document.getElementById('pic-color').dispatchEvent(new Event('input'))"><?= h($wl) ?></button>
                                <?php endforeach; ?>
                            </div>
                            <div class="help">Dipakai mewarnai kotak milik PIC ini di Kalender Pameran. Kuning sengaja tidak dipakai — itu warna Prospek.</div>
                            <script>
                            document.getElementById('pic-color').addEventListener('input', function () {
                                document.getElementById('pic-color-prev').style.background = this.value;
                            });
                            </script>
                        <?php elseif ($name === 'target_share'): ?>
                            <div style="display:flex;align-items:center;gap:6px">
                                <input type="number" step="0.01" min="0" max="100" name="target_share_pct" value="<?= h((string) round((float)($row['target_share'] ?? 0) * 100, 2)) ?>">
                                <span>%</span>
                            </div>
                            <input type="hidden" name="target_share" id="target_share_hidden" value="<?= h((string) ($row['target_share'] ?? 0)) ?>">
                            <script>
                            document.querySelector('[name=target_share_pct]').addEventListener('input', function() {
                                document.getElementById('target_share_hidden').value = (parseFloat(this.value) || 0) / 100;
                            });
                            </script>
                        <?php elseif ($name === 'target_amount'): ?>
                            <?php $taRaw = (string) ($row['target_amount'] ?? ''); ?>
                            <?php /* Kotak uang selalu berlabel Rp — tanpa itu "1.000.000" di
                                     layar bisa dibaca sebagai jumlah unit, bukan rupiah. */ ?>
                            <div style="display:flex;align-items:stretch">
                                <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                                <input type="text" inputmode="numeric" id="target_amount_fmt" value="<?= $taRaw !== '' ? number_format((float)$taRaw, 0, ',', '.') : '' ?>" placeholder="0" style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right">
                            </div>
                            <input type="hidden" name="target_amount" id="target_amount_hidden" value="<?= h($taRaw) ?>">
                            <script>
                            document.getElementById('target_amount_fmt').addEventListener('input', function() {
                                var raw = this.value.replace(/\D/g, '');
                                this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                                document.getElementById('target_amount_hidden').value = raw;
                            });
                            </script>
                        <?php elseif ($name === 'projection_monthly' && in_array($type, ['cl', 'gudang', 'media'], true)): ?>
                            <div style="display:flex;align-items:stretch">
                                <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                                <input type="text" id="projection_monthly_fmt" readonly tabindex="-1"
                                       value="<?= number_format(master_projection($type, $row), 0, ',', '.') ?>"
                                       style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right;background:var(--bg2,#f1f5f9);color:var(--ink2,#475569)">
                            </div>
                            <div class="help">Dihitung otomatis: <?= h(['cl' => 'tarif/hari/m² × luas × 30', 'gudang' => 'tarif/m² × luas', 'media' => 'tarif × qty (× slot × 30 hari, menurut pricing)'][$type]) ?>. Angka proyeksi — realisasi dari transaksi.</div>
                        <?php elseif (in_array($name, ['rate', 'monthly_rate', 'projection_monthly'], true)): ?>
                            <?php $rawVal = (string) ($row[$name] ?? ''); $rawInt = $rawVal !== '' ? (string)(int)(float)$rawVal : ''; ?>
                            <div style="display:flex;align-items:stretch">
                                <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                                <input type="text" inputmode="numeric" id="<?= h($name) ?>_fmt" autocomplete="off"
                                       value="<?= $rawInt !== '' && $rawInt !== '0' ? number_format((int)$rawInt, 0, ',', '.') : '' ?>"
                                       placeholder="0" style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right">
                            </div>
                            <input type="hidden" name="<?= h($name) ?>" id="<?= h($name) ?>_hidden" value="<?= h($rawInt) ?>">
                            <script>
                            (function() {
                                var fmt = document.getElementById('<?= h($name) ?>_fmt');
                                var hid = document.getElementById('<?= h($name) ?>_hidden');
                                fmt.addEventListener('input', function() {
                                    var raw = this.value.replace(/\D/g, '');
                                    this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                                    hid.value = raw;
                                });
                            })();
                            </script>
                        <?php else: ?>
                            <?php if ($name === 'code' && !$id && !empty($existingCodes)): ?>
                            <div style="display:flex;gap:6px;align-items:center">
                                <input name="code" id="field-code" value="<?= field($row, 'code') ?>" style="flex:1">
                                <button type="button" onclick="generateCode()" class="btn light" style="white-space:nowrap;flex-shrink:0">⚡ Generate</button>
                            </div>
                            <?php elseif (($name === 'floor' && $type === 'cl') || ($name === 'location' && $type === 'gudang')): ?>
                            <?php $flCur = (string)($row[$name] ?? ''); ?>
                            <select name="<?= h($name) ?>" id="floor" required>
                                <option value="">— pilih lantai —</option>
                                <?php foreach ($floors as $fl): ?>
                                    <option value="<?= h($fl) ?>" <?= $flCur === $fl ? 'selected' : '' ?>><?= h($fl) ?></option>
                                <?php endforeach; ?>
                                <?php if ($flCur !== '' && !in_array($flCur, $floors, true)): ?>
                                    <option value="<?= h($flCur) ?>" selected><?= h($flCur) ?> (lama — perbaiki)</option>
                                <?php endif; ?>
                            </select>
                            <div class="help">Pilih dari daftar baku lantai. Keterangan posisi (mis. "samping tenant …") tulis di kolom nama.</div>
                            <?php elseif ($name === 'unit_type'): ?>
                            <?php $utCur = (string)($row['unit_type'] ?? ''); $utBaku = $unitTypes; ?>
                            <select name="unit_type" id="unit_type">
                                <option value="">— pilih tipe —</option>
                                <?php foreach ($utBaku as $ut): ?>
                                    <option value="<?= h($ut) ?>" <?= $utCur === $ut ? 'selected' : '' ?>><?= h($ut) ?></option>
                                <?php endforeach; ?>
                                <?php if ($utCur !== '' && !in_array($utCur, $utBaku, true)): ?>
                                    <option value="<?= h($utCur) ?>" selected><?= h($utCur) ?> (lama — perbaiki)</option>
                                <?php endif; ?>
                            </select>
                            <div class="help">Pilih dari daftar baku. Nilai lama yang tak baku ditandai "(lama — perbaiki)" agar diseragamkan.</div>
                            <?php elseif (str_ends_with($name, '_date')): ?>
                                <?php /* Kolom bertanggal diisi lewat pemilih tanggal, bukan
                                         diketik bebas — salah format membuat barisnya tidak
                                         pernah cocok dengan kalender. */ ?>
                                <input type="date" name="<?= h($name) ?>" value="<?= field($row, $name) ?>">
                            <?php elseif (in_array($name, ['area_sqm', 'quantity', 'slots'], true)): ?>
                                <?php /* Kolom decimal(12,2) datang dari PDO sebagai "4.00" dan
                                         dulu tercetak apa adanya di kotak isian — orang yang
                                         mengetik 4 mendapati isiannya berubah sendiri jadi
                                         4.00 setiap kali membuka Edit. */ ?>
                                <input type="number" step="0.01" min="0" name="<?= h($name) ?>" value="<?= h(angka_input($row[$name] ?? '')) ?>">
                            <?php else: ?>
                            <input name="<?= h($name) ?>" value="<?= field($row, $name) ?>">
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <p>
                <button type="submit">Simpan</button>
                <a class="btn secondary" href="?r=master&type=<?= h($type) ?>">Kembali</a>
            </p>
        </form>
        <?php if (in_array($type, ['cl', 'gudang', 'media'], true)): ?>
        <script>
        // Cermin master_projection() di helpers.php — server tetap menghitung ulang saat simpan.
        (function () {
            var type = <?= json_encode($type) ?>;
            function n(name, d) { var el = document.querySelector('[name=' + name + ']'); var v = el ? parseFloat(el.value) : NaN; return isNaN(v) ? (d || 0) : v; }
            function hitung() {
                var v = 0;
                if (type === 'cl') v = n('rate') * Math.max(1, n('area_sqm')) * 30;
                else if (type === 'gudang') v = n('monthly_rate') * n('area_sqm');
                else {
                    var p = (document.querySelector('[name=pricing_type]') || {}).value || '';
                    if (p === 'daily_slot') v = n('rate') * n('quantity', 1) * n('slots', 1) * 30;
                    else if (p === 'monthly') v = n('rate') * n('quantity', 1);
                    else if (p === 'fixed') v = n('rate');
                    else v = n('rate') * n('quantity', 1) * 30;
                }
                var out = document.getElementById('projection_monthly_fmt');
                if (out) out.value = Math.round(v).toLocaleString('id-ID');
                // Peringatan tarif tak wajar (cermin master_rate_limit) — tidak menghalangi simpan.
                if (batas) {
                    var t = n(batas.kolom), fmt = document.getElementById(batas.kolom + '_fmt'), w = document.getElementById('tarif-warning');
                    if (fmt && !w) { w = document.createElement('div'); w.id = 'tarif-warning'; w.className = 'help'; w.style.cssText = 'color:#b45309;font-weight:600'; fmt.parentNode.appendChild(w); }
                    if (w) w.textContent = t > batas.maks ? '⚠ Rp' + t.toLocaleString('id-ID') + ' tidak wajar untuk ' + batas.label.toLowerCase() + ' — kemungkinan ini total sewa. ' + batas.saran : '';
                }
            }
            var batas = <?= json_encode(master_rate_limit($type)) ?>;
            document.getElementById('master-form').addEventListener('input', hitung);
            document.getElementById('master-form').addEventListener('change', hitung);
            hitung();
        })();
        </script>
        <?php endif; ?>
        <?php
    });
}

function master_sort_save(PDO $pdo, array $masterConfig): void
{
    $type = getv('type', '');
    require_permission(master_edit_permission($type));
    header('Content-Type: application/json');
    $cfg  = $masterConfig[$type] ?? null;
    if (!$cfg || empty($cfg['sortable'])) {
        echo json_encode(['ok' => false, 'error' => 'not sortable']);
        exit;
    }
    $ids = json_decode(file_get_contents('php://input'), true)['ids'] ?? [];
    if (!is_array($ids) || empty($ids)) {
        echo json_encode(['ok' => false, 'error' => 'no ids']);
        exit;
    }
    $pid  = current_property_id();
    $stmt = $pdo->prepare('UPDATE ' . $cfg['table'] . ' SET sort_order = ? WHERE id = ? AND property_id = ?');
    foreach ($ids as $order => $id) {
        $stmt->execute([$order, (int)$id, $pid]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

/**
 * Keterangan kolom satu tabel master (nama, tipe, boleh NULL, nilai bawaan).
 * Dibaca sekali per permintaan, lalu disimpan di memori.
 */
function master_kolom(PDO $pdo, string $tabel): array
{
    static $simpan = [];
    if (!isset($simpan[$tabel])) {
        $kolom = [];
        foreach ($pdo->query('SHOW COLUMNS FROM ' . $tabel)->fetchAll(PDO::FETCH_ASSOC) as $k) {
            $kolom[(string) $k['Field']] = $k;
        }
        $simpan[$tabel] = $kolom;
    }
    return $simpan[$tabel];
}

/**
 * Baca angka yang diketik dengan gaya Indonesia: "1.500.000" (titik ribuan)
 * dan "1,5" (koma desimal). Mengembalikan null bila memang bukan angka.
 */
function master_angka(string $v): ?string
{
    $v = str_replace([' ', "\u{00a0}"], '', trim($v));
    if ($v === '') return null;

    $minus = str_starts_with($v, '-');
    if ($minus) $v = substr($v, 1);

    $adaTitik = str_contains($v, '.');
    $adaKoma  = str_contains($v, ',');
    if ($adaTitik && $adaKoma) {
        $v = str_replace('.', '', $v);
        $v = str_replace(',', '.', $v);
    } elseif ($adaKoma) {
        $v = str_replace(',', '.', $v);
    } elseif ($adaTitik) {
        // "1.500" = ribuan, "1.5" = desimal — dibedakan dari jumlah angka di belakang titik terakhir.
        $pecah = explode('.', $v);
        $akhir = end($pecah);
        if (count($pecah) > 1 && strlen($akhir) === 3 && ctype_digit(str_replace('.', '', $v))) {
            $v = str_replace('.', '', $v);
        }
    }
    return is_numeric($v) ? ($minus ? '-' . $v : $v) : null;
}

/**
 * Samakan nilai kiriman form dengan tipe kolomnya.
 *
 * Kotak angka yang dibiarkan kosong terkirim sebagai teks kosong, dan MySQL
 * mode STRICT menolaknya (galat 1366) — layarnya jadi "Fatal error" waktu
 * menambah titik baru di Master Media. Nilai kosong dikembalikan ke bawaan
 * kolomnya: Qty & Slot jadi 1, Tarif jadi 0, kolom yang boleh NULL jadi NULL.
 * Kolom teks tidak disentuh — kosong memang boleh. Angka yang terisi dibakukan
 * lebih dulu; yang tetap tak terbaca dikumpulkan ke $galat.
 */
function master_sesuaikan_kolom(PDO $pdo, string $tabel, array $data, array &$galat = []): array
{
    $kolom = master_kolom($pdo, $tabel);
    foreach ($data as $nama => $nilai) {
        $k = $kolom[$nama] ?? null;
        if (!$k || !is_string($nilai)) continue;

        $tipeK  = strtolower((string) $k['Type']);
        $angkaK = (bool) preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double)/', $tipeK);

        // Terisi: angka bergaya Indonesia dibakukan dulu sebelum masuk database.
        if (trim($nilai) !== '') {
            if ($angkaK && !is_numeric($nilai)) {
                $bersih = master_angka($nilai);
                if ($bersih === null) $galat[] = $nama; else $data[$nama] = $bersih;
            }
            continue;
        }

        $waktuK = (bool) preg_match('/^(date|datetime|timestamp|time|year)/', $tipeK);
        if (!$angkaK && !$waktuK) continue;

        if (($k['Null'] ?? 'NO') === 'YES') {
            $data[$nama] = null;
            continue;
        }
        $bawaan = $k['Default'] ?? null;
        if ($bawaan !== null && $bawaan !== '') {
            $data[$nama] = $bawaan;
        } elseif ($angkaK) {
            $data[$nama] = 0;
        }
        // Kolom waktu NOT NULL tanpa bawaan dibiarkan apa adanya — tidak ada
        // nilai yang pasti benar untuk diisikan diam-diam.
    }
    return $data;
}

function master_save(PDO $pdo, array $masterConfig): void
{
    verify_csrf();
    $type = getv('type', 'media');
    $cfg = $masterConfig[$type] ?? $masterConfig['media'];
    $id = post('id');
    $data = [];
    foreach (array_keys($cfg['fields']) as $field) {
        $data[$field] = post($field, '');
    }
    if ($type === 'pic' && isset($data['target_share'])) {
        $pct = (float) post('target_share_pct', '0');
        $data['target_share'] = $pct / 100;
    }
    if ($type === 'pic' && array_key_exists('user_id', $data)) {
        $data['user_id'] = $data['user_id'] !== '' ? (int)$data['user_id'] : null;
    }
    $data['updated_at'] = date('Y-m-d H:i:s');
    $pid = current_property_id();

    // Kotak angka yang dikosongkan tak boleh sampai ke MySQL sebagai teks kosong.
    $galatAngka = [];
    $data = master_sesuaikan_kolom($pdo, $cfg['table'], $data, $galatAngka);
    if ($galatAngka) {
        $label = array_map(fn($k) => $cfg['fields'][$k] ?? $k, $galatAngka);
        flash('Data tidak disimpan: ' . implode(', ', $label) . ' harus berupa angka.');
        redirect_to('master_form', array_filter(['type' => $type, 'id' => $id ?: null]));
    }

    // Potensi adalah angka proyeksi turunan tarif — dihitung server, nilai kiriman form diabaikan.
    if (in_array($type, ['cl', 'gudang', 'media'], true) && array_key_exists('projection_monthly', $data)) {
        $data['projection_monthly'] = master_projection($type, $data);
    }

    // Lantai wajib dari daftar baku — ditegakkan di server juga, bukan hanya
    // lewat dropdown, supaya nilai seperti "UG (samping tenant …)" tak bisa masuk.
    $floorField = ['cl' => 'floor', 'gudang' => 'location'][$type] ?? null;
    if ($floorField && array_key_exists($floorField, $data)) {
        $floors = floor_options($pdo, $pid);
        if (!in_array((string) $data[$floorField], $floors, true)) {
            flash('Data tidak disimpan: ' . ($floorField === 'floor' ? 'Lantai' : 'Lokasi')
                . ' harus salah satu dari ' . implode(', ', $floors)
                . '. Keterangan posisi tulis di kolom nama.');
            redirect_to('master_form', array_filter(['type' => $type, 'id' => $id ?: null]));
        }
    }

    $savedId = 0;
    $priorMasterValue = null;
    $segmentMap = ['cl' => 'exhibition', 'media' => 'media', 'gudang' => 'gudang'];
    if ($id) {
        // Capture old projection_monthly before update so past months can be frozen correctly
        if (isset($segmentMap[$type])) {
            $old = $pdo->prepare('SELECT projection_monthly FROM ' . $cfg['table'] . ' WHERE id = ? AND property_id = ?');
            $old->execute([(int)$id, $pid]);
            $priorMasterValue = ($v = $old->fetchColumn()) !== false ? (float)$v : null;
        }
        $sets = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($data)));
        $stmt = $pdo->prepare('UPDATE ' . $cfg['table'] . " SET $sets WHERE id = :id AND property_id = :property_id");
        $data['id'] = $id;
        $data['property_id'] = $pid;
        $stmt->execute($data);
        $savedId = (int) $id;
        audit($pdo, 'update', $cfg['table'], (string) $id, $data);
    } else {
        $data['property_id'] = $pid;
        $cols   = implode(', ', array_keys($data));
        $params = ':' . implode(', :', array_keys($data));
        $stmt = $pdo->prepare('INSERT INTO ' . $cfg['table'] . " ($cols) VALUES ($params)");
        $stmt->execute($data);
        $savedId = (int) $pdo->lastInsertId();
        audit($pdo, 'create', $cfg['table'], (string) $savedId, $data);
        // Slot baru: freeze bulan lalu dengan 0 agar tidak mempengaruhi histori
        if (isset($segmentMap[$type])) $priorMasterValue = 0.0;
    }
    // Snapshot potensi bulan ini saat master CL/Media/Gudang diubah
    if (isset($segmentMap[$type]) && isset($data['projection_monthly']) && $savedId > 0) {
        snapshot_potential($pdo, $segmentMap[$type], $savedId, (string) ($data['code'] ?? ''), (float) $data['projection_monthly'], $pid, $priorMasterValue);
    }

    // Auto-register period ke tabel periods saat simpan target
    if ($type === 'target' && !empty($data['period_key'])) {
        $pk = $data['period_key'];
        $lbl = period_label($pk);
        $first = $pk . '-01';
        $last  = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
        $pdo->prepare(
            'INSERT INTO periods (property_id, period_key, label, starts_on, ends_on) VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE label=VALUES(label), starts_on=VALUES(starts_on), ends_on=VALUES(ends_on)'
        )->execute([$pid, $pk, $lbl, $first, $last]);
    }

    // Tarif di atas batas wajar tetap disimpan (keputusan 2 Okt: cukup diberi peringatan),
    // tapi pengguna langsung diberi tahu dan unitnya muncul di notifikasi dashboard.
    $batas = master_rate_limit($type);
    if ($batas && (float) ($data[$batas['kolom']] ?? 0) > $batas['maks']) {
        flash('Data tersimpan, TAPI ' . $batas['label'] . ' Rp' . number_format((float) $data[$batas['kolom']], 0, ',', '.')
            . ' tidak wajar (di atas Rp' . number_format($batas['maks'], 0, ',', '.') . ') — kemungkinan ini total sewa. '
            . 'Mohon betulkan: ' . $batas['saran']);
    } else {
        flash('Data master tersimpan.');
    }
    redirect_to('master', ['type' => $type]);
}

function generate_periods(PDO $pdo): void
{
    verify_csrf();
    require_permission('manage_master');
    $year = (int) post('gen_year', date('Y'));
    if ($year < 2000 || $year > 2100) {
        flash('Tahun tidak valid.');
        redirect_to('master', ['type' => 'target']);
    }
    $pid  = current_property_id();
    $stmt = $pdo->prepare(
        'INSERT INTO periods (property_id, period_key, label, starts_on, ends_on) VALUES (?,?,?,?,?)
         ON DUPLICATE KEY UPDATE label=VALUES(label), starts_on=VALUES(starts_on), ends_on=VALUES(ends_on)'
    );
    for ($m = 1; $m <= 12; $m++) {
        $pk    = sprintf('%04d-%02d', $year, $m);
        $lbl   = period_label($pk);
        $first = $pk . '-01';
        $last  = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
        $stmt->execute([$pid, $pk, $lbl, $first, $last]);
    }
    flash("12 periode tahun $year berhasil di-generate.");
    redirect_to('master', ['type' => 'target']);
}
