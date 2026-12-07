<?php
date_default_timezone_set('Asia/Jakarta');
require_once 'auth.php';
require_once '../koneksi.php';

$active_menu = 'monitoring_harian';
$today = date('Y-m-d');
$selected_date = isset($_GET['tanggal']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tanggal']) ? $_GET['tanggal'] : $today;
$is_today = ($selected_date === $today);
$current_hour_min = date('H:i');

$days_map = [
    'Sunday' => 'Ahad', 'Monday' => 'Senin', 'Tuesday' => 'Selasa',
    'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu'
];
$hari_indo = $days_map[date('l', strtotime($selected_date))] ?? 'Senin';
$tanggal_indo = date('d M Y', strtotime($selected_date));

// Pastikan tabel pendukung ada (safe check)
$has_perizinan_peg = ($conn->query("SHOW TABLES LIKE 'kepegawaian_perizinan'")->num_rows > 0);
$has_jurnal_mengajar = ($conn->query("SHOW TABLES LIKE 'jurnal_mengajar'")->num_rows > 0);
$has_jadwal_pelajaran = ($conn->query("SHOW TABLES LIKE 'jadwal_pelajaran'")->num_rows > 0);
$has_kesehatan_santri = ($conn->query("SHOW TABLES LIKE 'jurnal_kesehatan_santri'")->num_rows > 0);
$has_perizinan_santri = ($conn->query("SHOW TABLES LIKE 'perizinan_santri'")->num_rows > 0);

// =========================================================================
// Helper: Ambil izin pegawai yang disetujui pada $selected_date
// =========================================================================
$izin_pegawai_map = [];
if ($has_perizinan_peg) {
    $q_iz = $conn->query("SELECT ustadz_id, kategori, keterangan, status,
        COALESCE(tanggal_disetujui_mulai, tanggal_mulai) AS tgl_m,
        COALESCE(tanggal_disetujui_selesai, tanggal_selesai) AS tgl_s
        FROM kepegawaian_perizinan
        WHERE status IN ('Disetujui', 'Disetujui Sebagian')
          AND DATE(COALESCE(tanggal_disetujui_mulai, tanggal_mulai)) <= '$selected_date'
          AND DATE(COALESCE(tanggal_disetujui_selesai, tanggal_selesai)) >= '$selected_date'");
    if ($q_iz) {
        while ($iz = $q_iz->fetch_assoc()) {
            $izin_pegawai_map[(int)$iz['ustadz_id']] = $iz;
        }
    }
}

// Ambil seluruh pegawai aktif
$all_pegawai = [];
$q_peg = $conn->query("SELECT id, nama, role, whatsapp, status_pegawai FROM akun_ustadz WHERE (status_pegawai IS NULL OR status_pegawai != 'Nonaktif') ORDER BY nama ASC");
if ($q_peg) {
    while ($p = $q_peg->fetch_assoc()) {
        $all_pegawai[(int)$p['id']] = $p;
    }
}

// =========================================================================
// 1. MONITORING ABSENSI PEGAWAI TETAP
//    (Kepala Sekolah, Admin Sekolah, Musyrif, Musyrifah, dll.)
// =========================================================================
$pegawai_tetap_roles = ['kepala_sekolah', 'admin_sekolah', 'sekretaris_sekolah', 'bendahara_sekolah', 'musyrif', 'musyrifah', 'kepala_asrama', 'kepala_asrama_rijal', 'kepala_asrama_nisa', 'kepala_mahad'];

$absensi_harian_map = [];
$q_abs_h = $conn->query("SELECT * FROM absensi_pegawai WHERE DATE(waktu_absen) = '$selected_date' AND jenis_absen IN ('Pegawai', 'Harian', 'Dinas Luar') ORDER BY waktu_absen ASC");
if ($q_abs_h) {
    while ($ab = $q_abs_h->fetch_assoc()) {
        $absensi_harian_map[(int)$ab['ustadz_id']][] = $ab;
    }
}

$list_pegawai_tetap = [];
$stat_peg = ['hadir' => 0, 'terlambat' => 0, 'pulang_awal' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0];

foreach ($all_pegawai as $uid => $p) {
    $roles = array_map(function($r) { return str_replace([' ', "'"], ['_', ''], strtolower(trim($r))); }, explode(',', $p['role'] ?? ''));
    if (empty(array_intersect($roles, $pegawai_tetap_roles))) {
        continue;
    }

    $logs = $absensi_harian_map[$uid] ?? [];
    $iz = $izin_pegawai_map[$uid] ?? null;

    $masuk_row = null;
    $pulang_row = null;
    $status_khusus = null;
    $is_terlambat = false;
    $is_pulang_awal = false;
    $keterangan_list = [];

    foreach ($logs as $l) {
        $st = $l['status_kehadiran'] ?? '';
        $ket = $l['keterangan'] ?? '';
        if ($st === 'Masuk' && !$masuk_row) {
            $masuk_row = $l;
        } elseif ($st === 'Pulang') {
            $pulang_row = $l;
        } elseif (in_array($st, ['Sakit', 'Izin', 'Alpa'])) {
            $status_khusus = $st;
        }
        if (stripos($ket, 'Terlambat') !== false) $is_terlambat = true;
        if (stripos($ket, 'Pulang Awal') !== false || stripos($ket, 'Lebih Awal') !== false) $is_pulang_awal = true;
        if (!empty($ket)) $keterangan_list[] = $ket;
    }

    $status_final = 'Alpa';
    $badge_class = 'bg-rose-100 text-rose-800 border-rose-200';
    $status_key = 'alpa';

    if ($status_khusus === 'Sakit' || ($iz && stripos($iz['kategori'], 'Sakit') !== false)) {
        $status_final = 'Sakit';
        $badge_class = 'bg-amber-100 text-amber-800 border-amber-200';
        $status_key = 'sakit';
        if ($iz && empty($keterangan_list)) $keterangan_list[] = $iz['kategori'] . ': ' . $iz['keterangan'];
        $stat_peg['sakit']++;
    } elseif ($status_khusus === 'Izin' || $iz) {
        $status_final = 'Izin';
        $badge_class = 'bg-sky-100 text-sky-800 border-sky-200';
        $status_key = 'izin';
        if ($iz && empty($keterangan_list)) $keterangan_list[] = $iz['kategori'] . ': ' . $iz['keterangan'];
        $stat_peg['izin']++;
    } elseif ($masuk_row) {
        if ($is_terlambat) {
            $status_final = 'Terlambat';
            $badge_class = 'bg-orange-100 text-orange-800 border-orange-200';
            $status_key = 'terlambat';
            $stat_peg['terlambat']++;
        } elseif ($is_pulang_awal) {
            $status_final = 'Pulang Awal';
            $badge_class = 'bg-purple-100 text-purple-800 border-purple-200';
            $status_key = 'pulang_awal';
            $stat_peg['pulang_awal']++;
        } else {
            $status_final = ($masuk_row['jenis_absen'] === 'Dinas Luar') ? 'Hadir (Dinas Luar)' : 'Hadir';
            $badge_class = 'bg-emerald-100 text-emerald-800 border-emerald-200';
            $status_key = 'hadir';
            $stat_peg['hadir']++;
        }
        // Jika terlambat DAN juga pulang awal, tetap catat counter pulang awal jika perlu
        if ($is_terlambat && $is_pulang_awal) {
            $status_final = 'Terlambat & Pulang Awal';
            $stat_peg['pulang_awal']++;
        }
    } else {
        $status_final = $is_today ? 'Alpa / Belum Absen' : 'Alpa';
        $badge_class = 'bg-rose-100 text-rose-800 border-rose-200';
        $status_key = 'alpa';
        $stat_peg['alpa']++;
    }

    $list_pegawai_tetap[] = [
        'id' => $uid,
        'nama' => $p['nama'],
        'role' => $p['role'],
        'shift' => $masuk_row['shift'] ?? ($pulang_row['shift'] ?? '-'),
        'jam_masuk' => $masuk_row ? date('H:i', strtotime($masuk_row['waktu_absen'])) . ' WIB' : '-',
        'jam_pulang' => $pulang_row ? date('H:i', strtotime($pulang_row['waktu_absen'])) . ' WIB' : '-',
        'keterangan' => !empty($keterangan_list) ? implode(' | ', array_unique($keterangan_list)) : ($iz['keterangan'] ?? '-'),
        'status_label' => $status_final,
        'status_key' => $status_key,
        'badge_class' => $badge_class,
        'is_terlambat' => $is_terlambat,
        'is_pulang_awal' => $is_pulang_awal,
    ];
}

// =========================================================================
// 2. MONITORING JURNAL MENGAJAR (Ustadz, Ustadzah, Tutor, Trainer)
// =========================================================================
$pengajar_roles = ['ustadz', 'ustadzah', 'tutor', 'trainer', 'guru'];

$absensi_mengajar_map = [];
$q_abs_m = $conn->query("SELECT * FROM absensi_pegawai WHERE DATE(waktu_absen) = '$selected_date' AND jenis_absen = 'Mengajar' ORDER BY waktu_absen ASC");
if ($q_abs_m) {
    while ($am = $q_abs_m->fetch_assoc()) {
        $absensi_mengajar_map[(int)$am['ustadz_id']][] = $am;
    }
}

$jurnal_map = [];
if ($has_jurnal_mengajar) {
    $q_jm = $conn->query("SELECT * FROM jurnal_mengajar WHERE tanggal = '$selected_date' ORDER BY id ASC");
    if ($q_jm) {
        while ($jm = $q_jm->fetch_assoc()) {
            $jurnal_map[(int)$jm['ustadz_id']][] = $jm;
        }
    }
}

$jadwal_hari_map = [];
if ($has_jadwal_pelajaran) {
    $q_jdw = $conn->query("SELECT j.ustadz_id, j.jam_ke, m.nama_mapel, k.nama_kelas
        FROM jadwal_pelajaran j
        LEFT JOIN master_mapel m ON j.mapel_id = m.id
        LEFT JOIN master_kelas k ON j.kelas_id = k.id
        WHERE j.hari = '$hari_indo' AND j.ustadz_id IS NOT NULL
        ORDER BY j.jam_ke ASC");
    if ($q_jdw) {
        while ($jd = $q_jdw->fetch_assoc()) {
            $jadwal_hari_map[(int)$jd['ustadz_id']][] = $jd;
        }
    }
}

$list_pengajar = [];
$stat_kbm = ['hadir' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0];

foreach ($all_pegawai as $uid => $p) {
    $roles = array_map(function($r) { return str_replace([' ', "'"], ['_', ''], strtolower(trim($r))); }, explode(',', $p['role'] ?? ''));
    if (empty(array_intersect($roles, $pengajar_roles))) {
        continue;
    }

    $kbm_logs = $absensi_mengajar_map[$uid] ?? [];
    $jurnals = $jurnal_map[$uid] ?? [];
    $jadwals = $jadwal_hari_map[$uid] ?? [];
    $iz = $izin_pegawai_map[$uid] ?? null;

    $has_scan_hadir = false;
    $status_khusus_kbm = null;
    $jam_kbm_list = [];
    foreach ($kbm_logs as $kl) {
        $st = $kl['status_kehadiran'] ?? '';
        if (in_array($st, ['Masuk', 'Pulang', 'Hadir'])) {
            $has_scan_hadir = true;
            $jam_kbm_list[] = date('H:i', strtotime($kl['waktu_absen'])) . ' (' . $st . (!empty($kl['nama_kelas']) ? ' - ' . $kl['nama_kelas'] : '') . ')';
        } elseif (in_array($st, ['Sakit', 'Izin', 'Alpa'])) {
            $status_khusus_kbm = $st;
        }
    }

    $has_jurnal = !empty($jurnals);

    if ($status_khusus_kbm === 'Sakit' || ($iz && stripos($iz['kategori'], 'Sakit') !== false)) {
        $st_kbm = 'Sakit';
        $st_key = 'sakit';
        $b_cls = 'bg-amber-100 text-amber-800 border-amber-200';
        $stat_kbm['sakit']++;
    } elseif ($status_khusus_kbm === 'Izin' || $iz) {
        $st_kbm = 'Izin';
        $st_key = 'izin';
        $b_cls = 'bg-sky-100 text-sky-800 border-sky-200';
        $stat_kbm['izin']++;
    } elseif ($has_jurnal || $has_scan_hadir) {
        $st_kbm = 'Hadir';
        $st_key = 'hadir';
        $b_cls = 'bg-emerald-100 text-emerald-800 border-emerald-200';
        $stat_kbm['hadir']++;
    } else {
        $st_kbm = $is_today ? 'Alpa / Belum Isi' : 'Alpa';
        $st_key = 'alpa';
        $b_cls = 'bg-rose-100 text-rose-800 border-rose-200';
        $stat_kbm['alpa']++;
    }

    $list_pengajar[] = [
        'id' => $uid,
        'nama' => $p['nama'],
        'role' => $p['role'],
        'jadwals' => $jadwals,
        'jurnals' => $jurnals,
        'jam_kbm' => $jam_kbm_list,
        'izin_info' => $iz ? ($iz['kategori'] . ': ' . $iz['keterangan']) : '',
        'status_label' => $st_kbm,
        'status_key' => $st_key,
        'badge_class' => $b_cls,
    ];
}

// =========================================================================
// 3. MONITORING ABSENSI SANTRI (Hadir, Sakit, Izin, Alpa)
// =========================================================================
$santri_sakit_map = [];
if ($has_kesehatan_santri) {
    $q_skt = $conn->query("SELECT k.*, u.nama AS nama_musyrif
        FROM jurnal_kesehatan_santri k
        LEFT JOIN akun_ustadz u ON k.ustadz_id = u.id
        WHERE k.tanggal = '$selected_date'
          AND (k.status_kesehatan IS NULL OR k.status_kesehatan != 'Sehat / Sembuh')");
    if ($q_skt) {
        while ($sk = $q_skt->fetch_assoc()) {
            $santri_sakit_map[(int)$sk['santri_id']] = $sk;
        }
    }
}

$santri_izin_map = [];
if ($has_perizinan_santri) {
    $q_iz_s = $conn->query("SELECT * FROM perizinan_santri
        WHERE status IN ('Disetujui', 'Sedang Berjalan')
          AND tanggal_mulai <= '$selected_date'
          AND tanggal_selesai >= '$selected_date'");
    if ($q_iz_s) {
        while ($izs = $q_iz_s->fetch_assoc()) {
            $santri_izin_map[(int)$izs['santri_id']] = $izs;
        }
    }
}

// Cek catatan Alpa santri di jurnal_mengajar hari tersebut
$jurnal_absensi_texts = [];
if ($has_jurnal_mengajar) {
    $q_ja = $conn->query("SELECT kelas, mata_pelajaran, absensi FROM jurnal_mengajar WHERE tanggal = '$selected_date' AND absensi IS NOT NULL AND absensi != ''");
    if ($q_ja) {
        while ($ja = $q_ja->fetch_assoc()) {
            $jurnal_absensi_texts[] = $ja;
        }
    }
}

$list_santri = [];
$stat_santri = ['hadir' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0];

$q_all_santri = $conn->query("SELECT id, nama_lengkap, nis, kelas_sekarang, kamar_asrama FROM buku_induk_santri WHERE status_santri = 'Aktif' ORDER BY kelas_sekarang ASC, nama_lengkap ASC");
if ($q_all_santri) {
    while ($s = $q_all_santri->fetch_assoc()) {
        $sid = (int)$s['id'];
        $nama_s = $s['nama_lengkap'];

        // Cek apakah tercatat Alpa di jurnal_mengajar
        $alpa_note = '';
        foreach ($jurnal_absensi_texts as $jat) {
            if (stripos($jat['absensi'], $nama_s) !== false && preg_match('/\b(alpa|alfa|alpha)\b/i', $jat['absensi'])) {
                $alpa_note = $jat['mata_pelajaran'] . ' (' . $jat['kelas'] . '): ' . $jat['absensi'];
                break;
            }
        }

        if (isset($santri_sakit_map[$sid])) {
            $sk = $santri_sakit_map[$sid];
            $st_key = 'sakit';
            $st_lbl = 'Sakit';
            $b_cls = 'bg-amber-100 text-amber-800 border-amber-200';
            $ket_s = trim(($sk['gejala_keluhan'] ?? '') . (!empty($sk['tindakan_musyrif']) ? ' • Tindakan: ' . $sk['tindakan_musyrif'] : ''));
            $stat_santri['sakit']++;
        } elseif (isset($santri_izin_map[$sid])) {
            $izs = $santri_izin_map[$sid];
            $st_key = 'izin';
            $st_lbl = 'Izin';
            $b_cls = 'bg-sky-100 text-sky-800 border-sky-200';
            $ket_s = ($izs['jenis_izin'] ?? 'Izin') . ' — ' . ($izs['alasan_keperluan'] ?? '');
            $stat_santri['izin']++;
        } elseif (!empty($alpa_note)) {
            $st_key = 'alpa';
            $st_lbl = 'Alpa';
            $b_cls = 'bg-rose-100 text-rose-800 border-rose-200';
            $ket_s = $alpa_note;
            $stat_santri['alpa']++;
        } else {
            $st_key = 'hadir';
            $st_lbl = 'Hadir';
            $b_cls = 'bg-emerald-100 text-emerald-800 border-emerald-200';
            $ket_s = 'Aktif mengikuti kegiatan pesantren';
            $stat_santri['hadir']++;
        }

        $list_santri[] = [
            'id' => $sid,
            'nama' => $nama_s,
            'nis' => $s['nis'] ?? '-',
            'kelas' => $s['kelas_sekarang'] ?? '-',
            'kamar' => $s['kamar_asrama'] ?? '-',
            'status_key' => $st_key,
            'status_label' => $st_lbl,
            'badge_class' => $b_cls,
            'keterangan' => $ket_s,
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monitoring Harian Live | Ruang Yayasan</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Outfit', sans-serif; }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased text-slate-800 flex h-screen overflow-hidden">

    <?php include 'sidebar.php'; ?>

    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <!-- HEADER -->
        <header class="h-16 bg-white border-b border-slate-200 flex items-center justify-between px-4 sm:px-6 z-10 flex-shrink-0 shadow-xs">
            <div class="flex items-center gap-3">
                <button id="open-sidebar-yayasan2" class="text-slate-500 hover:text-slate-700 md:hidden">
                    <i class="fas fa-bars text-xl"></i>
                </button>
                <div>
                    <h2 class="font-bold text-slate-800 text-sm sm:text-base flex items-center gap-2">
                        <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse"></span>
                        Monitoring Harian (Live)
                    </h2>
                    <p class="text-[11px] text-slate-500 hidden sm:block"><?= $hari_indo ?>, <?= $tanggal_indo ?> <?= $is_today ? "• Update $current_hour_min WIB" : '' ?></p>
                </div>
            </div>

            <form method="GET" class="flex items-center gap-2">
                <input type="date" name="tanggal" value="<?= htmlspecialchars($selected_date) ?>" onchange="this.form.submit()" class="px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:ring-2 focus:ring-[#0b8478] focus:outline-none">
                <?php if (!$is_today): ?>
                    <a href="monitoring-harian.php" class="px-3 py-1.5 bg-[#0b8478] text-white rounded-xl text-xs font-bold hover:bg-teal-700 transition">Hari Ini</a>
                <?php endif; ?>
                <button type="button" onclick="window.location.reload()" class="px-3 py-1.5 bg-teal-50 text-[#0b8478] border border-teal-200 rounded-xl text-xs font-bold hover:bg-teal-100 transition flex items-center gap-1.5" title="Muat Ulang Data Terbaru">
                    <i class="fas fa-rotate"></i> <span class="hidden sm:inline">Refresh</span>
                </button>
            </form>
        </header>

        <!-- MAIN BODY -->
        <main class="flex-1 overflow-x-hidden overflow-y-auto p-4 sm:p-6 pb-24 md:pb-8">
            <div class="max-w-7xl mx-auto space-y-6">

                <!-- TAB NAVIGASI 3 PILAR MONITORING -->
                <div class="bg-white rounded-2xl p-2 border border-slate-200 shadow-xs flex flex-wrap gap-2">
                    <button type="button" onclick="switchMonitorTab('pegawai')" id="tab-btn-pegawai" class="flex-1 min-w-[180px] py-2.5 px-4 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-[#0b8478] text-white shadow-sm">
                        <i class="fas fa-user-tie"></i>
                        <span>1. Pegawai Tetap (<?= count($list_pegawai_tetap) ?>)</span>
                    </button>
                    <button type="button" onclick="switchMonitorTab('mengajar')" id="tab-btn-mengajar" class="flex-1 min-w-[180px] py-2.5 px-4 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-slate-100 text-slate-600 hover:bg-slate-200">
                        <i class="fas fa-chalkboard-user"></i>
                        <span>2. Jurnal Mengajar (<?= count($list_pengajar) ?>)</span>
                    </button>
                    <button type="button" onclick="switchMonitorTab('santri')" id="tab-btn-santri" class="flex-1 min-w-[180px] py-2.5 px-4 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-slate-100 text-slate-600 hover:bg-slate-200">
                        <i class="fas fa-user-graduate"></i>
                        <span>3. Absensi Santri (<?= count($list_santri) ?>)</span>
                    </button>
                </div>

                <!-- ========================================================= -->
                <!-- TAB 1: ABSENSI PEGAWAI TETAP                              -->
                <!-- ========================================================= -->
                <section id="panel-pegawai" class="space-y-4">
                    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                        <button type="button" onclick="filterTable('pegawai', 'hadir')" class="bg-white p-3.5 rounded-2xl border border-emerald-200 shadow-2xs text-left hover:ring-2 hover:ring-emerald-400 transition">
                            <p class="text-[11px] font-bold text-emerald-700">Hadir</p>
                            <p class="text-2xl font-black text-emerald-600 mt-0.5"><?= $stat_peg['hadir'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('pegawai', 'terlambat')" class="bg-white p-3.5 rounded-2xl border border-orange-200 shadow-2xs text-left hover:ring-2 hover:ring-orange-400 transition">
                            <p class="text-[11px] font-bold text-orange-700">Terlambat</p>
                            <p class="text-2xl font-black text-orange-600 mt-0.5"><?= $stat_peg['terlambat'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('pegawai', 'pulang_awal')" class="bg-white p-3.5 rounded-2xl border border-purple-200 shadow-2xs text-left hover:ring-2 hover:ring-purple-400 transition">
                            <p class="text-[11px] font-bold text-purple-700">Pulang Awal</p>
                            <p class="text-2xl font-black text-purple-600 mt-0.5"><?= $stat_peg['pulang_awal'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('pegawai', 'sakit')" class="bg-white p-3.5 rounded-2xl border border-amber-200 shadow-2xs text-left hover:ring-2 hover:ring-amber-400 transition">
                            <p class="text-[11px] font-bold text-amber-700">Sakit</p>
                            <p class="text-2xl font-black text-amber-600 mt-0.5"><?= $stat_peg['sakit'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('pegawai', 'izin')" class="bg-white p-3.5 rounded-2xl border border-sky-200 shadow-2xs text-left hover:ring-2 hover:ring-sky-400 transition">
                            <p class="text-[11px] font-bold text-sky-700">Izin</p>
                            <p class="text-2xl font-black text-sky-600 mt-0.5"><?= $stat_peg['izin'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('pegawai', 'alpa')" class="bg-white p-3.5 rounded-2xl border border-rose-200 shadow-2xs text-left hover:ring-2 hover:ring-rose-400 transition">
                            <p class="text-[11px] font-bold text-rose-700">Alpa</p>
                            <p class="text-2xl font-black text-rose-600 mt-0.5"><?= $stat_peg['alpa'] ?></p>
                        </button>
                    </div>

                    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                        <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <h3 class="font-extrabold text-sm text-slate-800">Absensi Pegawai Tetap (Kepala Sekolah, Admin Sekolah, Musyrif, Musyrifah)</h3>
                                <p class="text-[11px] text-slate-500">Klik kartu status di atas untuk menyaring, atau tampilkan semua.</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <button type="button" onclick="filterTable('pegawai', 'all')" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold">Semua</button>
                                <input type="text" oninput="searchTable('pegawai', this.value)" placeholder="Cari nama / jabatan..." class="px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:ring-2 focus:ring-[#0b8478] focus:outline-none">
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-slate-100 text-xs" id="table-pegawai">
                                <thead class="bg-slate-50 text-slate-500">
                                    <tr>
                                        <th class="px-4 py-3 text-left font-bold">Pegawai & Jabatan</th>
                                        <th class="px-4 py-3 text-center font-bold">Shift</th>
                                        <th class="px-4 py-3 text-center font-bold">Jam Masuk</th>
                                        <th class="px-4 py-3 text-center font-bold">Jam Pulang</th>
                                        <th class="px-4 py-3 text-left font-bold">Keterangan</th>
                                        <th class="px-4 py-3 text-center font-bold">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <?php if (empty($list_pegawai_tetap)): ?>
                                        <tr><td colspan="6" class="px-4 py-8 text-center text-slate-400">Belum ada data pegawai tetap.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($list_pegawai_tetap as $row): ?>
                                        <tr class="monitor-row-pegawai hover:bg-slate-50/70 transition"
                                            data-status="<?= htmlspecialchars($row['status_key']) ?>"
                                            data-terlambat="<?= $row['is_terlambat'] ? '1' : '0' ?>"
                                            data-pulang-awal="<?= $row['is_pulang_awal'] ? '1' : '0' ?>"
                                            data-search="<?= strtolower(htmlspecialchars($row['nama'] . ' ' . $row['role'])) ?>">
                                            <td class="px-4 py-3">
                                                <div class="font-bold text-slate-800"><?= htmlspecialchars($row['nama']) ?></div>
                                                <div class="text-[10px] text-slate-500 uppercase tracking-wide"><?= htmlspecialchars($row['role']) ?></div>
                                            </td>
                                            <td class="px-4 py-3 text-center font-semibold text-slate-600"><?= htmlspecialchars($row['shift']) ?></td>
                                            <td class="px-4 py-3 text-center font-mono font-bold text-slate-700"><?= htmlspecialchars($row['jam_masuk']) ?></td>
                                            <td class="px-4 py-3 text-center font-mono font-bold text-slate-700"><?= htmlspecialchars($row['jam_pulang']) ?></td>
                                            <td class="px-4 py-3 text-slate-600 max-w-xs"><?= htmlspecialchars($row['keterangan']) ?></td>
                                            <td class="px-4 py-3 text-center">
                                                <span class="inline-block px-2.5 py-1 rounded-full text-[11px] font-bold border <?= $row['badge_class'] ?>">
                                                    <?= htmlspecialchars($row['status_label']) ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 2: JURNAL MENGAJAR (USTADZ, USTADZAH, TUTOR, TRAINER) -->
                <!-- ========================================================= -->
                <section id="panel-mengajar" class="space-y-4 hidden">
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <button type="button" onclick="filterTable('mengajar', 'hadir')" class="bg-white p-3.5 rounded-2xl border border-emerald-200 shadow-2xs text-left hover:ring-2 hover:ring-emerald-400 transition">
                            <p class="text-[11px] font-bold text-emerald-700">Hadir / Mengajar</p>
                            <p class="text-2xl font-black text-emerald-600 mt-0.5"><?= $stat_kbm['hadir'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('mengajar', 'sakit')" class="bg-white p-3.5 rounded-2xl border border-amber-200 shadow-2xs text-left hover:ring-2 hover:ring-amber-400 transition">
                            <p class="text-[11px] font-bold text-amber-700">Sakit</p>
                            <p class="text-2xl font-black text-amber-600 mt-0.5"><?= $stat_kbm['sakit'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('mengajar', 'izin')" class="bg-white p-3.5 rounded-2xl border border-sky-200 shadow-2xs text-left hover:ring-2 hover:ring-sky-400 transition">
                            <p class="text-[11px] font-bold text-sky-700">Izin</p>
                            <p class="text-2xl font-black text-sky-600 mt-0.5"><?= $stat_kbm['izin'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('mengajar', 'alpa')" class="bg-white p-3.5 rounded-2xl border border-rose-200 shadow-2xs text-left hover:ring-2 hover:ring-rose-400 transition">
                            <p class="text-[11px] font-bold text-rose-700">Alpa / Belum Isi</p>
                            <p class="text-2xl font-black text-rose-600 mt-0.5"><?= $stat_kbm['alpa'] ?></p>
                        </button>
                    </div>

                    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                        <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <h3 class="font-extrabold text-sm text-slate-800">Jurnal Mengajar (Ustadz, Ustadzah, Tutor, Trainer)</h3>
                                <p class="text-[11px] text-slate-500">Gabungan data presensi scan mengajar & pengisian jurnal KBM tanggal <?= $tanggal_indo ?>.</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <button type="button" onclick="filterTable('mengajar', 'all')" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold">Semua</button>
                                <input type="text" oninput="searchTable('mengajar', this.value)" placeholder="Cari nama pengajar / mapel..." class="px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:ring-2 focus:ring-[#0b8478] focus:outline-none">
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-slate-100 text-xs" id="table-mengajar">
                                <thead class="bg-slate-50 text-slate-500">
                                    <tr>
                                        <th class="px-4 py-3 text-left font-bold">Pengajar & Peran</th>
                                        <th class="px-4 py-3 text-left font-bold">Jadwal Hari Ini (<?= $hari_indo ?>)</th>
                                        <th class="px-4 py-3 text-left font-bold">Realisasi Jurnal & Scan KBM</th>
                                        <th class="px-4 py-3 text-center font-bold">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <?php if (empty($list_pengajar)): ?>
                                        <tr><td colspan="4" class="px-4 py-8 text-center text-slate-400">Belum ada data pengajar.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($list_pengajar as $row): ?>
                                        <tr class="monitor-row-mengajar hover:bg-slate-50/70 transition"
                                            data-status="<?= htmlspecialchars($row['status_key']) ?>"
                                            data-search="<?= strtolower(htmlspecialchars($row['nama'] . ' ' . $row['role'])) ?>">
                                            <td class="px-4 py-3 align-top">
                                                <div class="font-bold text-slate-800"><?= htmlspecialchars($row['nama']) ?></div>
                                                <div class="text-[10px] text-slate-500 uppercase tracking-wide"><?= htmlspecialchars($row['role']) ?></div>
                                            </td>
                                            <td class="px-4 py-3 align-top">
                                                <?php if (empty($row['jadwals'])): ?>
                                                    <span class="text-slate-400 italic">Tidak ada jadwal di sistem</span>
                                                <?php else: ?>
                                                    <div class="space-y-1">
                                                        <?php foreach ($row['jadwals'] as $jd): ?>
                                                            <div class="text-[11px] bg-slate-50 px-2 py-1 rounded-lg border border-slate-200/70">
                                                                <span class="font-bold text-[#0b8478]">Jam <?= (int)$jd['jam_ke'] ?>:</span>
                                                                <?= htmlspecialchars($jd['nama_mapel'] ?? '-') ?> (<?= htmlspecialchars($jd['nama_kelas'] ?? '-') ?>)
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-4 py-3 align-top">
                                                <?php if (!empty($row['izin_info'])): ?>
                                                    <div class="text-[11px] font-semibold text-sky-700"><?= htmlspecialchars($row['izin_info']) ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($row['jam_kbm'])): ?>
                                                    <div class="flex flex-wrap gap-1 mb-1">
                                                        <?php foreach ($row['jam_kbm'] as $jk): ?>
                                                            <span class="px-2 py-0.5 bg-teal-50 text-teal-800 border border-teal-200 rounded text-[10px] font-mono font-bold"><?= htmlspecialchars($jk) ?></span>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($row['jurnals'])): ?>
                                                    <div class="space-y-1">
                                                        <?php foreach ($row['jurnals'] as $jm): ?>
                                                            <div class="text-[11px] text-slate-700 bg-emerald-50/50 px-2 py-1 rounded-lg border border-emerald-100">
                                                                <strong><?= htmlspecialchars($jm['mata_pelajaran']) ?> (<?= htmlspecialchars($jm['kelas']) ?>):</strong>
                                                                <?= htmlspecialchars($jm['materi']) ?>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php elseif (empty($row['jam_kbm']) && empty($row['izin_info'])): ?>
                                                    <span class="text-slate-400 italic">Belum ada scan / jurnal KBM</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-4 py-3 text-center align-top">
                                                <span class="inline-block px-2.5 py-1 rounded-full text-[11px] font-bold border <?= $row['badge_class'] ?>">
                                                    <?= htmlspecialchars($row['status_label']) ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 3: ABSENSI SANTRI (Hadir, Sakit, Izin, Alpa)          -->
                <!-- ========================================================= -->
                <section id="panel-santri" class="space-y-4 hidden">
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <button type="button" onclick="filterTable('santri', 'hadir')" class="bg-white p-3.5 rounded-2xl border border-emerald-200 shadow-2xs text-left hover:ring-2 hover:ring-emerald-400 transition">
                            <p class="text-[11px] font-bold text-emerald-700">Hadir</p>
                            <p class="text-2xl font-black text-emerald-600 mt-0.5"><?= $stat_santri['hadir'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('santri', 'sakit')" class="bg-white p-3.5 rounded-2xl border border-amber-200 shadow-2xs text-left hover:ring-2 hover:ring-amber-400 transition">
                            <p class="text-[11px] font-bold text-amber-700">Sakit</p>
                            <p class="text-2xl font-black text-amber-600 mt-0.5"><?= $stat_santri['sakit'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('santri', 'izin')" class="bg-white p-3.5 rounded-2xl border border-sky-200 shadow-2xs text-left hover:ring-2 hover:ring-sky-400 transition">
                            <p class="text-[11px] font-bold text-sky-700">Izin</p>
                            <p class="text-2xl font-black text-sky-600 mt-0.5"><?= $stat_santri['izin'] ?></p>
                        </button>
                        <button type="button" onclick="filterTable('santri', 'alpa')" class="bg-white p-3.5 rounded-2xl border border-rose-200 shadow-2xs text-left hover:ring-2 hover:ring-rose-400 transition">
                            <p class="text-[11px] font-bold text-rose-700">Alpa</p>
                            <p class="text-2xl font-black text-rose-600 mt-0.5"><?= $stat_santri['alpa'] ?></p>
                        </button>
                    </div>

                    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                        <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <h3 class="font-extrabold text-sm text-slate-800">Absensi Santri Aktif</h3>
                                <p class="text-[11px] text-slate-500">Terintegrasi dengan Jurnal Kesehatan Asrama (Sakit), Perizinan Santri (Izin), dan Jurnal Mengajar (Alpa).</p>
                            </div>
                            <div class="flex items-center gap-2 flex-wrap">
                                <button type="button" onclick="filterTable('santri', 'tidak_hadir')" class="px-3 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-xl text-xs font-bold">Sakit/Izin/Alpa Saja</button>
                                <button type="button" onclick="filterTable('santri', 'all')" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold">Semua</button>
                                <input type="text" oninput="searchTable('santri', this.value)" placeholder="Cari nama / kelas santri..." class="px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:ring-2 focus:ring-[#0b8478] focus:outline-none">
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-slate-100 text-xs" id="table-santri">
                                <thead class="bg-slate-50 text-slate-500">
                                    <tr>
                                        <th class="px-4 py-3 text-left font-bold">Nama Santri</th>
                                        <th class="px-4 py-3 text-left font-bold">Kelas & Kamar</th>
                                        <th class="px-4 py-3 text-left font-bold">Keterangan</th>
                                        <th class="px-4 py-3 text-center font-bold">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <?php if (empty($list_santri)): ?>
                                        <tr><td colspan="4" class="px-4 py-8 text-center text-slate-400">Belum ada data santri aktif.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($list_santri as $row): ?>
                                        <tr class="monitor-row-santri hover:bg-slate-50/70 transition"
                                            data-status="<?= htmlspecialchars($row['status_key']) ?>"
                                            data-search="<?= strtolower(htmlspecialchars($row['nama'] . ' ' . $row['kelas'] . ' ' . $row['kamar'])) ?>">
                                            <td class="px-4 py-3">
                                                <div class="font-bold text-slate-800"><?= htmlspecialchars($row['nama']) ?></div>
                                                <div class="text-[10px] text-slate-400 font-mono">NIS: <?= htmlspecialchars($row['nis']) ?></div>
                                            </td>
                                            <td class="px-4 py-3 font-semibold text-slate-700">
                                                <?= htmlspecialchars($row['kelas']) ?> • <span class="text-slate-500 font-normal">Kamar <?= htmlspecialchars($row['kamar']) ?></span>
                                            </td>
                                            <td class="px-4 py-3 text-slate-600 max-w-md"><?= htmlspecialchars($row['keterangan']) ?></td>
                                            <td class="px-4 py-3 text-center">
                                                <span class="inline-block px-2.5 py-1 rounded-full text-[11px] font-bold border <?= $row['badge_class'] ?>">
                                                    <?= htmlspecialchars($row['status_label']) ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

            </div>
        </main>
    </div>

    <script>
        const activeFilters = { pegawai: 'all', mengajar: 'all', santri: 'all' };
        const activeSearch = { pegawai: '', mengajar: '', santri: '' };

        function switchMonitorTab(tab) {
            ['pegawai', 'mengajar', 'santri'].forEach(t => {
                const panel = document.getElementById('panel-' + t);
                const btn = document.getElementById('tab-btn-' + t);
                if (t === tab) {
                    panel.classList.remove('hidden');
                    btn.className = 'flex-1 min-w-[180px] py-2.5 px-4 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-[#0b8478] text-white shadow-sm';
                } else {
                    panel.classList.add('hidden');
                    btn.className = 'flex-1 min-w-[180px] py-2.5 px-4 rounded-xl text-xs font-extrabold transition flex items-center justify-center gap-2 bg-slate-100 text-slate-600 hover:bg-slate-200';
                }
            });
        }

        function applyRowVisibility(group) {
            const rows = document.querySelectorAll('.monitor-row-' + group);
            const stFilter = activeFilters[group];
            const q = activeSearch[group];

            rows.forEach(row => {
                const st = row.getAttribute('data-status') || '';
                const isTelat = row.getAttribute('data-terlambat') === '1';
                const isPulangAwal = row.getAttribute('data-pulang-awal') === '1';
                const txt = row.getAttribute('data-search') || '';

                let matchStatus = (stFilter === 'all');
                if (stFilter === 'tidak_hadir') {
                    matchStatus = (st !== 'hadir');
                } else if (stFilter === 'pulang_awal' && group === 'pegawai') {
                    matchStatus = (st === 'pulang_awal' || isPulangAwal);
                } else if (stFilter !== 'all') {
                    matchStatus = (st === stFilter);
                }

                const matchSearch = (!q || txt.includes(q));
                row.style.display = (matchStatus && matchSearch) ? '' : 'none';
            });
        }

        function filterTable(group, status) {
            activeFilters[group] = status;
            applyRowVisibility(group);
        }

        function searchTable(group, query) {
            activeSearch[group] = (query || '').toLowerCase().trim();
            applyRowVisibility(group);
        }
    </script>
</body>
</html>
