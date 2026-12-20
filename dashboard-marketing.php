<?php
require_once 'auth.php';
require_once 'koneksi.php';

$active_menu = 'dashboard_marketing';

// Self-healing kolom tambahan pada visitor_footprints dan artikel
$chk_se = $conn->query("SHOW COLUMNS FROM visitor_footprints LIKE 'search_engine'");
if ($chk_se && $chk_se->num_rows == 0) {
    @$conn->query("ALTER TABLE visitor_footprints ADD COLUMN search_engine VARCHAR(100) NULL AFTER source");
}
$chk_kw = $conn->query("SHOW COLUMNS FROM visitor_footprints LIKE 'keyword'");
if ($chk_kw && $chk_kw->num_rows == 0) {
    @$conn->query("ALTER TABLE visitor_footprints ADD COLUMN keyword VARCHAR(255) NULL AFTER search_engine");
}
$chk_vw = $conn->query("SHOW COLUMNS FROM artikel LIKE 'views'");
if ($chk_vw && $chk_vw->num_rows == 0) {
    @$conn->query("ALTER TABLE artikel ADD COLUMN views INT DEFAULT 0 AFTER status");
}

// --- 1. PILIHAN FILTER WAKTU (7 Hari, 1 Bulan, 1 Tahun, 5 Tahun) ---
$range = $_GET['range'] ?? '7days';
$where_visitor = "WHERE created_at >= DATE(NOW()) - INTERVAL 7 DAY";
$trend_title = "7 Hari Terakhir";
$format_trend = "d M";

if ($range === '1month') {
    $where_visitor = "WHERE created_at >= DATE(NOW()) - INTERVAL 1 MONTH";
    $trend_title = "1 Bulan Terakhir";
} elseif ($range === '1year') {
    $where_visitor = "WHERE created_at >= DATE(NOW()) - INTERVAL 1 YEAR";
    $trend_title = "1 Tahun Terakhir";
    $format_trend = "M Y";
} elseif ($range === '5years') {
    $where_visitor = "WHERE created_at >= DATE(NOW()) - INTERVAL 5 YEAR";
    $trend_title = "5 Tahun Terakhir";
    $format_trend = "M Y";
} else {
    $range = '7days';
}

// --- 2. TOTAL PENGUNJUNG & WIDGET UTAMA ---
$q_leads = $conn->query("SELECT COUNT(id) AS tot FROM leads $where_visitor");
$total_leads = $q_leads ? (int)($q_leads->fetch_assoc()['tot'] ?? 0) : 0;

$q_artikel = $conn->query("SELECT COUNT(id) AS tot FROM artikel");
$total_artikel = $q_artikel ? (int)($q_artikel->fetch_assoc()['tot'] ?? 0) : 0;

$q_visitor = $conn->query("SELECT COUNT(id) AS tot FROM visitor_footprints $where_visitor");
$total_visitor = $q_visitor ? (int)($q_visitor->fetch_assoc()['tot'] ?? 0) : 0;

$q_visitor_all = $conn->query("SELECT COUNT(id) AS tot FROM visitor_footprints");
$total_visitor_all = $q_visitor_all ? (int)($q_visitor_all->fetch_assoc()['tot'] ?? 0) : 0;

// --- GRAFIK TREN PENGUNJUNG ---
$trend_labels = [];
$trend_data = [];
if ($range === '1year' || $range === '5years') {
    $q_trend = $conn->query("SELECT MIN(created_at) as raw_date, COUNT(id) as jumlah FROM visitor_footprints $where_visitor GROUP BY YEAR(created_at), MONTH(created_at) ORDER BY YEAR(created_at) ASC, MONTH(created_at) ASC");
} else {
    $q_trend = $conn->query("SELECT DATE(created_at) as raw_date, COUNT(id) as jumlah FROM visitor_footprints $where_visitor GROUP BY DATE(created_at) ORDER BY raw_date ASC");
}
if ($q_trend) {
    while ($r = $q_trend->fetch_assoc()) {
        $trend_labels[] = date($format_trend, strtotime($r['raw_date']));
        $trend_data[] = (int)$r['jumlah'];
    }
}
if (empty($trend_labels)) {
    for ($i = 6; $i >= 0; $i--) {
        $trend_labels[] = date($format_trend, strtotime("-$i days"));
        $trend_data[] = 0;
    }
}

// --- SUMBER TRAFFIC & DEVICE ---
$source_labels = [];
$source_data = [];
$q_source = $conn->query("SELECT COALESCE(NULLIF(TRIM(source), ''), 'Direct') as src, COUNT(id) as jumlah FROM visitor_footprints $where_visitor GROUP BY src ORDER BY jumlah DESC LIMIT 6");
if ($q_source) {
    while ($r = $q_source->fetch_assoc()) {
        $source_labels[] = $r['src'];
        $source_data[] = (int)$r['jumlah'];
    }
}
if (empty($source_labels)) {
    $source_labels = ['Belum ada data'];
    $source_data = [0];
}

$device_labels = [];
$device_data = [];
$q_device = $conn->query("SELECT COALESCE(NULLIF(TRIM(device), ''), 'Unknown') as dev, COUNT(id) as jumlah FROM visitor_footprints $where_visitor GROUP BY dev ORDER BY jumlah DESC");
if ($q_device) {
    while ($r = $q_device->fetch_assoc()) {
        $device_labels[] = $r['dev'];
        $device_data[] = (int)$r['jumlah'];
    }
}
if (empty($device_labels)) {
    $device_labels = ['Belum ada data'];
    $device_data = [0];
}

// --- STATUS PIPELINE LEADS ---
$status_labels = [];
$status_data = [];
$q_status = $conn->query("SELECT status, COUNT(id) as jumlah FROM leads $where_visitor GROUP BY status ORDER BY status ASC");
if ($q_status) {
    while ($r = $q_status->fetch_assoc()) {
        $status_labels[] = $r['status'];
        $status_data[] = (int)$r['jumlah'];
    }
}
if (empty($status_labels)) {
    $status_labels = ['Belum ada data'];
    $status_data = [0];
}

// --- 3. ASAL DAERAH PENGUNJUNG ---
$region_list = [];
$q_region = $conn->query("SELECT
    CASE
        WHEN location IS NULL OR TRIM(location) = '' OR location IN ('Memuat...', 'Gagal dilacak', 'Unknown') THEN 'Tidak Terdeteksi'
        ELSE TRIM(location)
    END AS region_name,
    COUNT(id) AS jumlah
    FROM visitor_footprints $where_visitor
    GROUP BY region_name
    ORDER BY jumlah DESC
    LIMIT 10");
if ($q_region) {
    while ($r = $q_region->fetch_assoc()) {
        $region_list[] = ['name' => $r['region_name'], 'count' => (int)$r['jumlah']];
    }
}

// --- 4. SERP YANG DIGUNAKAN & 8. OS YANG DIGUNAKAN ---
$serp_counts = [];
$os_counts = [
    'Android' => 0,
    'iOS (iPhone/iPad)' => 0,
    'Windows' => 0,
    'macOS' => 0,
    'Linux' => 0,
    'Lainnya' => 0
];

$q_fp_detail = $conn->query("SELECT source, search_engine, os_browser FROM visitor_footprints $where_visitor");
if ($q_fp_detail) {
    while ($r = $q_fp_detail->fetch_assoc()) {
        // Klasifikasi SERP
        $se_raw = trim($r['search_engine'] ?? '');
        $src_raw = strtolower(trim($r['source'] ?? ''));
        if (!empty($se_raw) && $se_raw !== 'Unknown') {
            $serp_key = $se_raw;
        } elseif (strpos($src_raw, 'google') !== false) {
            $serp_key = 'Google';
        } elseif (strpos($src_raw, 'bing') !== false) {
            $serp_key = 'Bing';
        } elseif (strpos($src_raw, 'yahoo') !== false) {
            $serp_key = 'Yahoo';
        } elseif (strpos($src_raw, 'duckduckgo') !== false) {
            $serp_key = 'DuckDuckGo';
        } elseif (strpos($src_raw, 'yandex') !== false) {
            $serp_key = 'Yandex';
        } elseif (strpos($src_raw, 'baidu') !== false) {
            $serp_key = 'Baidu';
        } elseif (strpos($src_raw, 'instagram') !== false) {
            $serp_key = 'Instagram';
        } elseif (strpos($src_raw, 'facebook') !== false || strpos($src_raw, 'fb.') !== false) {
            $serp_key = 'Facebook';
        } elseif (strpos($src_raw, 'tiktok') !== false) {
            $serp_key = 'TikTok';
        } elseif (strpos($src_raw, 'youtube') !== false || strpos($src_raw, 'youtu.be') !== false) {
            $serp_key = 'YouTube';
        } elseif (strpos($src_raw, 'whatsapp') !== false || strpos($src_raw, 'wa.me') !== false) {
            $serp_key = 'WhatsApp';
        } elseif (empty($src_raw) || $src_raw === 'direct' || $src_raw === 'unknown') {
            $serp_key = 'Direct (Langsung)';
        } else {
            $serp_key = ucfirst($src_raw);
        }
        $serp_counts[$serp_key] = ($serp_counts[$serp_key] ?? 0) + 1;

        // Klasifikasi OS dari User-Agent
        $ua = $r['os_browser'] ?? '';
        if (stripos($ua, 'Android') !== false) {
            $os_counts['Android']++;
        } elseif (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false || stripos($ua, 'iPod') !== false) {
            $os_counts['iOS (iPhone/iPad)']++;
        } elseif (stripos($ua, 'Windows') !== false) {
            $os_counts['Windows']++;
        } elseif (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS') !== false) {
            $os_counts['macOS']++;
        } elseif (stripos($ua, 'Linux') !== false) {
            $os_counts['Linux']++;
        } else {
            $os_counts['Lainnya']++;
        }
    }
}
arsort($serp_counts);
$serp_labels = !empty($serp_counts) ? array_keys(array_slice($serp_counts, 0, 8, true)) : ['Belum ada data'];
$serp_data = !empty($serp_counts) ? array_values(array_slice($serp_counts, 0, 8, true)) : [0];

$os_filtered = array_filter($os_counts, function($v) { return $v > 0; });
$os_labels = !empty($os_filtered) ? array_keys($os_filtered) : ['Belum ada data'];
$os_data = !empty($os_filtered) ? array_values($os_filtered) : [0];

// --- 5. KATA KUNCI YANG DIGUNAKAN ---
$keyword_list = [];
$q_kw = $conn->query("SELECT TRIM(keyword) as kw, COUNT(id) as jumlah
    FROM visitor_footprints
    $where_visitor AND keyword IS NOT NULL AND TRIM(keyword) != ''
    GROUP BY kw
    ORDER BY jumlah DESC
    LIMIT 10");
if ($q_kw) {
    while ($r = $q_kw->fetch_assoc()) {
        $keyword_list[] = ['keyword' => $r['kw'], 'count' => (int)$r['jumlah']];
    }
}

// --- 6. HALAMAN TERPOPULER ---
$top_pages = [];
$q_pages = $conn->query("SELECT COALESCE(NULLIF(TRIM(page_viewed), ''), 'index.html') as pg, COUNT(id) as jumlah
    FROM visitor_footprints $where_visitor
    GROUP BY pg
    ORDER BY jumlah DESC
    LIMIT 10");
if ($q_pages) {
    while ($r = $q_pages->fetch_assoc()) {
        $top_pages[] = ['page' => $r['pg'], 'count' => (int)$r['jumlah']];
    }
}

// --- 7. POSTINGAN / ARTIKEL TERPOPULER ---
$top_posts = [];
$q_posts = $conn->query("SELECT id, judul, kategori, COALESCE(views, 0) as views, created_at
    FROM artikel
    WHERE status = 'publish' OR (status = 'jadwalkan' AND published_at <= NOW())
    ORDER BY views DESC, created_at DESC
    LIMIT 10");
if ($q_posts) {
    while ($r = $q_posts->fetch_assoc()) {
        $top_posts[] = $r;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analisa Statistik Pengunjung | Ruang Marketing SADIGS</title>
    <?php require_once __DIR__ . '/includes/ui-head.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">

    <!-- INCLUDE SIDEBAR MARKETING -->
    <?php include 'sidebar-marketing.php'; ?>

    <!-- MAIN CONTENT AREA -->
    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">

        <!-- TOP HEADER (EMERALD DI HP, PUTIH BERSIH DI PC) -->
        <header class="h-16 bg-[#095d47] md:bg-white text-white md:text-slate-900 border-b border-emerald-800/40 md:border-slate-200/80 shadow-xs flex items-center justify-between px-4 md:px-8 z-10 flex-shrink-0">
            <div class="flex items-center gap-3">
                <button id="open-sidebar" class="text-white/90 hover:text-white focus:outline-none md:hidden p-2 rounded-xl hover:bg-white/10 transition">
                    <i class="fas fa-bars text-lg"></i>
                </button>
                <div>
                    <h2 class="font-extrabold text-white md:text-slate-900 text-base md:text-lg tracking-tight leading-tight">Ruang Web & AI</h2>
                    <p class="hidden md:block text-[11px] font-medium text-slate-400 leading-none mt-0.5">Dashboard / CMS, Media & Crew AI</p>
                </div>
            </div>

            <div class="flex items-center space-x-2.5">
                <a href="dashboard-psb.php" class="px-3 py-1.5 rounded-full bg-white/15 hover:bg-white/25 text-white border border-white/20 md:bg-emerald-50 md:hover:bg-emerald-100 md:text-[#0b6f55] md:border-emerald-200 text-xs font-bold transition flex items-center gap-1.5">
                    <i class="fas fa-user-graduate"></i> <span class="hidden sm:inline">Ruang PSB</span>
                </a>
                <a href="https://villaquranbaronmalang.com" target="_blank" class="px-3 py-1.5 rounded-full bg-white/15 hover:bg-white/25 text-white border border-white/20 md:bg-white md:hover:bg-slate-50 md:text-slate-700 md:border-slate-200 text-xs font-bold hidden sm:flex items-center gap-1.5 transition">
                    <i class="fas fa-globe md:text-[#0b6f55]"></i> Website
                </a>
                <div class="h-9 w-9 rounded-full bg-emerald-500 md:bg-[#0b6f55] flex items-center justify-center text-white font-black text-xs shadow-sm border-2 border-white/40 md:border-emerald-100">
                    WEB
                </div>
            </div>
        </header>

        <!-- MAIN DASHBOARD CONTENT -->
        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-[#f4f7f6] p-4 sm:p-6 pb-24 md:pb-8">
            <div class="max-w-7xl mx-auto space-y-6">

                <!-- PAGE HEADER & FILTER RENTANG WAKTU -->
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                    <div>
                        <h1 class="text-2xl font-black text-gray-900 flex items-center gap-2">
                            <i class="fas fa-chart-line text-[#0b8478]"></i> Analisa Statistik Pengunjung
                        </h1>
                        <p class="text-xs text-gray-500 mt-1">Tren pengunjung, asal daerah, SERP, kata kunci, halaman terpopuler, postingan terpopuler, dan OS pengakses.</p>
                    </div>
                    <div class="flex items-center space-x-2 w-full sm:w-auto">
                        <select onchange="window.location.href='?range='+this.value" class="bg-white border border-gray-300 text-gray-700 py-2 px-4 rounded-xl shadow-xs focus:outline-none focus:ring-2 focus:ring-[#0b8478] font-bold text-xs w-full sm:w-auto cursor-pointer">
                            <option value="7days" <?= $range == '7days' ? 'selected' : '' ?>>7 Hari Terakhir</option>
                            <option value="1month" <?= $range == '1month' ? 'selected' : '' ?>>1 Bulan Terakhir</option>
                            <option value="1year" <?= $range == '1year' ? 'selected' : '' ?>>1 Tahun Terakhir</option>
                            <option value="5years" <?= $range == '5years' ? 'selected' : '' ?>>5 Tahun Terakhir</option>
                        </select>
                    </div>
                </div>

                <!-- WIDGET STATISTIK UTAMA -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-5 flex items-center">
                        <div class="p-3.5 rounded-2xl bg-amber-100 text-amber-600 mr-4">
                            <i class="fas fa-users text-2xl"></i>
                        </div>
                        <div>
                            <p class="text-xs font-bold text-gray-500 uppercase tracking-wide">Total Pengunjung</p>
                            <p class="text-2xl font-black text-gray-900"><?= number_format($total_visitor) ?></p>
                            <p class="text-[11px] text-gray-400 mt-0.5">Sepanjang waktu: <strong><?= number_format($total_visitor_all) ?></strong></p>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-5 flex items-center">
                        <div class="p-3.5 rounded-2xl bg-blue-100 text-blue-600 mr-4">
                            <i class="fas fa-address-book text-2xl"></i>
                        </div>
                        <div>
                            <p class="text-xs font-bold text-gray-500 uppercase tracking-wide">Total Prospek (Leads)</p>
                            <p class="text-2xl font-black text-gray-900"><?= number_format($total_leads) ?></p>
                            <p class="text-[11px] text-gray-400 mt-0.5">Periode: <?= $trend_title ?></p>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-5 flex items-center">
                        <div class="p-3.5 rounded-2xl bg-purple-100 text-purple-600 mr-4">
                            <i class="fas fa-file-alt text-2xl"></i>
                        </div>
                        <div>
                            <p class="text-xs font-bold text-gray-500 uppercase tracking-wide">Artikel Dipublish</p>
                            <p class="text-2xl font-black text-gray-900"><?= number_format($total_artikel) ?></p>
                            <p class="text-[11px] text-gray-400 mt-0.5">Total konten blog</p>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-5 flex items-center">
                        <div class="p-3.5 rounded-2xl bg-emerald-100 text-emerald-600 mr-4">
                            <i class="fas fa-map-location-dot text-2xl"></i>
                        </div>
                        <div>
                            <p class="text-xs font-bold text-gray-500 uppercase tracking-wide">Daerah Teratas</p>
                            <p class="text-sm font-black text-gray-900 truncate max-w-[150px]"><?= htmlspecialchars($region_list[0]['name'] ?? 'Belum ada data') ?></p>
                            <p class="text-[11px] text-gray-400 mt-0.5"><?= isset($region_list[0]) ? number_format($region_list[0]['count']) . ' kunjungan' : '-' ?></p>
                        </div>
                    </div>
                </div>

                <!-- BARIS 1: TREN PENGUNJUNG & STATUS PIPELINE -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div class="lg:col-span-2 bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4"><i class="fas fa-chart-line text-blue-500 mr-2"></i>Tren Pengunjung (<?= $trend_title ?>)</h2>
                        <canvas id="trendChart" height="105"></canvas>
                    </div>
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4"><i class="fas fa-filter text-amber-500 mr-2"></i>Status Prospek (Pipeline)</h2>
                        <canvas id="pipelineChart" height="210"></canvas>
                    </div>
                </div>

                <!-- BARIS 2: SERP YANG DIGUNAKAN, OS YANG DIGUNAKAN, & PERANGKAT -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4"><i class="fas fa-magnifying-glass text-emerald-600 mr-2"></i>SERP & Sumber Pencarian</h2>
                        <canvas id="serpChart" height="200"></canvas>
                        <div class="mt-4 space-y-1.5 text-xs">
                            <?php foreach (array_slice($serp_counts, 0, 5, true) as $s_name => $s_cnt): ?>
                                <div class="flex items-center justify-between text-gray-600">
                                    <span class="font-semibold truncate"><?= htmlspecialchars($s_name) ?></span>
                                    <span class="font-bold text-gray-900"><?= number_format($s_cnt) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4"><i class="fas fa-laptop-code text-indigo-600 mr-2"></i>OS yang Digunakan</h2>
                        <canvas id="osChart" height="200"></canvas>
                        <div class="mt-4 space-y-1.5 text-xs">
                            <?php foreach ($os_filtered as $o_name => $o_cnt): ?>
                                <div class="flex items-center justify-between text-gray-600">
                                    <span class="font-semibold"><?= htmlspecialchars($o_name) ?></span>
                                    <span class="font-bold text-gray-900"><?= number_format($o_cnt) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4"><i class="fas fa-mobile-alt text-purple-500 mr-2"></i>Perangkat (Device)</h2>
                        <canvas id="deviceChart" height="200"></canvas>
                    </div>
                </div>

                <!-- BARIS 3: ASAL DAERAH PENGUNJUNG & KATA KUNCI YANG DIGUNAKAN -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- ASAL DAERAH PENGUNJUNG -->
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4 flex items-center gap-2">
                            <i class="fas fa-location-dot text-rose-500"></i> Asal Daerah Pengunjung (Top 10)
                        </h2>
                        <?php if (empty($region_list)): ?>
                            <p class="text-xs text-gray-400 italic py-6 text-center">Belum ada data asal daerah pada periode ini.</p>
                        <?php else: 
                            $max_reg = max(1, $region_list[0]['count']);
                        ?>
                            <div class="space-y-3">
                                <?php foreach ($region_list as $reg): 
                                    $pct = round(($reg['count'] / $max_reg) * 100);
                                ?>
                                <div>
                                    <div class="flex items-center justify-between text-xs mb-1">
                                        <span class="font-bold text-gray-700"><?= htmlspecialchars($reg['name']) ?></span>
                                        <span class="font-extrabold text-[#0b8478]"><?= number_format($reg['count']) ?> pengunjung</span>
                                    </div>
                                    <div class="w-full bg-gray-100 rounded-full h-2">
                                        <div class="bg-[#0b8478] h-2 rounded-full" style="width: <?= $pct ?>%"></div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- KATA KUNCI YANG DIGUNAKAN -->
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4 flex items-center gap-2">
                            <i class="fas fa-key text-amber-500"></i> Kata Kunci yang Digunakan (Top 10)
                        </h2>
                        <?php if (empty($keyword_list)): ?>
                            <div class="bg-amber-50/70 border border-amber-200/70 rounded-xl p-4 text-xs text-amber-900 space-y-1.5">
                                <p class="font-bold"><i class="fas fa-info-circle mr-1"></i> Belum ada kata kunci pencarian yang terekam pada periode ini.</p>
                                <p class="text-[11px] text-amber-800">Pelacak kata kunci (`utm_term`, `keyword`, dan query mesin pencari seperti Bing/Yahoo/Yandex) baru saja diaktifkan. Catatan: Google Search HTTPS secara bawaan menyembunyikan teks kata kunci dari referrer browser.</p>
                            </div>
                        <?php else: ?>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-100 text-xs">
                                    <thead class="bg-gray-50 text-gray-500">
                                        <tr>
                                            <th class="px-3 py-2 text-left font-bold">No</th>
                                            <th class="px-3 py-2 text-left font-bold">Kata Kunci</th>
                                            <th class="px-3 py-2 text-right font-bold">Pencarian</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <?php foreach ($keyword_list as $idx => $kw): ?>
                                        <tr>
                                            <td class="px-3 py-2.5 text-gray-400 font-bold"><?= $idx + 1 ?></td>
                                            <td class="px-3 py-2.5 font-bold text-gray-800"><?= htmlspecialchars($kw['keyword']) ?></td>
                                            <td class="px-3 py-2.5 text-right font-extrabold text-[#0b8478]"><?= number_format($kw['count']) ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- BARIS 4: HALAMAN TERPOPULER & POSTINGAN TERPOPULER -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- HALAMAN TERPOPULER -->
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4 flex items-center gap-2">
                            <i class="fas fa-window-restore text-blue-600"></i> Halaman Terpopuler (Top 10)
                        </h2>
                        <?php if (empty($top_pages)): ?>
                            <p class="text-xs text-gray-400 italic py-6 text-center">Belum ada data halaman yang dikunjungi pada periode ini.</p>
                        <?php else: 
                            $max_pg = max(1, $top_pages[0]['count']);
                        ?>
                            <div class="space-y-3">
                                <?php foreach ($top_pages as $pg): 
                                    $pct = round(($pg['count'] / $max_pg) * 100);
                                ?>
                                <div>
                                    <div class="flex items-center justify-between text-xs mb-1 gap-2">
                                        <span class="font-mono font-bold text-gray-700 truncate"><?= htmlspecialchars($pg['page']) ?></span>
                                        <span class="font-extrabold text-blue-600 whitespace-nowrap"><?= number_format($pg['count']) ?> hits</span>
                                    </div>
                                    <div class="w-full bg-gray-100 rounded-full h-2">
                                        <div class="bg-blue-500 h-2 rounded-full" style="width: <?= $pct ?>%"></div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- POSTINGAN TERPOPULER -->
                    <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                        <h2 class="font-bold text-gray-800 text-sm mb-4 flex items-center gap-2">
                            <i class="fas fa-fire text-orange-500"></i> Postingan Terpopuler (Artikel Blog)
                        </h2>
                        <?php if (empty($top_posts)): ?>
                            <p class="text-xs text-gray-400 italic py-6 text-center">Belum ada artikel yang dipublish.</p>
                        <?php else: ?>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-100 text-xs">
                                    <thead class="bg-gray-50 text-gray-500">
                                        <tr>
                                            <th class="px-3 py-2 text-left font-bold">No</th>
                                            <th class="px-3 py-2 text-left font-bold">Judul Postingan</th>
                                            <th class="px-3 py-2 text-center font-bold">Kategori</th>
                                            <th class="px-3 py-2 text-right font-bold">Dibaca</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <?php foreach ($top_posts as $idx => $post): ?>
                                        <tr class="hover:bg-gray-50">
                                            <td class="px-3 py-2.5 text-gray-400 font-bold"><?= $idx + 1 ?></td>
                                            <td class="px-3 py-2.5">
                                                <a href="artikel-detail.php?id=<?= (int)$post['id'] ?>" target="_blank" class="font-bold text-gray-800 hover:text-[#0b8478] line-clamp-1">
                                                    <?= htmlspecialchars($post['judul']) ?>
                                                </a>
                                            </td>
                                            <td class="px-3 py-2.5 text-center">
                                                <span class="px-2 py-0.5 bg-teal-50 text-[#0b8478] rounded-full text-[10px] font-bold"><?= htmlspecialchars($post['kategori'] ?? 'Berita') ?></span>
                                            </td>
                                            <td class="px-3 py-2.5 text-right font-extrabold text-orange-600"><?= number_format((int)$post['views']) ?>x</td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </main>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const sidebar = document.getElementById('sidebar');
            const openBtn = document.getElementById('open-sidebar');
            const closeBtn = document.getElementById('close-sidebar');
            const overlay = document.getElementById('sidebar-overlay');
            function toggleSidebar() { if (sidebar && overlay) { sidebar.classList.toggle('hidden'); overlay.classList.toggle('hidden'); } }
            if (openBtn) openBtn.addEventListener('click', toggleSidebar);
            if (closeBtn) closeBtn.addEventListener('click', toggleSidebar);
            if (overlay) overlay.addEventListener('click', toggleSidebar);

            // 1. Tren Pengunjung
            new Chart(document.getElementById('trendChart').getContext('2d'), {
                type: 'line',
                data: {
                    labels: <?= json_encode($trend_labels) ?>,
                    datasets: [{
                        label: 'Jumlah Pengunjung',
                        data: <?= json_encode($trend_data) ?>,
                        borderColor: '#0b8478',
                        backgroundColor: 'rgba(11, 132, 120, 0.12)',
                        borderWidth: 2.5,
                        fill: true,
                        tension: 0.35
                    }]
                },
                options: { responsive: true, plugins: { legend: { display: false } } }
            });

            // 2. Pipeline Leads
            new Chart(document.getElementById('pipelineChart').getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: <?= json_encode($status_labels) ?>,
                    datasets: [{ data: <?= json_encode($status_data) ?>, backgroundColor: ['#94a3b8', '#60a5fa', '#818cf8', '#fbbf24', '#fb923c', '#10b981'] }]
                },
                options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
            });

            // 3. SERP
            new Chart(document.getElementById('serpChart').getContext('2d'), {
                type: 'bar',
                data: {
                    labels: <?= json_encode($serp_labels) ?>,
                    datasets: [{ label: 'Kunjungan', data: <?= json_encode($serp_data) ?>, backgroundColor: '#10b981', borderRadius: 6 }]
                },
                options: { responsive: true, plugins: { legend: { display: false } } }
            });

            // 4. OS yang Digunakan
            new Chart(document.getElementById('osChart').getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: <?= json_encode($os_labels) ?>,
                    datasets: [{ data: <?= json_encode($os_data) ?>, backgroundColor: ['#10b981', '#0ea5e9', '#6366f1', '#f59e0b', '#ec4899', '#94a3b8'] }]
                },
                options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
            });

            // 5. Device
            new Chart(document.getElementById('deviceChart').getContext('2d'), {
                type: 'pie',
                data: {
                    labels: <?= json_encode($device_labels) ?>,
                    datasets: [{ data: <?= json_encode($device_data) ?>, backgroundColor: ['#8b5cf6', '#ec4899', '#f43f5e'] }]
                },
                options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
            });
        });
    </script>
</body>
</html>
