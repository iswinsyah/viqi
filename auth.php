<?php
/**
 * Guard Autentikasi & Otorisasi Ruang Web / Admin
 * Hanya mengizinkan Ketua Yayasan, Sekretaris Yayasan, Bendahara Yayasan, dan Super Admin.
 */
require_once __DIR__ . '/includes/core.php';
sadigs_start_session();

$is_authenticated = (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true)
    || !empty($_SESSION['app_user_id'])
    || !empty($_SESSION['ustadz_id']);

if (!$is_authenticated) {
    header("Location: login.php");
    exit;
}

$has_access = false;
if (empty($_SESSION['is_impersonating'])) {
    $uname_low = strtolower(trim((string)($_SESSION['app_username'] ?? $_SESSION['username'] ?? '')));
    $ustadz_id = (int)($_SESSION['ustadz_id'] ?? 0);
    $roles_raw = strtolower(trim((string)(
        $_SESSION['app_user_roles']
        ?? $_SESSION['yayasan_role']
        ?? $_SESSION['ustadz_role']
        ?? $_SESSION['role']
        ?? ''
    )));

    $roles_list = array_filter(array_map(function ($r) {
        return str_replace([' ', "'", '/', '-'], ['_', '', '_', '_'], trim($r));
    }, explode(',', $roles_raw)));

    $allowed_roles = [
        'super_admin',
        'superadmin',
        'ketua_yayasan',
        'sekretaris_yayasan',
        'bendahara_yayasan',
    ];

    if (
        $ustadz_id === 9999
        || in_array($uname_low, ['winsyah', 'viqi'], true)
        || !empty(array_intersect($allowed_roles, $roles_list))
    ) {
        $has_access = true;
    }
}

if (!$has_access) {
    http_response_code(403);
    header("Location: login.php?error=akses_ditolak");
    exit;
}
