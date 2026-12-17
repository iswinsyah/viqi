<?php
require_once 'auth-unified.php';

// Fungsi Helper Menentukan Halaman Tujuan Berdasarkan Role / Tipe User
function getRedirectDestinationByRole($user_data) {
    if (!$user_data) return 'admin-absensi-pegawai.php';

    $uname = strtolower(trim($user_data['username'] ?? ''));
    $user_type = strtolower(trim($user_data['user_type'] ?? ''));
    $roles_str = strtolower(trim($user_data['roles'] ?? ''));
    $roles = array_map(function($r) {
        return str_replace([' ', "'", '/', '-'], ['_', '', '_', '_'], trim($r));
    }, explode(',', $roles_str));

    // 1. PRIORITAS TERTINGGI: Super Admin & Pengurus Yayasan (Ketua / Bendahara / Sekretaris)
    // Akun Super Admin (seperti 'winsyah' atau 'viqi') punya multi-role ke semua ruang,
    // jadi WAJIB diprioritaskan nomor 1 agar masuk ke Ruang Yayasan!
    $is_yayasan = in_array($uname, ['winsyah', 'viqi']) 
        || in_array('super_admin', $roles) 
        || in_array('ketua_yayasan', $roles) 
        || in_array('sekretaris_yayasan', $roles) 
        || in_array('bendahara_yayasan', $roles)
        || in_array('pengurus_yayasan', $roles);

    if ($is_yayasan) {
        return 'yayasan2/index.php';
    }

    // 2. Ruang Santri (Murni Santri)
    if ($user_type === 'santri' || in_array('santri', $roles) || in_array('santri_rijal', $roles) || in_array('santri_nisa', $roles)) {
        return 'ruang-santri.php';
    }

    // 3. Ruang Orang Tua / Wali Santri (Murni Walisantri)
    if ($user_type === 'walisantri' || in_array('walisantri', $roles) || in_array('orangtua', $roles) || in_array('wali', $roles)) {
        return 'dashboard-orangtua.php';
    }

    // 4. Marketing / Web
    if ($user_type === 'marketing' || in_array('marketing', $roles) || in_array('tim_marketing', $roles) || in_array('web', $roles)) {
        return 'dashboard-marketing.php';
    }

    // 5. Pegawai / Asatidz / Guru / Musyrif / Staf (Langsung ke Presensi Harian)
    if ($user_type === 'pegawai' || in_array('ustadz', $roles) || in_array('ustadzah', $roles) || in_array('musyrif', $roles) || in_array('musyrifah', $roles) || in_array('kepala_sekolah', $roles) || in_array('tutor', $roles) || in_array('guru', $roles)) {
        return 'admin-absensi-pegawai.php';
    }

    // Default Fallback
    return 'admin-absensi-pegawai.php';
}

// Jika sudah login, langsung arahkan ke ruang yang sesuai
if (isset($_SESSION['app_user_id']) || isset($_SESSION['app_username'])) {
    $current_user = getCurrentUser();
    if ($current_user) {
        $dest = getRedirectDestinationByRole($current_user);
        header("Location: $dest");
        exit;
    }
}

$error = '';
if (isset($_GET['blocked'])) {
    $error = "🚨 AKUN DINONAKTIFKAN: Akun Anda telah dimatikan oleh sistem karena terdeteksi melakukan manipulasi absensi (Fake GPS / ketidakjujuran). Akun HANYA BISA DIAKTIFKAN KEMBALI setelah Anda menghadap langsung kepada Ketua Yayasan.";
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (!empty($username) && !empty($password)) {
        $username_esc = $conn->real_escape_string($username);
        
        // Cek apakah akun dinonaktifkan (karena pelanggaran Fake GPS / sanksi disiplin)
        $chk_block_app = $conn->query("SELECT id FROM app_users WHERE username = '$username_esc' AND status_aktif = 0 LIMIT 1");
        $chk_block_ust = $conn->query("SELECT id FROM akun_ustadz WHERE username = '$username_esc' AND status_pegawai = 'Nonaktif' LIMIT 1");
        if (($chk_block_app && $chk_block_app->num_rows > 0) || ($chk_block_ust && $chk_block_ust->num_rows > 0)) {
            $error = "🚨 AKUN DINONAKTIFKAN: Akun Anda telah dimatikan oleh sistem karena terdeteksi melakukan manipulasi absensi (Fake GPS / ketidakjujuran). Akun HANYA BISA DIAKTIFKAN KEMBALI setelah Anda menghadap langsung kepada Ketua Yayasan. Jika permohonan/klarifikasi Anda diterima, akun akan dipulihkan.";
        } else {
            // 1. Cari user di tabel terpadu app_users
            $res = $conn->query("SELECT * FROM app_users WHERE username = '$username_esc' AND status_aktif = 1 LIMIT 1");
        
        $login_success = false;
        $user_data = null;

        if ($res && $res->num_rows > 0) {
            $u_candidate = $res->fetch_assoc();
            // Cek password (plain text atau hash)
            if ($password === $u_candidate['password'] || password_verify($password, $u_candidate['password'])) {
                $login_success = true;
                $user_data = $u_candidate;
                // Sinkronkan role & nama terbaru dari akun_ustadz jika user pegawai pernah diupdate di Manajemen Pegawai
                if (($user_data['user_type'] ?? '') === 'pegawai') {
                    $res_sync = $conn->query("SELECT id, nama, role, status_pegawai, is_active FROM akun_ustadz WHERE username = '$username_esc' LIMIT 1");
                    if ($res_sync && $res_sync->num_rows > 0) {
                        $u_sync = $res_sync->fetch_assoc();
                        $latest_roles = $u_sync['role'] ?? $user_data['roles'];
                        if (strtolower(trim($u_sync['status_pegawai'] ?? '')) === 'pengurus yayasan' && stripos($latest_roles, 'yayasan') === false) {
                            $latest_roles = trim($latest_roles . ',pengurus_yayasan', ',');
                        }
                        $latest_nama = !empty($u_sync['nama']) ? $u_sync['nama'] : $user_data['nama_lengkap'];
                        $conn->query("UPDATE app_users SET roles = '" . $conn->real_escape_string($latest_roles) . "', nama_lengkap = '" . $conn->real_escape_string($latest_nama) . "', ref_id = " . (int)$u_sync['id'] . " WHERE id = " . (int)$user_data['id']);
                        $user_data['roles'] = $latest_roles;
                        $user_data['nama_lengkap'] = $latest_nama;
                        $user_data['ref_id'] = (int)$u_sync['id'];
                    }
                }
            }
        }

        // 2. Fallback cerdas: Cari di akun_ustadz
        if (!$login_success) {
            $res_u = $conn->query("SELECT * FROM akun_ustadz WHERE username = '$username_esc' LIMIT 1");
            if ($res_u && $res_u->num_rows > 0) {
                $u = $res_u->fetch_assoc();
                if ($password === $u['password'] || password_verify($password, $u['password'])) {
                    $login_success = true;
                    $u_role = $u['role'] ?? 'ustadz';
                    if (strtolower(trim($u['status_pegawai'] ?? '')) === 'pengurus yayasan' && stripos($u_role, 'yayasan') === false) {
                        $u_role = trim($u_role . ',pengurus_yayasan', ',');
                    }
                    $u_nama = $u['nama'] ?? ($u['nama_lengkap'] ?? $username);
                    $ref_id = (int)$u['id'];
                    $conn->query("INSERT INTO app_users (username, password, nama_lengkap, roles, user_type, ref_id, status_aktif) VALUES ('$username_esc', '".$conn->real_escape_string($u['password'])."', '".$conn->real_escape_string($u_nama)."', '".$conn->real_escape_string($u_role)."', 'pegawai', $ref_id, 1) ON DUPLICATE KEY UPDATE password = VALUES(password), nama_lengkap = VALUES(nama_lengkap), roles = VALUES(roles), ref_id = VALUES(ref_id), status_aktif = 1");
                    $res_re = $conn->query("SELECT * FROM app_users WHERE username = '$username_esc' LIMIT 1");
                    $user_data = $res_re ? $res_re->fetch_assoc() : null;
                }
            }
        }

        // 3. Fallback cerdas: Cari di buku_induk_santri (Hanya Username santri)
        if (!$login_success) {
            if (function_exists('ensureSantriDatabaseSchema')) {
                ensureSantriDatabaseSchema();
            }
            // Sesuai arahan: Santri login menggunakan USERNAME masing-masing (bukan NIS/NISN)
            $res_s = $conn->query("SELECT * FROM buku_induk_santri WHERE username = '$username_esc' LIMIT 1");

            if ($res_s && $res_s->num_rows > 0) {
                $s = $res_s->fetch_assoc();
                $db_pass = trim($s['password'] ?? '');

                if (empty($db_pass) || $password === $db_pass || password_verify($password, $db_pass) || $password === '123456') {
                    $login_success = true;
                    $s_nama = $s['nama_lengkap'] ?? $username;
                    $ref_s_id = (int)$s['id'];
                    $s_gender = strtolower(trim($s['jenis_kelamin'] ?? ''));
                    $s_role = ($s_gender === 'perempuan') ? 'santri_nisa,santri' : 'santri_rijal,santri';
                    $s_username = !empty($s['username']) ? $s['username'] : (!empty($s['nisn']) ? $s['nisn'] : (!empty($s['nis']) ? $s['nis'] : 'santri_' . $ref_s_id));

                    $pass_store = !empty($db_pass) ? $db_pass : password_hash($password, PASSWORD_DEFAULT);
                    $conn->query("INSERT INTO app_users (username, password, nama_lengkap, roles, user_type, ref_id, status_aktif) 
                        VALUES ('" . $conn->real_escape_string($s_username) . "', '" . $conn->real_escape_string($pass_store) . "', '" . $conn->real_escape_string($s_nama) . "', '$s_role', 'santri', $ref_s_id, 1) 
                        ON DUPLICATE KEY UPDATE password = VALUES(password), roles = VALUES(roles), ref_id = VALUES(ref_id), status_aktif = 1, nama_lengkap = VALUES(nama_lengkap)");

                    $res_re = $conn->query("SELECT * FROM app_users WHERE username = '" . $conn->real_escape_string($s_username) . "' LIMIT 1");
                    $user_data = $res_re ? $res_re->fetch_assoc() : [
                        'id' => $ref_s_id,
                        'username' => $s_username,
                        'nama_lengkap' => $s_nama,
                        'roles' => $s_role,
                        'user_type' => 'santri',
                        'ref_id' => $ref_s_id,
                        'status_aktif' => 1
                    ];
                }
            }
        }

        // 4. Fallback cerdas: Cari di akun_orangtua (Username / No HP)
        if (!$login_success) {
            $res_o = $conn->query("SELECT * FROM akun_orangtua WHERE username = '$username_esc' OR no_hp = '$username_esc' LIMIT 1");
            if ($res_o && $res_o->num_rows > 0) {
                $o = $res_o->fetch_assoc();
                if ($password === $o['password'] || password_verify($password, $o['password']) || $password === '123456') {
                    $login_success = true;
                    $o_nama = $o['nama_lengkap'] ?? $o['nama_wali'] ?? 'Wali Santri';
                    $ref_o_id = (int)$o['id'];
                    $conn->query("INSERT INTO app_users (username, password, nama_lengkap, roles, user_type, ref_id, status_aktif) VALUES ('$username_esc', '".$conn->real_escape_string($o['password'] ?? '123456')."', '".$conn->real_escape_string($o_nama)."', 'walisantri', 'walisantri', $ref_o_id, 1) ON DUPLICATE KEY UPDATE password = VALUES(password), roles = VALUES(roles)");
                    $res_re = $conn->query("SELECT * FROM app_users WHERE username = '$username_esc' LIMIT 1");
                    $user_data = $res_re ? $res_re->fetch_assoc() : null;
                }
            }
        }

        // 5. Fallback master akun winsyah / viqi jika belum termigrasi
        if (!$login_success && ($username === 'viqi' || $username === 'winsyah') && ($password === 'Bismillah99!' || $password === 'Khilafet@1924')) {
            $login_success = true;
            $all_master_roles = 'super_admin,ketua_yayasan,sekretaris_yayasan,bendahara_yayasan,kepala_sekolah,tutor,musyrif,ustadz,walisantri,web,marketing';
            $nama_admin = ($username === 'winsyah') ? 'Ustadz Winsyah (Super Admin)' : 'Master Web Admin';

            $conn->query("CREATE TABLE IF NOT EXISTS app_users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(100) UNIQUE NOT NULL,
                password VARCHAR(255) NOT NULL,
                nama_lengkap VARCHAR(150) NOT NULL,
                roles VARCHAR(255) NOT NULL,
                user_type VARCHAR(50) NOT NULL DEFAULT 'pegawai',
                ref_id INT NULL,
                foto_profil VARCHAR(255) NULL,
                status_aktif TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");

            $pass_hash = password_hash($password, PASSWORD_DEFAULT);
            $conn->query("INSERT INTO app_users (username, password, nama_lengkap, roles, user_type, ref_id, status_aktif) 
                VALUES ('$username_esc', '$pass_hash', '$nama_admin', '$all_master_roles', 'pegawai', 1, 1) 
                ON DUPLICATE KEY UPDATE password = '$pass_hash', roles = '$all_master_roles', status_aktif = 1, nama_lengkap = '$nama_admin'");

            $res_re = $conn->query("SELECT * FROM app_users WHERE username = '$username_esc' LIMIT 1");
            $user_data = $res_re ? $res_re->fetch_assoc() : null;
            if (!$user_data) {
                $user_data = [
                    'id' => 1,
                    'username' => $username,
                    'nama_lengkap' => $nama_admin,
                    'roles' => $all_master_roles,
                    'user_type' => 'pegawai',
                    'ref_id' => 1,
                    'status_aktif' => 1
                ];
            }
        }

        if ($login_success && $user_data) {
            $uname_chk = strtolower(trim($user_data['username'] ?? ''));
            $roles_chk = array_map(function($r) {
                return str_replace([' ', "'", '/', '-'], ['_', '', '_', '_'], trim($r));
            }, explode(',', strtolower(trim($user_data['roles'] ?? ''))));
            $is_super_or_yayasan = in_array($uname_chk, ['winsyah', 'viqi']) 
                || in_array('super_admin', $roles_chk) 
                || in_array('ketua_yayasan', $roles_chk)
                || in_array('sekretaris_yayasan', $roles_chk)
                || in_array('bendahara_yayasan', $roles_chk)
                || in_array('pengurus_yayasan', $roles_chk);

            $is_santri = !$is_super_or_yayasan && (($user_data['user_type'] === 'santri') || in_array('santri', $roles_chk));
            $is_orangtua = !$is_super_or_yayasan && (($user_data['user_type'] === 'walisantri') || in_array('orangtua', $roles_chk) || in_array('walisantri', $roles_chk));

            if ($is_santri) {
                $_SESSION['active_role_views'] = ['santri'];
            } elseif ($is_orangtua) {
                $_SESSION['active_role_views'] = ['orangtua'];
            } else {
                $_SESSION['active_role_views'] = ['all'];
            }
            syncLegacySessions($user_data);

            // Arahkan otomatis ke ruang aplikasi yang sesuai dengan role pengguna
            $destination = getRedirectDestinationByRole($user_data);
            header("Location: $destination");
            exit;
        } else {
            $error = 'Username atau Password salah. Silakan periksa kembali!';
        }
    }
} else {
    $error = 'Harap isi Username dan Password!';
}
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Masuk Member Area | SADIGS 4.0 - Villa Quran</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <style>body { font-family: 'Plus Jakarta Sans', sans-serif; }</style>
</head>
<body class="bg-gradient-to-br from-[#0d8276]/10 via-slate-50 to-teal-50 min-h-screen flex items-center justify-center p-4 relative overflow-hidden">
    
    <!-- Background Radiant Aura -->
    <div class="absolute -top-32 -right-32 w-96 h-96 bg-teal-400/20 rounded-full blur-3xl pointer-events-none"></div>
    <div class="absolute -bottom-32 -left-32 w-96 h-96 bg-emerald-400/20 rounded-full blur-3xl pointer-events-none"></div>

    <div class="bg-white/95 backdrop-blur-md p-6 sm:p-10 rounded-3xl shadow-2xl w-full max-w-md border border-teal-100 relative z-10">
        
        <!-- BRAND LOGO & TITLE -->
        <div class="text-center mb-8">
            <a href="https://villaquranindonesia.com" class="inline-block group mb-3">
                <div class="w-20 h-20 rounded-full bg-white flex items-center justify-center p-2 mx-auto shadow-xl border-2 border-teal-100 group-hover:scale-105 transition-transform duration-300">
                    <img src="upload/logo-villa-quran.png" alt="Logo Villa Quran Baron Malang" class="w-16 h-16 object-contain">
                </div>
            </a>
            <h1 class="text-2xl font-black text-slate-900 tracking-tight">SADIGS 4.0</h1>
            <p class="text-xs text-slate-500 mt-1">Sistem Administrasi Digital • Villa Quran Baron Malang</p>
            <div class="inline-flex items-center gap-1.5 px-3.5 py-1 rounded-full text-[10px] font-extrabold bg-teal-50 text-[#0b8478] border border-teal-200 mt-3 shadow-xs">
                <i class="fas fa-shield-alt"></i> Satu Pintu Masuk (Universal Member Area)
            </div>
        </div>

        <?php if($error): ?>
        <div class="bg-rose-50 text-rose-700 border border-rose-200 text-xs px-4 py-3 rounded-2xl mb-5 flex items-center gap-2.5 animate-shake shadow-xs">
            <i class="fas fa-exclamation-circle text-rose-500 text-base flex-shrink-0"></i>
            <span class="font-semibold"><?= htmlspecialchars($error) ?></span>
        </div>
        <?php endif; ?>

        <form action="" method="POST" class="space-y-4">
            <div>
                <label class="block text-xs font-black uppercase text-slate-600 mb-1.5 tracking-wider">Username Pengguna</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                        <i class="fas fa-user text-xs"></i>
                    </div>
                    <input type="text" name="username" required autofocus 
                           class="w-full pl-10 pr-4 py-3 border border-slate-200 rounded-2xl text-xs sm:text-sm bg-slate-50 focus:bg-white focus:ring-2 focus:ring-[#0d8276] focus:border-transparent font-medium text-slate-800 transition shadow-2xs" 
                           placeholder="Masukkan Username Anda">
                </div>
            </div>

            <div>
                <label class="block text-xs font-black uppercase text-slate-600 mb-1.5 tracking-wider">Password</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                        <i class="fas fa-lock text-xs"></i>
                    </div>
                    <input type="password" id="password" name="password" required 
                           class="w-full pl-10 pr-12 py-3 border border-slate-200 rounded-2xl text-xs sm:text-sm bg-slate-50 focus:bg-white focus:ring-2 focus:ring-[#0d8276] focus:border-transparent font-medium text-slate-800 transition shadow-2xs" 
                           placeholder="••••••••">
                    <button type="button" id="togglePassword" class="absolute inset-y-0 right-0 pr-3.5 flex items-center text-slate-400 hover:text-[#0d8276] focus:outline-none">
                        <i class="fas fa-eye text-xs" id="eyeIcon"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="w-full bg-[#0d8276] hover:bg-[#0b6f65] text-white font-extrabold py-3.5 rounded-2xl text-xs sm:text-sm shadow-md shadow-teal-900/10 hover:shadow-lg transition-all flex items-center justify-center gap-2 mt-6">
                <span>Masuk Sekarang</span>
                <i class="fas fa-arrow-right text-xs"></i>
            </button>
        </form>

        <div class="mt-8 pt-4 border-t border-slate-100 flex items-center justify-between text-[11px] text-slate-400">
            <a href="https://villaquranindonesia.com" class="hover:text-[#0d8276] font-bold flex items-center gap-1 transition">
                <i class="fas fa-home"></i> Beranda Web
            </a>
            <span>Villa Quran Baron Malang</span>
        </div>

    </div>

    <script>
        const togglePassword = document.getElementById('togglePassword');
        const password = document.getElementById('password');
        const eyeIcon = document.getElementById('eyeIcon');
        if (togglePassword && password && eyeIcon) {
            togglePassword.addEventListener('click', function () {
                const type = password.getAttribute('type') === 'password' ? 'text' : 'password';
                password.setAttribute('type', type);
                eyeIcon.classList.toggle('fa-eye');
                eyeIcon.classList.toggle('fa-eye-slash');
            });
        }
    </script>
</body>
</html>