<?php
/**
 * Memeriksa kenapa bagian "Jadwal Pembayaran" belum muncul di sebuah dokumen.
 *
 * Tidak mengubah apa pun. Yang diperiksa, berurutan seperti yang dibaca surat:
 *   1. kolom jadwal_bayar sudah ada (migrasi 119 sudah jalan)
 *   2. centang "Cetak Jadwal Pembayaran" menyala
 *   3. bentuk rincian dokumen (ringkas / per bulan)
 *   4. periode dibayar di muka
 *   5. masa sewanya cukup panjang untuk punya jadwal
 *
 * Bisa sekaligus MENYALAKAN centangnya dari sini — berguna bila formulirnya
 * sedang terkunci (dokumen menunggu paraf), sehingga kotak centangnya abu-abu
 * dan tidak bisa dipakai.
 *
 * Pakai:
 *   php scripts/periksa_jadwal_bayar.php --doc=606
 *   php scripts/periksa_jadwal_bayar.php --doc=606 --nyalakan
 *   php scripts/periksa_jadwal_bayar.php --doc=606 --matikan
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/app/env.php';
require_once $root . '/app/Database.php';
require_once $root . '/app/helpers.php';
require_once $root . '/app/pages/skp.php';

$arg      = getopt('', ['doc:', 'nyalakan', 'matikan', 'periode:']);
$docId    = (int) ($arg['doc'] ?? 0);
$nyalakan = array_key_exists('nyalakan', $arg);
$matikan  = array_key_exists('matikan', $arg);
$periode  = (int) ($arg['periode'] ?? 0);
if ($nyalakan && $matikan) { fwrite(STDERR, "Pilih salah satu: --nyalakan atau --matikan.\n"); exit(2); }
if ($docId <= 0) { fwrite(STDERR, "Sebutkan dokumennya: --doc=606\n"); exit(2); }

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$adaKolom = (bool) $pdo->query("SHOW COLUMNS FROM `skp_documents` LIKE 'jadwal_bayar'")->fetchColumn();
echo '1. Kolom jadwal_bayar (migrasi 119) : ' . ($adaKolom ? 'ADA' : 'BELUM ADA') . "\n";
if (!$adaKolom) {
    echo "\n   Jalankan dulu:  php db_migrate.php\n";
    exit(1);
}

$st = $pdo->prepare('SELECT id, skp_no, doc_type, status, rincian_gaya, dp_periode, jadwal_bayar,
                            start_date, end_date, transaction_id, offer_id, snapshot_json
                       FROM skp_documents WHERE id = ? LIMIT 1');
$st->execute([$docId]);
$dok = $st->fetch();
if (!$dok) { fwrite(STDERR, "Dokumen $docId tidak ditemukan.\n"); exit(1); }

$gaya   = ((string) ($dok['rincian_gaya'] ?? '')) === 'bulanan' ? 'bulanan' : 'ringkas';
$centang = !empty($dok['jadwal_bayar']);
$dp      = (int) ($dok['dp_periode'] ?? 0);

/* Masa sewa dibaca dari dokumennya sendiri bila ada, selebihnya dari
   transaksi/penawaran sumbernya — persis seperti yang dipakai surat. */
$mulai = (string) ($dok['start_date'] ?? '');
$akhir = (string) ($dok['end_date'] ?? '');
if ($mulai === '' || $akhir === '') {
    if (!empty($dok['transaction_id'])) {
        $s2 = $pdo->prepare('SELECT start_date, end_date FROM transactions WHERE id = ?');
        $s2->execute([(int) $dok['transaction_id']]);
    } else {
        $s2 = $pdo->prepare('SELECT start_date, end_date FROM offers WHERE id = ?');
        $s2->execute([(int) ($dok['offer_id'] ?? 0)]);
    }
    $r2 = $s2->fetch() ?: [];
    $mulai = $mulai ?: (string) ($r2['start_date'] ?? '');
    $akhir = $akhir ?: (string) ($r2['end_date'] ?? '');
}
$bulan = ($mulai !== '' && $akhir !== '') ? max(1, _skp_bulan($mulai, $akhir)) : 1;

echo '   Dokumen ' . $docId . ' — ' . (($dok['skp_no'] ?? '') ?: '(belum bernomor)')
   . ' — status ' . $dok['status'] . "\n";
echo '2. Centang "Cetak Jadwal Pembayaran" : ' . ($centang ? 'MENYALA' : 'MATI') . "\n";
echo '3. Bentuk rincian                    : ' . $gaya . "\n";
echo '4. Periode dibayar di muka           : ' . ($dp > 0 ? $dp . ' periode' : '0 (tidak dicetak)') . "\n";
echo '5. Masa sewa                         : ' . ($mulai ?: '?') . ' s/d ' . ($akhir ?: '?')
   . ' (' . $bulan . " bulan)\n";

/* Keputusan yang sama persis dengan skp_print_body.php. */
$dpPakai = max(0, min($bulan, $dp));
if ($dpPakai <= 0 && $gaya !== 'bulanan' && $centang) $dpPakai = min(2, $bulan);
$tampil  = $dpPakai > 0 && ($gaya === 'bulanan' || $centang);

echo "\nHasil: jadwal " . ($tampil ? 'DICETAK dengan ' . $dpPakai . ' periode di muka.' : 'TIDAK dicetak.') . "\n";

if (!$tampil) {
    if (!$centang && $gaya !== 'bulanan') {
        echo "  Sebabnya: centang \"Cetak Jadwal Pembayaran\" masih mati.\n"
           . "  Buka formulir dokumen ini, centang, lalu SIMPAN.\n";
    } elseif ($bulan < 1) {
        echo "  Sebabnya: masa sewanya belum terisi.\n";
    } else {
        echo "  Sebabnya: periode dibayar di muka 0 pada bentuk per bulan.\n";
    }
}

/* Surat yang SUDAH terbit dicetak dari salinan bekunya — kolom di atas tidak
   dibaca lagi. Dikatakan terus terang daripada diam-diam tidak berubah. */
$snap = json_decode((string) ($dok['snapshot_json'] ?? ''), true);
$beku = is_array($snap) && $snap;
if ($beku) {
    echo "\nPERHATIAN: dokumen ini sudah punya salinan beku (sudah terbit).\n"
       . "  Cetakannya memakai salinan itu: jadwal_bayar di salinan = "
       . (int) ($snap['jadwal_bayar'] ?? 0) . ", dp_periode = " . (int) ($snap['dp_periode'] ?? 0) . ".\n"
       . "  Centang di formulir tidak mengubah surat yang sudah terbit — dokumen\n"
       . "  harus direvisi dan disetujui ulang.\n";
}

if (!$nyalakan && !$matikan) {
    if (!$tampil) echo "\nBisa dinyalakan dari sini: php scripts/periksa_jadwal_bayar.php --doc=$docId --nyalakan\n";
    exit(0);
}

/* Menyalakan dari sini dipakai bila formulirnya terkunci. Periodenya diisi
   sekalian supaya hasilnya tidak bergantung pada angka lama yang mungkin 0.
   Mematikan JUGA menolkan periodenya: pada bentuk Per bulan, jadwal terbit
   karena periodenya > 0 — centangnya saja tidak cukup, dan dokumen yang
   dikira sudah dimatikan tetap mencetak jadwalnya. */
$dpBaru = $matikan ? 0 : ($periode > 0 ? min($bulan, $periode) : max($dp, min(2, $bulan)));
$pdo->prepare('UPDATE skp_documents SET jadwal_bayar = ?, dp_periode = ? WHERE id = ?')
    ->execute([$matikan ? 0 : 1, $dpBaru, $docId]);

/* Dibaca ulang dari basis data — bukan dari variabel di memori — supaya yang
   dilaporkan benar-benar yang tersimpan. */
$ul = $pdo->prepare('SELECT jadwal_bayar, dp_periode FROM skp_documents WHERE id = ?');
$ul->execute([$docId]);
$cek = $ul->fetch() ?: [];
echo "\nTERSIMPAN — dibaca ulang: centang = " . (int) ($cek['jadwal_bayar'] ?? 0)
   . ', periode = ' . (int) ($cek['dp_periode'] ?? 0) . "\n";
echo $beku
    ? "Surat ini sudah terbit, jadi cetakannya belum ikut berubah — revisi & setujui ulang dulu.\n"
    : "Buka pratinjau suratnya lagi dengan Cmd+Shift+R.\n";
