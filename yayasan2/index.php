<?php
require_once 'auth.php';
require_once '../koneksi.php';
require_once '../menu-helper.php';

$active_menu = 'dashboard_yayasan';

// 1. Total Asatidz / Pegawai
$total_asatidz = 0;
$q_asatidz = $conn->query("SELECT COUNT(id) AS tot FROM akun_ustadz");
if ($q_asatidz) {
    $total_asatidz = (int)($q_asatidz->fetch_assoc()['tot'] ?? 0);
}

// 2. Total Santri Aktif
$total_santri = 0;
$q_santri = $conn->query("SELECT COUNT(id) AS tot FROM buku_induk_santri WHERE status_santri = 'Aktif'");
if ($q_santri) {
    $total_santri = (int)($q_santri->fetch_assoc()['tot'] ?? 0);
} else {
    $q_santri_alt = $conn->query("SELECT COUNT(id) AS tot FROM buku_induk_santri");
    if ($q_santri_alt) {
        $total_santri = (int)($q_santri_alt->fetch_assoc()['tot'] ?? 0);
    }
}

// 3. Pendaftar PSB / SPMB Online
$total_spmb = 0;
$q_spmb = $conn->query("SELECT COUNT(id) AS tot FROM pendaftar_spmb");
if ($q_spmb) {
    $total_spmb = (int)($q_spmb->fetch_assoc()['tot'] ?? 0);
}

// 4. Saldo Kas Lembaga
$saldo_kas = 0;
$q_kas = $conn->query("SELECT (SUM(CASE WHEN jenis = 'masuk' THEN nominal ELSE 0 END) - SUM(CASE WHEN jenis = 'keluar' THEN nominal ELSE 0 END)) AS saldo FROM arus_kas");
if ($q_kas) {
    $row_kas = $q_kas->fetch_assoc();
    $saldo_kas = (float)($row_kas['saldo'] ?? 0);
}

// MENU YAYASAN: DINAMIS MENGIKUTI MANAJEMEN MENU
$app_sections = [
    [
        'category' => 'Keuangan',
        'icon' => 'fas fa-wallet',
        'color' => 'text-emerald-700',
        'items' => [
            ['title' => get_menu_label('pembukuan_yayasan', 'Buku Kas Lembaga'), 'href' => 'pembukuan.php', 'icon' => 'fas fa-calculator', 'bg' => 'from-emerald-500 to-teal-700'],
            ['title' => get_menu_label('cashflow_yayasan', 'Cashflow & Proyeksi'), 'href' => 'pembukuan.php?tab=proyeksi', 'icon' => 'fas fa-funnel-dollar', 'bg' => 'from-teal-500 to-emerald-700'],
            ['title' => get_menu_label('payroll_yayasan', 'Payroll Pegawai'), 'href' => 'gaji-pegawai.php', 'icon' => 'fas fa-coins', 'bg' => 'from-amber-500 to-amber-700'],
            ['title' => get_menu_label('tarif_gaji_yayasan', 'Tarif Gaji Asatidz'), 'href' => 'gaji-asatidz.php', 'icon' => 'fas fa-sliders', 'bg' => 'from-orange-500 to-amber-600'],
            ['title' => get_menu_label('tunjangan_yayasan', 'Tunjangan Pegawai'), 'href' => 'tunjangan.php', 'icon' => 'fas fa-award', 'bg' => 'from-yellow-500 to-amber-600'],
            ['title' => get_menu_label('rekap_keuangan', 'Rekap Pembayaran Keuangan'), 'href' => 'rekap-spp.php', 'icon' => 'fas fa-file-invoice-dollar', 'bg' => 'from-green-600 to-emerald-700'],
            ['title' => get_menu_label('rekap_uang_saku', 'Validasi Uang Saku'), 'href' => 'rekap-uang-saku.php', 'icon' => 'fas fa-wallet', 'bg' => 'from-cyan-600 to-teal-700']
        ]
    ],
    [
        'category' => 'SDM & Pegawai',
        'icon' => 'fas fa-users-gear',
        'color' => 'text-blue-700',
        'items' => [
            ['title' => get_menu_label('monitoring_harian', 'Monitoring Harian (Live)'), 'href' => 'monitoring-harian.php', 'icon' => 'fas fa-desktop', 'bg' => 'from-teal-500 to-emerald-700'],
            ['title' => get_menu_label('data_guru_yayasan', 'Data Guru & Asatidz'), 'href' => 'asatidz.php', 'icon' => 'fas fa-users-gear', 'bg' => 'from-blue-600 to-indigo-700'],
            ['title' => get_menu_label('ai_hrd_yayasan', 'AI Agent HRD'), 'href' => 'ai-agent-hrd.php', 'icon' => 'fas fa-robot', 'bg' => 'from-purple-600 to-indigo-700'],
            ['title' => get_menu_label('kpi_ustadz', 'KPI Pegawai'), 'href' => 'kpi.php', 'icon' => 'fas fa-chart-bar', 'bg' => 'from-indigo-600 to-blue-700'],
            ['title' => get_menu_label('kpi_kepsek', 'KPI Kepala Sekolah'), 'href' => 'kpi-kepala-sekolah.php', 'icon' => 'fas fa-chart-pie', 'bg' => 'from-violet-600 to-purple-700'],
            ['title' => get_menu_label('kpi_musyrif', 'KPI Musyrif'), 'href' => 'kpi-musyrif.php', 'icon' => 'fas fa-chart-line', 'bg' => 'from-sky-500 to-blue-600'],
            ['title' => get_menu_label('supervisi_mengajar', 'Supervisi Mengajar'), 'href' => '../admin-supervisi-mengajar.php', 'icon' => 'fas fa-clipboard-check', 'bg' => 'from-emerald-600 to-teal-700'],
            ['title' => get_menu_label('kontrol_jam_kosong', 'Rekap Ajar'), 'href' => 'rekap-kbm-yayasan.php', 'icon' => 'fas fa-calendar-check', 'bg' => 'from-rose-500 to-red-600']
        ]
    ],
    [
        'category' => 'Kurikulum AI',
        'icon' => 'fas fa-brain',
        'color' => 'text-purple-700',
        'items' => [
            ['title' => get_menu_label('master_kelas', 'Master Kelas'), 'href' => 'master-kelas.php', 'icon' => 'fas fa-school', 'bg' => 'from-blue-500 to-indigo-600'],
            ['title' => get_menu_label('master_mapel', 'Master Mapel'), 'href' => 'master-mapel.php', 'icon' => 'fas fa-book', 'bg' => 'from-indigo-500 to-purple-600'],
            ['title' => get_menu_label('kitab_rujukan', 'Master Kitab Rujukan'), 'href' => 'kitab-rujukan.php', 'icon' => 'fas fa-book-open', 'bg' => 'from-amber-600 to-amber-800'],
            ['title' => get_menu_label('master_silabus', 'Master Silabus & CP'), 'href' => 'master-silabus.php', 'icon' => 'fas fa-list-check', 'bg' => 'from-teal-600 to-emerald-700'],
            ['title' => get_menu_label('kalender_akademik', 'Kalender Akademik'), 'href' => 'master-kalender.php', 'icon' => 'fas fa-calendar-days', 'bg' => 'from-cyan-600 to-blue-700'],
            ['title' => get_menu_label('manajemen_elearning', 'E-Modul & Flipbook Belajar'), 'href' => 'elearning-yayasan.php', 'icon' => 'fas fa-robot', 'bg' => 'from-purple-600 to-fuchsia-700'],
            ['title' => get_menu_label('yayasan_cp', 'Capaian Pembelajaran (CP) AI'), 'href' => 'kurikulum-cp.php', 'icon' => 'fas fa-brain', 'bg' => 'from-fuchsia-600 to-purple-700'],
            ['title' => get_menu_label('kurikulum_solopreneur_trainer', 'Inkubator Solopreneur (AI)'), 'href' => 'kurikulum-solopreneur.php', 'icon' => 'fas fa-rocket', 'bg' => 'from-rose-500 to-amber-600']
        ]
    ],
    [
        'category' => 'Santri & Asrama',
        'icon' => 'fas fa-mosque',
        'color' => 'text-teal-700',
        'items' => [
            ['title' => get_menu_label('database_psb', 'Database PSB Online'), 'href' => '../admin-spmb.php', 'icon' => 'fas fa-user-graduate', 'bg' => 'from-emerald-600 to-teal-800'],
            ['title' => get_menu_label('rekap_setoran_santri', 'Rekap Setoran Santri'), 'href' => 'laporan-setoran-hafalan.php', 'icon' => 'fas fa-book-quran', 'bg' => 'from-teal-600 to-emerald-700'],
            ['title' => get_menu_label('rekap_ibadah_santri', 'Rekap Ibadah Asrama'), 'href' => 'ibadah-harian-santri.php', 'icon' => 'fas fa-mosque', 'bg' => 'from-green-600 to-emerald-700'],
            ['title' => get_menu_label('rapot_pkbm', 'Raport Diknas PKBM (B & C)'), 'href' => 'rapot-pkbm.php', 'icon' => 'fas fa-file-invoice', 'bg' => 'from-blue-600 to-cyan-700']
        ]
    ],
    [
        'category' => 'PSB (Penerimaan Santri Baru)',
        'icon' => 'fas fa-user-graduate',
        'color' => 'text-teal-700',
        'items' => [
            ['title' => get_menu_label('ruang_psb', 'Ruang PSB (Penerimaan Santri Baru)'), 'href' => '../dashboard-psb.php', 'icon' => 'fas fa-user-graduate', 'bg' => 'from-teal-600 to-emerald-700'],
            ['title' => get_menu_label('database_psb', 'Database PSB Online'), 'href' => '../admin-spmb.php', 'icon' => 'fas fa-address-card', 'bg' => 'from-blue-600 to-cyan-700'],
            ['title' => get_menu_label('pipeline_prospek', 'Pipeline Prospek Calon Santri'), 'href' => '../data-pipeline.php', 'icon' => 'fas fa-columns', 'bg' => 'from-amber-500 to-orange-600'],
            ['title' => get_menu_label('pengaturan_brosur', 'Pengaturan Brosur Digital'), 'href' => '../admin-brosur-settings.php', 'icon' => 'fas fa-envelope-open-text', 'bg' => 'from-emerald-600 to-teal-800'],
            ['title' => get_menu_label('siaran_wa', 'Siaran WA Mitra & PSB'), 'href' => '../admin-siaran-wa.php', 'icon' => 'fas fa-broadcast-tower', 'bg' => 'from-indigo-600 to-purple-700']
        ]
    ],
    [
        'category' => 'Ruang Web & Crew AI',
        'icon' => 'fas fa-globe',
        'color' => 'text-indigo-700',
        'items' => [
            ['title' => get_menu_label('ruang_web', 'Ruang Web (CMS & Crew AI)'), 'href' => '../dashboard-marketing.php', 'icon' => 'fas fa-chart-line', 'bg' => 'from-teal-600 to-emerald-700'],
            ['title' => get_menu_label('crew_ai', 'Crew AI Hub'), 'href' => '../admin-ai-hub.php', 'icon' => 'fas fa-robot', 'bg' => 'from-purple-600 to-indigo-700'],
            ['title' => get_menu_label('artikel_ai', 'Penulis Artikel SEO AI'), 'href' => '../admin-seo.php', 'icon' => 'fas fa-pen-nib', 'bg' => 'from-rose-500 to-pink-600']
        ]
    ],
    [
        'category' => 'Tata Kelola',
        'icon' => 'fas fa-landmark',
        'color' => 'text-slate-700',
        'items' => [
            ['title' => get_menu_label('manajemen_menu', 'Manajemen Menu Akses'), 'href' => 'manajemen-menu.php', 'icon' => 'fas fa-sliders', 'bg' => 'from-slate-600 to-slate-800'],
            ['title' => get_menu_label('struktur_jobdesc', 'Struktur & Jobdesc'), 'href' => 'struktur-jobdesc.php', 'icon' => 'fas fa-sitemap', 'bg' => 'from-indigo-600 to-slate-700'],
            ['title' => get_menu_label('jobdesc_yayasan', 'Jobdesc Pegawai'), 'href' => 'jobdesc.php', 'icon' => 'fas fa-id-card', 'bg' => 'from-sky-600 to-slate-700'],
            ['title' => get_menu_label('sop_peraturan', 'SOP & Peraturan'), 'href' => 'admin-peraturan.php', 'icon' => 'fas fa-gavel', 'bg' => 'from-amber-600 to-orange-700'],
            ['title' => get_menu_label('analisis_swot', 'Analisis SWOT'), 'href' => 'analisis-swot.php', 'icon' => 'fas fa-chart-line', 'bg' => 'from-violet-600 to-purple-800']
        ]
    ]
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Ruang Yayasan | SADIGS Villa Quran</title>
    <?php require_once __DIR__ . '/../includes/ui-head.php'; ?>
    <style>
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
        /* Android Icon Style Interaction */
        .android-icon {
            transition: transform 0.18s cubic-bezier(0.4, 0, 0.2, 1), box-shadow 0.18s ease;
            -webkit-tap-highlight-color: transparent;
        }
        .android-icon:hover {
            transform: translateY(-3px) scale(1.05);
            box-shadow: 0 10px 20px -3px rgba(0, 0, 0, 0.15);
        }
        .android-icon:active {
            transform: scale(0.92);
        }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased text-slate-800 flex h-screen overflow-hidden">
    
    <!-- DESKTOP SIDEBAR (TAMPILAN PC) & MOBILE DRAWER -->
    <?php include 'sidebar.php'; ?>

    <!-- MAIN APP WRAPPER -->
    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        
        <!-- HEADER TOP BAR -->
        <header class="h-16 bg-white border-b border-slate-200/80 shadow-xs flex items-center justify-between px-4 md:px-8 z-20 flex-shrink-0">
            <div class="flex items-center space-x-3">
                <button id="open-sidebar-yayasan2" class="text-slate-600 hover:text-[#0b8478] md:hidden p-2 rounded-xl hover:bg-slate-100 transition focus:outline-none" title="Buka Menu Ruangan">
                    <i class="fas fa-bars text-xl"></i>
                </button>
                <div>
                    <h2 class="font-extrabold text-slate-900 text-base md:text-lg tracking-tight flex items-center gap-2">
                        <span class="w-2.5 h-2.5 rounded-full bg-[#0b8478] animate-pulse"></span>
                        Ruang Yayasan
                    </h2>
                </div>
            </div>

            <!-- ACTION CONTROLS -->
            <div class="flex items-center space-x-3">
                <a href="https://villaquranindonesia.com" target="_blank" class="text-xs text-[#0b8478] hover:text-teal-800 font-bold bg-teal-50 hover:bg-teal-100/70 border border-teal-200/60 px-3 py-1.5 rounded-xl transition flex items-center gap-1.5 shadow-2xs">
                    <i class="fas fa-globe"></i>
                    <span class="hidden sm:inline">Website</span>
                </a>
                <div class="h-9 w-9 rounded-full bg-[#0b8478] text-white flex items-center justify-center font-black text-xs shadow-md border-2 border-white">
                    <?= strtoupper(substr($y_nama, 0, 2)) ?>
                </div>
            </div>
        </header>

        <!-- MAIN SCROLLABLE DASHBOARD -->
        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-slate-50/70 px-4 py-4 md:p-8 pb-24 md:pb-12">
            <div class="max-w-6xl mx-auto space-y-4 md:space-y-6">

                <!-- RINGKASAN EKSEKUTIF (4 KPI UTAMA) -->
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 md:gap-4">
                    <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-xs flex items-center gap-3.5">
                        <div class="w-11 h-11 rounded-xl bg-teal-50 text-[#0b8478] flex items-center justify-center text-lg flex-shrink-0 border border-teal-100">
                            <i class="fas fa-user-tie"></i>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold text-slate-500 truncate">Total Asatidz</p>
                            <p class="text-lg md:text-xl font-extrabold text-slate-900 leading-tight"><?= number_format($total_asatidz, 0, ',', '.') ?></p>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-xs flex items-center gap-3.5">
                        <div class="w-11 h-11 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center text-lg flex-shrink-0 border border-blue-100">
                            <i class="fas fa-book-quran"></i>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold text-slate-500 truncate">Santri Aktif</p>
                            <p class="text-lg md:text-xl font-extrabold text-slate-900 leading-tight"><?= number_format($total_santri, 0, ',', '.') ?></p>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-xs flex items-center gap-3.5">
                        <div class="w-11 h-11 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center text-lg flex-shrink-0 border border-amber-100">
                            <i class="fas fa-user-graduate"></i>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold text-slate-500 truncate">Pendaftar PSB</p>
                            <p class="text-lg md:text-xl font-extrabold text-slate-900 leading-tight"><?= number_format($total_spmb, 0, ',', '.') ?></p>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-xs flex items-center gap-3.5">
                        <div class="w-11 h-11 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center text-lg flex-shrink-0 border border-emerald-100">
                            <i class="fas fa-wallet"></i>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold text-slate-500 truncate">Saldo Kas Lembaga</p>
                            <p class="text-base md:text-lg font-extrabold text-slate-900 leading-tight truncate">Rp <?= number_format($saldo_kas, 0, ',', '.') ?></p>
                        </div>
                    </div>
                </div>

                <!-- SEARCH BAR INSTAN (CTRL+K / /) -->
                <div class="relative w-full">
                    <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-slate-400 text-sm"></i>
                    <input type="text" id="androidSearch" placeholder="Cari modul atau fitur yayasan... (tekan / atau Ctrl+K)" 
                           class="w-full pl-11 pr-20 py-3 rounded-2xl border border-slate-200/90 text-xs md:text-sm focus:outline-none focus:ring-2 focus:ring-[#0b8478] bg-white shadow-xs transition">
                    <button type="button" id="clearSearchBtn" class="hidden absolute right-3 top-1/2 -translate-y-1/2 text-xs font-bold text-slate-400 hover:text-slate-700 px-2 py-1 rounded-lg">
                        <i class="fas fa-times"></i>
                    </button>
                    <span id="searchShortcutHint" class="hidden sm:inline-flex items-center gap-1 absolute right-3 top-1/2 -translate-y-1/2 px-2 py-0.5 rounded-md bg-slate-100 text-slate-500 text-[10px] font-bold border border-slate-200 pointer-events-none">Ctrl + K</span>
                </div>

                <!-- CARD SECTIONS (CLEAN CATEGORY-CODED LAUNCHER) -->
                <?php
                $category_badge_themes = [
                    'Keuangan'                      => 'bg-emerald-50 text-emerald-700 border-emerald-200/80 group-hover:bg-emerald-600 group-hover:text-white group-hover:border-emerald-600',
                    'SDM & Pegawai'                 => 'bg-blue-50 text-blue-700 border-blue-200/80 group-hover:bg-blue-600 group-hover:text-white group-hover:border-blue-600',
                    'Kurikulum AI'                  => 'bg-purple-50 text-purple-700 border-purple-200/80 group-hover:bg-purple-600 group-hover:text-white group-hover:border-purple-600',
                    'Santri & Asrama'               => 'bg-teal-50 text-[#0b8478] border-teal-200/80 group-hover:bg-[#0b8478] group-hover:text-white group-hover:border-[#0b8478]',
                    'PSB (Penerimaan Santri Baru)'  => 'bg-amber-50 text-amber-700 border-amber-200/80 group-hover:bg-amber-600 group-hover:text-white group-hover:border-amber-600',
                    'Ruang Web & Crew AI'           => 'bg-indigo-50 text-indigo-700 border-indigo-200/80 group-hover:bg-indigo-600 group-hover:text-white group-hover:border-indigo-600',
                    'Tata Kelola'                   => 'bg-slate-100 text-slate-700 border-slate-200 group-hover:bg-slate-700 group-hover:text-white group-hover:border-slate-700',
                ];
                ?>
                <div id="androidLauncher" class="space-y-4 md:space-y-6">
                    <?php foreach ($app_sections as $sec): 
                        $badge_cls = $category_badge_themes[$sec['category']] ?? 'bg-teal-50 text-[#0b8478] border-teal-200/80 group-hover:bg-[#0b8478] group-hover:text-white';
                    ?>
                    <div class="app-section bg-white rounded-3xl p-4 sm:p-6 border border-slate-200/80 shadow-xs">
                        
                        <!-- SECTION HEADER -->
                        <div class="flex items-center justify-between mb-4 px-1">
                            <div class="flex items-center gap-2">
                                <i class="<?= $sec['icon'] ?> text-sm <?= $sec['color'] ?>"></i>
                                <h3 class="font-extrabold text-xs sm:text-sm text-slate-800 uppercase tracking-wider">
                                    <?= htmlspecialchars($sec['category']) ?>
                                </h3>
                            </div>
                            <span class="text-[11px] font-semibold text-slate-400"><?= count($sec['items']) ?> modul</span>
                        </div>

                        <!-- CLEAN SQUIRCLE ICON GRID -->
                        <div class="grid grid-cols-4 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-7 gap-y-5 sm:gap-y-6 gap-x-2 sm:gap-x-4 items-start justify-items-center">
                            <?php foreach ($sec['items'] as $item): ?>
                            <div class="app-item flex flex-col items-center w-full text-center select-none" data-title="<?= strtolower(htmlspecialchars($item['title'])) ?>">
                                <a href="<?= htmlspecialchars($item['href']) ?>" class="flex flex-col items-center w-full focus:outline-none group">
                                    <div class="android-icon relative w-14 h-14 sm:w-16 sm:h-16 rounded-2xl <?= $badge_cls ?> border shadow-2xs flex items-center justify-center text-xl sm:text-2xl transition-colors duration-200">
                                        <i class="<?= $item['icon'] ?>"></i>
                                    </div>
                                    <span class="text-[11px] sm:text-xs font-semibold text-slate-700 group-hover:text-[#0b8478] mt-2 tracking-tight text-center leading-tight line-clamp-2 max-w-[88px] sm:max-w-[105px] min-h-[28px] transition-colors">
                                        <?= htmlspecialchars($item['title']) ?>
                                    </span>
                                </a>
                            </div>
                            <?php endforeach; ?>
                        </div>

                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- EMPTY STATE PENCARIAN -->
                <div id="noAppFound" class="hidden text-center py-12 bg-white rounded-3xl border border-slate-200">
                    <div class="w-12 h-12 rounded-full bg-slate-100 text-slate-400 flex items-center justify-center text-xl mx-auto mb-2">
                        <i class="fas fa-search"></i>
                    </div>
                    <p class="font-bold text-slate-600 text-xs">Aplikasi tidak ditemukan</p>
                </div>

            </div>
        </main>
    </div>

    <!-- SCRIPT PENCARIAN INSTAN -->
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const searchInput = document.getElementById('androidSearch');
        const clearBtn = document.getElementById('clearSearchBtn');
        const shortcutHint = document.getElementById('searchShortcutHint');
        const sections = document.querySelectorAll('.app-section');
        const emptyState = document.getElementById('noAppFound');

        function filterApps() {
            if (!searchInput) return;
            const query = searchInput.value.toLowerCase().trim();
            if (clearBtn && shortcutHint) {
                clearBtn.classList.toggle('hidden', query === '');
                shortcutHint.classList.toggle('hidden', query !== '');
            }
            let totalVisible = 0;

            sections.forEach(sec => {
                let secVisible = 0;
                const items = sec.querySelectorAll('.app-item');

                items.forEach(item => {
                    const title = item.getAttribute('data-title') || '';
                    if (!query || title.includes(query)) {
                        item.classList.remove('hidden');
                        secVisible++;
                        totalVisible++;
                    } else {
                        item.classList.add('hidden');
                    }
                });

                sec.classList.toggle('hidden', secVisible === 0 && query !== '');
            });

            if (emptyState) {
                emptyState.classList.toggle('hidden', totalVisible !== 0);
            }
        }

        if (searchInput) {
            searchInput.addEventListener('input', filterApps);
            document.addEventListener('keydown', function(e) {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                    e.preventDefault();
                    searchInput.focus();
                    searchInput.select();
                } else if (e.key === '/' && document.activeElement.tagName !== 'INPUT' && document.activeElement.tagName !== 'TEXTAREA') {
                    e.preventDefault();
                    searchInput.focus();
                }
            });
        }
        if (clearBtn && searchInput) {
            clearBtn.addEventListener('click', function() {
                searchInput.value = '';
                filterApps();
                searchInput.focus();
            });
        }
    });
    </script>
</body>
</html>
