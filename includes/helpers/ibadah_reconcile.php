<?php
/**
 * Helper rekonsiliasi otomatis ibadah santri vs kontrol real-time musyrif/ah
 * serta perhitungan sub-skor KPI Ibadah Santri untuk Musyrif/Musyrifah.
 */

function ensure_kontrol_ibadah_musyrif_table($conn): void
{
    if (!$conn) return;
    @$conn->query("CREATE TABLE IF NOT EXISTS kontrol_ibadah_musyrif (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tanggal DATE NOT NULL,
        santri_id INT NOT NULL,
        musyrif_id INT NOT NULL,
        tahajud_witir ENUM('Ya','Tidak','Sakit') DEFAULT 'Ya',
        subuh_tepat ENUM('Masjid','Telat','Tidak','Sakit') DEFAULT 'Masjid',
        anti_tidur_pagi ENUM('Aktif','Tidur Lagi','Sakit') DEFAULT 'Aktif',
        catatan VARCHAR(255) NULL,
        gps_lat VARCHAR(30) NULL,
        gps_lng VARCHAR(30) NULL,
        waktu_input DATETIME NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_kontrol (tanggal, santri_id),
        KEY idx_tanggal (tanggal)
    )");
}

/**
 * Otomatis menyetujui laporan ibadah_harian_santri yang berstatus Pending
 * apabila cocok dengan data kontrol_ibadah_musyrif pada tanggal yang sama.
 */
function reconcile_ibadah_with_musyrif($conn): int
{
    if (!$conn) return 0;
    ensure_kontrol_ibadah_musyrif_table($conn);

    $sql = "
        UPDATE ibadah_harian_santri i
        JOIN kontrol_ibadah_musyrif k
          ON k.santri_id = i.santri_id AND k.tanggal = i.tanggal
        SET
          i.status_validasi = 'Disetujui',
          i.validated_by = k.musyrif_id,
          i.validated_at = NOW(),
          i.catatan_musyrif = IF(
              i.catatan_musyrif IS NULL OR TRIM(i.catatan_musyrif) = '',
              'Auto-Disetujui (Cocok dengan Kontrol Real-Time Musyrif/ah)',
              i.catatan_musyrif
          )
        WHERE i.status_validasi = 'Pending'
          AND NOT (k.tahajud_witir = 'Tidak' AND (i.sholat_tahajud = 1 OR i.sholat_witir = 1))
          AND NOT (k.subuh_tepat IN ('Tidak', 'Telat') AND i.sholat_subuh = 'Jamaah di Masjid')
    ";
    @$conn->query($sql);
    return max(0, (int)$conn->affected_rows);
}

/**
 * Hitung skor Pengawalan & Capaian Ibadah Santri untuk KPI Musyrif/Musyrifah:
 * - 30% Kepatuhan Kontrol Real-Time Pagi (kontrol_ibadah_musyrif)
 * - 30% Kepatuhan Validasi & Bimbingan Mutaba'ah Malam (ibadah_harian_santri)
 * - 25% Capaian Shalat Wajib Berjamaah Santri Binaan
 * - 15% Capaian Ibadah Sunnah Santri Binaan (Tahajud, Witir, Dhuha)
 */
function compute_musyrif_ibadah_kpi($conn, int $musyrif_id, string $santri_list_str, int $total_santri_binaan, string $start_date, string $end_date, int $selected_month, int $selected_year): array
{
    if ($total_santri_binaan <= 0) {
        return [
            'skor' => 100.0,
            'detail' => 'Tidak ada santri binaan'
        ];
    }

    reconcile_ibadah_with_musyrif($conn);

    $date_cond = "(tanggal BETWEEN '$start_date' AND '$end_date' OR (MONTH(tanggal) = $selected_month AND YEAR(tanggal) = $selected_year) OR (MONTH(created_at) = $selected_month AND YEAR(created_at) = $selected_year))";

    // 1. 30% Kepatuhan Kontrol Real-Time Pagi
    $res_kp = @$conn->query("
        SELECT COUNT(DISTINCT tanggal) as hari_kontrol
        FROM kontrol_ibadah_musyrif
        WHERE (musyrif_id = $musyrif_id OR santri_id IN ($santri_list_str))
          AND tanggal BETWEEN '$start_date' AND '$end_date'
    ");
    $hari_kontrol = $res_kp ? (int)($res_kp->fetch_assoc()['hari_kontrol'] ?? 0) : 0;
    $skor_kontrol_pagi = min(100.0, ($hari_kontrol / 26) * 100.0);

    // 2. 30% Kepatuhan Validasi & Bimbingan Malam
    $res_ib = @$conn->query("
        SELECT COUNT(*) as total,
               SUM(CASE WHEN status_validasi IN ('Disetujui', 'Ditolak') THEN 1 ELSE 0 END) as divalidasi
        FROM ibadah_harian_santri
        WHERE santri_id IN ($santri_list_str) AND $date_cond
    ");
    $row_ib = $res_ib ? $res_ib->fetch_assoc() : ['total' => 0, 'divalidasi' => 0];
    $total_ib = (int)($row_ib['total'] ?? 0);
    $dival_ib = (int)($row_ib['divalidasi'] ?? 0);
    $kepatuhan_klik = $total_ib > 0 ? ($dival_ib / $total_ib) * 100.0 : 100.0;

    $res_bim = @$conn->query("
        SELECT COUNT(*) as total_perlu,
               SUM(CASE WHEN catatan_musyrif IS NOT NULL AND TRIM(catatan_musyrif) != '' THEN 1 ELSE 0 END) as dibimbing
        FROM ibadah_harian_santri
        WHERE santri_id IN ($santri_list_str)
          AND $date_cond
          AND (is_haid = 0 OR is_haid IS NULL)
          AND (LOWER(sholat_subuh) LIKE '%munfarid%' OR LOWER(sholat_dhuhur) LIKE '%munfarid%' OR LOWER(sholat_ashar) LIKE '%munfarid%' OR LOWER(sholat_maghrib) LIKE '%munfarid%' OR LOWER(sholat_isya) LIKE '%munfarid%')
    ");
    $row_bim = $res_bim ? $res_bim->fetch_assoc() : ['total_perlu' => 0, 'dibimbing' => 0];
    $total_perlu_bim = (int)($row_bim['total_perlu'] ?? 0);
    $total_dibimbing = (int)($row_bim['dibimbing'] ?? 0);
    $kepatuhan_bimbingan = $total_perlu_bim > 0 ? ($total_dibimbing / $total_perlu_bim) * 100.0 : 100.0;
    $skor_validasi_malam = (0.7 * $kepatuhan_klik) + (0.3 * $kepatuhan_bimbingan);

    // 3. 25% Capaian Shalat Wajib Berjamaah Santri & 4. 15% Capaian Ibadah Sunnah Santri
    $res_cap = @$conn->query("
        SELECT
            COUNT(*) as total_non_haid,
            SUM(
                (CASE WHEN sholat_subuh != 'Udzur Syar\\'i' THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_dhuhur != 'Udzur Syar\\'i' THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_ashar != 'Udzur Syar\\'i' THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_maghrib != 'Udzur Syar\\'i' THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_isya != 'Udzur Syar\\'i' THEN 1 ELSE 0 END)
            ) as wajib_slot,
            SUM(
                (CASE WHEN sholat_subuh IN ('Jamaah di Masjid', 'Jamaah di Mushola Asrama') THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_dhuhur IN ('Jamaah di Masjid', 'Jamaah di Mushola Asrama') THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_ashar IN ('Jamaah di Masjid', 'Jamaah di Mushola Asrama') THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_maghrib IN ('Jamaah di Masjid', 'Jamaah di Mushola Asrama') THEN 1 ELSE 0 END) +
                (CASE WHEN sholat_isya IN ('Jamaah di Masjid', 'Jamaah di Mushola Asrama') THEN 1 ELSE 0 END)
            ) as wajib_jamaah,
            SUM(COALESCE(sholat_tahajud, 0) + COALESCE(sholat_witir, 0) + COALESCE(sholat_dhuha, 0)) as total_sunnah
        FROM ibadah_harian_santri
        WHERE santri_id IN ($santri_list_str)
          AND $date_cond
          AND (is_haid = 0 OR is_haid IS NULL)
    ");
    $row_cap = $res_cap ? $res_cap->fetch_assoc() : [];
    $total_non_haid = (int)($row_cap['total_non_haid'] ?? 0);
    $wajib_slot = (int)($row_cap['wajib_slot'] ?? 0);
    $wajib_jamaah = (int)($row_cap['wajib_jamaah'] ?? 0);
    $total_sunnah = (int)($row_cap['total_sunnah'] ?? 0);

    $skor_wajib_jamaah = $wajib_slot > 0 ? ($wajib_jamaah / $wajib_slot) * 100.0 : 100.0;
    // Target minimal 2 ibadah sunnah/hari (misal Tahajud + Witir) = 100%
    $skor_sunnah = $total_non_haid > 0 ? min(100.0, ($total_sunnah / (2 * $total_non_haid)) * 100.0) : 100.0;

    $skor_total = (0.30 * $skor_kontrol_pagi) + (0.30 * $skor_validasi_malam) + (0.25 * $skor_wajib_jamaah) + (0.15 * $skor_sunnah);

    $detail = sprintf(
        "Kontrol Pagi: %d/26 hari (%d%%) • Validasi: %d/%d (%d%%) • Jamaah Wajib: %d%% • Sunnah Santri: %d%%",
        $hari_kontrol,
        (int)round($skor_kontrol_pagi),
        $dival_ib,
        $total_ib,
        (int)round($kepatuhan_klik),
        (int)round($skor_wajib_jamaah),
        (int)round($skor_sunnah)
    );

    return [
        'skor' => round($skor_total, 2),
        'detail' => $detail
    ];
}
