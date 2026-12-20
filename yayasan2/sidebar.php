<?php
// Ambil info user dari session jika tersedia
$y_nama = $_SESSION['nama_lengkap'] ?? ($_SESSION['app_user_nama'] ?? ($_SESSION['ustadz_nama'] ?? ($_SESSION['yayasan_user'] ?? 'Pengurus Yayasan')));
$y_user = $_SESSION['username'] ?? ($_SESSION['app_username'] ?? 'yayasan');
$y_role = $_SESSION['yayasan_role'] ?? ($_SESSION['app_user_roles'] ?? ($_SESSION['ustadz_role'] ?? ($_SESSION['role'] ?? 'Pengurus Yayasan')));
$y_foto = $_SESSION['foto_profil'] ?? '';
$curr_file = basename($_SERVER['PHP_SELF']);

// Ambil role utama untuk badge singkat & ringkasan role rapi
$y_roles_arr = array_values(array_filter(array_map('trim', explode(',', (string)$y_role))));
$y_primary_badge = 'Pengurus Yayasan';
if (in_array('super_admin', array_map('strtolower', $y_roles_arr), true)) {
    $y_primary_badge = 'Super Admin';
} elseif (in_array('ketua_yayasan', array_map('strtolower', $y_roles_arr), true)) {
    $y_primary_badge = 'Ketua Yayasan';
} elseif (in_array('sekretaris_yayasan', array_map('strtolower', $y_roles_arr), true)) {
    $y_primary_badge = 'Sekretaris Yayasan';
} elseif (in_array('bendahara_yayasan', array_map('strtolower', $y_roles_arr), true)) {
    $y_primary_badge = 'Bendahara Yayasan';
}
$y_role_summary = implode(' • ', array_map(function ($r) {
    return ucwords(str_replace('_', ' ', $r));
}, array_slice($y_roles_arr, 0, 3)));
?>
<!-- SIDEBAR OVERLAY UNTUK MOBILE -->
<div id="sidebar-overlay-yayasan2" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-40 hidden md:hidden transition-opacity"></div>

<!-- DESKTOP & MOBILE DRAWER SIDEBAR (DEEP EMERALD THEME) -->
<aside id="sidebar-yayasan2" class="bg-gradient-to-b from-[#0b6f55] via-[#095d47] to-[#074b39] text-white w-64 lg:w-[270px] flex-shrink-0 hidden md:flex flex-col z-50 transition-all duration-300 fixed md:sticky top-0 h-screen shadow-2xl border-r border-emerald-900/40">
    
    <!-- SIDEBAR HEADER: BRAND LOGO SADIGS -->
    <div class="px-5 py-5 border-b border-white/10 flex items-center justify-between flex-shrink-0">
        <a href="index.php" class="flex items-center space-x-3 group">
            <div class="w-11 h-11 rounded-full bg-white flex items-center justify-center p-1.5 shadow-md flex-shrink-0 group-hover:scale-105 transition-transform">
                <img src="../upload/logo-villa-quran.png" alt="Logo Villa Quran" class="w-8 h-8 object-contain">
            </div>
            <div>
                <h1 class="font-black text-xl tracking-wide text-white leading-none">SADIGS</h1>
                <p class="text-[11px] text-emerald-100/80 font-medium tracking-tight mt-1">Aplikasi Ruang Yayasan</p>
            </div>
        </a>
        <button id="close-sidebar-yayasan2" class="md:hidden text-emerald-200 hover:text-white p-1 rounded-lg focus:outline-none">
            <i class="fas fa-times text-lg"></i>
        </button>
    </div>

    <!-- SIDEBAR PROFILE CARD -->
    <div class="px-4 py-3.5 border-b border-white/10 flex-shrink-0">
        <div class="bg-white/10 backdrop-blur-xs border border-white/15 rounded-2xl p-3 flex items-center space-x-3">
            <div class="w-11 h-11 rounded-full bg-white text-[#0b6f55] flex items-center justify-center font-black text-base shadow-sm border-2 border-emerald-200/70 overflow-hidden flex-shrink-0">
                <?php if (!empty($y_foto)): ?>
                    <img src="<?= htmlspecialchars($y_foto) ?>" alt="Avatar" class="w-full h-full object-cover">
                <?php else: ?>
                    <i class="fas fa-user text-[#0b6f55]"></i>
                <?php endif; ?>
            </div>
            <div class="overflow-hidden flex-1 min-w-0">
                <h4 class="font-bold text-xs text-white truncate leading-tight"><?= htmlspecialchars($y_nama) ?></h4>
                <span class="inline-block px-2 py-0.5 bg-emerald-400/20 text-emerald-100 rounded-full text-[9px] font-bold border border-emerald-300/30 mt-1">
                    <?= htmlspecialchars($y_primary_badge) ?>
                </span>
                <p class="text-[10px] text-emerald-100/75 truncate mt-0.5">@<?= htmlspecialchars($y_user) ?></p>
                <?php if ($y_role_summary !== ''): ?>
                <p class="text-[9px] text-emerald-100/60 truncate mt-0.5"><?= htmlspecialchars($y_role_summary) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- SIDEBAR NAVIGATION LINKS -->
    <nav class="flex-1 overflow-y-auto px-3.5 py-4 space-y-1.5 text-xs no-scrollbar">
        <a href="index.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_file === 'index.php') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-home w-4 text-center text-sm"></i>
            <span>Home (Yayasan)</span>
        </a>
        <a href="../admin-absensi-pegawai.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_file === 'admin-absensi-pegawai.php' || $curr_file === 'admin-ustadz.php') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-user-tie w-4 text-center text-sm"></i>
            <span>Ruang Pegawai</span>
        </a>
        <a href="../ruang-santri.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_file === 'ruang-santri.php') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-book-quran w-4 text-center text-sm"></i>
            <span>Ruang Santri</span>
        </a>
        <a href="../dashboard-orangtua.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_file === 'dashboard-orangtua.php') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-users w-4 text-center text-sm"></i>
            <span>Ruang Orangtua</span>
        </a>
        <a href="../dashboard-psb.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_file === 'dashboard-psb.php' || $curr_file === 'admin-spmb.php') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-user-graduate w-4 text-center text-sm"></i>
            <span>Ruang PSB</span>
        </a>
        <a href="../dashboard-marketing.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_file === 'dashboard-marketing.php' || $curr_file === 'admin-ai-hub.php') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-globe w-4 text-center text-sm"></i>
            <span>Ruang Web & AI</span>
        </a>
    </nav>

    <!-- SIDEBAR FOOTER: KELUAR -->
    <div class="p-4 border-t border-white/10 flex-shrink-0">
        <a href="../logout-ustadz.php" onclick="return confirmLink(event, this, 'Yakin ingin keluar dari sistem?', {icon:'warning', confirmText:'Ya, Keluar', confirmColor:'#e11d48'});" class="flex items-center justify-center gap-2 w-full py-2.5 px-4 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs shadow-md transition">
            <i class="fas fa-arrow-right-from-bracket"></i> Keluar
        </a>
    </div>
</aside>

<!-- BOTTOM NAVIGATION BAR (HANYA MUNCUL DI MOBILE / md:hidden) -->
<nav class="md:hidden fixed bottom-0 inset-x-0 left-0 right-0 w-full m-0 min-h-16 bg-[#095d47] border-t border-white/15 shadow-[0_-4px_25px_rgba(0,0,0,0.25)] z-40 px-2 py-1.5 pb-safe flex items-center justify-center" style="left:0; right:0; width:100vw; max-width:100%;">
    <div class="w-full max-w-md mx-auto flex items-center justify-around">
        <a href="index.php" class="flex flex-col items-center justify-center flex-1 py-1 <?= ($curr_file === 'index.php') ? 'text-white font-bold' : 'text-emerald-100/80 hover:text-white font-semibold' ?> text-[10px] transition">
            <div class="w-10 h-7 rounded-full <?= ($curr_file === 'index.php') ? 'bg-white/20' : '' ?> flex items-center justify-center mb-0.5">
                <i class="fas fa-home text-sm"></i>
            </div>
            <span>Home</span>
        </a>
        <a href="../admin-absensi-pegawai.php" class="flex flex-col items-center justify-center flex-1 py-1 <?= ($curr_file === 'admin-absensi-pegawai.php' || $curr_file === 'admin-ustadz.php') ? 'text-white font-bold' : 'text-emerald-100/80 hover:text-white font-semibold' ?> text-[10px] transition">
            <div class="w-10 h-7 rounded-full <?= ($curr_file === 'admin-absensi-pegawai.php' || $curr_file === 'admin-ustadz.php') ? 'bg-white/20' : '' ?> flex items-center justify-center mb-0.5">
                <i class="fas fa-user-tie text-sm"></i>
            </div>
            <span>Pegawai</span>
        </a>
        <a href="../ruang-santri.php" class="flex flex-col items-center justify-center flex-1 py-1 <?= ($curr_file === 'ruang-santri.php') ? 'text-white font-bold' : 'text-emerald-100/80 hover:text-white font-semibold' ?> text-[10px] transition">
            <div class="w-10 h-7 rounded-full <?= ($curr_file === 'ruang-santri.php') ? 'bg-white/20' : '' ?> flex items-center justify-center mb-0.5">
                <i class="fas fa-book-quran text-sm"></i>
            </div>
            <span>Santri</span>
        </a>
        <a href="../dashboard-orangtua.php" class="flex flex-col items-center justify-center flex-1 py-1 <?= ($curr_file === 'dashboard-orangtua.php') ? 'text-white font-bold' : 'text-emerald-100/80 hover:text-white font-semibold' ?> text-[10px] transition">
            <div class="w-10 h-7 rounded-full <?= ($curr_file === 'dashboard-orangtua.php') ? 'bg-white/20' : '' ?> flex items-center justify-center mb-0.5">
                <i class="fas fa-users text-sm"></i>
            </div>
            <span>Orangtua</span>
        </a>
        <a href="../dashboard-psb.php" class="flex flex-col items-center justify-center flex-1 py-1 <?= ($curr_file === 'dashboard-psb.php' || $curr_file === 'admin-spmb.php') ? 'text-white font-bold' : 'text-emerald-100/80 hover:text-white font-semibold' ?> text-[10px] transition">
            <div class="w-10 h-7 rounded-full <?= ($curr_file === 'dashboard-psb.php' || $curr_file === 'admin-spmb.php') ? 'bg-white/20' : '' ?> flex items-center justify-center mb-0.5">
                <i class="fas fa-user-graduate text-sm"></i>
            </div>
            <span>PSB</span>
        </a>
        <a href="../logout-ustadz.php" onclick="return confirmLink(event, this, 'Yakin ingin keluar dari sistem?', {icon:'warning', confirmText:'Ya, Keluar', confirmColor:'#e11d48'});" class="flex flex-col items-center justify-center flex-1 py-1 text-emerald-100/80 hover:text-rose-200 font-semibold text-[10px] transition">
            <div class="w-10 h-7 rounded-full flex items-center justify-center mb-0.5">
                <i class="fas fa-arrow-right-from-bracket text-sm"></i>
            </div>
            <span>Keluar</span>
        </a>
    </div>
</nav>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const openBtn = document.getElementById('open-sidebar-yayasan2');
    const closeBtn = document.getElementById('close-sidebar-yayasan2');
    const sidebar = document.getElementById('sidebar-yayasan2');
    const overlay = document.getElementById('sidebar-overlay-yayasan2');

    function openSidebar() {
        if (sidebar && overlay) {
            sidebar.classList.remove('hidden');
            overlay.classList.remove('hidden');
        }
    }

    function closeSidebar() {
        if (sidebar && overlay) {
            sidebar.classList.add('hidden');
            overlay.classList.add('hidden');
        }
    }

    if (openBtn) openBtn.addEventListener('click', openSidebar);
    if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
    if (overlay) overlay.addEventListener('click', closeSidebar);
});
</script>
