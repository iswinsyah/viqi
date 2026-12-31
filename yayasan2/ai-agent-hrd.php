<?php
require_once '../koneksi.php';
require_once __DIR__ . '/../includes/services/AttendanceService.php';
session_start();

$active_menu = 'ai_agent_hrd';

// Migration self-healing tabel SP-1
@$conn->query("CREATE TABLE IF NOT EXISTS surat_peringatan_pegawai (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ustadz_id INT NOT NULL,
    jenis_sp VARCHAR(20) DEFAULT 'SP-1',
    alasan TEXT NOT NULL,
    jumlah_alpa INT DEFAULT 3,
    semester VARCHAR(30) NOT NULL,
    tanggal_terbit DATE NOT NULL,
    status VARCHAR(20) DEFAULT 'Aktif',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY (ustadz_id),
    KEY (semester)
)");

// Jalankan pemutihan alpa fiktif masa lalu & sinkronisasi hari libur Kalender Akademik
AttendanceService::cleanupInvalidAlpa($conn);

// Self-healing: Sinkronisasikan Alpa dari perizinan yang disetujui sebagian / ditolak ke absensi_pegawai
$res_past_rejections = $conn->query("SELECT * FROM kepegawaian_perizinan WHERE status IN ('Disetujui Sebagian', 'Ditolak')");
if ($res_past_rejections) {
    while ($p_rej = $res_past_rejections->fetch_assoc()) {
        $p_emp = (int) $p_rej['ustadz_id'];
        $p_m = $p_rej['tanggal_mulai'];
        $p_s = $p_rej['tanggal_selesai'];
        $p_app_m = $p_rej['tanggal_disetujui_mulai'];
        $p_app_s = $p_rej['tanggal_disetujui_selesai'];
        $p_st = $p_rej['status'];

        $b_date = new DateTime(date('Y-m-d', strtotime($p_m)));
        $e_date = new DateTime(date('Y-m-d', strtotime($p_s)));
        $e_date->modify('+1 day');
        $period = new DatePeriod($b_date, new DateInterval('P1D'), $e_date);

        foreach ($period as $dt) {
            $check_tgl = $dt->format('Y-m-d');
            if ($check_tgl <= date('Y-m-d')) {
                $is_approved_day = false;
                if ($p_st === 'Disetujui Sebagian' && !empty($p_app_m) && !empty($p_app_s)) {
                    if (strtotime($check_tgl) >= strtotime($p_app_m) && strtotime($check_tgl) <= strtotime($p_app_s)) {
                        $is_approved_day = true;
                    }
                }

                if (!$is_approved_day) {
                    $chk_abs = $conn->query("SELECT id FROM absensi_pegawai WHERE ustadz_id = $p_emp AND DATE(waktu_absen) = '$check_tgl' AND jenis_absen IN ('Pegawai', 'Harian', 'Mengajar', 'Dinas Luar', 'Rapat')");
                    if ($chk_abs && $chk_abs->num_rows == 0) {
                        $w_abs = $check_tgl . " 08:00:00";
                        $conn->query("INSERT INTO absensi_pegawai (ustadz_id, waktu_absen, jenis_absen, status_kehadiran, keterangan) VALUES ($p_emp, '$w_abs', 'Pegawai', 'Alpa', 'Alpa (Izin Tidak Disetujui / Ditolak Atasan)')");
                    }
                }
            }
        }
    }
}

// Ambil batas SP dari pengaturan_kebijakan_pegawai
$conn->query("CREATE TABLE IF NOT EXISTS pengaturan_kebijakan_pegawai (
    id INT PRIMARY KEY DEFAULT 1,
    kuota_cuti_tahunan INT NOT NULL DEFAULT 12,
    batas_alpa_sp1 INT NOT NULL DEFAULT 3,
    batas_alpa_sp2 INT NOT NULL DEFAULT 6,
    batas_alpa_sp3 INT NOT NULL DEFAULT 9,
    jam_masuk_standar TIME NOT NULL DEFAULT '07:00:00',
    jam_pulang_standar TIME NOT NULL DEFAULT '13:00:00',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");
$batas_alpa_sp1 = 3;
$res_sp_cfg = $conn->query("SELECT batas_alpa_sp1 FROM pengaturan_kebijakan_pegawai WHERE id = 1 LIMIT 1");
if ($res_sp_cfg && $res_sp_cfg->num_rows > 0) {
    $batas_alpa_sp1 = max(1, (int)$res_sp_cfg->fetch_assoc()['batas_alpa_sp1']);
}

// Handler terbit SP manual (SP-1 / SP-2 / SP-3 untuk pelanggaran tata tertib umum)
$sp_manual_msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['terbitkan_sp_manual'])) {
    $sp_uid = (int)($_POST['sp_ustadz_id'] ?? 0);
    $sp_jenis = in_array($_POST['sp_jenis'] ?? '', ['SP-1', 'SP-2', 'SP-3'], true) ? $_POST['sp_jenis'] : 'SP-1';
    $sp_alasan = trim($_POST['sp_alasan'] ?? '');
    $sp_sem = $conn->real_escape_string($_POST['sp_semester'] ?? '');
    if ($sp_uid > 0 && $sp_alasan !== '' && $sp_sem !== '') {
        $alasan_esc = $conn->real_escape_string($sp_alasan);
        $conn->query("INSERT INTO surat_peringatan_pegawai (ustadz_id, jenis_sp, alasan, jumlah_alpa, semester, tanggal_terbit, status)
                      VALUES ($sp_uid, '$sp_jenis', '$alasan_esc', 0, '$sp_sem', CURRENT_DATE(), 'Aktif')");
        $sp_manual_msg = "$sp_jenis berhasil diterbitkan.";
    }
}

// Filter Mode (Bulanan Cut-Off vs Custom Rentang Tanggal)
$filter_mode = ($_GET['mode'] ?? '') === 'custom' ? 'custom' : 'bulanan';
if (isset($_GET['start_date']) || isset($_GET['end_date'])) {
    $filter_mode = 'custom';
}
$is_custom_mode = ($filter_mode === 'custom');

$selected_month = isset($_GET['bulan']) ? (int) $_GET['bulan'] : (int) date('m');
$selected_year = isset($_GET['tahun']) ? (int) $_GET['tahun'] : (int) date('Y');
$selected_staf_id = isset($_GET['staf_id']) ? (int) $_GET['staf_id'] : 0; // 0 = Semua Pegawai

// Formula Cut Off & Semester via AttendanceService (Single Source of Truth)
$cutoffInfo = AttendanceService::getCutoffRange($selected_month, $selected_year);
if ($is_custom_mode) {
    $raw_start = $_GET['start_date'] ?? $cutoffInfo['start_date'];
    $raw_end   = $_GET['end_date'] ?? date('Y-m-d');
    $start_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_start) ? $raw_start : $cutoffInfo['start_date'];
    $end_date   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_end) ? $raw_end : date('Y-m-d');
    if (strtotime($start_date) > strtotime($end_date)) {
        $tmp_d = $start_date;
        $start_date = $end_date;
        $end_date = $tmp_d;
    }
} else {
    $start_date = $cutoffInfo['start_date'];
    $end_date = $cutoffInfo['end_date'];
}
$jumlah_hari_rentang = max(1, (int)floor((strtotime($end_date) - strtotime($start_date)) / 86400) + 1);

$semInfo = AttendanceService::getCurrentSemester($selected_month, $selected_year);
$semester_str = $semInfo['semester_str'];
$start_sem_date = $semInfo['start_date'];
$end_sem_date = $semInfo['end_date'];

// Ambil list staf dari database
$res_staf = $conn->query("SELECT id, nama, role, status_pegawai FROM akun_ustadz ORDER BY nama ASC");
$staf_list = [];
if ($res_staf) {
    while ($r = $res_staf->fetch_assoc()) {
        $staf_list[] = $r;
    }
}

// Nama Bulan Indonesia
$nama_bulan = [
    1 => 'Januari',
    2 => 'Februari',
    3 => 'Maret',
    4 => 'April',
    5 => 'Mei',
    6 => 'Juni',
    7 => 'Juli',
    8 => 'Agustus',
    9 => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Desember'
];

// Query Data Pegawai
$sql_where_staf = $selected_staf_id > 0 ? "WHERE id = $selected_staf_id" : "";
$res_pegawai_data = $conn->query("SELECT id, nama, role, status_pegawai, whatsapp FROM akun_ustadz $sql_where_staf ORDER BY nama ASC");

$pegawai_summary = [];
$sp1_list_all = [];

if ($res_pegawai_data) {
    while ($p = $res_pegawai_data->fetch_assoc()) {
        $p_id = (int) $p['id'];
        // --- A. ANALISIS JAM PELAJARAN (JP) ---
        $q_jurnal = $conn->query("SELECT j.*, m.kategori_mapel 
                                  FROM jurnal_mengajar j 
                                  LEFT JOIN master_mapel m ON j.mata_pelajaran = m.nama_mapel 
                                  WHERE j.ustadz_id = $p_id 
                                  AND j.tanggal BETWEEN '$start_date' AND '$end_date'");

        $jp_diniyah_terlaksana = 0;
        $jp_diknas_terlaksana = 0;
        if ($q_jurnal) {
            while ($jr = $q_jurnal->fetch_assoc()) {
                if (($jr['kategori_mapel'] ?? '') === 'Diknas') {
                    $jp_diknas_terlaksana++;
                } else {
                    $jp_diniyah_terlaksana++;
                }
            }
        }

        $q_jadwal = $conn->query("SELECT COUNT(*) as total_jp FROM jadwal_pelajaran WHERE ustadz_id = $p_id");
        $jp_terjadwal_mingguan = $q_jadwal ? (int) ($q_jadwal->fetch_assoc()['total_jp'] ?? 0) : 0;
        $jp_total_target = $is_custom_mode
            ? (int) round($jp_terjadwal_mingguan * ($jumlah_hari_rentang / 7))
            : ($jp_terjadwal_mingguan * 4);

        $jp_terlaksana = $jp_diniyah_terlaksana + $jp_diknas_terlaksana;
        $jp_kosong = max(0, $jp_total_target - $jp_terlaksana);

        // Auto-detect missing check-in (Alpa Tanpa Keterangan) for daily workers
        // Catatan: Pimpinan (Kepsek / Kepala Ma'had) tidak dimasukkan ke auto-alpa otomatis robot
        $u_roles = explode(',', $p['role'] ?? '');
        $u_roles_trimmed = array_map('trim', $u_roles);
        $eligible_roles = ['sekretaris_sekolah', 'bendahara_sekolah', 'admin_sekolah', 'kepala_asrama', 'musyrif'];
        $is_daily_worker = !empty(array_intersect($eligible_roles, $u_roles_trimmed));

        if ($is_daily_worker) {
            // Batasi hanya sejak tanggal resmi berlakunya sistem absensi baru (27 Nov 2026)
            $policy_start = '2026-11-27';
            $start_date_str = max($start_date, $policy_start);
            $end_date_str = $end_date;
            if (strtotime($end_date_str) > time()) {
                $end_date_str = date('Y-m-d');
            }

            if (strtotime($start_date_str) <= strtotime($end_date_str)) {
                $b_d = new DateTime($start_date_str);
                $e_d = new DateTime($end_date_str);
                $e_d->modify('+1 day');
                $p_days = new DatePeriod($b_d, new DateInterval('P1D'), $e_d);

                foreach ($p_days as $date_obj) {
                    $tgl_check = $date_obj->format('Y-m-d');

                    // Skip jika hari libur Kalender Akademik atau hari Ahad
                    if (AttendanceService::isHoliday($conn, $tgl_check)) {
                        continue;
                    }

                    // Check if there is any attendance record (Pegawai, Harian, Mengajar, Rapat) on this day
                    $chk_exist = $conn->query("SELECT id FROM absensi_pegawai 
                                               WHERE ustadz_id = $p_id 
                                                 AND DATE(waktu_absen) = '$tgl_check'");
                    if ($chk_exist && $chk_exist->num_rows === 0) {
                        // Insert Alpa record
                        $w_abs_alpa = $tgl_check . " 08:00:00";
                        $conn->query("INSERT INTO absensi_pegawai (ustadz_id, waktu_absen, jenis_absen, status_kehadiran, keterangan) 
                                      VALUES ($p_id, '$w_abs_alpa', 'Pegawai', 'Alpa', 'Alpa (Tanpa Keterangan)')");
                    }
                }
            }
        }

        // --- B. ANALISIS ABSENSI BULAN INI ---
        $q_absen = $conn->query("SELECT * FROM absensi_pegawai 
                                 WHERE ustadz_id = $p_id 
                                 AND DATE(waktu_absen) BETWEEN '$start_date' AND '$end_date'");

        $total_absen = 0;
        $hadir_tepat = 0;
        $hadir_terlambat = 0;
        $izin = 0;
        $sakit = 0;
        $alpa = 0;
        $array_menit_terlambat = [];

        $absen_per_hari = [];
        if ($q_absen) {
            while ($ab = $q_absen->fetch_assoc()) {
                $tgl = date('Y-m-d', strtotime($ab['waktu_absen']));
                if (!isset($absen_per_hari[$tgl])) {
                    $absen_per_hari[$tgl] = [];
                }
                $absen_per_hari[$tgl][] = $ab;
            }
        }

        if (!empty($absen_per_hari)) {
            foreach ($absen_per_hari as $tgl => $rows) {
                // Tentukan record utama untuk hari ini (utamakan check-in 'Masuk')
                $primary = $rows[0];
                foreach ($rows as $r) {
                    if (($r['status_kehadiran'] ?? '') === 'Masuk') {
                        $primary = $r;
                        break;
                    }
                }

                $st_kehadiran = $primary['status_kehadiran'] ?? '';
                $ket = $primary['keterangan'] ?? '';

                if ($st_kehadiran === 'Alpa' || strpos($st_kehadiran, 'Alpa') !== false) {
                    $alpa++;
                } elseif ($st_kehadiran === 'Izin' || strpos($st_kehadiran, 'Izin') !== false) {
                    $izin++;
                } elseif ($st_kehadiran === 'Sakit' || strpos($st_kehadiran, 'Sakit') !== false) {
                    $sakit++;
                } elseif (strpos($ket, 'Alpa') !== false || strpos($ket, 'Tanpa Keterangan') !== false) {
                    $alpa++;
                } elseif (strpos($ket, 'Izin') !== false) {
                    if (strpos($ket, 'Ditolak') === false && strpos($ket, 'Tidak Disetujui') === false) {
                        $izin++;
                    } else {
                        $alpa++;
                    }
                } elseif (strpos($ket, 'Sakit') !== false) {
                    $sakit++;
                } elseif (strpos($ket, 'Terlambat') !== false) {
                    $hadir_terlambat++;
                    $total_absen++;
                    if (preg_match('/Terlambat:\s*(\d+)\s*menit/i', $ket, $matches)) {
                        $array_menit_terlambat[] = (int) $matches[1];
                    } else {
                        $array_menit_terlambat[] = 15;
                    }
                } else {
                    $hadir_tepat++;
                    $total_absen++;
                }
            }
        }

        $avg_terlambat = !empty($array_menit_terlambat) ? round(array_sum($array_menit_terlambat) / count($array_menit_terlambat)) : 0;
        $max_terlambat = !empty($array_menit_terlambat) ? max($array_menit_terlambat) : 0;

        // --- C. ANALISIS ATURAN SP-1 (ALPA 3 HARI DALAM 1 SEMESTER) ---
        $q_alpa_sem = $conn->query("SELECT COUNT(DISTINCT DATE(waktu_absen)) as total_alpa 
                                    FROM absensi_pegawai 
                                    WHERE ustadz_id = $p_id 
                                    AND DATE(waktu_absen) BETWEEN '$start_sem_date' AND '$end_sem_date' 
                                    AND (status_kehadiran = 'Alpa' OR keterangan LIKE '%Alpa%' OR keterangan LIKE '%Tanpa Keterangan%')");
        $alpa_semester = $q_alpa_sem ? (int) ($q_alpa_sem->fetch_assoc()['total_alpa'] ?? 0) : 0;

        // Auto check & terbitkan SP-1 jika alpa semester >= batas kebijakan
        if ($alpa_semester >= $batas_alpa_sp1) {
            $q_check_sp = $conn->query("SELECT * FROM surat_peringatan_pegawai WHERE ustadz_id = $p_id AND semester = '$semester_str' AND jenis_sp = 'SP-1' LIMIT 1");
            if ($q_check_sp && $q_check_sp->num_rows == 0) {
                $alasan_msg = "Terdeteksi tidak masuk kerja tanpa izin (Alpa) sebanyak $alpa_semester hari dalam semester $semester_str";
                $conn->query("INSERT INTO surat_peringatan_pegawai (ustadz_id, jenis_sp, alasan, jumlah_alpa, semester, tanggal_terbit, status) 
                              VALUES ($p_id, 'SP-1', '" . $conn->real_escape_string($alasan_msg) . "', $alpa_semester, '$semester_str', CURRENT_DATE(), 'Aktif')");
            }
        }

        // Ambil data SP-1, SP-2, atau BLOKIR ustadz jika ada
        $q_sp_cur = $conn->query("SELECT * FROM surat_peringatan_pegawai WHERE ustadz_id = $p_id AND semester = '$semester_str' ORDER BY id DESC LIMIT 1");
        $sp1_data = ($q_sp_cur && $q_sp_cur->num_rows > 0) ? $q_sp_cur->fetch_assoc() : null;

        $pegawai_summary[] = [
            'id' => $p['id'],
            'nama' => $p['nama'],
            'role' => $p['role'],
            'status_pegawai' => $p['status_pegawai'] ?? 'Pengabdian',
            'jp_diniyah' => $jp_diniyah_terlaksana,
            'jp_diknas' => $jp_diknas_terlaksana,
            'jp_terlaksana' => $jp_terlaksana,
            'jp_total' => $jp_total_target,
            'jp_kosong' => $jp_kosong,
            'total_absen' => $total_absen,
            'hadir_tepat' => $hadir_tepat,
            'hadir_terlambat' => $hadir_terlambat,
            'avg_terlambat' => $avg_terlambat,
            'max_terlambat' => $max_terlambat,
            'izin' => $izin,
            'sakit' => $sakit,
            'alpa' => $alpa,
            'alpa_semester' => $alpa_semester,
            'sp1_data' => $sp1_data
        ];
    }
}

// Ambil seluruh rekor Surat Peringatan & Blokir di semester ini
$q_sp_all = $conn->query("SELECT sp.*, u.nama, u.role, u.status_pegawai 
                          FROM surat_peringatan_pegawai sp 
                          JOIN akun_ustadz u ON sp.ustadz_id = u.id 
                          WHERE sp.semester = '$semester_str' 
                          ORDER BY sp.id DESC");
$sp1_list_all = [];
if ($q_sp_all) {
    while ($sp_r = $q_sp_all->fetch_assoc()) {
        $sp1_list_all[] = $sp_r;
    }
}

// Statistik Global Ringkasan
$tot_pegawai = count($pegawai_summary);
$tot_jp_terlaksana = array_sum(array_column($pegawai_summary, 'jp_terlaksana'));
$tot_hadir_tepat = array_sum(array_column($pegawai_summary, 'hadir_tepat'));
$tot_terlambat = array_sum(array_column($pegawai_summary, 'hadir_terlambat'));
$tot_sp1_aktif = count($sp1_list_all);
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI Agent HRD | Panel Yayasan</title>
    <?php require_once __DIR__ . '/../includes/ui-head.php'; ?>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap"
        rel="stylesheet">
    <style>
        body {
            font-family: 'Outfit', sans-serif;
        }
    </style>
</head>

<body class="bg-slate-50 font-sans antialiased text-slate-800 flex h-screen overflow-hidden">

    <?php include 'sidebar.php'; ?>

    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <!-- TOP HEADER -->
        <header
            class="h-16 bg-white border-b border-slate-200 flex items-center justify-between px-6 z-10 flex-shrink-0 shadow-sm">
            <div class="flex items-center">
                <button id="open-sidebar-yayasan2" class="text-slate-500 hover:text-slate-700 md:hidden mr-4">
                    <i class="fas fa-bars text-xl"></i>
                </button>
                <h2 class="font-bold text-slate-800 text-sm sm:text-base flex items-center gap-2">
                    <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse"></span>
                    Panel Eksekutif Yayasan — AI Agent HRD
                </h2>
            </div>
            <div class="flex items-center gap-3">
                <a href="monitoring-harian.php" class="text-xs font-bold px-3 py-1.5 bg-[#0b8478] hover:bg-teal-700 text-white rounded-xl shadow-xs transition inline-flex items-center gap-1.5">
                    <i class="fas fa-desktop"></i> Monitoring Hari Ini
                </a>
                <span
                    class="text-xs font-semibold px-3 py-1 bg-amber-50 text-amber-800 rounded-full border border-amber-200/60 hidden sm:inline-flex items-center gap-1.5">
                    <i class="fas fa-robot text-amber-600"></i> Auto-Pilot HRD & Monitoring SP-1
                </span>
            </div>
        </header>

        <!-- MAIN CONTENT -->
        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-slate-50/50 p-6 md:p-8 space-y-8">

            <!-- HEADER BANNER & FILTER -->
            <div
                class="bg-gradient-to-r from-slate-900 via-amber-950 to-slate-900 rounded-2xl p-6 md:p-8 text-white shadow-xl relative overflow-hidden">
                <div
                    class="absolute right-0 top-0 -mr-16 -mt-16 w-64 h-64 bg-amber-500/10 rounded-full blur-3xl pointer-events-none">
                </div>

                <div class="flex flex-col md:flex-row md:items-center justify-between gap-6 relative z-10">
                    <div>
                        <div
                            class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-amber-500/20 text-amber-300 text-xs font-bold mb-3 border border-amber-500/30 backdrop-blur-md flex-wrap">
                            <span><i class="fas fa-microchip"></i> Sistem Pengawasan SDM (Semester:
                                <?= $semester_str ?>)</span>
                            <span
                                class="bg-amber-400/20 text-amber-200 px-2.5 py-0.5 rounded-full border border-amber-400/30 font-mono text-[10px]">
                                <i class="fas fa-calendar-check mr-1"></i><?= $is_custom_mode ? 'Custom:' : 'Cut Off:' ?>
                                <?= date('d M Y', strtotime($start_date)) ?> s/d
                                <?= date('d M Y', strtotime($end_date)) ?>
                            </span>
                        </div>
                        <h1
                            class="text-2xl md:text-3xl font-extrabold text-white tracking-tight flex items-center gap-3">
                            AI Agent HRD Pesantren
                        </h1>
                        <p class="text-slate-300 text-sm mt-1 max-w-xl">
                            Monitoring jam mengajar (JP), presensi GPS, serta penegakan **Aturan SP-1 Otomatis (3 Hari
                            Alpa per Semester)**.
                        </p>
                    </div>

                    <!-- FORM FILTER -->
                    <div class="flex flex-col items-end gap-2">
                        <!-- Mode Switcher -->
                        <div class="inline-flex bg-white/10 border border-white/15 rounded-lg p-1 text-[11px]">
                            <a href="?mode=bulanan&staf_id=<?= $selected_staf_id ?>&bulan=<?= $selected_month ?>&tahun=<?= $selected_year ?>"
                               class="px-3 py-1 rounded-md font-bold transition <?= !$is_custom_mode ? 'bg-amber-500 text-slate-950 shadow-xs' : 'text-amber-100 hover:bg-white/10' ?>">
                                <i class="fas fa-calendar-alt mr-1"></i> Bulanan
                            </a>
                            <a href="?mode=custom&staf_id=<?= $selected_staf_id ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>"
                               class="px-3 py-1 rounded-md font-bold transition <?= $is_custom_mode ? 'bg-amber-500 text-slate-950 shadow-xs' : 'text-amber-100 hover:bg-white/10' ?>">
                                <i class="fas fa-calendar-week mr-1"></i> Custom Tanggal
                            </a>
                        </div>

                        <form action="" method="GET"
                            class="bg-white/10 backdrop-blur-md border border-white/15 p-4 rounded-xl flex flex-wrap sm:flex-nowrap items-center gap-3">
                            <input type="hidden" name="mode" value="<?= htmlspecialchars($filter_mode) ?>">
                            <div>
                                <label class="block text-[10px] uppercase font-bold text-amber-200 mb-1">Pilih
                                    Pegawai</label>
                                <select name="staf_id"
                                    class="bg-slate-800 text-white text-xs border border-slate-700 rounded-lg px-3 py-2 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                    <option value="0">Semua Pegawai & Asatidz (<?= count($staf_list) ?>)</option>
                                    <?php foreach ($staf_list as $s): ?>
                                        <option value="<?= $s['id'] ?>" <?= $selected_staf_id == $s['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($s['nama']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php if (!$is_custom_mode): ?>
                                <div>
                                    <label class="block text-[10px] uppercase font-bold text-amber-200 mb-1">Bulan</label>
                                    <select name="bulan"
                                        class="bg-slate-800 text-white text-xs border border-slate-700 rounded-lg px-3 py-2 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <option value="<?= $m ?>" <?= $selected_month == $m ? 'selected' : '' ?>>
                                                <?= $nama_bulan[$m] ?>
                                            </option>
                                        <?php endfor; ?>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[10px] uppercase font-bold text-amber-200 mb-1">Tahun</label>
                                    <select name="tahun"
                                        class="bg-slate-800 text-white text-xs border border-slate-700 rounded-lg px-3 py-2 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                        <?php for ($y = 2025; $y <= 2027; $y++): ?>
                                            <option value="<?= $y ?>" <?= $selected_year == $y ? 'selected' : '' ?>><?= $y ?></option>
                                        <?php endfor; ?>
                                    </select>
                                </div>
                            <?php else: ?>
                                <div>
                                    <label class="block text-[10px] uppercase font-bold text-amber-200 mb-1">Dari Tanggal</label>
                                    <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>" required
                                        class="bg-slate-800 text-white text-xs border border-slate-700 rounded-lg px-3 py-2 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                </div>
                                <div>
                                    <label class="block text-[10px] uppercase font-bold text-amber-200 mb-1">Sampai Tanggal</label>
                                    <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>" required
                                        class="bg-slate-800 text-white text-xs border border-slate-700 rounded-lg px-3 py-2 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                </div>
                            <?php endif; ?>
                            <div class="self-end flex items-center gap-2">
                                <button type="submit"
                                    class="bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold px-4 py-2 rounded-lg text-xs transition shadow-md flex items-center gap-1.5 cursor-pointer">
                                    <i class="fas fa-filter"></i> Filter
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
                <!-- BADGE SIKLUS CUT OFF DI HEADER -->
                <div
                    class="mt-4 pt-3 border-t border-white/10 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="flex items-center gap-2">
                        <span class="text-slate-400">Rentang Periode Aktif:</span>
                        <span
                            class="bg-amber-400/20 text-amber-200 border border-amber-400/30 px-3 py-1 rounded-md font-mono font-bold text-xs inline-flex items-center gap-1.5">
                            <i class="fas fa-calendar-alt text-amber-400"></i> <?= $is_custom_mode ? 'Rentang Custom:' : 'Cut Off:' ?>
                            <?= date('d M Y', strtotime($start_date)) ?> s/d <?= date('d M Y', strtotime($end_date)) ?>
                            <?php if ($is_custom_mode): ?>
                                <span class="text-[10px] opacity-80">(<?= $jumlah_hari_rentang ?> hari)</span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <span class="text-[11px] text-slate-400 italic">
                        <?= $is_custom_mode
                            ? '* Mode rentang tanggal custom menampilkan data presensi, JP, dan evaluasi pada tanggal terpilih.'
                            : '* Perhitungan bulanan berbasis tanggal 27 bulan sebelumnya hingga 26 bulan berjalan.' ?>
                    </span>
                </div>
            </div>

            <!-- CARDS METRIK EKSEKUTIF -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
                <div
                    class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm flex items-center justify-between hover:shadow-md transition">
                    <div>
                        <p class="text-xs font-bold text-slate-400 uppercase tracking-wider">Total Pegawai Evaluasi</p>
                        <h3 class="text-2xl font-extrabold text-slate-800 mt-1"><?= $tot_pegawai ?> Orang</h3>
                        <p class="text-[11px] text-emerald-600 font-semibold mt-1"><i
                                class="fas fa-check-circle mr-1"></i>Terdaftar & Terpantau</p>
                    </div>
                    <div
                        class="w-12 h-12 bg-indigo-50 text-indigo-600 rounded-2xl flex items-center justify-center text-xl shadow-inner">
                        <i class="fas fa-users"></i>
                    </div>
                </div>

                <div
                    class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm flex items-center justify-between hover:shadow-md transition">
                    <div>
                        <p class="text-xs font-bold text-slate-400 uppercase tracking-wider">Jam Pelajaran Terlaksana
                        </p>
                        <h3 class="text-2xl font-extrabold text-slate-800 mt-1"><?= $tot_jp_terlaksana ?> JP</h3>
                        <p class="text-[11px] text-indigo-600 font-semibold mt-1"><i
                                class="fas fa-book-open mr-1"></i>Periode <?= $nama_bulan[$selected_month] ?>
                            <?= $selected_year ?></p>
                    </div>
                    <div
                        class="w-12 h-12 bg-emerald-50 text-emerald-600 rounded-2xl flex items-center justify-center text-xl shadow-inner">
                        <i class="fas fa-chalkboard-teacher"></i>
                    </div>
                </div>

                <div
                    class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm flex items-center justify-between hover:shadow-md transition">
                    <div>
                        <p class="text-xs font-bold text-slate-400 uppercase tracking-wider">Absensi Tepat Waktu</p>
                        <h3 class="text-2xl font-extrabold text-emerald-600 mt-1"><?= $tot_hadir_tepat ?> Absen</h3>
                        <p class="text-[11px] text-slate-500 font-medium mt-1">Status Disiplin</p>
                    </div>
                    <div
                        class="w-12 h-12 bg-emerald-50 text-emerald-600 rounded-2xl flex items-center justify-center text-xl shadow-inner">
                        <i class="fas fa-user-check"></i>
                    </div>
                </div>

                <div
                    class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm flex items-center justify-between hover:shadow-md transition">
                    <div>
                        <p class="text-xs font-bold text-slate-400 uppercase tracking-wider">Surat Peringatan 1 (SP-1)
                        </p>
                        <h3 class="text-2xl font-extrabold text-rose-600 mt-1"><?= $tot_sp1_aktif ?> Pegawai</h3>
                        <p class="text-[11px] text-rose-600 font-semibold mt-1"><i
                                class="fas fa-file-contract mr-1"></i>Semester <?= $semester_str ?></p>
                    </div>
                    <div
                        class="w-12 h-12 bg-rose-50 text-rose-600 rounded-2xl flex items-center justify-center text-xl shadow-inner">
                        <i class="fas fa-triangle-exclamation"></i>
                    </div>
                </div>
            </div>

            <!-- SECTION 1: MONITORING SURAT PERINGATAN (SP-1) PEGAWAI SEMESTER INI -->
            <div class="bg-white rounded-2xl shadow-sm border border-rose-200 overflow-hidden">
                <div
                    class="px-6 py-4 bg-gradient-to-r from-rose-950 via-slate-900 to-rose-900 text-white flex justify-between items-center">
                    <div class="flex items-center gap-3">
                        <div
                            class="w-8 h-8 rounded-lg bg-rose-500/20 text-rose-400 flex items-center justify-center font-bold text-sm border border-rose-500/30">
                            <i class="fas fa-file-signature"></i>
                        </div>
                        <div>
                            <h3 class="font-bold text-sm text-white flex items-center gap-2">
                                Monitoring Penerbitan Surat Peringatan (SP-1)
                                <span
                                    class="bg-rose-500/30 text-rose-300 text-[10px] px-2 py-0.5 rounded border border-rose-500/30">Aturan:
                                    <?= $batas_alpa_sp1 ?> Hari Alpa / Semester</span>
                            </h3>
                            <p class="text-[11px] text-slate-300">Daftar pegawai yang diterbitkan SP-1 otomatis (<?= $batas_alpa_sp1 ?> hari Alpa) maupun SP-1/2/3 manual di Semester <?= $semester_str ?></p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button" onclick="document.getElementById('modal-sp-manual').classList.remove('hidden')"
                            class="text-xs bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold px-3 py-1.5 rounded-lg transition shadow-sm">
                            <i class="fas fa-plus-circle mr-1"></i> Terbitkan SP Manual
                        </button>
                        <span
                            class="text-xs bg-rose-500/20 text-rose-300 font-semibold px-3 py-1 rounded-full border border-rose-500/30">
                            <?= count($sp1_list_all) ?> Terbit SP
                        </span>
                    </div>
                </div>
                <?php if (!empty($sp_manual_msg)): ?>
                    <div class="bg-emerald-50 border-b border-emerald-200 text-emerald-800 px-5 py-2.5 text-xs font-bold flex items-center gap-2">
                        <i class="fas fa-check-circle"></i> <?= htmlspecialchars($sp_manual_msg) ?>
                    </div>
                <?php endif; ?>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead>
                            <tr
                                class="bg-rose-50/70 border-b border-rose-100 text-rose-950 font-bold uppercase tracking-wider">
                                <th class="px-4 py-3 text-center w-12">No</th>
                                <th class="px-4 py-3">Nama Pegawai / Ustadz</th>
                                <th class="px-4 py-3">Jabatan / Role</th>
                                <th class="px-4 py-3 text-center">Akumulasi Alpa (Semester)</th>
                                <th class="px-4 py-3 text-center">Tanggal Terbit SP-1</th>
                                <th class="px-4 py-3 text-center">Status Sanksi</th>
                                <th class="px-4 py-3">Keterangan Alasan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (!empty($sp1_list_all)): ?>
                                <?php $no = 1;
                                foreach ($sp1_list_all as $sp): ?>
                                    <?php
                                    $sp_t = $sp['jenis_sp'];
                                    $b_class = ($sp_t === 'BLOKIR') ? 'bg-rose-950 text-white border-rose-900' : (($sp_t === 'SP-2') ? 'bg-amber-100 text-amber-900 border-amber-300' : 'bg-rose-100 text-rose-800 border-rose-200');
                                    $b_label = ($sp_t === 'BLOKIR') ? '⛔ DIBLOKIR' : (($sp_t === 'SP-2') ? '⚠️ SP-2 Aktif' : '⚠️ SP-1 Aktif');

                                    // Query specific alpa dates for this employee in this semester
                                    $sp_ustadz_id = (int) $sp['ustadz_id'];
                                    $q_alpa_dates = $conn->query("
                                        SELECT DISTINCT DATE(waktu_absen) as tgl_alpa 
                                        FROM absensi_pegawai 
                                        WHERE ustadz_id = $sp_ustadz_id 
                                          AND DATE(waktu_absen) BETWEEN '$start_sem_date' AND '$end_sem_date' 
                                          AND (status_kehadiran = 'Alpa' OR keterangan LIKE '%Alpa%' OR keterangan LIKE '%Tanpa Keterangan%')
                                        ORDER BY waktu_absen ASC
                                    ");
                                    $alpa_dates_arr = [];
                                    if ($q_alpa_dates) {
                                        while ($ad_row = $q_alpa_dates->fetch_assoc()) {
                                            $alpa_dates_arr[] = date('d/m/Y', strtotime($ad_row['tgl_alpa']));
                                        }
                                    }
                                    $alpa_dates_str = !empty($alpa_dates_arr) ? implode(', ', $alpa_dates_arr) : 'Tidak terdeteksi';
                                    ?>
                                    <tr class="hover:bg-rose-50/30 transition duration-150">
                                        <td class="px-4 py-3 text-center font-semibold text-slate-500"><?= $no++ ?></td>
                                        <td class="px-4 py-3 font-bold text-slate-800"><?= htmlspecialchars($sp['nama']) ?></td>
                                        <td class="px-4 py-3 text-slate-600 font-medium">
                                            <?= htmlspecialchars($sp['role'] ?: 'Pegawai') ?></td>
                                        <td class="px-4 py-3 text-center font-extrabold text-rose-600 bg-rose-50/50">
                                            <?= $sp['jumlah_alpa'] ?> Hari Alpa
                                        </td>
                                        <td class="px-4 py-3 text-center font-mono text-slate-600">
                                            <?= date('d M Y', strtotime($sp['tanggal_terbit'])) ?>
                                        </td>
                                        <td class="px-4 py-3 text-center">
                                            <span
                                                class="px-2.5 py-1 rounded-full text-[10px] font-extrabold border <?= $b_class ?>">
                                                <?= $b_label ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-slate-600">
                                            <div class="italic">
                                                <?= htmlspecialchars($sp['alasan']) ?>
                                            </div>
                                            <div class="text-[10px] text-rose-600 font-bold mt-1.5 flex items-center gap-1">
                                                <i class="fas fa-calendar-times"></i> Tanggal Alpa: <span
                                                    class="bg-rose-50 px-2 py-0.5 rounded border border-rose-100"><?= $alpa_dates_str ?></span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="px-4 py-6 text-center text-slate-400 italic">
                                        <i class="fas fa-shield-check text-emerald-500 text-base mr-1"></i> Tidak ada
                                        pegawai yang terbit SP/Blokir pada Semester <?= $semester_str ?>. Seluruh
                                        kedisiplinan terjaga.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- SECTION 2: TABEL REKAPITULASI JAM PELAJARAN (JP) -->
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200/80 overflow-hidden">
                <div
                    class="px-6 py-4 bg-gradient-to-r from-slate-900 to-amber-950 text-white flex justify-between items-center">
                    <div class="flex items-center gap-3">
                        <div
                            class="w-8 h-8 rounded-lg bg-amber-500/20 text-amber-400 flex items-center justify-center font-bold text-sm border border-amber-500/30">
                            <i class="fas fa-graduation-cap"></i>
                        </div>
                        <div>
                            <h3 class="font-bold text-sm text-white">Monitoring Jam Pelajaran (JP) Mengajar</h3>
                            <p class="text-[11px] text-slate-300">Rincian jam mengajar Diniyah & Diknas periode
                                <strong><?= date('d M Y', strtotime($start_date)) ?> s/d
                                    <?= date('d M Y', strtotime($end_date)) ?> (Cut Off 27 - 26)</strong></p>
                        </div>
                    </div>
                    <span
                        class="text-xs bg-amber-500/20 text-amber-300 font-semibold px-3 py-1 rounded-full border border-amber-500/30">
                        <?= count($pegawai_summary) ?> Pegawai
                    </span>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead>
                            <tr
                                class="bg-slate-100/80 border-b border-slate-200 text-slate-600 font-bold uppercase tracking-wider">
                                <th class="px-4 py-3 text-center w-12">No</th>
                                <th class="px-4 py-3">Nama Pegawai / Ustadz</th>
                                <th class="px-4 py-3">Role / Jabatan</th>
                                <th class="px-4 py-3 text-center">Diniyah</th>
                                <th class="px-4 py-3 text-center">Diknas</th>
                                <th class="px-4 py-3 text-center bg-emerald-50/50 text-emerald-900">Total Terlaksana
                                </th>
                                <th class="px-4 py-3 text-center bg-amber-50/50 text-amber-900">Target JP</th>
                                <th class="px-4 py-3 text-center bg-rose-50/50 text-rose-900">Kosong / Belum</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (!empty($pegawai_summary)): ?>
                                <?php $no = 1;
                                foreach ($pegawai_summary as $ps): ?>
                                    <tr class="hover:bg-slate-50/80 transition duration-150">
                                        <td class="px-4 py-3 text-center font-semibold text-slate-500"><?= $no++ ?></td>
                                        <td class="px-4 py-3 font-bold text-slate-800">
                                            <?= htmlspecialchars($ps['nama']) ?>
                                            <span class="block text-[10px] text-slate-400 font-normal">Status:
                                                <?= htmlspecialchars($ps['status_pegawai']) ?></span>
                                        </td>
                                        <td class="px-4 py-3 text-slate-600 font-medium">
                                            <span
                                                class="inline-block px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[10px] font-semibold border border-slate-200">
                                                <?= htmlspecialchars($ps['role'] ?: 'Pegawai') ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-center font-semibold text-cyan-700"><?= $ps['jp_diniyah'] ?>
                                            JP</td>
                                        <td class="px-4 py-3 text-center font-semibold text-indigo-700"><?= $ps['jp_diknas'] ?>
                                            JP</td>
                                        <td class="px-4 py-3 text-center font-extrabold text-emerald-700 bg-emerald-50/30">
                                            <?= $ps['jp_terlaksana'] ?> JP
                                        </td>
                                        <td class="px-4 py-3 text-center font-semibold text-amber-800 bg-amber-50/30">
                                            <?= $ps['jp_total'] > 0 ? $ps['jp_total'] . ' JP' : '-' ?>
                                        </td>
                                        <td
                                            class="px-4 py-3 text-center font-bold bg-rose-50/30 <?= $ps['jp_kosong'] > 0 ? 'text-rose-600' : 'text-slate-400' ?>">
                                            <?= $ps['jp_kosong'] > 0 ? $ps['jp_kosong'] . ' JP' : '0' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8" class="px-4 py-6 text-center text-slate-400 italic">Tidak ada data jam
                                        pelajaran untuk periode ini.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- SECTION 3: TABEL REKAPITULASI ABSENSI & KEDISIPLINAN PEGAWAI -->
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200/80 overflow-hidden">
                <div
                    class="px-6 py-4 bg-gradient-to-r from-slate-900 to-indigo-950 text-white flex justify-between items-center">
                    <div class="flex items-center gap-3">
                        <div
                            class="w-8 h-8 rounded-lg bg-indigo-500/20 text-indigo-300 flex items-center justify-center font-bold text-sm border border-indigo-500/30">
                            <i class="fas fa-id-card-clip"></i>
                        </div>
                        <div>
                            <h3 class="font-bold text-sm text-white">Monitoring Absensi & Status SP-1 Semester</h3>
                            <p class="text-[11px] text-slate-300">Rekapitulasi presensi periode
                                <strong><?= date('d M Y', strtotime($start_date)) ?> s/d
                                    <?= date('d M Y', strtotime($end_date)) ?> (Cut Off 27 - 26)</strong> & akumulasi
                                Alpa Semester <?= $semester_str ?></p>
                        </div>
                    </div>
                    <span
                        class="text-xs bg-indigo-500/20 text-indigo-300 font-semibold px-3 py-1 rounded-full border border-indigo-500/30">
                        Evaluasi Presensi
                    </span>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead>
                            <tr
                                class="bg-slate-100/80 border-b border-slate-200 text-slate-600 font-bold uppercase tracking-wider">
                                <th class="px-3 py-3 text-center w-10">No</th>
                                <th class="px-4 py-3">Nama Pegawai</th>
                                <th class="px-3 py-3 text-center">Total Absen</th>
                                <th class="px-3 py-3 text-center text-emerald-700">Hadir Tepat</th>
                                <th class="px-3 py-3 text-center text-amber-700">Hadir Terlambat</th>
                                <th class="px-3 py-3 text-center">Rata-rata Terlambat</th>
                                <th class="px-3 py-3 text-center text-blue-700">Izin</th>
                                <th class="px-3 py-3 text-center text-rose-700 bg-rose-50/40">Alpa Bulan Ini<span
                                        class="block text-[9px] font-mono font-bold text-rose-600">Cut Off 27-26</span>
                                </th>
                                <th class="px-3 py-3 text-center bg-rose-50 text-rose-900">Alpa Semester<span
                                        class="block text-[9px] font-mono font-bold text-rose-700">Batas SP-1: <?= $batas_alpa_sp1 ?></span>
                                </th>
                                <th class="px-3 py-3 text-center">Status SP-1</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (!empty($pegawai_summary)): ?>
                                <?php $no = 1;
                                foreach ($pegawai_summary as $ps): ?>
                                    <tr class="hover:bg-slate-50/80 transition duration-150">
                                        <td class="px-3 py-3 text-center font-semibold text-slate-500"><?= $no++ ?></td>
                                        <td class="px-4 py-3 font-bold text-slate-800">
                                            <?= htmlspecialchars($ps['nama']) ?>
                                            <span
                                                class="block text-[10px] text-slate-400 font-normal"><?= htmlspecialchars($ps['role'] ?: 'Pegawai') ?></span>
                                        </td>
                                        <td class="px-3 py-3 text-center font-bold text-slate-700"><?= $ps['total_absen'] ?>
                                            Hari</td>
                                        <td class="px-3 py-3 text-center font-extrabold text-emerald-600 bg-emerald-50/30">
                                            <?= $ps['hadir_tepat'] ?>
                                        </td>
                                        <td
                                            class="px-3 py-3 text-center font-extrabold <?= $ps['hadir_terlambat'] > 0 ? 'text-amber-600 bg-amber-50/30' : 'text-slate-400' ?>">
                                            <?= $ps['hadir_terlambat'] ?>
                                        </td>
                                        <td
                                            class="px-3 py-3 text-center font-medium <?= $ps['avg_terlambat'] > 0 ? 'text-amber-700' : 'text-slate-400' ?>">
                                            <?= $ps['avg_terlambat'] > 0 ? $ps['avg_terlambat'] . ' Menit' : '-' ?>
                                        </td>
                                        <td class="px-3 py-3 text-center font-semibold text-blue-600"><?= $ps['izin'] ?></td>
                                        <td
                                            class="px-3 py-3 text-center font-extrabold <?= $ps['alpa'] > 0 ? 'text-rose-600 bg-rose-50/40' : 'text-slate-400' ?>">
                                            <?= $ps['alpa'] ?></td>
                                        <td
                                            class="px-3 py-3 text-center font-extrabold bg-rose-50/50 <?= $ps['alpa_semester'] >= 3 ? 'text-rose-700' : 'text-slate-600' ?>">
                                            <?= $ps['alpa_semester'] ?> / 3 Hari
                                        </td>
                                        <td class="px-3 py-3 text-center">
                                            <?php if (!empty($ps['sp1_data'])): ?>
                                                <span
                                                    class="px-2 py-0.5 rounded text-[10px] font-extrabold bg-rose-100 text-rose-800 border border-rose-200">
                                                    ⚠️ Terbit SP-1
                                                </span>
                                            <?php else: ?>
                                                <span
                                                    class="px-2 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                    🟢 Aman
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="10" class="px-4 py-6 text-center text-slate-400 italic">Tidak ada data
                                        presensi absensi untuk periode ini.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- REKOMENDASI DAN INSIGHT AI HRD -->
            <div
                class="bg-gradient-to-r from-amber-900 via-slate-900 to-amber-950 rounded-2xl p-6 text-white shadow-md border border-amber-800/40">
                <div class="flex items-start gap-4">
                    <div
                        class="w-12 h-12 rounded-xl bg-amber-500 text-slate-950 flex items-center justify-center text-2xl font-bold flex-shrink-0 shadow-lg">
                        <i class="fas fa-brain"></i>
                    </div>
                    <div class="space-y-1">
                        <h4 class="font-bold text-base text-amber-300 flex items-center gap-2">
                            Analisis & Catatan Intelijen AI Agent HRD (Pengawasan SP-1)
                        </h4>
                        <p class="text-xs text-slate-300 leading-relaxed">
                            <?php if ($tot_sp1_aktif > 0): ?>
                                Terdapat <span class="text-rose-400 font-bold"><?= $tot_sp1_aktif ?> pegawai</span> yang
                                telah diterbitkan **Surat Peringatan 1 (SP-1)** pada semester <?= $semester_str ?> karena
                                mencapai 3 hari Alpa tanpa izin. Notifikasi otomatis via WhatsApp telah dilesatkan ke Ybs &
                                Bos.
                            <?php else: ?>
                                Kedisiplinan kehadiran pegawai semester <?= $semester_str ?> dalam kondisi **Sangat Baik**.
                                Belum ada pegawai yang mencapai 3 hari Alpa tanpa izin.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
            </div>

        </main>
    </div>

    <!-- MODAL TERBITKAN SP MANUAL -->
    <div id="modal-sp-manual" class="hidden fixed inset-0 bg-slate-900/60 z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl overflow-hidden">
            <div class="px-5 py-4 bg-slate-900 text-white flex items-center justify-between">
                <h3 class="font-bold text-sm"><i class="fas fa-exclamation-triangle text-amber-400 mr-2"></i>Terbitkan Surat Peringatan (Manual)</h3>
                <button type="button" onclick="document.getElementById('modal-sp-manual').classList.add('hidden')" class="text-slate-300 hover:text-white"><i class="fas fa-times"></i></button>
            </div>
            <form method="POST" class="p-5 space-y-4 text-xs">
                <input type="hidden" name="terbitkan_sp_manual" value="1">
                <input type="hidden" name="sp_semester" value="<?= htmlspecialchars($semester_str) ?>">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Pilih Pegawai</label>
                    <select name="sp_ustadz_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-white">
                        <option value="">-- Pilih Pegawai --</option>
                        <?php foreach ($staf_list as $st): ?>
                            <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['nama']) ?> (<?= htmlspecialchars($st['role'] ?: '-') ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Jenis Surat Peringatan</label>
                    <select name="sp_jenis" required class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-white">
                        <option value="SP-1">SP-1 (Peringatan Pertama)</option>
                        <option value="SP-2">SP-2 (Peringatan Kedua)</option>
                        <option value="SP-3">SP-3 (Peringatan Ketiga / Terakhir)</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Alasan / Pelanggaran Peraturan</label>
                    <textarea name="sp_alasan" rows="3" required class="w-full px-3 py-2 border border-slate-300 rounded-lg" placeholder="Tuliskan pelanggaran tata tertib/SOP secara jelas..."></textarea>
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" onclick="document.getElementById('modal-sp-manual').classList.add('hidden')" class="px-4 py-2 rounded-lg bg-slate-100 text-slate-700 font-bold">Batal</button>
                    <button type="submit" class="px-4 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white font-bold">Terbitkan SP</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        document.getElementById('open-sidebar-yayasan2')?.addEventListener('click', () => {
            document.getElementById('sidebar-yayasan2')?.classList.toggle('hidden');
            document.getElementById('sidebar-overlay-yayasan2')?.classList.toggle('hidden');
        });
        document.getElementById('sidebar-overlay-yayasan2')?.addEventListener('click', () => {
            document.getElementById('sidebar-yayasan2')?.classList.toggle('hidden');
            document.getElementById('sidebar-overlay-yayasan2')?.classList.toggle('hidden');
        });
    </script>
</body>

</html>