<?php
/**
 * Mengubah harga sewa SATU dokumen beserta nilai yang ikut bergantung padanya:
 * transaksinya (atau penawarannya, kalau transaksinya belum terbit), salinan
 * nilai di dokumennya, dan income tiap bulannya. Contoh surat ikut berubah
 * sendiri karena membaca angka yang sama.
 *
 *   php scripts/ubah_harga_sewa.php --cari="nama client" --mulai=2027-01-14 \
 *       --bulan=19710000 --akhir=11444508              # melihat dulu
 *   ... --terapkan                                     # menyimpan
 *
 *   --bulan   harga sewa sebulan
 *   --akhir   nominal bulan terakhir yang tidak penuh. Tanpa ini, sisa harinya
 *             dihitung dibagi 30.
 *   --skp=ID  memilih dokumennya kalau yang cocok lebih dari satu
 *
 * Dokumen yang sudah ditandatangani client tidak diubah. Yang sudah disetujui
 * dibuka kembali sebagai revisi, karena yang disetujui adalah harga lamanya.
 * Aman dijalankan ulang: yang nilainya sudah sama dilewati.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';
require_once $root . '/app/AllocationService.php';
require_once $root . '/app/ApprovalLine.php';

$arg      = getopt('', ['cari:', 'mulai:', 'bulan:', 'akhir:', 'skp:', 'terapkan']);
$cari     = trim((string) ($arg['cari'] ?? ''));
$mulai    = trim((string) ($arg['mulai'] ?? ''));
$bulan    = (float) preg_replace('/\D/', '', (string) ($arg['bulan'] ?? ''));
$akhir    = isset($arg['akhir']) ? (float) preg_replace('/\D/', '', (string) $arg['akhir']) : null;
$pilih    = (int) ($arg['skp'] ?? 0);
$terapkan = array_key_exists('terapkan', $arg);

$rp      = fn($n): string => 'Rp ' . number_format((float) $n, 0, ',', '.');
$berhenti = function (string $pesan): never { echo "\n" . $pesan . "\n\nTidak ada yang diubah.\n"; exit(1); };

if ($bulan <= 0 || ($cari === '' && !$pilih)) {
    $berhenti('Isi --bulan dan --cari (atau --skp). Contohnya ada di awal berkas ini.');
}
if ($mulai !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $mulai)) $berhenti('--mulai ditulis TTTT-BB-HH, misalnya 2027-01-14.');

$pdo = Database::connect();

// ── Dokumennya ──────────────────────────────────────────────────────────────
$isi    = [];
$syarat = ['s.deleted_at IS NULL', "s.doc_type = 'skp'", '(t.id IS NULL OR t.deleted_at IS NULL)', '(t.id IS NOT NULL OR o.id IS NOT NULL)'];
if ($pilih) { $syarat[] = 's.id = ?'; $isi[] = $pilih; }
if ($cari !== '') $syarat[] = cari_sql($cari, ['c.brand_name', 'c.company_name'], $isi);
$ambil = function (array $syarat, array $isi) use ($pdo): array {
    $q = $pdo->prepare(
        'SELECT s.id, s.property_id, s.skp_no, s.status, s.approval_level, s.revisi_ke, s.transaction_id, s.offer_id,
                t.id AS trx_id, o.id AS sp_id, c.brand_name, c.company_name,
                COALESCE(t.start_date, o.start_date) AS a, COALESCE(t.end_date, o.end_date) AS b,
                COALESCE(t.master_code, o.master_code) AS unit, COALESCE(t.pic_name, o.pic_name) AS pic
           FROM skp_documents s
           LEFT JOIN transactions t ON t.id = s.transaction_id AND t.property_id = s.property_id
           LEFT JOIN offers o ON t.id IS NULL AND o.id = s.offer_id AND o.property_id = s.property_id AND o.deleted_at IS NULL
           LEFT JOIN master_clients c ON c.id = COALESCE(t.client_id, o.client_id)
          WHERE ' . implode(' AND ', $syarat) . ' ORDER BY s.id DESC LIMIT 20'
    );
    $q->execute($isi);
    return $q->fetchAll(PDO::FETCH_ASSOC);
};

$status = ['draft' => 'draft', 'submitted' => 'menunggu persetujuan', 'rejected' => 'dikembalikan', 'approved' => 'disetujui, menunggu tanda tangan client', 'signed' => 'sudah ditandatangani client'];
$baris  = fn(array $d): string => 'SKP #' . $d['id'] . ($d['skp_no'] ? ' (' . $d['skp_no'] . ')' : '') . ' · ' . ((int) $d['property_id'] === 1 ? 'e-Walk' : 'Pentacity')
        . ' · ' . klien_teks($d['brand_name'], $d['company_name']) . ' · ' . unit_nama($d['unit'], (int) $d['property_id'])
        . ' · ' . periode_teks($d['a'], $d['b']) . ' · ' . ($d['pic'] ?: '-') . ' · ' . ($status[$d['status']] ?? $d['status']);
$ketemu = $mulai === '' ? $ambil($syarat, $isi) : $ambil([...$syarat, 'COALESCE(t.start_date, o.start_date) = ?'], [...$isi, $mulai]);
if (!$ketemu) {
    echo "\nTidak ada SKP yang cocok dengan " . trim($cari . ($mulai !== '' ? ' mulai ' . $mulai : '') . ($pilih ? ' #' . $pilih : '')) . ".\n";
    $lain = $mulai === '' ? [] : $ambil($syarat, $isi);
    if ($lain) echo "SKP client itu dengan tanggal lain:\n";
    foreach ($lain as $d) echo '  ' . $baris($d) . "\n";
    $berhenti('Periksa lagi nama client dan tanggal mulainya.');
}
if (count($ketemu) > 1) {
    echo "\nYang cocok lebih dari satu:\n";
    foreach ($ketemu as $d) echo '  ' . $baris($d) . "\n";
    $berhenti('Pilih salah satu dengan menambahkan --skp=NOMOR.');
}
$dok   = $ketemu[0];
$pid   = (int) $dok['property_id'];
$trxId = (int) $dok['trx_id'];
echo "\n" . $baris($dok) . "\n";

// ── Harga barunya ───────────────────────────────────────────────────────────
$st = $pdo->prepare($trxId ? 'SELECT * FROM transactions WHERE id = ?' : 'SELECT * FROM offers WHERE id = ?');
$st->execute([$trxId ?: (int) $dok['sp_id']]);
$lama = $st->fetch(PDO::FETCH_ASSOC);
$nilaiLama = $trxId ? (float) ($lama['final_amount'] ?: $lama['total_calculated']) : (float) ($lama['total_calculated'] ?: $lama['override_amount']);

[$penuh, $ekor] = clara_lama_bulan(new DateTimeImmutable((string) $dok['a']), new DateTimeImmutable((string) $dok['b']));
if ($penuh < 1) $berhenti('Sewanya kurang dari sebulan, jadi harga per bulan tidak bisa dipakai. Ubah lewat formulirnya.');
if ($akhir !== null && !$ekor) $berhenti('Masa sewanya pas ' . $penuh . ' bulan, jadi --akhir tidak dipakai.');
foreach (['transaction_id' => $trxId, 'offer_id' => (int) $dok['offer_id']] as $kolom => $nomor) {
    if (!$nomor) continue;
    $n = $pdo->prepare('SELECT COUNT(*) FROM price_steps WHERE ' . $kolom . ' = ?');
    $n->execute([$nomor]);
    if ((int) $n->fetchColumn()) $berhenti('Harganya bertahap (ada jadwal harga). Ubah lewat jadwal harganya.');
}
if ($trxId && (int) ($lama['bundle_id'] ?? 0)) $berhenti('Dokumennya paket beberapa lokasi. Ubah harga tiap lokasinya lewat formulir.');

$baru = array_merge($lama, ['module' => 'cl', 'pricing_type' => 'monthly', 'unit_rate' => $bulan, 'contract_months' => null, 'quantity' => 1, 'prorata_kalender' => 0]);
$hitungan = clara_nilai_sewa($baru);
$total    = $akhir !== null ? $penuh * $bulan + $akhir : $hitungan;
$rinci    = clara_sewa_per_periode('monthly', $bulan, (float) ($lama['area_sqm'] ?? 0), $total, (string) $dok['a'], (string) $dok['b']);
if ($ekor && empty($rinci['baris'])) {
    $berhenti('Nominal bulan terakhir ' . $rp($akhir) . ' untuk ' . $ekor . ' hari tidak sesuai harga sebulannya, jadi suratnya tidak bisa merinci. Periksa lagi angkanya.');
}

echo '  Nilai sekarang : ' . $rp($nilaiLama) . "\n";
echo '  Nilai baru     : ' . $rp($total) . "\n";
if ($ekor) foreach ($rinci['baris'] as $r) {
    echo '     ' . clara_rentang_panjang($r['dari'], $r['sampai']) . ($r['hari'] === $ekor && $r === end($rinci['baris']) ? ', prorate ' . $r['hari'] . ' hari' : '') . ' : ' . $rp($r['nilai']) . "\n";
} else echo '     ' . $penuh . ' bulan × ' . $rp($bulan) . "\n";

$sama = abs($nilaiLama - $total) < 1 && abs((float) $lama['unit_rate'] - $bulan) < 1 && $lama['pricing_type'] === 'monthly';
if ($sama) { echo "\nNilainya sudah sesuai, tidak ada yang perlu diubah.\n"; exit(0); }
if ($dok['status'] === 'signed') {
    $berhenti('Dokumen ini sudah ditandatangani client dengan harga lama, jadi tidak diubah. Buat SKP baru dengan harga barunya.');
}
$bagi = $trxId ? AllocationService::picSplits($pdo, $trxId) : [];
if ($bagi) echo "  Income-nya dibagi ke beberapa PIC. Sesuaikan pembagiannya di formulir setelah ini.\n";

$ulang = $dok['status'] === 'submitted' && (int) $dok['approval_level'] > 0;
$buka  = $dok['status'] === 'approved';
if ($ulang) echo "  Paraf yang sudah masuk diulang, karena yang diparaf harga lamanya.\n";
if ($buka)  echo "  Dokumennya dibuka kembali sebagai revisi dengan nomor yang sama, dan perlu disetujui lagi.\n";
if (!$terapkan) { echo "\nBelum ada yang diubah. Tambahkan --terapkan untuk menyimpan.\n"; exit(0); }

// ── Menyimpan ───────────────────────────────────────────────────────────────
$nego   = abs($total - $hitungan) >= 1 ? $total : null;
$alasan = 'Harga sewa berubah dari ' . $rp($nilaiLama) . ' menjadi ' . $rp($total);
$pdo->beginTransaction();
try {
    if ($trxId) {
        [$hitung, $tulis, $final] = clara_nilai_trx($baru, (float) $nego);
        $pdo->prepare('UPDATE transactions SET pricing_type = ?, unit_rate = ?, contract_months = NULL, total_calculated = ?, override_amount = ?, final_amount = ?, updated_at = NOW() WHERE id = ?')
            ->execute(['monthly', $bulan, $hitung, $tulis, $final, $trxId]);
        // Nominal per bulan yang pernah ditentukan sendiri menurut harga lamanya
        // akan menimpa harga baru saat income-nya dibangun, jadi dilepas.
        $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ?')->execute([$trxId]);
        $st->execute([$trxId]);
        $trx = $st->fetch(PDO::FETCH_ASSOC);
        // Income baru terhitung setelah client menandatangani. Transaksi yang
        // lebih tua dari aturan itu sudah ada di laporan, jadi ikut diperbarui.
        if (ttd_wajib_untuk($pdo, (string) $trx['created_at'])) {
            $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ?')->execute([$trxId]);
        } else {
            if ($trx['billing_method'] !== 'spread') $trx['recognition_period'] = $trx['period_key'];
            AllocationService::saveAllocations($pdo, $trxId, $trx);
        }
    } else {
        $pdo->prepare('UPDATE offers SET pricing_type = ?, unit_rate = ?, contract_months = NULL, monthly_amount = ?, total_calculated = ?, override_amount = ? WHERE id = ?')
            ->execute(['monthly', $bulan, $bulan, $total, $nego, (int) $dok['sp_id']]);
    }
    $pdo->prepare('UPDATE skp_documents SET unit_rate = ?, total_amount = ? WHERE id = ?')->execute([$bulan, $total, (int) $dok['id']]);
    if ($ulang) {
        $pdo->prepare('UPDATE skp_documents SET approval_level = 0 WHERE id = ?')->execute([(int) $dok['id']]);
        ApprovalLine::record($pdo, $pid, (int) $dok['id'], 0, null, 'ulang', $alasan, true);
    }
    if ($buka) {
        $ke = (int) $dok['revisi_ke'] + 1;
        $pdo->prepare("UPDATE skp_documents SET status = 'draft', approval_level = 0, revisi_ke = ?, sign_token = NULL, sign_token_expires_at = NULL, reject_note = ? WHERE id = ?")
            ->execute([$ke, 'REVISI #' . $ke . ': ' . $alasan, (int) $dok['id']]);
        $pdo->prepare("UPDATE skp_revision_requests SET status = 'approved', decided_at = NOW(), decision_note = ? WHERE skp_id = ? AND status = 'pending'")
            ->execute([$alasan, (int) $dok['id']]);
        ApprovalLine::record($pdo, $pid, (int) $dok['id'], 0, null, 'revisi', $alasan, true);
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $berhenti('GAGAL: ' . $e->getMessage());
}
audit($pdo, 'update', $trxId ? 'transactions' : 'offers', (string) ($trxId ?: $dok['sp_id']),
    ['pricing_type' => 'monthly', 'unit_rate' => $bulan, 'nilai' => $total, 'skp' => (int) $dok['id'], 'lewat' => 'ubah_harga_sewa.php'],
    ['pricing_type' => $lama['pricing_type'], 'unit_rate' => $lama['unit_rate'], 'nilai' => $nilaiLama]);

// ── Dibaca ulang dari basis data ────────────────────────────────────────────
$st->execute([$trxId ?: (int) $dok['sp_id']]);
$kini = $st->fetch(PDO::FETCH_ASSOC);
$q    = $pdo->prepare('SELECT total_amount, status FROM skp_documents WHERE id = ?');
$q->execute([(int) $dok['id']]);
$surat = $q->fetch(PDO::FETCH_ASSOC);
echo "\nTERSIMPAN\n";
echo '  ' . ($trxId ? 'Transaksi #' . $trxId : 'Penawaran #' . $dok['sp_id']) . ' : ' . $rp($trxId ? $kini['final_amount'] : $kini['total_calculated']) . "\n";
echo '  SKP #' . $dok['id'] . ' : ' . $rp($surat['total_amount']) . ', ' . ($status[$surat['status']] ?? $surat['status']) . "\n";
if ($trxId && $kini['billing_method'] === 'spread') {
    echo "  Income per bulan:\n";
    foreach (AllocationService::siklusSewa($kini, (float) $kini['final_amount']) as $a) echo '     ' . $a['period_key'] . ' : ' . $rp($a['amount']) . "\n";
} elseif ($trxId) {
    echo '  Income seluruhnya di ' . $kini['period_key'] . "\n";
}
if ($trxId) {
    $n = $pdo->prepare('SELECT COUNT(*) FROM transaction_allocations WHERE transaction_id = ?');
    $n->execute([$trxId]);
    echo (int) $n->fetchColumn() ? "  Sudah masuk laporan.\n" : "  Masuk laporan setelah client menandatangani.\n";
}
