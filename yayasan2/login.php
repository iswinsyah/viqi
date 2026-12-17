<?php
// AKTIFKAN ERROR REPORTING SECARA PAKSA UNTUK DEBUGGING
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../koneksi.php';
require_once __DIR__ . '/../auth-unified.php';

if (isset($_SESSION['yayasan2_logged_in']) && $_SESSION['yayasan2_logged_in'] === true) {
    header("Location: index.php");
    exit;
}

$error = '';

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if ($username === 'lduai' && $password === '1924') {
        $_SESSION['yayasan2_logged_in'] = true;
        $_SESSION['nama_lengkap'] = 'Pengurus Yayasan';
        $_SESSION['username'] = 'lduai';
        $_SESSION['yayasan_role'] = 'Pengurus Yayasan';
        header("Location: index.php");
        exit;
    }

    if (!empty($username) && !empty($password) && isset($conn) && $conn) {
        $username_esc = $conn->real_escape_string($username);
        $login_valid = false;
        $user_data = null;
        $status_pegawai = '';

        // 1. Cek di akun_ustadz terlebih dahulu agar role & status_pegawai terbaru selalu terbaca
        $res_u = $conn->query("SELECT * FROM akun_ustadz WHERE username = '$username_esc' LIMIT 1");
        if ($res_u && $res_u->num_rows > 0) {
            $u = $res_u->fetch_assoc();
            $is_nonaktif = (isset($u['is_active']) && (int)$u['is_active'] === 0) || (($u['status_pegawai'] ?? '') === 'Nonaktif');
            if ($is_nonaktif) {
                $error = 'Akun Anda saat ini nonaktif. Silakan hubungi Ketua Yayasan.';
            } elseif ($password === $u['password'] || password_verify($password, $u['password'])) {
                $login_valid = true;
                $status_pegawai = $u['status_pegawai'] ?? '';
                $u_role = $u['role'] ?? 'ustadz';
                $u_nama = $u['nama'] ?? ($u['nama_lengkap'] ?? $username);
                $ref_id = (int)$u['id'];
                $conn->query("INSERT INTO app_users (username, password, nama_lengkap, roles, user_type, ref_id, status_aktif) VALUES ('$username_esc', '" . $conn->real_escape_string($u['password']) . "', '" . $conn->real_escape_string($u_nama) . "', '" . $conn->real_escape_string($u_role) . "', 'pegawai', $ref_id, 1) ON DUPLICATE KEY UPDATE password = VALUES(password), nama_lengkap = VALUES(nama_lengkap), roles = VALUES(roles), ref_id = VALUES(ref_id), status_aktif = 1");
                $res_app = $conn->query("SELECT * FROM app_users WHERE username = '$username_esc' LIMIT 1");
                $user_data = $res_app ? $res_app->fetch_assoc() : [
                    'id' => $ref_id,
                    'ref_id' => $ref_id,
                    'username' => $u['username'],
                    'nama_lengkap' => $u_nama,
                    'roles' => $u_role,
                    'user_type' => 'pegawai',
                    'status_aktif' => 1
                ];
            }
        }

        // 2. Jika tidak ditemukan di akun_ustadz, cek di app_users (misal winsyah / viqi)
        if (!$login_valid && empty($error)) {
            $res_app = $conn->query("SELECT * FROM app_users WHERE username = '$username_esc' AND status_aktif = 1 LIMIT 1");
            if ($res_app && $res_app->num_rows > 0) {
                $cand = $res_app->fetch_assoc();
                if ($password === $cand['password'] || password_verify($password, $cand['password'])) {
                    $login_valid = true;
                    $user_data = $cand;
                }
            }
        }

        if ($login_valid && $user_data) {
            $uname_low = strtolower(trim($user_data['username'] ?? ''));
            $raw_roles = array_filter(array_map('trim', explode(',', strtolower($user_data['roles'] ?? ''))));
            $norm_roles = array_map(function($r) {
                return str_replace([' ', "'", '/', '-'], ['_', '', '_', '_'], $r);
            }, $raw_roles);

            $allowed_yayasan_roles = ['super_admin', 'ketua_yayasan', 'sekretaris_yayasan', 'bendahara_yayasan', 'pengurus_yayasan'];
            $has_yayasan_access = in_array($uname_low, ['winsyah', 'viqi'])
                || !empty(array_intersect($allowed_yayasan_roles, $norm_roles))
                || strtolower(trim($status_pegawai)) === 'pengurus yayasan';

            if ($has_yayasan_access) {
                $_SESSION['yayasan2_logged_in'] = true;
                $_SESSION['nama_lengkap'] = $user_data['nama_lengkap'] ?? $username;
                $_SESSION['username'] = $user_data['username'] ?? $username;
                $_SESSION['yayasan_role'] = $user_data['roles'] ?? ($status_pegawai ?: 'Pengurus Yayasan');
                $_SESSION['active_role_views'] = ['all'];
                syncLegacySessions($user_data);
                header("Location: index.php");
                exit;
            } else {
                $error = 'Akun Anda tidak memiliki akses ke Ruang Yayasan (khusus Pengurus Yayasan).';
            }
        } elseif (empty($error)) {
            $error = 'Username atau Password salah!';
        }
    } elseif (empty($error)) {
        $error = 'Username atau Password salah!';
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Akses Yayasan 2 | Villa Quran</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-gradient-to-br from-[#0b8478]/10 via-slate-50 to-teal-50 min-h-screen flex items-center justify-center p-4 relative overflow-hidden">
    <!-- Radiant Aura Background -->
    <div class="absolute -top-32 -right-32 w-96 h-96 bg-teal-400/20 rounded-full blur-3xl pointer-events-none"></div>
    <div class="absolute -bottom-32 -left-32 w-96 h-96 bg-emerald-400/20 rounded-full blur-3xl pointer-events-none"></div>

    <div class="bg-white/95 backdrop-blur-md p-6 sm:p-10 rounded-3xl shadow-2xl w-full max-w-md border border-teal-100 relative z-10">
        <div class="text-center mb-8">
            <a href="https://villaquranindonesia.com" class="inline-block group mb-3">
                <div class="w-20 h-20 rounded-full bg-white flex items-center justify-center p-2 mx-auto shadow-xl border-2 border-teal-100 group-hover:scale-105 transition-transform duration-300">
                    <img src="../upload/logo-villa-quran.png" alt="Logo Villa Quran Baron Malang" class="w-16 h-16 object-contain">
                </div>
            </a>
            <h1 class="text-2xl font-black text-slate-900 tracking-tight">Ruang Yayasan</h1>
            <p class="text-xs text-slate-500 mt-1">Sistem Administrasi Digital • Pengurus Lembaga</p>
        </div>

        <?php if($error): ?>
        <div class="bg-rose-50 text-rose-700 border border-rose-200 text-xs px-4 py-3 rounded-2xl mb-5 flex items-center gap-2.5 shadow-xs">
            <i class="fas fa-exclamation-circle text-rose-500 text-base flex-shrink-0"></i>
            <span class="font-semibold"><?= htmlspecialchars($error) ?></span>
        </div>
        <?php endif; ?>

        <form action="" method="POST" class="space-y-4">
            <div>
                <label class="block text-xs font-black uppercase text-slate-600 mb-1.5 tracking-wider">Username</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                        <i class="fas fa-user text-xs"></i>
                    </div>
                    <input type="text" name="username" required autofocus class="w-full pl-10 pr-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl text-xs font-bold text-slate-800 focus:ring-2 focus:ring-[#0b8478] focus:bg-white focus:outline-none transition" placeholder="Username pengurus yayasan">
                </div>
            </div>
            <div>
                <label class="block text-xs font-black uppercase text-slate-600 mb-1.5 tracking-wider">Password</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                        <i class="fas fa-lock text-xs"></i>
                    </div>
                    <input type="password" name="password" required class="w-full pl-10 pr-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl text-xs font-bold text-slate-800 focus:ring-2 focus:ring-[#0b8478] focus:bg-white focus:outline-none transition" placeholder="••••••••">
                </div>
            </div>
            <button type="submit" class="w-full py-3.5 px-4 rounded-2xl bg-gradient-to-r from-[#0b8478] to-[#086a60] hover:from-[#097368] hover:to-[#06534b] text-white font-black text-xs uppercase tracking-wider shadow-lg shadow-teal-900/20 hover:shadow-teal-900/30 transform hover:-translate-y-0.5 active:translate-y-0 transition duration-150">
                Masuk Ruang Yayasan
            </button>
        </form>
        <div class="mt-6 text-center">
            <a href="https://villaquranindonesia.com" class="text-xs font-bold text-slate-500 hover:text-[#0b8478] transition flex items-center justify-center gap-1.5">
                <i class="fas fa-arrow-left text-[10px]"></i> Kembali ke Beranda
            </a>
        </div>
    </div>
</body>
</html>