<?php
/**
 * api-ganti-password.php
 * Endpoint AJAX Terpadu untuk Penggantian Password (Pegawai, Santri, dan Walisantri)
 * Otomatis mematikan alarm peringatan password default setelah berhasil disimpan.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/koneksi.php';

header('Content-Type: application/json');

// 1. Verifikasi Sesi Login Aktif
$user_id = null;
$user_type = null;
$username = null;

if (isset($_SESSION['app_user_id']) && !empty($_SESSION['app_user_id'])) {
    $user_id = (int)$_SESSION['app_user_id'];
    $user_type = $_SESSION['app_user_type'] ?? 'pegawai';
    $username = $_SESSION['app_username'] ?? '';
} elseif (isset($_SESSION['ustadz_id']) && !empty($_SESSION['ustadz_id'])) {
    $user_id = (int)$_SESSION['ustadz_id'];
    $user_type = 'pegawai';
    $username = $_SESSION['ustadz_username'] ?? '';
} elseif (isset($_SESSION['santri_id']) && !empty($_SESSION['santri_id'])) {
    $user_id = (int)$_SESSION['santri_id'];
    $user_type = 'santri';
    $username = $_SESSION['santri_username'] ?? '';
} elseif (isset($_SESSION['orangtua_id']) && !empty($_SESSION['orangtua_id'])) {
    $user_id = (int)$_SESSION['orangtua_id'];
    $user_type = 'walisantri';
    $username = $_SESSION['orangtua_username'] ?? '';
}

if (!$user_id) {
    echo json_encode(['status' => 'error', 'message' => 'Sesi login tidak valid. Silakan login kembali.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Metode permintaan tidak diizinkan.']);
    exit;
}

// 2. Ambil dan Validasi Input Password Baru
$password_baru = trim($_POST['password_baru'] ?? '');
$password_konfirmasi = trim($_POST['password_konfirmasi'] ?? '');

if (empty($password_baru) || empty($password_konfirmasi)) {
    echo json_encode(['status' => 'error', 'message' => 'Password baru dan konfirmasi password wajib diisi!']);
    exit;
}

if (strlen($password_baru) < 6) {
    echo json_encode(['status' => 'error', 'message' => 'Password baru minimal harus 6 karakter demi keamanan!']);
    exit;
}

if ($password_baru !== $password_konfirmasi) {
    echo json_encode(['status' => 'error', 'message' => 'Password baru dan konfirmasi password tidak cocok!']);
    exit;
}

// Larangan menggunakan password standar yang terlalu mudah ditebak
$forbidden_passwords = ['123456', '12345678', '123456789', 'password', 'admin123', 'santri123', 'bismillah'];
if (in_array(strtolower($password_baru), $forbidden_passwords)) {
    echo json_encode(['status' => 'error', 'message' => 'Password terlalu mudah ditebak! Harap gunakan kombinasi huruf dan angka yang unik.']);
    exit;
}

if (!empty($username) && strtolower($password_baru) === strtolower($username)) {
    echo json_encode(['status' => 'error', 'message' => 'Password tidak boleh sama persis dengan username Anda!']);
    exit;
}

// 3. Self-Healing Schema: Pastikan kolom is_default_password ada di semua tabel terkait
@$conn->query("ALTER TABLE app_users ADD COLUMN is_default_password TINYINT(1) DEFAULT 1 AFTER status_aktif");
@$conn->query("ALTER TABLE akun_ustadz ADD COLUMN is_default_password TINYINT(1) DEFAULT 1 AFTER status_pegawai");
@$conn->query("ALTER TABLE buku_induk_santri ADD COLUMN is_default_password TINYINT(1) DEFAULT 1 AFTER password");
@$conn->query("ALTER TABLE akun_orangtua ADD COLUMN is_default_password TINYINT(1) DEFAULT 1 AFTER password");

// 4. Enkripsi Password Baru
$hashed_password = password_hash($password_baru, PASSWORD_DEFAULT);
$plain_password_escaped = $conn->real_escape_string($password_baru);
$hash_escaped = $conn->real_escape_string($hashed_password);

$success = false;

// 5. Sinkronisasi Pembaruan Password ke Tabel Utama & Referensi
// A. Update di app_users
if (isset($_SESSION['app_user_id'])) {
    $uid = (int)$_SESSION['app_user_id'];
    $stmt_app = $conn->prepare("UPDATE app_users SET password = ?, is_default_password = 0 WHERE id = ?");
    if ($stmt_app) {
        $stmt_app->bind_param("si", $hashed_password, $uid);
        $stmt_app->execute();
        $stmt_app->close();
        $success = true;
    }
}

// B. Update di akun_ustadz (untuk Pegawai / Asatidz / Guru / Musyrif)
if (isset($_SESSION['ustadz_id']) || $user_type === 'pegawai') {
    $ust_id = isset($_SESSION['ustadz_id']) ? (int)$_SESSION['ustadz_id'] : $user_id;
    $stmt_ust = $conn->prepare("UPDATE akun_ustadz SET password = ?, is_default_password = 0 WHERE id = ?");
    if ($stmt_ust) {
        $stmt_ust->bind_param("si", $plain_password_escaped, $ust_id);
        $stmt_ust->execute();
        $stmt_ust->close();
        $success = true;
    }
    // Update juga di app_users yang terhubung
    $conn->query("UPDATE app_users SET password = '$hash_escaped', is_default_password = 0 WHERE (user_type = 'pegawai' AND ref_id = $ust_id) OR username = '" . $conn->real_escape_string($username) . "'");
}

// C. Update di buku_induk_santri (untuk Santri)
if (isset($_SESSION['santri_id']) || $user_type === 'santri') {
    $s_id = isset($_SESSION['santri_id']) ? (int)$_SESSION['santri_id'] : $user_id;
    $stmt_s = $conn->prepare("UPDATE buku_induk_santri SET password = ?, is_default_password = 0 WHERE id = ?");
    if ($stmt_s) {
        $stmt_s->bind_param("si", $plain_password_escaped, $s_id);
        $stmt_s->execute();
        $stmt_s->close();
        $success = true;
    }
    // Update juga di app_users yang terhubung
    $conn->query("UPDATE app_users SET password = '$hash_escaped', is_default_password = 0 WHERE (user_type = 'santri' AND ref_id = $s_id) OR username = '" . $conn->real_escape_string($username) . "'");
}

// D. Update di akun_orangtua (untuk Wali Santri)
if (isset($_SESSION['orangtua_id']) || $user_type === 'walisantri') {
    $o_id = isset($_SESSION['orangtua_id']) ? (int)$_SESSION['orangtua_id'] : $user_id;
    $stmt_o = $conn->prepare("UPDATE akun_orangtua SET password = ?, is_default_password = 0 WHERE id = ?");
    if ($stmt_o) {
        $stmt_o->bind_param("si", $plain_password_escaped, $o_id);
        $stmt_o->execute();
        $stmt_o->close();
        $success = true;
    }
    // Update juga di app_users yang terhubung
    $conn->query("UPDATE app_users SET password = '$hash_escaped', is_default_password = 0 WHERE (user_type = 'walisantri' AND ref_id = $o_id) OR username = '" . $conn->real_escape_string($username) . "'");
}

if ($success) {
    $_SESSION['is_default_password'] = 0;
    echo json_encode([
        'status' => 'success',
        'message' => 'Alhamdulillah! Password baru Anda berhasil disimpan. Alarm bahaya telah dinonaktifkan dan akun Anda kini aman.'
    ]);
} else {
    echo json_encode(['status' => 'error', 'message' => 'Gagal memperbarui password di database: ' . $conn->error]);
}
exit;
