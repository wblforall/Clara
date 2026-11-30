<?php
/**
 * Memecah satu komponen Penawaran Paket menjadi beberapa baris — pada dokumen
 * SKP yang SUDAH TERLANJUR disetujui.
 *
 * Latar: komponen paket hidup di offer_items, dan dari situ menurun ke mana-mana
 * — nilai & luas penawaran, total dokumen, salinan beku (snapshot_json) yang
 * dicetak jadi surat, transaksi tiap komponen, pembagian income per komponen,
 * dan alokasi bulanannya. Mengubahnya dengan satu UPDATE di satu tabel akan
 * membuat enam tempat itu saling bertentangan tanpa ada yang memberi tahu.
 * Skrip ini menyentuh semuanya sekaligus, dalam satu transaksi database.
 *
 * YANG DIPAKAI MENGHITUNG ULANG adalah fungsi aplikasinya sendiri
 * (_skp_komponen_paket, _skp_amounts), bukan rumus salinan — supaya angka yang
 * tercetak sesudah ini identik dengan kalau dokumennya disetujui ulang.
 *
 * Tanpa --terapkan tidak ada satu baris pun yang diubah.
 *
 * Pakai:
 *   php scripts/ubah_komponen_paket.php --doc=456
 *   php scripts/ubah_komponen_paket.php --doc=456 --komponen=GF-011 --jadi=2 \
 *       --luas=16 --nilai=14560000 --pic-baru="Sita" --terapkan
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';
require_once $root . '/app/AllocationService.php';
require_once $root . '/app/ApprovalLine.php';
require_once $root . '/app/pages/skp_modules.php';
require_once $root . '/app/pages/skp.php';

$arg = getopt('', ['doc:', 'komponen:', 'jadi:', 'luas:', 'nilai:', 'pic-baru:', 'terapkan']);
$terapkan = array_key_exists('terapkan', $arg);
$docId    = (int) ($arg['doc'] ?? 0);
if ($docId <= 0) { fwrite(STDERR, "Sebutkan dokumennya: --doc=456\n"); exit(2); }

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$rp = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');

$q = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ?');
$q->execute([$docId]);
$skp = $q->fetch();
if (!$skp)                              { fwrite(STDERR, "Dokumen $docId tidak ada.\n"); exit(2); }
if (($skp['doc_type'] ?? '') !== 'skp') { fwrite(STDERR, "Dokumen $docId bukan SKP Exhibition.\n"); exit(2); }
$pid     = (int) $skp['property_id'];
$offerId = (int) ($skp['offer_id'] ?? 0);
if ($offerId <= 0) { fwrite(STDERR, "Dokumen $docId tidak lahir dari Surat Penawaran.\n"); exit(2); }

$oq = $pdo->prepare('SELECT * FROM offers WHERE id = ? AND property_id = ?');
$oq->execute([$offerId, $pid]);
$offer = $oq->fetch();
if (!$offer)                   { fwrite(STDERR, "Penawaran $offerId tidak ada.\n"); exit(2); }
if (empty($offer['is_bundle'])) { fwrite(STDERR, "Penawaran {$offer['offer_no']} bukan Penawaran Paket.\n"); exit(2); }

$iq = $pdo->prepare('SELECT * FROM offer_items WHERE offer_id = ? ORDER BY sort_order, id');
$iq->execute([$offerId]);
$items = $iq->fetchAll();

$pq = $pdo->prepare('SELECT offer_item_id, pic_name FROM skp_item_pic WHERE skp_id = ?');
$pq->execute([$docId]);
$picPeta = $pq->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

$tq = $pdo->prepare('SELECT * FROM transactions
                      WHERE property_id = ? AND deleted_at IS NULL AND (skp_id = ? OR bundle_id = ?)
                      ORDER BY id');
$tq->execute([$pid, $docId, $offerId]);
$trxs = $tq->fetchAll();

$tampilkan = function (array $daftar, array $peta) use ($rp) {
    $luas = 0.0; $nilai = 0.0; $perPic = [];
    foreach ($daftar as $it) {
        $luas  += (float) $it['area_sqm'];
        $nilai += (float) $it['total_amount'];
        // Baris yang belum tersimpan berkunci teks ("baru-1"), yang sudah
        // tersimpan berkunci angka — keduanya dicari apa adanya.
        $nm = (string) ($peta[$it['id']] ?? '(ikut PIC dokumen)');
        $perPic[$nm] = ($perPic[$nm] ?? 0) + (float) $it['total_amount'];
        printf("    %-9s %-18s %6s m²  %16s   %s\n", $it['master_code'], $it['name_snapshot'],
            rtrim(rtrim(number_format((float) $it['area_sqm'], 2, ',', ''), '0'), ','),
            $rp($it['total_amount']), $nm);
    }
    printf("    %-9s %-18s %6s m²  %16s\n", 'TOTAL', '',
        rtrim(rtrim(number_format($luas, 2, ',', ''), '0'), ','), $rp($nilai));
    foreach ($perPic as $nm => $n) printf("      income → %-12s %s\n", $nm, $rp($n));
    return ['luas' => $luas, 'nilai' => $nilai];
};

echo "\nSKP #{$skp['id']}  " . ($skp['skp_no'] ?: '(nomor belum terbit)') . "  status \"{$skp['status']}\"\n";
echo "Penawaran {$offer['offer_no']}" . (!empty($offer['signed_at']) ? " (diteken client {$offer['signed_at']})" : '') . "\n";
echo str_repeat('=', 88) . "\n  SEKARANG\n";
$lama = $tampilkan($items, $picPeta);
printf("  Transaksi komponen yang sudah terbit: %d\n", count($trxs));
$adaAlokasi = false;
if ($trxs) {
    $cek = $pdo->prepare('SELECT COUNT(*) FROM transaction_allocations WHERE transaction_id IN ('
          . implode(',', array_fill(0, count($trxs), '?')) . ')');
    $cek->execute(array_map(fn($t) => (int) $t['id'], $trxs));
    $adaAlokasi = (int) $cek->fetchColumn() > 0;
    echo '  Alokasi bulanan: ' . ($adaAlokasi ? 'SUDAH terbentuk (client sudah teken)' : 'belum (menunggu tanda tangan client)') . "\n";
}
echo "\n";

$kode  = trim((string) ($arg['komponen'] ?? ''));
$jadi  = (int) ($arg['jadi'] ?? 0);
$luas  = (float) preg_replace('/[^0-9.]/', '', (string) ($arg['luas'] ?? ''));
$nilai = (float) preg_replace('/\D/', '', (string) ($arg['nilai'] ?? ''));
$picBaru = trim((string) ($arg['pic-baru'] ?? ''));

if ($kode === '') {
    echo "  Sebutkan komponen yang mau dipecah, mis.:\n";
    echo "    php scripts/ubah_komponen_paket.php --doc=$docId --komponen=GF-011 --jadi=2 \\\n";
    echo "        --luas=16 --nilai=14560000 --pic-baru=\"Sita\"\n\n";
    exit(0);
}
$cocok = array_values(array_filter($items, fn($it) => strcasecmp((string) $it['master_code'], $kode) === 0));
if (count($cocok) !== 1) {
    fwrite(STDERR, 'BERHENTI: komponen "' . $kode . '" ketemu ' . count($cocok) . " baris; skrip ini hanya\n"
                 . "menangani komponen yang masih satu baris.\n");
    exit(2);
}
if ($jadi < 2 || $luas <= 0 || $nilai <= 0) {
    fwrite(STDERR, "Isi semuanya: --jadi=2 --luas=16 --nilai=14560000\n"); exit(2);
}
if ($picBaru !== '') {
    $cp = $pdo->prepare("SELECT COUNT(*) FROM master_pic WHERE property_id = ? AND name = ? AND status = 'active'");
    $cp->execute([$pid, $picBaru]);
    if ((int) $cp->fetchColumn() === 0) {
        fwrite(STDERR, "BERHENTI: PIC \"$picBaru\" tidak ada / tidak aktif di properti ini.\n"); exit(2);
    }
}

$asal = $cocok[0];
$baruItems = [];
foreach ($items as $it) {
    if ((int) $it['id'] === (int) $asal['id']) {
        for ($k = 0; $k < $jadi; $k++) {
            $b = $it;
            if ($k > 0) $b['id'] = 'baru-' . $k;
            $b['area_sqm'] = $luas; $b['total_amount'] = $nilai; $b['monthly_amount'] = $nilai;
            $baruItems[] = $b;
        }
    } else $baruItems[] = $it;
}
$petaBaru = $picPeta;
for ($k = 1; $k < $jadi; $k++) $petaBaru['baru-' . $k] = $picBaru !== '' ? $picBaru : ($picPeta[(int) $asal['id']] ?? '');

echo "  SESUDAH\n";
$baru = $tampilkan($baruItems, $petaBaru);
printf("\n  Nilai paket : %s  →  %s   (%s%s)\n", $rp($lama['nilai']), $rp($baru['nilai']),
    $baru['nilai'] >= $lama['nilai'] ? '+' : '', $rp($baru['nilai'] - $lama['nilai']));
printf("  Luas paket  : %s m²  →  %s m²\n\n",
    rtrim(rtrim(number_format($lama['luas'], 2, ',', ''), '0'), ','),
    rtrim(rtrim(number_format($baru['luas'], 2, ',', ''), '0'), ','));

if (!empty($offer['signed_at']) && abs($baru['nilai'] - $lama['nilai']) > 0.5) {
    echo "  PERHATIAN: penawaran ini SUDAH DITEKEN client pada nilai " . $rp($lama['nilai']) . ".\n"
       . "  Sesudah perubahan, surat penawaran & SKP akan menyebut " . $rp($baru['nilai']) . " —\n"
       . "  berbeda dari yang ditandatangani. Pastikan client memang sudah menyetujuinya.\n\n";
}

if (!$terapkan) { echo "  SIMULASI — belum ada yang diubah. Tambahkan --terapkan untuk menyimpan.\n\n"; exit(1); }

// ── Menulis ────────────────────────────────────────────────────────────────
$pdo->beginTransaction();
try {
    $pelaku = 'cli';
    // 1. Komponen penawaran
    $pdo->prepare('UPDATE offer_items SET area_sqm = ?, monthly_amount = ?, total_amount = ? WHERE id = ?')
        ->execute([$luas, $nilai, $nilai, (int) $asal['id']]);
    $idBaru = [];
    $ins = $pdo->prepare('INSERT INTO offer_items (offer_id, segment, master_code, name_snapshot, pricing_type,
                             unit_rate, area_sqm, slots, monthly_amount, dp_amount, deposit_amount, total_amount, sort_order)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    for ($k = 1; $k < $jadi; $k++) {
        $ins->execute([$offerId, $asal['segment'], $asal['master_code'], $asal['name_snapshot'], $asal['pricing_type'],
                       $asal['unit_rate'], $luas, $asal['slots'], $nilai, 0, 0, $nilai, (int) $asal['sort_order']]);
        $idBaru[] = (int) $pdo->lastInsertId();
    }
    // Urutan dirapikan supaya baris pecahan berdampingan dengan induknya.
    $rq = $pdo->prepare('SELECT id FROM offer_items WHERE offer_id = ? ORDER BY sort_order, id');
    $rq->execute([$offerId]);
    $urut = $pdo->prepare('UPDATE offer_items SET sort_order = ? WHERE id = ?');
    foreach ($rq->fetchAll(PDO::FETCH_COLUMN) as $i => $iid) $urut->execute([$i, (int) $iid]);

    // 2. Nilai penawaran
    $pdo->prepare('UPDATE offers SET total_calculated = ?, override_amount = CASE WHEN override_amount IS NULL
                      THEN NULL ELSE ? END, updated_at = NOW(), updated_by = ? WHERE id = ?')
        ->execute([$baru['nilai'], $baru['nilai'], $pelaku, $offerId]);

    // 3. Income per komponen untuk baris yang baru
    if ($idBaru) {
        $pn = $picBaru !== '' ? $picBaru : (string) ($picPeta[(int) $asal['id']] ?? '');
        if ($pn !== '') {
            $ip = $pdo->prepare('INSERT INTO skp_item_pic (property_id, skp_id, offer_item_id, pic_name, created_by)
                                 VALUES (?,?,?,?,?)');
            foreach ($idBaru as $iid) $ip->execute([$pid, $docId, $iid, $pn, $pelaku]);
        }
    }

    // 4. Nilai dokumen
    $pdo->prepare('UPDATE skp_documents SET total_amount = ?, updated_at = NOW(), updated_by = ? WHERE id = ?')
        ->execute([$baru['nilai'], $pelaku, $docId]);

    // 5. Salinan beku (snapshot) — yang DICETAK jadi surat. Dihitung ulang
    //    dengan fungsi aplikasinya sendiri, bukan rumus salinan.
    if (trim((string) ($skp['snapshot_json'] ?? '')) !== '') {
        $snap = json_decode((string) $skp['snapshot_json'], true) ?: [];
        $src  = _skp_source_from_offer($pdo, $offerId, $pid);
        if ($src) {
            $pq2 = $pdo->prepare('SELECT offer_item_id, pic_name FROM skp_item_pic WHERE skp_id = ?');
            $pq2->execute([$docId]);
            $peta2 = $pq2->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
            $komp  = _skp_komponen_paket($pdo, $offerId, $pid);
            $snap['bundle_items'] = array_map(fn($k) => [
                'segment' => $k['segment'], 'master_code' => $k['kode'], 'name' => $k['nama'],
                'lantai'  => $k['lantai'], 'luas' => (float) $k['luas'], 'total' => (float) $k['nilai'],
                'pic'     => $peta2[(int) ($k['id'] ?? 0)] ?? (($src['pic_name'] ?? '') ?: null),
            ], $komp);
            $snap['area']     = array_sum(array_map(fn($k) => (float) $k['luas'], $komp));
            $snap['location'] = 'Paket — ' . count($komp) . ' lokasi';
            $listrikSkp = skp_listrik($skp, (string) $src['start_date'], (string) $src['end_date']);
            $snap['amounts'] = _skp_amounts(
                $baru['nilai'] + $listrikSkp, (float) $src['unit_rate'], (float) $skp['deposit_amount'],
                $listrikSkp, !empty($skp['deposit_paid']), !empty($skp['ppn_flag']),
                !empty($skp['sc_flag']) ? (float) $skp['sc_monthly'] : 0.0,
                _skp_bulan($src['start_date'] ?? null, $src['end_date'] ?? null),
                !empty($skp['diskon_aktif']) ? (float) $skp['tarif_publish'] : 0.0,
                !empty($skp['diskon_aktif']),
                clara_pengali_harga($src));
            $pdo->prepare('UPDATE skp_documents SET snapshot_json = ? WHERE id = ?')
                ->execute([json_encode($snap, JSON_UNESCAPED_UNICODE), $docId]);
        }
    }

    // 6. Transaksi tiap komponen
    $dibuat = 0; $diubah = 0;
    if ($trxs) {
        $src = $src ?? _skp_source_from_offer($pdo, $offerId, $pid);
        // Yang sudah ada: disamakan nilainya.
        $upd = $pdo->prepare('UPDATE transactions SET area_sqm = ?, total_calculated = ?, override_amount = ?,
                                 final_amount = ?, updated_at = NOW(), updated_by = ? WHERE id = ?');
        foreach ($trxs as $t) {
            if ((int) ($t['offer_item_id'] ?? 0) !== (int) $asal['id']) continue;
            $upd->execute([$luas, $nilai, $nilai, $nilai, $pelaku, (int) $t['id']]);
            $diubah++;
        }
        // Yang baru: dibuat dengan pembuat yang sama dengan jalur persetujuan.
        foreach ($idBaru as $iid) {
            $gi = $pdo->prepare('SELECT * FROM offer_items WHERE id = ?');
            $gi->execute([$iid]);
            $it = $gi->fetch();
            $it['pic_name'] = $picBaru !== '' ? $picBaru : (string) ($picPeta[(int) $asal['id']] ?? '');
            $tid = _skp_create_transaction($pdo, $skp, $src, $pid, $it);
            $pdo->prepare('UPDATE transactions SET bundle_id = ?, offer_item_id = ?, skp_id = ? WHERE id = ?')
                ->execute([$offerId, $iid, $docId, $tid]);
            $dibuat++;
        }
        // Alokasi hanya dibangun ulang bila memang sudah ada (client sudah teken).
        if ($adaAlokasi) {
            $all = $pdo->prepare('SELECT * FROM transactions WHERE property_id = ? AND deleted_at IS NULL
                                    AND (skp_id = ? OR bundle_id = ?)');
            $all->execute([$pid, $docId, $offerId]);
            foreach ($all->fetchAll() as $t) AllocationService::saveAllocations($pdo, (int) $t['id'], $t);
        }
    }

    audit($pdo, 'ubah_komponen_paket', 'skp_documents', (string) $docId,
        ['komponen' => $kode, 'jadi' => $jadi, 'luas' => $luas, 'nilai' => $nilai,
         'nilai_paket' => $baru['nilai'], 'pic_baru' => $picBaru,
         'transaksi_dibuat' => $dibuat, 'transaksi_diubah' => $diubah], 
        ['nilai_paket' => $lama['nilai'], 'luas_paket' => $lama['luas']], 'skp');
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "GAGAL — tidak ada yang tersimpan: " . $e->getMessage() . "\n");
    exit(1);
}

// ── Dibaca ULANG dari basis data ───────────────────────────────────────────
$iq->execute([$offerId]);  $items2 = $iq->fetchAll();
$pq->execute([$docId]);    $peta3  = $pq->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
echo "  TERSIMPAN — dibaca ulang dari database:\n";
$cek = $tampilkan($items2, $peta3);
$q->execute([$docId]); $s2 = $q->fetch();
$oq->execute([$offerId, $pid]); $o2 = $oq->fetch();
printf("\n  Nilai dokumen   : %s\n  Nilai penawaran : %s\n", $rp($s2['total_amount']), $rp($o2['total_calculated']));
$tq->execute([$pid, $docId, $offerId]);
printf("  Transaksi       : %d komponen\n", count($tq->fetchAll()));
$sn = json_decode((string) $s2['snapshot_json'], true) ?: [];
if ($sn) printf("  Surat (snapshot): %d komponen · %s m² · %s\n",
    count($sn['bundle_items'] ?? []), rtrim(rtrim(number_format((float) ($sn['area'] ?? 0), 2, ',', ''), '0'), ','),
    $rp($sn['amounts']['grand_total'] ?? 0));
echo "\n";
