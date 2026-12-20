<?php
$curr_active = $active_menu ?? '';
$ortu_nama = $_SESSION['orangtua_nama'] ?? 'Orang Tua / Wali';
?>
<!-- SIDEBAR OVERLAY -->
<div id="sidebar-overlay-orangtua" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-40 hidden md:hidden transition-opacity"></div>

<!-- SIDEBAR KHUSUS ORANG TUA (DEEP EMERALD THEME) -->
<aside id="sidebar-orangtua" class="bg-gradient-to-b from-[#0b6f55] via-[#095d47] to-[#074b39] text-white w-64 lg:w-[270px] flex-shrink-0 hidden md:flex flex-col z-50 transition-all duration-300 fixed md:sticky top-0 h-screen shadow-2xl border-r border-emerald-900/40 left-0">
    
    <!-- SIDEBAR HEADER: BRAND LOGO SADIGS -->
    <div class="px-5 py-5 border-b border-white/10 flex items-center justify-between flex-shrink-0">
        <a href="dashboard-orangtua.php" class="flex items-center space-x-3 group">
            <div class="w-11 h-11 rounded-full bg-white flex items-center justify-center p-1.5 shadow-md flex-shrink-0 group-hover:scale-105 transition-transform">
                <img src="upload/logo-villa-quran.png" alt="Logo Villa Quran" class="w-8 h-8 object-contain">
            </div>
            <div>
                <h1 class="font-black text-xl tracking-wide text-white leading-none">SADIGS</h1>
                <p class="text-[11px] text-emerald-100/80 font-medium tracking-tight mt-1">Pilar Ruang Orang Tua</p>
            </div>
        </a>
        <button id="close-sidebar-orangtua" class="md:hidden text-emerald-200 hover:text-white p-1 rounded-lg focus:outline-none">
            <i class="fas fa-times text-lg"></i>
        </button>
    </div>

    <!-- PROFILE CARD DI SIDEBAR -->
    <div class="px-4 py-3.5 border-b border-white/10 flex-shrink-0">
        <div class="bg-white/10 backdrop-blur-xs border border-white/15 rounded-2xl p-3 flex items-center space-x-3">
            <div class="w-11 h-11 rounded-full bg-white text-[#0b6f55] flex items-center justify-center font-black text-base shadow-sm border-2 border-emerald-200/70 overflow-hidden flex-shrink-0">
                <i class="fas fa-users text-base text-[#0b6f55]"></i>
            </div>
            <div class="overflow-hidden flex-1 min-w-0">
                <h4 class="font-bold text-xs text-white truncate leading-tight"><?= htmlspecialchars($ortu_nama) ?></h4>
                <span class="inline-block px-2 py-0.5 bg-emerald-400/20 text-emerald-100 rounded-full text-[9px] font-bold border border-emerald-300/30 mt-1">
                    Ruang Orangtua
                </span>
                <p class="text-[10px] text-emerald-100/75 truncate mt-0.5">Wali Santri</p>
            </div>
        </div>
    </div>

    <!-- MENU UTAMA SIDEBAR ORANG TUA -->
    <nav class="flex-1 overflow-y-auto px-3.5 py-4 space-y-1.5 text-xs no-scrollbar">
        <a href="dashboard-orangtua.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_active === 'dashboard_orangtua' || $curr_active === 'dashboard' || empty($curr_active)) ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-house w-4 text-center text-sm"></i>
            <span>Beranda</span>
        </a>

        <a href="orangtua-perizinan.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_active === 'perizinan_santri') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-door-open w-4 text-center text-sm"></i>
            <span>Perizinan Ananda</span>
        </a>

        <a href="kalender-akademik.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_active === 'kalender_akademik') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-calendar-alt w-4 text-center text-sm"></i>
            <span>Kalender Akademik</span>
        </a>

        <a href="orangtua-ibadah-harian.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl <?= ($curr_active === 'ibadah_harian') ? 'bg-white/15 border border-white/25 text-white font-bold shadow-xs' : 'text-emerald-100/85 hover:bg-white/10 hover:text-white font-semibold border border-transparent' ?> transition">
            <i class="fas fa-mosque w-4 text-center text-sm"></i>
            <span>Ibadah Ananda</span>
        </a>
    </nav>

    <!-- SIDEBAR FOOTER: KELUAR -->
    <div class="p-4 border-t border-white/10 flex-shrink-0">
        <a href="dashboard.php?action=logout" onclick="return confirmLink(event, this, 'Yakin ingin keluar dari sistem?', {icon:'warning', confirmText:'Ya, Keluar', confirmColor:'#e11d48'});" class="flex items-center justify-center gap-2 w-full py-2.5 px-4 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs shadow-md transition">
            <i class="fas fa-arrow-right-from-bracket"></i> Keluar
        </a>
    </div>
</aside>

<!-- SCRIPT TOGGLE DRAWER SIDEBAR MOBILE -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const openBtn = document.getElementById('open-sidebar-orangtua');
    const closeBtn = document.getElementById('close-sidebar-orangtua');
    const sidebar = document.getElementById('sidebar-orangtua');
    const overlay = document.getElementById('sidebar-overlay-orangtua');

    function toggleSidebar() {
        if (sidebar && overlay) {
            sidebar.classList.toggle('hidden');
            overlay.classList.toggle('hidden');
        }
    }

    if (openBtn) openBtn.addEventListener('click', toggleSidebar);
    if (closeBtn) closeBtn.addEventListener('click', toggleSidebar);
    if (overlay) overlay.addEventListener('click', toggleSidebar);
});
</script>

<!-- MODAL PILIH ANANDA (BISA LEBIH DARI 1 ANAK BERSAUDARA) -->
<?php include_once __DIR__ . '/modal-pilih-ananda.php'; ?>

<!-- BOTTOMBAR UNIVERSAL (MOBILE) -->
<?php include_once __DIR__ . '/bottombar-universal.php'; ?>

<?php if (isset($_SESSION['is_impersonating']) && $_SESSION['is_impersonating'] === true): ?>
<div class="fixed top-0 left-0 right-0 z-50 bg-gradient-to-r from-purple-900 via-indigo-900 to-purple-900 text-white px-4 py-2 text-xs shadow-2xl flex items-center justify-between border-b border-purple-400">
    <div class="flex items-center space-x-2">
        <span class="animate-pulse text-amber-300 font-extrabold text-sm"><i class="fas fa-user-secret"></i> MODE IMPERSONASI</span>
        <span class="hidden sm:inline text-purple-200">|</span>
        <span class="text-purple-100">Anda sedang mengakses sistem sebagai: <strong class="text-amber-200 underline font-bold"><?= htmlspecialchars($_SESSION['orangtua_nama'] ?? '') ?></strong></span>
    </div>
    <a href="switch-back-admin.php" class="bg-amber-400 hover:bg-amber-300 text-purple-950 font-extrabold px-3.5 py-1 rounded-full text-[11px] shadow transition flex items-center gap-1.5 whitespace-nowrap">
        <i class="fas fa-undo"></i> Kembali ke Super Admin
    </a>
</div>
<style>
body { padding-top: 36px !important; }
</style>
<?php endif; ?>
