<?php
// Prevent caching (Bypass Litespeed/Cloudflare/Browser Caches)
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

require_once 'auth.php';
require_once '../koneksi.php';

// Pastikan kolom 'role' ada di tabel akun_ustadz (sudah ditambahkan via login-ustadz.php, tapi jaga-jaga)
$res_gaji = $conn->query("SELECT * FROM pengaturan_gaji WHERE id=1");
$data_gaji = $res_gaji ? $res_gaji->fetch_assoc() : [];
$gaji_grade_a = $data_gaji['gaji_grade_a'] ?? 25000;
$gaji_grade_b = $data_gaji['gaji_grade_b'] ?? 22500;
$gaji_grade_c = $data_gaji['gaji_grade_c'] ?? 20000;
$gaji_pokok_muda = $data_gaji['gaji_pokok_muda'] ?? 2500000;
$gaji_pokok_utama = $data_gaji['gaji_pokok_utama'] ?? 3500000;
$tunj_kepsek_a = $data_gaji['tunj_kepsek_a'] ?? 1500000;
$tunj_kepsek_b = $data_gaji['tunj_kepsek_b'] ?? 1000000;
$tunj_kepsek_c = $data_gaji['tunj_kepsek_c'] ?? 500000;

$tunj_mahad_a = $data_gaji['tunj_mahad_a'] ?? 1500000;
$tunj_mahad_b = $data_gaji['tunj_mahad_b'] ?? 1000000;
$tunj_mahad_c = $data_gaji['tunj_mahad_c'] ?? 500000;

$tunj_asrama_a = $data_gaji['tunj_asrama_a'] ?? 1200000;
$tunj_asrama_b = $data_gaji['tunj_asrama_b'] ?? 800000;
$tunj_asrama_c = $data_gaji['tunj_asrama_c'] ?? 400000;

$tunj_admin_a = $data_gaji['tunj_admin_a'] ?? 1000000;
$tunj_admin_b = $data_gaji['tunj_admin_b'] ?? 700000;
$tunj_admin_c = $data_gaji['tunj_admin_c'] ?? 400000;

$current_day = (int)date('d');
if ($current_day >= 27) {
    $selected_month = (int)date('m', strtotime('+1 month'));
    $selected_year  = (int)date('Y', strtotime('+1 month'));
} else {
    $selected_month = (int)date('m');
    $selected_year  = (int)date('Y');
}
$start_date = date('Y-m-d', mktime(0, 0, 0, $selected_month - 1, 27, $selected_year));
$end_date   = date('Y-m-d', mktime(0, 0, 0, $selected_month, 26, $selected_year));

function getUstadzGradeRate($conn, $ust_id, $role_str, $gaji_grade_a, $gaji_grade_b, $gaji_grade_c) {
    $user_roles = !empty($role_str) ? array_map('trim', array_map('strtolower', explode(',', $role_str))) : [];
    $is_teacher = in_array('ustadz', $user_roles) || in_array('ustadzah', $user_roles) || in_array('guru', $user_roles) || in_array('tutor', $user_roles);
    $eligible_roles_pegawai = ['super_admin', 'kepala_sekolah', 'sekretaris_sekolah', 'bendahara_sekolah', 'admin_sekolah', 'kepala_mahad', 'kepala_asrama', 'kepala_asrama_rijal', 'kepala_asrama_nisa', 'musyrif'];
    $is_daily_worker = !empty(array_intersect($eligible_roles_pegawai, $user_roles));

    $current_day = (int)date('d');
    if ($current_day >= 27) {
        $selected_month = (int)date('m', strtotime('+1 month'));
        $selected_year  = (int)date('Y', strtotime('+1 month'));
    } else {
        $selected_month = (int)date('m');
        $selected_year  = (int)date('Y');
    }
    $start_date = date('Y-m-d', mktime(0, 0, 0, $selected_month - 1, 27, $selected_year));
    $end_date   = date('Y-m-d', mktime(0, 0, 0, $selected_month, 26, $selected_year));

    // A. Jurnal Bulan Ini (Periode Kustom)
    $res_jurnal = $conn->query("SELECT 
        COUNT(*) as total_jurnal, 
        SUM(CASE WHEN DATE(created_at) = tanggal THEN 1 ELSE 0 END) as tepat_waktu 
        FROM jurnal_mengajar 
        WHERE ustadz_id = $ust_id AND tanggal BETWEEN '$start_date' AND '$end_date'");
    $data_jurnal = $res_jurnal ? $res_jurnal->fetch_assoc() : ['total_jurnal' => 0, 'tepat_waktu' => 0];
    $jumlah_pertemuan = (int)($data_jurnal['total_jurnal'] ?? 0);
    $tepat_waktu = (int)($data_jurnal['tepat_waktu'] ?? 0);

    // B. Hitung skor jurnal
    if ($is_teacher) {
        $skor_jurnal = $jumlah_pertemuan > 0 ? ($tepat_waktu / $jumlah_pertemuan) * 100 : 100;
    } else {
        $skor_jurnal = 100;
    }

    // C. Kehadiran Harian/Pegawai (Periode Kustom)
    $res_hadir = $conn->query("SELECT COUNT(DISTINCT DATE(waktu_absen)) as jml FROM absensi_pegawai WHERE ustadz_id = $ust_id AND jenis_absen IN ('Pegawai', 'Harian') AND status_kehadiran = 'Masuk' AND DATE(waktu_absen) BETWEEN '$start_date' AND '$end_date'");
    $jml_hadir = $res_hadir ? (int)($res_hadir->fetch_assoc()['jml'] ?? 0) : 0;

    if ($is_daily_worker) {
        $skor_kehadiran = $jml_hadir > 0 ? min(100, ($jml_hadir / 20) * 100) : 0;
    } else {
        // Jika ustadz honorer saja
        $res_hadir_mengajar = $conn->query("SELECT COUNT(DISTINCT DATE(waktu_absen)) as jml FROM absensi_pegawai WHERE ustadz_id = $ust_id AND jenis_absen = 'Mengajar' AND status_kehadiran = 'Masuk' AND DATE(waktu_absen) BETWEEN '$start_date' AND '$end_date'");
        $jml_hadir_mengajar = $res_hadir_mengajar ? (int)($res_hadir_mengajar->fetch_assoc()['jml'] ?? 0) : 0;
        
        $res_total_teaching_days = $conn->query("SELECT COUNT(DISTINCT tanggal) as total_days FROM jurnal_mengajar WHERE ustadz_id = $ust_id AND tanggal BETWEEN '$start_date' AND '$end_date'");
        $total_teaching_days = $res_total_teaching_days ? (int)($res_total_teaching_days->fetch_assoc()['total_days'] ?? 0) : 0;
        
        $skor_kehadiran = $total_teaching_days > 0 ? min(100, ($jml_hadir_mengajar / $total_teaching_days) * 100) : 100;
    }

    // D. Kehadiran Rapat (Periode Kustom)
    $res_rapat = $conn->query("SELECT COUNT(DISTINCT DATE(waktu_absen)) as jml FROM absensi_pegawai WHERE ustadz_id = $ust_id AND jenis_absen = 'Rapat' AND status_kehadiran = 'Masuk' AND DATE(waktu_absen) BETWEEN '$start_date' AND '$end_date'");
    $jml_rapat = $res_rapat ? (int)($res_rapat->fetch_assoc()['jml'] ?? 0) : 0;

    $res_total_rapat = $conn->query("SELECT COUNT(*) as total FROM jadwal_rapat WHERE DATE(waktu_mulai) BETWEEN '$start_date' AND '$end_date'");
    $total_rapat = $res_total_rapat ? (int)($res_total_rapat->fetch_assoc()['total'] ?? 0) : 0;
    $skor_kehadiran_rapat = $total_rapat > 0 ? min(100, ($jml_rapat / $total_rapat) * 100) : 100;

    $skor_administrasi = (($skor_jurnal * 0.4) + ($skor_kehadiran * 0.4) + ($skor_kehadiran_rapat * 0.2));

    // E. Kualitas Pengajaran (Periode Kustom)
    $res_ai = $conn->query("SELECT COUNT(*) as pemakaian FROM log_aktivitas_ai WHERE user_id = $ust_id AND DATE(created_at) BETWEEN '$start_date' AND '$end_date'");
    $jumlah_pakai_ai = $res_ai ? (int)($res_ai->fetch_assoc()['pemakaian'] ?? 0) : 0;
    $skor_penggunaan_ai = $jumlah_pakai_ai >= 5 ? 100 : ($jumlah_pakai_ai > 0 ? 85 : 70);

    if ($is_teacher) {
        $res_sup = $conn->query("SELECT skor FROM supervisi_mengajar WHERE user_id = $ust_id ORDER BY tanggal_supervisi DESC LIMIT 1");
        $skor_supervisi = $res_sup && $res_sup->num_rows > 0 ? (int)($res_sup->fetch_assoc()['skor']) : 85;
    } else {
        $skor_supervisi = 100;
    }
    $skor_kualitas_pengajaran = (($skor_penggunaan_ai * 0.4) + ($skor_supervisi * 0.6));

    // F. Capaian Santri
    if ($is_teacher) {
        $res_nilai = $conn->query("SELECT AVG(nilai) as rata_rata FROM leger_nilai WHERE ustadz_id = $ust_id");
        $rata_rata_db = $res_nilai ? (float)($res_nilai->fetch_assoc()['rata_rata'] ?? 0) : 0;
        $skor_rata_nilai = $rata_rata_db > 0 ? $rata_rata_db : 80;
        
        $res_uts = $conn->query("SELECT AVG(nilai) as rata_uts FROM leger_nilai WHERE ustadz_id = $ust_id AND jenis_ujian = 'Ujian Tengah Semester (UTS)'");
        $rata_uts = $res_uts ? (float)($res_uts->fetch_assoc()['rata_uts'] ?? 0) : 0;
        $res_uas = $conn->query("SELECT AVG(nilai) as rata_uas FROM leger_nilai WHERE ustadz_id = $ust_id AND jenis_ujian = 'Ujian Akhir Semester (UAS)'");
        $rata_uas = $res_uas ? (float)($res_uas->fetch_assoc()['rata_uas'] ?? 0) : 0;
        $skor_pertumbuhan = ($rata_uts > 0 && $rata_uas > 0) ? (($rata_uas >= $rata_uts) ? 100 : 75) : 85;
    } else {
        $skor_rata_nilai = 100;
        $skor_pertumbuhan = 100;
    }
    $skor_capaian_santri = (($skor_rata_nilai * 0.6) + ($skor_pertumbuhan * 0.4));

    // G. Pengembangan Diri
    $skor_kontribusi_silabus = $jumlah_pakai_ai > 0 ? 100 : 70;
    $skor_pengembangan_diri = $skor_kontribusi_silabus;

    // Total KPI
    $total_skor_kpi = ($skor_administrasi * 0.20) + ($skor_kualitas_pengajaran * 0.40) + ($skor_capaian_santri * 0.30) + ($skor_pengembangan_diri * 0.10);

    if ($total_skor_kpi >= 90) {
        return [$gaji_grade_a, 'A', $total_skor_kpi];
    } elseif ($total_skor_kpi >= 80) {
        return [$gaji_grade_b, 'B', $total_skor_kpi];
    } else {
        return [$gaji_grade_c, 'C', $total_skor_kpi];
    }
}

@$conn->query("ALTER TABLE akun_ustadz MODIFY COLUMN role VARCHAR(255)");

$conn->query("CREATE TABLE IF NOT EXISTS akun_ustadz (id INT AUTO_INCREMENT PRIMARY KEY, nama VARCHAR(150), username VARCHAR(50) UNIQUE, password VARCHAR(255), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

// Self-healing: Tambahkan kolom status_pegawai jika belum ada
$res_status_col = $conn->query("SHOW COLUMNS FROM akun_ustadz LIKE 'status_pegawai'");
if ($res_status_col && $res_status_col->num_rows == 0) {
    $conn->query("ALTER TABLE akun_ustadz ADD COLUMN status_pegawai VARCHAR(50) DEFAULT 'Pengabdian' AFTER role");
}
// Self-healing: Tambahkan kolom is_active jika belum ada
$res_active_col = $conn->query("SHOW COLUMNS FROM akun_ustadz LIKE 'is_active'");
if ($res_active_col && $res_active_col->num_rows == 0) {
    $conn->query("ALTER TABLE akun_ustadz ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER status_pegawai");
    $conn->query("UPDATE akun_ustadz SET is_active = 0 WHERE status_pegawai = 'Nonaktif'");
}
// Self-healing: Tambahkan kolom whatsapp jika belum ada
$res_wa_col = $conn->query("SHOW COLUMNS FROM akun_ustadz LIKE 'whatsapp'");
if ($res_wa_col && $res_wa_col->num_rows == 0) {
    $conn->query("ALTER TABLE akun_ustadz ADD COLUMN whatsapp VARCHAR(20) DEFAULT NULL AFTER is_active");
}
$pesan_sukses = isset($_GET['sukses']) ? $_GET['sukses'] : null;
$pesan_error = isset($_GET['error']) ? $_GET['error'] : null;

// Handler Toggle Status Keaktifan (ON / OFF)
if (isset($_GET['toggle_status_id'])) {
    $id = (int)$_GET['toggle_status_id'];
    $res_cur = $conn->query("SELECT is_active, status_pegawai, nama FROM akun_ustadz WHERE id = $id");
    if ($res_cur && $res_cur->num_rows > 0) {
        $cur = $res_cur->fetch_assoc();
        $is_currently_active = ($cur['is_active'] == 1 && ($cur['status_pegawai'] ?? '') !== 'Nonaktif');
        $new_status = $is_currently_active ? 0 : 1;
        $nama_ust = $cur['nama'];
        
        if ($new_status === 1) {
            $new_st_peg = ($cur['status_pegawai'] === 'Nonaktif' || empty($cur['status_pegawai'])) ? 'Pengabdian' : $cur['status_pegawai'];
            $conn->query("UPDATE akun_ustadz SET is_active = 1, status_pegawai = '$new_st_peg' WHERE id = $id");
            @$conn->query("UPDATE app_users SET status_aktif = 1 WHERE ref_id = $id AND user_type = 'pegawai'");
            $msg = "Status akun <strong>" . htmlspecialchars($nama_ust) . "</strong> berhasil DI-AKTIFKAN (ON)!";
        } else {
            $conn->query("UPDATE akun_ustadz SET is_active = 0 WHERE id = $id");
            @$conn->query("UPDATE app_users SET status_aktif = 0 WHERE ref_id = $id AND user_type = 'pegawai'");
            $msg = "Status akun <strong>" . htmlspecialchars($nama_ust) . "</strong> berhasil DI-NONAKTIFKAN (OFF). Data tetap aman tersimpan.";
        }
        
        if (isset($_GET['ajax']) && $_GET['ajax'] == 1) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'new_status' => $new_status,
                'message' => $msg
            ]);
            exit;
        }
        
        header("Location: asatidz.php?sukses=" . urlencode($msg));
        exit;
    }
}

if (isset($_GET['hapus_id'])) {
    $id = (int)$_GET['hapus_id'];
    $conn->query("DELETE FROM akun_ustadz WHERE id = $id");
    @$conn->query("DELETE FROM app_users WHERE ref_id = $id AND user_type = 'pegawai'");
    header("Location: asatidz.php?sukses=" . urlencode("Akun ustadz berhasil dihapus permanen!"));
    exit;
}

if (isset($_GET['aktifkan_id'])) {
    $id = (int)$_GET['aktifkan_id'];
    $conn->query("UPDATE akun_ustadz SET is_active = 1, status_pegawai = 'Pengabdian' WHERE id = $id");
    @$conn->query("UPDATE app_users SET status_aktif = 1 WHERE ref_id = $id AND user_type = 'pegawai'");
    header("Location: asatidz.php?sukses=" . urlencode("Akun berhasil diaktifkan kembali!"));
    exit;
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
    $nama = $conn->real_escape_string($_POST['nama']);
    $username = $conn->real_escape_string($_POST['username']);
    $password = $conn->real_escape_string($_POST['password']);
    $roles_array = $_POST['roles'] ?? [];
    $role = implode(',', $roles_array);
    $status_pegawai = $conn->real_escape_string($_POST['status_pegawai']);
    $is_active = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;
    $whatsapp = $conn->real_escape_string(trim($_POST['whatsapp']));

    $cek = $conn->query("SELECT id FROM akun_ustadz WHERE username = '$username' AND id != $id");
    if ($cek && $cek->num_rows > 0) {
        $pesan_error = "Username '$username' sudah terpakai!";
    } else {
        if ($id > 0) {
            $sql = "UPDATE akun_ustadz SET nama='$nama', username='$username', password='$password', role='$role', status_pegawai='$status_pegawai', is_active=$is_active, whatsapp='$whatsapp' WHERE id=$id";
            $pesan_sukses = "Akun ustadz berhasil diupdate!";
        } else {
            $sql = "INSERT INTO akun_ustadz (nama, username, password, role, status_pegawai, is_active, whatsapp) VALUES ('$nama', '$username', '$password', '$role', '$status_pegawai', $is_active, '$whatsapp')";
            $pesan_sukses = "Akun ustadz baru berhasil ditambahkan!";
        }
        if ($conn->query($sql)) {
            $target_id = ($id > 0) ? $id : (int)$conn->insert_id;
            $sync_roles = $role;
            if (strtolower(trim($status_pegawai)) === 'pengurus yayasan' && stripos($sync_roles, 'yayasan') === false) {
                $sync_roles = trim($sync_roles . ',pengurus_yayasan', ',');
            }
            $sync_roles_esc = $conn->real_escape_string($sync_roles);
            $sync_active = ($is_active === 1 && $status_pegawai !== 'Nonaktif') ? 1 : 0;
            @$conn->query("INSERT INTO app_users (username, password, nama_lengkap, roles, user_type, ref_id, status_aktif) 
                VALUES ('$username', '$password', '$nama', '$sync_roles_esc', 'pegawai', $target_id, $sync_active) 
                ON DUPLICATE KEY UPDATE password = VALUES(password), nama_lengkap = VALUES(nama_lengkap), roles = VALUES(roles), ref_id = VALUES(ref_id), status_aktif = VALUES(status_aktif)");
            header("Location: asatidz.php?sukses=" . urlencode($pesan_sukses));
            exit;
        } else {
            $pesan_error = "Gagal menyimpan data: " . $conn->error;
        }
    }
}

$edit_mode = false; $data_edit = null;
if (isset($_GET['edit_id'])) {
    $edit_mode = true;
    $id = (int)$_GET['edit_id'];
    $res = $conn->query("SELECT * FROM akun_ustadz WHERE id = $id");
    if ($res) $data_edit = $res->fetch_assoc();
}
$active_menu = 'asatidz';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daftar Asatidz | Yayasan 2</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">
    <?php include 'sidebar.php'; ?>
    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-6 z-10">
            <div class="flex items-center"><button id="open-sidebar-yayasan2" class="text-gray-500 md:hidden mr-4"><i class="fas fa-bars text-xl"></i></button><h2 class="font-bold text-gray-800 hidden sm:block">Panel Eksekutif Yayasan 2</h2></div>
        </header>
        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-gray-50 p-6">
            <div class="mb-6"><h1 class="text-2xl font-bold text-gray-900"><i class="fas fa-users-cog text-amber-500 mr-2"></i>Hak Akses Ruang Asatidz</h1></div>
            <?php if(isset($pesan_sukses)) echo "<div class='bg-emerald-100 text-emerald-700 px-4 py-3 rounded-lg mb-6 shadow-sm flex items-center'><i class='fas fa-check-circle mr-2'></i> $pesan_sukses</div>"; ?>
            <?php if(isset($pesan_error)) echo "<div class='bg-rose-100 text-rose-700 px-4 py-3 rounded-lg mb-6 shadow-sm flex items-center'><i class='fas fa-exclamation-circle mr-2'></i> $pesan_error</div>"; ?>
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 mb-8 overflow-hidden">
                <div class="px-6 py-4 bg-amber-50 border-b border-amber-100"><h2 class="font-bold text-amber-800"><i class="fas <?= $edit_mode ? 'fa-edit' : 'fa-user-plus' ?> mr-2"></i><?= $edit_mode ? 'Edit Akun' : 'Buat Akun Baru' ?></h2></div>
                <form action="asatidz.php" method="POST" class="p-6">
                    <input type="hidden" name="id" value="<?= $edit_mode ? $data_edit['id'] : '' ?>">
                    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-6 gap-4 mb-6">
                        <div class="sm:col-span-1 md:col-span-1"><label class="block text-sm font-medium text-gray-700 mb-1">Nama Lengkap</label><input type="text" name="nama" value="<?= $edit_mode ? htmlspecialchars($data_edit['nama']) : '' ?>" required class="w-full px-4 py-2 border rounded-lg focus:ring-amber-500" placeholder="Contoh: Ust. Ahmad"></div>
                        <div class="sm:col-span-1 md:col-span-1"><label class="block text-sm font-medium text-gray-700 mb-1">Username Login</label><input type="text" name="username" value="<?= $edit_mode ? htmlspecialchars($data_edit['username']) : '' ?>" required class="w-full px-4 py-2 border rounded-lg focus:ring-amber-500" placeholder="Contoh: ahmad123"></div>
                        <div class="sm:col-span-1 md:col-span-1">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Password</label>
                            <div class="relative font-mono">
                                <input type="password" id="input-password" name="password" value="<?= $edit_mode ? htmlspecialchars($data_edit['password']) : '12345678' ?>" required class="w-full pl-4 pr-10 py-2 border rounded-lg focus:ring-amber-500 focus:border-amber-500 text-sm" placeholder="Kata sandi...">
                                <button type="button" onclick="togglePasswordVisibility('input-password', 'eye-icon-input')" class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-amber-500">
                                    <i id="eye-icon-input" class="fas fa-eye-slash"></i>
                                </button>
                            </div>
                        </div>
                        <div class="sm:col-span-1 md:col-span-1">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Status Pegawai</label>
                            <select name="status_pegawai" required class="w-full px-4 py-2 border rounded-lg focus:ring-amber-500">
                                <?php
                                $statuses = ['Pengurus Yayasan', 'Pengabdian', 'Honorer', 'Pegawai Muda', 'Pegawai Utama'];
                                foreach ($statuses as $s) {
                                    $sel = ($edit_mode && ($data_edit['status_pegawai'] ?? 'Pengabdian') === $s) ? 'selected' : '';
                                    echo "<option value='$s' $sel>$s</option>";
                                }
                                ?>
                            </select>
                        </div>
                        <div class="sm:col-span-1 md:col-span-1">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Status Akun</label>
                            <?php
                            $form_is_active = $edit_mode ? ((isset($data_edit['is_active']) && (int)$data_edit['is_active'] === 0) || ($data_edit['status_pegawai'] ?? '') === 'Nonaktif' ? 0 : 1) : 1;
                            ?>
                            <select name="is_active" class="w-full px-4 py-2 border rounded-lg focus:ring-amber-500 font-bold <?= $form_is_active ? 'text-emerald-700 bg-emerald-50/50' : 'text-rose-700 bg-rose-50/50' ?>">
                                <option value="1" <?= $form_is_active === 1 ? 'selected' : '' ?> class="text-emerald-700">🟢 Aktif (Bisa Login)</option>
                                <option value="0" <?= $form_is_active === 0 ? 'selected' : '' ?> class="text-rose-700">🔴 Nonaktif (Cuti / Blokir)</option>
                            </select>
                        </div>
                        <div class="sm:col-span-1 md:col-span-1"><label class="block text-sm font-medium text-gray-700 mb-1">Nomor WhatsApp</label><input type="text" name="whatsapp" value="<?= $edit_mode ? htmlspecialchars($data_edit['whatsapp'] ?? '') : '' ?>" class="w-full px-4 py-2 border rounded-lg focus:ring-amber-500" placeholder="Contoh: 62851xxxxxx"></div>
                        <div class="sm:col-span-2 md:col-span-6">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Peran (Bisa pilih lebih dari satu)</label>
                            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3 border p-4 rounded-lg bg-gray-50">
                                <?php
                                $all_roles = [
                                    'sekretaris_yayasan' => 'Sekretaris Yayasan',
                                    'bendahara_yayasan' => 'Bendahara Yayasan',
                                    'kepala_ldu' => 'Kepala LDU',
                                    'staff_ldu' => 'Staff LDU',
                                    'kepala_sekolah' => 'Kepala Sekolah', 
                                    'sekretaris_sekolah' => 'Sekretaris Sekolah',
                                    'bendahara_sekolah' => 'Bendahara Sekolah', 
                                    'admin_sekolah' => 'Admin Sekolah',
                                    'kepala_mahad' => "Kepala Ma'had",
                                    'kepala_asrama_rijal' => 'Kepala Asrama Rijal',
                                    'kepala_asrama_nisa' => 'Kepala Asrama Nisa', 
                                    'musyrif' => 'Musyrif',
                                    'musyrifah' => 'Musyrifah', 
                                    'ustadz' => 'Ustadz',
                                    'ustadzah' => 'Ustadzah',
                                    'tutor' => 'Tutor',
                                    'trainer' => 'Trainer'
                                ];
                                $user_roles = $edit_mode && !empty($data_edit['role']) ? explode(',', $data_edit['role']) : [];
                                foreach ($all_roles as $value => $label) {
                                    $checked = in_array($value, $user_roles) ? 'checked' : '';
                                    echo "<label class='flex items-center space-x-2 cursor-pointer'><input type='checkbox' name='roles[]' value='$value' $checked class='w-4 h-4 text-amber-600 border-gray-300 rounded focus:ring-amber-500'><span>$label</span></label>";
                                }
                                ?>
                            </div>
                        </div>
                    </div>
                    <div class="text-right">
                        <?php if($edit_mode) echo '<a href="asatidz.php" class="bg-gray-200 text-gray-700 px-6 py-2 rounded-lg font-bold mr-2">Batal</a>'; ?>
                        <button type="submit" class="bg-amber-500 hover:bg-amber-600 text-gray-900 font-bold py-2.5 px-6 rounded-lg shadow-md transition"><i class="fas fa-save mr-2"></i> <?= $edit_mode ? 'Update Akun' : 'Simpan Akun' ?></button>
                    </div>
                </form>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-100 bg-gray-50 flex items-center justify-between flex-wrap gap-2">
                    <div>
                        <h2 class="font-bold text-gray-800">Daftar Akun Terdaftar</h2>
                        <p class="text-xs text-gray-500">Gunakan toggle <strong>ON / OFF</strong> untuk mengaktifkan/menonaktifkan ustadz tanpa kehilangan data jika sewaktu-waktu kembali mengajar.</p>
                    </div>
                </div>
                <div class="overflow-x-auto p-4">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-white">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-bold text-gray-500 uppercase">Nama Ustadz</th>
                                <th class="px-4 py-3 text-left text-xs font-bold text-gray-500 uppercase">Username</th>
                                <th class="px-4 py-3 text-left text-xs font-bold text-gray-500 uppercase">Password</th>
                                <th class="px-4 py-3 text-left text-xs font-bold text-gray-500 uppercase">WhatsApp</th>
                                <th class="px-4 py-3 text-left text-xs font-bold text-gray-500 uppercase">Peran</th>
                                <th class="px-4 py-3 text-left text-xs font-bold text-gray-500 uppercase">Status</th>
                                <th class="px-4 py-3 text-center text-xs font-bold text-gray-500 uppercase">Keaktifan (ON/OFF)</th>
                                <th class="px-4 py-3 text-right text-xs font-bold text-gray-500 uppercase">Gaji Pokok</th>
                                <th class="px-4 py-3 text-right text-xs font-bold text-gray-500 uppercase">Tunjangan</th>
                                <th class="px-4 py-3 text-right text-xs font-bold text-gray-500 uppercase">Honor</th>
                                <th class="px-4 py-3 text-right text-xs font-bold text-gray-500 uppercase">Total</th>
                                <th class="px-4 py-3 text-center text-xs font-bold text-gray-500 uppercase">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <?php 
                            $res = $conn->query("SELECT * FROM akun_ustadz ORDER BY (CASE WHEN is_active=1 AND status_pegawai!='Nonaktif' THEN 1 ELSE 2 END), nama ASC"); 
                            if ($res && $res->num_rows > 0) { 
                                while($row = $res->fetch_assoc()) { 
                                    $is_active_flag = (isset($row['is_active']) ? (int)$row['is_active'] === 1 : true) && (($row['status_pegawai'] ?? '') !== 'Nonaktif');
                                    
                                    $roles_display_html = '';
                                    if (!empty($row['role'])) {
                                        $role_list = explode(',', $row['role']);
                                        foreach ($role_list as $r) {
                                            $label = ucwords(str_replace('_', ' ', $r));
                                            $roles_display_html .= "<span class='inline-block bg-amber-100 text-amber-800 rounded-full px-2 py-0.5 text-[10px] font-semibold mr-1 mb-1'>$label</span>";
                                        }
                                    } else {
                                        $roles_display_html = "<span class='text-gray-400 italic'>Belum diatur</span>";
                                    }

                                    $status_display = htmlspecialchars($row['status_pegawai'] ?? 'Pengabdian');
                                    $status_color = 'bg-gray-100 text-gray-800 border-gray-200';
                                    if ($status_display === 'Pengurus Yayasan') $status_color = 'bg-indigo-50 text-indigo-700 border-indigo-200';
                                    if ($status_display === 'Staff LDU') $status_color = 'bg-cyan-50 text-cyan-700 border-cyan-200';
                                    if ($status_display === 'Pengabdian') $status_color = 'bg-blue-50 text-blue-700 border-blue-200';
                                    if ($status_display === 'Honorer') $status_color = 'bg-amber-50 text-amber-700 border-amber-200';
                                    if ($status_display === 'Pegawai Muda') $status_color = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                                    if ($status_display === 'Pegawai Utama') $status_color = 'bg-purple-50 text-purple-700 border-purple-200';
                                    if ($status_display === 'Nonaktif') $status_color = 'bg-rose-50 text-rose-700 border-rose-200';

                                    // 1. Gaji Pokok
                                    $gaji_pokok = 0;
                                    if ($status_display === 'Pegawai Muda') {
                                        $gaji_pokok = $gaji_pokok_muda;
                                    } elseif ($status_display === 'Pegawai Utama') {
                                        $gaji_pokok = $gaji_pokok_utama;
                                    }

                                    // 3. Honor Mengajar & KPI Grade (Kombinasi Jurnal Mengajar & Absensi QR Mengajar)
                                    $ust_id = (int)$row['id'];
                                    $res_jurnal = $conn->query("SELECT COUNT(*) as total FROM jurnal_mengajar WHERE ustadz_id = $ust_id AND tanggal BETWEEN '$start_date' AND '$end_date'");
                                    $cnt_jurnal = $res_jurnal ? (int)$res_jurnal->fetch_assoc()['total'] : 0;
                                    
                                    $res_abs = $conn->query("SELECT COUNT(*) as total FROM absensi_pegawai WHERE ustadz_id = $ust_id AND jenis_absen = 'Mengajar' AND status_kehadiran = 'Masuk' AND DATE(waktu_absen) BETWEEN '$start_date' AND '$end_date'");
                                    $cnt_abs = $res_abs ? (int)$res_abs->fetch_assoc()['total'] : 0;

                                    $total_pertemuan = max($cnt_jurnal, $cnt_abs);
                                    
                                    list($active_rate, $active_grade, $kpi_score) = getUstadzGradeRate($conn, $ust_id, $row['role'], $gaji_grade_a, $gaji_grade_b, $gaji_grade_c);

                                    $roles_arr = !empty($row['role']) ? array_map('trim', array_map('strtolower', explode(',', $row['role']))) : [];
                                    $has_ustadz_role = in_array('ustadz', $roles_arr) || in_array('ustadzah', $roles_arr) || in_array('tutor', $roles_arr) || in_array('guru', $roles_arr);
                                    $is_utama_or_muda = ($status_display === 'Pegawai Utama' || $status_display === 'Pegawai Muda');
                                    
                                    if ($is_utama_or_muda && $has_ustadz_role) {
                                        $kelebihan_jam = max(0, $total_pertemuan - 12);
                                        $honor = $kelebihan_jam * $active_rate;
                                        $honor_note = "Kelebihan: {$kelebihan_jam}x (Grade {$active_grade})";
                                    } else {
                                        $honor = $total_pertemuan * $active_rate;
                                        $honor_note = "{$total_pertemuan}x (Grade {$active_grade})";
                                    }

                                    // 2. Tunjangan Jabatan (Disesuaikan dengan KPI Grade bulan ini)
                                    $tunjangan = 0;
                                    if (!empty($row['role'])) {
                                        $role_list = explode(',', $row['role']);
                                        foreach ($role_list as $r) {
                                            if ($r === 'kepala_sekolah') {
                                                if ($active_grade === 'A') $tunjangan += $tunj_kepsek_a;
                                                elseif ($active_grade === 'B') $tunjangan += $tunj_kepsek_b;
                                                else $tunjangan += $tunj_kepsek_c;
                                            }
                                            elseif ($r === 'kepala_mahad') {
                                                if ($active_grade === 'A') $tunjangan += $tunj_mahad_a;
                                                elseif ($active_grade === 'B') $tunjangan += $tunj_mahad_b;
                                                else $tunjangan += $tunj_mahad_c;
                                            }
                                            elseif ($r === 'kepala_asrama' || $r === 'kepala_asrama_rijal' || $r === 'kepala_asrama_nisa') {
                                                if ($active_grade === 'A') $tunjangan += $tunj_asrama_a;
                                                elseif ($active_grade === 'B') $tunjangan += $tunj_asrama_b;
                                                else $tunjangan += $tunj_asrama_c;
                                            }
                                            elseif ($r === 'admin_sekolah') {
                                                if ($active_grade === 'A') $tunjangan += $tunj_admin_a;
                                                elseif ($active_grade === 'B') $tunjangan += $tunj_admin_b;
                                                else $tunjangan += $tunj_admin_c;
                                            }
                                        }
                                    }

                                    // 4. Total Gaji
                                    $total_gaji = $gaji_pokok + $tunjangan + $honor;

                                    $row_bg = $is_active_flag ? 'hover:bg-gray-50' : 'bg-slate-100/70 opacity-80 hover:opacity-100 transition-opacity';

                                    echo "<tr id='row-ustadz-{$row['id']}' class='$row_bg text-xs'>
                                        <td class='px-4 py-3 font-bold text-gray-900'>
                                            ".htmlspecialchars($row['nama'])."
                                            ".(!$is_active_flag ? "<span class='ml-1 text-[9px] bg-rose-100 text-rose-700 px-1.5 py-0.5 rounded font-extrabold'>OFF / NONAKTIF</span>" : "")."
                                        </td>
                                        <td class='px-4 py-3'><span class='px-2 py-1 bg-gray-100 rounded font-mono text-gray-700'>".htmlspecialchars($row['username'])."</span></td>
                                        <td class='px-4 py-3 font-mono relative'>
                                            <span id='pwd-text-{$row['id']}' style='display:none;'>".htmlspecialchars($row['password'])."</span>
                                            <span id='pwd-masked-{$row['id']}'>••••••••</span>
                                            <button type='button' onclick='toggleRowPassword({$row['id']})' class='text-gray-400 hover:text-amber-500 ml-1.5 focus:outline-none'>
                                                <i id='pwd-icon-{$row['id']}' class='fas fa-eye text-[10px]'></i>
                                            </button>
                                        </td>
                                        <td class='px-4 py-3 font-mono font-bold text-gray-700'>".htmlspecialchars($row['whatsapp'] ?? '-')."</td>
                                        <td class='px-4 py-3'>$roles_display_html</td>
                                        <td class='px-4 py-3'><span class='inline-block px-2.5 py-0.5 rounded text-[10px] font-bold border $status_color'>$status_display</span></td>
                                        
                                        <!-- TOGGLE SWITCH KEAKTIFAN ON / OFF -->
                                        <td class='px-4 py-3 text-center whitespace-nowrap'>
                                            <div class='inline-flex items-center justify-center gap-2'>
                                                <button type='button' 
                                                    id='toggle-btn-{$row['id']}'
                                                    onclick='toggleStatusUstadz({$row['id']}, ".($is_active_flag ? 1 : 0).", this)' 
                                                    class='relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none shadow-inner ".($is_active_flag ? 'bg-emerald-500' : 'bg-gray-300')."' 
                                                    title='".($is_active_flag ? 'Klik untuk NONAKTIFKAN (OFF)' : 'Klik untuk AKTIFKAN (ON)')."'>
                                                    <span class='sr-only'>Toggle status</span>
                                                    <span id='toggle-knob-{$row['id']}' class='pointer-events-none inline-flex items-center justify-center h-5 w-5 transform rounded-full bg-white shadow-md ring-0 transition duration-200 ease-in-out text-[9px] ".($is_active_flag ? 'translate-x-5 text-emerald-600' : 'translate-x-0 text-gray-400')."'>
                                                        <i id='toggle-icon-{$row['id']}' class='fas ".($is_active_flag ? 'fa-check' : 'fa-power-off')."'></i>
                                                    </span>
                                                </button>
                                                <span id='toggle-label-{$row['id']}' class='text-[10px] font-extrabold w-12 text-left ".($is_active_flag ? 'text-emerald-700' : 'text-gray-400')."'>
                                                    ".($is_active_flag ? 'ON' : 'OFF')."
                                                </span>
                                            </div>
                                        </td>

                                        <td class='px-4 py-3 text-right font-semibold text-slate-700'>Rp ".number_format($gaji_pokok, 0, ',', '.')."</td>
                                        <td class='px-4 py-3 text-right font-semibold text-slate-700'>Rp ".number_format($tunjangan, 0, ',', '.')."</td>
                                        <td class='px-4 py-3 text-right font-semibold text-slate-700'>Rp ".number_format($honor, 0, ',', '.')." <span class='text-[9px] text-gray-400 block'>($honor_note)</span></td>
                                        <td class='px-4 py-3 text-right font-bold text-amber-600 bg-amber-50/20'>Rp ".number_format($total_gaji, 0, ',', '.')."</td>
                                        <td class='px-4 py-3 text-center whitespace-nowrap'>
                                            <a href='../login-as.php?id={$row['id']}' class='bg-purple-100 hover:bg-purple-200 text-purple-800 font-bold px-2 py-1 rounded text-[10px] mr-2 inline-flex items-center gap-1 border border-purple-300 shadow-sm' title='Login sebagai user ini untuk inspeksi error'><i class='fas fa-user-secret'></i> Login As</a>
                                            <a href='?edit_id={$row['id']}' class='text-blue-500 hover:text-blue-700 mr-2 p-1' title='Edit Data Akun'><i class='fas fa-edit'></i></a>
                                            <a href='?hapus_id={$row['id']}' onclick=\"return confirm('PERINGATAN: Menghapus akan menghapus akun ini secara PERMANEN dari database.\\n\\nJika ustadz hanya keluar/cuti sementara, cukup gunakan toggle OFF agar data tidak hilang.\\n\\nYakin ingin HAPUS PERMANEN?')\" class='text-red-500 hover:text-red-700 p-1' title='Hapus Akun Permanen'><i class='fas fa-trash'></i></a>
                                        </td>
                                    </tr>"; 
                                } 
                            } else { 
                                echo "<tr><td colspan='12' class='text-center py-6 text-gray-500 italic'>Belum ada akun Asatidz yang didaftarkan.</td></tr>"; 
                            } 
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <!-- TOAST NOTIFICATION CONTAINER -->
    <div id="toast-container" class="fixed bottom-5 right-5 z-50 flex flex-col space-y-2 pointer-events-none"></div>

    <script>
        document.getElementById('open-sidebar-yayasan2').addEventListener('click', () => { 
            document.getElementById('sidebar-yayasan2').classList.toggle('hidden'); 
            document.getElementById('sidebar-overlay-yayasan2').classList.toggle('hidden'); 
        }); 
        document.getElementById('sidebar-overlay-yayasan2').addEventListener('click', () => { 
            document.getElementById('sidebar-overlay-yayasan2').classList.toggle('hidden'); 
        });

        function showToast(message, isSuccess = true) {
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            toast.className = `px-4 py-3 rounded-xl shadow-2xl text-xs font-bold flex items-center gap-2 transform transition-all duration-300 translate-y-4 opacity-0 pointer-events-auto ${isSuccess ? 'bg-emerald-800 text-emerald-100 border border-emerald-600' : 'bg-rose-800 text-rose-100 border border-rose-600'}`;
            toast.innerHTML = `<i class="fas ${isSuccess ? 'fa-check-circle text-emerald-300 text-sm' : 'fa-exclamation-circle text-rose-300 text-sm'}"></i> <div>${message}</div>`;
            container.appendChild(toast);

            setTimeout(() => {
                toast.classList.remove('translate-y-4', 'opacity-0');
            }, 10);

            setTimeout(() => {
                toast.classList.add('opacity-0', 'translate-y-2');
                setTimeout(() => toast.remove(), 300);
            }, 3500);
        }

        function toggleStatusUstadz(id, currentStatus, btn) {
            const isCurrentlyActive = currentStatus === 1;
            const newStatus = isCurrentlyActive ? 0 : 1;
            
            const btnEl = document.getElementById('toggle-btn-' + id);
            const knobEl = document.getElementById('toggle-knob-' + id);
            const iconEl = document.getElementById('toggle-icon-' + id);
            const labelEl = document.getElementById('toggle-label-' + id);
            const rowEl = document.getElementById('row-ustadz-' + id);

            // Optimistic UI Update
            if (newStatus === 1) {
                btnEl.className = 'relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none shadow-inner bg-emerald-500';
                knobEl.className = 'pointer-events-none inline-flex items-center justify-center h-5 w-5 transform rounded-full bg-white shadow-md ring-0 transition duration-200 ease-in-out text-[9px] translate-x-5 text-emerald-600';
                iconEl.className = 'fas fa-check';
                labelEl.className = 'text-[10px] font-extrabold w-12 text-left text-emerald-700';
                labelEl.innerText = 'ON';
                if(rowEl) {
                    rowEl.classList.remove('bg-slate-100/70', 'opacity-80');
                    rowEl.classList.add('hover:bg-gray-50');
                }
            } else {
                btnEl.className = 'relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none shadow-inner bg-gray-300';
                knobEl.className = 'pointer-events-none inline-flex items-center justify-center h-5 w-5 transform rounded-full bg-white shadow-md ring-0 transition duration-200 ease-in-out text-[9px] translate-x-0 text-gray-400';
                iconEl.className = 'fas fa-power-off';
                labelEl.className = 'text-[10px] font-extrabold w-12 text-left text-gray-400';
                labelEl.innerText = 'OFF';
                if(rowEl) {
                    rowEl.classList.add('bg-slate-100/70', 'opacity-80');
                }
            }

            // Update onclick with newStatus
            btnEl.setAttribute('onclick', `toggleStatusUstadz(${id}, ${newStatus}, this)`);

            // Send Ajax Request
            fetch(`asatidz.php?toggle_status_id=${id}&ajax=1`)
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        showToast(data.message, newStatus === 1);
                    } else {
                        showToast('Gagal mengubah status', false);
                    }
                })
                .catch(err => {
                    console.error(err);
                    showToast('Terjadi kesalahan koneksi', false);
                });
        }

        function togglePasswordVisibility(inputId, iconId) {
            var input = document.getElementById(inputId);
            var icon = document.getElementById(iconId);
            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'fas fa-eye';
            } else {
                input.type = 'password';
                icon.className = 'fas fa-eye-slash';
            }
        }
        function toggleRowPassword(id) {
            var txt = document.getElementById('pwd-text-' + id);
            var msk = document.getElementById('pwd-masked-' + id);
            var icon = document.getElementById('pwd-icon-' + id);
            if (txt.style.display === 'none') {
                txt.style.display = 'inline';
                msk.style.display = 'none';
                icon.className = 'fas fa-eye-slash text-[10px]';
            } else {
                txt.style.display = 'none';
                msk.style.display = 'inline';
                icon.className = 'fas fa-eye text-[10px]';
            }
        }
    </script>
</body>
</html>