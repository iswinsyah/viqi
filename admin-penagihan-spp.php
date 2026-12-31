<?php
date_default_timezone_set('Asia/Jakarta');
require_once 'auth-ustadz.php';
require_once 'koneksi.php';

$active_menu = 'penagihan_spp';
$ustadz_id = $_SESSION['ustadz_id'];
$user_roles = isset($_SESSION['ustadz_role']) ? explode(',', $_SESSION['ustadz_role']) : [];
if (isset($_SESSION['ustadz_id']) && $_SESSION['ustadz_id'] == 9999) {
    if (!in_array('super_admin', $user_roles)) {
        $user_roles[] = 'super_admin';
    }
}
$user_roles = array_map('trim', $user_roles);
$is_admin = in_array('admin_sekolah', $user_roles) || in_array('super_admin', $user_roles) || in_array('kepala_sekolah', $user_roles);

require_once 'includes/tagihan-spp.php';
tagihan_siapkan_tabel($conn);

// Kirim pengingat: status dicek ulang di server, riwayatnya dipakai bersama panel Yayasan.
if ($_SERVER["REQUEST_METHOD"] == "POST" && ($_POST['action'] ?? '') === 'kirim_tagihan') {
    tagihan_tangani_kirim($conn, (int)$ustadz_id, $is_admin);
}
$daftar_tagihan = tagihan_status($conn);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Penagihan SPP Walisantri | SADIGS 4.0</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">

    <?php include 'sidebar-hr.php'; ?>

    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-6 z-10 flex-shrink-0">
            <div class="flex items-center">
                <button id="open-sidebar-hr" class="text-gray-500 hover:text-gray-700 md:hidden mr-4"><i class="fas fa-bars text-xl"></i></button>
                <h2 class="font-bold text-gray-800">SADIGS 4.0 (Keuangan Sekolah)</h2>
            </div>
            <div class="h-8 w-8 rounded-full bg-emerald-600 flex items-center justify-center text-white font-bold shadow-sm">
                <?= strtoupper(substr($_SESSION['ustadz_nama'], 0, 1)) ?>
            </div>
        </header>

        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-gray-50 p-6">
            
            <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900 tracking-tight flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-gradient-to-tr from-emerald-600 to-teal-500 flex items-center justify-center text-white shadow-md shadow-emerald-200">
                            <i class="fas fa-comment-dollar text-lg"></i>
                        </div>
                        <span>Penagihan SPP & Tunggakan</span>
                    </h1>
                    <p class="text-xs sm:text-sm text-gray-500 mt-1">Pantau kewajiban SPP walisantri bulanan dan kirim pengingat digital via WhatsApp.</p>
                </div>
            </div>

            <?php $url_kirim = 'admin-penagihan-spp.php'; include 'includes/tagihan-tabel.php'; ?>

        </main>
    </div>

    <script>
        document.getElementById('open-sidebar-hr').addEventListener('click', () => { 
            document.getElementById('sidebar-hr').classList.toggle('hidden'); 
            document.getElementById('sidebar-overlay-hr').classList.toggle('hidden'); 
        });
    </script>
</body>
</html>
