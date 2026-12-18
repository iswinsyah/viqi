<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'koneksi.php';

// Check role: musyrif or super_admin
$user_roles = [];
if (isset($_SESSION['ustadz_role'])) {
    $user_roles = explode(',', $_SESSION['ustadz_role']);
}
$ustadz_id = isset($_SESSION['ustadz_id']) ? (int)$_SESSION['ustadz_id'] : 0;

$is_authorized = false;
$is_super_admin = ($ustadz_id === 9999);

$is_musyrif = false;
$is_musyrifah = false;
$is_kepala_asrama_rijal = false;
$is_kepala_asrama_nisa = false;

if ($is_super_admin) {
    $is_authorized = true;
}
foreach ($user_roles as $role) {
    $norm_role = str_replace([" ", "'"], ["_", ""], strtolower(trim($role)));
    if (in_array($norm_role, ['super_admin', 'kepala_mahad'])) {
        $is_authorized = true;
    }
    if ($norm_role === 'musyrif') {
        $is_authorized = true;
        $is_musyrif = true;
    }
    if ($norm_role === 'musyrifah') {
        $is_authorized = true;
        $is_musyrifah = true;
    }
    if ($norm_role === 'kepala_asrama' || $norm_role === 'kepala_asrama_rijal') {
        $is_authorized = true;
        $is_kepala_asrama_rijal = true;
    }
    if ($norm_role === 'kepala_asrama_nisa') {
        $is_authorized = true;
        $is_kepala_asrama_nisa = true;
    }
}

if (!$is_authorized) {
    die('Akses ditolak. Halaman ini khusus untuk Musyrif/Musyrifah dan Pengurus Asrama.');
}

$message = '';

// Self-healing tabel Kontrol Real-Time Musyrif
$conn->query("CREATE TABLE IF NOT EXISTS kontrol_ibadah_musyrif (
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

$active_tab = isset($_GET['tab']) && $_GET['tab'] === 'kontrol_realtime' ? 'kontrol_realtime' : 'validasi';
$kontrol_tanggal = isset($_GET['tanggal']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tanggal']) ? $_GET['tanggal'] : date('Y-m-d');

// Handle Validation Actions (Approve / Reject / Bulk Approve / Kontrol Real-Time)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action_val'])) {
        $action = $_POST['action_val'];

        if ($action === 'simpan_kontrol_realtime') {
            $active_tab = 'kontrol_realtime';
            $tgl_post = isset($_POST['kontrol_tanggal']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['kontrol_tanggal']) ? $_POST['kontrol_tanggal'] : date('Y-m-d');
            $kontrol_tanggal = $tgl_post;
            $gps_lat = $conn->real_escape_string(trim($_POST['gps_lat'] ?? ''));
            $gps_lng = $conn->real_escape_string(trim($_POST['gps_lng'] ?? ''));
            $santri_ids_post = $_POST['santri_ids'] ?? [];
            $tahajud_arr = $_POST['tahajud_witir'] ?? [];
            $subuh_arr = $_POST['subuh_tepat'] ?? [];
            $antitidur_arr = $_POST['anti_tidur_pagi'] ?? [];
            $catatan_arr = $_POST['catatan_kontrol'] ?? [];

            $saved_cnt = 0;
            foreach ($santri_ids_post as $sid_raw) {
                $sid = (int)$sid_raw;
                if ($sid <= 0) continue;
                $t_val = in_array($tahajud_arr[$sid] ?? '', ['Ya', 'Tidak', 'Sakit'], true) ? $tahajud_arr[$sid] : 'Ya';
                $s_val = in_array($subuh_arr[$sid] ?? '', ['Masjid', 'Telat', 'Tidak', 'Sakit'], true) ? $subuh_arr[$sid] : 'Masjid';
                $a_val = in_array($antitidur_arr[$sid] ?? '', ['Aktif', 'Tidur Lagi', 'Sakit'], true) ? $antitidur_arr[$sid] : 'Aktif';
                $cat_val = $conn->real_escape_string(trim($catatan_arr[$sid] ?? ''));

                $sql_k = "INSERT INTO kontrol_ibadah_musyrif (tanggal, santri_id, musyrif_id, tahajud_witir, subuh_tepat, anti_tidur_pagi, catatan, gps_lat, gps_lng, waktu_input)
                          VALUES ('$tgl_post', $sid, $ustadz_id, '$t_val', '$s_val', '$a_val', '$cat_val', '$gps_lat', '$gps_lng', NOW())
                          ON DUPLICATE KEY UPDATE
                            musyrif_id = VALUES(musyrif_id),
                            tahajud_witir = VALUES(tahajud_witir),
                            subuh_tepat = VALUES(subuh_tepat),
                            anti_tidur_pagi = VALUES(anti_tidur_pagi),
                            catatan = VALUES(catatan),
                            gps_lat = IF(VALUES(gps_lat) != '', VALUES(gps_lat), gps_lat),
                            gps_lng = IF(VALUES(gps_lng) != '', VALUES(gps_lng), gps_lng),
                            waktu_input = NOW()";
                if ($conn->query($sql_k)) {
                    $saved_cnt++;
                }
            }
            $gps_info = ($gps_lat !== '' && $gps_lng !== '') ? " (GPS: $gps_lat, $gps_lng)" : '';
            $message = '<div class="bg-emerald-50 border-l-4 border-emerald-500 text-emerald-800 p-4 rounded-r-xl shadow-sm mb-6 flex items-center justify-between"><div><i class="fas fa-check-circle mr-2 text-emerald-500"></i>Kontrol real-time <b>' . $saved_cnt . ' santri</b> berhasil disimpan pada <b>' . date('H:i:s') . '</b>' . htmlspecialchars($gps_info) . '.</div><button onclick="this.parentElement.remove()"><i class="fas fa-times"></i></button></div>';
        }
        elseif ($action === 'single') {
            $id = (int)$_POST['ibadah_id'];
            $status = $conn->real_escape_string($_POST['status_validasi']);
            $catatan = $conn->real_escape_string($_POST['catatan_musyrif'] ?? '');

            $conn->query("UPDATE ibadah_harian_santri SET status_validasi = '$status', catatan_musyrif = '$catatan', validated_by = $ustadz_id, validated_at = NOW() WHERE id = $id");
            $message = '<div class="bg-emerald-50 border-l-4 border-emerald-500 text-emerald-800 p-4 rounded-r-xl shadow-sm mb-6 flex items-center justify-between"><div><i class="fas fa-check-circle mr-2 text-emerald-500"></i>Status validasi berhasil diperbarui!</div><button onclick="this.parentElement.remove()"><i class="fas fa-times"></i></button></div>';
        }
        elseif ($action === 'bulk_approve') {
            $ids = $_POST['ibadah_ids'] ?? [];
            if (!empty($ids)) {
                $clean_ids = implode(',', array_map('intval', $ids));
                $conn->query("UPDATE ibadah_harian_santri SET status_validasi = 'Disetujui', validated_by = $ustadz_id, validated_at = NOW() WHERE id IN ($clean_ids)");
                $message = '<div class="bg-emerald-50 border-l-4 border-emerald-500 text-emerald-800 p-4 rounded-r-xl shadow-sm mb-6 flex items-center justify-between"><div><i class="fas fa-check-circle mr-2 text-emerald-500"></i>Berhasil menyetujui semua laporan ibadah yang dipilih!</div><button onclick="this.parentElement.remove()"><i class="fas fa-times"></i></button></div>';
            }
        }
    }
}

// Query Santri Binaan Musyrif / Musyrifah from Manajemen Halaqoh
$norm_roles = array_map(function($r) {
    return str_replace([" ", "'"], ["_", ""], strtolower(trim($r)));
}, $user_roles);
$is_admin_or_kepala = $is_super_admin || !empty(array_intersect($norm_roles, ['super_admin', 'kepala_mahad']));

$santri_binaan_ids = [];
$gender_filter_sql = "";

if (!$is_admin_or_kepala) {
    if ($is_musyrif || $is_musyrifah) {
        // Musyrif / Musyrifah: see only their assigned halaqoh group members
        $res_sb = $conn->query("
            SELECT DISTINCT s.id 
            FROM buku_induk_santri s 
            JOIN halaqoh_anggota a ON s.id = a.santri_id 
            JOIN halaqoh_grup g ON a.grup_id = g.id 
            WHERE g.musyrif_id = $ustadz_id AND s.status_santri = 'Aktif'
        ");
        if ($res_sb) {
            while ($r = $res_sb->fetch_assoc()) $santri_binaan_ids[] = $r['id'];
        }
    } elseif ($is_kepala_asrama_rijal) {
        $gender_filter_sql = " AND (s.jenis_kelamin = 'Laki-laki' OR s.jenis_kelamin IS NULL)";
        $res_sb = $conn->query("SELECT id FROM buku_induk_santri WHERE status_santri = 'Aktif'");
        if ($res_sb) {
            while ($r = $res_sb->fetch_assoc()) $santri_binaan_ids[] = $r['id'];
        }
    } elseif ($is_kepala_asrama_nisa) {
        $gender_filter_sql = " AND s.jenis_kelamin = 'Perempuan'";
        $res_sb = $conn->query("SELECT id FROM buku_induk_santri WHERE status_santri = 'Aktif'");
        if ($res_sb) {
            while ($r = $res_sb->fetch_assoc()) $santri_binaan_ids[] = $r['id'];
        }
    }
}

// Build SQL Query for Ibadah Harian Records
$where_clause = "WHERE 1=1";
if (!$is_admin_or_kepala) {
    if (!empty($santri_binaan_ids)) {
        $sb_str = implode(',', $santri_binaan_ids);
        $where_clause .= " AND i.santri_id IN ($sb_str)";
    } else {
        $where_clause .= " AND 1=0"; // Prevent unassigned students from leaking
    }
}
if (!empty($gender_filter_sql)) {
    $where_clause .= $gender_filter_sql;
}

$status_filter = $_GET['status'] ?? 'Pending';
$query_status = "";
if (in_array($status_filter, ['Pending', 'Disetujui', 'Ditolak'])) {
    $query_status = " AND i.status_validasi = '$status_filter'";
}

$query = "
    SELECT i.*, s.nama_lengkap, s.kelas_sekarang, s.jenis_kelamin 
    FROM ibadah_harian_santri i 
    JOIN buku_induk_santri s ON i.santri_id = s.id 
    $where_clause $query_status
    ORDER BY i.tanggal DESC, i.created_at DESC
";
$res_data = $conn->query($query);

// Stats
$res_p = $conn->query("SELECT COUNT(*) as total FROM ibadah_harian_santri i JOIN buku_induk_santri s ON i.santri_id = s.id $where_clause AND i.status_validasi='Pending'");
$total_pending = ($res_p) ? $res_p->fetch_assoc()['total'] : 0;

$res_a = $conn->query("SELECT COUNT(*) as total FROM ibadah_harian_santri i JOIN buku_induk_santri s ON i.santri_id = s.id $where_clause AND i.status_validasi='Disetujui'");
$total_disetujui = ($res_a) ? $res_a->fetch_assoc()['total'] : 0;

// Data untuk Tab Kontrol Real-Time & Matching
$kontrol_rows = [];
if ($active_tab === 'kontrol_realtime') {
    $where_santri = "WHERE s.status_santri = 'Aktif'";
    if (!$is_admin_or_kepala) {
        if (!empty($santri_binaan_ids)) {
            $where_santri .= " AND s.id IN (" . implode(',', $santri_binaan_ids) . ")";
        } else {
            $where_santri .= " AND 1=0";
        }
    }
    if (!empty($gender_filter_sql)) {
        $where_santri .= $gender_filter_sql;
    }
    $tgl_esc = $conn->real_escape_string($kontrol_tanggal);
    $sql_kr = "SELECT s.id AS santri_id, s.nama_lengkap, s.kelas_sekarang, s.jenis_kelamin,
                      k.id AS kontrol_id, k.tahajud_witir, k.subuh_tepat, k.anti_tidur_pagi, k.catatan AS kontrol_catatan, k.waktu_input, k.gps_lat, k.gps_lng,
                      i.id AS ibadah_id, i.sholat_tahajud, i.sholat_witir, i.sholat_subuh, i.status_validasi
               FROM buku_induk_santri s
               LEFT JOIN kontrol_ibadah_musyrif k ON k.santri_id = s.id AND k.tanggal = '$tgl_esc'
               LEFT JOIN ibadah_harian_santri i ON i.santri_id = s.id AND i.tanggal = '$tgl_esc'
               $where_santri
               ORDER BY s.nama_lengkap ASC";
    $res_kr = $conn->query($sql_kr);
    if ($res_kr) {
        while ($rkr = $res_kr->fetch_assoc()) {
            $kontrol_rows[] = $rkr;
        }
    }
}

$active_menu = 'validasi_ibadah_musyrif';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Validasi Ibadah Harian Santri | Ruang Asatidz</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Plus Jakarta Sans', sans-serif; }</style>
</head>
<body class="bg-slate-50 font-sans antialiased text-slate-800 flex h-screen overflow-hidden">
    
    <?php include 'sidebar-hr.php'; ?>

    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        
        <header class="h-16 bg-white border-b border-slate-200 shadow-sm flex items-center justify-between px-6 z-10 flex-shrink-0">
            <div class="flex items-center">
                <button id="open-sidebar-hr" class="text-slate-500 hover:text-slate-700 md:hidden mr-4 focus:outline-none">
                    <i class="fas fa-bars text-xl"></i>
                </button>
                <h2 class="font-bold text-slate-800 text-base sm:text-lg flex items-center gap-2">
                    <span class="bg-emerald-100 text-emerald-800 px-2.5 py-1 rounded-lg text-xs font-extrabold uppercase tracking-wide">
                        <i class="fas fa-user-check mr-1"></i>Musyrif Validasi
                    </span>
                    <span>SADIGS 4.0</span>
                </h2>
            </div>
            <div class="flex items-center space-x-3">
                <span class="hidden sm:inline-block text-xs font-semibold text-slate-500 bg-slate-100 px-3 py-1.5 rounded-full">
                    <i class="fas fa-calendar-day mr-1.5 text-emerald-600"></i><?= date('d F Y') ?>
                </span>
            </div>
        </header>

        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-slate-50 p-4 sm:p-6 lg:p-8">
            
            <div class="mb-6 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <div>
                    <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-gradient-to-tr from-emerald-600 to-teal-600 flex items-center justify-center text-white shadow-md shadow-emerald-200">
                            <i class="fas fa-tasks text-lg"></i>
                        </div>
                        <span>Validasi Ibadah Harian Santri Binaan</span>
                    </h1>
                    <p class="text-xs sm:text-sm text-slate-500 mt-1">Pemantauan dan verifikasi kejujuran ibadah harian santri oleh Musyrif Pembina</p>
                </div>
            </div>

            <!-- STATISTIC & FILTER TABS -->
            <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
                <div class="flex flex-wrap items-center gap-2">
                    <a href="?tab=kontrol_realtime&tanggal=<?= urlencode($kontrol_tanggal) ?>" class="px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center gap-2 <?= ($active_tab === 'kontrol_realtime') ? 'bg-teal-700 text-white shadow-md shadow-teal-200' : 'bg-white text-teal-700 border border-teal-200 hover:bg-teal-50' ?>">
                        <i class="fas fa-bolt"></i>
                        <span>Kontrol Real-Time &amp; Matching</span>
                    </a>
                    <a href="?status=Pending" class="px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center gap-2 <?= ($active_tab === 'validasi' && $status_filter === 'Pending') ? 'bg-amber-500 text-white shadow-md shadow-amber-200' : 'bg-white text-slate-600 border hover:bg-slate-50' ?>">
                        <i class="fas fa-clock"></i>
                        <span>Pending Validasi (<?= number_format($total_pending) ?>)</span>
                    </a>
                    <a href="?status=Disetujui" class="px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center gap-2 <?= ($active_tab === 'validasi' && $status_filter === 'Disetujui') ? 'bg-emerald-600 text-white shadow-md shadow-emerald-200' : 'bg-white text-slate-600 border hover:bg-slate-50' ?>">
                        <i class="fas fa-check-circle"></i>
                        <span>Disetujui (<?= number_format($total_disetujui) ?>)</span>
                    </a>
                    <a href="?status=Ditolak" class="px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center gap-2 <?= ($active_tab === 'validasi' && $status_filter === 'Ditolak') ? 'bg-rose-600 text-white shadow-md shadow-rose-200' : 'bg-white text-slate-600 border hover:bg-slate-50' ?>">
                        <i class="fas fa-times-circle"></i>
                        <span>Ditolak / Catatan</span>
                    </a>
                </div>
            </div>

            <?= $message ?>

            <?php if ($active_tab === 'kontrol_realtime'): ?>
            <!-- KONTROL REAL-TIME MUSYRIF & AUTO-MATCHING MUTABA'AH SANTRI -->
            <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden mb-8">
                <div class="px-6 py-4 bg-teal-50/70 border-b border-teal-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h3 class="font-extrabold text-teal-900 text-sm flex items-center gap-2">
                            <i class="fas fa-user-shield text-teal-600"></i>
                            Form Kontrol Ibadah Pagi Real-Time &amp; Matching Mutaba'ah
                        </h3>
                        <p class="text-[11px] text-teal-700 mt-0.5">Default semua santri Hadir/Aktif. Cukup ubah santri yang Tidak Hadir / Telat / Tidur Lagi / Sakit, lalu simpan. Jika berbeda dengan isian malam santri, <b>Data Musyrif</b> menjadi acuan utama.</p>
                    </div>
                    <form method="GET" class="flex items-center gap-2">
                        <input type="hidden" name="tab" value="kontrol_realtime">
                        <input type="date" name="tanggal" value="<?= htmlspecialchars($kontrol_tanggal) ?>" onchange="this.form.submit()" class="px-3 py-1.5 text-xs font-bold border border-teal-200 rounded-lg bg-white text-slate-700">
                    </form>
                </div>

                <form method="POST" id="form-kontrol-realtime">
                    <input type="hidden" name="action_val" value="simpan_kontrol_realtime">
                    <input type="hidden" name="kontrol_tanggal" value="<?= htmlspecialchars($kontrol_tanggal) ?>">
                    <input type="hidden" name="gps_lat" id="gps_lat_input" value="">
                    <input type="hidden" name="gps_lng" id="gps_lng_input" value="">

                    <div class="px-6 py-3 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-2 text-xs">
                            <span id="gps-badge" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-amber-100 text-amber-800 font-semibold">
                                <i class="fas fa-location-dot"></i> Mendeteksi GPS...
                            </span>
                            <span class="text-slate-500">Total Santri: <b><?= count($kontrol_rows) ?></b></span>
                        </div>
                        <button type="submit" class="bg-teal-700 hover:bg-teal-800 text-white font-bold px-5 py-2 rounded-xl text-xs shadow transition flex items-center gap-2">
                            <i class="fas fa-save"></i> Simpan Kontrol Real-Time
                        </button>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse text-xs">
                            <thead>
                                <tr class="bg-slate-50 text-slate-600 uppercase tracking-wider border-b border-slate-200 font-bold text-[11px]">
                                    <th class="px-4 py-3">Santri</th>
                                    <th class="px-3 py-3">Tahajud &amp; Witir</th>
                                    <th class="px-3 py-3">Subuh Berjamaah</th>
                                    <th class="px-3 py-3">Anti-Tidur Pagi</th>
                                    <th class="px-3 py-3">Catatan</th>
                                    <th class="px-4 py-3">Matching vs Mutaba'ah Santri</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <?php if (empty($kontrol_rows)): ?>
                                    <tr><td colspan="6" class="px-6 py-10 text-center text-slate-400">Tidak ada data santri aktif untuk dikontrol.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($kontrol_rows as $kr):
                                        $sid = (int)$kr['santri_id'];
                                        $val_tahajud = $kr['tahajud_witir'] ?? 'Ya';
                                        $val_subuh = $kr['subuh_tepat'] ?? 'Masjid';
                                        $val_antitidur = $kr['anti_tidur_pagi'] ?? 'Aktif';
                                        $has_musyrif = !empty($kr['kontrol_id']);
                                        $has_santri = !empty($kr['ibadah_id']);

                                        // Hitung status matching
                                        $match_html = '';
                                        if (!$has_musyrif) {
                                            $match_html = '<span class="inline-flex items-center px-2.5 py-1 rounded-full bg-slate-100 text-slate-600 font-semibold text-[11px]">Belum Diinput Musyrif</span>';
                                        } elseif (!$has_santri) {
                                            $match_html = '<span class="inline-flex items-center px-2.5 py-1 rounded-full bg-sky-50 text-sky-700 border border-sky-200 font-semibold text-[11px]"><i class="fas fa-lock mr-1"></i> Terkunci (' . date('H:i', strtotime($kr['waktu_input'])) . ') • Menunggu Santri</span>';
                                        } else {
                                            $diffs = [];
                                            $s_tahajud = ((int)$kr['sholat_tahajud'] === 1 || (int)$kr['sholat_witir'] === 1);
                                            if ($val_tahajud === 'Tidak' && $s_tahajud) {
                                                $diffs[] = 'Tahajud: Santri=Ya, Musyrif=Tidak';
                                            }
                                            $s_subuh = $kr['sholat_subuh'] ?? '';
                                            if (($val_subuh === 'Tidak' || $val_subuh === 'Telat') && $s_subuh === 'Jamaah di Masjid') {
                                                $diffs[] = 'Subuh: Santri=Masjid, Musyrif=' . $val_subuh;
                                            }
                                            if (empty($diffs)) {
                                                $match_html = '<span class="inline-flex items-center px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold text-[11px]"><i class="fas fa-check-double mr-1"></i> FIX (Cocok)</span>';
                                            } else {
                                                $match_html = '<div class="space-y-1"><span class="inline-flex items-center px-2.5 py-1 rounded-full bg-rose-100 text-rose-800 border border-rose-200 font-bold text-[11px]"><i class="fas fa-exclamation-triangle mr-1"></i> SELISIH (Acuan: Musyrif)</span><div class="text-[10px] text-rose-700 font-medium">' . htmlspecialchars(implode(' | ', $diffs)) . '</div></div>';
                                            }
                                        }
                                    ?>
                                    <tr class="hover:bg-slate-50/80">
                                        <td class="px-4 py-3">
                                            <input type="hidden" name="santri_ids[]" value="<?= $sid ?>">
                                            <div class="font-bold text-slate-800"><?= htmlspecialchars($kr['nama_lengkap']) ?></div>
                                            <div class="text-[10px] text-slate-500"><?= htmlspecialchars($kr['kelas_sekarang'] ?: '-') ?></div>
                                        </td>
                                        <td class="px-3 py-3">
                                            <select name="tahajud_witir[<?= $sid ?>]" class="px-2 py-1.5 rounded-lg border border-slate-300 bg-white font-semibold text-xs">
                                                <option value="Ya" <?= $val_tahajud === 'Ya' ? 'selected' : '' ?>>Ya (Ikut)</option>
                                                <option value="Tidak" <?= $val_tahajud === 'Tidak' ? 'selected' : '' ?>>Tidak</option>
                                                <option value="Sakit" <?= $val_tahajud === 'Sakit' ? 'selected' : '' ?>>Sakit / Udzur</option>
                                            </select>
                                        </td>
                                        <td class="px-3 py-3">
                                            <select name="subuh_tepat[<?= $sid ?>]" class="px-2 py-1.5 rounded-lg border border-slate-300 bg-white font-semibold text-xs">
                                                <option value="Masjid" <?= $val_subuh === 'Masjid' ? 'selected' : '' ?>>Masjid Tepat</option>
                                                <option value="Telat" <?= $val_subuh === 'Telat' ? 'selected' : '' ?>>Masjid Telat</option>
                                                <option value="Tidak" <?= $val_subuh === 'Tidak' ? 'selected' : '' ?>>Tidak</option>
                                                <option value="Sakit" <?= $val_subuh === 'Sakit' ? 'selected' : '' ?>>Sakit / Udzur</option>
                                            </select>
                                        </td>
                                        <td class="px-3 py-3">
                                            <select name="anti_tidur_pagi[<?= $sid ?>]" class="px-2 py-1.5 rounded-lg border border-slate-300 bg-white font-semibold text-xs">
                                                <option value="Aktif" <?= $val_antitidur === 'Aktif' ? 'selected' : '' ?>>Aktif (Tdk Tidur)</option>
                                                <option value="Tidur Lagi" <?= $val_antitidur === 'Tidur Lagi' ? 'selected' : '' ?>>Tidur Lagi</option>
                                                <option value="Sakit" <?= $val_antitidur === 'Sakit' ? 'selected' : '' ?>>Sakit (UKS)</option>
                                            </select>
                                        </td>
                                        <td class="px-3 py-3">
                                            <input type="text" name="catatan_kontrol[<?= $sid ?>]" value="<?= htmlspecialchars($kr['kontrol_catatan'] ?? '') ?>" placeholder="Opsional..." class="w-32 px-2 py-1.5 rounded-lg border border-slate-200 text-xs">
                                        </td>
                                        <td class="px-4 py-3">
                                            <?= $match_html ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
            </div>
            <?php else: ?>
            <!-- TABLE WITH BULK ACTION -->
            <form method="POST">
                <input type="hidden" name="action_val" value="bulk_approve">

                <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden mb-8">
                    <div class="px-6 py-4 bg-slate-50 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div class="flex items-center gap-3">
                            <input type="checkbox" id="select_all" onclick="toggleSelectAll(this)" class="rounded text-emerald-600 focus:ring-emerald-500 w-4 h-4 cursor-pointer">
                            <label for="select_all" class="text-xs font-bold text-slate-700 cursor-pointer">Pilih Semua</label>
                        </div>
                        <?php if ($status_filter === 'Pending'): ?>
                            <button type="submit" onclick="return confirm('Setujui semua laporan ibadah yang dipilih?')" class="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold px-4 py-2 rounded-lg shadow transition flex items-center gap-1.5">
                                <i class="fas fa-check-double"></i> Setujui Pilihan Pending
                            </button>
                        <?php endif; ?>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="bg-slate-100/70 border-b border-slate-200 text-slate-600 uppercase text-[11px] font-bold tracking-wider">
                                    <th class="py-3.5 px-4 text-center">#</th>
                                    <th class="py-3.5 px-6">Santri & Tanggal</th>
                                    <th class="py-3.5 px-6">Rincian Sholat Wajib</th>
                                    <th class="py-3.5 px-6">Sholat Sunnah & Puasa</th>
                                    <th class="py-3.5 px-6">Status Validasi</th>
                                    <th class="py-3.5 px-6 text-center">Aksi Musyrif</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 text-xs sm:text-sm">
                                <?php if ($res_data && $res_data->num_rows > 0): ?>
                                    <?php while ($row = $res_data->fetch_assoc()): ?>
                                        <tr class="hover:bg-slate-50 transition">
                                            <td class="py-3.5 px-4 text-center align-top">
                                                <input type="checkbox" name="ibadah_ids[]" value="<?= $row['id'] ?>" class="item-checkbox rounded text-emerald-600 focus:ring-emerald-500 w-4 h-4 cursor-pointer">
                                            </td>
                                            <td class="py-3.5 px-6 align-top">
                                                <div class="font-bold text-slate-900 text-sm flex items-center gap-2 flex-wrap">
                                                    <i class="fas fa-user-circle text-emerald-600"></i>
                                                    <span><?= htmlspecialchars($row['nama_lengkap']) ?></span>
                                                    <?php if (isset($row['is_haid']) && $row['is_haid'] == 1): ?>
                                                        <span class="bg-pink-100 text-pink-700 text-[10px] font-bold px-2 py-0.5 rounded-full flex items-center gap-1">
                                                            <i class="fas fa-venus text-[8px]"></i> Haid
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="text-[11px] text-slate-500 mt-1">
                                                    <i class="far fa-calendar-alt text-emerald-600 mr-1"></i><b><?= date('d M Y', strtotime($row['tanggal'])) ?></b>
                                                </div>
                                            </td>
                                            <td class="py-3.5 px-6 align-top text-xs space-y-1">
                                                <div><b>Subuh:</b> <span class="text-emerald-700 font-medium"><?= htmlspecialchars($row['sholat_subuh']) ?></span></div>
                                                <div><b>Dhuhur:</b> <span class="text-emerald-700 font-medium"><?= htmlspecialchars($row['sholat_dhuhur']) ?></span></div>
                                                <div><b>Ashar:</b> <span class="text-emerald-700 font-medium"><?= htmlspecialchars($row['sholat_ashar']) ?></span></div>
                                                <div><b>Maghrib:</b> <span class="text-emerald-700 font-medium"><?= htmlspecialchars($row['sholat_maghrib']) ?></span></div>
                                                <div><b>Isya:</b> <span class="text-emerald-700 font-medium"><?= htmlspecialchars($row['sholat_isya']) ?></span></div>
                                            </td>
                                            <td class="py-3.5 px-6 align-top text-xs space-y-1">
                                                <div class="flex flex-wrap gap-1">
                                                    <?php if($row['sholat_tahajud']): ?><span class="bg-indigo-50 text-indigo-700 px-2 py-0.5 rounded font-semibold text-[10px]">Tahajud</span><?php endif; ?>
                                                    <?php if($row['sholat_witir']): ?><span class="bg-purple-50 text-purple-700 px-2 py-0.5 rounded font-semibold text-[10px]">Witir</span><?php endif; ?>
                                                    <?php if($row['sholat_dhuha']): ?><span class="bg-amber-50 text-amber-700 px-2 py-0.5 rounded font-semibold text-[10px]">Dhuha</span><?php endif; ?>
                                                    <?php if($row['puasa_senin'] || $row['puasa_kamis']): ?><span class="bg-emerald-50 text-emerald-700 px-2 py-0.5 rounded font-semibold text-[10px]">Puasa Sunnah</span><?php endif; ?>
                                                </div>
                                            </td>
                                            <td class="py-3.5 px-6 align-top">
                                                <?php
                                                $st = $row['status_validasi'];
                                                if ($st === 'Disetujui') echo '<span class="bg-emerald-100 text-emerald-800 border border-emerald-300 px-2.5 py-1 rounded-lg text-xs font-bold"><i class="fas fa-check-circle mr-1"></i>Disetujui</span>';
                                                elseif ($st === 'Ditolak') echo '<span class="bg-rose-100 text-rose-800 border border-rose-300 px-2.5 py-1 rounded-lg text-xs font-bold"><i class="fas fa-times-circle mr-1"></i>Ditolak</span>';
                                                else echo '<span class="bg-amber-100 text-amber-800 border border-amber-300 px-2.5 py-1 rounded-lg text-xs font-bold"><i class="fas fa-clock mr-1"></i>Pending</span>';
                                                ?>
                                                <?php if(!empty($row['catatan_musyrif'])): ?>
                                                    <div class="text-[11px] text-rose-600 mt-1 italic">"<?= htmlspecialchars($row['catatan_musyrif']) ?>"</div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="py-3.5 px-6 align-top text-center">
                                                <!-- BUTTON TRIGGER VALIDATION MODAL -->
                                                <button type="button" onclick="openModal(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['nama_lengkap'])) ?>', '<?= $row['status_validasi'] ?>', '<?= htmlspecialchars(addslashes($row['catatan_musyrif'] ?? '')) ?>')" 
                                                    class="bg-blue-50 text-blue-600 hover:bg-blue-600 hover:text-white px-3 py-1.5 rounded-lg text-xs font-bold transition">
                                                    <i class="fas fa-edit mr-1"></i> Validasi
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="py-10 text-center text-slate-400 italic">Tidak ada data laporan ibadah harian dengan status <b><?= htmlspecialchars($status_filter) ?></b>.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </form>
            <?php endif; ?>

        </main>
    </div>

    <!-- VALIDATION MODAL -->
    <div id="validasiModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-md overflow-hidden">
            <div class="px-6 py-4 bg-emerald-800 text-white flex items-center justify-between">
                <h3 class="font-bold text-base flex items-center gap-2">
                    <i class="fas fa-clipboard-check text-emerald-300"></i>
                    <span>Validasi Ibadah Santri</span>
                </h3>
                <button type="button" onclick="closeModal()" class="text-emerald-200 hover:text-white"><i class="fas fa-times"></i></button>
            </div>
            <form method="POST" class="p-6">
                <input type="hidden" name="action_val" value="single">
                <input type="hidden" name="ibadah_id" id="modal_ibadah_id">

                <div class="mb-4">
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Nama Santri</label>
                    <div id="modal_santri_nama" class="font-bold text-slate-900 text-sm bg-slate-100 px-3 py-2 rounded-lg"></div>
                </div>

                <div class="mb-4">
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-2">Keputusan Validasi <span class="text-rose-500">*</span></label>
                    <select name="status_validasi" id="modal_status_validasi" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl focus:ring-2 focus:ring-emerald-500 text-sm">
                        <option value="Disetujui">Disetujui (Sesuai & Jujur)</option>
                        <option value="Ditolak">Ditolak (Tidak Sesuai / Perlu Diperbaiki)</option>
                        <option value="Pending">Pending (Menunggu Peninjauan)</option>
                    </select>
                </div>

                <div class="mb-6">
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-2">Catatan Musyrif (Bimbingan / Solusi)</label>
                    <textarea name="catatan_musyrif" id="modal_catatan_musyrif" rows="3" class="w-full px-4 py-2 border border-slate-300 rounded-xl text-sm focus:ring-2 focus:ring-emerald-500" placeholder="Tambahkan bimbingan, motivasi, atau solusi untuk santri..."></textarea>
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" onclick="closeModal()" class="px-5 py-2.5 rounded-xl border text-xs font-bold text-slate-600 hover:bg-slate-100">Batal</button>
                    <button type="submit" class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-md shadow-emerald-200">Simpan Validasi</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const openBtn = document.getElementById('open-sidebar-hr');
        if (openBtn) {
            openBtn.addEventListener('click', () => {
                document.getElementById('sidebar-hr').classList.toggle('hidden');
                document.getElementById('sidebar-overlay-hr').classList.toggle('hidden');
            });
        }

        function toggleSelectAll(source) {
            const checkboxes = document.querySelectorAll('.item-checkbox');
            checkboxes.forEach(cb => cb.checked = source.checked);
        }

        function openModal(id, nama, status, catatan) {
            document.getElementById('modal_ibadah_id').value = id;
            document.getElementById('modal_santri_nama').textContent = nama;
            document.getElementById('modal_status_validasi').value = status;
            document.getElementById('modal_catatan_musyrif').value = catatan;
            document.getElementById('validasiModal').classList.remove('hidden');
        }

        function closeModal() {
            document.getElementById('validasiModal').classList.add('hidden');
        }

        // Tangkap koordinat GPS untuk Kontrol Real-Time Musyrif
        const gpsBadge = document.getElementById('gps-badge');
        if (gpsBadge && navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    const lat = pos.coords.latitude.toFixed(6);
                    const lng = pos.coords.longitude.toFixed(6);
                    document.getElementById('gps_lat_input').value = lat;
                    document.getElementById('gps_lng_input').value = lng;
                    gpsBadge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800 font-semibold';
                    gpsBadge.innerHTML = '<i class="fas fa-location-dot"></i> GPS Terkunci (' + lat + ', ' + lng + ')';
                },
                () => {
                    gpsBadge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-slate-100 text-slate-600 font-semibold';
                    gpsBadge.innerHTML = '<i class="fas fa-location-dot"></i> GPS Tidak Aktif (Timestamp Server Aktif)';
                },
                { enableHighAccuracy: true, timeout: 8000 }
            );
        }

    </script>
</body>
</html>
