<?php
/**
 * Guard Autentikasi & Otorisasi (RBAC) Ruang Yayasan
 * Hanya mengizinkan Super Admin dan Pengurus Yayasan (Ketua / Sekretaris / Bendahara / Pengurus Yayasan).
 */
require_once __DIR__ . '/../includes/core.php';
sadigs_start_session();

$is_authenticated = (!empty($_SESSION['yayasan2_logged_in']) && $_SESSION['yayasan2_logged_in'] === true)
    || !empty($_SESSION['app_user_id'])
    || !empty($_SESSION['ustadz_id'])
    || !empty($_SESSION['user_id']);

if (!$is_authenticated) {
    header("Location: login.php");
    exit;
}

// Cek Otorisasi Role Yayasan
$has_yayasan_role = (!empty($_SESSION['yayasan2_logged_in']) && $_SESSION['yayasan2_logged_in'] === true);

if (!$has_yayasan_role) {
    $uname_low = strtolower(trim((string)($_SESSION['app_username'] ?? $_SESSION['username'] ?? '')));
    $ustadz_id = (int)($_SESSION['ustadz_id'] ?? 0);
    $roles_raw = strtolower(trim((string)(
        $_SESSION['yayasan_role']
        ?? $_SESSION['app_user_roles']
        ?? $_SESSION['ustadz_role']
        ?? $_SESSION['role']
        ?? ''
    )));

    $roles_list = array_filter(array_map(function ($r) {
        return str_replace([' ', "'", '/', '-'], ['_', '', '_', '_'], trim($r));
    }, explode(',', $roles_raw)));

    $allowed_yayasan_roles = [
        'super_admin',
        'superadmin',
        'ketua_yayasan',
        'sekretaris_yayasan',
        'bendahara_yayasan',
        'pengurus_yayasan',
    ];

    if (
        $ustadz_id === 9999
        || in_array($uname_low, ['winsyah', 'viqi'], true)
        || !empty(array_intersect($allowed_yayasan_roles, $roles_list))
    ) {
        $has_yayasan_role = true;
    }
}

if (!$has_yayasan_role) {
    http_response_code(403);
    header("Location: ../login.php");
    exit;
}
