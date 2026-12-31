<?php
// ─── SKP — Surat Konfirmasi Pameran ──────────────────────────────────────────
// Dokumen konfirmasi untuk transaksi Exhibition yang sudah deal.
// Alur: sales buat (draft) → submit → manager approve (No. SKP terbit + snapshot)
//       → cetak/PDF. Lihat [[project-skp]] / migration 013.

require_once __DIR__ . '/skp_modules.php';
// Dimuat di tingkat berkas, bukan di dalam fungsi: require_once di dalam satu
// fungsi hanya jalan bila fungsi ITU dipanggil, sehingga fungsi lain di berkas
// yang sama bisa fatal "Class ApprovalLine not found". Berkasnya hanya berisi
// definisi kelas, tanpa efek samping, jadi aman dimuat selalu.
require_once dirname(__DIR__) . '/ApprovalLine.php';

/** Ketentuan/Note baku dokumen SKP/SKS (sumber tunggal: cetakan & halaman TTD). */
function skp_terms(): array
{
    return [
        'Jika penyewa melakukan pengunduran jadwal dari tanggal masa sewa yang tertulis di kontrak '
            . 'maka akan dikenakan biaya Rp ' . biaya_pengunduran_rp() . ',- di luar total harga sewa pameran.',
        'Batas pengunduran jadwal pameran maksimal 1 bulan dari masa sewa yang tertulis di kontrak awal.',
        'Apabila melebihi batas pengunduran pameran maka pameran dianggap batal dan biaya yang telah dibayarkan penyewa tidak dapat ditarik kembali.',
        'Data peserta pameran (pribadi / perusahaan) harus sesuai dengan yang diberikan kepada pihak Manajemen Mall. Apabila kontrak, invoice dan faktur pajak telah terbit maka data tidak dapat dirubah dengan alasan apapun (kecuali kesalahan penginputan data dari pihak manajemen e-Walk dan Pentacity Mall Balikpapan).',
        'Apabila terdapat perubahan data untuk pameran selanjutnya, peserta pameran wajib memberitahukan perubahan data tersebut kepada pihak manajemen e-Walk dan Pentacity Mall Balikpapan.',
        'Surat Pemesanan ini bersifat mengikat para pihak sebelum dan sesudah diterbitkannya Kontrak Kerjasama.',
        'Wajib mengikuti jam operasional e-Walk dan Pentacity Mall Balikpapan : Hari Senin s.d Minggu — Jam 10.00 s.d 22.00 WITA.',
        'Jam Operasional Mall adalah 10.00 WITA s.d 22.00 WITA yang artinya jam 10.00 WITA tenant sudah diwajibkan beroperasi (bukan persiapan) dan jam 22.00 WITA tenant baru diperbolehkan untuk bersiap-siap menutup toko. Setiap pelanggaran dikenakan denda sebesar Rp 250.000,-. Denda wajib dibayarkan tenant secara tunai pada setiap akhir bulan berjalan (jatuh tempo tidak berlaku bagi tenant yang masa sewanya kurang dari 30 hari kalender).',
    ];
}

/** Map key properti → kode singkat untuk Nomor SKP. */
function _skp_prop_code(string $key): string
{
    return match ($key) {
        'ewalk'     => 'EW',
        'pentacity' => 'PC',
        default     => strtoupper(substr($key, 0, 2)),
    };
}

/** Ambil data transaksi + client + kontak + unit untuk prefill / snapshot. */
function _skp_source(PDO $pdo, int $trxId, int $pid): ?array
{
    $stmt = $pdo->prepare(
        "SELECT t.*, c.company_name, c.brand_name, c.npwp, c.ktp AS client_ktp, c.siup, c.address, c.business_type,
                ct.name cp_name, ct.phone cp_phone,
                COALESCE(u.location_name, g.name, CONCAT_WS(' - ', m.media_type, m.location, NULLIF(m.point, ''))) AS location_name,
                COALESCE(u.floor, g.location, m.location) AS floor,
                COALESCE(u.area_sqm, g.area_sqm) AS unit_area
         FROM transactions t
         LEFT JOIN master_clients c ON c.id = t.client_id
         LEFT JOIN master_client_contacts ct ON ct.id = t.contact_id
         LEFT JOIN master_cl_units u ON u.code = t.master_code AND u.property_id = t.property_id
         LEFT JOIN master_gudang   g ON g.code = t.master_code AND g.property_id = t.property_id
         LEFT JOIN master_media    m ON m.code = t.master_code AND m.property_id = t.property_id
         WHERE t.id = ? AND t.property_id = ? AND t.deleted_at IS NULL"
    );
    $stmt->execute([$trxId, $pid]);
    return $stmt->fetch() ?: null;
}

/** Ambil data dari Surat Penawaran (DEAL) untuk konfirmasi — shape sama dgn _skp_source. */
function _skp_source_from_offer(PDO $pdo, int $offerId, int $pid): ?array
{
    $stmt = $pdo->prepare(
        // Nilai penawaran bisa tersimpan di total hitungannya ATAU di nilai
        // kesepakatan (override) — mis. harga nego yang diketik sendiri, yang
        // membuat total_calculated tetap 0. Dibaca keduanya, kalau tidak
        // seluruh Rincian Pembayaran di dokumennya tercetak Rp 0.
        "SELECT o.*, o.keterangan AS content_note,
                COALESCE(NULLIF(o.total_calculated,0), NULLIF(o.override_amount,0)) AS final_amount,
                c.company_name, c.brand_name, c.npwp, c.ktp AS client_ktp, c.siup, c.address, c.business_type,
                ct.name cp_name, ct.phone cp_phone,
                COALESCE(u.location_name, g.name, CONCAT_WS(' - ', m.media_type, m.location, NULLIF(m.point, ''))) AS location_name,
                COALESCE(u.floor, g.location, m.location) AS floor,
                COALESCE(u.area_sqm, g.area_sqm) AS unit_area
         FROM offers o
         LEFT JOIN master_clients c ON c.id = o.client_id
         LEFT JOIN master_client_contacts ct ON ct.id = o.contact_id
         LEFT JOIN master_gudang   g ON g.code = o.master_code AND g.property_id = o.property_id
         LEFT JOIN master_media    m ON m.code = o.master_code AND m.property_id = o.property_id
         LEFT JOIN master_cl_units u ON u.code = o.master_code AND u.property_id = o.property_id
         WHERE o.id = ? AND o.property_id = ? AND o.status = 'deal' AND o.deleted_at IS NULL"
    );
    $stmt->execute([$offerId, $pid]);
    $o = $stmt->fetch();
    if (!$o) return null;
    $o['renewal_status'] = null;
    // Lewat skp_doc_type() supaya Media menjadi 'fu', bukan ikut jatuh ke 'sks'.
    $o['doc_type'] = skp_doc_type((string) $o['module']);
    // Biaya listrik yang dicentang di penawaran dibawa sebagai KOMPONEN
    // TERSENDIRI, tidak dilebur ke nilai transaksi.
    //
    // Dulu nilainya dijumlahkan ke final_amount, dan final_amount itulah yang
    // jadi income bulanan — sehingga listrik ikut terhitung sebagai pendapatan
    // sewa. Padahal listrik adalah biaya yang ditalangi, bukan income: halaman
    // Tagihan pun menyebutnya "tidak termasuk nilai transaksi". Surat dan
    // tagihan ke client tidak berubah karena keduanya menambahkan listrik
    // kembali sebagai baris sendiri.
    if (!function_exists('offer_listrik')) require_once __DIR__ . '/offers.php';
    $o['electricity'] = offer_listrik($o);
    return $o;
}

/**
 * Biaya listrik yang dicatat pada dokumen ini sendiri (dipakai SKP perpanjangan
 * & dokumen mandiri yang tidak lewat Surat Penawaran).
 * Kosong = tidak menagih listrik.
 */
function skp_listrik(array $skp, string $start = '', string $end = '', int $lokasi = 1): float
{
    if (empty($skp['electricity_flag'])) return 0.0;
    $manual = (float) ($skp['electricity_amount'] ?? 0);
    if ($manual > 0) return round($manual, 2);
    return round((float) ($skp['electricity_monthly'] ?? 0) * skp_listrik_satuan($skp, $start, $end, $lokasi), 2);
}

/**
 * Jumlah satuan listrik: pilihan sendiri, atau 30 hari = 1 satuan (dibulatkan).
 *
 * Pada dokumen PAKET listrik dikenakan PER LOKASI, jadi hitungan otomatisnya
 * dikalikan jumlah booth-nya — surat tiga booth yang menagih listrik satu booth
 * kurang dua pertiga (SKP Tsabitha: Rp 150.000 dari Rp 450.000).
 *
 * Perkalian itu HANYA untuk mode otomatis. Satuan yang dipilih sendiri dipakai
 * apa adanya, begitu pula Total yang diketik sendiri (ditangani skp_listrik),
 * sebab kedua isian itu memang sudah dipakai sales untuk menyebut jumlah booth
 * — mengalikannya lagi akan menagih dua sampai tiga kali lipat.
 */
function skp_listrik_satuan(array $skp, string $start = '', string $end = '', int $lokasi = 1): int
{
    $pilih = (int) ($skp['electricity_units'] ?? 0);
    if ($pilih > 0) return $pilih;
    $hari  = _skp_days($start ?: null, $end ?: null);
    $bulan = $hari > 0 ? max(1, (int) round($hari / 30)) : 1;
    return $bulan * max(1, $lokasi);
}

/**
 * Pengali lokasi yang BENAR-BENAR terpakai pada biaya listrik dokumen ini.
 * Dipakai surat untuk menerangkan angkanya ("3 lokasi × Rp 150.000"), dan harus
 * 1 bila sales sudah menyebut sendiri jumlahnya — lihat skp_listrik_satuan().
 */
function _skp_listrik_kali(array $skp, int $lokasi): int
{
    if ((float) ($skp['electricity_amount'] ?? 0) > 0) return 1;
    if ((int) ($skp['electricity_units'] ?? 0) > 0) return 1;
    return max(1, $lokasi);
}

/**
 * Hitung rincian biaya. PPN sesuai PMK 131/2024: nilai × 11/12 × 12%.
 * $listrik = bagian biaya listrik yang SUDAH termasuk di dalam $total — dipakai
 * hanya untuk menampilkannya sebagai baris terpisah.
 */
/**
 * Tarif publish yang disimpan di dokumen SKP.
 *
 * Kotak tarif di form adalah tarif PUBLISH; tarif hasil nego diketik di kotak
 * diskon dan tarif itulah yang jadi unit_rate transaksinya. Kolom ini cuma
 * pembandingnya, dan hanya sah bila benar-benar lebih besar — kalau tidak,
 * diskonnya negatif dan dokumennya berbohong. Untuk SKP yang tarifnya tidak
 * bisa diubah (sumbernya Surat Penawaran), patokannya ikut dari penawaran itu.
 */
function _skp_tarif_publish_post(): float
{
    if (!post('diskon_aktif')) return 0.0;
    $publish = (float) (parse_rupiah((string) post('p_unit_rate', '0'))
             ?: parse_rupiah((string) post('s_unit_rate', '0'))
             ?: parse_rupiah((string) post('tarif_publish_src', '0')));
    $diskon  = (float) parse_rupiah((string) post('tarif_diskon', '0'));
    return ($publish > 0 && $diskon > 0 && $diskon < $publish) ? $publish : 0.0;
}

function _skp_amounts(float $total, float $ratePerM, float $deposit, float $listrik = 0.0, bool $depositLunas = false, bool $kenaPpn = true, float $scPerBulan = 0.0, int $scBulan = 1, float $tarifPublish = 0.0, bool $diskonAktif = false, float $pengaliStruktur = 0.0, bool $ppnKeBawah = false): array
{
    // PPN dihitung per komponen (sewa & listrik) supaya bisa dirinci; jumlahnya
    // dipakai sebagai PPN total agar penjumlahan di dokumen selalu pas.
    $sewa       = $total - $listrik;
    /* Pembulatan PPN mengikuti dokumennya (migrasi 117). Bawaannya ke angka
       terdekat seperti selama ini; dokumen yang dicentang "PPN dibulatkan ke
       bawah" memakai floor karena penyewanya menghitung begitu, dan selisih
       satu rupiah di nota tetap harus dijelaskan ke finance. */
    $bulatPpn   = $ppnKeBawah ? fn(float $v): float => floor($v) : fn(float $v): float => round($v);
    // Penyewa berharga bersih: PPN tidak dikenakan & barisnya tidak dicetak.
    $ppnSewa    = $kenaPpn ? $bulatPpn($sewa * 11 / 12 * 0.12) : 0.0;
    $ppnListrik = $kenaPpn ? $bulatPpn($listrik * 11 / 12 * 0.12) : 0.0;
    $ppn        = $ppnSewa + $ppnListrik;
    $afterPpn   = $total + $ppn;
    // Service Charge ditagih per bulan: PPN-nya dihitung per bulan lalu
    // dikalikan jumlah bulan, supaya angka di kertas persis bisa dijumlah ulang.
    $scBulan    = max(1, $scBulan);
    $scPpnBulan = $kenaPpn ? $bulatPpn($scPerBulan * 11 / 12 * 0.12) : 0.0;
    $scPerBulanPpn = $scPerBulan + $scPpnBulan;
    $scTotal    = $scPerBulan > 0 ? $scPerBulanPpn * $scBulan : 0.0;
    /*
     * Harga publish dihitung dari TARIF, bukan dari total.
     *
     * Pengalinya diambil dari nilai sewa yang memang tercetak di dokumen ini
     * (nilai sewa / tarif), sehingga harga publish memakai dasar yang sama
     * persis dengan harga akhirnya. Hasilnya tidak pernah ada sisa pembulatan,
     * dan tidak peduli jenis harganya harian atau bulanan, memakai override
     * atau tidak, prorata atau tidak.
     *
     * Dulu harga publish diketik sebagai TOTAL, dan itu keliru pada dokumen
     * yang menagih listrik: harga publish (sewa saja) dibandingkan dengan total
     * yang sudah memuat listrik. Contoh nyata tarif Rp 145.000 pengali 186 —
     * diskon tercetak 3,72% padahal dari tarifnya 12,12%, selisihnya persis
     * sebesar biaya listriknya.
     *
     * Diskon hanya berlaku pada SEWA. Listrik, service charge, dan deposit
     * ditagih apa adanya dan tidak ikut didiskon.
     */
    // Pengali dari STRUKTUR kontrak bila diketahui (luas x hari, slot x hari,
    // hari, atau jumlah bulan). Membaginya dengan tarif tersimpan selalu "pas",
    // tetapi runtuh pada dokumen yang nilainya di-override: tarif tersimpan
    // bukan lagi harga sebenarnya, dan baris diskon memakai pengali karangan.
    $pengali    = $pengaliStruktur > 0 ? $pengaliStruktur : ($ratePerM > 0 ? $sewa / $ratePerM : 0.0);
    // Tarif yang DIPAKAI pun diturunkan dari nilai sewanya, supaya tarif yang
    // tercetak selalu benar-benar menghasilkan totalnya.
    $tarifPakai = $pengali > 0 ? $sewa / $pengali : $ratePerM;
    $publishSah = $diskonAktif && $pengali > 0 && $tarifPakai > 0 && $tarifPublish > $tarifPakai;
    $publishRp  = $publishSah ? round($tarifPublish * $pengali) : 0.0;
    $diskonRp   = $publishSah ? round(($tarifPublish - $tarifPakai) * $pengali) : 0.0;
    return [
        'rate_m_day'  => $ratePerM,
        'kena_ppn'    => $kenaPpn ? 1 : 0,
        'publish_on'    => $publishSah ? 1 : 0,
        'tarif_publish' => $publishSah ? round($tarifPublish, 2) : 0.0,
        'tarif_pakai'   => $publishSah ? round($tarifPakai, 2) : 0.0,
        'publish'       => $publishRp,
        'diskon'        => $diskonRp,
        // Persennya dihitung dari TARIF, bukan dari rupiah — angkanya bulat dan
        // sama persis dengan yang dilihat sales saat menurunkan tarifnya.
        'diskon_pct'    => $publishSah ? round(($tarifPublish - $tarifPakai) / $tarifPublish * 100, 2) : 0.0,
        'sewa'        => $sewa,
        'listrik'     => $listrik,
        'ppn_sewa'    => $ppnSewa,
        'ppn_listrik' => $ppnListrik,
        'total'       => $total,
        'ppn'         => $ppn,
        'after_ppn'   => $afterPpn,
        'sc_bulanan'    => $scPerBulan,
        'sc_ppn_bulan'  => $scPpnBulan,
        'sc_total_bulan'=> $scPerBulanPpn,
        'sc_bulan'      => $scBulan,
        'sc_total'      => $scTotal,
        'deposit'      => $deposit,
        // Deposit yang sudah disetor di kontrak sebelumnya tetap dicetak sebagai
        // catatan, tapi tidak ditagih ulang → tidak masuk Grand Total.
        'deposit_paid' => $depositLunas ? 1 : 0,
        'grand_total'  => $afterPpn + $scTotal + ($depositLunas ? 0 : $deposit),
    ];
}

/**
 * Apakah client ini pernah menyetor deposit di dokumen SKP sebelumnya?
 * Dipakai untuk mencentang otomatis "sudah dibayarkan" pada perpanjangan.
 */
function _skp_deposit_pernah(PDO $pdo, int $clientId, int $kecuali = 0): bool
{
    if ($clientId <= 0) return false;
    // client_id di skp_documents hanya terisi untuk dokumen Gudang/Media,
    // jadi client-nya ditelusuri lewat transaksi / penawaran juga.
    $st = $pdo->prepare(
        "SELECT 1 FROM skp_documents s
           LEFT JOIN transactions t ON t.id = s.transaction_id
           LEFT JOIN offers o ON o.id = s.offer_id
          WHERE COALESCE(s.client_id, t.client_id, o.client_id) = ?
            AND s.id <> ? AND s.deposit_amount > 0 AND s.deleted_at IS NULL
            AND s.status IN ('approved','signed') LIMIT 1"
    );
    $st->execute([$clientId, $kecuali]);
    return (bool) $st->fetchColumn();
}

/**
 * Jumlah bulan sewa (siklus bulanan), minimal 1 — dasar perhitungan Service
 * Charge yang ditagih per bulan.
 */
function _skp_bulan(?string $a, ?string $b): int
{
    if (!$a || !$b) return 1;
    require_once dirname(__DIR__) . '/AllocationService.php';
    // Tanggal terbalik atau tak sah ditolak AllocationService dengan melempar
    // galat. Dokumen yang terlanjur tersimpan begitu harus tetap bisa DIBUKA —
    // kalau tidak, satu-satunya halaman yang bisa membetulkan tanggalnya justru
    // yang mati. Jumlah bulannya jatuh ke minimal 1, dan formulirnya sendiri
    // yang memberi tahu bahwa tanggalnya perlu diperbaiki.
    try {
        $n = (int) AllocationService::totalCalculated([
            'pricing_type' => 'monthly', 'unit_rate' => 1, 'quantity' => 1, 'slots' => 1,
            'area_sqm' => 0, 'start_date' => $a, 'end_date' => $b, 'contract_months' => null,
        ]);
    } catch (Throwable $e) {
        return 1;
    }
    return max(1, $n);
}

/** Tanggal 'Y-m-d' yang benar-benar sah (bukan '', bukan 0000-00-00). */
function _skp_tanggal_sah(?string $t): bool
{
    $t = trim((string) $t);
    if ($t === '') return false;
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $t);
    return $d instanceof DateTimeImmutable && $d->format('Y-m-d') === $t;
}

/** Masa sewa terbalik — tanggal selesai mendahului tanggal mulai. */
function _skp_masa_terbalik(?string $mulai, ?string $selesai): bool
{
    return _skp_tanggal_sah($mulai) && _skp_tanggal_sah($selesai) && $selesai < $mulai;
}

/** Selisih hari inklusif. */
function _skp_days(?string $a, ?string $b): int
{
    if (!$a || !$b) return 0;
    try { return (int)(new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days + 1; }
    catch (Exception $e) { return 0; }
}

// ─── Daftar SKP ──────────────────────────────────────────────────────────────
function skp_list_page(PDO $pdo): void
{
    require_permission('manage_skp');
    $pid    = current_property_id();
    $status = getv('status', '');
    // Dokumen yang sudah dihapus lewat Pengajuan Hapus Data tidak ditampilkan.
    // Barisnya tidak dibuang dari basis data — jejaknya tetap bisa dibuka dari
    // Riwayat di halaman pengajuan.
    $where  = ['s.property_id = ?', 's.deleted_at IS NULL']; $params = [$pid];
    if (!in_array($status, ['draft', 'submitted', 'approved', 'signed', 'rejected'], true)) $status = '';
    $module = getv('module', '');
    if (!in_array($module, ['cl', 'media', 'gudang'], true)) $module = '';
    if ($module) {
        // s.module (utf8mb4_bin) beda collation dengan t/o.module (utf8_general_ci),
        // jadi jangan di-COALESCE lalu dibandingkan — MySQL menolaknya
        // ("illegal mix of collations") dan daftarnya jadi kosong.
        //
        // Komponen penawaran ikut diperiksa (offer_items.segment). Dokumen dari
        // penawaran PAKET belum punya transaksi selama menunggu paraf, jadi
        // saringannya jatuh ke offers.module — dan dulu kolom itu berisi
        // 'bundle', nilai yang tidak cocok dengan modul mana pun. Dokumennya
        // lenyap dari daftar persis di tahap ia paling perlu terlihat.
        // Memeriksa komponennya membuat dokumen tetap muncul walau kolom
        // modulnya pernah terisi keliru, dan membuat paket campuran (mis.
        // Exhibition + Media) muncul di kedua saringan — memang isinya dua.
        $where[] = '(s.module = ? OR (s.module IS NULL AND (COALESCE(t.module, o.module) = ?
                     OR EXISTS (SELECT 1 FROM offer_items oi WHERE oi.offer_id = s.offer_id AND oi.segment = ?))))';
        $params[] = $module; $params[] = $module; $params[] = $module;
    }
    // Pencarian bebas: nomor dokumen, kode unit, atau nama client. Daftar
    // dokumen dipakai juga sebagai RIWAYAT — tanpa pencarian, mencari satu
    // kontrak lama berarti menyusuri halaman demi halaman.
    $q = trim((string) getv('q', ''));
    if ($q !== '') {
        // Kolom milik skp_documents bercollation utf8mb4_bin, sedangkan kolom
        // transaksi/penawaran utf8_general_ci, jadi tiap kolom dibandingkan
        // sendiri-sendiri (COALESCE lalu LIKE ditolak MySQL) dan yang
        // utf8mb4_bin diberi collation eksplisit.
        // Dokumen paket tidak punya master_code sendiri — kodenya ada di tiap
        // komponen, dicari lewat EXISTS.
        $where[] = cari_sql($q, [
            's.skp_no COLLATE utf8mb4_general_ci', unit_cari('s.master_code COLLATE utf8mb4_general_ci'),
            unit_cari('t.master_code'), unit_cari('o.master_code'), 'o.offer_no', 'k.company_name', 'k.brand_name',
            unit_cari('oq.master_code', 'EXISTS (SELECT 1 FROM offer_items oq WHERE oq.offer_id = s.offer_id AND {})'),
        ], $params);
    }

    // Pembatasan per-sales: SKP miliknya, yaitu yang PIC-nya dia (di dokumen,
    // di penawaran, atau di transaksi) ATAU yang ia buat sendiri. PIC transaksi
    // & PIC dokumen ikut dicek supaya dokumen tetap terlihat walau dibuatkan
    // admin/manager, dan supaya SKS/Form Utilities (tanpa penawaran) muncul.
    [$scopeSql, $scopeP] = current_sales_scope_sql(
        $pdo, $pid, ['s.pic_name', 'o.pic_name', 't.pic_name'], 's.created_by'
    );
    if ($scopeSql !== '') {
        $where[] = substr($scopeSql, 5);            // buang prefiks ' AND '
        $params  = array_merge($params, $scopeP);
    }
    // SKP bisa berasal dari penawaran (offer-first, transaksi belum terbit) ATAU
    // dari transaksi lama. LEFT JOIN keduanya + fallback datanya.
    $dari = ' FROM skp_documents s
         LEFT JOIN transactions t ON t.id = s.transaction_id
         LEFT JOIN offers o ON o.id = s.offer_id
         LEFT JOIN master_clients k ON k.id = COALESCE(s.client_id, t.client_id, o.client_id)
         WHERE ' . implode(' AND ', $where);

    // Dokumen yang menunggu tindakan orang yang sedang masuk. Dihitung dari
    // seluruh dokumen propertinya (bukan dari baris yang tersaring), supaya
    // angka di tab tetap benar walau sedang memfilter.
    // Antrean = dokumen yang menunggu paraf/persetujuan saya DITAMBAH permintaan
    // revisi yang menunggu keputusan saya. Keduanya sama-sama menahan dokumen.
    require_once dirname(__DIR__) . '/ApprovalLine.php';
    $antreanIds = array_values(array_unique(array_map('intval', array_merge(
        ApprovalLine::antreanSaya($pdo, $pid),
        ApprovalLine::antreanRevisiSaya($pdo, $pid)
    ))));
    $antreanN = count($antreanIds);
    $giliran  = getv('giliran') === '1';

    // Jumlah per tab ikut kata yang dicari, supaya terlihat bila yang dicari
    // ada di status lain.
    $cq = $pdo->prepare('SELECT s.status, COUNT(*) n' . $dari . ' GROUP BY s.status');
    $cq->execute($params);
    $jumlah = array_map('intval', $cq->fetchAll(PDO::FETCH_KEY_PAIR));
    if ($giliran) {
        // Kelayakan bertindak bergantung jabatan & tahap, jadi daftarnya
        // ditentukan ApprovalLine; SQL tinggal mengambil barisnya.
        $dari .= ' AND s.id IN (' . (implode(',', $antreanIds) ?: '0') . ')';
        $gq = $pdo->prepare('SELECT COUNT(*)' . $dari);
        $gq->execute($params);
        $total = (int) $gq->fetchColumn();
    } else {
        $total = $status !== '' ? ($jumlah[$status] ?? 0) : array_sum($jumlah);
        if ($status !== '') { $dari .= ' AND s.status = ?'; $params[] = $status; }
    }
    $per  = 25;
    $nHal = max(1, (int) ceil($total / $per));
    $hal  = min($nHal, max(1, (int) getv('page', 1)));
    $stmt = $pdo->prepare(
        'SELECT s.*, ' . draft_income_sql('s') . ',
                -- Dokumen Gudang/Media berdiri sendiri: kode unit, periode &
                -- client-nya tersimpan di dokumen itu sendiri, bukan di
                -- transaksi/penawaran (yang memang belum terbit).
                COALESCE(s.master_code, t.master_code, o.master_code) master_code,
                -- Dokumen dari penawaran PAKET tidak punya satu kode unit:
                -- kodenya ada di tiap komponen. Tanpa dua kolom ini, kolom Kode
                -- di daftar tampil kosong dan dokumennya tidak bisa dikenali.
                (SELECT COUNT(*) FROM offer_items oi1 WHERE oi1.offer_id = s.offer_id) paket_n,
                (SELECT GROUP_CONCAT(oi2.master_code ORDER BY oi2.sort_order, oi2.id SEPARATOR \' · \')
                   FROM offer_items oi2 WHERE oi2.offer_id = s.offer_id) paket_kode,
                COALESCE(s.start_date, t.start_date, o.start_date)    start_date,
                COALESCE(s.end_date, t.end_date, o.end_date)          end_date,
                COALESCE(s.module, t.module, o.module)                module,
                k.company_name, k.brand_name,
                -- PIC EFEKTIF, bukan sekadar kolom dokumennya. Dokumen Gudang/
                -- Media yang dibuat DARI transaksi yang sudah ada tidak mengisi
                -- skp_documents.pic_name sama sekali — PIC-nya tinggal di
                -- transaksinya, dan surat pun mencetaknya dari sana. Membaca
                -- kolom dokumennya saja membuat dokumen yang PIC-nya baik-baik
                -- saja tertuduh kosong.
                COALESCE(NULLIF(s.pic_name,\'\'), NULLIF(t.pic_name,\'\'), NULLIF(o.pic_name,\'\')) pic_efektif
' . $dari . ' ORDER BY s.id DESC LIMIT ' . $per . ' OFFSET ' . (($hal - 1) * $per)
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Dokumen yang sudah disetujui tetapi belum ditandatangani: nilainya belum
    // dihitung di mana pun. Dihitung lintas saringan (bukan dari $rows) supaya
    // angkanya tetap benar walau daftarnya sedang disaring.
    $tungguTtd = ['n' => 0, 'nilai' => 0.0, 'lama' => 0];
    try {
        $tq = $pdo->prepare("SELECT COUNT(*) n,
                                    COALESCE(SUM(" . clara_nilai_dokumen_sql() . "),0) nilai,
                                    COALESCE(SUM(s.approved_at < DATE_SUB(NOW(), INTERVAL 14 DAY)),0) lama
                               FROM skp_documents s
                               LEFT JOIN transactions t ON t.id = s.transaction_id
                               LEFT JOIN offers o ON o.id = s.offer_id
                              WHERE s.property_id = ? AND s.deleted_at IS NULL
                                AND s.status = 'approved' AND s.signed_at IS NULL");
        $tq->execute([$pid]);
        $tungguTtd = $tq->fetch() ?: $tungguTtd;
    } catch (Throwable $e) { /* ringkasan saja — jangan menjatuhkan halaman */ }

    // Rantai persetujuan per jenis dokumen — dipakai untuk menunjukkan dokumen
    // ini sedang berhenti di tahap siapa, bukan sekadar "Menunggu Approval".
    $alurCache = [];
    foreach ($rows as $i => $r) {
        $dt = (string) ($r['doc_type'] ?? 'skp');
        if (!array_key_exists($dt, $alurCache)) $alurCache[$dt] = ApprovalLine::steps($pdo, $pid, $dt);
        $rows[$i]['_alur_ket'] = ApprovalLine::penungguRingkas($pdo, $pid, $r, $alurCache[$dt]);
        $rows[$i]['_alur_n']   = count($alurCache[$dt]);
        $rows[$i]['_revisi']   = ($r['status'] === 'approved' && ApprovalLine::revisiPending($pdo, (int) $r['id'])) ? 1 : 0;
    }

    // Judul halaman ikut modul yang dibuka, supaya orang tahu sedang melihat
    // daftar yang mana tanpa harus memeriksa saringannya.
    $judulModul = ['cl' => 'SKP Exhibition', 'gudang' => 'SKS Gudang', 'media' => 'Form Utilities (Media)'];
    layout($judulModul[$module] ?? 'Semua Dokumen (SKP / SKS / Form Utilities)',
        function () use ($pdo, $pid, $rows, $status, $module, $antreanN, $giliran, $q, $tungguTtd, $jumlah, $total, $hal, $nHal, $per) {
        $modBadge = [
            'cl'     => ['Exhibition', '#0f766e', '#ccfbf1'],
            'media'  => ['Media', '#0369a1', '#e0f2fe'],
            'gudang' => ['Gudang', '#92400e', '#fef3c7'],
        ];
        $badge = [
            'draft'     => ['Draft', '#64748b', '#f1f5f9'],
            'submitted' => ['Menunggu Approval', '#92400e', '#fef3c7'],
            'approved'  => ['Disetujui · menunggu TTD', '#166534', '#dcfce7'],
            'signed'    => ['Ditandatangani', '#0369a1', '#e0f2fe'],
            'rejected'  => ['Ditolak', '#991b1b', '#fee2e2'],
        ];
        ?>
        <?php
        $mq  = $module ? '&module=' . $module : '';
        $url = fn(array $x) => '?' . http_build_query(array_filter(array_merge(
            ['r' => 'skp', 'giliran' => $giliran ? '1' : '', 'module' => $module, 'status' => $status, 'q' => $q], $x), fn($v) => $v !== '' && $v !== null));
        // Judul & tombol buat mengikuti menu yang sedang dibuka.
        //
        // Begitu menunya dipisah per modul, dropdown yang menawarkan ketiga
        // jenis dokumen jadi mubazir — dan menyesatkan: orang yang sudah
        // berada di menu Media masih disodori pilihan Gudang dan Exhibition,
        // lalu bisa salah pilih dan membuat dokumen di modul yang keliru.
        // Di dalam menu modul, tombolnya langsung membuat dokumen modul itu.
        $buatLabel = ['gudang' => '+ Buat SKS Gudang', 'media' => '+ Buat Form Utilities'];
        ?>
        <div class="dft-alat">
            <?php if ($module === 'gudang' || $module === 'media'): ?>
                <a class="btn" href="?r=skp_form&module=<?= h($module) ?>"><?= h($buatLabel[$module]) ?></a>
                <a class="btn light" href="?r=skp_pick&module=<?= h($module) ?>">Dari transaksi yang sudah ada</a>
            <?php elseif ($module === 'cl'): ?>
                <?php /* Exhibition tidak dibuat dari sini: dokumennya lahir dari
                         Surat Penawaran yang sudah DEAL dan diteken client. */ ?>
                <a class="btn" href="?r=offers&tab=deal">+ Buat dari Penawaran DEAL</a>
            <?php else: ?>
                <?php /* Hanya di tampilan gabungan, karena di sini modulnya memang belum dipilih. */ ?>
                <a class="btn" href="?r=offers&tab=deal" title="Dari Penawaran yang sudah DEAL">+ SKP Exhibition</a>
                <a class="btn light" href="?r=skp_form&module=gudang">+ SKS Gudang</a>
                <a class="btn light" href="?r=skp_form&module=media">+ Form Utilities</a>
            <?php endif; ?>
            <div class="kanan">
                <?php /* Gudang & Media hidup di daftar dokumen ini, bukan di daftar
                         Transaksi — jadi jalan masuk ke pemeriksaan tabrakan jadwal
                         harus ada di sini juga, lengkap dengan modulnya. */ ?>
                <a class="btn light" href="?r=transaction_overlaps<?= $module ? '&module=' . h($module) : '' ?>" style="color:#92400e;border-color:#fcd34d" title="Periksa unit/titik yang terjual dua kali untuk tanggal yang bertabrakan">&#9888; Cek Tabrakan Jadwal</a>
            </div>
        </div>
        <nav class="dft-tabs" aria-label="Status dokumen">
            <?php /* Tab giliran sendiri: supaya pemeriksa tidak perlu menebak
                     mana dokumen yang menunggunya. Tanpa modul, karena antreannya
                     memang lintas modul dan angkanya dihitung begitu. */ ?>
            <?php if ($antreanN > 0 || $giliran): ?>
                <a href="?r=skp&giliran=1" class="penting<?= $giliran ? ' aktif' : '' ?>">Giliran Saya <i><?= $antreanN ?></i></a>
            <?php endif; ?>
            <?php foreach (['' => 'Semua', 'draft' => 'Draft', 'submitted' => 'Menunggu', 'approved' => 'Perlu TTD', 'signed' => 'Ditandatangani', 'rejected' => 'Ditolak'] as $k => $lbl): ?>
                <a href="<?= h($url(['status' => $k, 'giliran' => ''])) ?>"<?= !$giliran && $status === $k ? ' class="aktif" aria-current="page"' : '' ?>><?= $lbl ?> <i><?= $k === '' ? array_sum($jumlah) : ($jumlah[$k] ?? 0) ?></i></a>
            <?php endforeach; ?>
        </nav>
        <?php /* Ringkasan dokumen yang mandek menunggu tanda tangan. Nilainya
                 sudah disetujui manager tetapi belum masuk Dashboard maupun
                 Laporan mana pun, dan tanpa baris ini tidak ada satu tempat pun
                 yang menyebut berapa banyak & berapa nilainya. */ ?>
        <?php if (!empty($tungguTtd['n'])): ?>
        <a href="?r=skp&status=approved<?= $mq ?>" class="dft-info<?= $tungguTtd['lama'] > 0 ? ' merah' : '' ?>">
            <strong><?= (int) $tungguTtd['n'] ?> dokumen menunggu tanda tangan client</strong>
            &middot; <strong><?= money((float) $tungguTtd['nilai']) ?></strong> belum masuk Dashboard maupun Laporan
            <?php if ($tungguTtd['lama'] > 0): ?>&middot; <strong><?= (int) $tungguTtd['lama'] ?></strong> di antaranya sudah lebih dari 14 hari<?php endif; ?>
            <u>Lihat daftarnya</u>
        </a>
        <?php endif; ?>
        <form method="get" class="dft-saring">
            <input type="hidden" name="r" value="skp">
            <?php if ($giliran): ?><input type="hidden" name="giliran" value="1"><?php endif; ?>
            <?php if ($module): ?><input type="hidden" name="module" value="<?= h($module) ?>"><?php endif; ?>
            <?php if ($status): ?><input type="hidden" name="status" value="<?= h($status) ?>"><?php endif; ?>
            <?= dft_cari('q', $q, 'Cari client, perusahaan, unit, atau nomor dokumen', $url(['q' => ''])) ?>
            <button type="submit">Cari</button>
            <div class="dft-seg" role="group" aria-label="Modul">
                <?php foreach (['' => 'Semua', 'cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'] as $mk => $mlbl): ?>
                    <a href="<?= h($url(['module' => $mk])) ?>"<?= $module === $mk ? ' class="aktif"' : '' ?>><?= h($mlbl) ?></a>
                <?php endforeach; ?>
            </div>
        </form>
        <div>
            <div class="table-wrap">
                <table class="dft">
                    <thead><tr><th>No. Dokumen</th><th>Client / Perusahaan</th><th>Unit</th><th>Periode sewa</th><th>Status</th><th>Dibuat</th><th>Aksi</th></tr></thead>
                    <tbody>
                    <?php if (!$rows): ?><tr><td colspan="7" class="dft-kosong"><b><?= $q !== '' ? 'Tidak ada yang cocok di tab ini' : ($giliran ? 'Tidak ada yang menunggu Anda' : 'Belum ada dokumen') ?></b><?= $q !== '' ? 'Coba kata yang lebih pendek, atau lihat angka di tab lain.' : '' ?></td></tr><?php endif; ?>
                    <?php foreach ($rows as $r): $b = $badge[$r['status']] ?? $badge['draft']; $mb = $modBadge[$r['module']] ?? ['—', '#374151', '#f1f5f9']; ?>
                        <tr>
                            <?php /* Nomor baru terbit saat manager menyetujui — sebelum itu
                                     memang kosong, bukan kelewat. */ ?>
                            <td><?= $r['skp_no']
                                ? nomor_html($r['skp_no'], $q)
                                : '<span class="rapat" title="Nomor keluar saat disetujui">Belum bernomor</span>' ?>
                                <br><span class="pil" style="color:<?= $mb[1] ?>;background:<?= $mb[2] ?>"><?= h($mb[0]) ?></span></td>
                            <td><?= klien_html($r['brand_name'], $r['company_name'], $q) ?></td>
                            <td><?php $pn = (int) ($r['paket_n'] ?? 0); if ($pn >= 2): ?>
                                <span class="pil" style="color:#5b21b6;background:#ede9fe">Paket · <?= $pn ?> lokasi</span>
                                <span class="kecil"><?= unit_html($r['paket_kode'] ?? '', $q) ?></span>
                            <?php else: ?><?= unit_html($r['master_code'], $q) ?><?php endif; ?></td>
                            <td><?= h(periode_teks($r['start_date'], $r['end_date'])) ?></td>
                            <td><span class="pil" style="color:<?= $b[1] ?>;background:<?= $b[2] ?>"><?= $b[0] ?></span><?php
                                /* Giliran siapa sekarang — dicetak sebesar tulisan tabel, bukan
                                   catatan kaki. Yang dicari orang di daftar cuma ini; rincian
                                   tahapannya ada di halaman dokumennya. */
                                if (($r['_alur_ket'] ?? '') !== ''): ?>
                                <span class="awas"><?= h((string) $r['_alur_ket']) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($r['_revisi'])): ?>
                                <span class="awas">Menunggu keputusan revisi</span>
                                <?php endif; ?>
                                <?php if ((int) ($r['revisi_ke'] ?? 0) > 0): ?>
                                <span class="kecil">Revisi ke-<?= (int) $r['revisi_ke'] ?></span>
                                <?php endif; ?>
                                <?php /* Umur tunggu tanda tangan. Dokumen yang sudah disetujui
                                         TIDAK menyumbang apa pun ke Dashboard & Laporan sampai
                                         client menekennya — dan selama ini tidak ada satu pun
                                         tanda bahwa sebuah dokumen sedang mandek di sana. */ ?>
                                <?php if ($r['status'] === 'approved' && empty($r['signed_at']) && !empty($r['approved_at'])):
                                    $hariTunggu = (int) floor((time() - strtotime((string) $r['approved_at'])) / 86400); ?>
                                <span class="awas<?= $hariTunggu >= 14 ? ' merah' : '' ?>">Menunggu TTD <?= $hariTunggu ?> hari</span>
                                <?php endif; ?></td>
                            <td><?= h($r['created_by'] ?? '-') ?><span class="kecil rapat"><?= h(tgl_teks($r['created_at'] ?? null)) ?>, <?= h(substr((string) ($r['created_at'] ?? ''), 11, 5)) ?></span>
                                <?php /* Dokumen Gudang/Media tanpa PIC: kolom "Dibuat Oleh" di
                                         suratnya kosong, dan nilainya tidak pernah muncul di
                                         Laporan per PIC. Dulu tidak ada tanda apa pun. */ ?>
                                <?php if (in_array($r['module'] ?? '', ['gudang', 'media'], true) && trim((string) ($r['pic_efektif'] ?? '')) === ''): ?>
                                <span class="awas merah">PIC belum diisi</span>
                                <?php endif; ?></td>
                            <td><div class="dft-aksi<?= empty($r['signed_doc_path']) ? ' satu' : '' ?>">
                                <a class="btn light utama" href="?r=skp_form&id=<?= (int)$r['id'] ?>"><?= $r['status'] === 'draft' || $r['status'] === 'rejected' ? 'Edit' : 'Lihat' ?></a>
                                <?php if (in_array($r['status'], ['approved', 'signed'], true)): ?><a class="btn light" href="?r=skp_print&id=<?= (int)$r['id'] ?>" target="_blank">PDF</a><?php endif; ?>
                                <?php if (($r['sign_method'] ?? '') === 'wet' && !empty($r['signed_doc_path'])): ?><a class="btn light" href="<?= h(upload_url($r['signed_doc_path'])) ?>" target="_blank">Dokumen ber-TTD</a><?php endif; ?>
                                <?php if (draft_tertahan('skp', $r) === null && _skp_pemilik($pdo, $pid, $r, ['pic_name' => $r['pic_efektif']])) { $adaDraft = true; echo skp_draft_tombol($r); } ?>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?= dft_halaman($hal, $nHal, $total, $per, fn(int $n) => $url(['page' => $n])) ?>
            <?php /* Keterangan ikut modul yang dibuka, supaya orang tidak membaca
                     aturan yang tidak berlaku untuk dokumen yang sedang ia buat. */ ?>
            <p class="muted" style="margin-top:14px"><?= $module === 'cl' ? 'SKP Exhibition dibuat dari Surat Penawaran yang sudah DEAL dan diteken client.'
                : ($module !== '' ? ($module === 'gudang' ? 'SKS Gudang' : 'Form Utilities') . ' diisi langsung, tidak lewat Surat Penawaran.'
                : 'Exhibition dibuat dari Surat Penawaran yang sudah DEAL. Gudang & Media diisi langsung.') ?>
                Transaksinya terbit saat manager menyetujui, dan income-nya baru terhitung setelah client menandatangani.</p>
        </div>
        <?php
        if (!empty($adaDraft)) echo draft_dialog($url(['page' => $hal]));
    });
}

/**
 * Pilih transaksi Gudang / Media yang akan dibuatkan dokumen konfirmasi.
 * Kedua modul ini tidak melewati Surat Penawaran, jadi sumber dokumennya
 * langsung transaksi yang sudah tercatat.
 */
function skp_pick(PDO $pdo): void
{
    require_permission('manage_skp');
    $pid    = current_property_id();
    $module = in_array(getv('module'), ['gudang', 'media'], true) ? (string) getv('module') : 'gudang';
    $q      = trim((string) getv('q', ''));
    $docLbl = $module === 'gudang' ? 'SKS Gudang' : 'Form Utilities';

    $sql = "SELECT t.id, t.master_code, t.start_date, t.end_date, t.final_amount,
                   c.company_name, c.brand_name, s.id AS skp_id, s.skp_no, s.status AS skp_status
            FROM transactions t
            LEFT JOIN master_clients c ON c.id = t.client_id
            LEFT JOIN skp_documents s  ON s.transaction_id = t.id AND s.property_id = t.property_id
                                      AND s.deleted_at IS NULL
            WHERE t.property_id = ? AND t.module = ? AND t.deleted_at IS NULL";
    $par = [$pid, $module];
    if ($q !== '') {
        $sql .= ' AND ' . cari_sql($q, [unit_cari('t.master_code'), 'c.company_name', 'c.brand_name', 's.skp_no COLLATE utf8mb4_general_ci'], $par);
    }
    $sql .= ' ORDER BY t.start_date DESC, t.id DESC LIMIT 200';
    $st = $pdo->prepare($sql);
    $st->execute($par);
    $rows = $st->fetchAll();

    layout('Buat ' . $docLbl, function () use ($rows, $module, $q, $docLbl) {
        ?>
        <div class="dft-alat">
            <a class="btn light" href="?r=skp">← Daftar Dokumen</a>
            <div class="dft-seg" role="group" aria-label="Jenis dokumen">
                <a<?= $module === 'gudang' ? ' class="aktif"' : '' ?> href="?r=skp_pick&module=gudang">SKS Gudang</a>
                <a<?= $module === 'media' ? ' class="aktif"' : '' ?> href="?r=skp_pick&module=media">Form Utilities</a>
            </div>
        </div>
        <div class="panel" style="margin-top:12px">
            <p style="margin:0 0 10px;color:var(--muted);font-size:13px">Pilih transaksi yang akan dibuatkan <strong><?= h($docLbl) ?></strong>. Satu transaksi hanya boleh punya satu dokumen — yang sudah punya ditandai dan tombolnya membuka dokumen itu.</p>
            <form method="get" class="dft-saring">
                <input type="hidden" name="r" value="skp_pick"><input type="hidden" name="module" value="<?= h($module) ?>">
                <?= dft_cari('q', $q, 'Cari client, perusahaan, atau unit', '?r=skp_pick&module=' . $module) ?>
                <button type="submit">Cari</button>
            </form>
            <div class="table-wrap">
                <table class="dft mobile-cards">
                    <thead><tr><th>Unit</th><th>Client / Perusahaan</th><th>Periode sewa</th><th class="angka">Nilai</th><th>Dokumen</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$rows): ?><tr class="mc-full"><td colspan="6" class="dft-kosong"><b>Tidak ada transaksi <?= h($module === 'gudang' ? 'gudang' : 'media') ?><?= $q !== '' ? ' yang cocok' : '' ?></b></td></tr><?php endif; ?>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td data-label="Unit"><?= unit_html($r['master_code'], $q) ?></td>
                            <td data-label="Client"><?= klien_html($r['brand_name'], $r['company_name'], $q) ?></td>
                            <td data-label="Periode sewa"><?= h(periode_teks($r['start_date'], $r['end_date'])) ?></td>
                            <td data-label="Nilai" class="angka"><?= money((float) $r['final_amount']) ?></td>
                            <td data-label="Dokumen"><?= $r['skp_id'] ? ($r['skp_no'] ? nomor_html($r['skp_no'], $q) : '<span class="pil">' . h(ucfirst((string) $r['skp_status'])) . '</span>') : '<span class="muted">Belum ada</span>' ?></td>
                            <td><div class="dft-aksi">
                                <a class="btn light <?= $r['skp_id'] ? '' : 'utama' ?>" href="?r=skp_form&transaction_id=<?= (int) $r['id'] ?>"><?= $r['skp_id'] ? 'Buka' : 'Buat ' . h($module === 'gudang' ? 'SKS' : 'Form') ?></a>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    });
}

// ─── Form SKP (buat/edit) ────────────────────────────────────────────────────
/**
 * Apakah orang yang sedang masuk adalah PIC dokumen ini (yang berhak
 * memperbaikinya)? Admin/superadmin selalu boleh — merekalah yang menolong
 * kalau PIC-nya berhalangan.
 *
 * Dicocokkan lewat master_pic.user_id, bukan nama yang diketik, supaya tidak
 * bisa diakali dengan menyamakan nama.
 */
function _skp_pemilik(PDO $pdo, int $pid, ?array $skp, array $src): bool
{
    $peran = function_exists('current_role') ? current_role() : '';
    if (in_array($peran, ['superadmin', 'admin'], true)) return true;
    if ($skp === null) return true;                     // dokumen baru: sedang dibuat

    $uname = (string) ($_SESSION['user']['name'] ?? '');
    if (($skp['created_by'] ?? '') !== '' && $skp['created_by'] === $uname) return true;

    require_once dirname(__DIR__) . '/ApprovalLine.php';
    $pic = ApprovalLine::namaPic($pdo, $pid);
    if ($pic === '') return false;
    return in_array($pic, [
        (string) ($src['pic_name'] ?? ''),
        (string) ($skp['pic_name'] ?? ''),
    ], true);
}

/**
 * Dokumen ini hanya memayungi SATU transaksi?
 *
 * Penawaran paket melahirkan beberapa transaksi di bawah satu dokumen, dan
 * tarif tiap komponen berbeda. Pada dokumen seperti itu satu kotak "harga"
 * tidak punya arti — jadi masa sewa & harga baru boleh disunting dari formulir
 * SKP kalau yang digantung di bawahnya memang cuma satu transaksi.
 */
function _skp_komponen_tunggal(PDO $pdo, int $pid, ?array $skp, int $trxId): bool
{
    if (!$skp || $trxId <= 0) return false;
    $q = $pdo->prepare('SELECT COUNT(*) FROM transactions
                         WHERE property_id = ? AND deleted_at IS NULL
                           AND (skp_id = ? OR id = ?)');
    $q->execute([$pid, (int) $skp['id'], $trxId]);
    return (int) $q->fetchColumn() === 1;
}

/**
 * Komponen Penawaran Paket, lengkap dengan lantai & luas dari master.
 *
 * Dokumen paket menyimpan SATU master_code di penawarannya, jadi formulir SKP
 * hanya menampilkan satu lokasi dan satu luas — padahal isinya bisa empat titik.
 * Yang mereview (Asst. Manager & Manager) membaca formulir ini, bukan dokumen
 * cetaknya, sehingga mereka menyetujui tanpa pernah melihat tiga lokasi lainnya.
 *
 * @return array<int,array{segment:string,kode:string,nama:string,lantai:string,luas:float,nilai:float}>
 */
/**
 * Daftar lokasi sebuah dokumen dari ROMBONGAN TRANSAKSINYA, bukan dari
 * penawaran.
 *
 * Dipakai dokumen perpanjangan: satu kesepakatan beberapa lokasi diperpanjang
 * sekaligus tanpa menerbitkan Surat Penawaran baru, jadi satu-satunya sumber
 * daftar lokasinya adalah transaksi-transaksi yang seikat (bundle_id sama).
 * Bentuk kembaliannya sama persis dengan _skp_komponen_paket().
 */
function _skp_komponen_dari_transaksi(PDO $pdo, int $trxId, int $pid): array
{
    if ($trxId <= 0) return [];
    $st = $pdo->prepare('SELECT bundle_id, module FROM transactions
                          WHERE id = ? AND property_id = ? AND deleted_at IS NULL LIMIT 1');
    $st->execute([$trxId, $pid]);
    $induk = $st->fetch(PDO::FETCH_ASSOC);
    if (!$induk || trim((string) ($induk['bundle_id'] ?? '')) === '') return [];

    $st = $pdo->prepare('SELECT master_code, content_note, area_sqm, final_amount
                           FROM transactions
                          WHERE property_id = ? AND bundle_id = ? AND deleted_at IS NULL
                          ORDER BY master_code, id');
    $st->execute([$pid, $induk['bundle_id']]);
    $baris = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (count($baris) < 2) return [];

    if (!function_exists('masterOptions')) require_once __DIR__ . '/bootstrap.php';
    $nama = array_column(masterOptions($pdo, (string) ($induk['module'] ?? 'cl')), 'label', 'code');
    $segmen = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang'][$induk['module'] ?? 'cl'] ?? 'Exhibition';
    return array_map(fn($b) => [
        'segment'     => $segmen,
        'master_code' => (string) $b['master_code'],
        'name'        => (string) ($nama[$b['master_code']] ?? ($b['content_note'] ?: $b['master_code'])),
        // Lantai diambil dari dua huruf pertama kode unit (LG/GF/UG/FF/SF).
        'lantai'      => strtoupper(substr((string) $b['master_code'], 0, 2)),
        'luas'        => (float) ($b['area_sqm'] ?? 0),
        'total'       => (float) ($b['final_amount'] ?? 0),
    ], $baris);
}

/**
 * Nilai SEMUA lokasi dalam satu rombongan transaksi (bundle_id sama).
 *
 * Dokumen perpanjangan paket bersumber pada SATU transaksi, padahal suratnya
 * memuat beberapa lokasi: tabel "Komponen Paket" menjumlahkan semuanya,
 * sedangkan Rincian Pembayaran hanya memuat nilai lokasi yang jadi sumber —
 * dua angka berbeda di satu surat, dan yang ditagih justru yang kecil
 * (SKP/EW/2026/253, PT. Efata Grasia Indonesia: Rp 16.520.000 dari
 * Rp 66.080.000).
 *
 * Mengembalikan 0.0 bila transaksinya memang berdiri sendiri, sehingga
 * pemanggilnya bisa memakai nilainya sendiri tanpa percabangan.
 */
function _skp_nilai_rombongan(PDO $pdo, int $trxId, int $pid): float
{
    if ($trxId <= 0) return 0.0;
    $bd = $pdo->prepare('SELECT bundle_id FROM transactions
                          WHERE id = ? AND property_id = ? AND deleted_at IS NULL LIMIT 1');
    $bd->execute([$trxId, $pid]);
    $bundle = trim((string) ($bd->fetchColumn() ?: ''));
    if ($bundle === '') return 0.0;
    $jm = $pdo->prepare('SELECT COUNT(*) n, COALESCE(SUM(final_amount),0) jml FROM transactions
                          WHERE property_id = ? AND bundle_id = ? AND deleted_at IS NULL');
    $jm->execute([$pid, $bundle]);
    $rk = $jm->fetch(PDO::FETCH_ASSOC) ?: [];
    if ((int) ($rk['n'] ?? 0) < 2) return 0.0;
    return (float) ($rk['jml'] ?? 0);
}
/**
 * Jumlah LOKASI dalam satu dokumen paket (1 bila dokumennya bukan paket).
 *
 * Dipakai untuk biaya listrik. Listrik pameran ditagih PER BOOTH, sedangkan
 * formulir hanya menyediakan satu kotak biaya listrik untuk seluruh dokumen.
 * Pada dokumen paket, angka di kotak itu adalah biaya SATU lokasi — tanpa
 * dikalikan jumlah lokasinya, surat tiga booth hanya menagih listrik satu
 * booth (SKP Tsabitha: Rp 150.000 dari Rp 450.000, kurang dua pertiga).
 *
 * Suratnya mencetak perkaliannya ("3 lokasi x Rp 150.000") supaya yang membaca
 * tidak perlu menebak angka mana yang per lokasi dan mana yang jumlahnya.
 */
function _skp_lokasi_paket(PDO $pdo, int $offerId, int $trxId, int $pid): int
{
    $n = $offerId > 0
        ? count(_skp_komponen_paket($pdo, $offerId, $pid))
        : count(_skp_komponen_dari_transaksi($pdo, $trxId, $pid));
    return $n >= 2 ? $n : 1;
}

function _skp_komponen_paket(PDO $pdo, int $offerId, int $pid): array
{
    // Satu pemuat dipakai bersama halaman Penawaran — kalau tiap halaman punya
    // kuerinya sendiri, cepat atau lambat keduanya menampilkan luas yang berbeda
    // untuk dokumen yang sama, dan tidak ada yang tahu mana yang benar.
    if (!function_exists('offer_items_detail')) require_once __DIR__ . '/offers.php';
    return offer_items_detail($pdo, $offerId, $pid);
}

/** Label tarif sesuai cara kontrak ini dihargai — satuannya ikut pricing_type. */
function _skp_satuan_tarif(string $pricingType): string
{
    // Daftarnya tinggal satu, di app/helpers.php — dua daftar pasti melenceng
    // cepat atau lambat, dan yang melenceng itu tercetak di surat client.
    return clara_satuan_harga($pricingType);
}

function skp_form(PDO $pdo): void
{
    require_permission('manage_skp');
    $pid = current_property_id();
    $id  = (int) getv('id');
    $trxId   = (int) getv('transaction_id');
    $offerId = (int) getv('offer_id');
    // Datang dari tombol "Perpanjang" di daftar transaksi → Status Sewa default
    // "Perpanjangan". Transaksinya memang baru, jadi renewal_status-nya masih
    // 'none' dan tidak bisa dipakai sebagai penanda.
    $isRenew = getv('renew') === '1';
    $skp = null;

    // Dokumen dari transaksi (Gudang/Media) — cegah duplikat: bila transaksi ini
    // sudah punya dokumen, buka yang itu, jangan bikin yang kedua.
    if (!$id && $trxId && ($exId = skp_aktif_id($pdo, $pid, 0, $trxId))) {
        _skp_ke_form(['id' => $exId]);
    }

    if ($id) {
        $st = $pdo->prepare('SELECT s.*, ' . draft_income_sql('s') . ' FROM skp_documents s WHERE s.id = ? AND s.property_id = ?');
        $st->execute([$id, $pid]);
        $skp = $st->fetch();
        if (!$skp) { flash('Dokumen tidak ditemukan.'); redirect_to('skp'); }
        $trxId   = (int) $skp['transaction_id'];
        // offer_id_lama: dokumen terhapus yang penawarannya sudah dipakai
        // dokumen baru tetap dibaca dari penawaran asalnya.
        $offerId = (int) ($skp['offer_id'] ?: ($skp['offer_id_lama'] ?? 0));
    } elseif ($offerId && ($exId = skp_aktif_id($pdo, $pid, $offerId))) {
        _skp_ke_form(['id' => $exId]);
    }

    // Gudang & Media: dokumen berdiri sendiri — tidak lewat Surat Penawaran dan
    // tidak menumpang transaksi. Datanya diisi di formulir ini, transaksinya
    // terbit saat manager menyetujui.
    $standalone = !$offerId && !$trxId;
    $modKind    = $standalone
        ? (in_array($skp['module'] ?? getv('module'), ['gudang', 'media'], true) ? (string) ($skp['module'] ?? getv('module')) : '')
        : '';
    if ($standalone && $modKind === '') {
        flash('Pilih jenis dokumen yang mau dibuat.');
        redirect_to('skp');
    }

    // Sumber data: dokumen itu sendiri (Gudang/Media), Penawaran, atau Transaksi.
    $src = $standalone
        ? skp_standalone_src($pdo, $pid, $modKind, $skp)
        : ($offerId ? _skp_source_from_offer($pdo, $offerId, $pid) : _skp_source($pdo, $trxId, $pid));
    // Dokumen Gudang/Media PERIODE BERIKUTNYA: isinya disalin dari dokumen yang
    // sudah berjalan, tanggalnya sudah dimajukan satu periode. Hanya untuk
    // dokumen BARU — yang sudah tersimpan memakai datanya sendiri.
    $lanjutDari = 0;
    $detailLanjut = [];
    if ($standalone && !$skp && ($lanjutDari = (int) getv('lanjut')) > 0) {
        $detailLanjut = skp_detail_lanjut($pdo, $pid, $modKind, $lanjutDari);
        $srcLanjut = skp_lanjut_periode($pdo, $pid, $modKind, $lanjutDari);
        if ($srcLanjut) { $src = $srcLanjut; $isRenew = true; }
        else { flash('Dokumen asal tidak ditemukan / belum disetujui — formulirnya dibuka kosong.'); $lanjutDari = 0; }
    }

    // SKP BARU hanya boleh lahir dari penawaran yang sudah DITANDATANGANI client.
    //
    // Status DEAL bisa ditandai sendiri oleh sales, jadi "sudah DEAL" tidak
    // membuktikan client menyepakati apa pun. Tanpa penjaga ini, seluruh rantai
    // paraf dan persetujuan berangkat dari kesepakatan yang belum ada — dan
    // nilainya bisa sampai ke laporan tanpa satu pun tanda tangan client.
    //
    // Hanya berlaku saat MEMBUAT; dokumen yang sudah terlanjur ada tetap bisa
    // dibuka dan diproses, supaya pekerjaan yang sedang berjalan tidak berhenti.
    if (!$skp && $offerId && $src && empty($src['signed_at'])) {
        flash('Penawaran ini belum ditandatangani client, jadi SKP-nya belum boleh dibuat. '
            . 'Kirim tautan tanda tangan ke client, atau unggah surat penawaran yang sudah diteken di halaman Preview penawaran.');
        redirect_to('offer_view', ['id' => $offerId]);
    }

    // Dokumen yang SUDAH ADA tidak boleh ikut hilang ketika sumbernya hilang.
    // Transaksi atau penawaran asalnya bisa saja sudah dihapus, sementara
    // dokumennya masih menunggu paraf di antrean seseorang. Dulu pemeriksa yang
    // menekan "Lihat" dari antreannya dilempar ke halaman Transaksi dengan pesan
    // "belum DEAL" — pesan yang tidak ada hubungannya, dan dokumennya jadi tidak
    // bisa diparaf sama sekali. Isi dokumen sendiri sudah lengkap, jadi dipakai
    // itu, dan kehilangan sumbernya diberitahukan terang-terangan.
    $sumberHilang = false;
    if (!$src && $skp) {
        $sumberHilang = true;
        $src = skp_standalone_src($pdo, $pid, skp_doc_module((string) ($skp['doc_type'] ?? 'skp')), $skp);
    }
    if (!$src) { flash('Sumber (penawaran/transaksi) tidak ditemukan / belum DEAL.'); redirect_to($offerId ? 'offers' : 'transactions'); }
    // Pembatasan per-sales: hanya boleh akses SKP miliknya (PIC sumber / PIC
    // yang tercatat di dokumen) atau yang ia buat sendiri.
    //
    // Dokumen Gudang/Media yang BARU belum punya pemilik sama sekali — sales
    // justru sedang membuatnya, jadi jangan dihadang. Yang tetap dijaga:
    // membuka dokumen yang sudah ada, dan membuatkan SKP di atas transaksi /
    // penawaran milik sales lain.
    $dokumenBaruMandiri = !$skp && $standalone;
    if (!$dokumenBaruMandiri && ($sc = current_sales_scope($pdo, $pid))) {
        $ownPic = $sc['pic'] !== '' && in_array($sc['pic'], [
            (string) ($src['pic_name'] ?? ''), (string) ($skp['pic_name'] ?? ''),
        ], true);
        $ownBy  = ($skp['created_by'] ?? '') === $sc['uname'];
        if (!$ownPic && !$ownBy) { flash('SKP ini bukan milik Anda.'); redirect_to('skp'); }
    }
    $docType  = (string) ($skp['doc_type'] ?? skp_doc_type($src['module'] ?? 'cl'));
    $docLabel = skp_doc_label($docType);

    // Hanya PIC dokumen ini yang boleh memperbaiki isinya. Pemeriksa (Asst.
    // Manager / Manager) memegang izin manage_skp juga, jadi tanpa pembatasan
    // ini mereka bisa mengedit sendiri dokumen yang baru saja mereka kembalikan —
    // dan jejak "siapa memperbaiki apa" jadi kabur.
    // ApprovalLine dipakai beberapa baris di bawah ini. require_once di dalam
    // fungsi LAIN tidak menolong — ia hanya jalan bila fungsi itu dipanggil.
    require_once dirname(__DIR__) . '/ApprovalLine.php';
    $sayaPic = _skp_pemilik($pdo, $pid, $skp, $src);
    // Kesepakatan yang DIBATALKAN berbeda dari dokumen yang dikembalikan untuk
    // diperbaiki: transaksinya sudah dimatikan, jadi memperbaikinya tidak akan
    // bisa disetujui lagi. Jangan ditampilkan seolah masih bisa dikerjakan.
    $dibatalkan = false;
    if ($skp && ($skp['status'] ?? '') === 'rejected') {
        foreach (array_reverse(ApprovalLine::history($pdo, (int) $skp['id'])) as $j) {
            if (in_array($j['action'] ?? '', ['batal', 'tolak'], true)) { $dibatalkan = ($j['action'] === 'batal'); break; }
        }
    }
    // Dokumen yang sudah dibuang atau dihapus hanya bisa dibaca. Dulu draft
    // terbuang masih bisa diisi dan disubmit dari sini, padahal daftar SKP dan
    // antrean pemeriksa menyaringnya — dokumennya "menunggu paraf" tanpa pernah
    // sampai ke siapa pun. Halamannya sekarang mengarahkan ke dokumen yang
    // berlaku, atau ke formulir baru bila penggantinya belum ada.
    $terhapus = $skp && !empty($skp['deleted_at']);
    $skpGanti = $terhapus ? skp_aktif_id($pdo, $pid, $offerId, $trxId) : 0;
    // Tanpa sumbernya dokumen ini ditolak saat disimpan, jadi isiannya dikunci
    // dari awal daripada diketik lalu hilang.
    $editable = ($skp === null || in_array($skp['status'], ['draft', 'rejected'], true))
        && $sayaPic && !$dibatalkan && !$terhapus && !$sumberHilang;
    // Draft yang belum jadi apa-apa boleh dibuang dari formulirnya (kedua tampilan).
    $buangDraft = $skp && $sayaPic && !$terhapus && draft_tertahan('skp', $skp) === null;

    // ─── Pratinjau LIVE ──────────────────────────────────────────────────────
    //
    // Halaman ini juga bisa dibuka dengan metode POST, dari tombol "Lihat Contoh
    // Surat" di formulir. Isinya lalu diambil dari yang SEDANG diketik, bukan
    // dari baris yang tersimpan.
    //
    // Tanpa ini pratinjaunya selalu memperlihatkan keadaan terakhir yang
    // disimpan: centang "Sudah dibayarkan" yang baru dilepas masih tercetak
    // sebagai sudah dibayar, tarif yang baru diturunkan masih tarif lama — dan
    // yang diperiksa orang bukan surat yang akan terbit. Tidak ada satu pun
    // baris yang ditulis ke basis data di sini; hanya salinan di memori.
    //
    // Hanya berlaku bila dokumennya memang bisa diedit. Pada dokumen terkunci
    // seluruh isian dimatikan, sehingga pengirimannya kosong dan suratnya justru
    // akan tampil melompong.
    $pratinjauLive = getv('pratinjau') === '1'
        && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
        && $editable;
    // Isian yang baru saja ditolak dibuka lagi dengan cara yang sama: dibaca
    // dari kirimannya, bukan dari baris yang tersimpan.
    $draftSesi  = $editable && getv('pratinjau') !== '1' ? _skp_ambil_draft_sesi((int) ($skp['id'] ?? 0), $modKind) : [];
    $kirimanAsli = $_POST;
    if ($draftSesi) $_POST = $draftSesi;
    if ($pratinjauLive || $draftSesi) {
        $skp = array_merge($skp ?? [
            'id' => 0, 'skp_no' => null, 'doc_type' => $docType, 'status' => 'draft',
            'property_id' => $pid, 'offer_id' => $offerId ?: null, 'transaction_id' => $trxId ?: null,
            'approved_by' => null, 'sign_method' => null, 'sign_name' => null,
            'sign_token' => null, 'signature_data' => null, 'signed_at' => null,
            'revisi_ke' => 0, 'approval_level' => 0,
        ], _skp_fields_dari_post($docType));
        $src = $draftSesi && $standalone ? _skp_sumber_dari_post($pdo, $pid, $modKind, $skp) : _skp_src_dari_post($pdo, $src, $standalone);
    }
    $bagiDraft = $draftSesi ? array_map(fn($b) => ['pic_name' => $b['pic'], 'amount' => $b['amount']], _skp_bagi_dari_post()) : [];
    $_POST = $kirimanAsli;
    // Gudang berharga bertahap: tanggal, nilai, dan pencatatan income turun dari
    // tahapnya. Yang sedang diketik menang atas yang tersimpan.
    if ($docType === 'sks') {
        unset($src['tahap'], $src['catat']);
        $src = skp_tahap_sumber($src, $pratinjauLive || $draftSesi
            ? ['detail_json' => $skp['detail_json'] ?? null, 'start_date' => $src['start_date'], 'end_date' => $src['end_date']]
            : $skp);
    }
    $bertahap = !empty($src['tahap']);

    $days     = _skp_days($src['start_date'], $src['end_date']);
    $total    = (float) ($src['final_amount'] ?: $src['total_calculated']);
    // Penawaran yang nilainya tidak tersimpan di kolom totalnya — mis. harga
    // hasil nego yang hanya ada di itemnya, atau penawaran paket — membuat
    // SELURUH Rincian Pembayaran di contoh suratnya tercetak Rp 0. Nilainya
    // dicari lagi dengan cara yang sama seperti saat dokumennya disimpan:
    // dihitung dari tarif x masa sewa, lalu dari jumlah item penawarannya.
    if ($total <= 0) {
        try { $total = clara_nilai_sewa($src); } catch (Throwable $e) { $total = 0.0; }
    }
    if ($total <= 0 && $offerId) {
        if (!function_exists('offer_items_detail')) require_once __DIR__ . '/offers.php';
        foreach (offer_items_detail($pdo, (int) $offerId, $pid) as $it) $total += (float) ($it['nilai'] ?? 0);
    }
    // Dokumen PAKET yang lahir dari perpanjangan rombongan: sumbernya satu
    // transaksi, padahal suratnya memuat beberapa lokasi. Tanpa ini Rincian
    // Pembayaran hanya memuat nilai lokasi PERTAMA sementara tabel Komponen
    // Paket di atasnya menjumlahkan semuanya — dua angka berbeda di satu
    // surat, dan yang ditagih justru yang kecil. Dokumen yang lahir dari
    // Surat Penawaran tidak lewat sini: nilainya sudah nilai paket.
    if (!$offerId && $trxId) {
        $jmlRombongan = _skp_nilai_rombongan($pdo, (int) $trxId, $pid);
        if ($jmlRombongan > 0) $total = $jmlRombongan;
    }
    // Dokumen mandiri (Form Utilities / Gudang) menyimpan nilainya SENDIRI di
    // total_amount — itulah angka yang diketik di kotak "Total Biaya Sewa" dan
    // yang dibaca penyewa di surat. Transaksi sumbernya cuma catatan income.
    // Tanpa ini, dokumen yang tertaut ke sebuah transaksi mencetak nilai
    // transaksi itu dan isian di formulirnya tidak pernah terpakai: diperbaiki
    // berapa kali pun, suratnya tetap menyebut angka yang lama.
    if ($skp && $docType !== 'skp' && (float) ($skp['total_amount'] ?? 0) > 0) {
        $total = (float) $skp['total_amount'];
    }
    if ($bertahap) $total = (float) $src['tahap']['total'];
    $defDeposit = (float) ($skp['deposit_amount'] ?? $src['deposit_amount'] ?? 0);
    // Deposit sudah dibayar? Dokumen lama pakai nilainya sendiri; dokumen baru
    // dicentang otomatis bila client ini pernah menyetor deposit sebelumnya
    // (kasus perpanjangan) — tetap bisa dibatalkan manual.
    // Bawaannya dikenakan PPN; dokumen lama memakai nilainya sendiri, dokumen
    // baru ikut penawarannya (bila ada).
    $defPpn = $skp
        ? !empty($skp['ppn_flag'])
        : (!isset($src['ppn_flag']) || !empty($src['ppn_flag']));
    // Service Charge: dokumen lama pakai nilainya sendiri, dokumen baru ikut
    // penawarannya (bila ada). Bawaannya TIDAK dikenakan.
    $defSc    = $skp ? !empty($skp['sc_flag']) : !empty($src['sc_flag']);
    $defScRp  = (float) ($skp['sc_monthly'] ?? $src['sc_monthly'] ?? 0);
    $scBulan  = _skp_bulan($src['start_date'] ?? null, $src['end_date'] ?? null);
    $defDepPaid = $skp
        ? !empty($skp['deposit_paid'])
        : (!empty($src['deposit_paid'])                      // ikut dari Surat Penawaran
            || ($defDeposit > 0 && _skp_deposit_pernah($pdo, (int) ($src['client_id'] ?? 0))));
    // Listrik: dari penawaran (bila ada) atau yang dicatat di dokumen ini.
    // Satu sumber saja: dokumen tersimpan memakai catatannya sendiri, dokumen
    // baru memakai angka dari penawarannya. Dijumlahkan akan dobel.
    // Listrik dikenakan PER LOKASI; pada dokumen paket hitungan otomatisnya
    // dikalikan jumlah booth. Lihat _skp_lokasi_paket() & skp_listrik_satuan().
    $lokasiPaket = _skp_lokasi_paket($pdo, $offerId, $trxId, $pid);
    $listrikSkp  = $skp ? skp_listrik($skp, (string) $src['start_date'], (string) $src['end_date'], $lokasiPaket) : 0.0;
    // Dokumen baru dari Surat Penawaran memakai angka penawaran apa adanya:
    // di sana sales sudah menyebut sendiri jumlah booth-nya.
    $listrikAll  = $skp ? $listrikSkp : (float) ($src['electricity'] ?? 0);
    $listrikKali = $skp ? _skp_listrik_kali($skp, $lokasiPaket) : 1;
    // Harga publish: dokumen lama pakai nilainya sendiri, dokumen baru ikut
    // penawarannya (bila ada) — pola yang sama dengan PPN dan Service Charge.
    $defDiskon = $skp ? !empty($skp['diskon_aktif']) : !empty($src['diskon_aktif']);
    $defPublish = (float) ($skp['tarif_publish'] ?? $src['tarif_publish'] ?? 0);
    $amt      = _skp_amounts($total + $listrikAll, (float) $src['unit_rate'], $defDeposit, $listrikAll, $defDepPaid, $defPpn,
        $defSc ? $defScRp : 0.0, $scBulan, $defDiskon ? $defPublish : 0.0, $defDiskon,
        clara_pengali_harga($src, !$offerId), !empty($skp['ppn_bulat_bawah']));
    $area     = (float) ($src['area_sqm'] ?: $src['unit_area']);
    // Isi khusus modul: tabel harga Gudang / daftar centang Form Utilities Media.
    // Teksnya (intro, peraturan, catatan kaki, daftar item) datang dari Template
    // Dokumen sehingga bisa diubah user tanpa koding.
    $tplDoc = skp_template($pdo, $pid, skp_doc_module($docType), $bertahap ? 'bertahap' : '');
    $detail = ($skp && !empty($skp['detail_json']))
        ? (json_decode((string) $skp['detail_json'], true) ?: [])
        : skp_detail_defaults($tplDoc, $docType, $src, $amt);
    // Selama dokumennya masih bisa diedit, daftar centangnya ikut templatenya —
    // item yang baru ditambahkan di Template Penawaran → Media langsung muncul
    // di draft yang sudah terlanjur dibuat. Dokumen terkunci tetap memakai
    // salinannya sendiri supaya yang tercetak tidak pernah berubah belakangan.
    if ($docType === 'fu' && $editable) $detail = skp_fu_sinkron_tpl($detail, $tplDoc);
    // Perpanjangan: Nama Toko, Lokasi Tenant, Jenis Usaha, dan Lokasi Gudang
    // diambil dari dokumen yang diperpanjang. Nilai dari dokumen lama MENANG
    // atas bawaan umum (mis. merek dari Master Client) — pada perpanjangan,
    // yang sudah pernah diketik untuk penyewa ini lebih tepat daripada tebakan.
    //
    // Aman ditimpa: baris ini hanya dilewati saat formulir perpanjangan baru
    // dibuka, ketika isinya masih murni nilai bawaan dan belum ada yang diketik.
    foreach ($detailLanjut as $k => $v) $detail[$k] = $v;
    // Draft yang tersimpan ikut menyimpan kolom kosongnya, dan kolom itu tidak
    // pernah terisi lagi walau datanya tersedia. Selama dokumennya masih bisa
    // diedit, kekosongan itu diisikan kembali dari master unit / transaksi.
    //
    // Tidak dijalankan pada pratinjau LIVE: isinya datang dari formulir, dan
    // kolom yang baru sengaja dikosongkan orang tidak boleh terisi sendiri.
    if ($editable && !$pratinjauLive) {
        $detail = skp_detail_lengkapi($docType, $detail, skp_detail_defaults($tplDoc, $docType, $src, $amt));
        // Unit/outlet tenant tidak ada di dokumen gudang maupun di master mana
        // pun — tapi client yang sama punya kontrak Exhibition di outletnya.
        if ($docType === 'sks' && trim((string) ($detail['lokasi_tenant'] ?? '')) === '') {
            $detail['lokasi_tenant'] = skp_outlet_tenant($pdo, $pid, (int) ($src['client_id'] ?? 0));
        }
    }
    // ─── Pratinjau surat (?pratinjau=1) ──────────────────────────────────────
    //
    // Aturan aplikasi: surat tidak boleh keluar sebelum seluruh persetujuan
    // selesai. Akibatnya pemeriksa — Asst. Manager dan Manager — terpaksa
    // memeriksa dari formulir, kolom demi kolom, dan sales tidak pernah tahu
    // hasil jadinya sampai semuanya telanjur disetujui.
    //
    // Pratinjau ini memakai angka yang SEDANG dihitung di halaman ini juga,
    // bukan salinan beku, sehingga isinya selalu mengikuti keadaan terakhir —
    // termasuk saat dokumennya masih draft. Supaya tidak pernah bisa disalah-
    // gunakan sebagai surat sungguhan, hasilnya dicap melintang di tiap
    // halaman dan nomor dokumennya sengaja tidak diterbitkan.
    // Dokumen yang BELUM disimpan pun boleh dipratinjau. Isinya dibangun dari
    // sumbernya (penawaran/transaksi) dan hitungan di halaman ini — sama seperti
    // dokumen yang sudah ada, hanya kolom milik SKP yang masih kosong. Memaksa
    // orang menyimpan dulu hanya untuk melihat hasil jadinya membuat draft
    // setengah jadi menumpuk di daftar dokumen.
    /* Bawaan bentuk rincian & periode di muka untuk dokumen yang BELUM
       tersimpan. Dihitung SATU KALI di sini, lalu dipakai pratinjau maupun
       formulir — kalau masing-masing menebak sendiri, contoh suratnya bisa
       berbentuk lain daripada yang tertulis di formulirnya. */
    $bulananWajarDoc = max(1, (int) $scBulan) >= 2;
    $gayaTersimpan   = (string) ($skp['rincian_gaya'] ?? '');
    /* Kosong berarti BELUM pernah dipilih — dokumen lama yang tersimpan
       sebelum pilihan ini ada. Yang sudah memilih 'ringkas' tetap ringkas. */
    $gayaRinciDoc    = $gayaTersimpan !== ''
        ? ($gayaTersimpan === 'bulanan' ? 'bulanan' : 'ringkas')
        : ($bulananWajarDoc ? 'bulanan' : 'ringkas');
    /* Jadwal Pembayaran TIDAK pernah terbit dengan sendirinya: hanya kalau
       periodenya dipilih sendiri di formulir (atau centang "Cetak Jadwal
       Pembayaran" pada bentuk ringkas). Dulu bentuk Per bulan memaksanya ke 2
       setiap kali halaman dibuka, sehingga dokumen yang sudah dimatikan
       jadwalnya menyala lagi — dan contoh surat dari Surat Penawaran pun ikut
       mencetaknya padahal belum ada yang meminta. */
    $dpPeriodeDoc    = (int) ($skp['dp_periode'] ?? 0);

    if (getv('pratinjau') === '1' && $src) {
        $d = [
            'company_name' => $src['company_name'] ?? null, 'npwp' => $src['npwp'] ?? null,
            'siup' => $src['siup'] ?? null, 'address' => $src['address'] ?? null,
            'cp_name' => ((string) ($skp['cp_name'] ?? '')) ?: ($src['cp_name'] ?? null),
            'phone' => ((string) ($skp['phone_pj'] ?? '')) ?: ($src['cp_phone'] ?? null),
            'ktp_pj' => $skp['ktp_pj'] ?? null, 'business_type' => $src['business_type'] ?? null,
            'produk' => ((string) ($skp['produk'] ?? '')) ?: ($src['brand_name'] ?? null),
            'brand_name' => $src['brand_name'] ?? null,
            'location' => (($src['location_name'] ?? '') ?: ($src['master_code'] ?? '')) ?: '-',
            'floor' => $src['floor'] ?? null,
            'is_bundle' => 0, 'bundle_items' => [],
            'area' => $area, 'seating_area' => $skp['seating_area'] ?? null,
            'start_date' => $src['start_date'] ?? null, 'end_date' => $src['end_date'] ?? null,
            'days' => _skp_days($src['start_date'] ?? null, $src['end_date'] ?? null),
            'status_sewa' => $skp['status_sewa'] ?? null,
            'admin_siup' => (int) ($skp['admin_siup'] ?? 0), 'admin_npwp' => (int) ($skp['admin_npwp'] ?? 0),
            'admin_ktp' => (int) ($skp['admin_ktp'] ?? 0),
            'amounts' => $amt, 'sales' => $src['pic_name'] ?? null,
            'property_name' => (current_property()['name'] ?? ''),
            'pricing_type' => (string) ($src['pricing_type'] ?? ''),
            // Bentuk Rincian Pembayaran Sewa + bahan hitungnya. Lihat migrasi 114.
            'aturan_rincian' => 2,
            'rincian_gaya'   => $gayaRinciDoc,
            'rincian_ringkas' => (int) ($skp['rincian_ringkas'] ?? 0),
            'sewa_bulan_sembunyi' => (int) ($skp['sewa_bulan_sembunyi'] ?? 0),
            'ppn_bulat_bawah' => (int) ($skp['ppn_bulat_bawah'] ?? 0),
            'dp_periode'     => $dpPeriodeDoc,
            'jadwal_bayar'   => (int) ($skp['jadwal_bayar'] ?? 0),
            'deposit_note'   => (string) ($skp['deposit_note'] ?? ''),
            'bulan_sewa'     => _skp_bulan($src['start_date'] ?? null, $src['end_date'] ?? null),
            'listrik_satuan' => skp_listrik_satuan($skp ?? [], (string) ($src['start_date'] ?? ''), (string) ($src['end_date'] ?? '')),
            'listrik_lokasi' => $listrikKali,
            'tahap_harga' => AllocationService::priceSteps($pdo, (int) ($skp['transaction_id'] ?? $trxId), (int) ($skp['offer_id'] ?? $offerId)),
            'paraf' => ApprovalLine::jejakBeku($pdo, (int) ($skp['id'] ?? 0), $docType),
            'tier_harga' => (!empty($skp['offer_id'] ?? $offerId) && function_exists('offer_area_tiers'))
                ? offer_area_tiers($pdo, (int) $skp['offer_id']) : [],
            'offer_no' => $src['offer_no'] ?? null,
            'attachments' => _skp_attachment_list($pdo, (int) ($skp['id'] ?? 0)),
            'doc_type' => $docType, 'detail' => $detail, 'tpl' => $tplDoc,
            'npwp_no' => $src['npwp'] ?? null, 'doc_date' => date('Y-m-d'),
        ];
        // Dokumen baru belum punya barisnya sendiri; pelengkap komponen cuma
        // membaca id & modulnya, jadi cukup diberi bentuk kosong yang setara.
        $d = _skp_lengkapi_komponen($pdo, $skp ?? ['id' => 0, 'doc_type' => $docType,
            'property_id' => $pid, 'offer_id' => $offerId ?: null,
            'transaction_id' => $trxId ?: null], $d, $pid);
        $a   = $d['amounts'] ?? [];
        $rp  = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
        $chk = fn($b) => !empty($b) ? '<span style="color:#0D9488">■</span>' : '<span style="color:#9ca3af">□</span>';
        require_once dirname(__DIR__) . '/pdf.php';
        // Templat cetak membaca $skp apa adanya (nomor dokumen, tanda tangan,
        // penyetuju). Untuk dokumen yang belum disimpan semuanya memang belum
        // ada — diberi bentuk kosong supaya templatnya tetap satu, tanpa
        // percabangan "kalau pratinjau" yang gampang melenceng dari aslinya.
        // Aman ditimpa di sini: cabang ini selalu berakhir dengan return.
        $skp = $skp ?? [
            'id' => 0, 'skp_no' => null, 'doc_type' => $docType, 'status' => 'draft',
            'property_id' => $pid, 'offer_id' => $offerId ?: null, 'transaction_id' => $trxId ?: null,
            'approved_by' => null, 'sign_method' => null, 'sign_name' => null,
            'sign_token' => null, 'signature_data' => null, 'signed_at' => null,
        ];
        // Pratinjau memperlihatkan surat APA ADANYA — paraf dan tanda tangan ikut,
        // supaya yang dilihat memang hasil jadinya. Yang membedakannya dari surat
        // sungguhan cuma capnya dan nomor dokumen yang belum terbit.
        // PRATINJAU: dipakai templat cetak untuk tetap menggambar kotak QR
        // walau tokennya belum terbit, supaya tata letaknya sama dengan surat
        // asli dan paraf tidak terbaca sebagai tanda tangan Manager.
        _skp_kirim_pdf(
            ['skp' => $skp, 'd' => $d, 'a' => $a, 'rp' => $rp, 'chk' => $chk, 'PRATINJAU' => true],
            $docType,
            'PRATINJAU - ' . skp_doc_title($docType),
            'CONTOH — BELUM SAH'
        );
        return;
    }

    // Lampiran tersimpan (untuk edit)
    $atts = [];
    if ($skp) {
        $as = $pdo->prepare('SELECT kind, file_path, original_name FROM skp_attachments WHERE skp_id = ?');
        $as->execute([(int)$skp['id']]);
        foreach ($as->fetchAll() as $a) $atts[$a['kind']] = $a;
    }
    // Scan KTP/NPWP dari dokumen client yang sama sebelumnya → bisa dipakai ulang.
    $reuse = $editable ? _skp_reusable_attachments($pdo, (int) ($src['client_id'] ?? 0), (int) ($skp['id'] ?? 0)) : [];
    $val = fn(string $k, $def = '') => h((string) ($skp[$k] ?? $def));
    // Pembagian income ke beberapa PIC. Pilihan PIC dibatasi master_pic aktif
    // properti ini — nama di luar itu tidak akan muncul di tabel achievement.
    // show_achievement=0 / target_share=0 dikecualikan dari Laporan PIC, jadi
    // income yang dibagikan ke sana tidak akan muncul di tabel achievement.
    // Tetap boleh dipilih (mis. akun unit), tapi diberi penanda terang.
    // Rantai persetujuan dokumen ini: tahap apa saja, giliran siapa sekarang,
    // dan siapa yang sudah paraf.
    require_once dirname(__DIR__) . '/ApprovalLine.php';
    $alur      = $skp ? ApprovalLine::steps($pdo, $pid, (string) ($skp['doc_type'] ?? 'skp')) : [];
    $alurTahap = ($skp && $alur) ? ApprovalLine::currentStep($skp, $alur) : null;
    $alurKet   = $skp ? ApprovalLine::keteranganNama($pdo, $pid, $skp, $alur) : '';
    $alurJejak = $skp ? ApprovalLine::history($pdo, (int) $skp['id']) : [];
    $alurBoleh = ($skp && $skp['status'] === 'submitted') ? ApprovalLine::canAct($pdo, $pid, $skp, $alur) : false;
    $alurWakil = ($skp && $alur && $alurBoleh) ? ApprovalLine::mewakili($pdo, $pid, $skp, $alur) : false;
    $alurTunggu = ($skp && $alur) ? ApprovalLine::penungguNama($pdo, $pid, $skp, $alur) : [];
    $alurAkhir = $skp ? ApprovalLine::isFinalStep($skp, $alur) : true;
    // Permintaan revisi: hanya berlaku untuk dokumen yang sudah disetujui dan
    // BELUM ditandatangani client.
    $revTahap   = $skp ? ApprovalLine::revisiTahap($pdo, $pid, (string) ($skp['doc_type'] ?? 'skp')) : null;
    $revPending = $skp ? ApprovalLine::revisiPending($pdo, (int) $skp['id']) : null;
    $revRiwayat = $skp ? ApprovalLine::revisiRiwayat($pdo, (int) $skp['id']) : [];
    $revBolehAjukan = $skp && ApprovalLine::bolehAjukanRevisi($skp) && !$revPending && $sayaPic;
    $revBolehPutus  = ($skp && $revPending) ? ApprovalLine::bolehPutusRevisi($pdo, $pid, (string) ($skp['doc_type'] ?? 'skp')) : false;
    // Dokumen terhapus tidak sedang menunggu siapa pun.
    if ($terhapus) {
        $alurBoleh = $alurWakil = $revBolehAjukan = $revBolehPutus = false;
        $alurTahap = $revPending = null;
        $alurTunggu = [];
    }

    $picAktif = $pdo->prepare("SELECT name, (show_achievement = 1 AND target_share > 0) AS di_laporan
                               FROM master_pic WHERE property_id = ? AND status = 'active' ORDER BY name");
    $picAktif->execute([$pid]);
    $picAktif = $picAktif->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $bagi = [];
    if ($skp) {
        $bq = $pdo->prepare('SELECT pic_name, amount FROM transaction_pic_splits WHERE skp_id = ? ORDER BY id');
        $bq->execute([(int) $skp['id']]);
        $bagi = $bq->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    if ($draftSesi) $bagi = $bagiDraft;
    // Paket: PIC penerima income tiap komponen. Dokumen paket melahirkan satu
    // transaksi per komponen, dan tiap komponen boleh jatuh ke sales berbeda —
    // paket tiga island kerap dikerjakan dua orang. [offer_item_id => nama PIC]
    $bagiItem = [];
    if ($skp) {
        $bi = $pdo->prepare('SELECT offer_item_id, pic_name FROM skp_item_pic WHERE skp_id = ?');
        $bi->execute([(int) $skp['id']]);
        $bagiItem = $bi->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    }
    // Acuan jumlah: nilai kontrak dokumen ini, bukan angka yang diketik ulang.
    // Harga bertahap: hanya bagian yang dicatat, karena itulah yang jadi income.
    $nilaiAcuan = $bertahap ? (float) $src['catat']['total'] : (float) ($src['final_amount'] ?: $src['total_calculated']);
    // Masa sewa, harga dan jumlah bulan diisi LANGSUNG di formulir ini selama
    // dokumennya masih boleh diperbaiki. Sebelum ini ketiganya hanya tampil mati,
    // dan satu-satunya jalan mengubahnya adalah membuka form transaksi lewat
    // daftar Exhibition — padahal dokumen yang sedang direvisi justru sudah tidak
    // tampil di daftar itu. Revisi yang tidak bisa mengubah masa sewa dan harga
    // tidak ada gunanya: dua hal itulah yang biasanya diminta berubah.
    $ubahPeriode = $editable && !empty($skp['id']) && $trxId && !$offerId && !$standalone && !$sumberHilang
                   && empty($src['is_bundle']) && _skp_komponen_tunggal($pdo, $pid, $skp, $trxId);
    $satuanTarif = _skp_satuan_tarif((string) ($src['pricing_type'] ?? ''));
    // Komponen paket — dipakai menggantikan satu baris Lokasi/Luas yang menyesatkan.
    //
    // Patokannya ADA TIDAKNYA komponen, bukan penanda is_bundle. Penanda itu bisa
    // saja tidak tersimpan (penawaran lama, atau dibuat lewat jalur lain) padahal
    // komponennya jelas ada empat — dan kalau patokannya penanda, dokumen seperti
    // itu tetap tampil sebagai satu lokasi. Yang nyata adalah barisnya.
    $komponenPaket = $offerId ? _skp_komponen_paket($pdo, $offerId, $pid) : [];
    if (count($komponenPaket) < 2) $komponenPaket = [];   // satu komponen = bukan paket
    $luasPaket = array_sum(array_column($komponenPaket, 'luas'));
    // Batas unggah yang BENAR-BENAR berlaku (aturan aplikasi vs setelan PHP server).
    $batasUnggahMb = number_format(_skp_batas_unggah() / 1048576, 1, ',', '.') . ' MB';
    // Kotak Total hanya terisi bila nilai kontraknya memang pernah ditetapkan
    // manual (berbeda dari hitungan). Kalau sama, dibiarkan kosong supaya jelas
    // bahwa yang berlaku adalah hitungan sistem — bukan angka beku.
    $tampilTotalManual = $ubahPeriode ? round((float) clara_nego_trx($src)) : 0;
    $lamaSewa = clara_lama_teks($src['start_date'] ?? null, $src['end_date'] ?? null) ?: $scBulan . ' bulan';
    // Bulan terakhirnya tidak penuh: suratnya merinci tiap periode, bukan "total 3 bulan".
    $sewaBerekor = str_contains($lamaSewa, 'bulan') && str_contains($lamaSewa, 'hari');
    // Unit, kuantitas dan jenis harga tidak disunting di sini — kolomnya milik
    // transaksi dan jarang berubah saat revisi. Tautannya disediakan supaya yang
    // perlu mengubahnya tidak mentok.
    $ubahTrxUrl = ($ubahPeriode && can('manage_transactions'))
        ? '?r=transaction_edit&id=' . $trxId . '&skp=' . (int) $skp['id'] : '';

    $picKunci = $standalone && $editable ? _skp_pic_kunci($pdo, $pid, $skp) : null;

    $bahanForm = compact(
        'pdo', 'skp', 'src', 'terhapus', 'skpGanti', 'trxId', 'offerId', 'docType', 'docLabel',
        'editable', 'buangDraft', 'days', 'total', 'amt', 'area', 'defDeposit', 'defDepPaid', 'defPpn', 'defSc',
        'defScRp', 'scBulan', 'picAktif', 'bagi', 'bagiItem', 'nilaiAcuan', 'atts', 'reuse', 'val',
        'pid', 'isRenew', 'detail', 'standalone', 'modKind', 'alur', 'alurTahap', 'alurKet',
        'alurJejak', 'alurBoleh', 'alurWakil', 'alurTunggu', 'alurAkhir', 'revTahap', 'revPending',
        'revRiwayat', 'revBolehAjukan', 'revBolehPutus', 'dibatalkan', 'sumberHilang', 'ubahPeriode',
        'satuanTarif', 'ubahTrxUrl', 'tampilTotalManual', 'batasUnggahMb', 'komponenPaket',
        'luasPaket', 'defDiskon', 'defPublish', 'listrikAll', 'lokasiPaket', 'gayaRinciDoc',
        'bulananWajarDoc', 'dpPeriodeDoc', 'picKunci', 'draftSesi', 'sayaPic', 'lamaSewa', 'sewaBerekor'
    );

    // Tampilan baru adalah bawaannya. Tampilan lama tetap bisa dibuka lewat
    // tautan di bawah formulir, dan dua-duanya menyimpan lewat skp_save() yang sama.
    if (getv('tampilan') !== 'lama') {
        require_once __DIR__ . '/skp_form_baru.php';
        skp_form_tampil_baru($bahanForm);
        return;
    }

    layout(($skp ? ($editable ? 'Edit' : 'Lihat') : 'Buat') . ' ' . skp_doc_short($docType), function () use ($bahanForm) {
        extract($bahanForm);
        $statusSewaDefault = ($isRenew || (!empty($src['renewal_status']) && $src['renewal_status'] !== 'none')) ? 'Perpanjangan' : 'Baru';
        ?>
        <?php /* Sumbernya hilang → tombol kembali ke sumber ikut buntu, jadi
                 diarahkan ke daftar dokumen saja. */ ?>
        <?php $kembaliDaftar = $standalone || $sumberHilang; ?>
        <div class="toolbar" style="gap:8px"><a class="btn light" href="?r=<?= $kembaliDaftar ? 'skp' : ($offerId ? 'offer_form&id=' . (int)$offerId : 'allocation_detail&id=' . (int)$trxId) ?>">← <?= $kembaliDaftar ? 'Daftar Dokumen' : ($offerId ? 'Penawaran' : 'Detail Alokasi') ?></a><a class="btn light" href="?r=skp">Daftar Dokumen</a>
            <?php /* Alamat pratinjau disiapkan di sini karena dipakai di baris
                     tombol di bawah; dokumen yang belum pernah disimpan pun punya
                     alamatnya sendiri (dari penawaran, transaksi, atau modulnya). */ ?>
            <?php $prevQ = !empty($skp['id']) ? 'id=' . (int) $skp['id']
                    : ($offerId ? 'offer_id=' . (int) $offerId
                        : ($trxId ? 'transaction_id=' . (int) $trxId : 'module=' . h($modKind))); ?>
            <a class="btn light" data-tampilan-form href="<?= h(tautan_tampilan('baru')) ?>">Pakai tampilan baru</a>
            <span class="badge" style="background:#e0f2fe;color:#0369a1"><?= h($docLabel) ?></span></div>

        <?php /* Transaksi/penawaran asalnya sudah tidak ada. Dokumennya tetap bisa
                 dibaca dan diparaf dari datanya sendiri, tetapi orang harus tahu —
                 kalau disembunyikan, angka yang tampil terlihat seperti hasil
                 hitung ulang dari sumber padahal bukan. */ ?>
        <?php if ($terhapus): $hapusOleh = trim((string) ($skp['deleted_by'] ?? '')); ?>
        <div class="panel" style="margin-top:10px;background:#fef2f2;border:1px solid #fecaca">
            <strong style="color:#991b1b">Dokumen ini sudah <?= $hapusOleh === '' ? 'dibuang' : 'dihapus' ?></strong>
            <span style="color:#7f1d1d">pada <?= h(date('d/m/Y H:i', strtotime((string) $skp['deleted_at']))) ?><?= $hapusOleh !== '' ? ' oleh ' . h($hapusOleh) : '' ?>.</span><br>
            <span style="color:#7f1d1d">Isinya hanya bisa dibaca. Dokumen ini tidak ada di daftar dan tidak bisa disubmit atau disetujui.</span>
            <div style="margin-top:9px;display:flex;gap:8px;flex-wrap:wrap">
                <?php if ($skpGanti): ?>
                <a class="btn" style="background:#0369a1" href="?r=skp_form&id=<?= $skpGanti ?>">Buka <?= h(skp_doc_short($docType)) ?> yang berlaku</a>
                <?php elseif (!$sumberHilang && ($offerId || $trxId)): ?>
                <a class="btn" style="background:#0369a1" href="?r=skp_form&<?= $offerId ? 'offer_id=' . (int) $offerId : 'transaction_id=' . (int) $trxId ?>">Buat <?= h(skp_doc_short($docType)) ?> baru</a>
                <?php endif; ?>
                <?php if (in_array($skp['status'], ['approved', 'signed'], true)): ?>
                <a class="btn light" href="?r=skp_print&id=<?= (int) $skp['id'] ?>" target="_blank">Lihat suratnya</a>
                <?php endif; ?>
            </div>
        </div>
        <?php elseif ($sumberHilang): ?>
        <div class="panel" style="margin-top:10px;background:#fffbeb;border:1px solid #fde68a">
            <strong style="color:#92400e">Transaksi/penawaran asal dokumen ini sudah tidak ada.</strong><br>
            <span style="color:#78350f">Isinya ditampilkan apa adanya dari dokumen ini sendiri, jadi tetap bisa dibaca,
            diparaf, dan dicetak. Yang tidak bisa hanya menghitung ulang dari sumbernya.</span>
        </div>
        <?php endif; ?>

        <?php /* Dokumen yang dibuka kembali karena revisi disetujui: PIC perlu
                 tahu sebabnya, karena statusnya 'draft' (bukan 'rejected') dan
                 spanduk penolakan di bawah tidak muncul. */ ?>
        <?php if ($skp && ($skp['status'] ?? '') === 'draft' && (int) ($skp['revisi_ke'] ?? 0) > 0): ?>
        <div class="panel" style="margin-top:10px;background:#f5f3ff;border:1px solid #ddd6fe">
            <strong style="color:#5b21b6">Dibuka kembali untuk revisi ke-<?= (int) $skp['revisi_ke'] ?></strong>
            <?php $rvAkhir = $revRiwayat[0] ?? null; if ($rvAkhir && ($rvAkhir['status'] ?? '') === 'approved'): ?>
                &mdash; disetujui <strong><?= h($rvAkhir['decided_by'] ?: '-') ?></strong><?php
                if (($rvAkhir['decided_role'] ?? '') !== ''): ?> (<?= h($rvAkhir['decided_role']) ?>)<?php endif; ?>,
                <?= h(substr((string) ($rvAkhir['decided_at'] ?? ''), 0, 16)) ?>
            <?php endif; ?><br>
            <span style="color:#4c1d95">Alasan: <?= h($rvAkhir['alasan'] ?? ($skp['reject_note'] ?? '-')) ?></span>
            <div style="margin-top:6px;font-size:12.5px;color:#5b21b6">
                Nomor dokumen <strong><?= h($skp['skp_no'] ?: '-') ?></strong> tetap dipakai.
                <?= $editable
                    ? 'Perbaiki lalu <strong>Submit untuk Approval</strong> &mdash; dokumen menempuh alur persetujuan dari tahap pertama, dan tautan tanda tangan baru terbit setelah disetujui.'
                    : 'Hanya <strong>PIC dokumen ini</strong> yang bisa memperbaikinya.' ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($skp && $skp['status'] === 'rejected'):
            // Siapa yang mengembalikan & dari tahap mana — diambil dari jejak,
            // bukan ditebak "manager", karena sekarang pengembaliannya berjenjang.
            $tlk = null;
            foreach (array_reverse($alurJejak) as $j) {
                if (in_array($j['action'] ?? '', ['tolak', 'batal'], true)) { $tlk = $j; break; }
            }
        ?>
        <div class="panel" style="margin-top:10px;background:#fef2f2;border:1px solid #fecaca">
            <strong style="color:#991b1b"><?= $dibatalkan ? 'Kesepakatan dibatalkan' : 'Dikembalikan untuk diperbaiki' ?></strong>
            <?php if ($tlk): ?> oleh <strong><?= h($tlk['approver_name'] ?: '-') ?></strong><?php
                if (($tlk['role_name'] ?? '') !== ''): ?> (<?= h($tlk['role_name']) ?>)<?php endif;
                if (($tlk['created_at'] ?? '') !== ''): ?>, <?= h(substr((string) $tlk['created_at'], 0, 16)) ?><?php endif;
            endif; ?>.<br>
            <span style="color:#7f1d1d">Catatan: <?= h($skp['reject_note'] ?? '-') ?></span>
            <div style="margin-top:6px;font-size:12.5px;color:#991b1b">
                <?php if ($dibatalkan): ?>
                    Kesepakatan ini sudah dibatalkan beserta transaksinya &mdash; dokumen tidak bisa diperbaiki lagi.
                    Bila ternyata jadi, terbitkan dokumen baru.
                <?php else: ?>
                    <?= $editable
                        ? 'Perbaiki isinya lalu <strong>Submit untuk Approval</strong> lagi — dokumen menempuh alur dari tahap pertama.'
                        : 'Hanya <strong>PIC dokumen ini</strong> yang bisa memperbaikinya.' ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php /* Penunjuk arah. Formulir ini panjang — tujuh bagian — dan orang
                 yang mencari satu kolom harus menggulir sambil menebak. Bar ini
                 menempel di atas supaya arahnya selalu terlihat tanpa menambah
                 tulisan di tiap bagian. Hanya penunjuk; tidak mengubah isi
                 maupun urutan formulirnya. */ ?>
        <style>
            .skp-nav { position: sticky; top: 0; z-index: 20; display: flex; gap: 6px; flex-wrap: wrap;
                       background: #fff; border: 1px solid var(--border, #e2e8f0); border-radius: 10px;
                       padding: 8px 10px; margin-top: 12px; box-shadow: 0 2px 8px rgba(15,23,42,.05); }
            .skp-nav a { font-size: 12px; padding: 4px 10px; border-radius: 999px; text-decoration: none;
                         color: #334155; background: #f1f5f9; white-space: nowrap; }
            .skp-nav a:hover { background: var(--primary, #0D9488); color: #fff; }
            .skp-nav span { font-size: 11px; color: var(--muted, #64748b); align-self: center; margin-right: 2px; }
            /* Judul bagian tidak tertutup bar saat dilompati. */
            .panel h3[id] { scroll-margin-top: 58px; }
        </style>
        <div class="skp-nav">
            <span>Lompat ke:</span>
            <a href="#sec-identitas">Identitas</a>
            <a href="#sec-lampiran">Lampiran</a>
            <a href="#sec-tempat">Tempat &amp; Periode</a>
            <a href="#sec-bayar">Pembayaran</a>
            <a href="#sec-pic">Income per PIC</a>
            <a href="#sec-catatan">Catatan</a>
        </div>
        <?php /* Data yang di formulir ini hanya tampil (tidak punya kotak isian),
                 dibutuhkan jendela konfirmasi: public/assets/konfirmasi.js. */
        $konf = [
            'client_id' => (int) ($src['client_id'] ?? 0), 'client' => (string) ($src['company_name'] ?? ''),
            'pic' => (string) ($src['pic_name'] ?? ''), 'unit' => unit_nama($src['master_code'] ?? '', null, ''),
            'kode' => $komponenPaket ? implode('|', array_filter(array_column($komponenPaket, 'kode'))) : (string) ($src['master_code'] ?? ''),
            'paket' => max(count($komponenPaket ?: []), $lokasiPaket > 1 ? (int) $lokasiPaket : 0),
            'mulai' => (string) ($src['start_date'] ?? ''), 'selesai' => (string) ($src['end_date'] ?? ''),
            'tipe' => (string) ($src['pricing_type'] ?? ''), 'tipe_label' => clara_satuan_harga((string) ($src['pricing_type'] ?? '')),
            'tarif' => (float) ($src['unit_rate'] ?? 0), 'total' => (float) $total, 'listrik' => (float) $listrikAll,
        ]; ?>
        <form class="panel" method="post" action="?r=skp_save" style="margin-top:12px" enctype="multipart/form-data"
              data-konf="<?= h(json_encode($konf, JSON_UNESCAPED_UNICODE)) ?>">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="id" value="<?= (int)($skp['id'] ?? 0) ?>">
            <input type="hidden" name="transaction_id" value="<?= (int)$trxId ?>">
            <input type="hidden" name="offer_id" value="<?= (int)$offerId ?>">
            <input type="hidden" name="doc_type" value="<?= h($docType) ?>">
            <?php if ($standalone): ?><input type="hidden" name="standalone" value="1"><input type="hidden" name="module" value="<?= h($modKind) ?>"><?php endif; ?>
            <!-- action via hidden field (di-set onclick) — handler anti-double-submit
                 global men-disable tombol saat submit, jadi name/value tombol hilang. -->
            <input type="hidden" name="action" id="skp-action" value="save">
            <input type="hidden" name="tampilan" value="lama">

            <?php if ($standalone) skp_standalone_form($pdo, $pid, $modKind, $src, $editable, $picKunci); ?>

            <h3 id="sec-identitas"<?= $standalone ? '' : ' style="margin-top:0"' ?>>Identitas Penyewa</h3>
            <div class="form-grid">
                <div><label>Nama Perusahaan</label><input id="idn-company" value="<?= h($src['company_name'] ?? '-') ?>" disabled></div>
                <div><label>Nama Penanggung Jawab</label><input name="cp_name" value="<?= $val('cp_name', $src['cp_name'] ?? '') ?>" <?= $editable ? '' : 'disabled' ?>></div>
                <div class="wide"><label>Alamat</label><input id="idn-address" value="<?= h($src['address'] ?? '-') ?>" disabled></div>
                <?php
                // Sudah ada di Master Client atau belum — supaya tidak perlu mengetik ulang.
                $adaKtp  = trim((string) ($src['client_ktp'] ?? '')) !== '';
                $adaNpwp = trim((string) ($src['npwp'] ?? '')) !== '';
                $nota = fn(bool $ada) => $ada
                    ? '<span class="help" style="font-size:11px;color:#166534">✓ Sudah tersimpan di Master Client — tidak perlu diketik ulang</span>'
                    : '<span class="help" style="font-size:11px;color:#92400e">Belum ada di Master Client — isi sekali, otomatis tersimpan</span>';
                ?>
                <div><label>Nomor KTP Penanggung Jawab <span style="color:#dc2626">*</span></label><input name="ktp_pj" value="<?= $val('ktp_pj', $src['client_ktp'] ?? '') ?>" inputmode="numeric" <?= $editable ? '' : 'disabled' ?>><?= $nota($adaKtp) ?></div>
                <div><label>Nomor NPWP <span style="color:#dc2626">*</span></label><input name="npwp_no" value="<?= $val('npwp_no', $src['npwp'] ?? '') ?>" inputmode="numeric" <?= $editable ? '' : 'disabled' ?>><?= $nota($adaNpwp) ?></div>
                <div><label>Nomor SIUP <span class="muted" style="font-weight:400;font-size:11px">(opsional)</span></label><input name="siup_no" value="<?= $val('siup_no', $src['siup'] ?? '') ?>" <?= $editable ? '' : 'disabled' ?>><span class="help" style="font-size:11px">Tersimpan ke Master Client (auto next)</span></div>
                <div><label>Nomor Telepon</label><input name="phone_pj" value="<?= $val('phone_pj', $src['cp_phone'] ?? '') ?>" <?= $editable ? '' : 'disabled' ?>></div>
            </div>

            <h3 id="sec-lampiran">Lampiran <span style="font-weight:400;font-size:12px;color:var(--muted)">(<span style="color:#dc2626">*</span> wajib sebelum submit; scan lama client ini dipakai ulang otomatis)</span></h3>
            <div class="form-grid">
                <?php
                // Bukti Transfer SENGAJA tidak ada di sini. Urutan nyata di lapangan:
                // klien butuh SKP/invoice dulu sebagai dasar membayar. Unggahnya
                // pindah ke Permintaan Kontrak (wajib sebelum berkas ke Legal).
                $reqLbl = ['ktp' => 'Scan KTP', 'npwp' => 'Scan NPWP', 'siup' => 'Scan SIUP (opsional)', 'pengajuan' => 'Pengajuan (opsional)'];
                $wajib  = ['ktp', 'npwp'];
                foreach ($reqLbl as $kind => $lbl):
                    $has = $atts[$kind] ?? null;
                ?>
                <?php
                $prev = (!$has && $editable) ? ($reuse[$kind] ?? null) : null;
                // Status ringkas per berkas — supaya jelas mana yang sudah ada dan
                // mana yang benar-benar harus diunggah.
                if ($has)        $st = ['✓ Sudah ada di dokumen ini', '#166534', '#f0fdf4', '#bbf7d0'];
                elseif ($prev)   $st = ['✓ Sudah ada — dipakai ulang, tidak perlu unggah', '#166534', '#f0fdf4', '#bbf7d0'];
                elseif (in_array($kind, $wajib, true)) $st = ['⚠ Belum ada — wajib diunggah', '#92400e', '#fffbeb', '#fde68a'];
                else             $st = ['Belum ada (opsional)', '#64748b', '#f8fafc', '#e2e8f0'];
                ?>
                <div>
                    <label><?= $lbl ?><?= in_array($kind, $wajib, true) ? ' <span style="color:#dc2626">*</span>' : '' ?></label>
                    <div style="font-size:11.5px;font-weight:700;color:<?= $st[1] ?>;background:<?= $st[2] ?>;border:1px solid <?= $st[3] ?>;border-radius:7px;padding:4px 8px;margin-bottom:5px"><?= $st[0] ?></div>
                    <?php if ($has): ?>
                        <div style="font-size:12px"><a href="<?= h(upload_url($has['file_path'])) ?>" target="_blank">📎 <?= h($has['original_name'] ?: 'lihat') ?></a></div>
                    <?php endif; ?>
                    <?php if ($prev): ?>
                        <label style="font-size:12px;display:flex;align-items:center;gap:6px;background:#f0fdfa;border:1px solid #99f6e4;border-radius:7px;padding:5px 8px;margin-bottom:5px">
                            <input type="checkbox" name="reuse_<?= $kind ?>" value="1" checked>
                            Pakai ulang: 📎 <?= h($prev['original_name'] ?: 'scan sebelumnya') ?>
                        </label>
                        <span class="help" style="font-size:11px;color:var(--muted)">Hapus centang bila ingin unggah baru.</span>
                    <?php endif; ?>
                    <?php /* Batasnya ditulis di sini, sebelum berkas dipilih. Memberitahu
                             sesudah ditolak membuat orang menebak-nebak apa yang salah. */ ?>
                    <?php if ($editable): ?><input type="file" name="att_<?= $kind ?>" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf">
                    <div class="help" style="margin-top:2px">JPG / PNG / WEBP / PDF, maksimal <?= h($batasUnggahMb) ?></div><?php endif; ?>
                </div>
                <?php endforeach; ?>
                <div><label>Lampiran Surat Penawaran</label><div style="font-size:12px;color:var(--muted)"><?= $offerId ? '📎 otomatis dari penawaran (PDF)' : '— (sumber transaksi, tanpa penawaran)' ?></div></div>
            </div>

            <h3 id="sec-tempat">Spesifikasi Tempat &amp; Periode</h3>
            <div class="form-grid">
                <?php if ($komponenPaket): ?>
                <?php /* Paket: satu baris Lokasi/Lantai/Luas tidak cukup — isinya
                         beberapa titik. Ringkasannya di sini, rinciannya di tabel
                         di bawah blok ini. */ ?>
                <div><label>Lokasi</label><input id="spec-lokasi" value="Paket — <?= count($komponenPaket) ?> lokasi" disabled></div>
                <div><label>Lantai</label><input id="spec-lantai" value="<?= h(implode(', ', array_values(array_unique(array_filter(array_column($komponenPaket, 'lantai'), fn($x) => $x !== '-'))) ?: ['-'])) ?>" disabled></div>
                <?php else: ?>
                <?php /* Cermin dari Master Unit. Dulu kosong melompong bila unitnya
                         belum terdaftar — 'location_name' berisi string kosong, bukan
                         null, sehingga ?? tidak pernah jatuh ke kode unitnya. */ ?>
                <div><label>Lokasi</label>
                    <input id="spec-lokasi" value="<?= h(skp_pilih_isi($src['location_name'] ?? '', $src['master_code'] ?? '', '-')) ?>" disabled>
                    <?php if (skp_pilih_isi($src['location_name'] ?? '') === '' && ($src['master_code'] ?? '') !== ''): ?>
                        <div class="help">Unit <b><?= h($src['master_code']) ?></b> belum terdaftar di Master Gudang, jadi nama &amp; luasnya belum bisa diambil otomatis. Lokasi yang tercetak di surat diisi di <b>Lokasi Gudang Yang Akan Disewa</b> di bawah.</div>
                    <?php endif; ?>
                </div>
                <div><label>Lantai</label><input id="spec-lantai" value="<?= h(skp_pilih_isi($src['floor'] ?? '', '-')) ?>" disabled></div>
                <?php endif; ?>
                <?php /* Titik media dijual per hari/titik — luas area & seating
                         tidak dipakai, jadi kolomnya tidak ditampilkan di Media. */ ?>
                <?php if ($docType !== 'fu'): ?>
                <?php /* Luas paket = jumlah seluruh komponen. Menampilkan luas satu
                         unit saja (20 m² dari empat titik) membuat yang mereview
                         mengira kontraknya jauh lebih kecil dari sebenarnya. */ ?>
                <div><label>Luas Area (m²)<?= $komponenPaket ? ' <span class="muted" style="font-weight:400">(total ' . count($komponenPaket) . ' lokasi)</span>' : '' ?></label>
                    <input id="spec-luas" value="<?= angka($komponenPaket ? $luasPaket : $area) ?>" disabled></div>
                <div><label>Luas Seating Area (m²)</label><input name="seating_area" value="<?= $val('seating_area') ?>" inputmode="decimal" placeholder="opsional" <?= $editable ? '' : 'disabled' ?>></div>
                <?php endif; ?>
                <?php /* Mana yang boleh diubah, mana yang terkunci — dan KENAPA.
                         Tanpa keterangan ini orang mencoba mengubah kolom yang
                         datang dari penawaran, gagal, lalu menebak sendiri: ada
                         yang menghapus dokumennya, ada yang membuat penawaran
                         kedua. Keduanya lebih repat dibereskan daripada satu
                         kalimat yang menjelaskan. */ ?>
                <?php if ($offerId): ?>
                <div class="wide" style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:9px 11px;font-size:12px;color:#92400e;line-height:1.55">
                    <strong>🔒 Dokumen ini lahir dari Surat Penawaran<?= !empty($src['offer_no']) ? ' ' . h((string) $src['offer_no']) : '' ?>.</strong>
                    <u>Terkunci</u>: client, unit, luas, dasar harga, masa sewa, nilai sewa.
                    <u>Masih bisa diubah</u> (juga saat revisi): contact person, KTP/NPWP/SIUP, produk,
                    status sewa, PPN, Service Charge, deposit, listrik, pembagian PIC, lampiran, catatan.
                    <br>Penawarannya sudah diteken client, jadi yang terkunci tidak bisa diubah &mdash; termasuk lewat revisi.
                    Kalau salah, <a href="?r=deletion_request" style="font-weight:700">ajukan penghapusan</a> lalu buat ulang.
                </div>
                <?php endif; ?>
                <?php if ($ubahPeriode): ?>
                <div><label>Tanggal Mulai <span style="color:#dc2626">*</span></label><input type="date" name="p_start_date" value="<?= h((string) $src['start_date']) ?>" required></div>
                <div><label>Tanggal Selesai <span style="color:#dc2626">*</span></label><input type="date" name="p_end_date" value="<?= h((string) $src['end_date']) ?>" required></div>
                <?php /* Bila harga diskon dipakai, kotak ini adalah TARIF PUBLISH; tarif hasil
                         nego diketik di kotak diskon dan itulah yang menghitung nilai sewa. */ ?>
                <?php /* Dasar harga bisa diatur DI SINI, tidak hanya ikut penawaran.
                         Sebelumnya satuannya hanya tampil sebagai label mati, jadi
                         kontrak yang tarifnya per m² per BULAN tetap tercetak
                         "per m² per hari" dan satu-satunya jalan membetulkannya
                         adalah membuka form transaksi. Daftarnya sama persis
                         dengan yang dipakai Surat Penawaran. */ ?>
                <div><label>Dasar Harga Sewa</label>
                    <select name="p_pricing_type" id="p_pricing_type">
                        <?php $ptSkpKini = (string) ($src['pricing_type'] ?? '') ?: 'daily_area'; ?>
                        <?php foreach (clara_pilihan_harga() as $kode => $lbl): ?>
                        <option value="<?= h($kode) ?>" <?= $ptSkpKini === $kode ? 'selected' : '' ?>><?= h($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="help">Menentukan arti kotak di sebelah, dan satuan yang tercetak di surat.</div>
                </div>
                <?php /* TIDAK wajib. Kotak ini sejak dulu berketerangan "boleh
                         dikosongkan", padahal atributnya required dan servernya
                         menolak nilai nol — janji yang tidak pernah ditepati. */ ?>
                <div><label><span id="p_rate_label"><?= h($satuanTarif) ?></span> <span class="muted" style="font-weight:400">(opsional)</span></label><?php skp_input_rp('p_unit_rate', $defDiskon && $defPublish > 0 ? $defPublish : (float) ($src['unit_rate'] ?? 0), '', false); ?>
                    <div class="help">Boleh dikosongkan &mdash; isi <em>Total Biaya Sewa</em> di bawah sebagai gantinya.
                        <strong>Kosong = barisnya tidak tercetak</strong> di surat, PDF, maupun halaman tanda tangan client.</div>
                </div>
                <script>
                    // Label kotak tarif ikut dasar harga yang dipilih, seketika.
                    (function () {
                        var SAT = <?= json_encode(array_map('clara_satuan_harga', array_combine(array_keys(clara_pilihan_harga()), array_keys(clara_pilihan_harga()))), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                        var pt = document.getElementById('p_pricing_type'), lb = document.getElementById('p_rate_label');
                        if (!pt || !lb) return;
                        function sync() { lb.textContent = SAT[pt.value] || 'Harga Sewa'; }
                        pt.addEventListener('change', sync);
                        sync();
                    })();
                </script>
                <?php if (($src['pricing_type'] ?? '') === 'monthly'): ?>
                <div><label>Jumlah Bulan Kontrak</label><input name="p_contract_months" value="<?= (int) ($src['contract_months'] ?? 0) ?: '' ?>" inputmode="numeric" placeholder="kosong = ikut tanggal"></div>
                <?php endif; ?>
                <?php /* Harga hasil nego sering tidak sama dengan tarif × luas × hari.
                         Tanpa kotak ini satu-satunya jalan memasukkannya adalah form
                         transaksi — dan dokumen yang sedang direvisi justru tidak lagi
                         tampil di daftar transaksi, jadi jalan itu buntu.
                         Dikosongkan = biarkan sistem yang menghitung. */ ?>
                <div><label>Total Biaya Sewa <span class="muted" style="font-weight:400">(kosongkan = hitung otomatis)</span></label>
                    <?php skp_input_rp('p_total', $tampilTotalManual, ''); ?>
                    <div class="help">Isi hanya bila harga akhirnya hasil nego &mdash; mis. diskon, atau pembulatan kesepakatan.</div>
                </div>
                <div class="wide" style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:8px;padding:8px 10px;font-size:12px;color:#5b21b6;line-height:1.5">
                    <strong>Masa sewa &amp; harga boleh diubah di sini.</strong> Kalau <em>Total Biaya Sewa</em> dikosongkan, sistem menghitungnya sendiri dari tarif &times; luas &times; hari saat <strong>Simpan</strong>; kalau diisi, angka Anda yang dipakai. Angka di <em>Rincian Pembayaran</em> di bawah masih memakai nilai sebelum perubahan sampai formulir ini disimpan.<?php
                    if ($ubahTrxUrl): ?> Perlu mengubah unit, kuantitas atau jenis harga? <a href="<?= h($ubahTrxUrl) ?>" style="font-weight:700">buka form transaksi</a>.<?php endif; ?>
                </div>
                <?php else: ?>
                <div><label>Masa Sewa</label><input id="spec-masa" value="<?= h($src['start_date'] . ' s/d ' . $src['end_date']) ?> (<?= $days ?> hari)" disabled></div>
                <?php endif; ?>
                <div>
                    <label>Status Sewa</label>
                    <select name="status_sewa" <?= $editable ? '' : 'disabled' ?>>
                        <?php $cur = $skp['status_sewa'] ?? $statusSewaDefault; foreach (['Baru', 'Perpanjangan'] as $o): ?>
                        <option value="<?= $o ?>" <?= $cur === $o ? 'selected' : '' ?>><?= $o ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Jenis Usaha / Kegiatan</label><input id="spec-usaha" value="<?= h($src['business_type'] ?? '-') ?>" disabled></div>
                <div><label>Produk <span class="muted" style="font-weight:400">(nama brand client)</span></label><input name="produk" value="<?= $val('produk', $src['brand_name'] ?? '') ?>" <?= $editable ? '' : 'disabled' ?>></div>
            </div>

            <?php /* Rincian komponen paket — inilah yang dicari pemeriksa. Tanpa ini
                     halaman hanya menampilkan satu lokasi dan satu luas, dan dokumen
                     empat titik terlihat seperti dokumen satu titik. */ ?>
            <?php if ($komponenPaket): ?>
            <div id="komponen-paket" style="border:1px solid #bae6fd;background:#f0f9ff;border-radius:9px;padding:12px 14px;margin-top:4px">
                <div style="font-weight:800;color:#075985;font-size:13px;margin-bottom:8px">
                    Dokumen ini gabungan <?= count($komponenPaket) ?> lokasi (Penawaran Paket)
                </div>
                <div class="table-wrap" style="background:#fff">
                    <table style="font-size:12.5px">
                        <thead><tr>
                            <th>Unit</th><th>Modul</th><th>Lantai</th>
                            <th style="text-align:right">Luas (m²)</th><th style="text-align:right">Nilai</th>
                            <th style="min-width:170px">Income ke PIC</th>
                        </tr></thead>
                        <tbody>
                        <?php $segL = ['cl' => 'Exhibition', 'media' => 'Media', 'gudang' => 'Gudang']; ?>
                        <?php foreach ($komponenPaket as $k): $kid = (int) ($k['id'] ?? 0); ?>
                            <tr>
                                <td><strong title="Kode <?= h($k['kode']) ?>"><?= h($k['nama'] ?: $k['kode']) ?></strong></td>
                                <td><?= h($segL[$k['segment']] ?? $k['segment']) ?></td>
                                <td><?= h($k['lantai']) ?></td>
                                <td style="text-align:right"><?= angka($k['luas']) ?></td>
                                <td style="text-align:right;white-space:nowrap"><?= h(money($k['nilai'])) ?></td>
                                <?php /* Satu komponen = satu transaksi, jadi yang dipilih di sini
                                         adalah PEMILIK transaksi itu — bukan pecahan nominal. */ ?>
                                <td>
                                <?php if ($editable && $kid > 0): ?>
                                    <select name="bagi_item[<?= $kid ?>]" class="bagi-item-pic"
                                            data-nilai="<?= (int) round((float) $k['nilai']) ?>" style="width:100%">
                                        <option value="">&mdash; ikut PIC dokumen &mdash;</option>
                                        <?php foreach ($picAktif as $pRow): $pn = $pRow['name']; ?>
                                        <option value="<?= h($pn) ?>" <?= ($bagiItem[$kid] ?? '') === $pn ? 'selected' : '' ?>><?= h($pn) ?><?= $pRow['di_laporan'] ? '' : ' — tidak tampil di Laporan PIC' ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <?= h(($bagiItem[$kid] ?? '') ?: (($src['pic_name'] ?? '') ?: '-')) ?>
                                <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr style="background:#f1f5f9;font-weight:700">
                            <td colspan="3">TOTAL</td>
                            <td style="text-align:right"><?= angka($luasPaket) ?></td>
                            <td style="text-align:right;white-space:nowrap"><?= h(money(array_sum(array_column($komponenPaket, 'nilai')))) ?></td>
                            <td></td>
                        </tr></tfoot>
                    </table>
                </div>
                <p class="help" style="margin:8px 0 0">
                    Nilai per komponen di atas berasal dari Surat Penawaran. Setelah dokumen ini disetujui,
                    tiap komponen terbit sebagai transaksinya sendiri &mdash; dan <strong>income-nya masuk ke PIC
                    yang dipilih di kolom terakhir</strong>. Dibiarkan kosong berarti ikut PIC dokumen
                    (<?= h(($src['pic_name'] ?? '') ?: 'belum diisi') ?>).
                </p>
                <?php
                /* Rekap dihitung di PHP lebih dulu supaya dokumen yang sudah
                   terkunci (tidak ada dropdown lagi) tetap menampilkan siapa
                   mendapat berapa. Saat masih bisa diedit, JS menimpanya tiap
                   kali pilihan berubah. */
                $rekapPaket = [];
                foreach ($komponenPaket as $k) {
                    $nm = ($bagiItem[(int) ($k['id'] ?? 0)] ?? '') ?: (($src['pic_name'] ?? '') ?: '(PIC dokumen belum diisi)');
                    $rekapPaket[$nm] = ($rekapPaket[$nm] ?? 0) + (float) $k['nilai'];
                }
                $rekapTeks = [];
                foreach ($rekapPaket as $nm => $nl) $rekapTeks[] = '<strong>' . h($nm) . '</strong> ' . h(money($nl));
                ?>
                <div id="bagi-paket-ringkas" data-pic="<?= h($src['pic_name'] ?? '') ?>" style="margin-top:8px;font-size:13px">
                    Income masuk ke: <?= implode(' &middot; ', $rekapTeks) ?>
                </div>
            </div>
            <?php endif; ?>

            <?php /* Harga sewa disisipkan di dalam rincian modul, tepat setelah
                     data client/kegiatan — supaya angka uang berkumpul di bawah. */ ?>
            <?php if ($docType !== 'skp') skp_detail_form($docType, $detail, $editable, $standalone ? $src : []); ?>

            <?php /* Gudang punya tabel harganya sendiri (per m²/bulan), jadi rincian
                     gaya pameran tidak dipakai — cukup Security Deposit yang memang
                     disebut di Peraturan Sewa Gudang. */ ?>
            <?php if ($docType === 'sks'): ?>
            <h3>Security Deposit</h3>
            <div class="form-grid">
                <div><label>Jaminan / Security Deposit</label><input name="deposit_amount" class="skp-dep-fmt" value="<?= $defDeposit > 0 ? number_format($defDeposit, 0, ',', '.') : '' ?>" inputmode="numeric" placeholder="0" <?= $editable ? '' : 'disabled' ?>><input type="hidden" name="deposit_raw" class="skp-dep-val" value="<?= (int)$defDeposit ?>"><div class="help">Muncul di butir Peraturan Sewa Gudang. Rincian harganya ambil dari tabel di atas.</div></div>
            </div>
            <?php elseif ($docType === 'fu'): ?>
            <?php
            // Susunannya mengikuti blok "RINCIAN BIAYA" di formulir kertas:
            // satu baris "sewa + ppn = Rp. total,-". Ketiga angkanya terisi
            // otomatis tapi boleh diketik sendiri — yang diketik dipakai apa
            // adanya, termasuk saat dicetak.
            $fuPpn   = (float) ($detail['ppn'] ?? 0) ?: (float) $amt['ppn'];
            $fuGrand = (float) ($detail['grand'] ?? 0) ?: (float) $amt['total'] + $fuPpn;
            $nf      = fn($v) => number_format((float) $v, 0, ',', '.');
            ?>
            <h3 id="fu-rekap">Rincian Biaya <span style="font-weight:400;font-size:12px;color:var(--muted)">(terisi otomatis — semua boleh diketik sendiri)</span></h3>
            <div class="form-grid">
                <div>
                    <label>Total Biaya Sewa <span style="color:#dc2626">*</span></label>
                    <?php skp_input_rp('s_total_amount', $amt['total'], $editable ? '' : 'disabled', true); ?>
                    <div class="help" id="s-total-info" style="margin-top:3px">Dihitung otomatis dari tarif × periode — boleh diubah manual.</div>
                </div>
                <div><label>PPN 12% <span class="muted" style="font-weight:400">(nilai × 11/12 × 12%)</span></label><?php skp_input_rp('d_ppn', $fuPpn, $editable ? '' : 'disabled'); ?></div>
                <div><label>Total Biaya Sewa + PPN 12%</label><?php skp_input_rp('d_grand', $fuGrand, $editable ? '' : 'disabled'); ?></div>
                <?php /* Jaminan area memakai kolom yang sama dengan SKP & SKS
                         (deposit_amount / deposit_paid), bukan kolom baru — jadi
                         satu client tidak pernah punya dua angka jaminan yang
                         berbeda tergantung dokumen mana yang dibuka.
                         Dicentang   = sudah disetor; tercetak sebagai keterangan
                                       dan tidak ditagih lagi.
                         Tidak       = ditagih di dokumen ini.
                         Kosong / 0  = tidak ada jaminan; barisnya tidak tercetak. */ ?>
                <div>
                    <label>Jaminan / Security Deposit</label>
                    <input name="deposit_amount" class="skp-dep-fmt" value="<?= $defDeposit > 0 ? number_format($defDeposit, 0, ',', '.') : '' ?>" inputmode="numeric" placeholder="0" <?= $editable ? '' : 'disabled' ?>>
                    <input type="hidden" name="deposit_raw" class="skp-dep-val" value="<?= (int) $defDeposit ?>">
                    <label style="display:flex;align-items:center;gap:7px;margin-top:7px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="deposit_paid" id="skp_dep_paid" value="1" style="width:15px;height:15px;flex:none;margin:0" <?= $defDepPaid ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span style="color:#166534;font-weight:600">Sudah dibayarkan</span>
                    </label>
                    <div class="help" id="skp_dep_help">Kosongkan atau isi 0 bila tidak ada jaminan.</div>
                </div>
                <div class="wide"><label>Terbilang</label><input name="d_terbilang" id="fu-terbilang" value="<?= h($detail['terbilang'] ?? '') ?>" placeholder="terisi otomatis dari total di atas" <?= $editable ? '' : 'disabled' ?>></div>
            </div>
            <p class="help" id="fu-cek-hitung" style="margin-top:6px"></p>
            <?php
            // Yang benar-benar harus ditransfer: sewa + PPN, ditambah jaminan
            // bila belum disetor. Jaminan yang sudah disetor tetap tercetak,
            // tapi sebagai keterangan — bukan tagihan baru.
            $fuBayar = $fuGrand + ($defDeposit > 0 && !$defDepPaid ? $defDeposit : 0);
            $fuCetak = $nf($amt['total']) . ' + ' . $nf($fuPpn) . ' = Rp. ' . $nf($fuGrand) . ',-'
                . ($defDeposit > 0
                    ? ' · Jaminan Rp. ' . $nf($defDeposit) . ',-' . ($defDepPaid ? ' (sudah dibayarkan)' : '')
                      . ' · harus dibayar Rp. ' . $nf($fuBayar) . ',-'
                    : '');
            ?>
            <p class="help" style="margin-top:6px">Tercetak di surat: <strong id="fu-baris"><?= h($fuCetak) ?></strong></p>
            <?php else: ?>
            <h3 id="sec-bayar">Rincian Pembayaran</h3>
            <?php
            /* Bentuk rincian yang DICETAK — bukan angkanya, hanya susunannya.
               Dua SKP bisa berisi nilai yang sama persis tapi harus dibaca
               berbeda: pameran tiga hari ditagih sekali, kontrak enam bulan
               ditagih per bulan dengan sebagian dibayar di muka. Karena itu
               dipilih per dokumen, dan bawaannya TETAP bentuk lama supaya
               ratusan surat yang sudah benar tidak ikut berubah. */
            $gayaRinci    = $gayaRinciDoc;
            $bulanKontrak = max(1, (int) $scBulan);
            /* Yang menentukan masuk-akalnya bentuk "Per bulan" adalah LAMA
               KONTRAK, bukan cara menghargainya. Dulu disyaratkan harganya
               tersimpan per bulan, sehingga kontrak setahun yang disepakati
               BORONGAN — mis. Rp 324.000.000 untuk 20/12/2026 s.d 19/12/2027 —
               malah dianjurkan memakai bentuk Ringkas, dan suratnya tidak
               pernah menyebut berapa yang dibayar tiap bulan. Padahal itu
               pertanyaan pertama penyewa kontrak tahunan. */
            $bulananWajar = $bulananWajarDoc;
            // Periode di muka: apa adanya dari dokumen ini, termasuk 0
            // (= jadwal tidak dicetak). Lihat $dpPeriodeDoc.
            $dpPeriode    = $dpPeriodeDoc;
            /* Sudah dicentang "Cetak Jadwal Pembayaran" tetapi periodenya masih
               0: suratnya memakai 2 periode (lihat skp_print_body.php). Kotak
               di formulir harus menyebut angka yang SAMA — kalau tidak,
               pemeriksa membaca "jadwal tidak dicetak" sementara suratnya
               mencetaknya. */
            if ($dpPeriode <= 0 && $gayaRinci !== 'bulanan' && !empty($skp['jadwal_bayar'])) {
                $dpPeriode = min(2, $bulanKontrak);
            }
            ?>
            <div class="form-grid" style="margin-bottom:4px">
                <div class="wide">
                    <label>Bentuk Rincian di Surat</label>
                    <select name="rincian_gaya" id="skp_rincian_gaya" <?= $editable ? '' : 'disabled' ?>>
                        <option value="ringkas" <?= $gayaRinci !== 'bulanan' ? 'selected' : '' ?>>Ringkas — satu daftar nilai total (bawaan)</option>
                        <option value="bulanan" <?= $gayaRinci === 'bulanan' ? 'selected' : '' ?>>Per bulan — <?= $sewaBerekor ? 'harga tiap periode' : 'harga/bulan, total ' . (int) $bulanKontrak . ' bulan' ?>, listrik jadi bagian sendiri, + jadwal pembayaran</option>
                    </select>
                    <div class="help">
                        <?php if ($bulananWajar): ?>
                        Kontrak ini <strong><?= h($lamaSewa) ?></strong> — bentuk <em>Per bulan</em> yang biasa dipakai di surat kertas:
                        harga sebulan dulu, baru dikalikan lama kontrak, lalu ditutup jadwal pembayaran.
                        <?php else: ?>
                        Pameran harian cukup <em>Ringkas</em>. Bentuk <em>Per bulan</em> hanya masuk akal untuk kontrak yang berjalan beberapa bulan.
                        <?php endif; ?>
                    </div>
                </div>
                <div id="skp_dp_box">
                    <label>Periode Dibayar di Muka</label>
                    <select name="dp_periode" <?= $editable ? '' : 'disabled' ?>>
                        <option value="0" <?= $dpPeriode <= 0 ? 'selected' : '' ?>>Jadwal tidak dicetak</option>
                        <?php for ($u = 1; $u <= max(2, $bulanKontrak); $u++): ?>
                        <option value="<?= $u ?>" <?= $dpPeriode === $u ? 'selected' : '' ?>><?= $u ?> periode</option>
                        <?php endfor; ?>
                    </select>
                    <div class="help">2 periode = pembayaran pertama meliputi periode <strong>pertama &amp; terakhir</strong>, sisanya per bulan.</div>
                </div>
                <?php /* Jadwal pembayaran pada bentuk RINGKAS (migrasi 119).
                         Centangnya berdiri sendiri, tidak menumpang angka
                         "Periode Dibayar di Muka": angka itu tersimpan pada
                         semua dokumen, juga yang bentuknya ringkas, sehingga
                         mencetak jadwal hanya berdasarkan angka itu akan
                         menumbuhkan satu bagian baru pada surat ringkas lama
                         yang sudah diserahkan ke client. */ ?>
                <?php $jadwalDoc = !empty($skp['jadwal_bayar']); ?>
                <div class="wide" id="skp_jadwal_box">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="jadwal_bayar" id="skp_jadwal_bayar" value="1" <?= $jadwalDoc ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span><strong>Cetak Jadwal Pembayaran</strong> <span class="muted">&mdash; baris <em>Pembayaran Sewa Bulan Pertama / Terakhir</em> beserta rentang tanggalnya, di dalam bagian A</span></span>
                    </label>
                    <div class="help" style="margin-left:24px">
                        Tanggalnya dihitung dari masa sewa &mdash; kontrak 24/12/2026 s.d 23/12/2027 jadi
                        <em>24 Des. 2026 s.d 23 Jan. 2027</em> untuk bulan pertama. Bentuk <em>Per bulan</em>
                        selalu mencetak jadwalnya, jadi centang ini hanya untuk bentuk <em>Ringkas</em>.
                    </div>
                </div>
                <?php /* Baris yang tidak disepakati. Lihat migrasi 116: sewa
                         borongan tidak punya harga per bulan, tapi sistem
                         menurunkannya sendiri dari nilai dibagi lama sewa; nol
                         deposit dan Grand Total yang sama dengan baris di
                         atasnya juga hanya mengulang. Dipilih per dokumen —
                         banyak kontrak justru memang punya ketiganya. */ ?>
                <?php $ringkasDoc = !empty($skp['rincian_ringkas']);
                      $sewaBulanDoc = !empty($skp['sewa_bulan_sembunyi']); ?>
                <div class="wide">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="sewa_bulan_sembunyi" value="1" <?= $sewaBulanDoc ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span><strong>Sembunyikan baris &ldquo;Biaya Sewa / Bulan&rdquo;</strong> <span class="muted">&mdash; untuk sewa borongan</span></span>
                    </label>
                    <div class="help" style="margin-left:24px">
                        Untuk sewa <strong>borongan</strong>. Sistem menurunkan sendiri angka sebulan dari
                        nilai borongan dibagi lama sewa &mdash; mis. Rp 11.032.274 untuk 19 hari tercetak
                        <em>Rp 18.000.026 / bulan</em>, angka yang tidak ada di kesepakatan mana pun.
                        Keterangan <em>prorate</em> tetap dicetak.
                    </div>
                </div>
                <div class="wide">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="rincian_ringkas" value="1" <?= $ringkasDoc ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span><strong>Sembunyikan baris kosong &amp; ulangan</strong> <span class="muted">&mdash; <em>Jaminan Area Rp 0</em> dan Grand Total yang mengulang baris di atasnya</span></span>
                    </label>
                    <div class="help" style="margin-left:24px">
                        <em>Jaminan Area Rp 0</em> (memang tidak ada depositnya) dan <em>Grand Total</em> yang
                        nilainya sama persis dengan baris tepat di atasnya tidak dicetak. Grand Total yang
                        benar-benar menjumlahkan deposit atau service charge tetap tercetak.
                    </div>
                </div>
            </div>
            <?php _skp_skrip_bentuk(); ?>
            <div class="form-grid">
                <div><label><?= h(clara_satuan_harga((string) ($src['pricing_type'] ?? ''))) ?></label><input value="<?= money($amt['rate_m_day']) ?>" disabled></div>
                <?php /* Biaya listrik ikut dari Surat Penawaran — ditampilkan terpisah
                         supaya jelas dari mana angka totalnya. */ ?>
                <?php if (($amt['listrik'] ?? 0) > 0): ?>
                <div><label>Nilai Sewa</label><input value="<?= money($amt['sewa']) ?>" disabled></div>
                <div><label>PPN 12% Sewa</label><input value="<?= money($amt['ppn_sewa'] ?? 0) ?>" disabled></div>
                <div><label>Biaya Listrik <span class="muted" style="font-weight:400">(<?= (float) ($src['electricity'] ?? 0) > 0 ? 'dari penawaran' : 'dicatat di dokumen ini' ?>)</span></label><input value="<?= money($amt['listrik']) ?>" disabled></div>
                <div><label>PPN 12% Listrik</label><input value="<?= money($amt['ppn_listrik'] ?? 0) ?>" disabled></div>
                <?php endif; ?>
                <div><label>Total Biaya Sewa</label><input id="skp-total" value="<?= money($amt['total']) ?>" disabled></div>
                <div><label>PPN 12% (×11/12)</label><input id="skp-ppn" value="<?= money($amt['ppn']) ?>" disabled></div>
                <div><label>Total Setelah PPN</label><input id="skp-after" value="<?= money($amt['after_ppn']) ?>" disabled></div>
                <?php /* Bawaannya tercentang. Dilepas hanya untuk penyewa yang
                         harganya memang bersih tanpa PPN. */ ?>
                <div class="wide" style="border-top:1px dashed var(--border,#e2e8f0);padding-top:10px;margin-top:2px">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="ppn_flag" id="skp_ppn" value="1" style="width:16px;height:16px;flex:none;margin:0" <?= $defPpn ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span><strong>Kenakan PPN 12%</strong> <span class="muted">&mdash; lepas centang bila harganya bersih; baris PPN tidak dicetak di dokumen</span></span>
                    </label>
                    <?php /* Pembulatan PPN (migrasi 117). Sebagian penyewa menghitung
                             PPN-nya dengan dibuang di belakang koma, sehingga nota
                             mereka berbeda satu rupiah dari surat. Dipilih per
                             dokumen; bawaannya pembulatan ke angka terdekat. */ ?>
                    <label style="display:flex;align-items:center;gap:8px;margin-top:9px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="ppn_bulat_bawah" id="skp_ppn_bawah" value="1" style="width:16px;height:16px;flex:none;margin:0" <?= !empty($skp['ppn_bulat_bawah']) ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span><strong>PPN dibulatkan ke bawah</strong> <span class="muted">&mdash; angka di belakang koma dibuang, bukan dibulatkan ke angka terdekat (mis. 734.515,65 &rarr; 734.515)</span></span>
                    </label>
                    <?php _skp_skrip_bulat(); ?>
                    <?php /* Service Charge: ditagih per bulan, tercetak sebagai blok
                             tersendiri di dokumen. Bawaannya tidak dikenakan. */ ?>
                    <label style="display:flex;align-items:center;gap:8px;margin-top:9px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="sc_flag" id="skp_sc" value="1" style="width:16px;height:16px;flex:none;margin:0" <?= $defSc ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span><strong>Kenakan Service Charge</strong> <span class="muted">&mdash; ditagih per bulan, tercetak sebagai blok C di dokumen</span></span>
                    </label>
                    <?php /* Harga publish: client, legal, dan finance harus MELIHAT di
                             dokumennya bahwa harga yang diberikan adalah harga diskon.
                             Bentuknya disamakan dengan centang lain di kelompok ini. */ ?>
                    <label style="display:flex;align-items:center;gap:8px;margin-top:9px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="diskon_aktif" id="skp_diskon_on" value="1" style="width:16px;height:16px;flex:none;margin:0" <?= $defDiskon ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span><strong>Tampilkan harga diskon</strong> <span class="muted">&mdash; tarif di atas jadi tarif publish, dokumen memuat potongan dan persentasenya</span></span>
                    </label>
                    <?php /* Yang diisi adalah TARIF hasil nego, bukan total. Nilai sewanya
                             dihitung sendiri dengan pengali yang sama, jadi tidak pernah
                             ada selisih pembulatan seperti kalau totalnya diketik. */ ?>
                    <?php /* Tarifnya hanya bisa diubah di SKP yang tidak berasal dari
                             Surat Penawaran. Kalau asalnya SP, diskonnya ikut SP —
                             kalau di sini boleh beda, dokumennya tidak lagi cocok
                             dengan surat yang sudah disetujui. */ ?>
                    <?php $tarifBisaUbah = $ubahPeriode || $standalone; ?>
                    <div id="skp_diskon_box" style="margin-top:8px;max-width:360px">
                        <label><?= h($satuanTarif) ?> setelah diskon <span class="muted">(harga nego untuk client)</span></label>
                        <div style="display:flex;align-items:stretch">
                            <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                            <input type="text" inputmode="numeric" id="skp_publish_rp" value="<?= $defDiskon && (float) ($src['unit_rate'] ?? 0) > 0 ? number_format((float) $src['unit_rate'], 0, ',', '.') : '' ?>" placeholder="0"
                                   style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right" <?= ($editable && $tarifBisaUbah) ? '' : 'disabled' ?>>
                            <input type="hidden" name="tarif_diskon" id="skp_publish_val" value="<?= (int) ($src['unit_rate'] ?? 0) ?>">
                            <?php /* Patokan tarif publish untuk SKP yang tarifnya ikut penawaran. */ ?>
                            <input type="hidden" name="tarif_publish_src" value="<?= (int) ($defPublish > 0 ? $defPublish : (float) ($src['unit_rate'] ?? 0)) ?>">
                        </div>
                        <div class="help" id="skp_diskon_info"></div>
                        <?php if ($editable && !$tarifBisaUbah): ?>
                        <div class="help"><?= $offerId
                            ? 'Tarifnya mengikuti Surat Penawaran &mdash; untuk mengubah diskonnya, ubah di Surat Penawarannya.'
                            : 'Tarif dokumen ini tidak bisa diubah dari sini, jadi diskonnya ikut yang sudah tercatat.' ?></div>
                        <?php endif; ?>
                    </div>
                    <div id="skp_sc_box" class="form-grid" style="margin-top:8px">
                        <div>
                            <label>Biaya Service Charge / Bulan</label>
                            <div style="display:flex;align-items:stretch">
                                <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                                <input type="text" inputmode="numeric" id="skp_sc_rp" value="<?= $defScRp > 0 ? number_format($defScRp, 0, ',', '.') : '' ?>" placeholder="0"
                                       style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right" <?= $editable ? '' : 'disabled' ?>>
                                <input type="hidden" name="sc_monthly" id="skp_sc_val" value="<?= (int) $defScRp ?>">
                            </div>
                            <div class="help" id="skp_sc_info"></div>
                        </div>
                        <div>
                            <label>Masa Sewa</label>
                            <input value="<?= (int) $scBulan ?> bulan" disabled>
                            <div class="help">Dihitung dari periode sewa &mdash; dipakai sebagai pengali Service Charge.</div>
                        </div>
                    </div>
                </div>
                <div>
                    <label>Jaminan Area / Security Deposit</label>
                    <input name="deposit_amount" class="skp-dep-fmt" value="<?= $defDeposit > 0 ? number_format($defDeposit, 0, ',', '.') : '' ?>" inputmode="numeric" placeholder="0" <?= $editable ? '' : 'disabled' ?>>
                    <input type="hidden" name="deposit_raw" class="skp-dep-val" value="<?= (int)$defDeposit ?>">
                    <?php /* Perpanjangan: deposit sudah disetor di kontrak sebelumnya, jadi
                             tetap tercetak di surat tapi tidak ditagih ulang. */ ?>
                    <label style="display:flex;align-items:center;gap:7px;margin-top:7px;cursor:pointer;font-weight:400">
                        <input type="checkbox" name="deposit_paid" id="skp_dep_paid" value="1" style="width:15px;height:15px;flex:none;margin:0" <?= $defDepPaid ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        <span style="color:#166534;font-weight:600">Sudah dibayarkan</span>
                    </label>
                    <?php /* Dibiarkan KOSONG — diisi hitungRincian() di bawah. */ ?>
                    <div class="help" id="skp_dep_help"></div>
                    <?php /* Centang di atas cuma bisa bilang SUDAH; yang ditanya
                             client justru KAPAN. Di surat kertas keterangannya
                             ditulis tepat di samping angka depositnya. */ ?>
                    <input name="deposit_note" value="<?= h((string) ($skp['deposit_note'] ?? '')) ?>"
                           placeholder="mis. sudah dibayarkan bulan Januari 2026" maxlength="140"
                           style="margin-top:7px" <?= $editable ? '' : 'disabled' ?>>
                    <div class="help">Keterangan di samping Security Deposit pada surat &mdash; <strong>tulisan saja</strong>.
                        Yang menentukan deposit ikut ditagih atau tidak tetap centang <em>Sudah dibayarkan</em> di atas.</div>
                </div>
                <?php
                /* Biaya listrik milik dokumen ini. Untuk SKP dari Surat Penawaran
                   listriknya sudah ikut dari sana (ditampilkan di atas, read-only);
                   blok ini untuk SKP perpanjangan yang tidak lewat penawaran. */
                // Dokumen BARU dari Surat Penawaran: kotak listriknya langsung
                // terisi dari penawaran itu. Dulu blok ini disembunyikan karena
                // listriknya sudah dilebur ke nilai transaksi — justru itu yang
                // membuat listrik terhitung sebagai income.
                $lDari  = (float) ($src['electricity'] ?? 0);
                $lOn    = $skp ? !empty($skp['electricity_flag']) : ($lDari > 0);
                $lTarif = (float) ($skp['electricity_monthly'] ?? 0) ?: 150000;
                $lUnit  = (int) ($skp['electricity_units'] ?? 0);
                $lTotal = $skp ? (float) ($skp['electricity_amount'] ?? 0) : $lDari;
                ?>
                <?php if (true): ?>
                <div class="wide" style="border-top:1px dashed var(--border,#e2e8f0);padding-top:10px;margin-top:2px">
                    <label style="display:flex;align-items:center;gap:7px;cursor:pointer">
                        <input type="checkbox" name="electricity_flag" id="skp_listrik_on" value="1" style="width:16px;height:16px;flex:none;margin:0" <?= $lOn ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                        Kenakan <strong>Biaya Listrik</strong> pada dokumen ini
                    </label>
                    <div id="skp_listrik_box" class="form-grid" style="margin-top:8px">
                        <div>
                            <label>Biaya Listrik Per Bulan</label>
                            <div style="display:flex;align-items:stretch">
                                <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                                <input type="text" inputmode="numeric" id="skp_listrik_tarif" value="<?= number_format($lTarif, 0, ',', '.') ?>"
                                       style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right" <?= $editable ? '' : 'disabled' ?>>
                                <input type="hidden" name="electricity_monthly" id="skp_listrik_tarif_val" value="<?= (int) $lTarif ?>">
                            </div>
                        </div>
                        <div>
                            <label>Jumlah Satuan <span class="muted" style="font-weight:400">(1 satuan = 30 hari<?= $lokasiPaket > 1 ? ' &times; 1 lokasi' : '' ?>)</span></label>
                            <select name="electricity_units" id="skp_listrik_unit" <?= $editable ? '' : 'disabled' ?>>
                                <option value="0" <?= $lUnit <= 0 ? 'selected' : '' ?>>Otomatis — ikut lama sewa</option>
                                <?php for ($u = 1; $u <= 12; $u++): ?>
                                <option value="<?= $u ?>" <?= $lUnit === $u ? 'selected' : '' ?>><?= $u ?> ×</option>
                                <?php endfor; ?>
                            </select>
                            <div class="help" id="skp_listrik_unit_info"></div>
                        </div>
                        <div>
                            <label>Total Biaya Listrik <span class="muted" style="font-weight:400">(sebelum PPN)</span></label>
                            <div style="display:flex;align-items:stretch">
                                <span style="display:flex;align-items:center;padding:0 10px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:13px;font-weight:700;color:#475569">Rp</span>
                                <input type="text" inputmode="numeric" id="skp_listrik_total" value="<?= $lTotal > 0 ? number_format($lTotal, 0, ',', '.') : '' ?>" placeholder="otomatis"
                                       style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right;font-weight:700" <?= $editable ? '' : 'disabled' ?>>
                                <input type="hidden" name="electricity_amount" id="skp_listrik_total_val" value="<?= (int) $lTotal ?>">
                            </div>
                            <div class="help" id="skp_listrik_info"></div>
                        </div>
                    </div>
                    <p class="help" style="margin-top:4px">Angka di Rincian Pembayaran di atas langsung ikut berubah.</p>
                </div>
                <?php endif; ?>
                <div><label>Grand Total (estimasi)</label><input id="skp-grand" value="<?= money($amt['grand_total']) ?>" disabled></div>
            </div>
            <?php endif; ?>

            <?php /* Pembagian income: satu dokumen sering dikerjakan beberapa sales.
                     Jumlah pembagian WAJIB pas dengan nilai kontrak — kurang atau
                     lebih sedikit pun membuat laporan per PIC tidak lagi berjumlah
                     sama dengan pendapatan properti. */ ?>
            <?php $paketSrc = !empty($src['is_bundle']); ?>
            <?php if ($paketSrc): ?>
            <h3 id="sec-pic">Pembagian Income per PIC</h3>
            <?php /* Dokumen paket tidak memakai daftar nominal: tiap komponen terbit
                     sebagai transaksinya sendiri, jadi yang menentukan income masuk ke
                     siapa adalah PEMILIK tiap komponen. Dipilih langsung di tabel
                     Komponen Paket di atas, bukan di sini — di sanalah komponennya
                     terlihat lengkap dengan kode, lokasi, dan nilainya. */ ?>
            <p class="help" style="margin-bottom:0">
                Dokumen ini berasal dari <strong>Penawaran Paket</strong>. Tiap komponen terbit sebagai
                transaksinya sendiri, jadi pembagiannya ditentukan <strong>per komponen</strong> &mdash;
                lewat kolom <strong>Income ke PIC</strong> pada tabel
                <a href="#komponen-paket">Komponen Paket</a> di atas.
                Komponen yang dibiarkan kosong ikut PIC dokumen.
            </p>
            <?php else: ?>
            <h3 id="sec-pic">Pembagian Income per PIC <span style="font-weight:400;font-size:12px;color:var(--muted)">(opsional — kosongkan bila seluruhnya milik <?= h($src['pic_name'] ?: 'PIC dokumen') ?>)</span></h3>
            <div id="bagi-box" data-acuan="<?= (int) round($nilaiAcuan) ?>">
                <table class="data" id="bagi-tabel" style="width:100%;max-width:720px">
                    <thead><tr>
                        <th style="width:52%">PIC Penerima</th>
                        <th style="width:38%">Nominal</th>
                        <th style="width:10%"></th>
                    </tr></thead>
                    <tbody>
                    <?php $barisBagi = $bagi ?: [['pic_name' => '', 'amount' => '']]; ?>
                    <?php foreach ($barisBagi as $i => $b): ?>
                    <tr>
                        <td>
                            <select name="bagi_pic[]" <?= $editable ? '' : 'disabled' ?>>
                                <option value="">— pilih PIC —</option>
                                <?php foreach ($picAktif as $pRow): $pn = $pRow['name']; ?>
                                <option value="<?= h($pn) ?>" data-lapor="<?= $pRow['di_laporan'] ? '1' : '' ?>" <?= ($b['pic_name'] ?? '') === $pn ? 'selected' : '' ?>><?= h($pn) ?><?= $pRow['di_laporan'] ? '' : ' — tidak tampil di Laporan PIC' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td>
                            <div style="display:flex;align-items:stretch">
                                <span style="display:flex;align-items:center;padding:0 9px;background:#f1f5f9;border:1px solid var(--border,#e2e8f0);border-right:none;border-radius:8px 0 0 8px;font-size:12.5px;font-weight:700;color:#475569">Rp</span>
                                <input type="text" inputmode="numeric" class="bagi-nilai" value="<?= (float) ($b['amount'] ?? 0) > 0 ? number_format((float) $b['amount'], 0, ',', '.') : '' ?>"
                                       style="border-top-left-radius:0;border-bottom-left-radius:0;flex:1;min-width:0;text-align:right" <?= $editable ? '' : 'disabled' ?>>
                                <input type="hidden" name="bagi_nominal[]" value="<?= (int) ($b['amount'] ?? 0) ?>">
                            </div>
                        </td>
                        <td style="text-align:center"><?php if ($editable): ?><button type="button" class="btn warn bagi-hapus" style="padding:4px 9px;font-size:12px">×</button><?php endif; ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($editable): ?>
                <p style="margin:8px 0 0"><button type="button" class="btn light" id="bagi-tambah" style="font-size:12.5px">+ Tambah PIC</button></p>
                <?php endif; ?>
                <div id="bagi-ringkas" style="margin-top:9px;font-size:13px"></div>
            </div>
            <?php endif; ?>

            <h3 id="sec-catatan">Catatan Internal</h3>
            <textarea name="note" rows="2" <?= $editable ? '' : 'disabled' ?>><?= h($skp['note'] ?? '') ?></textarea>

            <?php if ($editable): ?>
            <p class="help" style="margin-top:16px;color:#92400e">Submit untuk approval hanya bisa setelah <strong>Scan KTP</strong> dan <strong>Scan NPWP</strong> ada. Untuk client yang pernah dibuatkan dokumen, scan lamanya otomatis dipakai ulang (centang <strong>Pakai ulang</strong> sudah aktif) &mdash; tidak perlu unggah lagi.<br>
                <strong>Bukti Transfer</strong> tidak diunggah di sini &mdash; tempatnya di <strong>Permintaan Kontrak</strong>, sebelum berkas dikirim ke Legal.</p>
            <p class="help" style="margin-top:6px">Tombol <strong>Cetak / Simpan PDF</strong> baru muncul setelah manager menyetujui &mdash; saat itulah nomor dokumen terbit dan isinya dikunci. Sebelum itu, pakai <strong>Lihat Contoh Surat</strong> untuk melihat hasil jadinya.</p>
            <?php endif; ?>
            <?php /* Baris tombol SELALU tampil, walau dokumennya tidak bisa diedit:
                     tombol pratinjau duduk di sini, dan justru saat menunggu paraf
                     itulah pemeriksa paling butuh melihat hasil jadinya. */ ?>
            <p class="form-actions" style="margin-top:8px;display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                <?php if ($editable): ?>
                <button type="submit" onclick="document.getElementById('skp-action').value='save'" class="btn secondary">Simpan Draft</button>
                <button type="submit" onclick="document.getElementById('skp-action').value='submit'" style="background:#0369a1">Simpan & Submit untuk Approval</button>
                <a class="btn secondary" href="?r=skp">Batal</a>
                <?php endif; ?>
                <?php /* Dokumen yang masih bisa diedit: formulirnya DIKIRIM apa adanya
                         ke halaman ini sendiri dengan ?pratinjau=1, jadi suratnya
                         memperlihatkan isian di layar — termasuk yang baru diketik dan
                         belum pernah disimpan. formnovalidate supaya pratinjau tetap
                         bisa dibuka walau ada isian wajib yang belum lengkap. */ ?>
                <?php if ($editable): ?>
                <button type="submit" formaction="?r=skp_form&<?= $prevQ ?>&pratinjau=1" formtarget="pratinjau-surat"
                        formnovalidate class="btn light"
                        style="background:#ecfdf5;color:#065f46;border-color:#a7f3d0"
                        title="Surat contoh bercap &quot;CONTOH — BELUM SAH&quot;, dari isian yang sedang diketik">👁 Lihat Contoh Surat</button>
                <?php else: ?>
                <?php /* Terkunci: seluruh isian dimatikan, jadi pengiriman formulir akan
                         kosong. Yang dibuka dokumen tersimpannya. */ ?>
                <a class="btn light" style="background:#ecfdf5;color:#065f46;border-color:#a7f3d0"
                   href="?r=skp_form&<?= $prevQ ?>&pratinjau=1" target="_blank" rel="noopener"
                   title="Surat contoh bercap &quot;CONTOH — BELUM SAH&quot;, tanpa nomor dokumen">👁 Lihat Contoh Surat</a>
                <?php endif; ?>
                <?php /* Draft yang belum jadi apa-apa boleh dibuang di sini juga.
                         Tanpa ini, perpanjangan yang ditinggal di tengah jalan
                         menumpuk sebagai draft kosong di daftar dokumen — dan
                         transaksinya ikut menggantung tanpa nilai. */ ?>
                <?php if ($buangDraft): ?>
                <?php /* Tombol milik formulir INI, bukan <form> sendiri.
                         HTML tidak mengizinkan form di dalam form: browser membuang
                         tag form bagian dalam, dan tombolnya ikut terkirim ke
                         ?r=skp_save — draft yang dibuang justru tersimpan.
                         formaction mengarahkannya ke rute yang benar; _csrf dan id
                         sudah dibawa formulir ini. formnovalidate supaya draft yang
                         isiannya belum lengkap tetap bisa dibuang. */ ?>
                <button type="submit" formaction="?r=skp_discard" formnovalidate
                        class="btn light" style="background:#fef2f2;color:#991b1b;border-color:#fecaca"
                        onclick="return confirm('Buang draft ini beserta transaksinya? Tidak ada nilai yang terhitung dari dokumen ini.')">Buang Draft</button>
                <?php endif; ?>
            </p>
        </form>

        <?php
        _skp_form_proses($bahanForm);
        _skp_form_skrip($bahanForm);
    });
}

/**
 * Kotak "Periode dibayar di muka" dan "Cetak jadwal" mengikuti bentuk rincian.
 *
 * Skrip formulir dokumen dipisah ke fungsi sendiri-sendiri karena dipakai DUA
 * tampilan: formulir baru (skp_form_baru.php) dan formulir lama. Hitungannya
 * satu, jadi angka di kedua layar tidak bisa berbeda.
 */
function _skp_skrip_bentuk(): void
{
    ?>
            <script>
            /* Kotak "Periode Dibayar di Muka" hanya berarti bila jadwalnya memang
               dicetak: selalu pada bentuk Per bulan, dan pada bentuk Ringkas hanya
               bila "Cetak Jadwal Pembayaran" dicentang. Centangnya sendiri tidak
               berarti pada bentuk Per bulan, jadi di sana ia disembunyikan. */
            (function () {
                var s = document.getElementById('skp_rincian_gaya'),
                    b = document.getElementById('skp_dp_box'),
                    j = document.getElementById('skp_jadwal_box'),
                    c = document.getElementById('skp_jadwal_bayar');
                if (!s || !b) return;
                var dp = b.querySelector('select[name="dp_periode"]');
                var ikut = function () {
                    var bulanan = s.value === 'bulanan';
                    if (j) j.style.display = bulanan ? 'none' : '';
                    b.style.display = (bulanan || (c && c.checked)) ? '' : 'none';
                };
                s.addEventListener('change', ikut);
                if (c) c.addEventListener('change', function () {
                    /* Dicentang sementara periodenya masih "tidak dicetak" berarti
                       tidak ada yang tercetak sama sekali — yang mencentangnya jelas
                       tidak bermaksud begitu. Diisi 2 (pertama & terakhir), tetap
                       bisa diubah. */
                    if (c.checked && dp && parseInt(dp.value, 10) <= 0) dp.value = '2';
                    ikut();
                });
                ikut();
            })();
            </script>
    <?php
}

/** Pembulatan PPN menurut centangnya. Harus dimuat sebelum _skp_form_skrip(). */
function _skp_skrip_bulat(): void
{
    ?>
                    <script>
                    /* Dipakai semua hitungan di layar formulir ini. Dibuat di sini,
                       tepat di sebelah centangnya, supaya tidak ada tempat yang
                       membulatkan dengan cara berbeda. */
                    window.claraBulatPpn = function (v) {
                        var c = document.getElementById('skp_ppn_bawah');
                        return (c && c.checked) ? Math.floor(v) : Math.round(v);
                    };
                    (function () {
                        var c = document.getElementById('skp_ppn_bawah');
                        if (c) c.addEventListener('change', function () {
                            var p = document.getElementById('skp_ppn');
                            if (p) p.dispatchEvent(new Event('change', { bubbles: true }));
                        });
                    })();
                    </script>
    <?php
}

/**
 * Panel sesudah formulir: revisi, alur persetujuan, pengakuan nilai, keputusan,
 * dan tanda tangan client. Masing-masing punya <form> sendiri, jadi HARUS
 * dipanggil di luar formulir dokumennya.
 */
function _skp_form_proses(array $bahanForm): void
{
    extract($bahanForm);
    ?>
        <?php /* ── Permintaan revisi ──────────────────────────────────────────
                 Dokumen yang sudah disetujui memang dikunci. Tetapi selama client
                 BELUM menandatangani, koreksi lebih masuk akal diperbaiki
                 daripada dokumennya dibatalkan lalu dibuat ulang. */ ?>
        <?php if ($skp && ($revBolehAjukan || $revPending || $revRiwayat)): ?>
        <div class="panel" style="margin-top:12px;border:1px solid #ddd6fe;background:#f5f3ff">
            <h3 style="margin-top:0;color:#5b21b6">Permintaan Revisi<?= (int) ($skp['revisi_ke'] ?? 0) > 0 ? ' <span class="badge" style="background:#ede9fe;color:#5b21b6">dokumen ini sudah revisi ke-' . (int) $skp['revisi_ke'] . '</span>' : '' ?></h3>

            <?php if ($revPending): ?>
            <div style="background:#fff;border:1px solid #ddd6fe;border-radius:8px;padding:10px 13px;margin-bottom:9px">
                <div style="font-weight:700;color:#5b21b6">Menunggu keputusan <?= h($revTahap['label'] ?? 'penanggung jawab revisi') ?></div>
                <div style="font-size:12.5px;margin-top:3px">Diajukan <strong><?= h($revPending['requested_by'] ?: '-') ?></strong>
                    <?= h(substr((string) $revPending['requested_at'], 0, 16)) ?><br>
                    Alasan: <?= h($revPending['alasan']) ?></div>
            </div>
                <?php if ($revBolehPutus): ?>
                <form method="post" action="?r=skp_revision_decide" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int) $skp['id'] ?>">
                    <input name="decision_note" placeholder="Catatan (opsional)" style="width:230px;max-width:100%">
                    <button type="submit" name="keputusan" value="setuju" style="background:#6d28d9"
                        onclick="return confirm('Setujui permintaan revisi ini?\n\nDokumen dibuka kembali untuk PIC. Nomornya TETAP, tetapi setelah diperbaiki harus menempuh alur persetujuan dari awal lagi, dan tautan tanda tangan yang lama dimatikan.')">✓ Setujui Revisi</button>
                    <button type="submit" name="keputusan" value="tolak" class="btn warn"
                        onclick="return confirm('Tolak permintaan revisi ini? Dokumen tetap seperti semula.')">✗ Tolak Permintaan</button>
                </form>
                <?php else: ?>
                <p class="help" style="margin:0">Keputusannya ada pada <strong><?= h($revTahap['label'] ?? 'penanggung jawab revisi') ?></strong>.</p>
                <?php endif; ?>
            <?php elseif ($revBolehAjukan): ?>
            <p style="margin:0 0 8px;font-size:12.5px">Dokumen sudah disetujui tetapi <strong>belum ditandatangani client</strong>, jadi masih bisa diperbaiki.
               Permintaan akan dikirim ke <strong><?= h($revTahap['label'] ?? 'pemegang izin approval') ?></strong>; kalau disetujui, dokumen terbuka kembali untuk Anda edit.</p>
            <form method="post" action="?r=skp_revision_request" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int) $skp['id'] ?>">
                <input name="alasan" placeholder="Apa yang perlu diperbaiki" style="width:300px;max-width:100%" required>
                <button type="submit" style="background:#6d28d9">Ajukan Revisi</button>
            </form>
            <?php endif; ?>

            <?php $revSelesai = array_values(array_filter($revRiwayat, fn($r) => $r['status'] !== 'pending')); ?>
            <?php if ($revSelesai): ?>
            <div class="table-wrap" style="margin-top:9px">
                <table style="max-width:760px;font-size:12.5px">
                    <thead><tr><th>Diajukan</th><th>Alasan</th><th>Keputusan</th><th>Oleh</th></tr></thead>
                    <tbody>
                    <?php foreach ($revSelesai as $r): ?>
                    <tr>
                        <td style="white-space:nowrap"><?= h(substr((string) $r['requested_at'], 0, 16)) ?><br><span class="muted"><?= h($r['requested_by'] ?: '-') ?></span></td>
                        <td><?= h($r['alasan']) ?></td>
                        <td style="font-weight:700;color:<?= $r['status'] === 'approved' ? '#15803d' : '#b91c1c' ?>"><?= $r['status'] === 'approved' ? 'Disetujui' : 'Ditolak' ?>
                            <?= $r['decision_note'] ? '<br><span class="muted" style="font-weight:400">' . h($r['decision_note']) . '</span>' : '' ?></td>
                        <td style="white-space:nowrap"><?= h($r['decided_by'] ?: '-') ?><br><span class="muted"><?= h(substr((string) ($r['decided_at'] ?? ''), 0, 16)) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php elseif ($skp && !$terhapus && ($skp['status'] ?? '') === 'signed'): ?>
        <div class="panel" style="margin-top:12px;color:var(--muted);font-size:12.5px">
            Dokumen sudah <strong>ditandatangani client</strong> &mdash; tidak bisa direvisi lagi.
            Bila memang ada perubahan, terbitkan dokumen baru.
        </div>
        <?php endif; ?>

        <?php /* ── Rantai persetujuan ────────────────────────────────────────
                 Tahapnya diatur per properti (Master Data → Alur Approval).
                 Tanpa pengaturan, tampil seperti dulu: satu tahap ke manager. */ ?>
        <?php if ($skp && ($alur || $alurJejak)): ?>
        <div class="panel" style="margin-top:12px">
            <h3 style="margin-top:0">Alur Persetujuan</h3>
            <?php if ($alur): ?>
            <?php /* Stepper: satu baris bulatan bernomor yang terhubung garis.
                     Keadaan tiap tahap dibaca dari warnanya, bukan dari kalimat —
                     hijau sudah lewat, kuning sedang ditunggu, abu-abu belum
                     giliran. Karena itu tidak ada lagi spanduk "masih menunggu
                     ..." di bawahnya: isinya persis sama dengan yang sudah
                     terbaca di sini. */ ?>
            <?php $nAlur = count($alur); ?>
            <div style="display:flex;align-items:flex-start;margin:2px 0 4px">
                <?php foreach ($alur as $i => $tp):
                    // Tahap yang sedang menunggu ditentukan lebih dulu, lalu
                    // dikeluarkan dari hitungan "sudah lewat" — kalau tidak,
                    // rantai yang dipendekkan membuat tahap terakhir tampil
                    // hijau "selesai" padahal tombolnya masih menunggu.
                    $kini   = $alurTahap && $alurTahap['step_no'] === $tp['step_no'] && $skp['status'] === 'submitted';
                    // Dokumen lama terbit SEBELUM rantai ini ada: approval_level-nya
                    // hasil backfill, bukan bukti. Menampilkannya hijau "selesai"
                    // sama dengan mengarang bahwa seseorang sudah memeriksanya.
                    $tanpaBukti = !$alurJejak && (int) ($skp['approval_level'] ?? 0) >= 99;
                    $lewat  = !$kini && !$tanpaBukti && ($i < (int) ($skp['approval_level'] ?? 0) || in_array($skp['status'], ['approved','signed'], true));
                    $bulat  = $lewat ? ['#166534', '#bbf7d0'] : ($kini ? ['#fff', '#f59e0b'] : ['#94a3b8', '#e2e8f0']);
                    $garisKiri  = $lewat || $kini ? '#bbf7d0' : '#e2e8f0';
                    $garisKanan = $lewat ? '#bbf7d0' : '#e2e8f0';
                    $ket = $lewat ? 'Selesai' : ($kini ? 'Menunggu' : ($tanpaBukti ? 'Sebelum alur ini' : 'Belum giliran'));
                ?>
                <div style="flex:1;min-width:0;text-align:center;position:relative;padding:0 2px">
                    <?php if ($i > 0): ?><div style="position:absolute;left:0;right:50%;top:12px;height:2px;background:<?= $garisKiri ?>"></div><?php endif; ?>
                    <?php if ($i < $nAlur - 1): ?><div style="position:absolute;left:50%;right:0;top:12px;height:2px;background:<?= $garisKanan ?>"></div><?php endif; ?>
                    <div style="position:relative;width:26px;height:26px;margin:0 auto;border-radius:50%;
                                background:<?= $bulat[1] ?>;color:<?= $bulat[0] ?>;font-weight:800;font-size:12px;
                                line-height:26px"><?= $lewat ? '&#10003;' : (int) $tp['step_no'] ?></div>
                    <div style="font-weight:700;font-size:12.5px;margin-top:5px;line-height:1.3"><?= h($tp['label']) ?></div>
                    <div style="font-size:11px;color:<?= $kini ? '#b45309' : 'var(--muted)' ?>;line-height:1.35">
                        <?= $kini ? '<strong>' . h($ket) . '</strong>' : h($ket) ?><?= $tp['pic_name'] ? ' &middot; ' . h($tp['pic_name']) : '' ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($alurJejak): ?>
            <?php /* Riwayat sebagai garis waktu, bukan tabel lima kolom: judul
                     kolom dan tanda "—" untuk catatan kosong dulu memakan lebih
                     banyak ruang daripada isinya sendiri. */ ?>
            <div style="margin-top:12px;border-top:1px solid #e2e8f0;padding-top:9px">
                <div style="font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;margin-bottom:5px">Riwayat</div>
                <?php foreach ($alurJejak as $k => $j):
                    $lbl = ['paraf' => 'Diparaf', 'approve' => 'Disetujui', 'tolak' => 'Dikembalikan ke PIC',
                            'kembali' => 'Dikembalikan ke tahap sebelumnya', 'batal' => 'Kesepakatan dibatalkan',
                            'ulang' => 'Alur diubah — diulang'][$j['action']] ?? $j['action'];
                    $w = in_array($j['action'], ['tolak', 'batal', 'kembali'], true) ? '#b91c1c'
                       : ($j['action'] === 'ulang' ? '#b45309' : '#15803d');
                    $jam = strtotime((string) $j['created_at']); ?>
                <div style="display:flex;gap:9px;padding:4px 0<?= $k ? ';border-top:1px solid #f1f5f9' : '' ?>">
                    <span style="flex:none;width:7px;height:7px;border-radius:50%;background:<?= $w ?>;margin-top:6px"></span>
                    <div style="flex:1;min-width:0;font-size:12.5px;line-height:1.45">
                        <strong style="color:<?= $w ?>"><?= h($lbl) ?></strong>
                        <span style="color:var(--muted)">&middot; <?= h($j['approver_name'] ?: '-') ?><?= $j['role_name'] ? ' (' . h($j['role_name']) . ')' : '' ?>
                            &middot; <?= $jam ? h(date('d/m/Y H:i', $jam)) : '-' ?></span>
                        <?php if (trim((string) ($j['note'] ?? '')) !== ''): ?>
                        <div style="color:#475569;font-size:12px">&ldquo;<?= h($j['note']) ?>&rdquo;</div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php /* Ringkasan pengakuan untuk PEMERIKSA.
                 Cara nilai dibukukan ke bulan — dibagi rata atau sekaligus, bulan
                 mana berapa — tidak tercetak di surat mana pun, karena itu memang
                 urusan internal. Akibatnya yang menyetujui kontrak 3 bulan tidak
                 punya cara melihatnya tanpa membuka formulirnya baris demi baris.
                 Hanya untuk dokumen Gudang/Media: di sanalah pengaturannya tinggal. */ ?>
        <?php if ($skp && $standalone && in_array($skp['status'] ?? '', ['submitted', 'approved', 'signed'], true)):
            $akuiRingkas = skp_periode_akui($src);
            $sebarR = skp_sebar($src);
            $simpanR = json_decode((string) ($src['recognition_json'] ?? ''), true);
            if (is_array($simpanR) && $simpanR) $akuiRingkas = $simpanR + $akuiRingkas;
            ksort($akuiRingkas);
        ?>
        <div class="panel" style="margin-top:12px;border:1px solid #c7d2fe;background:#eef2ff">
            <h3 style="margin-top:0;color:#3730a3">Pengakuan Nilai <span style="font-weight:400;font-size:12px;color:#4338ca">— tidak tercetak di surat, untuk pemeriksa</span></h3>
            <p style="margin:0 0 6px;font-size:12.5px;color:#312e81">
                <strong><?= $sebarR ? 'Dibagi rata ke ' . count($akuiRingkas) . ' bulan' : 'Diakui sekaligus di 1 bulan' ?></strong>
                <?php if ($sebarR): ?>&middot; tiap siklus di <strong><?= ($src['cycle_recognition'] ?? '') === 'cycle_end' ? 'bulan akhir' : 'bulan awal' ?></strong><?php endif; ?>
                <?php if (!empty($src['prorata_kalender'])): ?>&middot; <strong>prorata bulan kalender</strong><?php endif; ?>
                &middot; <?= !empty($src['recurring_flag']) || $sebarR ? '<strong>Recurring</strong>' : 'bukan Recurring' ?>
            </p>
            <?php if ($akuiRingkas): ?>
            <table class="data" style="width:auto;min-width:320px;font-size:12px">
                <thead><tr><th>Bulan</th><th style="text-align:right">Nominal Diakui</th></tr></thead>
                <tbody>
                <?php $jmlR = 0.0; foreach ($akuiRingkas as $pkR => $nR): $jmlR += (float) $nR; ?>
                    <tr><td><?= h(skp_nama_periode((string) $pkR)) ?></td><td style="text-align:right"><?= money((float) $nR) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><td style="font-weight:700">Jumlah</td><td style="text-align:right;font-weight:700"><?= money($jmlR) ?></td></tr></tfoot>
            </table>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($skp && $skp['status'] === 'submitted' && $alurBoleh): ?>
        <div class="panel" style="margin-top:12px;border:1px solid #bae6fd;background:#f0f9ff">
            <h3 style="margin-top:0;color:#0369a1"><?= $alurAkhir ? 'Persetujuan Akhir' : 'Paraf ' . h($alurTahap['label'] ?? '') ?></h3>
            <?php /* Stepper di atas sudah memperlihatkan tahap berikutnya siapa,
                     jadi di sini cukup akibat parafnya saja. */ ?>
            <?php if (!$alurAkhir): ?>
            <p style="margin:0 0 8px;font-size:12.5px;color:#0c4a6e">Paraf Anda <strong>belum menerbitkan nomor dokumen</strong>.</p>
            <?php endif; ?>
            <?php if ($alurWakil): ?>
            <p style="margin:0 0 8px;font-size:12.5px;color:#92400e">Anda bertindak <strong>mewakili <?= h($alurTahap['label'] ?? '') ?></strong>. Hal ini akan tercatat di jejak persetujuan.</p>
            <?php endif; ?>
            <form method="post" action="?r=skp_approve" style="display:inline-flex;gap:8px;align-items:center;flex-wrap:wrap">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int)$skp['id'] ?>">
                <input name="approval_note" placeholder="Catatan (opsional)" style="width:230px;max-width:100%">
                <button type="submit" onclick="return confirm('<?= $alurAkhir ? 'Setujui dokumen ini? Nomor akan terbit dan nilai dikunci.' : 'Paraf dokumen ini dan teruskan ke tahap berikutnya?' ?>')"><?= $alurAkhir ? '✓ Setujui' : '✓ Paraf & Teruskan' ?></button>
            </form>
            <?php
            // Dua cara menolak, dan pemeriksa tahap mana pun berhak atas keduanya:
            //   - turun SATU TAHAP ke pemeriksa sebelumnya (kalau ada), untuk
            //     diperiksa ulang tanpa mengubah isi dokumen;
            //   - TOLAK KE PIC, kalau isinya memang salah dan harus diperbaiki
            //     pembuatnya.
            // Di tahap pertama keduanya sama saja, jadi cukup satu tombol.
            $lvlKini = (int) ($skp['approval_level'] ?? 0);
            $keBawah = $lvlKini > 0 ? ($alur[$lvlKini - 1] ?? null) : null;
            $konfPic = 'Tolak dokumen ini dan kembalikan ke PIC untuk diperbaiki?'
                     . '\n\nDokumen jatuh ke status Ditolak dan harus diajukan ulang dari awal.'
                     . '\nAlokasi bulanannya dilepas dari laporan sampai disetujui kembali.'
                     . '\nKesepakatannya TIDAK dibatalkan.'
                     . '\n\nBerkas lampiran tidak bisa diganti setelah dokumen terkunci — scan yang salah'
                     . '\nharus lewat penolakan ini supaya perubahannya tercatat.';
            ?>
            <form method="post" action="?r=skp_reject" style="display:inline-flex;gap:8px;align-items:center;margin-left:10px;flex-wrap:wrap">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int)$skp['id'] ?>">
                <input name="reject_note" placeholder="Alasannya (wajib)" style="width:250px;max-width:100%" required>
                <?php if ($keBawah): ?>
                <button type="submit" class="btn warn"
                        <?php /* Teksnya dititipkan di data-konfirm, bukan ditulis langsung
                                 ke dalam string JavaScript. h() memang mengubah ' jadi &#039;,
                                 tetapi peramban men-decode entitas itu SEBELUM JavaScript
                                 dibaca — sehingga nama jabatan yang mengandung kutip bisa
                                 memutus string dan menyisipkan kode. Lewat dataset, isinya
                                 dibaca sebagai teks biasa. */ ?>
                        data-konfirm="<?= h('Kembalikan dokumen ini ke ' . $keBawah['label'] . " untuk diperiksa ulang?\n\nIsi dokumen, nilai, dan transaksinya TIDAK diubah.") ?>"
                        onclick="return confirm(this.dataset.konfirm)">↩ Kembalikan ke <?= h($keBawah['label']) ?></button>
                <?php endif; ?>
                <button type="submit" name="ke_pic" value="1" class="btn warn" style="background:#b91c1c"
                        onclick="return confirm('<?= $konfPic ?>')">✗ Tolak &amp; kembalikan ke PIC</button>
            </form>
            <?php /* Urutan tahapnya tidak disebut lagi di sini — stepper di atas
                     sudah menggambarkannya, dan mengulangnya sebagai kalimat
                     membuat panel ini penuh tulisan yang sama. */ ?>
            <p class="help" style="margin:8px 0 0">
               <?php if ($keBawah): ?>
               <strong>Kembalikan</strong> = turun satu tahap ke <?= h($keBawah['label']) ?>, isi dokumen tidak diubah.
               <strong>Tolak</strong> = balik ke PIC untuk diperbaiki, lalu diajukan dari awal.
               <?php else: ?>
               <strong>Tolak</strong> = balik ke PIC untuk diperbaiki. Kesepakatannya tidak dibatalkan.
               <?php endif; ?></p>
        </div>

        <?php /* Membatalkan kesepakatan adalah tindakan tersendiri, wewenang
                 tahap terakhir — supaya "tolak untuk revisi" tidak lagi
                 mematikan transaksi yang sebenarnya masih berjalan. */ ?>
        <?php if ($alurAkhir): ?>
        <details class="panel" style="margin-top:10px;border:1px solid #fecaca;background:#fef2f2">
            <summary style="cursor:pointer;font-weight:700;color:#991b1b">Kesepakatannya memang tidak jadi? &mdash; Batalkan</summary>
            <p class="help" style="margin:8px 0;color:#991b1b">Berbeda dengan Tolak. Pembatalan <strong>mematikan transaksinya</strong>
               dan menghapusnya dari laporan. Dipakai bila client memang mundur, bukan bila dokumennya perlu diperbaiki.</p>
            <form method="post" action="?r=skp_cancel_deal" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int)$skp['id'] ?>">
                <input name="cancel_note" placeholder="Alasan pembatalan (wajib)" style="width:260px;max-width:100%" required>
                <button type="submit" class="btn warn" style="background:#991b1b" onclick="return confirm('Batalkan kesepakatan ini?\n\nTransaksinya DIHAPUS dari laporan dan tidak bisa dikembalikan sendiri.')">Batalkan Kesepakatan</button>
            </form>
        </details>
        <?php endif; ?>
        <?php elseif ($terhapus): /* keterangannya sudah di atas */ ?>
        <?php elseif ($skp && $skp['status'] === 'submitted'): ?>
        <div class="panel" style="margin-top:12px;background:#fffbeb;border:1px solid #fde68a;color:#92400e">
            <strong>&#9203; <?= h($alurKet ?: 'Masih menunggu persetujuan Manager.') ?></strong>
        </div>
        <?php elseif ($skp && in_array($skp['status'], ['approved', 'signed'], true)):
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
            $signUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/?r=skp_sign&token=' . ($skp['sign_token'] ?? '');
            // Nama dokumen di pesan WhatsApp ikut jenisnya — Media memakai
            // "Form Utilities", bukan "Surat Konfirmasi Pameran".
            $dt = (string) ($skp['doc_type'] ?? 'skp');
            $docShort = skp_doc_title($dt) . ' (' . skp_doc_short($dt) . ')';
            $waMsg = "Yth. " . ($skp['cp_name'] ?: 'Bapak/Ibu') . ",\n\n"
                . "Berikut " . $docShort . " No. " . $skp['skp_no'] . " untuk " . ($src['company_name'] ?? '-') . " dari Management e-Walk & Pentacity Mall Balikpapan.\n\n"
                . "Mohon dapat ditinjau dan ditandatangani secara online melalui tautan berikut:\n" . $signUrl . "\n\n"
                . "Tautan ini aman dan khusus untuk Anda. Terima kasih.";
            $waText = rawurlencode($waMsg);
        ?>
        <div class="panel" style="margin-top:12px;background:#f0fdf4;border:1px solid #bbf7d0;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <div><strong style="color:#166534">Disetujui</strong> — No. <strong><?= h($skp['skp_no']) ?></strong> oleh <?= h($skp['approved_by']) ?> (<?= h(substr($skp['approved_at'], 0, 16)) ?>).</div>
            <a class="btn" href="?r=skp_print&id=<?= (int)$skp['id'] ?>" target="_blank">🖨 Cetak / Simpan PDF</a>
            <?php /* Perpanjangan untuk Gudang & Media. Modul ini tidak lewat Surat
                     Penawaran, jadi "Recurring" tidak punya arti apa-apa
                     tanpa tombol yang benar-benar meneruskan kontraknya — dan
                     periode berikutnya selama ini diketik ulang dari nol. */ ?>
            <?php if (!empty($skp['module']) && empty($skp['offer_id']) && (!empty($skp['recurring_flag']) || skp_sebar($src)) && can('manage_skp')): ?>
            <a class="btn light" style="border-color:#0369a1;color:#0369a1"
               href="?r=skp_form&module=<?= h((string) $skp['module']) ?>&lanjut=<?= (int) $skp['id'] ?>"
               title="Buat dokumen periode berikutnya — client, unit, tarif, dan pengaturan pengakuan tersalin, tanggalnya sudah dimajukan">🔄 Buat Periode Berikutnya</a>
            <?php endif; ?>
            <?php if ($skp['status'] === 'signed' && can('manage_skp')): ?>
            <a class="btn" style="background:#7c3aed;margin-left:auto" href="?r=contract_request_form&skp_id=<?= (int)$skp['id'] ?>">→ Ajukan Kontrak ke Legal</a>
            <?php endif; ?>
        </div>
        <div class="panel" style="margin-top:12px;border:1px solid #bae6fd;background:#f0f9ff">
            <h3 style="margin-top:0;color:#0369a1">Tanda Tangan Customer</h3>
            <?php if ($skp['status'] === 'signed'): ?>
                <?php if (($skp['sign_method'] ?? 'online') === 'wet'): ?>
                <p style="margin:0;color:#166534">✓ <strong>Ditandatangani</strong> (dari dokumen terunggah) a.n. <strong><?= h($skp['sign_name']) ?></strong> pada <?= h(substr($skp['signed_at'], 0, 16)) ?>.
                    <?php if (!empty($skp['signed_doc_path'])): ?> <a class="btn light" href="<?= h(upload_url($skp['signed_doc_path'])) ?>" target="_blank">Lihat Dokumen ber-TTD</a><?php endif; ?></p>
                <?php else: ?>
                <p style="margin:0;color:#166534">✓ <strong>Ditandatangani online</strong> oleh <strong><?= h($skp['sign_name']) ?></strong> pada <?= h(substr($skp['signed_at'], 0, 16)) ?> (IP <?= h($skp['sign_ip']) ?>).</p>
                <?php endif; ?>
            <?php else: ?>
                <p style="margin:0 0 8px;color:#374151"><strong>Opsi A — TTD online.</strong> Kirim tautan ini ke customer. Setelah ditandatangani, dokumen final lengkap dengan TTD.</p>
                <textarea id="skp-wa-msg" style="position:absolute;left:-9999px" readonly><?= h($waMsg) ?></textarea>
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                    <input id="skp-sign-url" value="<?= h($signUrl) ?>" readonly style="flex:1;min-width:260px;font-size:12px" onclick="this.select()">
                    <button type="button" class="btn light" onclick="claraCopyText(document.getElementById('skp-sign-url').value,this,'Tersalin ✓')">Salin Link</button>
                    <button type="button" class="btn light" onclick="claraCopyText(document.getElementById('skp-wa-msg').value,this,'Pesan tersalin ✓')">Salin Pesan</button>
                    <a class="btn" style="background:#16a34a" target="_blank" href="https://wa.me/?text=<?= $waText ?>">Kirim via WhatsApp</a>
                </div>
                <?php /* Masa berlaku tautan disebut terang-terangan. Sebelumnya
                         tertulis "berlaku sampai dokumen ditandatangani", padahal
                         tokennya kedaluwarsa 30 hari — dan client yang mengklik
                         sesudah itu hanya melihat halaman 410 tanpa ada yang tahu. */ ?>
                <?php
                $kadaluarsa = sign_token_expired($skp['sign_token_expires_at'] ?? null);
                $sampai = !empty($skp['sign_token_expires_at'])
                    ? date('d/m/Y', strtotime((string) $skp['sign_token_expires_at'])) : '';
                ?>
                <?php if ($kadaluarsa): ?>
                <div style="margin:10px 0 0;padding:10px 14px;border-radius:8px;border:1px solid #fecaca;background:#fef2f2;color:#991b1b;font-size:12.5px;line-height:1.5">
                    <strong>Tautan ini sudah kedaluwarsa</strong> (<?= h($sampai) ?>). Client yang mengkliknya hanya melihat
                    halaman &ldquo;tautan tidak berlaku&rdquo;. Terbitkan yang baru, lalu kirim ulang.
                    <form method="post" action="?r=skp_sign_token_baru" style="display:inline;margin-left:6px"
                          onsubmit="return confirm('Terbitkan tautan tanda tangan baru? Tautan lama langsung tidak berlaku.')">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="id" value="<?= (int) $skp['id'] ?>">
                        <button type="submit" class="btn" style="background:#b91c1c">Terbitkan Ulang Tautan</button>
                    </form>
                </div>
                <?php endif; ?>
                <p style="margin:8px 0 0;font-size:11.5px;color:#64748b">Tautan bersifat rahasia<?= $sampai !== '' && !$kadaluarsa ? ' &amp; berlaku sampai <strong>' . h($sampai) . '</strong>' : '' ?>. <strong>Jika lewat WhatsApp Desktop hanya link yang terkirim</strong>, gunakan <strong>Salin Pesan</strong> lalu tempel (paste) di chat — teks lengkap akan ikut.
                <?php if (!$kadaluarsa): ?>
                    <form method="post" action="?r=skp_sign_token_baru" style="display:inline"
                          onsubmit="return confirm('Terbitkan tautan tanda tangan baru? Tautan lama langsung tidak berlaku.')">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="id" value="<?= (int) $skp['id'] ?>">
                        <button type="submit" class="btn light" style="padding:1px 8px;font-size:11px">Terbitkan ulang</button>
                    </form>
                <?php endif; ?></p>
                <hr style="margin:14px 0;border:none;border-top:1px dashed #bae6fd">
                <p style="margin:0 0 8px;color:#374151"><strong>Opsi B — unggah dokumen yang sudah ditandatangani.</strong> Kirim/cetak dokumennya, minta customer menandatangani, lalu unggah kembali <strong>PDF</strong> (atau foto/scan) yang sudah ber-TTD di sini. Hasilnya sama dengan Opsi A.</p>
                <form method="post" action="?r=skp_sign_upload" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end" onsubmit="return confirm('Tandai dokumen ini sudah ditandatangani sesuai berkas yang diunggah? Status menjadi final.')">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int)$skp['id'] ?>">
                    <div><label style="font-size:12px;font-weight:700;display:block">Nama Penanda Tangan</label><input name="sign_name" required placeholder="Nama customer" value="<?= h($skp['cp_name'] ?? '') ?>" style="min-width:200px"></div>
                    <div><label style="font-size:12px;font-weight:700;display:block">Dokumen sudah ber-TTD (pdf/foto/jpg/png, ≤8MB)</label><input type="file" name="signed_doc" accept="image/*,.pdf" required></div>
                    <button type="submit" class="btn" style="background:#0369a1">Unggah &amp; Tandai TTD</button>
                </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    <?php
}

/** Hitungan di layar: listrik, rincian, deposit, dan pembagian income. */
function _skp_form_skrip(array $bahanForm): void
{
    extract($bahanForm);
    ?>
        <script>
        // ── Biaya listrik pada dokumen ini ──────────────────────────────────
        // Pola sama dengan Surat Penawaran: tarif × satuan, boleh dipilih
        // satuannya, dan Total yang diketik sendiri menang atas hitungan.
        (function () {
            var on = document.getElementById('skp_listrik_on');
            if (!on) return;
            var box = document.getElementById('skp_listrik_box'),
                tarif = document.getElementById('skp_listrik_tarif'), tarifVal = document.getElementById('skp_listrik_tarif_val'),
                unit = document.getElementById('skp_listrik_unit'), unitInfo = document.getElementById('skp_listrik_unit_info'),
                tot = document.getElementById('skp_listrik_total'), totVal = document.getElementById('skp_listrik_total_val'),
                info = document.getElementById('skp_listrik_info'),
                HARI = <?= (int) $days ?>,
                // Dokumen paket: listrik dikenakan per booth, jadi hitungan
                // otomatisnya dikalikan jumlah lokasinya — sama persis dengan
                // skp_listrik_satuan() di sisi server, supaya kotak di formulir
                // dan angka di surat tidak pernah berbeda.
                LOKASI = <?= (int) $lokasiPaket ?>;
            if (tot && tot.value.replace(/\D/g, '') !== '') tot.dataset.manual = '1';
            function ang(el) { return el ? parseInt((el.value || '').replace(/\D/g, ''), 10) || 0 : 0; }
            function rp(x) { return 'Rp ' + (x || 0).toLocaleString('id-ID'); }
            function bulanOtomatis() { return HARI > 0 ? Math.max(1, Math.round(HARI / 30)) : 1; }
            function satuanOtomatis() { return bulanOtomatis() * Math.max(1, LOKASI); }
            function gambar() {
                box.style.display = on.checked ? '' : 'none';
                if (!on.checked) { tarifVal.value = 0; totVal.value = 0; return; }
                var pilih = parseInt(unit.value, 10) || 0;
                var n = pilih > 0 ? pilih : satuanOtomatis();
                var t = ang(tarif);
                tarifVal.value = t;
                var manual = tot.dataset.manual === '1', isiManual = manual ? ang(tot) : 0;
                if (!manual) tot.value = (n * t).toLocaleString('id-ID');
                var dipakai = isiManual > 0 ? isiManual : n * t;
                totVal.value = isiManual > 0 ? isiManual : 0;
                unit.disabled = isiManual > 0;
                var ppn = window.claraBulatPpn(dipakai * 11 / 12 * 0.12);
                if (unitInfo) unitInfo.textContent = isiManual > 0 ? 'Diabaikan — Total diisi sendiri.'
                    : (pilih > 0 ? 'Dipilih sendiri. Otomatisnya ' + satuanOtomatis() + ' ×.'
                        : (LOKASI > 1 ? HARI + ' hari × ' + LOKASI + ' lokasi → ' + n + ' ×'
                                      : HARI + ' hari → ' + n + ' ×'));
                if (info) {
                    info.innerHTML = (isiManual > 0 ? 'Diisi sendiri, ' : n + ' × ' + rp(t) + ' · ')
                        + '<b>belum termasuk PPN</b> · PPN 12% ' + rp(ppn) + ' · dibayar ' + rp(dipakai + ppn)
                        + (isiManual > 0 ? ' — <a href="#" id="skp_listrik_auto">pakai hitungan otomatis</a>' : '');
                    var lk = document.getElementById('skp_listrik_auto');
                    if (lk) lk.addEventListener('click', function (e) { e.preventDefault(); tot.dataset.manual = ''; gambar(); });
                }
            }
            [tarif, tot].forEach(function (el) {
                if (!el) return;
                el.addEventListener('input', function () {
                    var raw = this.value.replace(/\D/g, '');
                    this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                    if (this === tot) this.dataset.manual = '1';
                    gambar();
                });
            });
            if (tot) tot.addEventListener('blur', function () {
                if (this.value.replace(/\D/g, '') === '') { this.dataset.manual = ''; gambar(); }
            });
            on.addEventListener('change', gambar);
            unit.addEventListener('change', gambar);
            gambar();

            var _gambar = gambar;
            gambar = function () { _gambar(); if (window.claraHitungRincian) window.claraHitungRincian(); };
            [on, unit, tarif, tot].forEach(function (el) {
                if (!el) return;
                function ulang() { if (window.claraHitungRincian) window.claraHitungRincian(); }
                el.addEventListener('change', ulang); el.addEventListener('input', ulang);
            });
        })();

        // ── Rincian Pembayaran ikut berubah tanpa perlu simpan dulu ─────────
        // Blok ini berdiri sendiri (tidak menempel ke blok listrik) supaya
        // Grand Total tetap hidup walau listriknya ikut dari Surat Penawaran.
        // DASAR sudah termasuk listrik dari penawaran (bila ada); yang
        // ditambahkan di sini hanya listrik milik dokumen ini.
        (function () {
            var elTot = document.getElementById('skp-total');
            if (!elTot) return;
            var DASAR = <?= (int) round((float) $total) ?>,
                L_OFFER = <?= (int) round((float) ($src['electricity'] ?? 0)) ?>,
                TARIF0 = <?= (int) round((float) ($src['unit_rate'] ?? 0)) ?>;
            // Pengali (m2 x hari, slot x hari, atau hari) diturunkan dari nilai
            // sewa tersimpan dibagi tarifnya. Dengan pengali ini, mengubah tarif
            // langsung mengubah nilai sewa di layar — dulu angkanya diam saja
            // sampai disimpan, jadi orang tidak tahu hasilnya sebelum terlanjur.
            var PENGALI = TARIF0 > 0 ? (DASAR - L_OFFER) / TARIF0 : 0;
            function rupiah(x) { return 'Rp ' + Math.round(x || 0).toLocaleString('id-ID'); }
            function listrikDokumen() {
                var on = document.getElementById('skp_listrik_on');
                if (!on || !on.checked) return 0;
                var hid = document.getElementById('skp_listrik_total_val'),
                    tx = document.getElementById('skp_listrik_total');
                return (hid && parseInt(hid.value, 10)) ||
                       (tx ? parseInt((tx.value || '').replace(/\D/g, ''), 10) || 0 : 0);
            }
            function hitungRincian() {
                var elPpn = document.getElementById('skp-ppn'),
                    elAft = document.getElementById('skp-after'),
                    elGr = document.getElementById('skp-grand'),
                    lunas = document.getElementById('skp_dep_paid'),
                    bantu = document.getElementById('skp_dep_help');
                var lSkp = listrikDokumen(), lAll = L_OFFER + lSkp;
                // Harga diskon: kotak tarif di atas adalah tarif PUBLISH, dan yang
                // diketik di kotak diskon adalah tarif hasil nego. Tarif nego itulah
                // yang menghitung nilai sewa, dengan pengali yang sama seperti
                // tersimpan — jadi tidak pernah ada selisih pembulatan.
                var dsOn = document.getElementById('skp_diskon_on'),
                    dsTx = document.getElementById('skp_publish_rp'),
                    dsVal = document.getElementById('skp_publish_val'),
                    dsBox = document.getElementById('skp_diskon_box'),
                    dsInfo = document.getElementById('skp_diskon_info');
                // Kotak tarif dibuat skp_input_rp() tanpa id dan nilainya berformat
                // ribuan, jadi dicari lewat name lalu dibersihkan.
                var elTarif = document.querySelector('[name="p_unit_rate"]')
                           || document.querySelector('[name="s_unit_rate"]');
                var tarifPub  = elTarif ? (parseInt(String(elTarif.value).replace(/\D/g, ''), 10) || 0) : TARIF0;
                var tarifNego = (dsOn && dsOn.checked && dsTx)
                    ? (parseInt((dsTx.value || '').replace(/\D/g, ''), 10) || 0) : 0;
                if (dsVal && dsOn && dsOn.checked) dsVal.value = tarifNego;
                var adaDiskon = tarifPub > 0 && tarifNego > 0 && tarifNego < tarifPub;
                var tarif = adaDiskon ? tarifNego : tarifPub;
                // Harga nego final yang diketik tetap menang, kecuali saat diskon
                // dipakai — di situ totalnya wajib ikut tarif (lihat sisi PHP-nya).
                var elKetik = document.querySelector('[name="p_total"]');
                var totalKetik = (elKetik && !adaDiskon)
                    ? (parseInt(String(elKetik.value).replace(/\D/g, ''), 10) || 0) : 0;
                var sewa = totalKetik > 0 ? totalKetik
                         : ((PENGALI > 0 && tarif > 0) ? Math.round(tarif * PENGALI) : (DASAR - L_OFFER));
                var total = sewa + lAll;
                var elPpnOn = document.getElementById('skp_ppn');
                var kenaPpn = !elPpnOn || elPpnOn.checked;
                // Pembulatan PPN ikut centang "PPN dibulatkan ke bawah" supaya
                // angka di layar sama dengan yang nanti tercetak di surat.
                var ppnBulat = window.claraBulatPpn;
                var ppn = kenaPpn ? (ppnBulat(sewa * 11 / 12 * 0.12) + ppnBulat(lAll * 11 / 12 * 0.12)) : 0;
                var dep = parseInt((document.querySelector('.skp-dep-val') || {}).value || 0, 10) || 0;
                var scOn = document.getElementById('skp_sc'), scTx = document.getElementById('skp_sc_rp'),
                    scVal = document.getElementById('skp_sc_val'), scBox = document.getElementById('skp_sc_box'),
                    scInfo = document.getElementById('skp_sc_info'), SC_BULAN = <?= (int) $scBulan ?>;
                var scPakai = 0, scPpn = 0, scTotal = 0;
                if (scOn) {
                    if (scBox) scBox.style.display = scOn.checked ? '' : 'none';
                    scPakai = scOn.checked ? (parseInt((scTx.value || '').replace(/\D/g, ''), 10) || 0) : 0;
                    if (scVal) scVal.value = scPakai;
                    scPpn = kenaPpn ? ppnBulat(scPakai * 11 / 12 * 0.12) : 0;
                    scTotal = (scPakai + scPpn) * SC_BULAN;
                    if (scInfo) scInfo.innerHTML = scPakai <= 0 ? ''
                        : (kenaPpn ? ('PPN ' + rupiah(scPpn) + ' · ' + rupiah(scPakai + scPpn) + ' per bulan · ')
                                   : (rupiah(scPakai) + ' per bulan · '))
                          + '<b>' + SC_BULAN + ' bulan = ' + rupiah(scTotal) + '</b>';
                }
                // Keterangan diskon: angkanya memakai tarif & pengali yang sama
                // dengan nilai sewa di atas, jadi publish - diskon selalu pas.
                if (dsOn) {
                    if (dsBox) dsBox.style.display = dsOn.checked ? '' : 'none';
                    if (dsInfo) {
                        if (tarifPub <= 0) {
                            dsInfo.innerHTML = '<span style="color:#b45309">Tarif di atas masih kosong '
                                + '&mdash; isi dulu tarif publishnya.</span>';
                        } else if (!dsOn.checked || tarifNego <= 0) {
                            dsInfo.innerHTML = 'Tarif publish <b>' + rupiah(tarifPub) + '</b> (dari kotak tarif '
                                + 'di atas). Isi tarif setelah diskon &mdash; potongan dan nilai sewanya '
                                + 'dihitung otomatis.';
                        } else if (tarifNego >= tarifPub) {
                            dsInfo.innerHTML = '<span style="color:#b91c1c">Tarif setelah diskon harus lebih KECIL '
                                + 'dari ' + rupiah(tarifPub) + ' &mdash; baris diskon tidak akan dicetak.</span>';
                        } else {
                            var potTarif = tarifPub - tarifNego;
                            var pct = Math.round(potTarif / tarifPub * 10000) / 100;
                            dsInfo.innerHTML = '<b>' + rupiah(tarifPub) + ' &rarr; ' + rupiah(tarifNego)
                                + ' (diskon ' + String(pct).replace('.', ',') + '%)</b><br>'
                                + 'Nilai sewa: ' + rupiah(Math.round(tarifPub * PENGALI)) + ' &minus; '
                                + rupiah(Math.round(potTarif * PENGALI)) + ' = <b>' + rupiah(sewa) + '</b>';
                        }
                    }
                }
                var sudah = !!(lunas && lunas.checked);
                elTot.value = rupiah(total);
                if (elPpn) elPpn.value = rupiah(ppn);
                if (elAft) elAft.value = rupiah(total + ppn);
                if (elGr) elGr.value = rupiah(total + ppn + scTotal + (sudah ? 0 : dep));
                if (bantu) {
                    bantu.innerHTML = dep <= 0 ? ''
                        : (sudah
                            ? '<span style="color:#166534">Tercetak di SKP sebagai <b>' + rupiah(dep) + ' (Sudah Dibayarkan)</b> — tidak menambah Grand Total.</span>'
                            : 'Ditagih pada kontrak ini — ikut menambah Grand Total.');
                }
            }
            window.claraHitungRincian = hitungRincian;
            var cb = document.getElementById('skp_dep_paid');
            if (cb) cb.addEventListener('change', hitungRincian);
            var cbPpn = document.getElementById('skp_ppn');
            if (cbPpn) cbPpn.addEventListener('change', hitungRincian);
            var cbSc = document.getElementById('skp_sc'), txSc = document.getElementById('skp_sc_rp');
            if (cbSc) cbSc.addEventListener('change', hitungRincian);
            var elRate = document.querySelector('[name="p_unit_rate"]') || document.querySelector('[name="s_unit_rate"]');
            if (elRate) elRate.addEventListener('input', hitungRincian);
            var cbDs = document.getElementById('skp_diskon_on'), txDs = document.getElementById('skp_publish_rp');
            if (cbDs) cbDs.addEventListener('change', hitungRincian);
            if (txDs) txDs.addEventListener('input', function () {
                var raw = this.value.replace(/\D/g, '');
                this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                hitungRincian();
            });
            if (txSc) txSc.addEventListener('input', function () {
                var raw = this.value.replace(/\D/g, '');
                this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                hitungRincian();
            });
            hitungRincian();
        })();
        (function () {
            var dep = document.querySelector('.skp-dep-fmt'), hid = document.querySelector('.skp-dep-val');
            if (dep) {
                dep.addEventListener('input', function () {
                    var raw = this.value.replace(/\D/g, '');
                    this.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                    if (hid) hid.value = raw;
                    if (typeof claraHitungRincian === 'function') claraHitungRincian();
                });
            }
            var f = dep ? dep.closest('form') : null;
            if (f) f.addEventListener('submit', function () { if (dep && hid) hid.value = (dep.value || '').replace(/\D/g, ''); });
        })();
        </script>
        <script>
        // ── Paket: income tiap komponen jatuh ke PIC-nya ────────────────────
        // Dokumen paket tidak membagi NOMINAL: tiap komponen terbit sebagai
        // transaksinya sendiri, jadi satu komponen utuh menjadi milik satu
        // sales. Rekapnya dihitung di layar supaya salah pilih terbaca sebelum
        // disubmit — bukan baru ketahuan setelah transaksinya terbit atas nama
        // yang keliru dan achievement-nya sudah berjalan.
        (function () {
            var ring = document.getElementById('bagi-paket-ringkas');
            if (!ring) return;
            var pilih = [].slice.call(document.querySelectorAll('.bagi-item-pic'));
            if (!pilih.length) return;                 // dokumen terkunci: biarkan rekap dari PHP
            var picDok = ring.dataset.pic || '';
            function rp(x) { return 'Rp ' + Math.round(x || 0).toLocaleString('id-ID'); }
            function hitung() {
                var per = {}, urut = [];
                pilih.forEach(function (sel) {
                    var nama = sel.value || picDok || '(PIC dokumen belum diisi)';
                    var n = parseInt(sel.dataset.nilai, 10) || 0;
                    if (!(nama in per)) { per[nama] = 0; urut.push(nama); }
                    per[nama] += n;
                });
                ring.innerHTML = 'Income masuk ke: ' + urut.map(function (nm) {
                    return '<strong>' + nm + '</strong> ' + rp(per[nm]);
                }).join(' &middot; ');
            }
            pilih.forEach(function (sel) { sel.addEventListener('change', hitung); });
            hitung();
        })();
        </script>
        <script>
        // ── Pembagian income per PIC ────────────────────────────────────────
        // Jumlahnya WAJIB pas dengan nilai kontrak. Tombol "Submit untuk
        // Approval" ditahan bila belum pas; "Simpan Draft" tetap boleh lewat
        // supaya pekerjaan setengah jadi tidak hilang.
        (function () {
            var box = document.getElementById('bagi-box');
            if (!box) return;
            var tabel = document.getElementById('bagi-tabel');
            var ringkas = document.getElementById('bagi-ringkas');
            function rp(x) { return 'Rp ' + Math.round(x || 0).toLocaleString('id-ID'); }
            function angka(el) { return parseInt((el.value || '').replace(/\D/g, ''), 10) || 0; }

            function hitung() {
                var ACUAN = parseInt(box.dataset.acuan, 10) || 0;   // berubah kalau harga atau tanggalnya diubah
                var total = 0, terisi = 0, pakai = [], luarLaporan = [];
                tabel.querySelectorAll('tbody tr').forEach(function (tr) {
                    var pic = tr.querySelector('select'), nilai = tr.querySelector('.bagi-nilai'),
                        hid = tr.querySelector('input[type=hidden]');
                    var n = angka(nilai);
                    if (hid) hid.value = n;
                    if (pic && pic.value && n > 0) {
                        total += n; terisi++; pakai.push(pic.value);
                        var op = pic.options[pic.selectedIndex];
                        if (op && !op.dataset.lapor) luarLaporan.push(pic.value);
                    }
                });
                var selisih = ACUAN - total;
                var ganda = pakai.length !== new Set(pakai).size;
                var pesan = '';
                if (terisi === 0) {
                    pesan = '<span class="muted">Belum dibagi — seluruh nilai tercatat atas nama PIC dokumen.</span>';
                } else if (ganda) {
                    pesan = '<span style="color:#b91c1c;font-weight:700">Ada PIC yang dipilih dua kali.</span>';
                } else if (selisih === 0) {
                    pesan = '<span style="color:#15803d;font-weight:700">✓ Pas: ' + rp(total) + ' dari ' + rp(ACUAN) + '</span>';
                } else if (selisih > 0) {
                    pesan = '<span style="color:#b45309;font-weight:700">Kurang ' + rp(selisih) + '</span>'
                          + ' <span class="muted">— terbagi ' + rp(total) + ' dari ' + rp(ACUAN) + '</span>';
                } else {
                    pesan = '<span style="color:#b91c1c;font-weight:700">Lebih ' + rp(-selisih) + '</span>'
                          + ' <span class="muted">— terbagi ' + rp(total) + ' dari ' + rp(ACUAN) + '</span>';
                }
                // Bukan penghalang submit: PIC-nya sah, hanya memang tidak
                // dihitung di tabel achievement. Tapi harus terlihat.
                if (luarLaporan.length) {
                    pesan += '<div style="margin-top:5px;color:#92400e">Catatan: <strong>' + luarLaporan.join(', ')
                           + '</strong> tidak muncul di Laporan PIC (pengaturan master PIC). Nilainya tetap masuk pendapatan properti.</div>';
                }
                ringkas.innerHTML = pesan;
                box.dataset.sah = (terisi === 0 || (selisih === 0 && !ganda)) ? '1' : '';
                return box.dataset.sah === '1';
            }

            tabel.addEventListener('input', function (e) {
                if (e.target.classList.contains('bagi-nilai')) {
                    var raw = e.target.value.replace(/\D/g, '');
                    e.target.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
                }
                hitung();
            });
            tabel.addEventListener('change', hitung);
            tabel.addEventListener('click', function (e) {
                if (!e.target.classList.contains('bagi-hapus')) return;
                var tr = e.target.closest('tr');
                if (tabel.querySelectorAll('tbody tr').length > 1) tr.remove();
                else { tr.querySelector('select').value = ''; tr.querySelector('.bagi-nilai').value = ''; }
                hitung();
            });
            var tambah = document.getElementById('bagi-tambah');
            if (tambah) tambah.addEventListener('click', function () {
                var tb = tabel.querySelector('tbody');
                var baru = tb.rows[0].cloneNode(true);
                baru.querySelector('select').value = '';
                baru.querySelector('.bagi-nilai').value = '';
                baru.querySelector('input[type=hidden]').value = '';
                tb.appendChild(baru);
                hitung();
            });

            // Penjaga submit: hanya menahan tombol Submit untuk Approval.
            var form = box.closest('form');
            if (form) form.addEventListener('submit', function (e) {
                var aksi = document.getElementById('skp-action');
                if (!aksi || aksi.value !== 'submit') return;
                if (hitung()) return;
                e.preventDefault();
                e.stopImmediatePropagation();
                ringkas.scrollIntoView({ behavior: 'smooth', block: 'center' });
                alert('Pembagian income belum pas dengan nilai kontrak.\n\n'
                    + ringkas.textContent.trim()
                    + '\n\nPerbaiki dulu, atau simpan sebagai draft.');
            }, true);

            hitung();
        })();
        </script>
    <?php
}

// ─── Simpan (insert/update draft) ────────────────────────────────────────────
/** Batas ukuran unggahan yang BENAR-BENAR berlaku — aturan aplikasi vs setelan PHP. */
function _skp_batas_unggah(): int
{
    $ke = function (string $v): int {
        $v = trim($v); $n = (int) $v;
        return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
    };
    $batas = [8 * 1024 * 1024];
    foreach (['upload_max_filesize', 'post_max_size'] as $k) {
        $v = $ke((string) ini_get($k));
        if ($v > 0) $batas[] = $v;
    }
    return min($batas);
}

/**
 * Simpan lampiran upload (folder) → skp_attachments. Ganti file kind yg sama.
 *
 * Tiap kegagalan DIKEMBALIKAN sebagai nilai balik, tidak ditelan. Sebelumnya ada lima
 * jalur `continue` tanpa sepatah kata pun: file kebesaran, formatnya tidak
 * diterima, atau gagal dipindah — semuanya berakhir sama, yaitu lampirannya
 * "tidak pernah ada", lalu submit ditolak dengan alasan yang tidak nyambung
 * ("Scan NPWP belum ada") sementara pengunggahnya yakin sudah memilih berkas.
 * Kode galat PHP sendiri ($_FILES['error']) bahkan tidak pernah dibaca.
 *
 * Dikembalikan sebagai nilai balik, BUKAN lewat parameter by-reference:
 * melewatkan variabel yang belum ada ke parameter bertipe array langsung
 * menggagalkan seluruh penyimpanan dengan TypeError di PHP 8 — jebakan yang
 * mudah terinjak lagi di pemanggilan berikutnya.
 *
 * @return string[] daftar alasan, kosong bila semua berkas aman.
 */
function _skp_handle_uploads(PDO $pdo, int $skpId, string $uname, int $clientId = 0): array
{
    $dir = dirname(__DIR__, 2) . '/public/uploads/skp';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $kinds = ['att_ktp' => 'ktp', 'att_npwp' => 'npwp', 'att_siup' => 'siup', 'att_bukti_transfer' => 'bukti_transfer', 'att_pengajuan' => 'pengajuan'];
    $label = ['ktp' => 'Scan KTP', 'npwp' => 'Scan NPWP', 'siup' => 'Scan SIUP',
              'bukti_transfer' => 'Bukti Transfer', 'pengajuan' => 'Lampiran Pengajuan'];
    $batas = _skp_batas_unggah();
    $mb    = fn(int $b) => number_format($b / 1048576, 1, ',', '.') . ' MB';
    $gagal = [];
    $uploaded = [];
    foreach ($kinds as $field => $kind) {
        $f = $_FILES[$field] ?? null;
        $nama = $label[$kind] ?? $kind;
        // Tidak memilih berkas bukan kegagalan — itu memang pilihan.
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;

        if ($f['error'] !== UPLOAD_ERR_OK) {
            $gagal[] = $nama . ': ' . match ($f['error']) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                    'berkasnya melebihi batas server (maksimal ' . $mb($batas) . ') — perkecil dulu atau simpan sebagai JPG',
                UPLOAD_ERR_PARTIAL   => 'unggahannya terputus di tengah jalan — coba lagi',
                UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE =>
                    'server gagal menyimpan berkas sementara — hubungi IT',
                UPLOAD_ERR_EXTENSION => 'ditolak oleh setelan server — hubungi IT',
                default              => 'gagal diunggah (kode ' . (int) $f['error'] . ')',
            };
            continue;
        }
        if (empty($f['tmp_name']) || !is_uploaded_file($f['tmp_name'])) {
            $gagal[] = $nama . ': berkasnya tidak sampai ke server — coba unggah ulang';
            continue;
        }
        if ($f['size'] <= 0) { $gagal[] = $nama . ': berkasnya kosong (0 byte)'; continue; }
        if ($f['size'] > $batas) {
            $gagal[] = $nama . ': ukurannya ' . $mb((int) $f['size']) . ', melebihi batas ' . $mb($batas)
                     . ' — perkecil dulu atau simpan sebagai JPG';
            continue;
        }
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
            $gagal[] = $nama . ': format ".' . $ext . '" tidak diterima — pakai JPG, PNG, WEBP, atau PDF'
                     . ($ext === 'heic' || $ext === 'heif' ? ' (foto iPhone: ubah dulu ke JPG lewat Bagikan → Pilihan → JPEG)' : '');
            continue;
        }
        // Isinya dibuktikan, bukan cuma namanya — lihat clara_isi_berkas_sah().
        if (!clara_isi_berkas_sah($f['tmp_name'], $ext)) {
            $gagal[] = $nama . ': isinya bukan ' . strtoupper($ext) . ' yang sah — berkasnya rusak,'
                     . ' atau namanya diubah dari format lain';
            continue;
        }
        $fname = 'skp' . $skpId . '_' . $kind . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!@move_uploaded_file($f['tmp_name'], $dir . '/' . $fname)) {
            $gagal[] = $nama . ': server gagal menyimpan berkasnya — folder uploads mungkin tidak bisa ditulis';
            continue;
        }
        $pdo->prepare('DELETE FROM skp_attachments WHERE skp_id=? AND kind=?')->execute([$skpId, $kind]);
        $pdo->prepare('INSERT INTO skp_attachments (skp_id, kind, file_path, original_name, uploaded_by) VALUES (?,?,?,?,?)')
            ->execute([$skpId, $kind, 'uploads/skp/' . $fname, substr((string) $f['name'], 0, 190), $uname]);
        $uploaded[$kind] = true;
    }
    // Pakai-ulang scan KTP/NPWP dari dokumen client sebelumnya (referensi file sama).
    $reuse = $clientId > 0 ? _skp_reusable_attachments($pdo, $clientId, $skpId) : [];
    foreach (['ktp', 'npwp', 'siup'] as $kind) {
        if (!empty($uploaded[$kind]) || empty($_POST['reuse_' . $kind]) || empty($reuse[$kind])) continue;
        $exists = $pdo->prepare('SELECT 1 FROM skp_attachments WHERE skp_id=? AND kind=?');
        $exists->execute([$skpId, $kind]);
        if ($exists->fetchColumn()) continue;
        $pdo->prepare('INSERT INTO skp_attachments (skp_id, kind, file_path, original_name, uploaded_by) VALUES (?,?,?,?,?)')
            ->execute([$skpId, $kind, $reuse[$kind]['file_path'], $reuse[$kind]['original_name'], $uname . ' (reuse)']);
    }
    return $gagal;
}

/**
 * Lampiran KTP/NPWP yang bisa dipakai-ulang dari dokumen client yang sama
 * sebelumnya (hemat: tak perlu scan ulang). Return [kind => {file_path, original_name}].
 */
function _skp_reusable_attachments(PDO $pdo, int $clientId, int $excludeSkpId = 0): array
{
    if ($clientId <= 0) return [];
    $st = $pdo->prepare(
        "SELECT a.kind, a.file_path, a.original_name
         FROM skp_attachments a
         JOIN skp_documents d ON d.id = a.skp_id
         LEFT JOIN offers o       ON o.id = d.offer_id
         LEFT JOIN transactions t ON t.id = d.transaction_id
         WHERE a.kind IN ('ktp','npwp','siup')
           AND COALESCE(o.client_id, t.client_id, d.client_id) = ?
           AND d.id <> ?
         ORDER BY a.id DESC"
    );
    $st->execute([$clientId, $excludeSkpId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        if (!isset($out[$r['kind']])) $out[$r['kind']] = $r; // ambil terbaru per kind
    }
    return $out;
}

/** Daftar lampiran terunggah utk snapshot (kind + nama file). */
function _skp_attachment_list(PDO $pdo, int $skpId): array
{
    $st = $pdo->prepare('SELECT kind, original_name FROM skp_attachments WHERE skp_id = ? ORDER BY id');
    $st->execute([$skpId]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[$r['kind']] = $r['original_name'];
    return $out;
}

/** Auto-update KTP/NPWP/SIUP ke master client (reusable berikutnya). */
function _skp_update_master(PDO $pdo, int $clientId, ?string $ktp, ?string $npwp, ?string $siup = null): void
{
    if (!$clientId) return;
    $sets = []; $vals = [];
    if ($ktp !== null)  { $sets[] = 'ktp=?';  $vals[] = $ktp; }
    if ($npwp !== null) { $sets[] = 'npwp=?'; $vals[] = $npwp; }
    if ($siup !== null) { $sets[] = 'siup=?'; $vals[] = $siup; }
    if (!$sets) return;
    $vals[] = $clientId;
    $pdo->prepare('UPDATE master_clients SET ' . implode(',', $sets) . ' WHERE id=?')->execute($vals);
}

/** Lampiran wajib sebelum submit approval. Return label yang BELUM ada. */
/**
 * Pembagian income dari formulir: [['pic' => ..., 'amount' => ...], ...].
 * Baris tanpa PIC atau bernilai 0 dibuang; PIC ganda digabung jadi satu.
 */
function _skp_bagi_dari_post(?PDO $pdo = null, int $pid = 0): array
{
    $pic = (array) ($_POST['bagi_pic'] ?? []);
    $rp  = (array) ($_POST['bagi_nominal'] ?? []);
    $out = [];
    foreach ($pic as $i => $nama) {
        $nama = trim((string) $nama);
        $n = (float) preg_replace('/\D/', '', (string) ($rp[$i] ?? '0'));
        if ($nama === '' || $n <= 0) continue;
        $out[$nama] = ($out[$nama] ?? 0) + $n;
    }
    $hasil = [];
    foreach ($out as $nama => $n) $hasil[] = ['pic' => $nama, 'amount' => $n];
    if ($pdo && $pid && $hasil) {
        $st = $pdo->prepare("SELECT name FROM master_pic WHERE property_id = ? AND status = 'active'");
        $st->execute([$pid]);
        $sah = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($hasil as &$b) $b['valid'] = in_array($b['pic'], $sah, true);
        unset($b);
    }
    return $hasil;
}

/**
 * PIC penerima income tiap komponen paket, dibaca dari formulir.
 *
 * Bentuk kiriman: bagi_item[<offer_item_id>] = nama PIC. Kosong berarti
 * komponen itu ikut PIC dokumen — bukan kesalahan, dan memang jalur yang
 * dipakai paket yang seluruhnya dikerjakan satu orang.
 *
 * Dua hal disaring di sini, dan dua-duanya soal uang:
 *   • id komponen WAJIB milik penawaran dokumen ini. Tanpa itu satu POST bisa
 *     menandai komponen penawaran lain.
 *   • nama PIC wajib ada di master_pic yang aktif. Nama asing tidak akan pernah
 *     muncul di Laporan PIC, jadi income-nya hilang dari pandangan semua orang.
 *
 * @return array{peta: array<int,string>, asing: string[]}
 */
function _skp_item_pic_dari_post(PDO $pdo, int $pid, int $offerId): array
{
    $kirim = (array) ($_POST['bagi_item'] ?? []);
    if (!$kirim || $offerId <= 0) return ['peta' => [], 'asing' => []];

    $st = $pdo->prepare('SELECT id FROM offer_items WHERE offer_id = ?');
    $st->execute([$offerId]);
    $sahItem = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);

    $sp = $pdo->prepare("SELECT name FROM master_pic WHERE property_id = ? AND status = 'active'");
    $sp->execute([$pid]);
    $sahPic = $sp->fetchAll(PDO::FETCH_COLUMN) ?: [];

    $peta = []; $asing = [];
    foreach ($kirim as $itemId => $nama) {
        $itemId = (int) $itemId;
        $nama   = trim((string) $nama);
        if ($nama === '' || !in_array($itemId, $sahItem, true)) continue;
        if (!in_array($nama, $sahPic, true)) { $asing[] = $nama; continue; }
        $peta[$itemId] = $nama;
    }
    return ['peta' => $peta, 'asing' => array_values(array_unique($asing))];
}

/** Tulis ulang PIC per komponen milik satu dokumen (hapus-lalu-tulis). */
function _skp_simpan_item_pic(PDO $pdo, int $pid, int $skpId, array $peta, string $uname): void
{
    $lama = $pdo->prepare('SELECT COUNT(*) FROM skp_item_pic WHERE skp_id = ?');
    $lama->execute([$skpId]);
    if (!$peta && !(int) $lama->fetchColumn()) return;

    $sendiri = !$pdo->inTransaction();
    if ($sendiri) $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM skp_item_pic WHERE skp_id = ?')->execute([$skpId]);
        if ($peta) {
            $ins = $pdo->prepare('INSERT INTO skp_item_pic (property_id, skp_id, offer_item_id, pic_name, created_by)
                                  VALUES (?,?,?,?,?)');
            foreach ($peta as $itemId => $nama) $ins->execute([$pid, $skpId, (int) $itemId, $nama, $uname]);
        }
        if ($sendiri) $pdo->commit();
    } catch (Throwable $e) {
        if ($sendiri && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Simpan pembagian milik satu dokumen, lalu terapkan ke alokasi transaksinya
 * (bila transaksinya sudah ada) tanpa menghitung ulang nominal per bulan.
 */
function _skp_simpan_bagi(PDO $pdo, int $pid, int $skpId, ?int $trxId, array $bagi, string $uname): void
{
    // Transaksi yang disentuh HARUS transaksi milik dokumen ini di properti ini.
    // Tanpa ini, satu POST bisa menulis ulang alokasi transaksi mana pun.
    if ($trxId) {
        $cek = $pdo->prepare('SELECT t.id FROM transactions t
                               JOIN skp_documents s ON s.transaction_id = t.id
                              WHERE t.id = ? AND t.property_id = ? AND s.id = ? AND s.property_id = ?');
        $cek->execute([$trxId, $pid, $skpId, $pid]);
        if (!$cek->fetchColumn()) $trxId = null;
    }
    // Tanpa pembagian dan sebelumnya juga tidak ada → tidak ada yang perlu
    // disentuh. Penting: menyimpan draft berkali-kali tidak boleh menghapus &
    // menulis ulang alokasi transaksi tanpa alasan.
    $lama = $pdo->prepare('SELECT COUNT(*) FROM transaction_pic_splits WHERE skp_id = ?'
        . ($trxId ? ' OR transaction_id = ?' : ''));
    $lama->execute($trxId ? [$skpId, $trxId] : [$skpId]);
    if (!$bagi && !(int) $lama->fetchColumn()) return;

    // Hapus-lalu-tulis alokasi harus utuh: kalau gagal di tengah, transaksi
    // bisa kehilangan seluruh alokasi bulanannya.
    $sendiri = !$pdo->inTransaction();
    if ($sendiri) $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM transaction_pic_splits WHERE skp_id = ?')->execute([$skpId]);
        if ($trxId) $pdo->prepare('DELETE FROM transaction_pic_splits WHERE transaction_id = ? AND skp_id <> ?')->execute([$trxId, $skpId]);
        if ($bagi) {
            $ins = $pdo->prepare(
                'INSERT INTO transaction_pic_splits (property_id, transaction_id, skp_id, pic_name, amount, created_by)
                 VALUES (?,?,?,?,?,?)'
            );
            foreach ($bagi as $b) $ins->execute([$pid, $trxId ?: null, $skpId, $b['pic'], $b['amount'], $uname]);
        }
        if ($trxId) {
            require_once dirname(__DIR__) . '/AllocationService.php';
            AllocationService::terapkanPembagian($pdo, $trxId);
        }
        if ($sendiri) $pdo->commit();
    } catch (Throwable $e) {
        if ($sendiri && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function _skp_missing_required(PDO $pdo, int $skpId): array
{
    // Bukti Transfer sengaja tidak di sini — lihat catatan di form lampiran.
    $need = ['ktp' => 'Scan KTP', 'npwp' => 'Scan NPWP'];
    $st = $pdo->prepare('SELECT DISTINCT kind FROM skp_attachments WHERE skp_id=?');
    $st->execute([$skpId]);
    $have = $st->fetchAll(PDO::FETCH_COLUMN);
    $missing = [];
    foreach ($need as $k => $lbl) if (!in_array($k, $have, true)) $missing[] = $lbl;
    return $missing;
}

/**
 * Simpan masa sewa & harga baru dari formulir SKP ke transaksinya.
 *
 * Dipakai pada dokumen perpanjangan — dokumen yang bersumber transaksi, tanpa
 * Surat Penawaran. Di dokumen seperti itu masa sewa dan harga milik transaksi,
 * bukan milik dokumen, jadi perubahannya harus turun ke sana; kalau tidak,
 * dokumen dan kontraknya menyebut dua angka yang berbeda.
 *
 * Mengembalikan pesan untuk ditampilkan, atau string kosong bila tidak ada yang
 * diubah / perubahannya ditolak.
 */
function _skp_simpan_periode(PDO $pdo, int $pid, int $trxId, ?array $skp, array $src): string
{
    require_once dirname(__DIR__) . '/AllocationService.php';
    if (!$skp) return '';
    // Diperiksa ULANG di server. Formulirnya memang hanya memunculkan kotak ini
    // saat dokumen boleh diperbaiki, tetapi pengiriman POST bisa disusun tangan —
    // dan yang ditulis di sini adalah nilai kontrak.
    if (!in_array((string) ($skp['status'] ?? ''), ['draft', 'rejected'], true)) return '';
    if (!_skp_pemilik($pdo, $pid, $skp, $src)) return '';
    if (!empty($src['is_bundle']) || !_skp_komponen_tunggal($pdo, $pid, $skp, $trxId)) return '';
    // Gudang berharga bertahap menulis jadwal harganya, bukan satu harga.
    $bertahap = ($skp['doc_type'] ?? '') === 'sks' ? skp_tahap_kiriman() : null;
    if ($bertahap) return _skp_simpan_periode_tahap($pdo, $pid, $trxId, $skp, $src, $bertahap);
    // Saklarnya baru dimatikan: jadwal harga lamanya dilepas dan nilainya
    // dihitung ulang, walau tanggal dan harganya tidak ikut diganti.
    $lepasTahap = skp_tahap_aktif(json_decode((string) ($skp['detail_json'] ?? ''), true));

    $mulai   = trim((string) post('p_start_date', ''));
    $selesai = trim((string) post('p_end_date', ''));
    // Harga diskon: kotak tarif di atas adalah tarif PUBLISH, yang diketik di
    // kotak diskon adalah tarif hasil nego. Tarif nego itulah yang dipakai
    // menghitung nilai sewa — totalnya ikut turun sendiri, tanpa override.
    $tarifPublishKtk = parse_rupiah((string) post('p_unit_rate', '0'));
    $tarifDiskonKtk  = parse_rupiah((string) post('tarif_diskon', '0'));
    $tarif   = (post('diskon_aktif') && $tarifDiskonKtk > 0 && $tarifPublishKtk > 0
                && $tarifDiskonKtk < $tarifPublishKtk) ? $tarifDiskonKtk : $tarifPublishKtk;
    // Kosong = biarkan sistem menghitung. Diisi = itu harga kesepakatannya.
    $totalKetik = parse_rupiah((string) post('p_total', '0'));
    // Harga nego yang diketik TIDAK dibuang walau harga diskon menyala —
    // lihat alasannya di offers.php: angka yang diketik orang tidak boleh
    // hilang diam-diam. Baris diskon tetap konsisten karena pengalinya
    // diturunkan dari total, bukan dari tarif.
    $sah = function (string $t): bool {
        $d = DateTimeImmutable::createFromFormat('Y-m-d', $t);
        return $d instanceof DateTimeImmutable && $d->format('Y-m-d') === $t;
    };
    if (!$sah($mulai) || !$sah($selesai)) { flash('Tanggal masa sewa tidak sah — masa sewa & harga tidak diubah.'); return ''; }
    if ($selesai < $mulai)                { flash('Tanggal selesai lebih awal dari tanggal mulai — masa sewa & harga tidak diubah.'); return ''; }

    $trx = $src;
    $trx['start_date'] = $mulai;
    $trx['end_date']   = $selesai;
    $trx['unit_rate']  = $tarif;
    if (($src['pricing_type'] ?? '') === 'monthly') {
        $bulan = (int) post('p_contract_months', 0);
        $trx['contract_months'] = $bulan > 0 ? min(60, $bulan) : null;
    }
    // Dasar harga dipilih di formulir ini juga, bukan hanya ikut penawaran.
    // Harus ditetapkan SEBELUM total dihitung: totalCalculated() membaca
    // pricing_type, jadi kalau ditulis belakangan perubahannya baru terasa pada
    // simpanan berikutnya — gejala "sudah diganti tapi angkanya tidak berubah".
    $ptPilih = (string) post('p_pricing_type', '');
    $ptSah   = array_key_exists($ptPilih, clara_pilihan_harga())
        ? $ptPilih : (string) ($src['pricing_type'] ?? '');
    $trx['pricing_type'] = $ptSah;

    // Tidak ada yang berubah → jangan menulis apa pun, jangan isi riwayat audit.
    // Pembandingnya angka nego yang tampil di formulir, bukan override_amount:
    // kolom itu sering terisi walau tidak ada nego, sehingga menyimpan formulir
    // tanpa mengubah apa pun dulu tetap menghitung ulang nilai kontraknya.
    $negoLama = $lepasTahap ? 0.0 : round((float) clara_nego_trx($src));
    if (!$lepasTahap && (string) $src['start_date'] === $mulai
        && (string) $src['end_date'] === $selesai
        && round((float) ($src['unit_rate'] ?? 0)) === round($tarif)
        && (int) ($src['contract_months'] ?? 0) === (int) ($trx['contract_months'] ?? 0)
        && (string) ($src['pricing_type'] ?? '') === $ptSah
        && round($totalKetik) === $negoLama) return '';

    // Tarif BOLEH kosong asal nilainya disebut lewat Total Biaya Sewa. Yang
    // tidak boleh adalah dua-duanya kosong: dokumen tanpa angka sama sekali.
    if ($tarif <= 0 && $totalKetik <= 0) {
        flash('Isi harganya, atau isi Total Biaya Sewa — salah satu harus ada. Masa sewa & harga tidak diubah.');
        return '';
    }

    try {
        [$hitung, $override, $nilaiFinal] = clara_nilai_trx($trx, (float) $totalKetik);
    } catch (Throwable $e) {
        flash('Masa sewa / harga tidak bisa dihitung: ' . $e->getMessage() . ' — tidak ada yang diubah.');
        return '';
    }
    // Nol wajar bila tarifnya memang dikosongkan: nilainya datang dari Total
    // Biaya Sewa yang diketik, bukan dari perkalian tarif.
    if ($hitung <= 0 && $totalKetik <= 0) { flash('Masa sewa & harga itu menghasilkan nilai nol — tidak ada yang diubah.'); return ''; }
    if ($lepasTahap) skp_tahap_simpan($pdo, $pid, $trxId, []);

    // Nilai yang berlaku: angka yang diketik bila ada, kalau tidak hasil hitung.
    //
    // Dulu override SELALU dilepas di sini. Itu benar selama tidak ada tempat
    // mengetik total, karena override lama membuat harga baru tidak kelihatan.
    // Sekarang ada kotaknya, jadi yang dilepas hanya override yang memang tidak
    // diisi ulang — bukan angka yang baru saja sengaja diketik.
    $pakaiKetik  = $totalKetik > 0;
    $adaOverride = !$pakaiKetik && $negoLama > 0;
    // period_key mengikuti pilihan pengakuan semula (awal atau akhir kontrak),
    // supaya bulan pengakuan tidak berpindah tanpa diminta.
    $pkLama = (string) ($src['period_key'] ?? '');
    $pkBaru = ($pkLama !== '' && $pkLama === substr((string) $src['end_date'], 0, 7)
               && $pkLama !== substr((string) $src['start_date'], 0, 7))
        ? substr($selesai, 0, 7) : substr($mulai, 0, 7);

    $pdo->prepare('UPDATE transactions
                      SET start_date = ?, end_date = ?, unit_rate = ?, contract_months = ?,
                          pricing_type = ?, period_key = ?, total_calculated = ?, override_amount = ?,
                          final_amount = ?, updated_by = ?
                    WHERE id = ? AND property_id = ?')
        ->execute([$mulai, $selesai, $tarif, $trx['contract_months'] ?? null, $ptSah, $pkBaru,
                   $hitung, $override, $nilaiFinal,
                   clara_pelaku(), $trxId, $pid]);

    $trx['period_key']       = $pkBaru;
    $trx['total_calculated'] = $hitung;
    $trx['override_amount']  = $override;
    $trx['final_amount']     = $nilaiFinal;

    // Income. Dokumen ini belum diteken client (statusnya draft/rejected), jadi
    // menurut alur PIC → Asmen → Manager → TTD client alokasinya memang harus
    // kosong; _skp_bangun_alokasi() membangunnya saat tanda tangan masuk, dari
    // angka versi ini. Transaksi lama — dibuat sebelum aturan itu berlaku —
    // tidak ikut aturan tersebut: nilainya sudah duduk di laporan, jadi
    // alokasinya diperbarui supaya laporan mengikuti masa sewa & harga baru,
    // bukan ditinggal memakai angka yang sudah tidak berlaku.
    $ikutTtd = ttd_wajib_untuk($pdo, (string) ($src['created_at'] ?? ''));
    if ($ikutTtd) {
        $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?')
            ->execute([$trxId, $pid]);
    } else {
        if (($trx['billing_method'] ?? '') !== 'spread') $trx['recognition_period'] = $pkBaru;
        AllocationService::saveAllocations($pdo, $trxId, $trx);
    }

    // Salinan periode & nilai di barisnya sendiri — inilah yang dibaca daftar SKP.
    $pdo->prepare("UPDATE skp_documents
                      SET start_date = ?, end_date = ?, unit_rate = ?, total_amount = ?
                    WHERE id = ? AND property_id = ? AND status <> 'signed'")
        ->execute([$mulai, $selesai, $tarif, $nilaiFinal, (int) $skp['id'], $pid]);

    audit($pdo, 'update', 'transactions', (string) $trxId, [
        'dari_skp'   => (int) $skp['id'],
        'start_date' => $mulai, 'end_date' => $selesai,
        'unit_rate'  => $tarif, 'final_amount' => $nilaiFinal,
        'total_diketik' => $pakaiKetik ? $totalKetik : null,
    ], [
        'start_date' => (string) $src['start_date'], 'end_date' => (string) $src['end_date'],
        'unit_rate'  => (float) ($src['unit_rate'] ?? 0),
        'final_amount' => (float) ($src['final_amount'] ?: $src['total_calculated']),
    ]);

    $pesan = 'Masa sewa jadi ' . $mulai . ' s/d ' . $selesai . ', tarif jadi Rp '
           . number_format($tarif, 0, ',', '.') . ' → nilai kontrak '
           . ($pakaiKetik ? 'dipakai sesuai yang Anda ketik: Rp ' : 'dihitung ulang jadi Rp ')
           . number_format($nilaiFinal, 0, ',', '.') . '.';
    if ($pakaiKetik && round($nilaiFinal) !== round($hitung)) {
        $pesan .= ' (Hitungan otomatis Rp ' . number_format($hitung, 0, ',', '.') . ' — beda Rp '
                . number_format(abs($nilaiFinal - $hitung), 0, ',', '.') . '.)';
    }
    if ($adaOverride) $pesan .= ' Nilai manual yang lama dilepas supaya harga baru ini yang dipakai.';
    $pesan .= $ikutTtd
        ? ' Income tetap di luar laporan sampai client menandatangani.'
        : ' Alokasi income diperbarui mengikuti angka baru.';
    return $pesan;
}

/**
 * Harga bertahap pada dokumen gudang yang bersumber transaksi. Suratnya menyebut
 * masa sewa yang utuh; transaksinya memuat bagian yang dicatat sebagai income,
 * lengkap dengan jadwal harganya.
 */
function _skp_simpan_periode_tahap(PDO $pdo, int $pid, int $trxId, array $skp, array $src, array $h): string
{
    if ($h['galat']) {
        flash('Harga bertahapnya belum lengkap: ' . implode(', ', $h['galat']) . '. Masa sewa & harga di transaksinya belum diubah.');
        return '';
    }
    [$mulai, $selesai] = skp_tahap_tanggal_post();
    $c = skp_tahap_catat($h, (string) (skp_tahap_dari_post()['catat_mulai'] ?? ''));
    $sidik = static fn(array $steps) => array_map(static fn($t) => [$t['from'], round((float) $t['amount'])], $steps);
    if ((string) $src['start_date'] === $c['mulai'] && (string) $src['end_date'] === $c['selesai']
        && round((float) $src['final_amount']) === round($c['total']) && ($src['billing_method'] ?? '') === 'spread'
        && $sidik(AllocationService::priceSteps($pdo, $trxId)) === $sidik($c['steps'])
        && (string) $skp['start_date'] === $mulai && (string) $skp['end_date'] === $selesai
        && round((float) $skp['total_amount']) === round($h['total'])) return '';

    $cr = ($src['cycle_recognition'] ?? '') === 'cycle_end' ? 'cycle_end' : 'cycle_start';
    $trx = array_merge($src, [
        'start_date' => $c['mulai'], 'end_date' => $c['selesai'], 'unit_rate' => $c['tarif'],
        'contract_months' => $c['bulan'], 'pricing_type' => 'monthly', 'period_key' => substr($c['mulai'], 0, 7),
        'total_calculated' => $c['total'], 'override_amount' => $c['total'], 'final_amount' => $c['total'],
        'billing_method' => 'spread', 'cycle_recognition' => $cr, 'recurring_flag' => 1, 'prorata_kalender' => 0,
    ]);
    $kol = ['start_date', 'end_date', 'unit_rate', 'contract_months', 'pricing_type', 'period_key', 'total_calculated',
            'override_amount', 'final_amount', 'billing_method', 'cycle_recognition', 'recurring_flag', 'prorata_kalender'];
    $ikutTtd = ttd_wajib_untuk($pdo, (string) ($src['created_at'] ?? ''));
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE transactions SET ' . implode(', ', array_map(static fn($k) => "$k = ?", $kol))
                . ', updated_by = ? WHERE id = ? AND property_id = ?')
            ->execute([...array_map(static fn($k) => $trx[$k], $kol), clara_pelaku(), $trxId, $pid]);
        skp_tahap_simpan($pdo, $pid, $trxId, $c['steps']);
        // Nominal per bulan ditentukan tahapnya, jadi ketikan lama dilepas.
        AllocationService::simpanMonthOverrides($pdo, $pid, $trxId, [], clara_pelaku(), true);
        if ($ikutTtd) {
            $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?')->execute([$trxId, $pid]);
        } else {
            AllocationService::saveAllocations($pdo, $trxId, $trx);
        }
        $pdo->prepare("UPDATE skp_documents SET start_date = ?, end_date = ?, unit_rate = ?, total_amount = ?, billing_method = 'spread',
                              cycle_recognition = ?, recurring_flag = 1, prorata_kalender = 0, recognition_json = NULL
                        WHERE id = ? AND property_id = ? AND status <> 'signed'")
            ->execute([$mulai, $selesai, $h['tahap'][0]['sebulan'], $h['total'], $cr, (int) $skp['id'], $pid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('simpan harga bertahap gagal (skp=' . (int) $skp['id'] . '): ' . $e->getMessage());
        flash('Harga bertahapnya gagal disimpan ke transaksi, jadi tidak ada yang diubah. Coba simpan lagi.');
        return '';
    }
    audit($pdo, 'update', 'transactions', (string) $trxId, [
        'dari_skp' => (int) $skp['id'], 'start_date' => $c['mulai'], 'end_date' => $c['selesai'],
        'final_amount' => $c['total'], 'tahap' => $c['steps'],
    ], [
        'start_date' => (string) $src['start_date'], 'end_date' => (string) $src['end_date'],
        'unit_rate' => (float) ($src['unit_rate'] ?? 0), 'final_amount' => (float) ($src['final_amount'] ?: $src['total_calculated']),
    ]);
    return 'Harga bertahap tersimpan: '
        . implode(', ', array_map(static fn($t) => $t['label'] . ' ' . money($t['sebulan']) . ' per bulan', $h['tahap']))
        . '. Total sewa ' . $h['lama'] . ' ' . money($h['total']) . '.'
        . ($ikutTtd ? ' Income masuk laporan setelah client tanda tangan.' : ' Income tiap bulannya sudah mengikuti.');
}

/**
 * Masa sewa & harga menurut FORMULIR, ditempel ke salinan sumbernya.
 *
 * Kolom-kolom ini milik transaksi/penawaran, bukan milik dokumen, jadi tidak
 * ikut _skp_fields_dari_post(). Hanya dipakai pratinjau — tidak ada satu pun
 * baris yang ditulis ke basis data di sini.
 */
/**
 * Nominal pengakuan per bulan dari formulir Gudang/Media → JSON siap simpan.
 *
 * Bulan dengan nominal kosong/0 dibuang, bukan disimpan sebagai nol: nol
 * berarti "bulan ini diakui Rp 0", dan itu beda dari "bulan ini ikut hitungan
 * biasa". Tidak ada satu pun bulan yang sah → null, sehingga kolomnya kosong
 * dan perhitungannya kembali ke pembagian normal.
 */
function _skp_akui_dari_post(): ?string
{
    $out = [];
    foreach ((array) ($_POST['s_akui'] ?? []) as $pk => $v) {
        if (!preg_match('/^\d{4}-\d{2}$/', (string) $pk)) continue;
        $n = (float) parse_rupiah((string) $v);
        if ($n <= 0) continue;
        $out[(string) $pk] = $n;
    }
    ksort($out);
    return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null;
}

/**
 * Saring nominal per bulan agar hanya memuat bulan yang BENAR-BENAR dicakup
 * kontraknya sekarang.
 *
 * Tanpa ini, mengubah tanggal setelah nominalnya diatur meninggalkan paku bulan
 * lama di dokumen: tabelnya tidak lagi menampilkannya (daftar bulannya sudah
 * baru), tetapi pengirimannya masih membawa nama kotak yang lama, dan paku itu
 * ikut tersimpan lalu terbawa ke transaksinya saat disetujui.
 */
function _skp_akui_sesuai_periode(?string $json, array $src): ?string
{
    $akui = json_decode((string) $json, true);
    if (!is_array($akui) || !$akui) return null;
    $sah = skp_periode_akui($src);
    if (!$sah) return null;
    $out = array_intersect_key($akui, $sah);
    ksort($out);
    return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null;
}

function _skp_src_dari_post(PDO $pdo, array $src, bool $standalone): array
{
    $asal = $src;
    // Client & kontak yang SEDANG dipilih di formulir. Tanpa ini pratinjau
    // memakai client yang tersimpan — dan pada dokumen baru belum ada yang
    // tersimpan, sehingga "Nama Perusahaan/Pribadi" dan "Alamat" di contoh
    // surat tercetak "-" meski di Master Client datanya lengkap.
    if ($standalone) {
        foreach (['client_id' => 's_client_id', 'contact_id' => 's_contact_id'] as $kol => $kirim) {
            if (isset($_POST[$kirim])) $src[$kol] = ((int) post($kirim, 0)) ?: null;
        }
        $src = skp_isi_identitas_client($pdo, $src);
    }
    $sah = static function (string $t): bool {
        $d = DateTimeImmutable::createFromFormat('Y-m-d', $t);
        return $d instanceof DateTimeImmutable && $d->format('Y-m-d') === $t;
    };
    $pre     = $standalone ? 's_' : 'p_';
    $mulai   = trim((string) post($pre . 'start_date', ''));
    $selesai = trim((string) post($pre . 'end_date', ''));
    if ($sah($mulai) && $sah($selesai) && $selesai >= $mulai) {
        $src['start_date'] = $mulai;
        $src['end_date']   = $selesai;
    }
    // Sales/PIC ikut yang SEDANG dipilih di formulir (dokumen Gudang & Media
    // memilikinya sendiri, bukan menurun dari penawaran/transaksi).
    //
    // Tanpa ini pratinjau memakai PIC yang TERSIMPAN — dan pada dokumen baru
    // yang belum pernah disimpan nilainya masih kosong, sehingga kolom
    // "Dibuat Oleh" di Form Utilities tercetak tanpa nama sama sekali.
    if ($standalone && isset($_POST['s_pic_name'])) {
        $src['pic_name'] = trim((string) post('s_pic_name', ''));
    }
    // Kotak tarif di formulir adalah tarif PUBLISH; tarif hasil nego diketik di
    // kotak diskon — dibaca persis seperti cara penyimpanan membacanya.
    if (isset($_POST[$pre . 'unit_rate'])) {
        $pub = (float) parse_rupiah((string) post($pre . 'unit_rate', '0'));
        $dis = (float) parse_rupiah((string) post('tarif_diskon', '0'));
        $src['unit_rate'] = (post('diskon_aktif') && $dis > 0 && $pub > 0 && $dis < $pub) ? $dis : $pub;
    }
    $pt = (string) post('p_pricing_type', '');
    if ($pt !== '' && array_key_exists($pt, clara_pilihan_harga())) $src['pricing_type'] = $pt;
    if (($src['pricing_type'] ?? '') === 'monthly' && isset($_POST['p_contract_months'])) {
        $bln = (int) post('p_contract_months', 0);
        $src['contract_months'] = $bln > 0 ? min(60, $bln) : null;
    }
    // Formulir yang tidak memuat kotak harga (dari Surat Penawaran, atau paket)
    // tidak mengirim apa pun tentang nilainya, jadi nilainya tetap. Dulu dihitung
    // ulang dari tarif, sehingga contoh surat dokumen berharga nego menyebut
    // angka lain dari yang nanti terbit.
    if (!$standalone && !isset($_POST['p_start_date'])) return $src;
    // Total: diketik = itu harganya; kosong = dihitung dari tarif x masa sewa,
    // sama seperti saat disimpan.
    // Nilai transaksi = nilai SEWA saja. Biaya listrik tidak ikut dijumlahkan
    // di sini: ia komponen tersendiri yang ditambahkan lagi oleh surat dan
    // tagihan, dan kalau ikut di sini ia akan terhitung sebagai income.
    $ketik = (float) parse_rupiah((string) post($standalone ? 's_total_amount' : 'p_total', '0'));
    try {
        [$src['total_calculated'], $src['override_amount'], $src['final_amount']] = clara_nilai_trx($src, $ketik, $standalone ? null : $asal);
    } catch (Throwable $e) {
        $src['total_calculated'] = 0.0;
        $src['override_amount']  = $ketik > 0 ? $ketik : null;
        $src['final_amount']     = $ketik;
    }
    return $src;
}

/**
 * Kolom dokumen SKP/SKS/Media yang berasal dari FORMULIR.
 *
 * Dipakai bersama oleh penyimpanan dan oleh pratinjau. Dulu hanya penyimpanan
 * yang membacanya, sedangkan pratinjau membaca baris yang sudah tersimpan —
 * sehingga centang yang baru dilepas (mis. "Sudah dibayarkan") masih tercetak
 * sebagai sudah dibayar, dan pemeriksa menilai surat yang bukan surat yang akan
 * terbit. Satu sumber bacaan membuat keduanya tidak bisa berbeda lagi.
 */
function _skp_fields_dari_post(string $docType): array
{
    $ktp  = trim((string) post('ktp_pj')) ?: null;
    $npwp = trim((string) post('npwp_no')) ?: null;
    $siup = trim((string) post('siup_no')) ?: null;
    return [
        'cp_name'       => trim((string) post('cp_name')) ?: null,
        'ktp_pj'        => $ktp,
        'phone_pj'      => trim((string) post('phone_pj')) ?: null,
        'seating_area'  => trim((string) post('seating_area', '')) !== '' ? (float) str_replace(',', '.', (string) post('seating_area')) : null,
        'produk'        => trim((string) post('produk')) ?: null,
        'status_sewa'   => post('status_sewa') ?: 'Baru',
        'deposit_amount'=> $docType === 'sks' ? skp_deposit_dari_post() : (float) post('deposit_raw', 0),
        // Sudah disetor di kontrak sebelumnya → dicetak di surat, tapi di luar Grand Total.
        'deposit_paid'  => post('deposit_paid') ? 1 : 0,
        // Centang di atas hanya bisa bilang SUDAH, tidak bisa bilang KAPAN —
        // padahal itu yang ditanya client. Mis. "sudah dibayarkan bulan Januari 2026".
        'deposit_note'  => mb_substr(trim((string) post('deposit_note', '')), 0, 140) ?: null,
        // Bentuk Rincian Pembayaran Sewa pada cetakan (migrasi 114). Pameran
        // harian ditagih sekali; kontrak bulanan dibaca per bulan. Dipilih per
        // dokumen, bukan ditebak — dua SKP bisa berisi angka sama persis tapi
        // harus dibaca berbeda.
        'rincian_gaya'  => post('rincian_gaya') === 'bulanan' ? 'bulanan' : 'ringkas',
        // Berapa periode dibayar di muka. 2 = periode pertama & terakhir,
        // kebiasaan di surat kertas. 0 = jadwalnya tidak dicetak.
        'dp_periode'    => (int) post('dp_periode', 0) > 0 ? min(24, (int) post('dp_periode')) : null,
        'jadwal_bayar'  => post('jadwal_bayar') ? 1 : 0,
        // Sembunyikan baris rincian yang tidak disepakati (migrasi 116): harga
        // per bulan yang diturunkan sendiri dari sewa borongan, Jaminan Area
        // Rp 0, dan Grand Total yang mengulang baris di atasnya.
        'rincian_ringkas' => post('rincian_ringkas') ? 1 : 0,
        // Baris "Biaya Sewa / Bulan" pada sewa borongan (migrasi 118) — kendali
        // SENDIRI: ada surat yang butuh baris ini hilang tapi Grand Total tetap.
        'sewa_bulan_sembunyi' => post('sewa_bulan_sembunyi') ? 1 : 0,
        // PPN dibulatkan ke bawah, bukan ke angka terdekat (migrasi 117).
        'ppn_bulat_bawah' => post('ppn_bulat_bawah') ? 1 : 0,
        // Harga bersih tanpa PPN untuk penyewa yang pajaknya di luar sistem.
        'ppn_flag'      => post('ppn_flag') ? 1 : 0,
        // Service Charge bulanan (kosong = tidak dikenakan).
        'sc_flag'       => post('sc_flag') ? 1 : 0,
        'sc_monthly'    => parse_rupiah((string) post('sc_monthly', '0')) ?: null,
        // Harga publish: tarif sebelum diskon, dicetak di dokumen supaya client,
        // legal, dan finance sama-sama melihat bahwa harganya memang diskon.
        // Tarif yang DIPAKAI tersimpan di unit_rate transaksinya; kolom ini
        // hanya pembandingnya, dan hanya sah bila benar-benar lebih besar.
        'diskon_aktif'  => post('diskon_aktif') ? 1 : 0,
        'tarif_publish' => _skp_tarif_publish_post() ?: null,
        // Listrik yang dicatat di dokumen ini (kosong = tidak menagih listrik).
        'electricity_flag'    => post('electricity_flag') ? 1 : 0,
        'electricity_monthly' => parse_rupiah((string) post('electricity_monthly', '0')) ?: null,
        'electricity_units'   => (int) post('electricity_units', 0) > 0 ? min(12, (int) post('electricity_units')) : null,
        'electricity_amount'  => parse_rupiah((string) post('electricity_amount', '0')) ?: null,
        'admin_siup'    => $siup ? 1 : 0,
        'admin_npwp'    => $npwp ? 1 : 0,
        'admin_ktp'     => $ktp ? 1 : 0,
        'note'          => trim((string) post('note')) ?: null,
        'detail_json'   => $docType === 'skp' ? null : json_encode(skp_detail_from_post($docType), JSON_UNESCAPED_UNICODE),
    ];
}

/**
 * Kolom milik dokumen Gudang dan Media yang berdiri sendiri, dibaca dari
 * kiriman formulirnya. $asal: baris yang tersimpan, atau null untuk dokumen baru.
 */
function _skp_mandiri_dari_post(PDO $pdo, int $pid, string $modKind, ?array $asal): array
{
    $f = [
        'module'       => $modKind,
        'client_id'    => (int) post('s_client_id') ?: null,
        'contact_id'   => (int) post('s_contact_id') ?: null,
        'master_code'  => trim((string) post('s_master_code', '')) ?: null,
        'start_date'   => trim((string) post('s_start_date', '')) ?: null,
        'end_date'     => trim((string) post('s_end_date', '')) ?: null,
        // Tarif yang DIPAKAI — kotak di atas tarif publish, kotak diskon
        // tarif hasil nego. Lihat _skp_tarif_publish_post().
        'unit_rate'    => (function () {
            $pub = (float) parse_rupiah((string) post('s_unit_rate', '0'));
            $dis = (float) parse_rupiah((string) post('tarif_diskon', '0'));
            return (post('diskon_aktif') && $dis > 0 && $pub > 0 && $dis < $pub) ? $dis : $pub;
        })(),
        'total_amount' => parse_rupiah((string) post('s_total_amount', '0')),
        'pic_name'     => (_skp_pic_kunci($pdo, $pid, $asal) ?? trim((string) post('s_pic_name', ''))) ?: null,
        // Pengakuan & Recurring — Gudang/Media tidak lewat Surat Penawaran,
        // jadi inilah satu-satunya tempat yang menentukannya. Isinya
        // diteruskan apa adanya ke transaksi saat dokumen disetujui.
        'billing_method'    => in_array(post('s_billing_method'), ['spread', 'anchor_cycle'], true)
                               ? (string) post('s_billing_method') : null,
        'cycle_recognition' => post('s_cycle_recognition') === 'cycle_end' ? 'cycle_end' : 'cycle_start',
        'recurring_flag'    => post('s_recurring_flag') ? 1 : 0,
        // Nominal per bulan. Tabelnya hanya muncul saat nilainya memang
        // jatuh ke lebih dari satu bulan, jadi berpindah ke "diakui
        // sekaligus" otomatis mengosongkan simpanan ini — bukan
        // meninggalkan paku lama yang diam-diam masih dipakai.
        'recognition_json'  => _skp_akui_dari_post(),
        // Prorata bulan kalender — hanya berarti pada kontrak berharga
        // bulanan (Gudang). Kotaknya memang hanya muncul di sana.
        'prorata_kalender'  => post('s_prorata_kalender') ? 1 : 0,
    ];
    // Gudang berharga bertahap: nilai dan pencatatan incomenya turun dari
    // tahapnya, bukan dari kotak harga yang sedang disembunyikan.
    if ($modKind === 'gudang' && ($h = skp_tahap_kiriman())) {
        $f = array_merge($f, [
            'unit_rate' => (float) ($h['tahap'][0]['sebulan'] ?? 0), 'total_amount' => $h['total'],
            'billing_method' => 'spread', 'recurring_flag' => 1, 'prorata_kalender' => 0, 'recognition_json' => null,
            'detail_json' => json_encode(skp_detail_from_post('sks'), JSON_UNESCAPED_UNICODE),
        ]);
    }
    return $f;
}

/** Sumber data dokumen mandiri menurut kiriman formulirnya, bukan yang tersimpan. */
function _skp_sumber_dari_post(PDO $pdo, int $pid, string $modKind, ?array $asal): array
{
    return skp_standalone_src($pdo, $pid, $modKind, _skp_mandiri_dari_post($pdo, $pid, $modKind, $asal)
        + ['deposit_amount' => $modKind === 'gudang' ? skp_deposit_dari_post() : post('deposit_raw', 0)]);
}

/**
 * PIC yang terkunci untuk akun sales di dokumen Gudang dan Media, atau null
 * kalau boleh memilih. Dokumen yang sudah tersimpan tetap memakai PIC-nya, dan
 * akun yang belum punya PIC memilih sendiri.
 *
 * Dipakai formulir DAN penyimpanan, supaya nama yang terlihat di layar selalu
 * sama dengan yang tertulis.
 */
function _skp_pic_kunci(PDO $pdo, int $pid, ?array $skp): ?string
{
    $sc = current_sales_scope($pdo, $pid);
    if (!$sc || $sc['pic'] === '') return null;
    return trim((string) ($skp['pic_name'] ?? '')) ?: $sc['pic'];
}

/** Kembali ke formulir dokumen, dengan tampilan yang sedang dipakai orangnya. */
function _skp_ke_form(array $p): void
{
    if (post('tampilan') === 'lama' || getv('tampilan') === 'lama') $p['tampilan'] = 'lama';
    redirect_to('skp_form', $p);
}

/**
 * Isian yang ditolak disimpan sebentar di sesi, supaya formulirnya tidak
 * terbuka kosong. Berkas unggahan tidak bisa ikut disimpan.
 */
function _skp_simpan_draft_sesi(int $id, string $modul): void
{
    $_SESSION['skp_draft'] = ['id' => $id, 'modul' => $modul, 'post' => array_diff_key($_POST, ['_csrf' => 1, 'id' => 1]), 'waktu' => time()];
}

/** Sekali pakai, dan hanya untuk dokumen yang sama. Lebih dari 30 menit dianggap basi. */
function _skp_ambil_draft_sesi(int $id, string $modul): array
{
    $d = $_SESSION['skp_draft'] ?? null;
    if (!is_array($d) || (int) ($d['id'] ?? 0) !== $id || (string) ($d['modul'] ?? '') !== $modul) return [];
    unset($_SESSION['skp_draft']);
    return time() - (int) ($d['waktu'] ?? 0) > 1800 ? [] : (array) $d['post'];
}

function skp_save(PDO $pdo): void
{
    require_permission('manage_skp');
    verify_csrf();
    $pid     = current_property_id();
    $id      = (int) post('id');
    $trxId   = (int) post('transaction_id');
    $offerId = (int) post('offer_id');
    $docType = in_array(post('doc_type'), ['sks', 'fu'], true) ? (string) post('doc_type') : 'skp';
    // Dokumen yang SUDAH ADA: sumber & jenisnya diambil dari barisnya sendiri,
    // bukan dari formulir. Mempercayai POST di sini berarti satu pengiriman bisa
    // menyuruh dokumen A membaca data transaksi/penawaran milik dokumen B —
    // dan isinya tertulis ke dokumen yang salah.
    $asalRow = null;
    $dariTerbuang = false;
    if ($id) {
        // status/pic_name/created_by ikut diambil: dipakai memeriksa ulang di
        // server apakah dokumen ini memang masih boleh diubah masa sewa & harganya.
        $asal = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ?');
        $asal->execute([$id, $pid]);
        if ($asalRow = $asal->fetch()) {
            $offerId = (int) ($asalRow['offer_id'] ?: ($asalRow['offer_id_lama'] ?? 0));
            $trxId   = (int) ($asalRow['transaction_id'] ?? 0);
            $docType = in_array($asalRow['doc_type'] ?? '', ['sks', 'fu'], true) ? (string) $asalRow['doc_type'] : 'skp';
            // Dokumennya terhapus sementara formulir ini masih terbuka di tab
            // lain. Menyimpan ke barisnya berarti isian orang masuk ke dokumen
            // yang tidak tampil di mana pun. Draft yang dibuang sendiri: isiannya
            // disimpan sebagai dokumen BARU, tidak ada yang hilang. Yang dihapus
            // lewat pengajuan: ditolak, keputusannya tidak boleh dilompati.
            if (!empty($asalRow['deleted_at'])) {
                if (trim((string) ($asalRow['deleted_by'] ?? '')) !== '') _skp_tolak_terhapus($asalRow, $id);
                $dariTerbuang = true;
                $id = 0;
                $asalRow = null;
            }
        }
    }
    // Dokumen Gudang/Media yang berdiri sendiri: sumbernya kolom dokumen ini.
    $standalone = post('standalone') === '1' && $docType !== 'skp';
    $modKind    = $standalone ? skp_doc_module($docType) : '';
    $doSubmit = post('action') === 'submit';

    $sFields = [];
    if ($standalone) {
        $sFields = _skp_mandiri_dari_post($pdo, $pid, $modKind, $asalRow);
        $src = skp_standalone_src($pdo, $pid, $modKind, array_merge($sFields,
            ['deposit_amount' => $modKind === 'gudang' ? skp_deposit_dari_post() : post('deposit_raw', 0)]));
        // Tanggalnya boleh saja baru diubah di pengiriman ini — bulan yang tidak
        // lagi dicakup dibuang sebelum apa pun menyimpannya.
        $sFields['recognition_json'] = _skp_akui_sesuai_periode($sFields['recognition_json'] ?? null, $src);
        $src['recognition_json'] = (string) ($sFields['recognition_json'] ?? '');
        if (skp_sebar($src)) $sFields['recurring_flag'] = $src['recurring_flag'] = 1;
    } else {
        $src = $offerId ? _skp_source_from_offer($pdo, $offerId, $pid) : _skp_source($pdo, $trxId, $pid);
    }
    if (!$src) {
        flash($dariTerbuang ? 'Draft ini sudah dibuang dan sumbernya sudah tidak ada, jadi tidak bisa disimpan lagi.'
                            : 'Sumber (penawaran/transaksi) tidak valid.');
        redirect_to($offerId ? 'offers' : 'skp');
    }
    // Masa sewa terbalik tidak boleh tersimpan. Dokumen yang terlanjur begitu
    // membuat perhitungan alokasi melempar galat, dan halaman formulirnya —
    // satu-satunya tempat yang bisa membetulkannya — ikut mati.
    $mulaiSimpan   = (string) ($sFields['start_date'] ?? $src['start_date'] ?? '');
    $selesaiSimpan = (string) ($sFields['end_date'] ?? $src['end_date'] ?? '');
    if (_skp_masa_terbalik($mulaiSimpan, $selesaiSimpan)) {
        flash('Dokumen tidak disimpan: Tanggal Selesai (' . $selesaiSimpan . ') mendahului '
            . 'Tanggal Mulai (' . $mulaiSimpan . '). Betulkan dulu masa sewanya.');
        _skp_simpan_draft_sesi($id, $modKind);
        _skp_ke_form($id ? ['id' => $id] : ($modKind !== '' ? ['module' => $modKind] : ($offerId ? ['offer_id' => $offerId] : ['transaction_id' => $trxId])));
    }
    // Masa sewa & harga pada dokumen perpanjangan dimiliki oleh transaksinya.
    // Kalau PIC mengubahnya di formulir ini, perubahannya ditulis ke transaksi
    // DULU, lalu sumbernya dibaca ulang — supaya sisa penyimpanan di bawah
    // (nilai dokumen, pembagian income, rincian) memakai angka yang baru.
    $kabarPeriode = '';
    if (!$standalone && !$offerId && $trxId && isset($_POST['p_start_date'])) {
        $pesanPeriode = _skp_simpan_periode($pdo, $pid, $trxId, $asalRow, $src);
        if ($pesanPeriode !== '') {
            $src = _skp_source($pdo, $trxId, $pid) ?: $src;
            flash($pesanPeriode);
        }
        // Digabung ke pesan penutup. flash() hanya menyimpan satu pesan, jadi
        // "harga tidak diubah" dulu tertimpa "Draft disimpan".
        $kabarPeriode = trim((string) flash());
        if ($kabarPeriode !== '') $kabarPeriode .= ' ';
    }
    $clientId = (int) ($src['client_id'] ?? 0);


    $ktp  = trim((string) post('ktp_pj')) ?: null;
    $npwp = trim((string) post('npwp_no')) ?: null;
    $siup = trim((string) post('siup_no')) ?: null;
    $fields = _skp_fields_dari_post($docType);
    $fields = array_merge($fields, $sFields);
    if ($docType === 'sks' && !$standalone) {
        [$tglA, $tglB] = skp_tahap_tanggal_post();
        $src = skp_tahap_sumber($src, ['detail_json' => $fields['detail_json'], 'start_date' => $tglA, 'end_date' => $tglB]);
    }
    $uname = clara_pelaku();
    // Nomor identitas wajib sebelum submit approval (KTP/NPWP/SIUP).
    $missNum = [];
    // CLIENT wajib — dan ini yang paling mudah terlewat. Kotak client adalah
    // kotak PENCARIAN: kalau namanya diketik tetapi tidak dipilih dari daftar,
    // teksnya terlihat terisi sementara nilainya kosong. Dulu client hanya
    // diperiksa saat persetujuan, sehingga dokumen tanpa client tetap naik ke
    // antrean manager — dan baru ketahuan di sana, oleh orang yang tidak bisa
    // membetulkannya. Diperiksa di sini supaya tertahan di tangan pembuatnya.
    // Untuk dokumen Gudang/Media yang BARU, clientnya baru datang di pengiriman
    // ini — $src masih memuat keadaan sebelum disimpan. Jadi yang diperiksa
    // nilai efektifnya, bukan hanya yang sudah tersimpan.
    $clientEfektif = $clientId ?: (int) post('s_client_id');
    if ($clientEfektif <= 0) $missNum[] = 'Client (ketik namanya lalu PILIH dari daftar)';
    if (!$ktp)  $missNum[] = 'Nomor KTP';
    if (!$npwp) $missNum[] = 'Nomor NPWP';
    if (!empty($src['tahap']) && ($galatTahap = skp_tahap_halangan($pdo, $pid, $src, $clientEfektif, $trxId, $id))) $missNum[] = $galatTahap;
    // Pembagian income harus PAS dengan nilai kontrak — kurang atau lebih
    // sedikit pun membuat laporan per PIC tidak lagi berjumlah sama dengan
    // pendapatan properti. Acuannya nilai sumber, bukan angka yang diketik.
    $bagi = _skp_bagi_dari_post($pdo, $pid);
    // Nama di luar master_pic aktif tidak akan muncul di laporan per PIC —
    // ditolak terang-terangan, bukan diam-diam hilang.
    $picSalah = array_column(array_filter($bagi, fn($b) => isset($b['valid']) && !$b['valid']), 'pic');
    if ($picSalah) {
        $missNum[] = 'PIC tidak dikenal / tidak aktif: ' . implode(', ', $picSalah);
        // Jangan disimpan sekalipun sebagai draft: pada SKP perpanjangan
        // transaksinya sudah ada, jadi nama asing itu langsung ikut tertulis ke
        // baris alokasi dan tidak akan pernah muncul di laporan mana pun.
        $bagi = array_values(array_filter($bagi, fn($b) => !isset($b['valid']) || $b['valid']));
    }
    // Paket: satu dokumen melahirkan beberapa transaksi, jadi daftar NOMINAL
    // tunggal tidak punya arti — dibuang supaya tidak tersimpan lalu terabaikan
    // diam-diam. Pembagiannya ditentukan per komponen, di bawah ini.
    if ($bagi && !empty($src['is_bundle'])) {
        $bagi = [];
        flash('Pembagian nominal tidak dipakai pada dokumen Paket — yang berlaku adalah kolom "Income ke PIC" pada tiap komponen.');
    }
    // PIC penerima income tiap komponen paket. Tiap komponen terbit sebagai
    // transaksinya sendiri, jadi satu komponen utuh jatuh ke satu sales.
    $itemPic = _skp_item_pic_dari_post($pdo, $pid, $offerId);
    if ($itemPic['asing']) {
        $missNum[] = 'PIC komponen tidak dikenal / tidak aktif: ' . implode(', ', $itemPic['asing']);
    }
    // Nominal diakui per bulan WAJIB berjumlah sama dengan nilai kontraknya.
    //
    // Kalau meleset, yang terjadi bukan error melainkan sesuatu yang jauh lebih
    // buruk: saat dokumen ditandatangani, AllocationService menyamakan nilai
    // kontrak dengan jumlah alokasinya — sehingga angka yang sudah tercetak dan
    // diteken di surat berubah sendiri sesudahnya. Exhibition sudah dijaga
    // begini di halaman Transaksi; Gudang/Media dijaga di sini, di satu-satunya
    // tempat yang bisa mengaturnya.
    if ($standalone) {
        $akuiCek = json_decode((string) ($sFields['recognition_json'] ?? ''), true);
        if (is_array($akuiCek) && $akuiCek) {
            $jmlAkui  = round(array_sum($akuiCek));
            $nilaiDoc = round((float) ($sFields['total_amount'] ?? 0));
            if ($jmlAkui !== $nilaiDoc) {
                $missNum[] = 'Nominal diakui per bulan berjumlah ' . money($jmlAkui)
                    . ', tidak sama dengan Total Nilai Sewa ' . money($nilaiDoc)
                    . ' (selisih ' . money(abs($nilaiDoc - $jmlAkui)) . ')';
            }
        }
    }
    if ($bagi) {
        $acuanBagi = round((float) ($src['catat']['total'] ?? ($src['final_amount'] ?: $src['total_calculated'])));
        $jumlahBagi = round(array_sum(array_column($bagi, 'amount')));
        if ($jumlahBagi !== $acuanBagi) {
            $selisih = $acuanBagi - $jumlahBagi;
            $missNum[] = 'Pembagian income ' . ($selisih > 0 ? 'kurang ' : 'lebih ') . money(abs($selisih))
                . ' (terbagi ' . money($jumlahBagi) . ' dari ' . money($acuanBagi) . ')';
        }
    }

    if ($id) {
        $cur = $pdo->prepare('SELECT status, pic_name, created_by FROM skp_documents WHERE id = ? AND property_id = ?');
        $cur->execute([$id, $pid]);
        $curRow = $cur->fetch() ?: [];
        $st = $curRow['status'] ?? '';
        if (!in_array($st, ['draft', 'rejected'], true)) { flash('Sudah disubmit/disetujui — tidak bisa diubah.'); _skp_ke_form(['id' => $id]); }
        // Penjaga server: layar sudah menyembunyikan tombolnya, tapi izin
        // manage_skp juga dipegang pemeriksa — jadi hak memperbaiki dipastikan
        // di sini, bukan hanya di tampilan.
        if (!_skp_pemilik($pdo, $pid, $curRow, $src)) {
            flash('Hanya PIC dokumen ini yang bisa memperbaikinya. Sampaikan koreksi lewat catatan pengembalian.');
            _skp_ke_form(['id' => $id]);
        }
        // Proses upload dulu agar validasi lampiran wajib akurat.
        $gagalUnggah = _skp_handle_uploads($pdo, $id, $uname, $clientId);
        _skp_update_master($pdo, $clientId, $ktp, $npwp, $siup);
        $blockMsg = '';
        if ($doSubmit && ($miss = array_merge($missNum, _skp_missing_required($pdo, $id)))) {
            $doSubmit = false;
            $blockMsg = 'Belum bisa submit — lengkapi dulu: ' . implode(', ', $miss) . '. Disimpan sebagai draft.';
        }
        // Berkas yang ditolak disebut lebih dulu dan apa adanya. Tanpa ini
        // pengunggah hanya melihat "lampirannya belum ada" padahal dia yakin
        // sudah memilih berkasnya — dan tidak ada petunjuk apa pun untuk
        // memperbaikinya.
        if ($gagalUnggah) {
            $blockMsg = 'Lampiran GAGAL diunggah → ' . implode(' | ', $gagalUnggah)
                      . ($blockMsg !== '' ? ' — ' . $blockMsg : '');
        }
        $newStatus = $doSubmit ? 'submitted' : 'draft';
        // Kolom yang diperbarui mengikuti $fields — dokumen mandiri otomatis ikut
        // menyimpan client / unit / periode / nilai miliknya sendiri.
        $setCols = implode(', ', array_map(fn($c) => "$c=:$c", array_keys($fields)));
        // Setiap submit (termasuk submit ulang setelah ditolak) memulai rantai
        // persetujuan dari tahap pertama.
        $sql = 'UPDATE skp_documents SET ' . $setCols . ', status=:status, reject_note=NULL,
                approval_level=' . ($doSubmit ? '0' : 'approval_level') . ',
                submitted_at=' . ($doSubmit ? 'CURRENT_TIMESTAMP' : 'submitted_at') . ',
                updated_at=CURRENT_TIMESTAMP, updated_by=:uname
                WHERE id=:id AND property_id=:pid';
        $pdo->prepare($sql)->execute(array_merge($fields, [':status' => $newStatus, ':uname' => $uname, ':id' => $id, ':pid' => $pid]));
        _skp_simpan_bagi($pdo, $pid, $id, $trxId ?: null, $bagi, $uname);
        _skp_simpan_item_pic($pdo, $pid, $id, $itemPic['peta'], $uname);
        audit($pdo, $doSubmit ? 'submit' : 'update', 'skp_documents', (string) $id, $fields);
        flash($kabarPeriode . ($blockMsg ?: ($doSubmit ? 'Dokumen disubmit untuk approval.' : 'Draft disimpan.')));
        _skp_ke_form(['id' => $id]);
    }

    // Idempotensi (anti double-submit): bila penawaran ini sudah punya SKP,
    // jangan buat duplikat — arahkan ke yang sudah ada. Mirror guard di
    // skp_form() (render-path) + dilindungi UNIQUE index (migrasi 036).
    if ($dupId = skp_aktif_id($pdo, $pid, $offerId, $trxId)) {
        if ($dariTerbuang) flash('Draft yang tadi dibuka sudah dibuang, dan dokumen penggantinya sudah ada. Isian barusan tidak disimpan; ini dokumen yang berlaku.');
        _skp_ke_form(['id' => $dupId]);
    }

    // INSERT baru (offer-based atau legacy transaksi). Selalu draft dulu →
    // setelah lampiran terproses & lolos validasi, baru dipromosikan ke submitted.
    $cols = array_keys($fields);
    $place = array_map(fn($c) => ':' . $c, $cols);
    $sql = 'INSERT INTO skp_documents (property_id, doc_type, offer_id, transaction_id, status, created_by, '
         . implode(', ', $cols) . ')
         VALUES (:pid, :doc, :offer, :trx, \'draft\', :uname, '
         . implode(', ', $place) . ')';
    // Draft lama yang sudah dibuang/dihapus melepas penawarannya lebih dulu,
    // satu transaksi dengan INSERT-nya: kalau dokumen barunya gagal terbit,
    // yang lama tidak ikut tercerabut. Penawaran/transaksinya dikunci supaya dua
    // kiriman bersamaan diproses bergiliran — yang kedua diarahkan ke dokumen
    // yang baru saja dibuat oleh yang pertama.
    $pdo->beginTransaction();
    try {
        if ($offerId || $trxId) {
            $kunci = $pdo->prepare('SELECT id FROM ' . ($offerId ? 'offers' : 'transactions') . ' WHERE id = ? FOR UPDATE');
            $kunci->execute([$offerId ?: $trxId]);
            $kunci->fetchAll();
            if ($dupId = skp_aktif_id($pdo, $pid, $offerId, $trxId)) {
                $pdo->rollBack();
                _skp_ke_form(['id' => $dupId]);
            }
        }
        $dilepas = skp_lepas_terhapus($pdo, $pid, $offerId, $trxId);
        $pdo->prepare($sql)->execute(array_merge($fields, [
            ':pid' => $pid, ':doc' => $docType, ':offer' => $offerId ?: null,
            ':trx' => $offerId ? null : ($trxId ?: null), ':uname' => $uname,
        ]));
        $newId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // Race double-submit yang lolos guard di atas → UNIQUE uniq_skp_offer
        // (migrasi 036) menolak, atau basis datanya meminta diulang (1020, 1205,
        // 1213). Tangani anggun: arahkan ke SKP yang sudah ada, jangan biarkan
        // jadi fatal 500.
        if (in_array($e->errorInfo[1] ?? 0, [1062, 1020, 1205, 1213], true) && ($dupId = skp_aktif_id($pdo, $pid, $offerId, $trxId))) {
            _skp_ke_form(['id' => $dupId]);
        }
        throw $e;
    }
    foreach ($dilepas as $lamaId) {
        audit($pdo, 'digantikan', 'skp_documents', (string) $lamaId, ['pengganti' => $newId],
            array_filter(['offer_id' => $offerId, 'transaction_id' => $offerId ? 0 : $trxId]));
    }
    _skp_simpan_bagi($pdo, $pid, $newId, $trxId ?: null, $bagi, $uname);
    _skp_simpan_item_pic($pdo, $pid, $newId, $itemPic['peta'], $uname);
    $gagalUnggah = _skp_handle_uploads($pdo, $newId, $uname, $clientId);
    _skp_update_master($pdo, $clientId, $ktp, $npwp, $siup);
    audit($pdo, 'create', 'skp_documents', (string) $newId, $fields);

    // Berkas yang ditolak disebut lebih dulu — lihat catatan di _skp_handle_uploads().
    $awalan = ($dariTerbuang ? 'Draft yang tadi dibuka sudah dibuang, jadi isiannya disimpan sebagai dokumen baru. ' : '')
            . ($gagalUnggah ? 'Lampiran GAGAL diunggah → ' . implode(' | ', $gagalUnggah) . '. ' : '');
    if ($doSubmit && ($miss = array_merge($missNum, _skp_missing_required($pdo, $newId)))) {
        flash($awalan . 'Dibuat sebagai draft. Belum bisa submit — lengkapi dulu: ' . implode(', ', $miss) . '.');
    } elseif ($gagalUnggah) {
        flash($awalan . 'Sisanya tersimpan.');
    } elseif ($doSubmit) {
        $pdo->prepare("UPDATE skp_documents SET status='submitted', submitted_at=CURRENT_TIMESTAMP WHERE id=? AND property_id=?")->execute([$newId, $pid]);
        flash($awalan . 'Dokumen dibuat & disubmit untuk approval.');
    } else {
        flash($awalan . 'Draft dibuat.');
    }
    _skp_ke_form(['id' => $newId]);
}

/**
 * Buat transaksi + alokasi dari konfirmasi yang di-approve (offer-based).
 * Ini titik di mana deal masuk ke analitik CLARA (Dashboard/Achievement/Recurring).
 */
// $item != null → mode PAKET: transaksi untuk satu komponen offer_items
// (segmen/titik/harga sendiri), periode & client tetap dari $src (level offer).
/**
 * Tautkan pembagian income milik dokumen ke transaksi yang baru terbit saat
 * approve, lalu terapkan ke alokasinya. Dipakai hanya untuk dokumen yang
 * melahirkan SATU transaksi — pada paket, nilainya terpecah per komponen
 * sehingga pembagian per PIC tidak punya arti tunggal.
 */
function _skp_tautkan_bagi(PDO $pdo, int $skpId, int $trxId): void
{
    $st = $pdo->prepare('UPDATE transaction_pic_splits SET transaction_id = ? WHERE skp_id = ?');
    $st->execute([$trxId, $skpId]);
    if ($st->rowCount() > 0) {
        require_once dirname(__DIR__) . '/AllocationService.php';
        AllocationService::terapkanPembagian($pdo, $trxId);
    }
}

/**
 * Salin jadwal harga dari penawaran ke transaksi yang baru terbit, lalu hitung
 * ulang alokasinya supaya tiap bulan memakai nominal tahapnya. Dipanggil
 * SEBELUM transaksi dipakai laporan.
 */
function _skp_salin_tahap(PDO $pdo, int $pid, ?int $offerId, int $trxId): int
{
    if (!$offerId || !$trxId) return 0;
    require_once dirname(__DIR__) . '/AllocationService.php';
    $tahap = AllocationService::priceSteps($pdo, null, $offerId);
    if (!$tahap) return 0;
    $pdo->prepare('DELETE FROM price_steps WHERE transaction_id = ?')->execute([$trxId]);
    $ins = $pdo->prepare('INSERT INTO price_steps (property_id, offer_id, transaction_id, effective_from, monthly_amount, label, created_by) VALUES (?,?,?,?,?,?,?)');
    foreach ($tahap as $t) $ins->execute([$pid, $offerId, $trxId, $t['from'], $t['amount'], $t['label'] ?: null, 'skp_approve']);
    return count($tahap);
}

function _skp_create_transaction(PDO $pdo, array $skp, array $src, int $pid, ?array $item = null): int
{
    // Harga bertahap: transaksinya memuat bagian yang dicatat, bukan selalu
    // seluruh masa sewa di suratnya.
    $tahapCatat = !$item && !empty($src['catat']['steps']) ? $src['catat'] : null;
    if ($tahapCatat) {
        $src = array_merge($src, [
            'start_date' => $tahapCatat['mulai'], 'end_date' => $tahapCatat['selesai'], 'contract_months' => $tahapCatat['bulan'],
            'unit_rate' => $tahapCatat['tarif'], 'final_amount' => $tahapCatat['total'], 'total_calculated' => $tahapCatat['total'],
        ]);
    }
    $start  = (string) $src['start_date'];
    $end    = (string) $src['end_date'];
    $months = (int) ($src['contract_months'] ?? 1);
    // Nilai per-komponen bila paket, else nilai offer tunggal.
    $module     = $item ? $item['segment']                 : $src['module'];
    $masterCode = $item ? $item['master_code']             : $src['master_code'];
    $total      = $item ? (float) $item['total_amount']    : (float) ($src['final_amount'] ?: $src['total_calculated']);
    $unitRate   = $item ? (float) $item['unit_rate']       : (float) ($src['unit_rate'] ?? 0);
    $area       = $item ? (float) $item['area_sqm']        : (float) ($src['area_sqm'] ?? 0);
    $slots      = $item ? (float) $item['slots']           : (float) ($src['slots'] ?? 1);
    $pricing    = $item ? ($item['pricing_type'] ?: $src['pricing_type']) : $src['pricing_type'];
    $noteAdd    = $item ? trim((string) ($item['name_snapshot'] ?? '')) : '';
    // Pengakuan ditentukan di penawaran (billing_method). Bila tak ada (legacy),
    // jatuh ke tebakan: HANYA kontrak multi-bulan yang dipecah. Sekadar
    // melewati batas bulan bukan alasan — satu acara dicatat utuh di bulan ia
    // dimulai, sama seperti di berkas tim. Tebakan lama memecahnya dua.
    $bm = $src['billing_method'] ?? '';
    $spread = in_array($bm, ['spread', 'anchor_cycle'], true)
        ? $bm === 'spread'
        : ($months > 1);
    $cycleRec = ($src['cycle_recognition'] ?? '') === 'cycle_end' ? 'cycle_end' : 'cycle_start';

    $trx = [
        'property_id'      => $pid,
        'module'           => $module,
        'client_id'        => $src['client_id'] ?: null,
        'contact_id'       => $src['contact_id'] ?: null,
        'master_code'      => $masterCode,
        'period_key'       => substr($start, 0, 7),
        'content_note'     => $noteAdd ?: ($src['content_note'] ?? null),
        'start_date'       => $start,
        'end_date'         => $end,
        'quantity'         => (float) ($src['quantity'] ?? 1),
        'slots'            => $slots,
        'area_sqm'         => $area,
        'pricing_type'     => $pricing,
        'unit_rate'        => $unitRate,
        'contract_months'  => $months ?: null,
        'billing_method'   => $spread ? 'spread' : 'anchor_cycle',
        // Model prorata ikut turun dari penawaran. Kalau tertinggal di sini,
        // surat memakai cara bulan kalender sementara laporan memakai siklus
        // tanggal — dan angkanya akan beda ratusan ribu tanpa ada yang tahu.
        'prorata_kalender' => (int) ($src['prorata_kalender'] ?? 0),
        'recurring_flag'   => $spread ? 1 : (int) ($src['recurring_flag'] ?? 0),
        'cycle_recognition'=> $cycleRec,
        'total_calculated' => $total,
        'override_amount'  => $total,
        'final_amount'     => $total,
        // Komponen paket boleh jatuh ke sales yang berbeda dari PIC dokumen —
        // itu dipilih di kolom "Income ke PIC" pada formulir SKP. Kosong berarti
        // memang ikut PIC dokumen.
        'pic_name'         => (trim((string) ($item['pic_name'] ?? '')) !== '')
                              ? (string) $item['pic_name'] : ($src['pic_name'] ?? null),
        'referrer_name'    => $src['referrer_name'] ?? null,
        'remarks'          => 'Dari ' . skp_doc_short((string) ($skp['doc_type'] ?? 'skp')) . ' ' . ($skp['skp_no'] ?? '') . ($noteAdd ? ' · ' . $noteAdd : ''),
        'invoice_no'       => null,
        // Yang menginput adalah pembuat dokumennya, bukan yang menyetujui —
        // fungsi ini memang berjalan di sesi penyetuju.
        'created_by'       => trim((string) ($skp['created_by'] ?? '')) ?: clara_pelaku('system', null,
                                (string) ($item['pic_name'] ?? $src['pic_name'] ?? '')),
    ];
    $cols = array_keys($trx);
    $ph   = array_map(fn($c) => ':' . $c, $cols);
    $vals = [];
    foreach ($trx as $k => $v) $vals[':' . $k] = $v;
    $pdo->prepare('INSERT INTO transactions (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $ph) . ')')->execute($vals);
    $tid = (int) $pdo->lastInsertId();
    if ($tahapCatat) skp_tahap_simpan($pdo, $pid, $tid, $tahapCatat['steps']);
    // Nominal pengakuan per bulan yang sudah ditentukan di dokumen Gudang/Media
    // diteruskan sebagai nominal bulanan khusus transaksinya. Yang membangun
    // alokasinya (_skp_bangun_alokasi) membaca simpanan ini sendiri, jadi cukup
    // ditulis sekali di sini.
    //
    // Hanya untuk dokumen tunggal: komponen paket punya nilainya masing-masing,
    // dan satu daftar bulan tidak bisa mewakili semuanya.
    if (!$item) {
        $akui = json_decode((string) ($src['recognition_json'] ?? ''), true);
        if (is_array($akui) && $akui) {
            require_once dirname(__DIR__) . '/AllocationService.php';
            AllocationService::simpanMonthOverrides($pdo, $pid, $tid, $akui, clara_pelaku(), true);
        }
    }
    // Alokasi bulanannya SENGAJA belum dibuat di sini. Kesepakatan baru sah
    // setelah diparaf Asst. Manager, disetujui Manager, DAN ditandatangani
    // client; sampai saat itu transaksinya memang sudah ada (perlu nomor &
    // tautan dokumen) tetapi tidak menyumbang satu rupiah pun ke laporan.
    // Yang membangunnya: _skp_bangun_alokasi(), dipanggil saat tanda tangan.
    return $tid;
}

/**
 * Bangun alokasi bulanan untuk seluruh transaksi milik satu dokumen.
 *
 * Dipanggil saat CLIENT MENANDATANGANI — inilah titik sebuah kesepakatan mulai
 * dihitung sebagai pendapatan. Satu dokumen bisa memayungi beberapa transaksi
 * (penawaran paket), jadi yang dicari bukan hanya transaction_id dokumennya
 * tetapi juga semua transaksi yang menunjuk balik lewat skp_id.
 */
function _skp_bangun_alokasi(PDO $pdo, int $skpId, int $pid): int
{
    $q = $pdo->prepare('SELECT t.* FROM transactions t
                         WHERE t.property_id = ? AND t.deleted_at IS NULL
                           AND (t.skp_id = ?
                                OR t.id = (SELECT s.transaction_id FROM skp_documents s WHERE s.id = ?))');
    $q->execute([$pid, $skpId, $skpId]);
    $n = 0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) {
        // Selalu dibangun ulang, tidak dilewati walau sudah ada: saveAllocations
        // menghapus-lalu-menulis, dan dokumen yang sempat direvisi harus memakai
        // angka versi terakhir, bukan sisa hitungan lama.
        // anchor_cycle: seluruh nilai diakui pada satu periode saja — sama persis
        // dengan perilaku saat transaksinya dibuat.
        if (($t['billing_method'] ?? '') !== 'spread') $t['recognition_period'] = $t['period_key'];
        AllocationService::saveAllocations($pdo, (int) $t['id'], $t);
        $n++;
    }
    return $n;
}

/**
 * Dokumen yang sudah dibuang/dihapus tidak boleh diproses lagi: disetujui,
 * ditolak, direvisi, maupun ditandatangani. Dipanggil tepat setelah barisnya
 * dibaca, sebelum pemeriksaan status.
 *
 * @param array|false|null $skp
 */
function _skp_tolak_terhapus($skp, int $id): void
{
    if (!$skp || empty($skp['deleted_at'])) return;
    flash('Dokumen ini sudah ' . (trim((string) ($skp['deleted_by'] ?? '')) === '' ? 'dibuang' : 'dihapus')
        . ' pada ' . date('d/m/Y H:i', strtotime((string) $skp['deleted_at'])) . ', jadi tidak bisa diproses lagi.');
    redirect_to('skp_form', ['id' => $id]);
}

// ─── Approve (manager) ───────────────────────────────────────────────────────
function skp_approve(PDO $pdo): void
{
    require_permission('approve_skp');
    verify_csrf();
    $pid = current_property_id();
    $id  = (int) post('id');

    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ?');
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    _skp_tolak_terhapus($skp, $id);
    if (!$skp || $skp['status'] !== 'submitted') { flash('SKP tidak dalam status menunggu approval.'); redirect_to('skp_form', ['id' => $id]); }

    // ── Rantai persetujuan berjenjang ──────────────────────────────────────
    // Bila properti ini mengatur rantai (mis. Asst. Manager paraf dulu, baru
    // Manager), tahap sebelum yang terakhir HANYA menaikkan tingkat — nomor
    // dokumen dan transaksinya belum boleh terbit. Tanpa konfigurasi, bagian
    // ini dilewati seluruhnya dan alurnya persis seperti sebelumnya.
    require_once dirname(__DIR__) . '/ApprovalLine.php';
    require_once dirname(__DIR__) . '/AllocationService.php';
    $alur = ApprovalLine::steps($pdo, $pid, (string) ($skp['doc_type'] ?? 'skp'));
    if ($alur) {
        $tahap = ApprovalLine::currentStep($skp, $alur);
        if (!$tahap) { flash('Seluruh tahap persetujuan sudah terlewati.'); redirect_to('skp_form', ['id' => $id]); }
        if (!ApprovalLine::canAct($pdo, $pid, $skp, $alur)) {
            flash('Dokumen ini sedang menunggu ' . $tahap['label'] . ' — belum giliran Anda.');
            redirect_to('skp_form', ['id' => $id]);
        }
        $wakil = ApprovalLine::mewakili($pdo, $pid, $skp, $alur)
            ? ' (mewakili ' . $tahap['label'] . ')' : '';
        if (!ApprovalLine::isFinalStep($skp, $alur)) {
            // Tahap antara: TIDAK menerbitkan nomor, TIDAK melahirkan transaksi.
            // Yang terjadi hanya dua hal, dan keduanya harus terjadi bersama —
            // kalau tingkatnya naik tapi jejaknya gagal tersimpan, dokumen maju
            // tanpa bukti siapa yang memparaf. Jadi dibungkus satu transaksi DB.
            $lama = (int) $skp['approval_level'];
            $naik = $lama + 1;
            $pdo->beginTransaction();
            try {
                // Syarat approval_level = nilai yang tadi dibaca: dua orang yang
                // menekan Paraf bersamaan tidak boleh membuat dokumen melompati
                // satu tahap.
                $upd = $pdo->prepare('UPDATE skp_documents SET approval_level = ?
                                       WHERE id = ? AND property_id = ? AND status = \'submitted\' AND approval_level = ?');
                $upd->execute([$naik, $id, $pid, $lama]);
                if ($upd->rowCount() === 0) {
                    $pdo->rollBack();
                    flash('Dokumen ini baru saja ditangani orang lain — silakan muat ulang halamannya.');
                    redirect_to('skp_form', ['id' => $id]);
                }
                ApprovalLine::record($pdo, $pid, $id, $tahap['step_no'], $tahap['role_name'], 'paraf',
                    trim((string) post('approval_note')) . $wakil, true);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('paraf SKP gagal (id=' . $id . '): ' . $e->getMessage());
                flash('Paraf gagal disimpan, dokumen tidak berubah. Coba lagi.');
                redirect_to('skp_form', ['id' => $id]);
            }
            audit($pdo, 'skp_paraf', 'skp_documents', (string) $id,
                ['tahap' => $tahap['step_no'], 'jabatan' => $tahap['role_name'], 'mewakili' => $wakil !== '']);
            $berikut = $alur[$naik] ?? null;
            flash('Diparaf sebagai ' . $tahap['label'] . $wakil . '.'
                . ($berikut ? ' Dokumen diteruskan ke ' . $berikut['label'] . '.' : ''));
            redirect_to('skp_form', ['id' => $id]);
        }
        // Tahap terakhir → lanjut ke penerbitan nomor di bawah.
        $tahapAkhir = $tahap;
        $wakilAkhir = $wakil;
    }

    // Dokumen Gudang/Media berdiri sendiri: sumbernya kolom dokumen itu sendiri.
    $standalone = empty($skp['offer_id']) && empty($skp['transaction_id']);
    $src = $standalone
        ? skp_standalone_src($pdo, $pid, skp_doc_module((string) $skp['doc_type']), $skp)
        : ((int) ($skp['offer_id'] ?? 0)
            ? _skp_source_from_offer($pdo, (int) $skp['offer_id'], $pid)
            : _skp_source($pdo, (int) $skp['transaction_id'], $pid));
    if (!$src) { flash('Sumber (penawaran/transaksi) tidak ditemukan.'); redirect_to('skp'); }
    if ($standalone && (empty($src['client_id']) || empty($src['start_date']) || empty($src['end_date']))) {
        flash('Data sewa belum lengkap (client &amp; periode wajib) — minta sales melengkapi dulu.');
        redirect_to('skp_form', ['id' => $id]);
    }
    if (($skp['doc_type'] ?? '') === 'sks') $src = skp_tahap_sumber($src, $skp);
    if (!empty($src['tahap']) && ($galatTahap = skp_tahap_halangan($pdo, $pid, $src, (int) $src['client_id'], (int) $skp['transaction_id'], $id))) {
        flash('Dokumen belum bisa disetujui. ' . $galatTahap . '. Kembalikan ke pembuatnya untuk dibetulkan.');
        redirect_to('skp_form', ['id' => $id]);
    }

    // Nomor dokumen: {SKP|SKS}/{EW|PC}/{tahun}/{urut}
    $year  = (int) date('Y');
    $prop  = current_property();
    $code  = _skp_prop_code($prop['key'] ?? '');
    $prefix = skp_doc_short((string) ($skp['doc_type'] ?? 'skp'));

    // Paket: ambil komponen lebih dulu (dipakai utk snapshot itemize + loop transaksi).
    $isBundleSrc = !empty($src['is_bundle']);
    $bundleRows = [];
    if (!empty($skp['offer_id'])) {
        $bq = $pdo->prepare('SELECT * FROM offer_items WHERE offer_id = ? ORDER BY sort_order ASC, id ASC');
        $bq->execute([(int) $skp['offer_id']]);
        $bundleRows = $bq->fetchAll();
    }
    // PIC penerima income tiap komponen, sebagaimana ditentukan di formulir
    // dokumen ini. Ditempelkan ke barisnya supaya transaksi yang terbit nanti
    // langsung lahir atas nama yang benar — bukan diperbaiki belakangan, saat
    // achievement-nya sudah terlanjur terhitung ke orang lain.
    $petaItemPic = [];
    $pip = $pdo->prepare('SELECT offer_item_id, pic_name FROM skp_item_pic WHERE skp_id = ?');
    $pip->execute([$id]);
    $petaItemPic = $pip->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    if ($petaItemPic) {
        foreach ($bundleRows as &$_br) {
            $_br['pic_name'] = $petaItemPic[(int) $_br['id']] ?? null;
        }
        unset($_br);
    }
    // Dua patokan yang SENGAJA dipisah:
    //  • tampilan  → ada tidaknya komponen ($bundleTampil). Penanda is_bundle
    //    bisa tidak tersimpan, dan dokumennya lalu dicetak satu lokasi padahal
    //    penawarannya empat lokasi (keluhan 019/QT-CL/.../X/2026).
    //  • transaksi → tetap is_bundle + komponen. Jangan disatukan: komponen
    //    basi dari penawaran yang dikembalikan ke satuan akan meledak jadi N
    //    transaksi, dan itu uang, bukan tampilan.
    $bundleTampil = count($bundleRows) >= 2;
    $komponenSnap = $bundleTampil
        ? _skp_komponen_paket($pdo, (int) $skp['offer_id'], $pid) : [];

    // Snapshot nilai cetak
    $days  = _skp_days($src['start_date'], $src['end_date']);
    $total = (float) ($src['final_amount'] ?: $src['total_calculated']);
    /* Dokumen PAKET dari perpanjangan rombongan: nilainya nilai SELURUH lokasi,
       sama seperti yang dilihat pemeriksa di formulir. Tanpa baris ini surat
       yang terbit menagih satu lokasi saja, sementara tabel Komponen Paket di
       atasnya menjumlahkan semuanya — dan angka itu ikut terkunci ke snapshot,
       jadi cetak ulang pun tidak membetulkannya. */
    $paketRombongan = false;
    if (empty($skp['offer_id']) && !empty($skp['transaction_id'])) {
        $jmlRombongan = _skp_nilai_rombongan($pdo, (int) $skp['transaction_id'], $pid);
        if ($jmlRombongan > 0) { $total = $jmlRombongan; $paketRombongan = true; }
    }
    // Dokumen mandiri (Form Utilities / Gudang) menyimpan nilainya SENDIRI di
    // total_amount — itulah angka yang diketik di kotak "Total Biaya Sewa" dan
    // yang dibaca penyewa di surat. Transaksi sumbernya cuma catatan income.
    // Tanpa ini, dokumen yang tertaut ke sebuah transaksi mencetak nilai
    // transaksi itu dan isian di formulirnya tidak pernah terpakai: diperbaiki
    // berapa kali pun, suratnya tetap menyebut angka yang lama.
    if (((string) ($skp['doc_type'] ?? 'skp')) !== 'skp' && (float) ($skp['total_amount'] ?? 0) > 0) {
        $total = (float) $skp['total_amount'];
    }
    // Listrik dicatat PER LOKASI; dokumen paket mengalikannya dengan jumlah
    // lokasinya — urutannya sama persis dengan formulir & pratinjau, supaya
    // surat yang terbit tidak berbeda dari contoh yang sudah diperiksa.
    $lokasiPaket = _skp_lokasi_paket($pdo, (int) ($skp['offer_id'] ?? 0),
                                     (int) ($skp['transaction_id'] ?? 0), $pid);
    $listrikKali = _skp_listrik_kali($skp, $lokasiPaket);
    $listrikSkp  = skp_listrik($skp, (string) $src['start_date'], (string) $src['end_date'], $lokasiPaket);
    $amt   = _skp_amounts($total + $listrikSkp, (float) $src['unit_rate'], (float) $skp['deposit_amount'],
        $listrikSkp, !empty($skp['deposit_paid']), !empty($skp['ppn_flag']),
        !empty($skp['sc_flag']) ? (float) $skp['sc_monthly'] : 0.0,
        _skp_bulan($src['start_date'] ?? null, $src['end_date'] ?? null),
        // Diambil dari KOLOM DOKUMEN, bukan dari penawaran: inilah angka yang
        // dibekukan ke snapshot dan jadi isi dokumen selamanya.
        !empty($skp['diskon_aktif']) ? (float) $skp['tarif_publish'] : 0.0,
        !empty($skp['diskon_aktif']),
        clara_pengali_harga($src, empty($skp['offer_id'])),
        !empty($skp['ppn_bulat_bawah']));
    // Paket: lokasi & komponen utk ditampilkan di dokumen SKP.
    $bundleLoc = $bundleTampil ? ('Paket — ' . count($bundleRows) . ' lokasi') : '';
    // Lantai & luas tiap komponen ikut dibekukan: tanpanya pemeriksa cuma
    // melihat daftar harga, padahal yang dicari lebih dulu "di mana" & "seluas apa".
    $bundleItemsSnap = array_map(fn($k) => [
        'segment' => $k['segment'], 'master_code' => $k['kode'], 'name' => $k['nama'],
        'lantai'  => $k['lantai'], 'luas' => (float) $k['luas'], 'total' => (float) $k['nilai'],
        // Catatan internal: siapa yang income-nya. TIDAK dicetak di surat yang
        // diserahkan ke client — hanya agar dokumen yang sudah terkunci tetap
        // bisa menjawab "komponen ini milik siapa" tanpa menebak dari transaksi.
        'pic'     => $petaItemPic[(int) ($k['id'] ?? 0)] ?? (($src['pic_name'] ?? '') ?: null),
    ], $komponenSnap);
    $bundleLantai = implode(', ', array_values(array_unique(array_filter(
        array_map(fn($k) => trim((string) $k['lantai']), $komponenSnap),
        fn($x) => $x !== '' && $x !== '-'))));
    $bundleLuas = array_sum(array_map(fn($k) => (float) $k['luas'], $komponenSnap));
    $snapshot = [
        'company_name' => $src['company_name'], 'npwp' => $src['npwp'], 'siup' => $src['siup'] ?? null, 'address' => $src['address'],
        'cp_name' => $skp['cp_name'] ?: $src['cp_name'], 'phone' => $skp['phone_pj'] ?: $src['cp_phone'],
        'ktp_pj' => $skp['ktp_pj'], 'business_type' => $src['business_type'],
        'produk' => $skp['produk'] ?: ($src['brand_name'] ?? null), 'brand_name' => $src['brand_name'] ?? null,
        // Paket: lokasi/lantai/luas di kepala dokumen mengikuti seluruh
        // komponennya. Sebelumnya mengambil master_code penawaran — satu kode
        // saja — sehingga paket 4 lokasi tercetak "1 lokasi, 20 m²".
        'location' => $bundleTampil ? $bundleLoc : ((($src['location_name'] ?: $src['master_code']) ?: '') ?: '-'),
        'floor' => $bundleTampil ? ($bundleLantai ?: $src['floor']) : $src['floor'],
        'is_bundle' => $bundleTampil ? 1 : 0, 'bundle_items' => $bundleItemsSnap,
        'area' => $bundleTampil && $bundleLuas > 0 ? $bundleLuas : (float) ($src['area_sqm'] ?: $src['unit_area']),
        'seating_area' => $skp['seating_area'],
        'start_date' => $src['start_date'], 'end_date' => $src['end_date'], 'days' => $days,
        'status_sewa' => $skp['status_sewa'],
        'admin_siup' => (int)$skp['admin_siup'], 'admin_npwp' => (int)$skp['admin_npwp'], 'admin_ktp' => (int)$skp['admin_ktp'],
        'amounts' => $amt, 'sales' => $src['pic_name'], 'property_name' => $prop['name'] ?? '',
        // Jenis harga ikut dibekukan supaya label rincian pembayaran bisa
        // menyebut satuan yang benar ("per bulan" vs "per m² per hari").
        'pricing_type' => (string) ($src['pricing_type'] ?? ''),
        // Bentuk Rincian Pembayaran Sewa yang dipilih di formulir, berikut bahan
        // hitungnya (migrasi 114). Ikut DIBEKUKAN: surat yang sudah diserahkan
        // ke client tidak boleh berubah bentuk hanya karena pilihannya diubah
        // belakangan. Dokumen lama tidak punya kunci ini → tetap bentuk lama.
        'rincian_gaya'   => (string) ($skp['rincian_gaya'] ?? ''),
        // Rincian tiap periode dan sebutan Harga Paket. Surat yang terbit
        // sebelum aturan ini ada tidak punya kuncinya, jadi tidak berubah.
        'aturan_rincian' => 2,
        // Ikut DIBEKUKAN: surat yang sudah diserahkan ke client tidak boleh
        // berubah bentuk hanya karena centangnya diubah belakangan.
        'rincian_ringkas' => (int) ($skp['rincian_ringkas'] ?? 0),
        'sewa_bulan_sembunyi' => (int) ($skp['sewa_bulan_sembunyi'] ?? 0),
        'ppn_bulat_bawah' => (int) ($skp['ppn_bulat_bawah'] ?? 0),
        'dp_periode'     => (int) ($skp['dp_periode'] ?? 0),
        'jadwal_bayar'   => (int) ($skp['jadwal_bayar'] ?? 0),
        'deposit_note'   => (string) ($skp['deposit_note'] ?? ''),
        'bulan_sewa'     => _skp_bulan($src['start_date'] ?? null, $src['end_date'] ?? null),
        'listrik_satuan' => skp_listrik_satuan($skp, (string) ($src['start_date'] ?? ''), (string) ($src['end_date'] ?? '')),
        'listrik_lokasi' => $listrikKali,
        // Biaya sewa per BULAN, dibekukan sebagai kunci tersendiri.
        //
        // Kuncinya baru: dokumen yang sudah terbit sebelum ini tidak memilikinya,
        // dan cetakan ulangnya memang tidak boleh berubah — surat yang sudah
        // diserahkan ke client harus tetap sama persis. Baris barunya hanya
        // muncul pada dokumen yang diterbitkan sejak sekarang.
        /* Pada dokumen paket dari rombongan, tarif tersimpan adalah tarif SATU
           lokasi — memakainya membuat "Biaya Sewa / Bulan" menyebut seperempat
           dari yang ditagih. Tarifnya dinolkan supaya angka sebulan diturunkan
           dari nilai paketnya sendiri; jenis harganya tetap dikirim agar sewa
           pendek tetap tidak mengarang harga bulanan. */
        'sewa_per_bulan' => clara_sewa_sebulan(
            (string) ($src['pricing_type'] ?? ''),
            (float) ($paketRombongan ? 0.0 : ($amt['rate_m_day'] ?? 0)),
            (float) ($src['area_sqm'] ?: $src['unit_area']),
            (float) ($amt['sewa'] ?? 0),
            (string) ($src['start_date'] ?? ''),
            (string) ($src['end_date'] ?? '')
        ),
        /* Dasar prorata ikut dibekukan: surat menyebut "prorate 28 hari" di
           sebelah nilai sewanya, dan angka itu tidak boleh berubah saat dicetak
           ulang. Dokumen yang terbit sebelum kunci ini ada tidak memilikinya,
           jadi cetakannya tetap seperti semula. */
        'prorata_hari' => clara_prorata_hari(
            (string) ($src['pricing_type'] ?? ''),
            (string) ($src['start_date'] ?? ''),
            (string) ($src['end_date'] ?? '')
        ),
        // Jadwal harga bertahap ikut dibekukan supaya cetakan ulang tidak berubah.
        'tahap_harga' => $src['catat']['steps'] ?? AllocationService::priceSteps($pdo, (int) ($skp['transaction_id'] ?? 0), (int) ($skp['offer_id'] ?? 0)),
        // Paraf tahap-tahap sebelum persetujuan akhir ikut dibekukan, supaya
        // dokumen yang diserahkan ke client menyebut siapa yang memeriksanya —
        // dan tetap menyebut nama yang sama walau alurnya nanti diubah.
        // Dokumen lama tidak punya kunci ini, jadi cetakannya tidak berubah.
        'paraf' => ApprovalLine::jejakBeku($pdo, $id, (string) ($skp['doc_type'] ?? 'skp')),
        // Tarif bertingkat per m² (paket) ikut dibekukan supaya cetakan ulang
        // tetap memperlihatkan asal angkanya walau penawarannya diubah.
        'tier_harga' => (!empty($skp['offer_id']) && function_exists('offer_area_tiers'))
            ? offer_area_tiers($pdo, (int) $skp['offer_id']) : [],
        // Referensi penawaran (offer-based) + daftar lampiran terunggah → tampil di PDF & TTD.
        'offer_no' => $src['offer_no'] ?? null,
        'attachments' => _skp_attachment_list($pdo, $id),
        // Dokumen Gudang/Media: isi formulir + teks template ikut dikunci di sini
        // supaya cetakannya tidak berubah walau template diedit setelahnya.
        'doc_type' => (string) ($skp['doc_type'] ?? 'skp'),
        'detail'   => json_decode((string) ($skp['detail_json'] ?? ''), true) ?: [],
        'tpl'      => skp_template($pdo, $pid, skp_doc_module((string) ($skp['doc_type'] ?? 'skp')), !empty($src['tahap']) ? 'bertahap' : ''),
        'npwp_no'  => $src['npwp'] ?? null,
        'doc_date' => date('Y-m-d'),
    ];
    if (!empty($src['tahap'])) $snapshot['tahap'] = array_diff_key($src['tahap'], ['siklus' => 1, 'galat' => 1]);

    // Persetujuan inilah yang melahirkan transaksi — dan karenanya income. Bila
    // kesepakatan yang sama sudah punya transaksi (mis. sudah diinput manual
    // lebih dulu, atau ada penawaran kedua untuk deal yang sama), menyetujui
    // dokumen ini akan menghitungnya dua kali. Dihentikan SEBELUM beginTransaction
    // supaya bisa berhenti dengan penjelasan, bukan dengan error 500.
    //
    // Yang diperiksa persis sama dengan yang akan dibuat _skp_create_transaction
    // di bawah: dokumen mandiri → satu baris; paket → satu baris per komponen.
    // Dokumen yang transaksinya SUDAH tertaut tidak membuat baris baru sama
    // sekali (revisi, perpanjangan), jadi tidak ikut diperiksa.
    $akanDibuat = [];
    if ($standalone) {
        $akanDibuat[] = [(string) $src['module'], (string) $src['master_code']];
    } elseif (empty($skp['transaction_id']) && !empty($skp['offer_id'])) {
        if ($isBundleSrc && $bundleRows) {
            foreach ($bundleRows as $it) {
                $akanDibuat[] = [(string) $it['segment'], (string) $it['master_code']];
            }
        } else {
            $akanDibuat[] = [(string) $src['module'], (string) $src['master_code']];
        }
    }
    foreach ($akanDibuat as [$modDibuat, $kodeDibuat]) {
        $kembar = transaksi_kembar(
            $pdo, $pid, $modDibuat, $kodeDibuat, ((int) $src['client_id']) ?: null,
            (string) ($src['catat']['mulai'] ?? $src['start_date']), (string) $src['end_date']
        );
        if (!$kembar) continue;
        flash('Dokumen TIDAK disetujui — kesepakatan ini sudah punya transaksi. '
            . 'Unit ' . $kodeDibuat . ' untuk client yang sama, periode '
            . date('d/m/Y', strtotime((string) $src['start_date'])) . ' s/d '
            . date('d/m/Y', strtotime((string) $src['end_date'])) . ', sudah tercatat sebagai '
            . 'transaksi #' . (int) $kembar['id'] . ' atas nama '
            . (trim((string) ($kembar['pic_name'] ?? '')) ?: 'PIC lain') . ' senilai '
            . money((float) $kembar['nilai']) . '. Menyetujui dokumen ini akan membuat '
            . 'baris kedua dan menghitung income dua kali. Pilih salah satu dulu: '
            . 'ajukan hapus transaksi #' . (int) $kembar['id'] . ' bila baris itu yang keliru, '
            . 'atau tolak dokumen ini bila transaksinya yang benar.');
        redirect_to('skp_form', ['id' => $id]);
    }

    $signToken = bin2hex(random_bytes(20));

    // ATOMIK: nomor SKP + status approved + transaksi/alokasi harus terbit
    // bersama. Bila pembuatan transaksi gagal, SEMUA di-rollback (termasuk
    // increment counter) sehingga tidak ada nomor "terbakar" dan SKP tetap
    // 'submitted' agar bisa di-approve ulang. next_seq_no dipanggil DI DALAM
    // transaksi agar rollback juga mengembalikan counter.
    $trxMsg = '';
    try {
        $pdo->beginTransaction();

        // Dokumen hasil REVISI memakai nomor yang SAMA — ini dokumen yang sama,
        // versi berikutnya. Menerbitkan nomor baru akan membakar urutan counter
        // dan membuat client memegang dua nomor untuk satu kesepakatan.
        if (!empty($skp['skp_no'])) {
            $skpNo = (string) $skp['skp_no'];
        } else {
            $seq   = next_seq_no($pdo, 'skp_counters', $pid, $year);
            $skpNo = sprintf('%s/%s/%d/%03d', $prefix, $code, $year, $seq);
        }

        // Syarat status masih 'submitted': dua orang yang menekan Setujui
        // bersamaan tidak boleh sama-sama menerbitkan nomor. Yang kalah
        // membatalkan seluruh transaksi DB-nya, termasuk counter nomor.
        $updApp = $pdo->prepare(
            'UPDATE skp_documents SET status=\'approved\', skp_no=?, approved_by=?, approved_at=CURRENT_TIMESTAMP,
             snapshot_json=?, sign_token=?, sign_token_expires_at=' . sign_token_expiry_sql() . '
             WHERE id=? AND property_id=? AND status=\'submitted\''
        );
        // "Disetujui oleh" tercetak di surat: yang disebut adalah pemegang
        // jabatan penyetuju akhir, bukan operator yang menjalankan atas namanya.
        $namaSetuju = clara_pelaku('manager', (string) ($tahapAkhir['role_name'] ?? 'Manager'), null, (string) ($skp['doc_type'] ?? 'skp'));
        $updApp->execute([$skpNo, $namaSetuju, json_encode($snapshot, JSON_UNESCAPED_UNICODE), $signToken, $id, $pid]);
        if ($updApp->rowCount() === 0) {
            $pdo->rollBack();
            flash('Dokumen ini baru saja disetujui orang lain — silakan muat ulang halamannya.');
            redirect_to('skp_form', ['id' => $id]);
        }

        // Transaksi + alokasi terbit saat approve (offer-based, bila belum ada).
        // Inilah titik deal masuk ke Dashboard/Achievement/Recurring.
        if ($standalone) {
            // Gudang/Media: transaksi + alokasi terbit dari data dokumen ini.
            $tid = _skp_create_transaction($pdo, array_merge($skp, ['skp_no' => $skpNo]), $src, $pid);
            $pdo->prepare('UPDATE skp_documents SET transaction_id=? WHERE id=? AND property_id=?')->execute([$tid, $id, $pid]);
            _skp_tautkan_bagi($pdo, $id, $tid);
            $trxMsg = ' Transaksi #' . $tid . ' terbit otomatis.';
        } elseif (empty($skp['transaction_id']) && !empty($skp['offer_id'])) {
            $offerId = (int) $skp['offer_id'];
            // PAKET: hanya bila offer memang is_bundle DAN punya komponen. Gating
            // ganda (is_bundle + $bundleRows) mencegah offer yg dikembalikan ke
            // single tapi masih punya offer_items basi ikut meledak jadi N transaksi.
            // 1 transaksi per komponen, diikat bundle_id = offer.id (dedupe COUNT).
            $rows = $isBundleSrc ? $bundleRows : [];
            $skpArg = array_merge($skp, ['skp_no' => $skpNo]);
            if ($rows) {
                $repId = 0; $ids = [];
                foreach ($rows as $it) {
                    $tid = _skp_create_transaction($pdo, $skpArg, $src, $pid, $it);
                    $pdo->prepare('UPDATE transactions SET bundle_id=?, skp_id=?, offer_item_id=? WHERE id=?')
                        ->execute([$offerId, $id, (int) $it['id'], $tid]);
                    if (!$repId) $repId = $tid;
                    $ids[] = '#' . $tid;
                }
                // transaction_id SKP = transaksi perwakilan (komponen pertama);
                // tautan lengkap via transactions.skp_id.
                $pdo->prepare('UPDATE skp_documents SET transaction_id=? WHERE id=? AND property_id=?')->execute([$repId, $id, $pid]);
                audit($pdo, 'create', 'transactions', (string) $repId, ['from_skp' => $id, 'skp_no' => $skpNo, 'bundle' => $offerId, 'count' => count($rows)]);
                $trxMsg = ' ' . count($rows) . ' transaksi paket terbit (' . implode(', ', $ids) . ') & masuk laporan.';
            } else {
                $newTrxId = _skp_create_transaction($pdo, $skpArg, $src, $pid);
                $pdo->prepare('UPDATE transactions SET skp_id=? WHERE id=?')->execute([$id, $newTrxId]);
                // Jadwal harga penawaran ikut turun; alokasi dihitung ulang
                // supaya tiap bulan memakai nominal tahapnya.
                if (_skp_salin_tahap($pdo, $pid, (int) $skp['offer_id'], $newTrxId)) {
                    $tq = $pdo->prepare('SELECT * FROM transactions WHERE id = ?');
                    $tq->execute([$newTrxId]);
                    $trxBaru = $tq->fetch();
                    $totalTahap = AllocationService::totalDariTahap($trxBaru, AllocationService::priceSteps($pdo, $newTrxId));
                    if ($totalTahap > 0) {
                        // Jadwal harga mengatur SEWA saja. Biaya listrik dari
                        // penawaran tetap bagian nilai kontrak, jadi ikut
                        // ditambahkan — kalau tidak, nilainya hilang dari income.
                        $totalTahap += (float) ($src['electricity'] ?? 0);
                        $pdo->prepare('UPDATE transactions SET final_amount = ?, override_amount = ? WHERE id = ?')
                            ->execute([$totalTahap, $totalTahap, $newTrxId]);
                        $trxBaru['final_amount'] = $totalTahap;
                    }
                    // Alokasinya menyusul saat client menandatangani.
                }
                $pdo->prepare('UPDATE skp_documents SET transaction_id=? WHERE id=? AND property_id=?')->execute([$newTrxId, $id, $pid]);
                _skp_tautkan_bagi($pdo, $id, $newTrxId);
                audit($pdo, 'create', 'transactions', (string) $newTrxId, ['from_skp' => $id, 'skp_no' => $skpNo]);
                $trxMsg = ' Transaksi #' . $newTrxId . ' terbit & masuk laporan.';
            }
        } elseif (!empty($skp['transaction_id'])) {
            // Transaksinya sudah ada sebelum dokumen ini disetujui (perpanjangan,
            // atau dokumen Gudang/Media yang dibuat dari transaksi yang sudah
            // diinput).
            //
            // Kesepakatan LAMA — dibuat sebelum aturan tanda tangan berlaku —
            // tetap berperilaku seperti dulu: alokasinya dibangun begitu Manager
            // menyetujui. Kalau tidak, kontrak yang sudah berjalan mendadak
            // kehilangan angkanya hanya karena dokumennya kebetulan diproses
            // setelah pembaruan dipasang.
            //
            // Yang BARU menunggu tanda tangan client, dan alokasinya tidak
            // dibangun di sini. Yang sudah ada pun tidak dihapus — melepas angka
            // kontrak berjalan bukan urusan jalur ini.
            $tid = (int) $skp['transaction_id'];
            $tq = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
            $tq->execute([$tid, $pid]);
            $trxLama = $tq->fetch(PDO::FETCH_ASSOC);

            // Dokumen Gudang/Media yang DIREVISI: pengaturan pengakuannya bisa
            // saja baru diubah, sementara transaksinya sudah ada sejak
            // persetujuan pertama. Cabang ini dulu hanya menghitung ulang
            // alokasi dari pengaturan TRANSAKSI, jadi perubahan di dokumen
            // tersimpan rapi tetapi tidak berpengaruh apa pun — tanpa satu pun
            // pesan. Di sini pengaturannya disalin turun lebih dulu.
            //
            // Penjaganya: hanya dokumen yang memang menentukan pengakuannya
            // sendiri (billing_method terisi). Dokumen dari transaksi yang sudah
            // ada, termasuk perpanjangan, mengosongkannya. Kolom module tidak
            // bisa jadi penanda: perpanjangan juga mengisinya, sehingga pilihan
            // "dibagi rata" dan tanda Recurring di transaksinya dulu terhapus
            // begitu SKP-nya disetujui.
            $bmDok = (string) ($skp['billing_method'] ?? '');
            if ($trxLama && in_array($bmDok, ['spread', 'anchor_cycle'], true) && empty($skp['offer_id'])) {
                $sebar  = $bmDok === 'spread';
                $crDok  = ($skp['cycle_recognition'] ?? '') === 'cycle_end' ? 'cycle_end' : 'cycle_start';
                $pdo->prepare('UPDATE transactions
                                  SET billing_method = ?, cycle_recognition = ?, recurring_flag = ?,
                                      prorata_kalender = ?, updated_by = ?, updated_at = NOW()
                                WHERE id = ? AND property_id = ?')
                    ->execute([$sebar ? 'spread' : 'anchor_cycle', $crDok,
                               $sebar ? 1 : (int) ($skp['recurring_flag'] ?? 0), (int) ($skp['prorata_kalender'] ?? 0),
                               clara_pelaku(), $tid, $pid]);
                // Nominal per bulan ikut diganti seluruhnya: isian dokumen
                // adalah satu-satunya kebenaran, jadi bulan yang tidak lagi
                // disebut harus ikut terlepas — bukan tertinggal sebagai paku.
                $akuiRev = json_decode((string) ($skp['recognition_json'] ?? ''), true);
                AllocationService::simpanMonthOverrides($pdo, $pid, $tid,
                    is_array($akuiRev) ? $akuiRev : [], clara_pelaku(), true);
                $tq->execute([$tid, $pid]);
                $trxLama = $tq->fetch(PDO::FETCH_ASSOC) ?: $trxLama;
            }

            if ($trxLama && !ttd_wajib_untuk($pdo, (string) ($trxLama['created_at'] ?? ''))) {
                $cekAlok = $pdo->prepare('SELECT COUNT(*) FROM transaction_allocations WHERE transaction_id = ?');
                $cekAlok->execute([$tid]);
                if ((int) $cekAlok->fetchColumn() === 0 || (int) ($skp['revisi_ke'] ?? 0) > 0) {
                    // recognition_period tidak disimpan sebagai kolom, jadi baris
                    // yang dibaca ulang dari DB kehilangan aturannya. Tanpa baris
                    // ini alokasi jatuh ke pembagian per hari kalender dan nilai
                    // bulan berjalan menyusut — Gudang Sour Sally Okt 2026 tinggal
                    // Rp 696.774 dari Rp 1.200.000 setelah SKP-nya direvisi.
                    if (($trxLama['billing_method'] ?? '') !== 'spread') {
                        $trxLama['recognition_period'] = $trxLama['period_key'];
                    }
                    AllocationService::saveAllocations($pdo, $tid, $trxLama);
                    $trxMsg = ' Alokasi bulanan transaksi #' . $tid . ' dihitung ulang.';
                }
            } else {
                $trxMsg = ' Menunggu tanda tangan client sebelum masuk laporan.';
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('skp_approve gagal (id=' . $id . '): ' . $e->getMessage());
        // Tidak ada nomor terbakar — SKP tetap menunggu approval, bisa diulang.
        flash('Gagal menyetujui SKP — transaksi tidak dapat dibuat: ' . $e->getMessage() . '. Tidak ada perubahan disimpan, silakan coba lagi.');
        redirect_to('skp_form', ['id' => $id]);
    }

    if (!empty($tahapAkhir)) {
        ApprovalLine::record($pdo, $pid, $id, (int) $tahapAkhir['step_no'], (string) $tahapAkhir['role_name'],
            'approve', trim((string) post('approval_note')) . ($wakilAkhir ?? ''));
        $pdo->prepare('UPDATE skp_documents SET approval_level = ? WHERE id = ? AND property_id = ?')
            ->execute([count($alur), $id, $pid]);

        // Jejak tahap TERAKHIR baru ditulis sesudah dokumennya disetujui, jadi
        // ia belum ikut terbawa saat snapshot di atas dibuat. Bagian jejaknya
        // disegarkan sekali di sini — kalau tidak, paraf yang sudah disiapkan
        // penyetuju akhir tidak pernah tercetak, padahal halaman "Paraf Saya"
        // menjanjikan sebaliknya. Hanya kunci 'paraf' yang berubah; angka-angka
        // dokumen tetap seperti saat disetujui.
        $snapshot['paraf'] = ApprovalLine::jejakBeku($pdo, $id, (string) ($skp['doc_type'] ?? 'skp'));
        $pdo->prepare('UPDATE skp_documents SET snapshot_json = ? WHERE id = ? AND property_id = ?')
            ->execute([json_encode($snapshot, JSON_UNESCAPED_UNICODE), $id, $pid]);
    }
    audit($pdo, 'approve', 'skp_documents', (string) $id, ['skp_no' => $skpNo]);
    $revKe = (int) ($skp['revisi_ke'] ?? 0);
    flash($revKe > 0
        ? "Revisi ke-$revKe disetujui. Nomor dokumen tetap: $skpNo." . $trxMsg . ' Tautan tanda tangan baru sudah terbit — kirim ulang ke client.'
        : "Disetujui. Nomor terbit: $skpNo." . $trxMsg);
    redirect_to('skp_form', ['id' => $id]);
}

// ─── Reject (manager) ────────────────────────────────────────────────────────
function skp_reject(PDO $pdo): void
{
    require_permission('approve_skp');
    verify_csrf();
    $pid = current_property_id();
    $id  = (int) post('id');
    $note = trim((string) post('reject_note')) ?: 'Tidak ada catatan.';
    $st = $pdo->prepare('SELECT status, transaction_id, approval_level, doc_type, pic_name, created_by, deleted_at, deleted_by FROM skp_documents WHERE id = ? AND property_id = ?');
    $st->execute([$id, $pid]);
    $cur = $st->fetch();
    _skp_tolak_terhapus($cur, $id);
    if (!$cur || $cur['status'] !== 'submitted') { flash('SKP tidak dalam status menunggu approval.'); redirect_to('skp_form', ['id' => $id]); }

    // Penolakan boleh dilakukan di tahap mana pun oleh orang yang sedang
    // mendapat giliran — justru itu guna tahap paraf: menyaring sebelum naik.
    require_once dirname(__DIR__) . '/ApprovalLine.php';
    $alurTolak = ApprovalLine::steps($pdo, $pid, (string) ($cur['doc_type'] ?? 'skp'));
    $tahapTolak = $alurTolak ? ApprovalLine::currentStep($cur, $alurTolak) : null;
    if ($alurTolak && !ApprovalLine::canAct($pdo, $pid, $cur, $alurTolak)) {
        flash('Dokumen ini sedang menunggu ' . ($tahapTolak['label'] ?? 'tahap lain') . ' — belum giliran Anda.');
        redirect_to('skp_form', ['id' => $id]);
    }

    // ── Dua cara menolak ───────────────────────────────────────────────────
    // 1. KEMBALIKAN SATU TAHAP — dokumennya turun ke pemeriksa sebelumnya untuk
    //    diperiksa ulang. Isinya tidak perlu diapa-apakan; yang kurang cuma
    //    ketelitian tahap di bawahnya.
    // 2. TOLAK KE PIC — isinya memang salah dan harus diperbaiki pembuatnya.
    //    Dokumen jatuh ke status 'rejected' berapa pun tahapnya sekarang, dan
    //    hanya PIC yang bisa memperbaiki lalu mengajukannya lagi dari awal.
    //
    // Manager perlu keduanya: tidak semua kekeliruan cukup diselesaikan dengan
    // melempar balik ke Asst. Manager. Tanpa pilihan kedua, dokumen yang jelas
    // salah isi harus turun selangkah demi selangkah.
    //
    // Membatalkan kesepakatan tetap tindakan TERSENDIRI (skp_cancel_deal),
    // supaya "tolak karena perlu revisi" tidak mematikan transaksi yang
    // sebenarnya masih berjalan.
    $level = (int) ($cur['approval_level'] ?? 0);
    $trxId = (int) ($cur['transaction_id'] ?? 0);
    $kePic = post('ke_pic') === '1';

    if ($level > 0 && !$kePic) {
        $turun = $level - 1;
        $tujuan = $alurTolak[$turun] ?? null;
        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare('UPDATE skp_documents SET approval_level = ?, reject_note = ?
                                   WHERE id = ? AND property_id = ? AND status = \'submitted\' AND approval_level = ?');
            $upd->execute([$turun, $note, $id, $pid, $level]);
            if ($upd->rowCount() === 0) {
                $pdo->rollBack();
                flash('Dokumen ini baru saja ditangani orang lain — silakan muat ulang halamannya.');
                redirect_to('skp_form', ['id' => $id]);
            }
            ApprovalLine::record($pdo, $pid, $id, (int) ($tahapTolak['step_no'] ?? $level + 1),
                (string) ($tahapTolak['role_name'] ?? ''), 'kembali', $note, true);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        audit($pdo, 'skp_kembali', 'skp_documents', (string) $id,
            ['dari_tahap' => $level + 1, 'ke_tahap' => $turun + 1, 'catatan' => $note]);
        flash('Dikembalikan ke ' . ($tujuan['label'] ?? 'tahap sebelumnya') . ' untuk diperiksa ulang. '
            . 'Nilai & transaksinya tidak diubah.');
        redirect_to('skp_form', ['id' => $id]);
    }

    // Tahap pertama ditolak → dokumen kembali ke PIC untuk diperbaiki.
    // Transaksinya TIDAK dihapus — alokasinya saja yang dilepas supaya berhenti
    // dihitung di laporan selama dokumen diperbaiki. Kalau transaksinya ikut
    // di-soft-delete, _skp_source tidak bisa menemukannya lagi dan dokumennya
    // justru tidak bisa diperbaiki maupun disetujui ulang.
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE skp_documents SET status=\'rejected\', approval_level=0, reject_note=? WHERE id=? AND property_id=?')
            ->execute([$note, $id, $pid]);
        if ($trxId) {
            $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?')
                ->execute([$trxId, $pid]);
        }
        ApprovalLine::record($pdo, $pid, $id, (int) ($tahapTolak['step_no'] ?? 1),
            (string) ($tahapTolak['role_name'] ?? ''), 'tolak', $note, false);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit($pdo, 'reject', 'skp_documents', (string) $id,
        ['note' => $note, 'tahap' => $tahapTolak['step_no'] ?? null, 'alokasi_dilepas' => $trxId ?: null]);
    // Nama PIC diambil dari transaksinya bila dokumen tidak menyimpannya sendiri
    // (dokumen perpanjangan memang mewarisi PIC dari transaksi).
    $picDok = trim((string) ($cur['pic_name'] ?? ''));
    if ($picDok === '' && $trxId) {
        $pq = $pdo->prepare('SELECT pic_name FROM transactions WHERE id = ?');
        $pq->execute([$trxId]);
        $picDok = trim((string) ($pq->fetchColumn() ?: ''));
    }
    if ($picDok === '') $picDok = trim((string) ($cur['created_by'] ?? '')) ?: 'sales';
    flash('Dokumen dikembalikan ke PIC (' . h($picDok) . ') untuk diperbaiki.'
        . ($trxId ? ' Alokasi bulanannya dilepas dulu dari laporan sampai disetujui kembali.' : ''));
    redirect_to('skp_form', ['id' => $id]);
}

/**
 * PIC mengajukan revisi atas dokumen yang SUDAH disetujui tetapi BELUM
 * ditandatangani client.
 *
 * Dokumen yang sudah ditandatangani tidak bisa direvisi — yang dipegang client
 * sudah mengikat, jadi perubahannya harus lewat dokumen baru.
 */
/**
 * Buang draft yang belum jadi apa-apa — termasuk transaksinya.
 *
 * Menekan "Perpanjang" langsung melahirkan transaksi + dokumen draft, supaya
 * perpanjangan yang ditinggal di tengah jalan tidak hilang jejak. Tetapi kalau
 * orangnya memang membatalkan, keduanya hanya menumpuk: draft tanpa isi di
 * daftar dokumen, dan transaksi tanpa nilai yang tidak tampil di mana-mana.
 *
 * Syaratnya ketat, supaya dokumen yang sudah berjalan tidak ikut terbuang:
 * lihat draft_tertahan() dan draft_hapus(). Yang membuang harus PIC atau
 * pembuatnya sendiri. Dipanggil dari formulirnya maupun langsung dari tabel.
 */
function skp_discard(PDO $pdo): void
{
    require_permission('manage_skp');
    verify_csrf();
    $pid = current_property_id();
    $id  = (int) post('id');

    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    if (!$skp) { flash('Dokumen tidak ditemukan.'); redirect_to('skp'); }

    $trxId  = (int) ($skp['transaction_id'] ?? 0);
    $daftar = (string) post('kembali');       // terisi bila ditekan dari tabel
    if (!_skp_pemilik($pdo, $pid, $skp, ($trxId ? _skp_source($pdo, $trxId, $pid) : null) ?: [])) {
        $alasan = 'hanya PIC dokumen ini yang bisa menghapusnya';
    } else {
        require_once __DIR__ . '/deletion_request.php';
        $alasan = draft_hapus($pdo, $pid, 'skp', $id);
    }
    if ($alasan !== null) {
        flash('Draft tidak dihapus: ' . $alasan . '.');
        if ($daftar === '') redirect_to('skp_form', ['id' => $id]);
    } else {
        flash('Draft dihapus' . ($trxId ? ' beserta transaksinya' : '') . '. Tidak ada nilai yang terhitung dari dokumen ini.'
            . (!empty($skp['offer_id']) ? ' Penawarannya tetap ada, jadi SKP-nya bisa dibuat lagi dari sana.' : ''));
    }
    daftar_kembali($daftar, 'skp', ['module' => skp_doc_module((string) ($skp['doc_type'] ?? 'skp'))]);
}

function skp_revision_request(PDO $pdo): void
{
    require_permission('manage_skp');
    verify_csrf();
    $pid    = current_property_id();
    $id     = (int) post('id');
    $alasan = trim((string) post('alasan'));
    if ($alasan === '') { flash('Alasan revisi wajib diisi.'); redirect_to('skp_form', ['id' => $id]); }

    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ?');
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    if (!$skp) { flash('Dokumen tidak ditemukan.'); redirect_to('skp'); }
    _skp_tolak_terhapus($skp, $id);

    if (($skp['status'] ?? '') === 'signed') {
        flash('Dokumen sudah ditandatangani client — tidak bisa direvisi lagi. Terbitkan dokumen baru bila memang ada perubahan.');
        redirect_to('skp_form', ['id' => $id]);
    }
    if (($skp['status'] ?? '') !== 'approved') {
        flash('Pengajuan revisi hanya untuk dokumen yang sudah disetujui dan belum ditandatangani client.');
        redirect_to('skp_form', ['id' => $id]);
    }

    require_once dirname(__DIR__) . '/ApprovalLine.php';
    if (ApprovalLine::revisiPending($pdo, $id)) {
        flash('Sudah ada permintaan revisi yang menunggu keputusan untuk dokumen ini.');
        redirect_to('skp_form', ['id' => $id]);
    }

    // Hanya PIC dokumen ini (atau admin) yang boleh mengajukan.
    $src = !empty($skp['offer_id'])
        ? _skp_source_from_offer($pdo, (int) $skp['offer_id'], $pid)
        : (!empty($skp['transaction_id'])
            ? _skp_source($pdo, (int) $skp['transaction_id'], $pid)
            : skp_standalone_src($pdo, $pid, skp_doc_module((string) $skp['doc_type']), $skp));
    if (!_skp_pemilik($pdo, $pid, $skp, (array) ($src ?: []))) {
        flash('Hanya PIC dokumen ini yang bisa mengajukan revisi.');
        redirect_to('skp_form', ['id' => $id]);
    }

    $tahap = ApprovalLine::revisiTahap($pdo, $pid, (string) ($skp['doc_type'] ?? 'skp'));
    $pdo->prepare('INSERT INTO skp_revision_requests
                   (property_id, skp_id, alasan, status, requested_by, requested_user_id)
                   VALUES (?,?,?,\'pending\',?,?)')
        ->execute([$pid, $id, mb_substr($alasan, 0, 500),
                   clara_pelaku('system', null, (string) ($src['pic_name'] ?? '')),
                   (int) ($_SESSION['user']['id'] ?? 0) ?: null]);

    audit($pdo, 'skp_revisi_ajukan', 'skp_documents', (string) $id, ['alasan' => $alasan]);
    flash('Permintaan revisi dikirim' . ($tahap ? ' ke ' . $tahap['label'] : '')
        . '. Dokumen belum berubah sampai permintaannya disetujui.');
    redirect_to('skp_form', ['id' => $id]);
}

/**
 * Penanggung jawab revisi memutuskan: disetujui atau ditolak.
 *
 * Bila disetujui, dokumen dibuka kembali untuk PIC (status draft) TANPA
 * mengganti nomornya — yang bertambah hanya nomor revisinya. Tautan tanda
 * tangan lama dimatikan, karena isi dokumennya akan berubah.
 */
function skp_revision_decide(PDO $pdo): void
{
    require_permission('approve_skp');
    verify_csrf();
    $pid   = current_property_id();
    $id    = (int) post('id');
    $setuju = post('keputusan') === 'setuju';
    $note  = trim((string) post('decision_note'));

    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ?');
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    if (!$skp) { flash('Dokumen tidak ditemukan.'); redirect_to('skp'); }
    _skp_tolak_terhapus($skp, $id);

    require_once dirname(__DIR__) . '/ApprovalLine.php';
    $minta = ApprovalLine::revisiPending($pdo, $id);
    if (!$minta) { flash('Tidak ada permintaan revisi yang menunggu.'); redirect_to('skp_form', ['id' => $id]); }

    $docType = (string) ($skp['doc_type'] ?? 'skp');
    if (!ApprovalLine::bolehPutusRevisi($pdo, $pid, $docType)) {
        $tahap = ApprovalLine::revisiTahap($pdo, $pid, $docType);
        flash('Permintaan revisi diputuskan oleh ' . ($tahap['label'] ?? 'penanggung jawab revisi') . '.');
        redirect_to('skp_form', ['id' => $id]);
    }
    // Keadaan bisa berubah sejak halaman dibuka (mis. client menandatangani).
    if ($setuju && ($skp['status'] ?? '') !== 'approved') {
        flash('Dokumen sudah tidak dalam keadaan bisa direvisi (status: ' . h((string) $skp['status']) . ').');
        redirect_to('skp_form', ['id' => $id]);
    }

    $tahapRev = ApprovalLine::revisiTahap($pdo, $pid, (string) ($skp['doc_type'] ?? 'skp'));
    $jab = ApprovalLine::jabatan($pdo, $pid) ?: (string) ($tahapRev['role_name'] ?? '');
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare("UPDATE skp_revision_requests
                                 SET status = ?, decided_by = ?, decided_role = ?, decided_at = NOW(), decision_note = ?
                               WHERE id = ? AND status = 'pending'");
        $upd->execute([$setuju ? 'approved' : 'rejected',
                       clara_pelaku('system', (string) ($tahapRev['role_name'] ?? ''), (string) ($tahapRev['pic_name'] ?? ''), (string) ($skp['doc_type'] ?? 'skp')),
                       $jab ?: null, $note !== '' ? mb_substr($note, 0, 500) : null, (int) $minta['id']]);
        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            flash('Permintaan ini baru saja diputuskan orang lain — silakan muat ulang halamannya.');
            redirect_to('skp_form', ['id' => $id]);
        }
        if ($setuju) {
            // Dibuka kembali untuk PIC. Nomor dokumen DIPERTAHANKAN — ini
            // dokumen yang sama, versi berikutnya. sign_token dimatikan supaya
            // tautan tanda tangan yang sudah terlanjur dikirim tidak lagi
            // menampilkan isi yang sudah berubah.
            // Nomor revisi dihitung di PHP. Memakai "revisi_ke + 1" di dalam
            // CONCAT pada UPDATE yang sama akan membaca nilai yang SUDAH
            // dinaikkan, sehingga catatannya meleset satu angka.
            $revBaru = (int) ($skp['revisi_ke'] ?? 0) + 1;
            $pdo->prepare("UPDATE skp_documents
                              SET status = 'draft', approval_level = 0, revisi_ke = ?,
                                  sign_token = NULL, sign_token_expires_at = NULL,
                                  reject_note = ?
                            WHERE id = ? AND property_id = ?")
                ->execute([$revBaru, 'REVISI #' . $revBaru . ': ' . mb_substr((string) $minta['alasan'], 0, 300), $id, $pid]);
            // Kesepakatannya sedang dibongkar, jadi nilainya BERHENTI dihitung
            // sampai dokumennya selesai diperbaiki dan menempuh persetujuan
            // lagi. Tanpa ini, angka yang isinya sedang dipertanyakan tetap
            // duduk di laporan — dan yang membacanya mengira itu sudah pasti.
            // Alokasinya dibangun kembali otomatis saat dokumen disetujui /
            // ditandatangani ulang, jadi tidak ada yang hilang permanen.
            // Paket: satu dokumen bisa memayungi beberapa transaksi, dan yang
            // tercatat di transaction_id hanya wakilnya. Semua komponen harus
            // ikut dilepas — kalau tidak, sebagian nilainya tetap tinggal di
            // laporan tanpa ada yang menyadarinya.
            $pdo->prepare('DELETE a FROM transaction_allocations a
                             JOIN transactions t ON t.id = a.transaction_id
                            WHERE t.property_id = ? AND (t.skp_id = ? OR t.id = ?)')
                ->execute([$pid, $id, (int) ($skp['transaction_id'] ?? 0)]);
            ApprovalLine::record($pdo, $pid, $id, 0, $jab ?: null, 'revisi',
                'Revisi disetujui: ' . $minta['alasan'] . ($note !== '' ? ' — ' . $note : ''), true);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    audit($pdo, $setuju ? 'skp_revisi_setuju' : 'skp_revisi_tolak', 'skp_documents', (string) $id,
        ['alasan' => $minta['alasan'], 'catatan' => $note]);
    flash($setuju
        ? 'Revisi disetujui. Dokumen dibuka kembali untuk PIC — nomornya tetap, dan setelah diperbaiki harus menempuh alur persetujuan dari awal lagi.'
        : 'Permintaan revisi ditolak. Dokumen tetap seperti semula.');
    redirect_to('skp_form', ['id' => $id]);
}

/**
 * Batalkan kesepakatannya — tindakan TERSENDIRI, bukan efek samping dari tolak.
 *
 * Tolak berarti "kembalikan untuk diperbaiki"; yang ini berarti kesepakatannya
 * memang tidak jadi. Transaksinya di-soft-delete berikut alokasi, pembagian
 * income, dan jadwal harganya, supaya berhenti masuk laporan selamanya.
 *
 * Hanya boleh oleh orang yang berhak di tahap TERAKHIR rantai (pada umumnya
 * Manager) — membatalkan kesepakatan bukan wewenang pemeriksa tahap antara.
 */
function skp_cancel_deal(PDO $pdo): void
{
    require_permission('approve_skp');
    verify_csrf();
    $pid  = current_property_id();
    $id   = (int) post('id');
    $note = trim((string) post('cancel_note'));
    if ($note === '') { flash('Alasan pembatalan wajib diisi.'); redirect_to('skp_form', ['id' => $id]); }

    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ?');
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    _skp_tolak_terhapus($skp, $id);
    if (!$skp || !in_array($skp['status'], ['submitted', 'rejected'], true)) {
        flash('Pembatalan hanya untuk dokumen yang belum disetujui.');
        redirect_to('skp_form', ['id' => $id]);
    }

    require_once dirname(__DIR__) . '/ApprovalLine.php';
    $alur = ApprovalLine::steps($pdo, $pid, (string) ($skp['doc_type'] ?? 'skp'));
    if ($alur) {
        // Wewenang tahap terakhir: jabatan tahap paling atas, atau superadmin/admin.
        $peran = current_role();
        $akhir = $alur[count($alur) - 1];
        $boleh = in_array($peran, ['superadmin', 'admin'], true)
            || strcasecmp(ApprovalLine::jabatan($pdo, $pid), $akhir['role_name']) === 0;
        if (!$boleh) {
            flash('Membatalkan kesepakatan adalah wewenang ' . $akhir['label'] . '. Untuk meminta perbaikan, pakai tombol Kembalikan.');
            redirect_to('skp_form', ['id' => $id]);
        }
    }

    $trxId = (int) ($skp['transaction_id'] ?? 0);
    $trx = null;
    if ($trxId) {
        $q = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND property_id = ? AND deleted_at IS NULL');
        $q->execute([$trxId, $pid]);
        $trx = $q->fetch() ?: null;
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE skp_documents SET status=\'rejected\', approval_level=0, reject_note=? WHERE id=? AND property_id=?')
            ->execute(['DIBATALKAN: ' . $note, $id, $pid]);
        if ($trx) {
            $pdo->prepare('UPDATE transactions SET deleted_at = ?, deleted_by = ?, cancel_reason = ? WHERE id = ? AND property_id = ?')
                ->execute([date('Y-m-d H:i:s'), $_SESSION['user']['email'] ?? 'system',
                           'Kesepakatan dibatalkan: ' . $note, $trxId, $pid]);
            $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ? AND property_id = ?')->execute([$trxId, $pid]);
            $pdo->prepare('DELETE FROM transaction_pic_splits WHERE transaction_id = ?')->execute([$trxId]);
            $pdo->prepare('DELETE FROM price_steps WHERE transaction_id = ?')->execute([$trxId]);
            $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ?')->execute([$trxId]);
        }
        ApprovalLine::record($pdo, $pid, $id, 0, null, 'batal', $note, false);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit($pdo, 'skp_batal', 'skp_documents', (string) $id, ['alasan' => $note, 'transaksi' => $trx ? $trxId : null], (array) ($trx ?: []));
    flash('Kesepakatan dibatalkan.' . ($trx ? ' Transaksi #' . $trxId . ' ikut dibatalkan & dihapus dari laporan.' : ''));
    redirect_to('skp_form', ['id' => $id]);
}
// ─── Opsi B: unggah dokumen ber-TTD — setara TTD online lewat tautan ─────────
function skp_sign_upload(PDO $pdo): void
{
    require_permission('manage_skp');
    verify_csrf();
    $pid = current_property_id();
    $id  = (int) post('id');
    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE id=? AND property_id=?');
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    _skp_tolak_terhapus($skp, $id);
    if (!$skp || $skp['status'] !== 'approved') { flash('SKP harus berstatus Disetujui & belum ditandatangani.'); redirect_to('skp_form', ['id' => $id]); }

    $name = trim((string) post('sign_name'));
    if ($name === '') { flash('Nama penanda tangan wajib diisi.'); redirect_to('skp_form', ['id' => $id]); }
    if (empty($_FILES['signed_doc']['tmp_name']) || !is_uploaded_file($_FILES['signed_doc']['tmp_name'])) {
        flash('Dokumen yang sudah ber-TTD wajib diunggah.'); redirect_to('skp_form', ['id' => $id]);
    }
    $f = $_FILES['signed_doc'];
    if ($f['size'] <= 0 || $f['size'] > 8 * 1024 * 1024) { flash('Ukuran file maksimal 8MB.'); redirect_to('skp_form', ['id' => $id]); }
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) { flash('Format harus jpg/png/webp/pdf.'); redirect_to('skp_form', ['id' => $id]); }
    // Isinya dibuktikan, bukan cuma namanya — lihat clara_isi_berkas_sah().
    if (!clara_isi_berkas_sah($f['tmp_name'], $ext)) { flash('Isi berkasnya bukan ' . strtoupper($ext) . ' yang sah.'); redirect_to('skp_form', ['id' => $id]); }

    $dir = dirname(__DIR__, 2) . '/public/uploads/skp';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $fname = 'skp' . $id . '_signed_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!@move_uploaded_file($f['tmp_name'], $dir . '/' . $fname)) { flash('Gagal menyimpan file.'); redirect_to('skp_form', ['id' => $id]); }
    $rel = 'uploads/skp/' . $fname;

    $tt = $pdo->prepare(
        "UPDATE skp_documents SET status='signed', sign_method='wet', sign_name=?, signed_doc_path=?, signed_at=CURRENT_TIMESTAMP
         WHERE id=? AND property_id=? AND status='approved'"
    );
    $tt->execute([$name, $rel, $id, $pid]);
    // Tanda tangan client = kesepakatan sah. Inilah titik nominalnya mulai
    // dihitung di Dashboard, Laporan, Achievement, dan komisi.
    $nAlok = $tt->rowCount() > 0 ? _skp_bangun_alokasi($pdo, $id, $pid) : 0;
    audit($pdo, 'customer_sign_wet', 'skp_documents', (string) $id, ['name' => $name, 'file' => $rel, 'alokasi' => $nAlok]);
    flash('Dokumen ditandai sudah ditandatangani sesuai berkas yang diunggah.'
        . ($nAlok ? ' Nilainya sekarang masuk laporan.' : ''));
    redirect_to('skp_form', ['id' => $id]);
}

/**
 * Terbitkan ulang tautan tanda tangan customer.
 *
 * Tautannya berlaku 30 hari. Lewat dari itu, halaman tanda tangan menolak
 * dengan 410 — dan sampai sekarang satu-satunya jalan keluarnya adalah merevisi
 * dokumen (yang menerbitkan token baru sebagai efek samping) atau meminta
 * seseorang menyentuh basis data. Dokumen yang sudah disetujui dan menunggu
 * lama justru yang paling mungkin kedaluwarsa, jadi inilah tombolnya.
 *
 * Yang berubah HANYA tokennya. Nomor dokumen, isi, nilai, dan jejak
 * persetujuannya tidak disentuh sama sekali.
 */
function skp_sign_token_baru(PDO $pdo): void
{
    require_permission('manage_skp');
    verify_csrf();
    $pid = current_property_id();
    $id  = (int) post('id');

    $st = $pdo->prepare("SELECT id, status, skp_no FROM skp_documents
                          WHERE id = ? AND property_id = ? AND deleted_at IS NULL");
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    if (!$skp || $skp['status'] !== 'approved') {
        flash('Tautan hanya bisa diterbitkan ulang untuk dokumen yang sudah disetujui dan belum ditandatangani.');
        redirect_to('skp_form', ['id' => $id]);
    }

    $token = bin2hex(random_bytes(20));
    $pdo->prepare('UPDATE skp_documents
                      SET sign_token = ?, sign_token_expires_at = ' . sign_token_expiry_sql() . ',
                          updated_by = ?, updated_at = NOW()
                    WHERE id = ? AND property_id = ?')
        ->execute([$token, clara_pelaku(), $id, $pid]);
    audit($pdo, 'sign_token_baru', 'skp_documents', (string) $id, ['skp_no' => $skp['skp_no']]);
    flash('Tautan tanda tangan baru sudah terbit dan berlaku 30 hari ke depan. Tautan lama tidak berlaku lagi — kirim yang baru ke client.');
    redirect_to('skp_form', ['id' => $id]);
}

// ─── Cetak / PDF ─────────────────────────────────────────────────────────────
/**
 * Lengkapi snapshot dokumen dengan komponen paketnya bila belum ada.
 *
 * Dokumen yang disetujui sebelum komponen ikut dibekukan punya snapshot tanpa
 * daftar lokasi, sehingga cetakannya tampil satu lokasi padahal penawarannya
 * gabungan. Rinciannya diambil langsung dari Surat Penawaran — HANYA untuk
 * ditampilkan. Seluruh angka pembayaran tetap memakai snapshot yang
 * ditandatangani, tidak ada yang dihitung ulang.
 */
/**
 * Jabatan PIC seperti tercatat di Master PIC.
 *
 * Surat dulu menulis mati "Sales Executive" untuk SIAPA PUN yang membuatnya,
 * padahal jabatannya memang berbeda-beda (Sales, Sales Senior, Asst. Manager)
 * dan sudah lama terisi di Master PIC → kolom Jabatan. Surat Penawaran sudah
 * memakai kolom itu (pic_role); SKP/SKS/Form Utilities belum.
 */
function skp_jabatan_pic(PDO $pdo, string $nama, int $pid): string
{
    static $memo = [];
    $nama = trim($nama);
    if ($nama === '') return 'Sales Executive';
    $kunci = $pid . '/' . mb_strtolower($nama);
    if (array_key_exists($kunci, $memo)) return $memo[$kunci];
    // Nama yang sama bisa punya baris non-aktif sisa lama; yang aktif menang.
    $st = $pdo->prepare("SELECT role_name FROM master_pic
                          WHERE name = ? AND property_id = ?
                       ORDER BY (status = 'active') DESC, id LIMIT 1");
    $st->execute([$nama, $pid]);
    return $memo[$kunci] = (trim((string) $st->fetchColumn()) ?: 'Sales Executive');
}

function _skp_lengkapi_komponen(PDO $pdo, array $skp, array $d, int $pid): array
{
    // Jabatan penanda tangan "Dibuat Oleh" dibaca LANGSUNG dari Master PIC,
    // bukan dari salinan beku dokumen. Dengan begitu surat lama ikut benar
    // begitu jabatannya diperbaiki di master — tanpa menerbitkan ulang satu
    // dokumen pun, dan tanpa menyentuh satu pun angka di dalam salinan beku.
    // Ditaruh sebelum semua `return` di bawah supaya tidak ada jalur yang
    // terlewat.
    $d['sales_jabatan'] = skp_jabatan_pic($pdo, (string) ($d['sales'] ?? ''), $pid);
    // Nama lengkap untuk blok tanda tangan & jejak paraf. Surat resmi menyebut
    // orang dengan nama lengkapnya; nama pendek tetap dipakai di dalam aplikasi
    // sebagai kunci data, jadi yang ditimpa hanya salinan yang dicetak.
    $d['sales_nama'] = clara_nama_lengkap($pdo, (string) ($d['sales'] ?? ''), $pid);
    foreach (($d['paraf'] ?? []) as $i => $pf) {
        $d['paraf'][$i]['nama'] = clara_nama_lengkap($pdo, (string) ($pf['nama'] ?? ''), $pid);
    }
    if (count($d['bundle_items'] ?? []) >= 2) return $d;
    // Dokumen perpanjangan TIDAK punya penawaran — lokasinya dibaca langsung
    // dari rombongan transaksinya. Tanpa ini, perpanjangan paket empat lokasi
    // hanya menampilkan satu lokasi di suratnya.
    if (empty($skp['offer_id'])) {
        $kmpTrx = _skp_komponen_dari_transaksi($pdo, (int) ($skp['transaction_id'] ?? 0), $pid);
        if (count($kmpTrx) >= 2) {
            $d['bundle_items'] = $kmpTrx;
            return $d;
        }
        return $d;
    }
    $kmp = _skp_komponen_paket($pdo, (int) $skp['offer_id'], $pid);
    if (count($kmp) < 2) return $d;
    $d['bundle_items'] = array_map(fn($k) => [
        'segment' => $k['segment'], 'master_code' => $k['kode'], 'name' => $k['nama'],
        'lantai'  => $k['lantai'], 'luas' => (float) $k['luas'], 'total' => (float) $k['nilai'],
    ], $kmp);
    $d['bundle_susulan'] = 1;
    return $d;
}

/**
 * Cetak surat SKP/Gudang/Form Utilities ke PDF dengan penyesuaian halaman
 * otomatis. Aturan penyesuaiannya sendiri ada di clara_kirim_pdf_rapi()
 * (app/pdf.php) dan dipakai bersama Surat Penawaran.
 *
 * Surat yang memuat paraf mode MANUAL tidak pernah disesuaikan: paraf itu
 * ditempel pada koordinat halaman yang dipilih pemaraf, jadi isinya tidak
 * boleh bergeser. Paraf mode otomatis ikut mengalir bersama isi, jadi aman.
 *
 * $ctx = variabel yang dibutuhkan templat cetak: skp, d, a, rp, chk, dan
 * opsional h / PRATINJAU.
 */
function _skp_kirim_pdf(array $ctx, string $docType, string $namaBerkas, string $cap = ''): void
{
    require_once dirname(__DIR__) . '/pdf.php';
    $ukuran = skp_ukuran_kertas($docType);
    $render = static function (int $rapat, int $potong) use ($ctx, $ukuran, $cap): array {
        extract($ctx, EXTR_SKIP);
        $PDF_MODE = true;
        $RAPAT  = $rapat;
        $POTONG = $potong;
        $PARAF_OVERLAY = [];
        ob_start();
        include __DIR__ . '/skp_print_body.php';
        $html = (string) ob_get_clean();
        [$pdf, $halaman, $isi] = clara_pdf_buat($html, $PARAF_OVERLAY, $cap, $ukuran);
        return [
            $pdf, $halaman, $isi,
            // Berapa batas bagian / poin yang ditawarkan templat.
            substr_count($html, ' potong-'),
            // Paraf manual mengunci isi surat pada koordinat tertentu.
            empty($PARAF_OVERLAY),
        ];
    };
    // Surat gudang bertahap menyebut harga di atas dan deposit di butir terakhir,
    // jadi diusahakan terbaca di satu halaman seperti surat kertasnya.
    $satu = $docType === 'sks' && skp_tahap_aktif($ctx['d']['detail'] ?? null);
    clara_kirim_pdf_rapi($render, $namaBerkas, $satu ? [1, 2, 3, 4] : [1, 2, 3], $satu ? 1.0 : 0.45);
}

/**
 * Contoh surat gudang di halaman Template Dokumen: teksnya dari isian template
 * yang belum disimpan, penyewa dan angkanya contoh. Tidak menyentuh basis data.
 */
function skp_contoh_gudang(int $pid, array $tplRow): void
{
    $tpl      = skp_template_isi($tplRow);
    $bertahap = ($tplRow['unit_type'] ?? '') === 'bertahap';
    $mulai    = new DateTimeImmutable('first day of next month');
    $selesai  = clara_tambah_bulan($mulai, $bertahap ? 60 : 1)->modify('-1 day');
    $src = [
        'start_date' => $mulai->format('Y-m-d'), 'end_date' => $selesai->format('Y-m-d'),
        'location_name' => 'P3 M1 No. 1', 'area_sqm' => 50, 'brand_name' => 'Contoh Toko',
        'business_type' => 'F&B', 'deposit_amount' => $bertahap ? 0 : 5000000,
    ];
    $detail = skp_detail_defaults($tpl, 'sks', $src, ['total' => 5000000]);
    $detail['lokasi_tenant'] = 'Lantai 1';
    $detail['rows'][0] = ['harga_m2' => 100000, 'harga_bulan' => 5000000] + $detail['rows'][0];
    $tahap = null;
    if ($bertahap) {
        $detail['tahap'] = ['aktif' => 1, 'deposit_persen' => 10, 'catat_mulai' => '', 'daftar' => [
            ['sampai' => 24, 'dasar' => 'diskon', 'diskon' => 20, 'm2' => 0, 'bulan' => 0],
            ['sampai' => 60, 'dasar' => 'diskon', 'diskon' => 10, 'm2' => 0, 'bulan' => 0],
        ]];
        $tahap  = skp_tahap_hitung($detail, $src['start_date'], $src['end_date']);
        $detail = skp_tahap_terapkan($detail, $tahap);
    }
    $total   = (float) ($tahap['total'] ?? 5000000);
    $deposit = $bertahap ? round($total / 10) : 5000000.0;
    $d = [
        'company_name' => 'PT. CONTOH PENYEWA', 'cp_name' => 'Nama Penanggung Jawab', 'address' => 'Balikpapan',
        'phone' => '0812 0000 0000', 'npwp' => null, 'siup' => null, 'ktp_pj' => null,
        'business_type' => $src['business_type'], 'brand_name' => $src['brand_name'], 'produk' => $src['brand_name'],
        'location' => $src['location_name'], 'floor' => null, 'area' => $src['area_sqm'],
        'is_bundle' => 0, 'bundle_items' => [], 'attachments' => [], 'paraf' => [],
        'start_date' => $src['start_date'], 'end_date' => $src['end_date'],
        'days' => _skp_days($src['start_date'], $src['end_date']),
        'amounts' => _skp_amounts($total, 0.0, $deposit), 'deposit_amount' => $deposit,
        'sales' => 'Nama Sales', 'property_name' => current_property()['name'] ?? '',
        'doc_type' => 'sks', 'detail' => $detail, 'tahap' => $tahap, 'tpl' => $tpl, 'doc_date' => date('Y-m-d'),
    ];
    $skp = [
        'id' => 0, 'skp_no' => null, 'doc_type' => 'sks', 'status' => 'draft', 'property_id' => $pid,
        'offer_id' => null, 'transaction_id' => null, 'approved_by' => null, 'sign_method' => null,
        'sign_name' => null, 'sign_token' => null, 'signature_data' => null, 'signed_at' => null,
    ];
    try {
        _skp_kirim_pdf([
            'skp' => $skp, 'd' => $d, 'a' => $d['amounts'], 'PRATINJAU' => true,
            'rp'  => fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'),
            'chk' => fn($b) => $b ? '■' : '□',
        ], 'sks', 'pratinjau-template', 'CONTOH');
    } catch (Throwable $e) {
        // Pratinjau tidak boleh menjatuhkan halaman pengaturan.
        while (ob_get_level() > 0) ob_end_clean();
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><div style="font:13px sans-serif;padding:16px;color:#b91c1c">'
           . 'Pratinjau gagal dibuat: ' . h($e->getMessage()) . '</div>';
    }
}

function skp_print(PDO $pdo): void
{
    require_permission('manage_skp');
    $pid = current_property_id();
    $id  = (int) getv('id');
    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE id = ? AND property_id = ?');
    $st->execute([$id, $pid]);
    $skp = $st->fetch();
    if (!$skp || !in_array($skp['status'], ['approved', 'signed'], true) || empty($skp['snapshot_json'])) {
        http_response_code(404); exit('SKP belum disetujui / tidak ditemukan.');
    }
    $d = _skp_lengkapi_komponen($pdo, $skp, json_decode($skp['snapshot_json'], true) ?: [], $pid);
    $a = $d['amounts'] ?? [];
    $rp = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    // ■/□ dipakai (bukan ☑/☐) karena font PDF (DejaVu) tak punya glyph ballot-box.
    $chk = fn($b) => !empty($b) ? '<span style="color:#0D9488">■</span>' : '<span style="color:#9ca3af">□</span>';
    $h  = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

    // Pratinjau HTML lama (window.print) hanya bila ?html=1; default PDF mPDF.
    if (getv('html') === '1') {
        include __DIR__ . '/skp_print_template.php';
        return;
    }
    require_once dirname(__DIR__) . '/pdf.php';
    $docTitle = skp_doc_title((string) ($skp['doc_type'] ?? 'skp'));
    _skp_kirim_pdf(
        ['skp' => $skp, 'd' => $d, 'a' => $a, 'rp' => $rp, 'chk' => $chk, 'h' => $h],
        (string) ($skp['doc_type'] ?? 'skp'),
        ($skp['skp_no'] ?: 'SKP') . ' - ' . $docTitle
    );
}

// ─── Tanda tangan customer (PUBLIK, tanpa login — akses via sign_token) ───────
/**
 * Cari SKP dari token. $untukTtd: dokumen terhapus dianggap tidak ada, supaya
 * client tidak menandatangani surat yang sudah ditarik. Halaman validasi QR
 * tetap membacanya.
 */
function _skp_by_token(PDO $pdo, string $token, bool $untukTtd = false): ?array
{
    if ($token === '' || strlen($token) > 64) return null;
    $st = $pdo->prepare('SELECT * FROM skp_documents WHERE sign_token = ?'
        . ($untukTtd ? ' AND deleted_at IS NULL' : '') . ' LIMIT 1');
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

/** Simpan tanda tangan customer (POST dari halaman publik). */
function skp_sign_save(PDO $pdo): void
{
    $token = (string) post('token', getv('token', ''));
    $skp = _skp_by_token($pdo, $token, true);
    if (!$skp || !in_array($skp['status'], ['approved'], true)) {
        http_response_code(403); exit('Tautan tidak valid atau dokumen sudah ditandatangani.');
    }
    if (sign_token_expired($skp['sign_token_expires_at'] ?? null)) {  // H3
        http_response_code(410); exit('Tautan tanda tangan sudah kedaluwarsa. Hubungi sales untuk link baru.');
    }
    $name = trim((string) post('sign_name'));
    $data = (string) post('signature');
    if ($name === '' || !preg_match('#^data:image/png;base64,#', $data)) {
        http_response_code(422); exit('Nama dan tanda tangan wajib diisi.');
    }
    $bin = base64_decode(substr($data, strlen('data:image/png;base64,')), true);
    if ($bin === false || strlen($bin) < 200 || strlen($bin) > 800000) {
        http_response_code(422); exit('Tanda tangan tidak valid.');
    }
    // Simpan sebagai data URL di DB (tanpa file) — kokoh di hosting apa pun.
    $ttd = $pdo->prepare(
        "UPDATE skp_documents SET status='signed', sign_name=?, sign_ip=?, sign_ua=?, signature_data=?, signed_at=CURRENT_TIMESTAMP
         WHERE id=? AND sign_token=? AND status='approved'"
    );
    $ttd->execute([
        $name,
        substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        $data,
        (int) $skp['id'], $token,
    ]);

    // Sama seperti tanda tangan basah: begitu client meneken, nilainya dibangun
    // jadi alokasi bulanan dan ikut terhitung di laporan.
    if ($ttd->rowCount() > 0) {
        _skp_bangun_alokasi($pdo, (int) $skp['id'], (int) $skp['property_id']);
    }

    // Client sudah menandatangani → permintaan revisi yang masih menggantung
    // tidak mungkin lagi dikabulkan (dokumen bertanda tangan tidak bisa
    // direvisi). Ditutup sekarang juga, supaya tidak mengendap selamanya di
    // antrean pemeriksa tanpa ada yang bisa memutuskannya.
    try {
        $pdo->prepare("UPDATE skp_revision_requests
                          SET status = 'rejected', decided_by = 'sistem', decided_at = NOW(),
                              decision_note = 'Ditutup otomatis: dokumen sudah ditandatangani client'
                        WHERE skp_id = ? AND status = 'pending'")->execute([(int) $skp['id']]);
    } catch (Throwable $e) {
        error_log('gagal menutup permintaan revisi (skp=' . (int) $skp['id'] . '): ' . $e->getMessage());
    }
    audit($pdo, 'customer_sign', 'skp_documents', (string) $skp['id'], ['name' => $name], [], 'skp');
    redirect_to('skp_sign', ['token' => $token, 'done' => 1]);
}

/** Halaman publik: customer review SKP + tanda tangan. */
function skp_sign_page(PDO $pdo): void
{
    $token = (string) getv('token', '');
    $skp = _skp_by_token($pdo, $token, true);
    if (!$skp || !in_array($skp['status'], ['approved', 'signed'], true) || empty($skp['snapshot_json'])) {
        http_response_code(404);
        exit('Tautan tanda tangan tidak valid atau sudah kedaluwarsa.');
    }
    // H3 — link kedaluwarsa & belum TTD: tutup paparan PII. Yang sudah TTD tetap
    // bisa dilihat lewat halaman validasi (doc_verify) sebagai bukti.
    if ($skp['status'] !== 'signed' && sign_token_expired($skp['sign_token_expires_at'] ?? null)) {
        http_response_code(410);
        exit('Tautan tanda tangan sudah kedaluwarsa. Hubungi sales untuk link baru.');
    }
    $d = _skp_lengkapi_komponen($pdo, $skp, json_decode($skp['snapshot_json'], true) ?: [],
                                (int) $skp['property_id']);
    $a = $d['amounts'] ?? [];
    $signed = $skp['status'] === 'signed';
    $rp = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    // Dipakai isi dokumen (skp_print_body) — halaman ini sekarang menampilkan
    // dokumen yang sama persis dengan PDF-nya, bukan ringkasan versinya sendiri.
    $chk = fn($b) => !empty($b) ? '<span style="color:#0D9488">■</span>' : '<span style="color:#9ca3af">□</span>';
    include __DIR__ . '/skp_sign_template.php';
}

/**
 * Halaman validasi dokumen publik (read-only) yang dibuka saat QR di-scan.
 * Ringkas: konfirmasi keaslian + siapa membuat/menyetujui + waktu (tanpa TTD).
 */
function skp_verify_page(PDO $pdo): void
{
    $token = (string) getv('token', '');
    $skp = _skp_by_token($pdo, $token);
    $valid = $skp && in_array($skp['status'], ['approved', 'signed'], true) && !empty($skp['skp_no']);
    $d = $valid ? (json_decode($skp['snapshot_json'], true) ?: []) : [];
    $a = $d['amounts'] ?? [];
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $rp = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    // "TTD terdaftar?" → sales (master_pic) & manager (users)
    $salesReg = $mgrReg = false;
    if ($valid) {
        $sp = $pdo->prepare("SELECT signature_path FROM master_pic WHERE name=? AND property_id=? LIMIT 1");
        $sp->execute([$d['sales'] ?? '', (int) $skp['property_id']]);
        $salesReg = !empty($sp->fetchColumn());
        $mp = $pdo->prepare("SELECT signature_path FROM users WHERE name=? LIMIT 1");
        $mp->execute([$skp['approved_by'] ?? '']);
        $mgrReg = !empty($mp->fetchColumn());
        // Halaman validasi ikut menyebut nama lengkap, supaya yang dibaca saat
        // QR dipindai sama persis dengan yang tercetak di suratnya.
        $d['sales'] = clara_nama_lengkap($pdo, (string) ($d['sales'] ?? ''), (int) $skp['property_id']);
        $skp['approved_by'] = clara_nama_lengkap($pdo, (string) ($skp['approved_by'] ?? ''), (int) $skp['property_id']);
    }
    include __DIR__ . '/skp_verify_template.php';
}
