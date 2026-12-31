<?php

final class AllocationService
{
    public static function preview(array $trx): array
    {
        // Penjaga lapis kedua: string kosong dibaca PHP sebagai "hari ini" dan
        // 0000-00-00 sebagai tanggal ngawur, sehingga alokasi bisa terbentuk di
        // bulan yang tidak ada hubungannya dengan kontraknya (lihat #914).
        $tglMulai   = (string) ($trx['start_date'] ?? '');
        $tglSelesai = (string) ($trx['end_date'] ?? '');
        foreach ([$tglMulai, $tglSelesai] as $t) {
            $d = DateTimeImmutable::createFromFormat('Y-m-d', $t);
            if (!($d instanceof DateTimeImmutable) || $d->format('Y-m-d') !== $t) {
                throw new InvalidArgumentException('Tanggal transaksi belum diisi dengan benar.');
            }
        }

        $start = new DateTimeImmutable($trx['start_date']);
        $end = new DateTimeImmutable($trx['end_date']);
        if ($end < $start) {
            throw new InvalidArgumentException('Tanggal selesai tidak boleh lebih kecil dari tanggal mulai.');
        }

        $pricingType = $trx['pricing_type'];
        $unitRate = (float) $trx['unit_rate'];
        $qty = max(1.0, (float) ($trx['quantity'] ?? 1));
        $slots = max(1.0, (float) ($trx['slots'] ?? 1));
        $area = max(0.0, (float) ($trx['area_sqm'] ?? 0));
        $contractMonths = (int) ($trx['contract_months'] ?? 0);

        if ($pricingType === 'monthly' || $pricingType === 'monthly_area') {
            // monthly       : tarifnya harga per bulan (datar)
            // monthly_area  : tarifnya harga per m² per bulan — dikalikan luas
            //
            // Hanya besar sewa per bulannya yang berbeda; pembagian ke bulan
            // kalender dan siklusnya sama persis, jadi keduanya lewat jalur ini.
            $perBulan = $pricingType === 'monthly_area'
                ? $unitRate * max(1.0, $area)
                : $unitRate * $qty;
            // Dua model penagihan, dipilih per kontrak:
            //   prorata_kalender = 1 → bulan kalender (ikut surat kertas)
            //   selain itu       → siklus tanggal-ke-tanggal (perilaku lama)
            if (!empty($trx['prorata_kalender'])) {
                return self::monthlyCalendarAllocations($start, $end, $perBulan, $qty, $slots, $area);
            }
            $cycles = self::monthlyCycles($start, $end, $contractMonths, $perBulan);
            return self::splitCyclesToCalendarMonths($cycles, $pricingType, $qty, $slots, $area);
        }

        if ($pricingType === 'fixed') {
            $totalDays = self::daysInclusive($start, $end);
            $allocations = [];
            foreach (self::monthSegments($start, $end) as $segment) {
                $allocations[] = [
                    'period_key' => $segment['period_key'],
                    'allocation_start' => $segment['start']->format('Y-m-d'),
                    'allocation_end' => $segment['end']->format('Y-m-d'),
                    'allocated_days' => $segment['days'],
                    'amount' => round($unitRate * ($segment['days'] / $totalDays)),
                    'capacity_days' => self::capacityDays($pricingType, $segment['days'], $qty, $slots, $area),
                ];
            }
            return self::adjustRounding($allocations, $unitRate);
        }

        $dailyMultiplier = match ($pricingType) {
            'daily_slot' => $qty * $slots,
            'daily_area' => max(1.0, $area),
            default => $qty,
        };

        $allocations = [];
        foreach (self::monthSegments($start, $end) as $segment) {
            $amount = $segment['days'] * $unitRate * $dailyMultiplier;
            $capacity = self::capacityDays($pricingType, $segment['days'], $qty, $slots, $area);
            $allocations[] = [
                'period_key' => $segment['period_key'],
                'allocation_start' => $segment['start']->format('Y-m-d'),
                'allocation_end' => $segment['end']->format('Y-m-d'),
                'allocated_days' => $segment['days'],
                'amount' => round($amount),
                'capacity_days' => $capacity,
            ];
        }

        return $allocations;
    }

    /**
     * Nominal bulanan yang ditentukan orang (Special Price), tersimpan terpisah
     * dari hasil hitungan. Dibaca ulang tiap kali alokasi dibangun, supaya
     * perhitungan ulang — sunting transaksi, approve SKP, revisi SKP — tidak
     * menghapusnya diam-diam.
     */
    public static function monthOverrides(PDO $pdo, int $transactionId): array
    {
        if ($transactionId <= 0) return [];
        try {
            $st = $pdo->prepare('SELECT period_key, amount FROM transaction_month_overrides
                                  WHERE transaction_id = ? ORDER BY period_key');
            $st->execute([$transactionId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(string) $r['period_key']] = (float) $r['amount'];
            return $out;
        } catch (Throwable $e) {
            return [];   // migrasi 091 belum jalan → perilaku lama
        }
    }

    /**
     * Tulis/ganti nominal bulanan khusus. Nilai kosong menghapus barisnya.
     *
     * $ganti = true dipakai jalur FORMULIR: isian di layar menjadi satu-satunya
     * kebenaran, jadi bulan yang tidak lagi disebut ikut dilepas. Tanpa itu,
     * mengubah pengakuan dari "dibagi rata" ke "sekaligus" meninggalkan paku
     * lama di setiap bulan — dan nilainya tetap terbagi rata seolah tidak ada
     * yang berubah. Tombol per baris di Detail Alokasi memakai $ganti = false,
     * karena ia memang hanya menyentuh satu bulan.
     */
    public static function simpanMonthOverrides(PDO $pdo, int $pid, int $transactionId, array $overrides, ?string $oleh = null, bool $ganti = false): void
    {
        if ($transactionId <= 0) return;
        try {
            if ($ganti) {
                $sisa = array_keys($overrides);
                if ($sisa) {
                    $tanda = implode(',', array_fill(0, count($sisa), '?'));
                    $pdo->prepare("DELETE FROM transaction_month_overrides
                                    WHERE transaction_id = ? AND period_key NOT IN ($tanda)")
                        ->execute(array_merge([$transactionId], $sisa));
                } else {
                    $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ?')
                        ->execute([$transactionId]);
                }
            }
            $hapus = $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ? AND period_key = ?');
            $tulis = $pdo->prepare('INSERT INTO transaction_month_overrides (property_id, transaction_id, period_key, amount, created_by)
                                    VALUES (?,?,?,?,?)
                                    ON DUPLICATE KEY UPDATE amount = VALUES(amount), created_by = VALUES(created_by)');
            foreach ($overrides as $pk => $nilai) {
                if (!preg_match('/^\d{4}-\d{2}$/', (string) $pk)) continue;
                if ($nilai === null || $nilai === '') { $hapus->execute([$transactionId, $pk]); continue; }
                $tulis->execute([$pid, $transactionId, $pk, (float) $nilai, $oleh]);
            }
        } catch (Throwable $e) {
            // tabelnya belum ada — biarkan, perilaku lama tetap jalan
        }
    }

    /**
     * Dipanggil setelah baris alokasi ditulis.
     *
     * Dua hal yang HARUS terjadi bersama bila ada nominal bulanan khusus:
     * simpanan dibersihkan dari bulan yang sudah tidak dicakup lagi, dan nilai
     * kontraknya disamakan dengan jumlah seluruh bulan. Tanpa yang kedua,
     * transaksi menyimpan satu angka sementara alokasinya menjumlahkan angka
     * lain — dan dari situlah nilai kontrak bergeser sendiri setiap kali
     * disimpan ulang.
     */
    private static function rapikanSetelahTulis(PDO $pdo, int $pid, int $transactionId, array $allocations, bool $adaOverride): void
    {
        self::bersihkanMonthOverrides($pdo, $transactionId, array_values(array_unique(array_column($allocations, 'period_key'))));
        if (!$adaOverride) return;
        try {
            $st = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM transaction_allocations
                                  WHERE transaction_id = ? AND property_id = ?');
            $st->execute([$transactionId, $pid]);
            $jumlah = (float) $st->fetchColumn();
            $pdo->prepare('UPDATE transactions SET final_amount = ?, override_amount = ? WHERE id = ?')
                ->execute([$jumlah, $jumlah, $transactionId]);
        } catch (Throwable $e) {
            // abaikan
        }
    }

    /** Buang nominal khusus untuk bulan yang tidak lagi dicakup kontraknya. */
    private static function bersihkanMonthOverrides(PDO $pdo, int $transactionId, array $periodeSah): void
    {
        if ($transactionId <= 0) return;
        try {
            if (!$periodeSah) {
                $pdo->prepare('DELETE FROM transaction_month_overrides WHERE transaction_id = ?')->execute([$transactionId]);
                return;
            }
            $tanda = implode(',', array_fill(0, count($periodeSah), '?'));
            $pdo->prepare("DELETE FROM transaction_month_overrides
                            WHERE transaction_id = ? AND period_key NOT IN ($tanda)")
                ->execute(array_merge([$transactionId], array_values($periodeSah)));
        } catch (Throwable $e) {
            // abaikan
        }
    }

    public static function saveAllocations(PDO $pdo, int $transactionId, array $trx, array $monthOverrides = []): void
    {
        $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ?')->execute([$transactionId]);
        $allocations = self::preview($trx);
        // Yang dikirim pemanggil menang atas yang tersimpan: itu niat yang baru
        // saja diketik. Sisanya diambil dari simpanan, supaya jalur yang tidak
        // lewat formulir (approve SKP, revisi SKP) tetap menghormatinya.
        $monthOverrides = $monthOverrides + self::monthOverrides($pdo, $transactionId);
        $adaOverride = (bool) $monthOverrides;
        // Pembagian income ke beberapa PIC: baris alokasi dipecah menurut porsinya
        // supaya laporan per PIC ikut benar tanpa satu query pun diubah.
        $splits = self::picSplits($pdo, $transactionId);
        $totalSplit = array_sum(array_column($splits, 'amount'));

        $finalAmount = (float) ($trx['final_amount'] ?? 0);

        if (($trx['billing_method'] ?? '') === 'spread') {
            $cycleRecognition = $trx['cycle_recognition'] ?? 'cycle_start';
            // Prorata bulan kalender tidak lewat sini: baris alokasinya sudah
            // dibentuk per bulan kalender oleh preview(), lengkap dengan
            // prorata hariannya. Kalau diteruskan ke monthlyCycleAllocations,
            // hasil itu dibuang dan diganti siklus tanggal yang dibagi rata —
            // totalnya tetap, tetapi angka tiap bulannya salah.
            if (empty($trx['prorata_kalender'])
                && in_array($trx['pricing_type'] ?? '', ['monthly', 'monthly_area'], true)
                && in_array($cycleRecognition, ['cycle_start', 'cycle_end'], true)
            ) {
                // Alokasi per siklus — tiap cycle diakui di 1 period_key tanpa dipecah
                $allocations = self::siklusSewa($trx, $finalAmount);
                // Jadwal harga bertahap menggantikan pembagian rata bila ada.
                $tahap = self::priceSteps($pdo, $transactionId);
                if ($tahap) {
                    $allocations = self::terapkanTahap($allocations, $tahap);
                    // Jadwal harga hanya mengatur SEWA per bulan. Biaya lain yang
                    // ikut masuk nilai kontrak (mis. listrik) tidak ada di jadwal,
                    // jadi selisihnya dibagi rata ke tiap bulan — kalau tidak,
                    // biaya itu hilang dari income bulanan.
                    $allocations = self::sebarSisaKontrak($allocations, $finalAmount);
                }
                if ($monthOverrides) {
                    $allocations = self::applyMonthOverrides($allocations, $monthOverrides);
                }
                $propertyId = (int)($trx['property_id'] ?? (function_exists('current_property_id') ? current_property_id() : 1));
                $stmt = $pdo->prepare(
                    'INSERT INTO transaction_allocations
                    (property_id, transaction_id, module, master_code, period_key, allocation_start, allocation_end, allocated_days, amount, capacity_days, pic_name)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?)'
                );
                foreach ($allocations as $a) {
                    foreach (self::pecahPerPic($a, $splits, $totalSplit) as $b) {
                        $stmt->execute([
                            $propertyId, $transactionId, $trx['module'], $trx['master_code'],
                            $b['period_key'], $b['allocation_start'], $b['allocation_end'],
                            $b['allocated_days'], $b['amount'], $b['capacity_days'],
                            $b['pic_name'] ?? self::picPeriode($pdo, $transactionId, (string) $b['period_key'], $trx['pic_name'] ?? null),
                        ]);
                    }
                }
                self::rapikanSetelahTulis($pdo, $propertyId, $transactionId, $allocations, $adaOverride);
                return;
            }
            // Bagi RATA untuk siklus tanggal; untuk bulan kalender dipakai
            // penyesuaian berbanding lurus supaya bulan yang hanya 20 hari tidak
            // ikut dibayar penuh.
            $allocations = empty($trx['prorata_kalender'])
                ? self::applySpreadAmount($allocations, $finalAmount)
                : ($finalAmount > 0 ? self::applyOverrideAmount($allocations, $finalAmount) : $allocations);
            if ($monthOverrides) {
                $allocations = self::applyMonthOverrides($allocations, $monthOverrides);
            }
        } else {
            if ($finalAmount > 0) {
                $allocations = self::applyOverrideAmount($allocations, $finalAmount);
            }
            $recognitionPeriod = $trx['recognition_period'] ?? null;
            if ($recognitionPeriod !== null) {
                // "Diakui sekaligus": SELURUH nilai jatuh di satu bulan. Nominal
                // per bulan tidak berlaku di sini — bulan lain memang nol, dan
                // memakunya hanya membuat pilihan pengakuan seolah tak berfungsi.
                // Niat yang tersimpan tidak dihapus: ia hidup lagi begitu
                // pengakuannya dikembalikan ke "dibagi rata".
                $totalAmount = array_sum(array_column($allocations, 'amount'));
                foreach ($allocations as &$a) {
                    $a['amount'] = $a['period_key'] === $recognitionPeriod ? $totalAmount : 0;
                }
                unset($a);
            } elseif ($monthOverrides) {
                $allocations = self::applyMonthOverrides($allocations, $monthOverrides);
            }
        }

        $propertyId = (int)($trx['property_id'] ?? (function_exists('current_property_id') ? current_property_id() : 1));
        $stmt = $pdo->prepare(
            'INSERT INTO transaction_allocations
            (property_id, transaction_id, module, master_code, period_key, allocation_start, allocation_end, allocated_days, amount, capacity_days, pic_name)
            VALUES
            (:property_id, :transaction_id, :module, :master_code, :period_key, :allocation_start, :allocation_end, :allocated_days, :amount, :capacity_days, :pic_name)'
        );

        foreach ($allocations as $allocation) {
            foreach (self::pecahPerPic($allocation, $splits, $totalSplit) as $b) {
                $stmt->execute([
                    ':property_id'    => $propertyId,
                    ':transaction_id' => $transactionId,
                    ':module'         => $trx['module'],
                    ':master_code'    => $trx['master_code'],
                    ':period_key'     => $b['period_key'],
                    ':allocation_start' => $b['allocation_start'],
                    ':allocation_end'   => $b['allocation_end'],
                    ':allocated_days'   => $b['allocated_days'],
                    ':amount'         => $b['amount'],
                    ':capacity_days'  => $b['capacity_days'],
                    ':pic_name'       => $b['pic_name'] ?? self::picPeriode($pdo, $transactionId, (string) $b['period_key'], $trx['pic_name'] ?? null),
                ]);
            }
        }
        self::rapikanSetelahTulis($pdo, $propertyId, $transactionId, $allocations, $adaOverride);
    }

    /**
     * Nama PIC yang BENAR untuk satu bulan, menghormati riwayat pengalihan.
     *
     * Transaksi yang pindah tangan tetap menyimpan income bulan-bulan lampau
     * atas nama PIC lamanya (lihat migrasi 120). Tanpa penolong ini, alokasi
     * yang dihitung ulang — karena nominal diubah, kontrak diperpanjang, atau
     * dokumennya ditandatangani ulang — akan menulis nama PIC yang sekarang ke
     * SELURUH bulan, sehingga pencapaian orang bergeser surut sampai awal
     * kontrak dan laporan bulan lalu berubah sendiri.
     *
     * Hanya berlaku bila income transaksi itu tidak dibagi ke beberapa PIC:
     * pembagian punya porsinya sendiri dan tidak boleh ditimpa.
     */
    public static function picPeriode(PDO $pdo, int $transactionId, string $periodKey, ?string $bawaan): ?string
    {
        static $cache = [];
        if (!array_key_exists($transactionId, $cache)) {
            $cache[$transactionId] = [];
            try {
                $st = $pdo->prepare('SELECT pic_lama, bulan_mulai FROM pic_pengalihan
                                      WHERE transaction_id = ? ORDER BY bulan_mulai ASC, id ASC');
                $st->execute([$transactionId]);
                $cache[$transactionId] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) {
                // Tabelnya belum ada (migrasi 120 belum jalan): perlakukan
                // seperti tidak pernah ada pengalihan.
                $cache[$transactionId] = [];
            }
        }
        foreach ($cache[$transactionId] as $r) {
            if ($periodKey < (string) $r['bulan_mulai']) return (string) $r['pic_lama'];
        }
        return $bawaan;
    }

    /**
     * Pembagian income transaksi ini ke beberapa PIC (kosong = tidak dibagi).
     * Dibaca dari transaction_pic_splits, bukan dari baris alokasi — alokasi
     * selalu dihapus & ditulis ulang, jadi tidak bisa jadi tempat menyimpan niat.
     */
    public static function picSplits(PDO $pdo, int $transactionId): array
    {
        if ($transactionId <= 0) return [];
        try {
            $st = $pdo->prepare('SELECT pic_name, amount FROM transaction_pic_splits WHERE transaction_id = ? ORDER BY id');
            $st->execute([$transactionId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];   // tabel belum ada (migrasi belum jalan) → perilaku lama
        }
        $out = [];
        foreach ($rows as $r) {
            $n = (float) $r['amount'];
            if ($n > 0 && trim((string) $r['pic_name']) !== '') $out[] = ['pic' => (string) $r['pic_name'], 'amount' => $n];
        }
        if (!$out) return [];
        // Pembagian hanya dipakai bila jumlahnya PAS dengan nilai kontrak.
        // Bila tidak, nominalnya akan bekerja sebagai rasio dan memberi porsi
        // yang sama sekali tidak diminta — lebih aman kembali ke satu PIC.
        $tq = $pdo->prepare('SELECT final_amount, total_calculated FROM transactions WHERE id = ?');
        $tq->execute([$transactionId]);
        $t = $tq->fetch(PDO::FETCH_ASSOC);
        $nilai = $t ? round((float) ($t['final_amount'] ?: $t['total_calculated'])) : 0;
        if ($nilai > 0 && round(array_sum(array_column($out, 'amount'))) !== $nilai) return [];
        return $out;
    }

    /**
     * Samakan transaction_pic_splits dengan baris alokasi yang sekarang.
     *
     * Dipakai sesudah tindakan yang MEMBANGUN ULANG alokasi sambil menjaga
     * porsi tiap PIC (Special Price per bulan, jadwal harga bertahap). Tanpa
     * ini jumlah pembagian tidak lagi sama dengan nilai kontrak, lalu
     * picSplits() membuangnya pada perhitungan berikutnya — dan seluruh income
     * menempel ke satu nama. Kerusakannya tidak terlihat saat itu juga: ia baru
     * muncul berhari-hari kemudian sebagai "income saya hilang".
     */
    public static function selaraskanPembagian(PDO $pdo, int $transactionId, int $propertyId): void
    {
        if ($transactionId <= 0) return;
        try {
            $ada = $pdo->prepare('SELECT COUNT(*) FROM transaction_pic_splits WHERE transaction_id = ?');
            $ada->execute([$transactionId]);
            if ((int) $ada->fetchColumn() === 0) return;

            $perPic = $pdo->prepare("SELECT pic_name, COALESCE(SUM(amount),0) n FROM transaction_allocations
                                      WHERE transaction_id = ? AND property_id = ? AND COALESCE(pic_name,'') <> ''
                                      GROUP BY pic_name");
            $perPic->execute([$transactionId, $propertyId]);
            $baris = $perPic->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (!$baris) return;   // alokasi tanpa nama — tidak ada yang bisa disamakan

            $upd = $pdo->prepare('UPDATE transaction_pic_splits SET amount = ? WHERE transaction_id = ? AND pic_name = ?');
            foreach ($baris as $b) $upd->execute([(float) $b['n'], $transactionId, (string) $b['pic_name']]);
        } catch (Throwable $e) {
            // Tabel pembagian belum ada (migrasi belum jalan) — perilaku lama.
        }
    }

    /**
     * Skalakan pembagian mengikuti nilai kontrak yang BARU.
     *
     * Dipakai sebelum alokasi dibangun ulang pada perubahan yang menggeser
     * nilai kontrak (rate, luas, periode, Override Aktual). picSplits() hanya
     * memakai pembagian yang jumlahnya PAS dengan nilai kontrak; begitu
     * nilainya bergeser — sekalipun hanya karena pembulatan — pembagiannya
     * diabaikan lalu lenyap, dan seluruh income jatuh ke PIC dokumen.
     *
     * Porsi tiap orang dipertahankan apa adanya; sisa pembulatan ditaruh di
     * porsi terbesar supaya jumlahnya kembali PAS, bukan meleset serupiah dan
     * dibuang lagi oleh penjaga yang sama.
     */
    public static function skalakanPembagian(PDO $pdo, int $transactionId, float $nilaiBaru): void
    {
        if ($transactionId <= 0 || $nilaiBaru <= 0) return;
        try {
            $st = $pdo->prepare('SELECT id, pic_name, amount FROM transaction_pic_splits WHERE transaction_id = ? ORDER BY id');
            $st->execute([$transactionId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (count($rows) < 2) return;      // satu baris saja: tidak ada yang dibagi

            $lama = 0.0;
            foreach ($rows as $r) $lama += (float) $r['amount'];
            if ($lama <= 0) return;
            if (round($lama) === round($nilaiBaru)) return;   // sudah pas, jangan disentuh

            $baru = []; $jum = 0.0;
            foreach ($rows as $r) {
                $n = round((float) $r['amount'] / $lama * $nilaiBaru);
                $baru[(int) $r['id']] = $n;
                $jum += $n;
            }
            // Sisa pembulatan ke porsi terbesar.
            $selisih = round($nilaiBaru) - $jum;
            if ($selisih !== 0.0) {
                $terbesar = array_keys($baru, max($baru))[0] ?? null;
                if ($terbesar !== null) $baru[$terbesar] += $selisih;
            }
            $upd = $pdo->prepare('UPDATE transaction_pic_splits SET amount = ? WHERE id = ?');
            foreach ($baru as $rid => $n) $upd->execute([$n, $rid]);
        } catch (Throwable $e) {
            // Tabel pembagian belum ada — perilaku lama.
        }
    }

    /**
     * Pecah satu baris alokasi menjadi beberapa baris sesuai porsi tiap PIC.
     *
     * HARI hanya ditaruh di baris pertama (allocated_days & capacity_days = 0
     * pada baris berikutnya) supaya occupancy dan tarif rata-rata — yang
     * menjumlahkan hari — tidak ikut berganda. Sisa pembulatan dibuang ke baris
     * terakhir, konvensi yang sama dengan adjustRounding().
     */
    private static function pecahPerPic(array $allocation, array $splits, float $totalSplit): array
    {
        if (!$splits || $totalSplit <= 0) return [$allocation];
        $nilai = (float) $allocation['amount'];
        $baris = [];
        $terpakai = 0.0;
        $n = count($splits);
        foreach ($splits as $i => $s) {
            $porsi = $i === $n - 1 ? round($nilai - $terpakai, 2) : round($nilai * ($s['amount'] / $totalSplit), 2);
            $terpakai += $porsi;
            $b = $allocation;
            $b['amount']   = $porsi;
            $b['pic_name'] = $s['pic'];
            if ($i > 0) { $b['allocated_days'] = 0; $b['capacity_days'] = 0; }
            $baris[] = $b;
        }
        return $baris;
    }

    /**
     * Terapkan pembagian PIC pada alokasi yang SUDAH ada, tanpa menghitung ulang
     * nominalnya. Dipakai saat pembagian diubah pada transaksi yang sudah
     * berjalan: nilai per bulan dan jumlah hari dipertahankan apa adanya —
     * yang berubah hanya kepada siapa bulan itu dicatat.
     *
     * Aman dijalankan berkali-kali: baris yang sudah terpecah dikumpulkan dulu
     * per (periode, tanggal) sebelum dipecah ulang.
     */
    public static function terapkanPembagian(PDO $pdo, int $transactionId, ?string $picUtama = null): int
    {
        if ($transactionId <= 0) return 0;
        // Tanpa pembagian, income kembali ke PIC TRANSAKSI — bukan ke PIC yang
        // kebetulan ada di baris alokasi pertama (itu bisa penerima pembagian lama).
        if ($picUtama === null) {
            $pq = $pdo->prepare('SELECT pic_name FROM transactions WHERE id = ?');
            $pq->execute([$transactionId]);
            $picUtama = (string) ($pq->fetchColumn() ?: '') ?: null;
        }
        $st = $pdo->prepare('SELECT * FROM transaction_allocations WHERE transaction_id = ? ORDER BY id');
        $st->execute([$transactionId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (!$rows) return 0;

        // Kumpulkan kembali baris yang mungkin sudah pernah dipecah.
        $gabung = [];
        foreach ($rows as $r) {
            $k = $r['period_key'] . '|' . $r['allocation_start'] . '|' . $r['allocation_end'];
            if (!isset($gabung[$k])) {
                $gabung[$k] = $r;
                $gabung[$k]['amount']         = 0.0;
                $gabung[$k]['allocated_days'] = 0;
                $gabung[$k]['capacity_days']  = 0;
            }
            $gabung[$k]['amount']         += (float) $r['amount'];
            $gabung[$k]['allocated_days']  = max((int) $gabung[$k]['allocated_days'], (int) $r['allocated_days']);
            $gabung[$k]['capacity_days']   = max((float) $gabung[$k]['capacity_days'], (float) $r['capacity_days']);
        }

        $splits = self::picSplits($pdo, $transactionId);
        $totalSplit = array_sum(array_column($splits, 'amount'));

        $pdo->prepare('DELETE FROM transaction_allocations WHERE transaction_id = ?')->execute([$transactionId]);
        $ins = $pdo->prepare(
            'INSERT INTO transaction_allocations
             (property_id, transaction_id, module, master_code, period_key,
              allocation_start, allocation_end, allocated_days, amount, capacity_days, pic_name)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        );
        $n = 0;
        foreach ($gabung as $g) {
            foreach (self::pecahPerPic($g, $splits, $totalSplit) as $b) {
                $ins->execute([
                    $g['property_id'], $transactionId, $g['module'], $g['master_code'],
                    $g['period_key'], $g['allocation_start'], $g['allocation_end'],
                    $b['allocated_days'], $b['amount'], $b['capacity_days'],
                    // Baris gabungan membawa pic_name lama; saat tidak dibagi,
                    // yang menentukan adalah PIC transaksi.
                    $splits ? ($b['pic_name'] ?? $g['pic_name']) : ($picUtama ?: $g['pic_name']),
                ]);
                $n++;
            }
        }
        return $n;
    }
    /**
     * Jadwal harga bertahap milik satu kontrak (kosong = harga tunggal).
     * Dibaca dari price_steps; diurutkan menurut tanggal berlakunya.
     */
    public static function priceSteps(PDO $pdo, ?int $transactionId = null, ?int $offerId = null): array
    {
        if (!$transactionId && !$offerId) return [];
        try {
            if ($transactionId) {
                $st = $pdo->prepare('SELECT effective_from, monthly_amount, label FROM price_steps WHERE transaction_id = ? ORDER BY effective_from, id');
                $st->execute([$transactionId]);
            } else {
                $st = $pdo->prepare('SELECT effective_from, monthly_amount, label FROM price_steps WHERE offer_id = ? AND transaction_id IS NULL ORDER BY effective_from, id');
                $st->execute([$offerId]);
            }
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];                       // tabel belum ada → perilaku lama
        }
        $out = [];
        foreach ($rows as $r) {
            if ((float) $r['monthly_amount'] <= 0 || !$r['effective_from']) continue;
            $out[] = [
                'from'   => (string) $r['effective_from'],
                'amount' => (float) $r['monthly_amount'],
                'label'  => (string) ($r['label'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Nilai satu siklus menurut jadwal: tahap yang berlaku adalah tahap dengan
     * tanggal mulai TERAKHIR yang tidak melewati awal siklus. Siklus sebelum
     * tahap pertama memakai tahap pertama.
     */
    private static function nilaiTahap(array $steps, string $mulaiSiklus): ?float
    {
        if (!$steps) return null;
        $pakai = null;
        foreach ($steps as $s) {
            if ($s['from'] <= $mulaiSiklus) $pakai = $s;
        }
        if ($pakai === null) $pakai = $steps[0];
        return (float) $pakai['amount'];
    }

    /**
     * Terapkan jadwal harga ke daftar siklus bulanan: tiap siklus memakai
     * nominal tahap yang berlaku, menggantikan pembagian rata.
     */
    public static function terapkanTahap(array $allocations, array $steps): array
    {
        if (!$steps) return $allocations;
        foreach ($allocations as &$a) {
            $n = self::nilaiTahap($steps, (string) $a['allocation_start']);
            if ($n !== null) $a['amount'] = round($n);
        }
        unset($a);
        return $allocations;
    }

    /**
     * Ratakan selisih antara nilai kontrak dan jumlah jadwal harga ke tiap
     * siklus. Dipakai untuk biaya yang ditagih bulanan tapi tidak ikut jadwal
     * (biaya listrik), supaya jumlah alokasi selalu sama dengan nilai kontrak.
     * Selisih nol / nilai kontrak kosong → daftar alokasi dikembalikan apa adanya.
     */
    private static function sebarSisaKontrak(array $allocations, float $finalAmount): array
    {
        $n = count($allocations);
        if ($n === 0 || $finalAmount <= 0) return $allocations;
        $sisa = round($finalAmount) - round(array_sum(array_column($allocations, 'amount')));
        if (abs($sisa) < 1) return $allocations;
        $perBulan = floor(abs($sisa) / $n) * ($sisa < 0 ? -1 : 1);
        $terpakai = 0.0;
        foreach ($allocations as $i => &$a) {
            $tambah = $i === $n - 1 ? $sisa - $terpakai : $perBulan;
            $terpakai += $tambah;
            $a['amount'] = round((float) $a['amount'] + $tambah);
        }
        unset($a);
        return $allocations;
    }

    /**
     * Total nilai kontrak bila memakai jadwal harga — dipakai agar
     * transactions.final_amount tetap sama dengan jumlah alokasinya.
     */
    public static function totalDariTahap(array $trx, array $steps): float
    {
        if (!$steps) return 0.0;
        $alok = self::monthlyCycleAllocations(
            new DateTimeImmutable($trx['start_date']),
            new DateTimeImmutable($trx['end_date']),
            0.0,
            $trx['cycle_recognition'] ?? 'cycle_start'
        );
        return (float) array_sum(array_column(self::terapkanTahap($alok, $steps), 'amount'));
    }

    /**
     * Terapkan jadwal harga HANYA pada bulan yang belum lewat.
     *
     * Dipakai saat harga kontrak berjalan dinaikkan: baris alokasi bulan yang
     * sudah ditutup tidak boleh berubah, jadi fungsi ini meng-UPDATE per baris
     * (bukan menghapus-dan-menulis-ulang seperti saveAllocations). Mengembalikan
     * jumlah baris yang berubah dan total kontrak yang baru.
     */
    public static function terapkanTahapKeDepan(PDO $pdo, int $transactionId, string $mulai): array
    {
        $steps = self::priceSteps($pdo, $transactionId);
        if (!$steps || $transactionId <= 0) return ['diubah' => 0, 'total' => 0.0];

        $st = $pdo->prepare('SELECT id, period_key, allocation_start, amount, pic_name FROM transaction_allocations WHERE transaction_id = ? ORDER BY allocation_start, id');
        $st->execute([$transactionId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (!$rows) return ['diubah' => 0, 'total' => 0.0];

        // Baris bisa terpecah per PIC (pembagian income) — nilainya dijumlah
        // dulu per siklus, lalu dibagi lagi menurut porsi yang sama.
        $perSiklus = [];
        foreach ($rows as $r) $perSiklus[$r['allocation_start']][] = $r;

        $upd = $pdo->prepare('UPDATE transaction_allocations SET amount = ? WHERE id = ?');
        $diubah = 0; $total = 0.0;
        foreach ($perSiklus as $mulaiSiklus => $baris) {
            $lama = array_sum(array_map(fn($x) => (float) $x['amount'], $baris));
            if ($mulaiSiklus < $mulai) { $total += $lama; continue; }   // bulan lewat: jangan disentuh
            $baru = self::nilaiTahap($steps, (string) $mulaiSiklus);
            if ($baru === null) { $total += $lama; continue; }
            $baru = round($baru);
            $total += $baru;
            if (count($baris) === 1) {
                if ((float) $baris[0]['amount'] !== (float) $baru) { $upd->execute([$baru, $baris[0]['id']]); $diubah++; }
                continue;
            }
            // Beberapa PIC: porsi lama dipertahankan, sisa pembulatan ke baris terakhir.
            $terpakai = 0.0; $n = count($baris);
            foreach ($baris as $i => $b) {
                $porsi = $lama > 0
                    ? ($i === $n - 1 ? round($baru - $terpakai, 2) : round($baru * ((float) $b['amount'] / $lama), 2))
                    : ($i === 0 ? $baru : 0);
                $terpakai += $porsi;
                if ((float) $b['amount'] !== (float) $porsi) { $upd->execute([$porsi, $b['id']]); $diubah++; }
            }
        }
        // Nilai kontrak disamakan dengan jumlah alokasinya.
        $pdo->prepare('UPDATE transactions SET final_amount = ?, override_amount = ? WHERE id = ?')
            ->execute([$total, $total, $transactionId]);
        return ['diubah' => $diubah, 'total' => $total];
    }
    public static function totalCalculated(array $trx): float
    {
        return array_sum(array_column(self::preview($trx), 'amount'));
    }

    /**
     * Alokasi sewa bulanan dengan patokan BULAN KALENDER.
     *
     * Tiap bulan kalender yang disentuh kontrak jadi satu baris. Bulan yang
     * tercakup penuh dikenai tarif utuh; bulan yang tidak penuh diprorata
     * menurut jumlah hari bulan ITU SENDIRI — Februari dibagi 28/29, April 30,
     * Januari 31. Inilah cara surat penawaran dan SKP kertas dihitung, dan
     * karena itu hasilnya bisa dicocokkan baris per baris dengan suratnya.
     *
     * Bandingkan dengan monthlyCycles(): di sana siklusnya mengikuti tanggal
     * mulai (11 → 10), sehingga satu bulan laporan bisa terpecah dua baris dan
     * ekornya dihitung per hari siklus, bukan per hari bulan.
     */
    private static function monthlyCalendarAllocations(
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        float $cycleAmount,
        float $qty,
        float $slots,
        float $area
    ): array {
        $allocations = [];
        $cursor = $start->modify('first day of this month');
        while ($cursor <= $end) {
            $awalBulan  = $cursor;
            $akhirBulan = $cursor->modify('last day of this month');
            $a = $awalBulan  < $start ? $start : $awalBulan;
            $b = $akhirBulan > $end   ? $end   : $akhirBulan;
            if ($a <= $b) {
                $hari     = self::daysInclusive($a, $b);
                $hariBlnn = (int) $akhirBulan->format('d');
                $penuh    = $a->format('Y-m-d') === $awalBulan->format('Y-m-d')
                         && $b->format('Y-m-d') === $akhirBulan->format('Y-m-d');
                $allocations[] = [
                    'period_key'       => $a->format('Y-m'),
                    'allocation_start' => $a->format('Y-m-d'),
                    'allocation_end'   => $b->format('Y-m-d'),
                    'allocated_days'   => $hari,
                    'amount'           => $penuh ? $cycleAmount : round($cycleAmount * $hari / $hariBlnn),
                    'capacity_days'    => self::capacityDays('monthly', $hari, $qty, $slots, $area),
                ];
            }
            $cursor = $cursor->modify('+1 month');
        }
        return $allocations;
    }

    private static function monthlyCycles(DateTimeImmutable $start, DateTimeImmutable $end, int $contractMonths, float $cycleAmount): array
    {
        $cycles = [];
        $cursor = $start;
        $limit = $contractMonths > 0 ? $contractMonths : 120;
        $count = 0;

        while ($cursor <= $end && $count < $limit) {
            $nextAnchor = $cursor->modify('+1 month');
            $cycleEnd = $nextAnchor->modify('-1 day');
            if ($cycleEnd > $end) {
                $cycleEnd = $end;
            }

            $days = self::daysInclusive($cursor, $cycleEnd);
            $fullCycleDays = self::daysInclusive($cursor, $nextAnchor->modify('-1 day'));
            $amount = $cycleAmount;

            if ($contractMonths <= 0 && $cycleEnd < $nextAnchor->modify('-1 day')) {
                $amount = $cycleAmount * ($days / $fullCycleDays);
            }

            $cycles[] = [
                'start' => $cursor,
                'end' => $cycleEnd,
                'days' => $days,
                'amount' => $amount,
            ];

            $cursor = $cycleEnd->modify('+1 day');
            $count++;
        }

        return $cycles;
    }

    private static function splitCyclesToCalendarMonths(array $cycles, string $pricingType, float $qty, float $slots, float $area): array
    {
        $allocations = [];
        foreach ($cycles as $cycle) {
            foreach (self::monthSegments($cycle['start'], $cycle['end']) as $segment) {
                $amount = $cycle['amount'] * ($segment['days'] / $cycle['days']);
                $key = $segment['period_key'] . '|' . $segment['start']->format('Y-m-d') . '|' . $segment['end']->format('Y-m-d');
                $allocations[$key] = [
                    'period_key' => $segment['period_key'],
                    'allocation_start' => $segment['start']->format('Y-m-d'),
                    'allocation_end' => $segment['end']->format('Y-m-d'),
                    'allocated_days' => $segment['days'],
                    'amount' => round($amount),
                    'capacity_days' => self::capacityDays($pricingType, $segment['days'], $qty, $slots, $area),
                ];
            }
        }

        return self::adjustRounding(array_values($allocations), array_sum(array_column($cycles, 'amount')));
    }

    private static function monthSegments(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $segments = [];
        $cursor = $start;
        while ($cursor <= $end) {
            $monthEnd = $cursor->modify('last day of this month');
            $segEnd = $monthEnd < $end ? $monthEnd : $end;
            $segments[] = [
                'period_key' => $cursor->format('Y-m'),
                'start' => $cursor,
                'end' => $segEnd,
                'days' => self::daysInclusive($cursor, $segEnd),
            ];
            $cursor = $segEnd->modify('+1 day');
        }
        return $segments;
    }

    private static function daysInclusive(DateTimeImmutable $start, DateTimeImmutable $end): int
    {
        return ((int) $start->diff($end)->format('%a')) + 1;
    }

    private static function capacityDays(string $pricingType, int $days, float $qty, float $slots, float $area): float
    {
        return match ($pricingType) {
            'daily_slot' => $qty * $slots * $days,
            'daily_area' => max(1.0, $area) * $days,
            'monthly' => $qty * $days,
            // Sewa per m² per bulan tetap memakan luas — occupancy-nya dihitung
            // seperti sewa harian per m², bukan seperti sewa bulanan datar.
            'monthly_area' => max(1.0, $area) * $days,
            default => $qty * $days,
        };
    }

    /**
     * Pasang nominal bulanan yang ditentukan orang, lalu BAGI ULANG sisanya ke
     * bulan-bulan yang tidak ditentukan.
     *
     * Tanpa pembagian ulang, angkanya menggelembung sendiri setiap kali
     * disimpan: nilai kontrak dibagi rata ke SEMUA bulan lebih dulu, bulan yang
     * ditentukan ditimpa di atasnya, lalu nilai kontrak disamakan lagi dengan
     * jumlah yang baru — dan putaran berikutnya berangkat dari angka yang sudah
     * lebih besar. Satu kontrak Rp 36 juta berubah jadi Rp 42 juta, lalu
     * Rp 47 juta, hanya karena tombol Simpan ditekan berulang kali.
     *
     * Sisanya dibagi MENURUT PORSI yang sudah ada, bukan rata. Dengan begitu
     * bentuk alokasi tetap terjaga: kontrak yang diakui sekaligus tetap
     * menumpuk di bulan pengakuannya (bulan lain memang bernilai nol dan tetap
     * nol), sementara kontrak spread yang porsinya sudah rata tetap terbagi
     * rata.
     */
    private static function applyMonthOverrides(array $allocations, array $overrides): array
    {
        // Nominal yang PERSIS SAMA dengan hasil hitungan otomatis bukan sesuatu
        // yang ditentukan orang — memakunya hanya mempersempit bulan yang bisa
        // menyerap selisih, tanpa mengubah apa pun.
        foreach ($overrides as $pk => $v) {
            foreach ($allocations as $a) {
                if ($a['period_key'] === $pk && abs((float) $a['amount'] - (float) $v) <= 1) {
                    unset($overrides[$pk]);
                    break;
                }
            }
        }
        if (!$overrides) return $allocations;
        $total = array_sum(array_column($allocations, 'amount'));
        $bebas = [];
        $terpakai = 0.0;
        foreach ($allocations as $i => $a) {
            if (isset($overrides[$a['period_key']])) $terpakai += (float) $overrides[$a['period_key']];
            else                                     $bebas[] = $i;
        }
        foreach ($allocations as &$a) {
            if (isset($overrides[$a['period_key']])) $a['amount'] = (float) $overrides[$a['period_key']];
        }
        unset($a);
        if (!$bebas) return $allocations;

        $sisa = $total - $terpakai;
        if ($sisa < 0) $sisa = 0.0;   // yang ditentukan melebihi nilai kontrak → sisanya nol
        $dasar = 0.0;
        foreach ($bebas as $i) $dasar += (float) $allocations[$i]['amount'];
        $jalan = 0.0;
        $akhir = $bebas[count($bebas) - 1];
        foreach ($bebas as $i) {
            if ($i === $akhir) { $allocations[$i]['amount'] = round($sisa - $jalan); break; }
            $porsi = $dasar > 0 ? ((float) $allocations[$i]['amount'] / $dasar) : (1 / count($bebas));
            $allocations[$i]['amount'] = round($sisa * $porsi);
            $jalan += $allocations[$i]['amount'];
        }
        return $allocations;
    }

    private static function applyOverrideAmount(array $allocations, float $finalAmount): array
    {
        $basis = array_sum(array_column($allocations, 'amount'));
        if ($basis <= 0) {
            $basis = array_sum(array_column($allocations, 'allocated_days'));
        }
        $running = 0;
        $lastIndex = count($allocations) - 1;

        foreach ($allocations as $i => &$allocation) {
            if ($i === $lastIndex) {
                $allocation['amount'] = round($finalAmount - $running);
                break;
            }
            $share = $basis > 0 ? ((float) $allocation['amount'] / $basis) : 0;
            if ($share <= 0 && $basis > 0) {
                $share = ((float) $allocation['allocated_days'] / $basis);
            }
            $allocation['amount'] = round($finalAmount * $share);
            $running += $allocation['amount'];
        }

        return $allocations;
    }

    private static function applySpreadAmount(array $allocations, float $finalAmount): array
    {
        $n = count($allocations);
        if ($n === 0) return $allocations;
        $perMonth = floor($finalAmount / $n);
        $running = 0;
        $lastIndex = $n - 1;
        foreach ($allocations as $i => &$a) {
            if ($i === $lastIndex) {
                $a['amount'] = round($finalAmount - $running);
            } else {
                $a['amount'] = (int) $perMonth;
                $running += $a['amount'];
            }
        }
        unset($a);
        return $allocations;
    }

    /**
     * Siklus sewa bulanan beserta nominalnya. Dibagi rata, kecuali bulan
     * terakhirnya tidak penuh dan harga sebulannya diketahui: yang begitu
     * mengikuti rincian di suratnya. 14 Jan s/d 31 Mar 2027 diakui dua bulan
     * penuh lalu 18 hari, bukan sepertiga tiap bulan.
     *
     * Kembarannya di layar: assets/sewa-periode.js.
     */
    public static function siklusSewa(array $trx, float $total): array
    {
        $mulai  = (string) $trx['start_date'];
        $akhir  = (string) $trx['end_date'];
        $siklus = self::monthlyCycleAllocations(new DateTimeImmutable($mulai), new DateTimeImmutable($akhir), $total,
            ($trx['cycle_recognition'] ?? '') === 'cycle_end' ? 'cycle_end' : 'cycle_start');
        if (!function_exists('clara_sewa_per_periode')) return $siklus;
        $rinci = clara_sewa_per_periode((string) ($trx['pricing_type'] ?? ''), (float) ($trx['unit_rate'] ?? 0),
            (float) ($trx['area_sqm'] ?? 0), $total, $mulai, $akhir)['baris'] ?? [];
        if (!$rinci || array_column($rinci, 'dari') !== array_column($siklus, 'allocation_start')) return $siklus;
        foreach ($siklus as $i => $s) $siklus[$i]['amount'] = round((float) $rinci[$i]['nilai']);
        return $siklus;
    }

    public static function monthlyCycleAllocations(
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        float $finalAmount,
        string $recognition
    ): array {
        $cycles = [];
        $cursor = $start;
        $limit  = 120;
        while ($cursor <= $end && $limit-- > 0) {
            $cycleEnd = $cursor->modify('+1 month')->modify('-1 day');
            if ($cycleEnd > $end) $cycleEnd = $end;
            $days      = self::daysInclusive($cursor, $cycleEnd);
            $periodKey = ($recognition === 'cycle_end' ? $cycleEnd : $cursor)->format('Y-m');
            $cycles[]  = [
                'period_key'       => $periodKey,
                'allocation_start' => $cursor->format('Y-m-d'),
                'allocation_end'   => $cycleEnd->format('Y-m-d'),
                'allocated_days'   => $days,
                'capacity_days'    => $days,
                'amount'           => 0,
            ];
            $cursor = $cycleEnd->modify('+1 day');
        }
        $n = count($cycles);
        if (!$n) return $cycles;
        $perC = (int) floor($finalAmount / $n);
        $running = 0;
        foreach ($cycles as $i => &$c) {
            $c['amount'] = ($i === $n - 1) ? (int) round($finalAmount - $running) : $perC;
            $running    += $c['amount'];
        }
        unset($c);
        return $cycles;
    }

    private static function adjustRounding(array $allocations, float $target): array
    {
        if (!$allocations) {
            return [];
        }
        $sum = array_sum(array_column($allocations, 'amount'));
        $diff = round($target) - $sum;
        $allocations[count($allocations) - 1]['amount'] += $diff;
        return $allocations;
    }
}
