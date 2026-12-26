<?php
require_once 'auth.php';
require_once '../koneksi.php';
require_once '../includes/services/AttendanceService.php';

$active_menu = 'rekap_kbm_yayasan';

// User Session Info
$y_nama = $_SESSION['nama_lengkap'] ?? ($_SESSION['yayasan_user'] ?? 'Ketua Yayasan');
$current_ustadz_id = isset($_SESSION['ustadz_id']) ? (int)$_SESSION['ustadz_id'] : (isset($_SESSION['app_user_id']) ? (int)$_SESSION['app_user_id'] : 0);

// Period & Custom Date Range Selection
$mode = ($_GET['mode'] ?? '') === 'custom' ? 'custom' : 'bulanan';
if (isset($_GET['start_date']) || isset($_GET['end_date'])) {
    $mode = 'custom';
}

$selected_period = $_GET['periode'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $selected_period)) {
    $selected_period = date('Y-m');
}
list($selected_year, $selected_month) = explode('-', $selected_period);
$selected_month = (int)$selected_month;
$selected_year = (int)$selected_year;

if ($mode === 'custom') {
    $raw_start = $_GET['start_date'] ?? date('Y-m-01');
    $raw_end   = $_GET['end_date'] ?? date('Y-m-d');
    $start_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_start) ? $raw_start : date('Y-m-01');
    $end_date   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_end) ? $raw_end : date('Y-m-d');
    if (strtotime($start_date) > strtotime($end_date)) {
        $tmp_date = $start_date;
        $start_date = $end_date;
        $end_date = $tmp_date;
    }
} else {
    $cutoffInfo = AttendanceService::getCutoffRange($selected_month, $selected_year);
    $start_date = $cutoffInfo['start_date'];
    $end_date   = $cutoffInfo['end_date'];
}

$is_custom_mode = ($mode === 'custom');
$periode_label = $is_custom_mode
    ? date('d M Y', strtotime($start_date)) . ' s/d ' . date('d M Y', strtotime($end_date))
    : date('F Y', strtotime($start_date));
$jumlah_hari_rentang = (int)floor((strtotime($end_date) - strtotime($start_date)) / 86400) + 1;

// Preset Cut-off 27-26 untuk shortcut filter custom
$cutoff_end_default = date('Y-m-26');
$cutoff_start_default = date('Y-m-27', strtotime('-1 month', strtotime($cutoff_end_default)));

// --- AJAX HANDLER FOR YAYASAN REVIEW ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];

    if ($action === 'approve_yayasan') {
        $periode = $conn->real_escape_string($_POST['periode'] ?? $selected_period);
        $catatan_yayasan = $conn->real_escape_string($_POST['catatan_yayasan'] ?? '');
        $kepsek_id = $current_ustadz_id;

        // Pastikan tabel laporan_kbm_bulanan ada & upsert status disetujui_yayasan
        $conn->query("CREATE TABLE IF NOT EXISTS laporan_kbm_bulanan (
            id INT AUTO_INCREMENT PRIMARY KEY,
            periode VARCHAR(7) NOT NULL UNIQUE,
            kepala_sekolah_id INT NULL,
            status ENUM('draft','dikirim','disetujui_yayasan') DEFAULT 'draft',
            catatan_umum_kepsek TEXT NULL,
            catatan_yayasan TEXT NULL,
            tanggal_validasi_kepsek DATETIME NULL,
            tanggal_review_yayasan DATETIME NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )");

        $sql = "INSERT INTO laporan_kbm_bulanan (periode, kepala_sekolah_id, status, catatan_yayasan, tanggal_review_yayasan)
                VALUES ('$periode', $kepsek_id, 'disetujui_yayasan', '$catatan_yayasan', NOW())
                ON DUPLICATE KEY UPDATE
                status = 'disetujui_yayasan', catatan_yayasan = '$catatan_yayasan', tanggal_review_yayasan = NOW()";
        
        if ($conn->query($sql)) {
            echo json_encode(['status' => 'success', 'message' => '✅ Laporan Rekap KBM berhasil disetujui dan disahkan oleh Yayasan!']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Gagal mengesahkan laporan: ' . $conn->error]);
        }
        exit;
    }

    if ($action === 'kembalikan_draf') {
        $periode = $conn->real_escape_string($_POST['periode'] ?? $selected_period);
        $catatan_yayasan = $conn->real_escape_string($_POST['catatan_yayasan'] ?? '');

        $ok1 = $conn->query("UPDATE validasi_rekap_ajar 
                SET status_validasi = 'draft', catatan_validasi = CONCAT(COALESCE(catatan_validasi, ''), ' [Revisi Yayasan: $catatan_yayasan]') 
                WHERE periode = '$periode'");
        @$conn->query("UPDATE laporan_kbm_bulanan 
                SET status = 'draft', catatan_yayasan = '$catatan_yayasan' 
                WHERE periode = '$periode'");
        
        if ($ok1) {
            echo json_encode(['status' => 'success', 'message' => 'Laporan KBM dikembalikan ke Kepala Sekolah / Pimpinan untuk diperbaiki.']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Gagal mengembalikan laporan: ' . $conn->error]);
        }
        exit;
    }
}

/**
 * Hitung rekap KBM live dari jadwal_pelajaran, jurnal_mengajar, absensi_pegawai, dan kontrol_jam_kosong
 * untuk rentang tanggal tertentu ($start_date s/d $end_date).
 */
function hitungRekapKbmRentang(mysqli $conn, string $start_date, string $end_date): array {
    $hari_count = ['Senin' => 0, 'Selasa' => 0, 'Rabu' => 0, 'Kamis' => 0, 'Jumat' => 0, 'Sabtu' => 0, 'Ahad' => 0];
    $map_day_en_id = [
        'Monday' => 'Senin', 'Tuesday' => 'Selasa', 'Wednesday' => 'Rabu',
        'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu', 'Sunday' => 'Ahad'
    ];
    $curr_ts = strtotime($start_date);
    $end_ts  = strtotime($end_date);
    while ($curr_ts <= $end_ts) {
        $day_en = date('l', $curr_ts);
        if (isset($map_day_en_id[$day_en])) {
            $hari_count[$map_day_en_id[$day_en]]++;
        }
        $curr_ts = strtotime('+1 day', $curr_ts);
    }

    $rows_map = [];
    $normKelas = function (string $kelas): string {
        $k = trim(preg_replace('/\s+/', ' ', $kelas));
        $k = preg_replace('/^kelas\s+/i', '', $k);
        return mb_strtolower(trim($k));
    };
    $normMapel = function (string $mapel): string {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $mapel)));
    };
    $getRowKey = function (int $uid, string $mapel, string $kelas) use ($normMapel, $normKelas): string {
        return $uid . '||' . $normMapel($mapel) . '||' . $normKelas($kelas);
    };

    // 1. Target Pertemuan dari jadwal_pelajaran (1 hari + 1 kelas + 1 mapel = 1 sesi/pertemuan, setara jurnal_mengajar)
    $seen_jadwal_sesi = [];
    $sql_jadwal = "SELECT j.ustadz_id, j.hari, u.nama AS nama_tutor,
                          COALESCE(m.nama_mapel, 'Mapel') AS mapel_nama,
                          COALESCE(k.nama_kelas, '') AS kelas_nama
                   FROM jadwal_pelajaran j
                   JOIN akun_ustadz u ON j.ustadz_id = u.id
                   LEFT JOIN master_mapel m ON j.mapel_id = m.id
                   LEFT JOIN master_kelas k ON j.kelas_id = k.id
                   WHERE j.ustadz_id IS NOT NULL AND j.ustadz_id > 0
                     AND (m.status_aktif = 1 OR m.id IS NULL)
                     AND (m.metode_belajar IS NULL OR m.metode_belajar != 'ai_agentic')";
    $res_j = $conn->query($sql_jadwal);
    if ($res_j) {
        while ($j = $res_j->fetch_assoc()) {
            $uid = (int)$j['ustadz_id'];
            $mapel = trim($j['mapel_nama']);
            $kelas = trim($j['kelas_nama']);
            $hari = trim($j['hari']);
            $multiplier = $hari_count[$hari] ?? 0;
            $key = $getRowKey($uid, $mapel, $kelas);

            if (!isset($rows_map[$key])) {
                $rows_map[$key] = [
                    'ustadz_id' => $uid,
                    'nama_tutor' => $j['nama_tutor'],
                    'mapel_nama' => $mapel,
                    'kelas_nama' => $kelas,
                    'jam_terjadwal' => 0,
                    'slot_jp_terjadwal' => 0,
                    'jam_sistem' => 0,
                    'jam_penyesuaian' => 0,
                    'jam_final' => 0,
                    'jam_kosong' => 0,
                    'jam_inval' => 0,
                    'persen_kehadiran' => 0,
                    'alasan_penyesuaian' => ''
                ];
            }

            // Total slot jam_ke sebagai referensi, dan hitung unik per hari untuk Target Pertemuan
            $rows_map[$key]['slot_jp_terjadwal'] += $multiplier;
            $sesi_key = $key . '||' . mb_strtolower($hari);
            if (!isset($seen_jadwal_sesi[$sesi_key])) {
                $seen_jadwal_sesi[$sesi_key] = true;
                $rows_map[$key]['jam_terjadwal'] += $multiplier;
            }
        }
    }

    // 2. Realisasi Mengajar dari jurnal_mengajar pada rentang tanggal
    if ($stmt_jm = $conn->prepare("SELECT jm.ustadz_id, jm.mata_pelajaran, jm.kelas, u.nama AS nama_tutor
                                   FROM jurnal_mengajar jm
                                   JOIN akun_ustadz u ON jm.ustadz_id = u.id
                                   WHERE jm.tanggal BETWEEN ? AND ?")) {
        $stmt_jm->bind_param('ss', $start_date, $end_date);
        $stmt_jm->execute();
        $res_jm = $stmt_jm->get_result();
        while ($jm = $res_jm->fetch_assoc()) {
            $uid = (int)$jm['ustadz_id'];
            $mapel = trim($jm['mata_pelajaran'] ?: 'Mapel');
            $kelas = trim($jm['kelas'] ?? '');
            $key = $getRowKey($uid, $mapel, $kelas);

            if (!isset($rows_map[$key])) {
                $rows_map[$key] = [
                    'ustadz_id' => $uid,
                    'nama_tutor' => $jm['nama_tutor'],
                    'mapel_nama' => $mapel,
                    'kelas_nama' => $kelas,
                    'jam_terjadwal' => 0,
                    'jam_sistem' => 0,
                    'jam_penyesuaian' => 0,
                    'jam_final' => 0,
                    'jam_kosong' => 0,
                    'jam_inval' => 0,
                    'persen_kehadiran' => 0,
                    'alasan_penyesuaian' => ''
                ];
            }
            $rows_map[$key]['jam_sistem']++;
            $rows_map[$key]['jam_final']++;
        }
        $stmt_jm->close();
    }

    // 3. Scan GPS Mengajar dari absensi_pegawai pada rentang tanggal (per ustadz)
    $gps_per_ustadz = [];
    $total_scan_gps = 0;
    if ($stmt_gps = $conn->prepare("SELECT ustadz_id, COUNT(*) AS jml
                                    FROM absensi_pegawai
                                    WHERE DATE(waktu_absen) BETWEEN ? AND ?
                                      AND jenis_absen = 'Mengajar'
                                      AND status_kehadiran IN ('Masuk', 'Hadir', 'Pulang')
                                    GROUP BY ustadz_id")) {
        $stmt_gps->bind_param('ss', $start_date, $end_date);
        $stmt_gps->execute();
        $res_gps = $stmt_gps->get_result();
        while ($g = $res_gps->fetch_assoc()) {
            $gps_per_ustadz[(int)$g['ustadz_id']] = (int)$g['jml'];
            $total_scan_gps += (int)$g['jml'];
        }
        $stmt_gps->close();
    }

    // 4. Log Jam Kosong & Inval dari kontrol_jam_kosong
    if ($stmt_kjk = $conn->prepare("SELECT k.guru_utama_id, k.guru_pengganti_id, k.mapel, k.kelas, k.status_kontrol,
                                           u1.nama AS nama_utama, u2.nama AS nama_pengganti
                                    FROM kontrol_jam_kosong k
                                    JOIN akun_ustadz u1 ON k.guru_utama_id = u1.id
                                    LEFT JOIN akun_ustadz u2 ON k.guru_pengganti_id = u2.id
                                    WHERE k.tanggal BETWEEN ? AND ? AND k.status_kontrol != 'Batal'")) {
        $stmt_kjk->bind_param('ss', $start_date, $end_date);
        $stmt_kjk->execute();
        $res_kjk = $stmt_kjk->get_result();
        while ($k = $res_kjk->fetch_assoc()) {
            $mapel = trim($k['mapel'] ?: 'Mapel');
            $kelas = trim($k['kelas'] ?? '');
            $u_utama = (int)$k['guru_utama_id'];
            $key_u = $getRowKey($u_utama, $mapel, $kelas);
            if (isset($rows_map[$key_u])) {
                $rows_map[$key_u]['jam_kosong']++;
            }

            $u_inval = (int)($k['guru_pengganti_id'] ?? 0);
            if ($u_inval > 0 && $k['status_kontrol'] === 'Terisi') {
                $key_p = $getRowKey($u_inval, $mapel, $kelas);
                if (!isset($rows_map[$key_p])) {
                    $rows_map[$key_p] = [
                        'ustadz_id' => $u_inval,
                        'nama_tutor' => $k['nama_pengganti'] ?? 'Guru Pengganti',
                        'mapel_nama' => $mapel,
                        'kelas_nama' => $kelas,
                        'jam_terjadwal' => 0,
                        'jam_sistem' => 0,
                        'jam_penyesuaian' => 0,
                        'jam_final' => 0,
                        'jam_kosong' => 0,
                        'jam_inval' => 0,
                        'persen_kehadiran' => 0,
                        'alasan_penyesuaian' => ''
                    ];
                }
                $rows_map[$key_p]['jam_inval']++;
            }
        }
        $stmt_kjk->close();
    }

    foreach ($rows_map as &$item) {
        $item['jam_penyesuaian'] = $item['jam_inval'] - $item['jam_kosong'];
        $target = (int)$item['jam_terjadwal'];
        $final = (int)$item['jam_final'];
        $item['persen_kehadiran'] = $target > 0
            ? min(100, round(($final / $target) * 100, 1))
            : ($final > 0 ? 100.0 : 0.0);

        $scan_u = $gps_per_ustadz[$item['ustadz_id']] ?? 0;
        $item['scan_gps'] = $scan_u;

        $notes = [];
        if ($item['jam_inval'] > 0) $notes[] = 'Inval +' . $item['jam_inval'] . ' JP';
        if ($item['jam_kosong'] > 0) $notes[] = 'Kosong -' . $item['jam_kosong'] . ' JP';
        if ($scan_u > 0) $notes[] = 'Scan GPS Guru: ' . $scan_u . 'x';
        $item['alasan_penyesuaian'] = !empty($notes) ? implode(' • ', $notes) : '-';
    }
    unset($item);

    $rows = array_values($rows_map);
    usort($rows, function ($a, $b) {
        $cmp = strcmp($a['nama_tutor'], $b['nama_tutor']);
        if ($cmp !== 0) return $cmp;
        return strcmp($a['mapel_nama'], $b['mapel_nama']);
    });

    return ['rows' => $rows, 'total_scan_gps' => $total_scan_gps];
}

$laporan_header = null;
$rekap_data = [];
$total_scan_gps_custom = 0;
$validasi_pilar = [];
$validated_list = [];
$uses_live_data = false;

if ($is_custom_mode) {
    $computed = hitungRekapKbmRentang($conn, $start_date, $end_date);
    $rekap_data = $computed['rows'];
    $total_scan_gps_custom = $computed['total_scan_gps'];
    $uses_live_data = true;
} else {
    // 1. Cek status validasi dari validasi_rekap_ajar (sumber utama validasi Kepsek / Pimpinan di admin-kontrol-jam-kosong.php)
    if ($stmt_v = $conn->prepare("SELECT * FROM validasi_rekap_ajar WHERE periode = ?")) {
        $stmt_v->bind_param('s', $selected_period);
        $stmt_v->execute();
        $res_v = $stmt_v->get_result();
        while ($vr = $res_v->fetch_assoc()) {
            $validasi_pilar[$vr['kategori']] = $vr;
            if (($vr['status_validasi'] ?? '') === 'validated') {
                $validated_list[] = $vr;
            }
        }
        $stmt_v->close();
    }

    // 2. Cek Master Header Laporan Bulanan (jika sudah pernah di-ACC Yayasan / ada catatan)
    if ($stmt_lap = $conn->prepare("SELECT l.*, u.nama as nama_kepsek 
        FROM laporan_kbm_bulanan l 
        LEFT JOIN akun_ustadz u ON l.kepala_sekolah_id = u.id 
        WHERE l.periode = ?")) {
        $stmt_lap->bind_param('s', $selected_period);
        $stmt_lap->execute();
        $res_laporan = $stmt_lap->get_result();
        $laporan_header = $res_laporan ? $res_laporan->fetch_assoc() : null;
        $stmt_lap->close();
    }

    // 3. Jika ada detail tersimpan di laporan_kbm_detail gunakan itu, jika kosong hitung live untuk periode cut-off bulan tsb
    if ($laporan_header) {
        $lap_id = (int)$laporan_header['id'];
        $res_det = $conn->query("SELECT d.*, u.nama as nama_tutor 
            FROM laporan_kbm_detail d 
            JOIN akun_ustadz u ON d.ustadz_id = u.id 
            WHERE d.laporan_id = $lap_id 
            ORDER BY u.nama ASC, d.mapel_nama ASC");
        if ($res_det) {
            while ($r = $res_det->fetch_assoc()) {
                $rekap_data[] = $r;
            }
        }
    }

    if (empty($rekap_data)) {
        $computed = hitungRekapKbmRentang($conn, $start_date, $end_date);
        $rekap_data = $computed['rows'];
        $total_scan_gps_custom = $computed['total_scan_gps'];
        $uses_live_data = true;
    }
}

// Summary Metrics & Ringkasan 1 Baris per Guru (agar tidak menumpuk)
$total_jam_terjadwal = 0;
$total_jam_sistem = 0;
$total_jam_penyesuaian = 0;
$total_jam_final = 0;
$rekap_per_guru = [];

foreach ($rekap_data as $row) {
    $total_jam_terjadwal += (int)$row['jam_terjadwal'];
    $total_jam_sistem += (int)$row['jam_sistem'];
    $total_jam_penyesuaian += (int)$row['jam_penyesuaian'];
    $total_jam_final += (int)$row['jam_final'];

    $uid = (int)($row['ustadz_id'] ?? 0);
    $g_key = $uid > 0 ? (string)$uid : mb_strtolower(trim($row['nama_tutor'] ?? 'guru'));
    if (!isset($rekap_per_guru[$g_key])) {
        $rekap_per_guru[$g_key] = [
            'ustadz_id' => $uid,
            'nama_tutor' => $row['nama_tutor'],
            'mapel_map' => [],
            'jam_terjadwal' => 0,
            'jam_sistem' => 0,
            'jam_penyesuaian' => 0,
            'jam_final' => 0,
            'scan_gps' => (int)($row['scan_gps'] ?? 0),
            'details' => []
        ];
    }

    $m_nama = trim($row['mapel_nama'] ?? 'Mapel');
    $k_nama = trim($row['kelas_nama'] ?? '');
    if (!isset($rekap_per_guru[$g_key]['mapel_map'][$m_nama])) {
        $rekap_per_guru[$g_key]['mapel_map'][$m_nama] = [];
    }
    if ($k_nama !== '' && !in_array($k_nama, $rekap_per_guru[$g_key]['mapel_map'][$m_nama], true)) {
        $rekap_per_guru[$g_key]['mapel_map'][$m_nama][] = $k_nama;
    }

    $rekap_per_guru[$g_key]['jam_terjadwal'] += (int)$row['jam_terjadwal'];
    $rekap_per_guru[$g_key]['jam_sistem'] += (int)$row['jam_sistem'];
    $rekap_per_guru[$g_key]['jam_penyesuaian'] += (int)$row['jam_penyesuaian'];
    $rekap_per_guru[$g_key]['jam_final'] += (int)$row['jam_final'];
    $rekap_per_guru[$g_key]['details'][] = $row;
}

foreach ($rekap_per_guru as &$guru_row) {
    $t_jp = $guru_row['jam_terjadwal'];
    $f_jp = $guru_row['jam_final'];
    $guru_row['persen_kehadiran'] = $t_jp > 0
        ? min(100, round(($f_jp / $t_jp) * 100, 1))
        : ($f_jp > 0 ? 100.0 : 0.0);

    $ringkasan_mapel = [];
    foreach ($guru_row['mapel_map'] as $m_name => $k_list) {
        $ringkasan_mapel[] = !empty($k_list)
            ? $m_name . ' (' . implode(', ', $k_list) . ')'
            : $m_name;
    }
    $guru_row['ringkasan_mapel'] = implode(' • ', $ringkasan_mapel);
}
unset($guru_row);

$overall_persen = $total_jam_terjadwal > 0 ? min(100, round(($total_jam_final / $total_jam_terjadwal) * 100, 2)) : 100.00;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekapitulasi KBM Sekolah | Ruang Yayasan</title>
    <?php require_once __DIR__ . '/../includes/ui-head.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">
    
    <?php include 'sidebar.php'; ?>

    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-6 z-10 flex-shrink-0">
            <div class="flex items-center">
                <button id="open-sidebar-yayasan2" class="text-gray-500 hover:text-gray-700 md:hidden mr-4">
                    <i class="fas fa-bars text-xl"></i>
                </button>
                <h2 class="font-bold text-gray-800 hidden sm:block">Panel Eksekutif & Pengawasan Yayasan</h2>
            </div>
            <div class="flex items-center gap-2">
                <a href="../dashboard.php" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs transition">
                    <i class="fas fa-house text-[11px]"></i> Dashboard
                </a>
            </div>
        </header>

        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-gray-50 p-6 text-left">
            <!-- Header Title & Period / Custom Date Filter -->
            <div class="mb-6 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900 flex items-center gap-2.5">
                        <i class="fas fa-clipboard-check text-teal-600"></i>
                        <span>Laporan Rekapitulasi KBM Sekolah</span>
                    </h1>
                    <p class="text-xs text-gray-500 mt-1">Laporan keterlaksanaan jam mengajar, absensi, dan materi KBM per bulan resmi maupun rentang tanggal custom.</p>
                </div>
                <!-- Period & Custom Date Range Filter -->
                <div class="flex flex-col sm:flex-row sm:items-center gap-2.5">
                    <div class="inline-flex bg-white border border-gray-200 rounded-xl p-1 shadow-xs self-start sm:self-auto">
                        <a href="?mode=bulanan&periode=<?= urlencode($selected_period) ?>"
                           class="px-3 py-1.5 rounded-lg text-xs font-bold transition <?= !$is_custom_mode ? 'bg-teal-600 text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100' ?>">
                            <i class="fas fa-calendar-alt mr-1"></i> Bulanan
                        </a>
                        <a href="?mode=custom&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>"
                           class="px-3 py-1.5 rounded-lg text-xs font-bold transition <?= $is_custom_mode ? 'bg-teal-600 text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100' ?>">
                            <i class="fas fa-calendar-week mr-1"></i> Custom Tanggal
                        </a>
                    </div>

                    <?php if (!$is_custom_mode): ?>
                        <form method="GET" class="flex items-center gap-2">
                            <input type="hidden" name="mode" value="bulanan">
                            <input type="month" name="periode" value="<?= htmlspecialchars($selected_period) ?>" onchange="this.form.submit()" class="px-4 py-2 bg-white border border-gray-300 rounded-xl text-xs font-bold text-gray-700 focus:outline-none focus:ring-2 focus:ring-teal-500 shadow-xs">
                        </form>
                    <?php else: ?>
                        <form method="GET" class="flex flex-wrap items-center gap-2 bg-white border border-gray-200 rounded-xl p-1.5 shadow-xs">
                            <input type="hidden" name="mode" value="custom">
                            <div class="flex items-center gap-1.5">
                                <span class="text-[10px] font-bold text-gray-400 uppercase pl-1.5">Dari</span>
                                <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>" required class="px-2.5 py-1.5 bg-gray-50 border border-gray-200 rounded-lg text-xs font-bold text-gray-700 focus:outline-none focus:ring-2 focus:ring-teal-500">
                            </div>
                            <div class="flex items-center gap-1.5">
                                <span class="text-[10px] font-bold text-gray-400 uppercase">s/d</span>
                                <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>" required class="px-2.5 py-1.5 bg-gray-50 border border-gray-200 rounded-lg text-xs font-bold text-gray-700 focus:outline-none focus:ring-2 focus:ring-teal-500">
                            </div>
                            <button type="submit" class="px-3.5 py-1.5 bg-teal-600 hover:bg-teal-700 text-white font-bold rounded-lg text-xs transition flex items-center gap-1">
                                <i class="fas fa-filter"></i> Tampilkan
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($is_custom_mode): ?>
                <!-- Quick Presets for Custom Mode -->
                <div class="mb-4 flex flex-wrap items-center gap-2 text-[11px]">
                    <span class="font-bold text-gray-400 uppercase tracking-wider mr-1">Preset Cepat:</span>
                    <a href="?mode=custom&start_date=<?= date('Y-m-d', strtotime('-6 days')) ?>&end_date=<?= date('Y-m-d') ?>" class="px-2.5 py-1 bg-white hover:bg-teal-50 border border-gray-200 hover:border-teal-300 rounded-lg font-semibold text-gray-600 hover:text-teal-700 transition">7 Hari Terakhir</a>
                    <a href="?mode=custom&start_date=<?= date('Y-m-d', strtotime('-29 days')) ?>&end_date=<?= date('Y-m-d') ?>" class="px-2.5 py-1 bg-white hover:bg-teal-50 border border-gray-200 hover:border-teal-300 rounded-lg font-semibold text-gray-600 hover:text-teal-700 transition">30 Hari Terakhir</a>
                    <a href="?mode=custom&start_date=<?= date('Y-m-01') ?>&end_date=<?= date('Y-m-d') ?>" class="px-2.5 py-1 bg-white hover:bg-teal-50 border border-gray-200 hover:border-teal-300 rounded-lg font-semibold text-gray-600 hover:text-teal-700 transition">Bulan Ini (s/d Hari Ini)</a>
                    <a href="?mode=custom&start_date=<?= htmlspecialchars($cutoff_start_default) ?>&end_date=<?= htmlspecialchars($cutoff_end_default) ?>" class="px-2.5 py-1 bg-white hover:bg-teal-50 border border-gray-200 hover:border-teal-300 rounded-lg font-semibold text-gray-600 hover:text-teal-700 transition">Cut-off (27–26)</a>
                </div>
            <?php endif; ?>

            <!-- STATUS BANNER -->
            <?php if ($is_custom_mode): ?>
                <div class="bg-sky-50 border border-sky-200 rounded-2xl p-5 mb-6 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="flex items-center gap-3.5">
                        <div class="w-12 h-12 rounded-2xl bg-sky-600 text-white flex items-center justify-center font-bold text-xl shadow-xs flex-shrink-0">
                            <i class="fas fa-calendar-day"></i>
                        </div>
                        <div>
                            <h3 class="font-bold text-sm text-sky-900">MODE RENTANG TANGGAL CUSTOM (DATA REAL-TIME)</h3>
                            <p class="text-xs text-sky-700 mt-0.5">
                                Menampilkan rekap langsung dari jadwal, jurnal mengajar, scan GPS, dan kontrol jam kosong untuk periode <b><?= htmlspecialchars($periode_label) ?></b> (<b><?= $jumlah_hari_rentang ?> hari</b>).
                            </p>
                        </div>
                    </div>
                    <span class="px-3 py-1 bg-sky-200 text-sky-900 text-[10px] font-black rounded-lg uppercase self-start md:self-center">Live Query</span>
                </div>
            <?php elseif ($laporan_header && $laporan_header['status'] === 'disetujui_yayasan'): ?>
                <div class="bg-emerald-50 border border-emerald-200 rounded-2xl p-5 mb-6 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="flex items-center gap-3.5">
                        <div class="w-12 h-12 rounded-2xl bg-emerald-600 text-white flex items-center justify-center font-bold text-xl shadow-xs flex-shrink-0">
                            <i class="fas fa-certificate"></i>
                        </div>
                        <div>
                            <div class="flex items-center gap-2">
                                <h3 class="font-bold text-sm text-emerald-900">LAPORAN TELAH DISAHKAN OLEH YAYASAN</h3>
                                <span class="px-2 py-0.5 bg-emerald-200 text-emerald-900 text-[10px] font-black rounded-md uppercase">Resmi ACC</span>
                            </div>
                            <p class="text-xs text-emerald-700 mt-0.5">
                                Periode Cut-Off: <b><?= date('d M Y', strtotime($start_date)) ?> s/d <?= date('d M Y', strtotime($end_date)) ?></b> • Tanggal Pengesahan: <b><?= date('d M Y H:i', strtotime($laporan_header['tanggal_review_yayasan'] ?? $laporan_header['updated_at'])) ?></b>
                            </p>
                            <?php if (!empty($laporan_header['catatan_yayasan'])): ?>
                                <p class="text-xs text-emerald-800 bg-emerald-100/70 rounded-xl p-2.5 mt-2 italic border border-emerald-200">
                                    <b>Catatan Yayasan:</b> "<?= htmlspecialchars($laporan_header['catatan_yayasan']) ?>"
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <button onclick="cetakLaporanYayasan()" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                            <i class="fas fa-print"></i> Cetak Dokumen Resmi
                        </button>
                    </div>
                </div>
            <?php elseif (!empty($validated_list) || ($laporan_header && $laporan_header['status'] === 'dikirim')): ?>
                <div class="bg-teal-50 border border-teal-200 rounded-2xl p-5 mb-6 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="flex items-center gap-3.5">
                        <div class="w-12 h-12 rounded-2xl bg-teal-600 text-white flex items-center justify-center font-bold text-xl shadow-xs flex-shrink-0">
                            <i class="fas fa-envelope-open-text"></i>
                        </div>
                        <div>
                            <h3 class="font-bold text-sm text-teal-900">LAPORAN KBM RESMI TELAH DIVALIDASI PIMPINAN / KEPALA SEKOLAH</h3>
                            <p class="text-xs text-teal-700 mt-0.5">
                                Periode Cut-Off: <b><?= date('d M Y', strtotime($start_date)) ?> s/d <?= date('d M Y', strtotime($end_date)) ?></b>
                            </p>
                            <?php if (!empty($validated_list)): ?>
                                <div class="flex flex-wrap gap-1.5 mt-2">
                                    <?php foreach ($validated_list as $vl): ?>
                                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-teal-100 text-teal-800 border border-teal-200">
                                            <i class="fas fa-check-circle"></i>
                                            <?= htmlspecialchars(ucfirst($vl['kategori'])) ?>: <?= htmlspecialchars($vl['validator_nama'] ?: $vl['validator_role']) ?> (<?= date('d M H:i', strtotime($vl['validated_at'])) ?>)
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <button onclick="bukaModalAccYayasan()" class="px-5 py-2.5 bg-teal-600 hover:bg-teal-700 text-white font-black rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                            <i class="fas fa-check-circle"></i> Sahkan & Setujui Laporan
                        </button>
                    </div>
                </div>
            <?php else: ?>
                <div class="bg-amber-50 border border-amber-200 rounded-2xl p-5 mb-6 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="flex items-center gap-3.5">
                        <div class="w-12 h-12 rounded-2xl bg-amber-500 text-white flex items-center justify-center font-bold text-xl shadow-xs flex-shrink-0">
                            <i class="fas fa-clock"></i>
                        </div>
                        <div>
                            <h3 class="font-bold text-sm text-amber-900">MENUNGGU VALIDASI KEPALA SEKOLAH / PIMPINAN</h3>
                            <p class="text-xs text-amber-700 mt-0.5">Laporan periode Cut-Off <b><?= date('d M Y', strtotime($start_date)) ?> s/d <?= date('d M Y', strtotime($end_date)) ?></b> belum divalidasi di menu Rekap Ajar. Data di bawah menampilkan pantauan live sementara.</p>
                        </div>
                    </div>
                    <span class="px-3 py-1 bg-amber-200 text-amber-900 text-[10px] font-black rounded-lg uppercase self-start md:self-center">Status: Draf</span>
                </div>
            <?php endif; ?>

            <!-- STATISTIC SUMMARY CARDS -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-4">
                    <span class="text-[11px] font-bold text-gray-400 uppercase tracking-wider block"><?= $uses_live_data ? 'Target Pertemuan' : 'Target Jam Terjadwal' ?></span>
                    <div class="text-2xl font-black text-gray-800 mt-1"><?= $total_jam_terjadwal ?> <span class="text-xs font-normal text-gray-400"><?= $uses_live_data ? 'Sesi' : 'JP' ?></span></div>
                    <span class="text-[10px] text-gray-400"><?= $uses_live_data ? '1 sesi/hari/kelas/mapel (mapel aktif)' : 'Total jam kurikulum' ?></span>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-4">
                    <span class="text-[11px] font-bold text-gray-400 uppercase tracking-wider block"><?= $uses_live_data ? 'Realisasi Jurnal Ajar' : 'Realisasi Sistem GPS' ?></span>
                    <div class="text-2xl font-black text-teal-600 mt-1"><?= $total_jam_sistem ?> <span class="text-xs font-normal text-gray-400"><?= $uses_live_data ? 'Sesi' : 'JP' ?></span></div>
                    <span class="text-[10px] text-gray-400"><?= $uses_live_data ? 'Total scan GPS guru: ' . $total_scan_gps_custom . 'x' : 'Data mentah absensi tutor' ?></span>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-4">
                    <span class="text-[11px] font-bold text-gray-400 uppercase tracking-wider block"><?= $uses_live_data ? 'Inval / Jam Kosong' : 'Penyesuaian Kepsek' ?></span>
                    <div class="text-2xl font-black <?= $total_jam_penyesuaian >= 0 ? 'text-indigo-600' : 'text-rose-600' ?> mt-1">
                        <?= ($total_jam_penyesuaian > 0 ? '+' : '') . $total_jam_penyesuaian ?> <span class="text-xs font-normal text-gray-400">JP</span>
                    </div>
                    <span class="text-[10px] text-gray-400"><?= $uses_live_data ? 'Selisih guru pengganti vs kosong' : 'Adjustment berita acara' ?></span>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-4">
                    <span class="text-[11px] font-bold text-gray-400 uppercase tracking-wider block">Tingkat Keaktifan KBM</span>
                    <div class="text-2xl font-black <?= $overall_persen >= 90 ? 'text-emerald-600' : 'text-amber-600' ?> mt-1">
                        <?= $overall_persen ?>%
                    </div>
                    <span class="text-[10px] text-gray-400">Total Final: <b><?= $total_jam_final ?> JP</b></span>
                </div>
            </div>

            <!-- TABLE REKAP DATA -->
            <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-6 mb-6">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4 pb-3 border-b border-gray-100">
                    <div>
                        <h2 class="font-bold text-gray-800 text-sm flex items-center gap-2">
                            <i class="fas fa-list-check text-teal-600"></i>
                            <span>Tabel Rekapitulasi Mengajar & Pertemuan KBM</span>
                        </h2>
                        <p class="text-[11px] text-gray-400">Periode: <b><?= htmlspecialchars($periode_label) ?></b></p>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="relative">
                            <i class="fas fa-search text-gray-400 text-xs absolute left-3 top-1/2 -translate-y-1/2"></i>
                            <input type="text" id="filter-rekap-table" oninput="filterTabelRekap()" placeholder="Cari guru / mapel / kelas..." class="pl-8 pr-3 py-1.5 bg-gray-50 border border-gray-200 rounded-xl text-xs text-gray-700 focus:outline-none focus:ring-2 focus:ring-teal-500 w-48 sm:w-56">
                        </div>
                        <button onclick="cetakLaporanYayasan()" class="px-3.5 py-1.5 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl text-xs transition flex items-center gap-1">
                            <i class="fas fa-print"></i> Cetak Rekap
                        </button>
                    </div>
                </div>

                <?php if (empty($rekap_data)): ?>
                    <div class="py-12 text-center text-gray-400">
                        <i class="fas fa-calendar-xmark text-4xl mb-2 text-gray-300"></i>
                        <p class="text-xs">Belum ada rincian data KBM yang tersimpan pada periode ini.</p>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse text-xs">
                            <thead>
                                <tr class="border-b text-[10px] font-bold text-gray-400 uppercase tracking-wider bg-gray-50/50">
                                    <th class="px-3 py-3">No</th>
                                    <th class="px-4 py-3">Nama Tutor / Guru</th>
                                    <th class="px-4 py-3">Mapel & Kelas Diampu</th>
                                    <th class="px-3 py-3 text-center"><?= $uses_live_data ? 'Target (Sesi)' : 'Target (JP)' ?></th>
                                    <th class="px-3 py-3 text-center bg-teal-50/50 text-teal-800"><?= $uses_live_data ? 'Terlaksana (Sesi)' : 'Sistem (GPS)' ?></th>
                                    <th class="px-3 py-3 text-center bg-indigo-50/50 text-indigo-800"><?= $uses_live_data ? 'Inval / Kosong' : 'Penyesuaian' ?></th>
                                    <th class="px-3 py-3 text-center bg-emerald-50/50 text-emerald-800"><?= $uses_live_data ? 'Final (Sesi)' : 'Final (JP)' ?></th>
                                    <th class="px-3 py-3 text-center">Kehadiran</th>
                                    <th class="px-3 py-3 text-center no-print">Rincian</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $no = 1;
                                foreach ($rekap_per_guru as $g_idx => $g): 
                                ?>
                                    <tr class="border-b hover:bg-gray-50/50 rekap-row">
                                        <td class="px-3 py-3 text-gray-400 font-bold"><?= $no++ ?></td>
                                        <td class="px-4 py-3 font-bold text-gray-800 whitespace-nowrap"><?= htmlspecialchars($g['nama_tutor']) ?></td>
                                        <td class="px-4 py-3 text-gray-600">
                                            <span class="font-semibold text-teal-800"><?= htmlspecialchars($g['ringkasan_mapel'] ?: '-') ?></span>
                                        </td>
                                        <td class="px-3 py-3 text-center font-semibold text-gray-600"><?= (int)$g['jam_terjadwal'] ?> JP</td>
                                        <td class="px-3 py-3 text-center font-bold text-teal-700 bg-teal-50/30">
                                            <div><?= (int)$g['jam_sistem'] ?> Sesi</div>
                                            <?php if ($uses_live_data): ?>
                                                <div class="text-[10px] font-semibold <?= ($g['scan_gps'] ?? 0) > 0 ? 'text-sky-600' : 'text-gray-400' ?>">
                                                    Scan GPS: <?= (int)($g['scan_gps'] ?? 0) ?>x
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-3 py-3 text-center font-bold bg-indigo-50/30 <?= $g['jam_penyesuaian'] >= 0 ? 'text-indigo-600' : 'text-rose-600' ?>">
                                            <?= ($g['jam_penyesuaian'] > 0 ? '+' : '') . (int)$g['jam_penyesuaian'] ?>
                                        </td>
                                        <td class="px-3 py-3 text-center font-black text-emerald-700 bg-emerald-50/30"><?= (int)$g['jam_final'] ?> JP</td>
                                        <td class="px-3 py-3 text-center">
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $g['persen_kehadiran'] >= 90 ? 'bg-emerald-100 text-emerald-800' : ($g['persen_kehadiran'] >= 70 ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800') ?>">
                                                <?= $g['persen_kehadiran'] ?>%
                                            </span>
                                        </td>
                                        <td class="px-3 py-3 text-center no-print">
                                            <button type="button" onclick="bukaDetailGuru('<?= htmlspecialchars($g_idx, ENT_QUOTES) ?>')" class="px-2.5 py-1 bg-gray-100 hover:bg-teal-50 text-gray-700 hover:text-teal-700 font-bold rounded-lg text-[11px] border border-gray-200 transition inline-flex items-center gap-1 cursor-pointer">
                                                <i class="fas fa-list-ul text-[10px]"></i> Detail (<?= count($g['details']) ?>)
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- CATATAN DARI KEPALA SEKOLAH -->
                    <?php if (!empty($laporan_header['catatan_umum_kepsek'])): ?>
                        <div class="mt-6 p-4 bg-slate-50 border border-slate-200 rounded-2xl">
                            <h4 class="font-bold text-xs text-slate-800 mb-1 flex items-center gap-1.5">
                                <i class="fas fa-comment-dots text-indigo-600"></i> Catatan & Rekomendasi Kepala Sekolah:
                            </h4>
                            <p class="text-xs text-slate-600 italic leading-relaxed whitespace-pre-wrap">"<?= htmlspecialchars($laporan_header['catatan_umum_kepsek']) ?>"</p>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <!-- MODAL PENGESAHAN YAYASAN -->
    <div id="modal-acc-yayasan" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl max-w-lg w-full p-6 animate-in fade-in zoom-in duration-150">
            <div class="flex items-center justify-between pb-3 border-b border-gray-100 mb-3">
                <h3 class="font-bold text-gray-900 text-sm flex items-center gap-2">
                    <i class="fas fa-stamp text-teal-600"></i>
                    <span>Pengesahan Laporan KBM (Yayasan)</span>
                </h3>
                <button onclick="tutupModalAccYayasan()" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
            </div>
            
            <div class="space-y-3">
                <p class="text-xs text-gray-600">
                    Dengan menyetujui laporan ini, Yayasan mengesahkan bahwa data kehadiran KBM bulan <b><?= date('F Y', strtotime($start_date)) ?></b> telah diverifikasi dan siap dijadikan rujukan operasional serta penggajian.
                </p>
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Catatan / Arahan dari Ketua Yayasan (Opsional)</label>
                    <textarea id="catatan-yayasan-inp" rows="3" class="w-full px-3 py-2 border border-gray-200 rounded-xl text-xs focus:ring-2 focus:ring-teal-500" placeholder="Tuliskan arahan atau apresiasi untuk tim sekolah..."></textarea>
                </div>
            </div>

            <div class="mt-5 flex items-center justify-between pt-3 border-t border-gray-100">
                <button onclick="kembalikanDraf()" class="px-3 py-2 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold rounded-xl text-xs transition border border-rose-200">
                    <i class="fas fa-undo mr-1"></i> Minta Revisi Kepsek
                </button>
                <button onclick="submitAccYayasan()" class="px-5 py-2 bg-teal-600 hover:bg-teal-700 text-white font-black rounded-xl text-xs transition shadow-sm flex items-center gap-1.5">
                    <i class="fas fa-check-double"></i> Sahkan Laporan Resmi
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL DETAIL PER GURU (RINCIAN MAPEL & KELAS) -->
    <div id="modal-detail-guru" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl max-w-2xl w-full max-h-[85vh] flex flex-col p-6">
            <div class="flex items-center justify-between pb-3 border-b border-gray-100 mb-4 flex-shrink-0">
                <div>
                    <h3 class="font-bold text-gray-900 text-sm" id="detail-guru-nama">Rincian Mengajar Guru</h3>
                    <p class="text-[11px] text-gray-500" id="detail-guru-periode">Periode: <?= htmlspecialchars($periode_label) ?></p>
                </div>
                <button type="button" onclick="tutupDetailGuru()" class="text-gray-400 hover:text-gray-600 text-xl font-bold">&times;</button>
            </div>
            <div class="overflow-y-auto flex-1">
                <table class="w-full text-left border-collapse text-xs">
                    <thead>
                        <tr class="border-b text-[10px] font-bold text-gray-400 uppercase bg-gray-50">
                            <th class="px-3 py-2">Mapel</th>
                            <th class="px-3 py-2">Kelas</th>
                            <th class="px-3 py-2 text-center">Target</th>
                            <th class="px-3 py-2 text-center">Terlaksana</th>
                            <th class="px-3 py-2 text-center">Final</th>
                            <th class="px-3 py-2">Catatan</th>
                        </tr>
                    </thead>
                    <tbody id="detail-guru-tbody"></tbody>
                </table>
            </div>
            <div class="pt-4 border-t border-gray-100 flex justify-end mt-4 flex-shrink-0">
                <button type="button" onclick="tutupDetailGuru()" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl text-xs">Tutup</button>
            </div>
        </div>
    </div>

    <script>
        const rekapPerGuruMap = <?= json_encode($rekap_per_guru, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '{}' ?>;

        function bukaDetailGuru(gKey) {
            const g = rekapPerGuruMap[gKey];
            if (!g) return;
            document.getElementById('detail-guru-nama').innerText = 'Rincian Mengajar: ' + g.nama_tutor;
            const tbody = document.getElementById('detail-guru-tbody');
            tbody.innerHTML = '';
            (g.details || []).forEach(d => {
                const tr = document.createElement('tr');
                tr.className = 'border-b hover:bg-gray-50';
                tr.innerHTML = `
                    <td class="px-3 py-2 font-bold text-teal-700">${escapeHtml(d.mapel_nama || '-')}</td>
                    <td class="px-3 py-2 text-gray-600">${escapeHtml(d.kelas_nama || '-')}</td>
                    <td class="px-3 py-2 text-center font-semibold">${parseInt(d.jam_terjadwal || 0, 10)} JP</td>
                    <td class="px-3 py-2 text-center font-bold text-teal-700">${parseInt(d.jam_sistem || 0, 10)} JP</td>
                    <td class="px-3 py-2 text-center font-black text-emerald-700">${parseInt(d.jam_final || 0, 10)} JP</td>
                    <td class="px-3 py-2 text-[11px] text-gray-500 italic">${escapeHtml(d.alasan_penyesuaian || '-')}</td>
                `;
                tbody.appendChild(tr);
            });
            document.getElementById('modal-detail-guru').classList.remove('hidden');
        }

        function tutupDetailGuru() {
            document.getElementById('modal-detail-guru').classList.add('hidden');
        }

        function escapeHtml(str) {
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        document.getElementById('open-sidebar-yayasan2').addEventListener('click', () => {
            const sidebar = document.getElementById('sidebar-yayasan2');
            const overlay = document.getElementById('sidebar-overlay-yayasan2');
            if(sidebar) sidebar.classList.toggle('hidden');
            if(overlay) overlay.classList.toggle('hidden');
        });

        function bukaModalAccYayasan() {
            document.getElementById('modal-acc-yayasan').classList.remove('hidden');
        }

        function tutupModalAccYayasan() {
            document.getElementById('modal-acc-yayasan').classList.add('hidden');
        }

        function submitAccYayasan() {
            const catatan = document.getElementById('catatan-yayasan-inp').value.trim();
            const formData = new FormData();
            formData.append('action', 'approve_yayasan');
            formData.append('periode', '<?= $selected_period ?>');
            formData.append('catatan_yayasan', catatan);

            Swal.fire({ title: 'Mengesahkan Laporan...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

            fetch('rekap-kbm-yayasan.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(res => {
                    if (res.status === 'success') {
                        Swal.fire({ icon: 'success', title: 'Berhasil Disahkan!', text: res.message, confirmButtonColor: '#0d9488' })
                            .then(() => window.location.reload());
                    } else {
                        Swal.fire({ icon: 'error', title: 'Gagal', text: res.message });
                    }
                })
                .catch(err => Swal.fire({ icon: 'error', title: 'Error', text: err.message }));
        }

        function kembalikanDraf() {
            const catatan = document.getElementById('catatan-yayasan-inp').value.trim();
            if (!catatan) {
                Swal.fire({ icon: 'warning', title: 'Catatan Wajib', text: 'Mohon tulis alasan / poin yang perlu direvisi oleh Kepala Sekolah!' });
                return;
            }

            const formData = new FormData();
            formData.append('action', 'kembalikan_draf');
            formData.append('periode', '<?= $selected_period ?>');
            formData.append('catatan_yayasan', catatan);

            Swal.fire({ title: 'Mengembalikan Laporan...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

            fetch('rekap-kbm-yayasan.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(res => {
                    if (res.status === 'success') {
                        Swal.fire({ icon: 'success', title: 'Dikembalikan ke Draf', text: res.message, confirmButtonColor: '#f59e0b' })
                            .then(() => window.location.reload());
                    } else {
                        Swal.fire({ icon: 'error', title: 'Gagal', text: res.message });
                    }
                })
                .catch(err => Swal.fire({ icon: 'error', title: 'Error', text: err.message }));
        }

        function cetakLaporanYayasan() {
            window.print();
        }

        function filterTabelRekap() {
            const q = (document.getElementById('filter-rekap-table')?.value || '').toLowerCase().trim();
            document.querySelectorAll('.rekap-row').forEach(row => {
                const text = row.textContent.toLowerCase();
                row.style.display = text.includes(q) ? '' : 'none';
            });
        }
    </script>
</body>
</html>
