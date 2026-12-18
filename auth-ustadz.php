<?php
session_start();
if (!isset($_SESSION['ustadz_logged_in']) || $_SESSION['ustadz_logged_in'] !== true) {
    header("Location: login-ustadz.php");
    exit;
}

// Cek jika akun dinonaktifkan / diblokir saat session berjalan
if (isset($_SESSION['ustadz_id']) && $_SESSION['ustadz_id'] != 9999) {
    require_once 'koneksi.php';
    $chk_id = (int)$_SESSION['ustadz_id'];
    $res_chk = $conn->query("SELECT status_pegawai, is_active, role FROM akun_ustadz WHERE id = $chk_id LIMIT 1");
    if ($res_chk && $res_chk->num_rows > 0) {
        $row_chk = $res_chk->fetch_assoc();
        $st_peg = $row_chk['status_pegawai'] ?? '';
        $is_act = isset($row_chk['is_active']) ? (int)$row_chk['is_active'] : 1;
        if ($st_peg === 'Nonaktif' || $is_act === 0) {
            session_destroy();
            header("Location: login-ustadz.php");
            exit;
        }

        // Kepatuhan Persetujuan Peraturan Musyrif/Musyrifah (Berlaku mulai 1 Januari 2027)
        $is_imp = isset($_SESSION['is_impersonating']) && $_SESSION['is_impersonating'] === true;
        if (!$is_imp && file_exists(__DIR__ . '/includes/helpers/peraturan_compliance.php')) {
            require_once __DIR__ . '/includes/helpers/peraturan_compliance.php';
            $comp_roles = !empty($row_chk['role']) ? explode(',', $row_chk['role']) : explode(',', $_SESSION['ustadz_role'] ?? '');
            $comp_status = get_peraturan_compliance_status($conn, $chk_id, $comp_roles);
            $_SESSION['peraturan_compliance_locked'] = $comp_status['locked'];
            if ($comp_status['locked']) {
                $curr_script = basename($_SERVER['PHP_SELF']);
                $curr_view = $_GET['view'] ?? '';
                if (!($curr_script === 'admin-ustadz.php' && $curr_view === 'peraturan_role') && $curr_script !== 'logout-ustadz.php') {
                    header("Location: admin-ustadz.php?view=peraturan_role&locked_compliance=1");
                    exit;
                }
            }
        }
    }
}
?>