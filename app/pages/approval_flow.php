<?php

/**
 * Pengaturan Alur Approval dokumen (SKP / SKS / Form Utilities).
 *
 * Dulu SKP diparaf Asst. Manager dulu, baru naik ke Manager. Halaman ini
 * mengembalikan langkah itu — dan membuatnya bisa diatur sendiri, per properti,
 * tanpa menyentuh kode.
 *
 * Rantainya ditulis dengan JABATAN (diambil dari Master PIC), bukan nama orang,
 * supaya saat orangnya berganti alurnya tidak perlu diubah. Bila memang harus
 * dikunci ke satu orang, kolom "Khusus orang" boleh diisi.
 */

require_once dirname(__DIR__) . '/ApprovalLine.php';

/**
 * Properti yang boleh dilihat/diatur oleh pemakai ini — dipakai sebagai lingkup
 * pencarian jabatan dan sebagai sasaran saat alurnya diberlakukan ke semuanya.
 */
function _af_properti(): array
{
    $ids = array_map('intval', allowed_property_ids());
    return $ids ?: [current_property_id()];
}

/**
 * Daftar jabatan yang bisa dipakai di alur properti ini.
 *
 * Lingkupnya SELURUH properti yang boleh diakses, bukan properti ini saja.
 * Casual Leasing e-Walk & Pentacity dipegang tim yang sama: Manager dan Asst.
 * Manager-nya satu orang untuk dua mal, tetapi di Master PIC ia hanya terdaftar
 * di salah satunya. Kalau daftarnya dibatasi per properti, jabatan itu tidak
 * muncul sama sekali di mal yang lain dan alurnya mustahil disusun di sana.
 */
function _af_jabatan(PDO $pdo, int $pid): array
{
    $ids = _af_properti();
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT DISTINCT role_name FROM master_pic
                          WHERE property_id IN ($in) AND status = 'active'
                            AND COALESCE(role_name,'') <> '' ORDER BY role_name");
    $st->execute($ids);
    return $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

/**
 * Orang per jabatan — berikut apakah akunnya benar-benar BISA memparaf di sini.
 *
 * Jabatan di Master PIC, hak akses properti, dan izin approval adalah TIGA hal
 * terpisah. Seseorang bisa tercatat sebagai Asst. Manager di sini tetapi akunnya
 * tidak diberi akses ke properti ini, atau role-nya tidak memegang izin
 * "Approve SKP" — dua-duanya membuat tombol parafnya tidak pernah muncul dan
 * alurnya tersangkut tanpa ada yang tahu sebabnya. Jadi ketiga syarat itu
 * diperiksa dan kondisinya ditampilkan terang-terangan.
 */
function _af_orang(PDO $pdo, int $pid): array
{
    // can() memuliakan superadmin & admin tanpa melihat matrix, jadi dua role itu
    // dianggap selalu berizin — sama seperti perilaku can() yang sebenarnya.
    // PIC dicari di semua properti yang boleh diakses (lihat _af_jabatan),
    // TETAPI hak akses propertinya diperiksa terhadap properti yang sedang
    // diatur — bukan properti tempat baris PIC-nya terdaftar. Yusri boleh
    // terdaftar sebagai Asst. Manager di e-Walk, namun untuk memaraf dokumen
    // Pentacity akunnya tetap harus diberi akses ke Pentacity.
    $ids = _af_properti();
    $in  = implode(',', array_fill(0, count($ids), '?'));
    // Baris PIC yang NONAKTIF ikut diambil. Dulu ia dibuang oleh WHERE, sehingga
    // orangnya lenyap sama sekali dari halaman ini — tidak di daftar "Dipegang",
    // tidak pula di "Terkendala". Padahal justru itu keadaan yang paling sering
    // ditanyakan ("akunnya sudah saya daftarkan, kenapa tidak ada?"). Sekarang ia
    // tetap muncul, tidak bisa dipilih, dan sebabnya disebutkan.
    $st = $pdo->prepare("SELECT p.role_name, p.name, p.user_id, p.property_id, p.status AS pic_status,
                                u.id AS akun, u.status AS akun_status, u.role AS akun_role,
                                (up.user_id IS NOT NULL) AS boleh_properti,
                                (u.role IN ('superadmin','admin') OR rp.role IS NOT NULL) AS boleh_approve
                           FROM master_pic p
                           LEFT JOIN users u ON u.id = p.user_id
                           LEFT JOIN user_properties up ON up.user_id = p.user_id AND up.property_id = ?
                           LEFT JOIN role_permissions rp ON rp.role = u.role AND rp.permission = 'approve_skp'
                          WHERE p.property_id IN ($in) AND p.status <> 'archived'
                            AND COALESCE(p.role_name,'') <> ''
                          ORDER BY p.role_name, (p.status = 'active') DESC, (p.property_id = ?) DESC, p.name");
    $st->execute(array_merge([$pid], $ids, [$pid]));
    $out = [];
    // Satu orang bisa punya baris PIC di dua properti dengan jabatan sama —
    // tampilkan sekali saja supaya dropdown tidak berisi nama kembar.
    $sudah = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $kunci = $r['role_name'] . '/' . $r['name'];
        if (isset($sudah[$kunci])) continue;
        $sudah[$kunci] = true;
        $out[$r['role_name']][] = $r;
    }
    return $out;
}

/** Jenis dokumen yang masing-masing punya alur sendiri. */
function _af_jenis(): array
{
    return ['skp' => 'SKP Pameran (Exhibition)', 'sks' => 'SKS Gudang', 'fu' => 'Form Utilities (Media)'];
}

/** Tahap-tahap yang tersimpan untuk satu properti & jenis dokumen, urut. */
function _af_alur(PDO $pdo, int $pid, string $jenis): array
{
    $st = $pdo->prepare("SELECT * FROM skp_approval_flow
                          WHERE property_id = ? AND (doc_type = ? OR ((doc_type IS NULL OR doc_type = '') AND ? = 'skp'))
                          ORDER BY step_no ASC, id ASC");
    $st->execute([$pid, $jenis, $jenis]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Pemutus permintaan revisi yang tersimpan, atau null kalau ikut tahap pertama. */
function _af_revisi(PDO $pdo, int $pid, string $jenis): ?array
{
    $st = $pdo->prepare("SELECT role_name, pic_name FROM skp_revision_flow
                          WHERE property_id = ? AND (doc_type = ? OR ((doc_type IS NULL OR doc_type = '') AND ? = 'skp'))
                          ORDER BY id ASC LIMIT 1");
    $st->execute([$pid, $jenis, $jenis]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** "Ocha → Tengku": siapa yang memeriksa, memakai nama orangnya bila dikunci. */
function _af_teks(array $baris): string
{
    return implode(' → ', array_map(
        fn($r) => trim((string) ($r['pic_name'] ?? '')) ?: 'semua ' . $r['role_name'], $baris));
}

/**
 * Satu kendala yang membuat orang ini belum bisa memaraf — '' bila sudah siap.
 *
 * Diperiksa berurutan dari sebab yang paling awal, dan kalimatnya menyebut DI
 * MANA memperbaikinya. Nama yang hilang dari daftar hampir selalu berhenti di
 * salah satu dari lima baris ini.
 */
function _af_kendala(array $o): string
{
    if (($o['pic_status'] ?? 'active') !== 'active') return 'nonaktif di Master PIC';
    if (!$o['akun'])                                 return 'belum ditautkan ke akun login di Master PIC';
    if (($o['akun_status'] ?? '') !== 'active')       return 'akun nonaktif';
    if (!$o['boleh_properti'])                        return 'akunnya belum diberi akses properti ini';
    // Tanpa izin Approve SKP, tombol parafnya tidak akan pernah muncul
    // (ApprovalLine::canAct mensyaratkannya) — jadi dia belum "siap".
    if (!$o['boleh_approve'])                         return 'role "' . ($o['akun_role'] ?: '-') . '" belum punya izin Approve SKP';
    return '';
}

function _af_siap(array $orang, string $jabatan): array
{
    $siap = []; $kendala = [];
    foreach ($orang[$jabatan] ?? [] as $o) {
        $k = _af_kendala($o);
        if ($k === '') $siap[] = $o['name'];
        else           $kendala[] = $o['name'] . ' (' . $k . ')';
    }
    return ['siap' => $siap, 'kendala' => $kendala];
}

function approval_flow_page(PDO $pdo): void
{
    require_permission('manage_users');
    $pid   = current_property_id();
    $jenis = in_array(getv('doc_type'), ['skp', 'sks', 'fu'], true) ? getv('doc_type') : 'skp';

    $baris = _af_alur($pdo, $pid, $jenis);

    $jabatan = _af_jabatan($pdo, $pid);
    $orang   = _af_orang($pdo, $pid);
    // Penanggung jawab permintaan revisi (dokumen sudah disetujui tapi belum
    // ditandatangani client). Kosong = ikut tahap pertama alur persetujuan.
    $revisi = _af_revisi($pdo, $pid, $jenis) ?: ['role_name' => '', 'pic_name' => ''];
    $prop    = current_property();

    // Apakah pengaturan ini sudah sama persis di SEMUA properti? Kalau ya,
    // centang "berlaku untuk semua properti" ditampilkan sudah tercentang —
    // supaya menyimpan ulang tidak diam-diam memutus kesamaannya.
    $sidikAlur = fn(int $q, string $j): string => implode('|', array_map(
        fn($r) => $r['role_name'] . '/' . ($r['pic_name'] ?? ''), _af_alur($pdo, $q, $j)));
    $sidikRev = function (int $q, string $j) use ($pdo): string {
        $r = _af_revisi($pdo, $q, $j);
        return $r ? $r['role_name'] . '/' . ($r['pic_name'] ?? '') : '';
    };
    $propSemua = _af_properti();
    $namaProp  = array_column(allowed_properties(), 'name');
    $banyakProp = count($propSemua) > 1;
    $lintasAlur = $banyakProp && $sidikAlur($pid, $jenis) !== ''
        && count(array_unique(array_map(fn($q) => $sidikAlur($q, $jenis), $propSemua))) === 1;
    $lintasRev  = $banyakProp && $sidikRev($pid, $jenis) !== ''
        && count(array_unique(array_map(fn($q) => $sidikRev($q, $jenis), $propSemua))) === 1;

    // Alur tersimpan per jenis dokumen DAN per properti. Tanpa daftar ini, orang
    // yang mengganti pemeriksa di satu tab tidak melihat bahwa tab lainnya masih
    // memegang nama yang lama.
    $berlaku = [];
    foreach (allowed_properties() as $pr) {
        foreach (_af_jenis() as $j => $_) {
            $q = (int) $pr['id'];
            $berlaku[$j][$q] = [
                'alur'   => _af_teks(_af_alur($pdo, $q, $j)) ?: 'langsung ke pemegang izin',
                'revisi' => _af_teks(array_filter([_af_revisi($pdo, $q, $j)])) ?: 'ikut tahap 1',
                'beda'   => $sidikAlur($q, $j) !== $sidikAlur($pid, $jenis) || $sidikRev($q, $j) !== $sidikRev($pid, $jenis),
            ];
        }
    }

    // Berapa dokumen yang sedang berjalan — mengubah alur saat ada dokumen di
    // tengah jalan harus disadari, bukan kejutan.
    $jalan = $pdo->prepare("SELECT COUNT(*) FROM skp_documents
                             WHERE property_id = ? AND status = 'submitted' AND doc_type = ?
                               AND deleted_at IS NULL");
    $jalan->execute([$pid, $jenis]);
    $jalan = (int) $jalan->fetchColumn();

    layout('Alur Approval Dokumen', function () use ($baris, $jabatan, $orang, $jenis, $prop, $jalan, $revisi, $banyakProp, $namaProp, $lintasAlur, $lintasRev, $berlaku) {
        $label = _af_jenis();
        $adaBeda = (bool) array_filter($berlaku, fn($per) => (bool) array_filter($per, fn($x) => $x['beda']));
        ?>
        <div class="panel">
            <h2 style="margin-top:0">Alur Approval Dokumen</h2>
            <p class="help" style="margin-top:0">Menentukan <strong>siapa memeriksa dokumen secara berurutan</strong> sebelum nomornya terbit.
               Alurnya ditulis dengan <strong>jabatan</strong>, bukan nama orang &mdash; jadi saat orangnya berganti, alur ini tidak perlu diubah.
               Berlaku untuk properti <strong><?= h($prop['name'] ?? '-') ?></strong>.</p>
            <?php /* Nama pada daftar ini berasal dari Master PIC, bukan dari daftar akun.
                     Mendaftarkan akun saja tidak membuat seseorang muncul di sini, dan itu
                     pertanyaan yang berulang kali timbul — jadi disebutkan di muka. */ ?>
            <p class="help" style="margin-top:6px">Nama yang bisa dipilih diambil dari <a href="?r=master&amp;type=pic">Master PIC</a>,
               bukan dari daftar akun. Kalau seseorang tidak muncul atau tampil kelabu, buka Master PIC: pastikan barisnya
               <strong>aktif</strong>, <strong>jabatannya terisi</strong>, dan <strong>sudah ditautkan ke akun login</strong>-nya.
               Akunnya juga harus diberi akses ke properti ini di <a href="?r=users">Users &amp; Role</a>.</p>

            <div style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0">
                <?php foreach ($label as $k => $l): ?>
                <a class="btn <?= $k === $jenis ? '' : 'light' ?>" href="?r=approval_flow&doc_type=<?= $k ?>"><?= h($l) ?></a>
                <?php endforeach; ?>
            </div>

            <h3 style="margin:18px 0 6px;font-size:15px">Yang berlaku sekarang</h3>
            <table class="data" style="width:100%;max-width:860px">
                <thead><tr>
                    <th>Dokumen</th>
                    <?php foreach (allowed_properties() as $pr): ?><th><?= h($pr['name']) ?></th><?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($berlaku as $j => $per): ?>
                <tr>
                    <td><strong><?= h($label[$j]) ?></strong></td>
                    <?php foreach ($per as $x): ?>
                    <td<?= $x['beda'] ? ' style="background:#fffbeb"' : '' ?>><div>
                        <strong><?= h($x['alur']) ?></strong><?php if ($x['beda']): ?> <span style="color:#92400e;font-weight:700">(berbeda)</span><?php endif; ?>
                        <div class="help" style="margin-top:2px">Revisi: <?= h($x['revisi']) ?></div>
                    </div></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h3 style="margin:22px 0 6px;font-size:15px">Ubah alur <?= h($label[$jenis]) ?></h3>
            <?php if (!$jabatan): ?>
            <div class="panel" style="background:#fef2f2;border:1px solid #fecaca">
                <p style="margin:0;color:#991b1b">Properti ini belum punya PIC aktif yang mengisi kolom <strong>Jabatan</strong> di Master PIC.
                   Isi dulu jabatannya di <a href="?r=master&type=pic">Master PIC</a>, baru alur approval bisa disusun.</p>
            </div>
            <?php else: ?>

            <?php if ($jalan > 0): ?>
            <div class="panel" style="background:#fffbeb;border:1px solid #fde68a">
                <p style="margin:0;color:#92400e">Ada <strong><?= $jalan ?> dokumen</strong> yang sedang menunggu persetujuan.
                   Kalau yang diganti <strong>hanya orangnya</strong>, dokumen itu langsung menunggu orang yang baru dan paraf yang
                   sudah masuk tetap berlaku. Kalau <strong>jabatan atau urutan tahapnya</strong> yang berubah, dokumen itu
                   dikembalikan ke tahap 1 dan diparaf ulang.</p>
            </div>
            <?php endif; ?>

            <?php
            $buntu = [];
            foreach ($baris as $b2) {
                if (!($b2['role_name'] ?? '')) continue;
                if (!_af_siap($orang, $b2['role_name'])['siap']) $buntu[] = $b2['label'] ?: $b2['role_name'];
            }
            ?>
            <?php if ($buntu): ?>
            <div class="panel" style="background:#fef2f2;border:1px solid #fecaca">
                <p style="margin:0;color:#991b1b"><strong>Alur ini akan tersangkut.</strong> Tidak ada orang aktif yang bisa memparaf tahap:
                   <strong><?= h(implode(', ', $buntu)) ?></strong>. Pastikan orangnya punya akun, akunnya aktif,
                   akun itu diberi akses ke properti ini di <a href="?r=users">Users &amp; Role</a>,
                   dan role-nya memegang izin <strong>Approve SKP</strong> di <a href="?r=roles">Role &amp; Permission</a>.
                   Keterangan per baris di bawah menyebut kendalanya masing-masing.</p>
            </div>
            <?php endif; ?>
            <form method="post" action="?r=approval_flow_save">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="doc_type" value="<?= h($jenis) ?>">
                <table class="data" id="alur-tabel" style="width:100%;max-width:860px">
                    <thead><tr>
                        <th style="width:9%">Tahap</th>
                        <th style="width:27%">Jabatan Pemeriksa</th>
                        <th style="width:27%">Sebutan di layar</th>
                        <th style="width:27%">Khusus orang <span class="muted" style="font-weight:400">(opsional)</span></th>
                        <th style="width:10%"></th>
                    </tr></thead>
                    <tbody>
                    <?php $render = $baris ?: [['step_no' => 1, 'role_name' => '', 'label' => '', 'pic_name' => '']]; ?>
                    <?php foreach ($render as $i => $b): ?>
                    <tr>
                        <td style="text-align:center;font-weight:700" class="urut"><?= $i + 1 ?></td>
                        <td><div>
                            <select name="flow_role[]">
                                <option value="">&mdash; pilih jabatan &mdash;</option>
                                <?php foreach ($jabatan as $j): $sp = _af_siap($orang, $j); ?>
                                <option value="<?= h($j) ?>" <?= ($b['role_name'] ?? '') === $j ? 'selected' : '' ?>><?= h($j) ?> (<?= count($sp['siap']) ?> siap)</option>
                                <?php endforeach; ?>
                                <?php /* Jabatan yang sudah tidak ada lagi di Master PIC tetap
                                         ditampilkan. Tanpa ini, satu klik Simpan menghapus
                                         tahapnya diam-diam karena pilihannya terkirim kosong. */ ?>
                                <?php if (($b['role_name'] ?? '') !== '' && !in_array($b['role_name'], $jabatan, true)): ?>
                                <option value="<?= h($b['role_name']) ?>" selected><?= h($b['role_name']) ?> &mdash; sudah tidak ada di Master PIC aktif</option>
                                <?php endif; ?>
                            </select>
                            <?php $spIni = ($b['role_name'] ?? '') ? _af_siap($orang, $b['role_name']) : null; ?>
                            <?php if ($spIni): ?>
                                <?php if ($spIni['siap']): ?>
                                <div class="help" style="margin-top:3px">Dipegang: <?= h(implode(', ', $spIni['siap'])) ?></div>
                                <?php else: ?>
                                <div class="help" style="margin-top:3px;color:#b91c1c;font-weight:600">Tidak ada yang bisa memparaf tahap ini!</div>
                                <?php endif; ?>
                                <?php if ($spIni['kendala']): ?>
                                <div class="help" style="margin-top:2px;color:#92400e">Terkendala: <?= h(implode('; ', $spIni['kendala'])) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div></td>
                        <td><input name="flow_label[]" value="<?= h($b['label'] ?? '') ?>" placeholder="mis. Verifikasi Asst. Manager"></td>
                        <td>
                            <select name="flow_pic[]">
                                <option value="">semua yang berjabatan itu</option>
                                <?php /* Yang belum siap tetap ditampilkan — kelabu dan tidak bisa
                                         dipilih — berikut sebabnya. Menyembunyikannya hanya membuat
                                         orang bertanya-tanya kenapa namanya tidak ada. */ ?>
                                <?php foreach ($orang as $jn => $list): foreach ($list as $o):
                                    $kdl = _af_kendala($o);
                                    $dipilih = ($b['pic_name'] ?? '') === $o['name']; ?>
                                <option value="<?= h($o['name']) ?>" <?= $dipilih ? 'selected' : '' ?>
                                        <?= ($kdl !== '' && !$dipilih) ? 'disabled' : '' ?>><?= h($o['name']) ?> &mdash; <?= h($jn) ?><?php
                                    if ($kdl !== ''): ?> (belum bisa: <?= h($kdl) ?>)<?php endif; ?></option>
                                <?php endforeach; endforeach; ?>
                            </select>
                        </td>
                        <td style="text-align:center"><button type="button" class="btn warn alur-hapus" style="padding:4px 9px;font-size:12px">&times;</button></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p style="margin:9px 0 0"><button type="button" class="btn light" id="alur-tambah" style="font-size:12.5px">+ Tambah Tahap</button></p>
                <div id="alur-ringkas" style="margin-top:10px;font-size:13px"></div>
                <label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px;padding:10px 12px;border:1px solid #bfdbfe;background:#eff6ff;border-radius:6px;max-width:860px;cursor:pointer">
                    <input type="checkbox" name="semua_jenis" value="1" style="margin-top:2px" checked>
                    <span style="font-size:13px">Berlaku untuk <strong>semua jenis dokumen</strong> (<?= h(implode(', ', $label)) ?>)
                        <span class="help" style="display:block;margin-top:2px">Ketiganya disimpan sekaligus, jadi tidak ada yang tertinggal di orang yang lama.<?php
                            if ($adaBeda): ?> Yang bertanda <strong>berbeda</strong> di tabel atas ikut disamakan.<?php endif; ?>
                        Lepas centangnya bila hanya <?= h($label[$jenis]) ?> yang ingin diubah.</span></span>
                </label>
                <?php if ($banyakProp): ?>
                <label style="display:flex;gap:8px;align-items:flex-start;margin-top:8px;padding:10px 12px;border:1px solid #bfdbfe;background:#eff6ff;border-radius:6px;max-width:860px;cursor:pointer">
                    <input type="checkbox" name="semua_properti" value="1" style="margin-top:2px" <?= $lintasAlur ? 'checked' : '' ?>>
                    <span style="font-size:13px">Berlaku untuk <strong>semua properti</strong> (<?= h(implode(' & ', $namaProp)) ?>)
                        <span class="help" style="display:block;margin-top:2px">Alur yang sama disimpan ke seluruh properti sekaligus, jadi tidak perlu diatur dua kali.
                        Lepas centangnya bila properti ini ingin dibuat berbeda.</span></span>
                </label>
                <?php endif; ?>
                <p style="margin-top:12px"><button type="submit">Simpan Alur</button>
                   <a class="btn secondary" href="?r=skp">Batal</a></p>
            </form>

            <div class="panel" style="margin-top:14px;border:1px solid #ddd6fe;background:#f5f3ff">
                <h3 style="margin-top:0;color:#5b21b6">Penanggung Jawab Permintaan Revisi</h3>
                <p class="help" style="margin-top:0">Dokumen yang <strong>sudah disetujui tetapi belum ditandatangani client</strong>
                   masih bisa diperbaiki &mdash; PIC mengajukan revisi, dan jabatan di bawah ini yang memutuskan.
                   Bila disetujui, dokumen terbuka kembali untuk PIC dengan <strong>nomor yang sama</strong>, lalu menempuh
                   alur persetujuan dari awal lagi. Dokumen yang sudah ditandatangani tidak bisa direvisi.</p>
                <form method="post" action="?r=approval_flow_save" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="doc_type" value="<?= h($jenis) ?>">
                    <input type="hidden" name="hanya_revisi" value="1">
                    <div>
                        <label style="font-size:12px;font-weight:700;display:block;margin-bottom:3px">Jabatan pemutus revisi</label>
                        <select name="revisi_role">
                            <option value="">&mdash; ikut tahap pertama alur persetujuan &mdash;</option>
                            <?php foreach ($jabatan as $j): ?>
                            <option value="<?= h($j) ?>" <?= ($revisi['role_name'] ?? '') === $j ? 'selected' : '' ?>><?= h($j) ?></option>
                            <?php endforeach; ?>
                            <?php if (($revisi['role_name'] ?? '') !== '' && !in_array($revisi['role_name'], $jabatan, true)): ?>
                            <option value="<?= h($revisi['role_name']) ?>" selected><?= h($revisi['role_name']) ?> &mdash; sudah tidak ada di Master PIC aktif</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:12px;font-weight:700;display:block;margin-bottom:3px">Khusus orang <span class="muted" style="font-weight:400">(opsional)</span></label>
                        <select name="revisi_pic">
                            <option value="">semua yang berjabatan itu</option>
                            <?php foreach ($orang as $jn => $list): foreach ($list as $o): ?>
                            <option value="<?= h($o['name']) ?>" <?= ($revisi['pic_name'] ?? '') === $o['name'] ? 'selected' : '' ?>><?= h($o['name']) ?> &mdash; <?= h($jn) ?></option>
                            <?php endforeach; endforeach; ?>
                        </select>
                    </div>
                    <label style="display:flex;gap:7px;align-items:center;font-size:12.5px;cursor:pointer">
                        <input type="checkbox" name="semua_jenis" value="1" checked>
                        Berlaku untuk semua jenis dokumen
                    </label>
                    <?php if ($banyakProp): ?>
                    <label style="display:flex;gap:7px;align-items:center;font-size:12.5px;cursor:pointer">
                        <input type="checkbox" name="semua_properti" value="1" <?= $lintasRev ? 'checked' : '' ?>>
                        Berlaku untuk semua properti
                    </label>
                    <?php endif; ?>
                    <button type="submit">Simpan Pemutus Revisi</button>
                </form>
            </div>

            <div class="panel" style="margin-top:14px;background:#f8fafc">
                <h3 style="margin-top:0">Cara kerjanya</h3>
                <ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.7">
                    <li>Sales menekan <strong>Submit untuk Approval</strong> &rarr; dokumen masuk ke <strong>tahap 1</strong>.</li>
                    <li>Pemegang jabatan tahap 1 menekan <strong>Paraf &amp; Teruskan</strong>. <strong>Nomor dokumen belum terbit</strong> di tahap ini.</li>
                    <li>Dokumen naik ke tahap berikutnya, dan seterusnya.</li>
                    <li>Pada <strong>tahap terakhir</strong> barulah tombolnya berbunyi <strong>Setujui</strong> &mdash; saat itu nomor dokumen terbit, nilai dikunci, dan transaksinya masuk laporan.</li>
                    <li><strong>Ditolak di tahap mana pun</strong> &rarr; dokumen kembali ke sales dan harus menempuh alur dari tahap 1 lagi.</li>
                    <li>Atasan (jabatan di tahap yang lebih tinggi) boleh memparaf tahap di bawahnya bila yang bersangkutan berhalangan &mdash; tercatat sebagai &ldquo;mewakili&rdquo; di jejak persetujuan.</li>
                    <li><strong>Kosongkan seluruh tahap</strong> untuk kembali ke cara lama: satu langkah, langsung ke pemegang izin approval.</li>
                    <li><strong>Revisi</strong> hanya untuk dokumen yang sudah disetujui dan <strong>belum ditandatangani client</strong>. Nomor dokumennya tidak berubah; nomor revisinya bertambah, dan tautan tanda tangan lama dimatikan.</li>
                </ul>
            </div>
            <?php endif; ?>
        </div>

        <script>
        (function () {
            var tabel = document.getElementById('alur-tabel');
            if (!tabel) return;
            var ringkas = document.getElementById('alur-ringkas');
            function nomori() {
                var n = 0;
                tabel.querySelectorAll('tbody tr').forEach(function (tr) {
                    tr.querySelector('.urut').textContent = String(++n);
                });
                var urut = [];
                tabel.querySelectorAll('tbody tr').forEach(function (tr) {
                    var s = tr.querySelector('select[name^="flow_role"]');
                    var l = tr.querySelector('input[name^="flow_label"]');
                    if (s && s.value) urut.push((l && l.value.trim()) || s.value);
                });
                ringkas.innerHTML = urut.length
                    ? 'Alurnya: <b>Sales submit</b> &rarr; <b>' + urut.join('</b> &rarr; <b>') + '</b> &rarr; nomor dokumen terbit.'
                    : '<span class="muted">Belum ada tahap &mdash; dokumen langsung ke pemegang izin approval, seperti sebelumnya.</span>';
            }
            tabel.addEventListener('change', nomori);
            tabel.addEventListener('input', nomori);
            tabel.addEventListener('click', function (e) {
                if (!e.target.classList.contains('alur-hapus')) return;
                var rows = tabel.querySelectorAll('tbody tr');
                if (rows.length > 1) e.target.closest('tr').remove();
                else e.target.closest('tr').querySelectorAll('select,input').forEach(function (i) { i.value = ''; });
                nomori();
            });
            document.getElementById('alur-tambah').addEventListener('click', function () {
                var tr = tabel.querySelector('tbody tr').cloneNode(true);
                tr.querySelectorAll('select,input').forEach(function (i) { i.value = ''; });
                tabel.querySelector('tbody').appendChild(tr);
                nomori();
            });
            nomori();
        })();
        </script>
        <?php
    });
}

function approval_flow_save(PDO $pdo): void
{
    require_permission('manage_users');
    verify_csrf();
    $pid   = current_property_id();
    $jenis = in_array(post('doc_type'), ['skp', 'sks', 'fu'], true) ? post('doc_type') : 'skp';
    $uname = clara_pelaku();
    $sasaranJenis = post('semua_jenis') === '1' ? array_keys(_af_jenis()) : [$jenis];
    $cakupanJenis = count($sasaranJenis) > 1 ? 'SKP, SKS Gudang, dan Form Utilities' : _af_jenis()[$jenis];

    // Formulir pemutus revisi dikirim terpisah — jangan sampai menyentuh
    // rantai persetujuan (yang field-nya tidak ikut terkirim) dan menghapusnya.
    if (post('hanya_revisi') === '1') {
        $rRole = trim((string) post('revisi_role'));
        $rPic  = trim((string) post('revisi_pic'));
        if ($rRole !== '' && !in_array($rRole, _af_jabatan($pdo, $pid), true)) {
            flash('Jabatan "' . $rRole . '" tidak ada di Master PIC aktif properti ini. Pengaturan revisi tidak disimpan.');
            redirect_to('approval_flow', ['doc_type' => $jenis]);
        }
        $sasaranProp = post('semua_properti') === '1' ? _af_properti() : [$pid];
        $hapus = $pdo->prepare("DELETE FROM skp_revision_flow WHERE property_id = ?
                                 AND (doc_type = ? OR ((doc_type IS NULL OR doc_type = '') AND ? = 'skp'))");
        $tulis = $pdo->prepare('INSERT INTO skp_revision_flow (property_id, doc_type, role_name, pic_name, is_active, created_by)
                                VALUES (?,?,?,?,1,?)');
        foreach ($sasaranProp as $q) foreach ($sasaranJenis as $j) {
            $hapus->execute([$q, $j, $j]);
            if ($rRole !== '') {
                $tulis->execute([$q, $j, $rRole, $rPic !== '' ? $rPic : null, $uname]);
            }
        }
        audit($pdo, 'update', 'skp_revision_flow', $jenis, [
            'jabatan'  => $rRole ?: '(ikut tahap pertama)',
            'orang'    => $rPic ?: null,
            'properti' => $sasaranProp,
            'dokumen'  => $sasaranJenis,
        ]);
        $cakupan = ' Berlaku untuk ' . $cakupanJenis . (count($sasaranProp) > 1 ? ' di ' . count($sasaranProp) . ' properti.' : '.');
        flash(($rRole !== ''
            ? 'Permintaan revisi akan diputuskan oleh ' . $rRole . ($rPic !== '' ? ' (' . $rPic . ')' : '') . '.'
            : 'Permintaan revisi mengikuti tahap pertama alur persetujuan.') . $cakupan);
        redirect_to('approval_flow', ['doc_type' => $jenis]);
    }

    $peran = (array) ($_POST['flow_role'] ?? []);
    $label = (array) ($_POST['flow_label'] ?? []);
    $orang = (array) ($_POST['flow_pic'] ?? []);

    // Jabatan harus benar-benar ada di Master PIC properti ini — nama bebas dari
    // POST tidak boleh masuk, karena tidak akan pernah cocok dengan siapa pun
    // lalu dokumen tersangkut selamanya.
    $sah = _af_jabatan($pdo, $pid);
    // Lingkupnya ikut _af_jabatan(): seluruh properti yang boleh diakses. Kalau
    // dibatasi properti ini saja, nama yang baru saja dipilih dari dropdown
    // (mis. Asst. Manager yang terdaftar di mal sebelah) ditolak diam-diam dan
    // tahapnya tersimpan tanpa penguncian orang yang dimaksud.
    $idsProp = _af_properti();
    $sahOrang = $pdo->prepare("SELECT name FROM master_pic
                                WHERE property_id IN (" . implode(',', array_fill(0, count($idsProp), '?')) . ")
                                  AND status = 'active'");
    $sahOrang->execute($idsProp);
    $sahOrang = $sahOrang->fetchAll(PDO::FETCH_COLUMN) ?: [];

    $tahap = [];
    $ditolak = [];
    foreach ($peran as $i => $r) {
        $r = trim((string) $r);
        if ($r === '') continue;
        // Jabatan yang sudah tidak ada di Master PIC TETAP disimpan — membuangnya
        // justru menghapus tahap yang masih dipakai. Yang perlu dilakukan adalah
        // memperingatkan, dan halaman ini sudah menampilkan "tidak ada yang bisa
        // memparaf tahap ini" di baris bersangkutan.
        if (!in_array($r, $sah, true)) $ditolak[] = $r;
        $pc = trim((string) ($orang[$i] ?? ''));
        if ($pc !== '' && !in_array($pc, $sahOrang, true)) $pc = '';
        $tahap[] = [
            'role'  => $r,
            'label' => trim((string) ($label[$i] ?? '')) ?: $r,
            'pic'   => $pc ?: null,
        ];
    }
    if ($ditolak) {
        flash('Perhatian: jabatan ' . implode(', ', array_unique($ditolak)) . ' tidak ada lagi di Master PIC aktif properti ini. Tahapnya tetap disimpan, tetapi belum ada yang bisa memparafnya — perbaiki di Master PIC atau ganti jabatannya.');
    }

    // Satu alur boleh diberlakukan ke beberapa properti sekaligus. Casual
    // Leasing e-Walk & Pentacity dijalankan tim yang sama, jadi mengatur alur
    // yang identik dua kali hanya menambah peluang keduanya jadi berbeda tanpa
    // disengaja. Tiap properti tetap diperiksa & diperbarui sendiri-sendiri.
    $sasaranProp = post('semua_properti') === '1' ? _af_properti() : [$pid];

    // Yang menentukan dokumen berjalan harus diulang adalah JABATAN dan
    // urutannya. Mengganti orangnya saja tidak: paraf yang sudah masuk diberikan
    // oleh pemegang jabatan yang benar pada waktunya, dan dokumen yang masih
    // menunggu di tahap itu otomatis menunggu orang yang baru.
    $urutan = fn(array $rows): string => implode('|', array_map(fn($r) => (string) ($r['role_name'] ?? $r['role']), $rows));

    $pdo->beginTransaction();
    try {
        $hapus = $pdo->prepare("DELETE FROM skp_approval_flow WHERE property_id = ?
                                 AND (doc_type = ? OR ((doc_type IS NULL OR doc_type = '') AND ? = 'skp'))");
        $ins = $pdo->prepare('INSERT INTO skp_approval_flow
                              (property_id, step_no, role_name, label, pic_name, doc_type, is_active, created_by)
                              VALUES (?,?,?,?,?,?,1,?)');
        $diulang = 0;
        foreach ($sasaranProp as $q) foreach ($sasaranJenis as $j) {
            // Diperiksa per properti dan per jenis dokumen: masing-masing bisa
            // berangkat dari keadaan yang berbeda.
            $berubah = $urutan(_af_alur($pdo, $q, $j)) !== $urutan($tahap);

            $hapus->execute([$q, $j, $j]);
            foreach ($tahap as $i => $t) {
                $ins->execute([$q, $i + 1, $t['role'], $t['label'], $t['pic'], $j, $uname]);
            }
            if (!$berubah) continue;

            // Dokumen yang sedang di tengah rantai LAMA dikembalikan ke tahap 1.
            // approval_level hanya menghitung BERAPA tahap yang sudah lewat,
            // bukan jabatan mana — kalau urutannya berubah, "sudah 1 tahap" bisa
            // berarti jabatan yang sama sekali berbeda, dan paraf orang lain
            // jadi salah alamat. Mengulang dari awal lebih sedikit ruginya
            // daripada dokumen yang terlihat sudah diperiksa padahal belum.
            $sasaran = $pdo->prepare("SELECT id FROM skp_documents
                                        WHERE property_id = ? AND status = 'submitted' AND deleted_at IS NULL
                                          AND approval_level > 0 AND doc_type = ?");
            $sasaran->execute([$q, $j]);
            $sasaran = $sasaran->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if ($sasaran) {
                $pdo->prepare('UPDATE skp_documents SET approval_level = 0 WHERE id IN ('
                    . implode(',', array_fill(0, count($sasaran), '?')) . ')')->execute($sasaran);
                // Penanda putaran: tanpa ini, paraf dari urutan LAMA ikut
                // dibekukan ke snapshot dan tercetak di surat yang diserahkan ke
                // client, seolah memeriksa dokumen dengan alur yang sekarang.
                foreach ($sasaran as $sid) {
                    ApprovalLine::record($pdo, $q, (int) $sid, 0, null, 'ulang',
                        'Alur approval diubah — pemeriksaan diulang dari tahap 1');
                }
            }
            $diulang += count($sasaran);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    audit($pdo, 'update', 'skp_approval_flow', $jenis, [
        'tahap'    => array_map(fn($t) => $t['role'] . ($t['pic'] ? ' / ' . $t['pic'] : ''), $tahap),
        'properti' => $sasaranProp,
        'dokumen'  => $sasaranJenis,
    ]);
    $cakupan = ' Berlaku untuk ' . $cakupanJenis . (count($sasaranProp) > 1 ? ' di ' . count($sasaranProp) . ' properti.' : '.');
    flash(($tahap
        ? 'Alur approval disimpan: ' . _af_teks(array_map(fn($t) => ['role_name' => $t['role'], 'pic_name' => $t['pic']], $tahap)) . '.'
        : 'Alur approval dikosongkan — dokumen kembali langsung ke pemegang izin approval.')
        . $cakupan
        . ($diulang > 0 ? ' ' . $diulang . ' dokumen yang sedang berjalan dikembalikan ke tahap 1 karena urutannya berubah.' : ''));
    redirect_to('approval_flow', ['doc_type' => $jenis]);
}
