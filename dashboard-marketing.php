<?php
require_once 'auth.php';
require_once 'koneksi.php';
require_once __DIR__ . '/includes/services/RankTrackerService.php';

$active_menu = 'dashboard_marketing';

// Inisialisasi & Handler Tabel Pantau Keyword Google (Auto 2x/hari via cron-agent.php)
RankTrackerService::ensureSchema($conn);
$rank_notif = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rank_action'])) {
    if (!verify_csrf()) {
        $rank_notif = 'Sesi formulir tidak valid (CSRF). Silakan muat ulang halaman.';
    } else {
        $act = $_POST['rank_action'];
        if ($act === 'add_keyword') {
            $new_kw = trim((string)($_POST['new_keyword'] ?? ''));
            if ($new_kw !== '') {
                if ($st = db_query($conn, "INSERT IGNORE INTO seo_keyword_tracker (keyword, source_method) VALUES (?, 'Menunggu Cek Agent')", "s", [$new_kw])) {
                    $st->close();
                    $rank_notif = "Kata kunci '" . e($new_kw) . "' berhasil ditambahkan ke pantauan.";
                }
            }
        } elseif ($act === 'delete_keyword') {
            $del_id = (int)($_POST['keyword_id'] ?? 0);
            if ($del_id > 0 && ($st = db_query($conn, "DELETE FROM seo_keyword_tracker WHERE id = ?", "i", [$del_id]))) {
                $st->close();
                $rank_notif = 'Kata kunci berhasil dihapus dari pantauan.';
            }
        } elseif ($act === 'manual_update') {
            $upd_id   = (int)($_POST['keyword_id'] ?? 0);
            $upd_rank = max(0, (int)($_POST['manual_rank'] ?? 0));
            $upd_page = ($upd_rank > 0) ? (int)ceil($upd_rank / 10) : 0;
            if ($upd_id > 0) {
                $old_r = 0;
                if ($stGet = db_query($conn, "SELECT google_rank FROM seo_keyword_tracker WHERE id = ? LIMIT 1", "i", [$upd_id])) {
                    $rg = $stGet->get_result()->fetch_assoc();
                    $old_r = (int)($rg['google_rank'] ?? 0);
                    $stGet->close();
                }
                $now = date('Y-m-d H:i:s');
                if ($stUpd = db_query($conn, "UPDATE seo_keyword_tracker SET prev_rank = ?, google_page = ?, google_rank = ?, source_method = 'Update Manual Incognito', last_checked_at = ? WHERE id = ?", "iiisi", [$old_r, $upd_page, $upd_rank, $now, $upd_id])) {
                    $stUpd->close();
                    $rank_notif = 'Posisi ranking berhasil diperbarui.';
                }
            }
        } elseif ($act === 'run_now') {
            $checked = RankTrackerService::runAllChecks($conn);
            $rank_notif = 'Pengecekan manual selesai untuk ' . count($checked) . ' kata kunci.';
        } elseif ($act === 'save_serper_key') {
            $sk = trim((string)($_POST['serper_api_key'] ?? ''));
            if ($stS = db_query($conn, "INSERT INTO seo_settings (setting_key, setting_value) VALUES ('serper_api_key', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", "s", [$sk])) {
                $stS->close();
                $rank_notif = 'Serper API Key berhasil disimpan! Silakan klik Cek Manual Sekarang.';
            }
        }
    }
}

$has_serper_key = defined('SERPER_API_KEY') && trim((string)SERPER_API_KEY) !== '';
if (!$has_serper_key) {
    if ($stChkK = db_query($conn, "SELECT setting_value FROM seo_settings WHERE setting_key = 'serper_api_key' LIMIT 1")) {
        $rChkK = $stChkK->get_result()->fetch_assoc();
        $has_serper_key = !empty(trim((string)($rChkK['setting_value'] ?? '')));
        $stChkK->close();
    }
}

$tracked_keywords = [];
$res_kw_trk = $conn->query("SELECT * FROM seo_keyword_tracker ORDER BY id ASC");
if ($res_kw_trk) {
    while ($rk = $res_kw_trk->fetch_assoc()) {
        $tracked_keywords[] = $rk;
    }
}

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

                <!-- PANTAU RANKING KEYWORD GOOGLE (AUTO 2x/HARI: 07:00 & 16:00 WIB) -->
                <div class="bg-white rounded-2xl shadow-xs border border-gray-100 p-6">
                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-5">
                        <div>
                            <h2 class="font-bold text-gray-900 text-base flex items-center gap-2">
                                <i class="fas fa-ranking-star text-[#0b6f55]"></i> Pantau Posisi Keyword di Google
                                <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10px] font-extrabold">
                                    Auto 2x/Hari (07:00 &amp; 16:00 WIB)
                                </span>
                                <?php if ($has_serper_key): ?>
                                <span class="px-2.5 py-0.5 rounded-full bg-teal-50 text-[#0b6f55] border border-teal-200 text-[10px] font-extrabold">
                                    <i class="fas fa-circle-check mr-1"></i> API Serper Aktif
                                </span>
                                <?php else: ?>
                                <span class="px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-[10px] font-extrabold">
                                    API Serper Belum Diset
                                </span>
                                <?php endif; ?>
                            </h2>
                            <p class="text-xs text-gray-500 mt-1">
                                Dipantau otomatis oleh Agent SEO (AI Lokal / Google SERP API). Anda juga dapat menambah keyword baru atau memperbarui posisi incognito secara langsung.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <form method="POST" action="" class="flex items-center gap-1.5">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rank_action" value="save_serper_key">
                                <input type="password" name="serper_api_key" placeholder="<?= $has_serper_key ? 'API Key Serper Tersimpan (Ganti?)' : 'Tempel API Key Serper.dev...' ?>" class="px-3 py-2 border border-gray-200 rounded-xl text-xs focus:outline-none focus:ring-2 focus:ring-[#0b6f55] w-44 sm:w-52">
                                <button type="submit" class="px-3 py-2 rounded-xl bg-slate-700 hover:bg-slate-800 text-white text-xs font-bold transition shadow-xs whitespace-nowrap" title="Simpan API Key Serper.dev">
                                    <i class="fas fa-key"></i>
                                </button>
                            </form>

                            <form method="POST" action="" onsubmit="setButtonLoading(this.querySelector('button'), true, 'Mengecek...');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rank_action" value="run_now">
                                <button type="submit" class="px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold transition shadow-xs whitespace-nowrap flex items-center gap-1.5">
                                    <i class="fas fa-rotate"></i> Cek Manual Sekarang
                                </button>
                            </form>

                            <form method="POST" action="" class="flex items-center gap-2">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rank_action" value="add_keyword">
                                <input type="text" name="new_keyword" required placeholder="Tambah keyword baru..." class="px-3 py-2 border border-gray-200 rounded-xl text-xs focus:outline-none focus:ring-2 focus:ring-[#0b6f55] w-44 sm:w-52">
                                <button type="submit" class="px-3.5 py-2 rounded-xl bg-[#0b6f55] hover:bg-[#095d47] text-white text-xs font-bold transition shadow-xs whitespace-nowrap">
                                    <i class="fas fa-plus mr-1"></i> Tambah
                                </button>
                            </form>
                        </div>
                    </div>

                    <?php if (!empty($rank_notif)): ?>
                    <div class="mb-4 px-4 py-2.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold flex items-center gap-2">
                        <i class="fas fa-circle-check text-emerald-600"></i>
                        <span><?= $rank_notif ?></span>
                    </div>
                    <?php endif; ?>

                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-100 text-xs">
                            <thead class="bg-gray-50 text-gray-600">
                                <tr>
                                    <th class="px-3 py-3 text-center font-bold w-12">No</th>
                                    <th class="px-4 py-3 text-left font-bold">Kata Kunci yang Dipantau</th>
                                    <th class="px-4 py-3 text-center font-bold">Posisi Halaman Google</th>
                                    <th class="px-4 py-3 text-center font-bold">Posisi Ranking</th>
                                    <th class="px-4 py-3 text-left font-bold">Status &amp; Terakhir Dicek</th>
                                    <th class="px-3 py-3 text-right font-bold">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($tracked_keywords)): ?>
                                    <tr><td colspan="6" class="text-center py-6 text-gray-400 italic">Belum ada kata kunci yang dipantau.</td></tr>
                                <?php else: foreach ($tracked_keywords as $idx => $tk):
                                    $gPage = (int)($tk['google_page'] ?? 0);
                                    $gRank = (int)($tk['google_rank'] ?? 0);
                                    $pRank = (int)($tk['prev_rank'] ?? 0);
                                    $diff  = ($pRank > 0 && $gRank > 0) ? ($pRank - $gRank) : 0;

                                    if ($gPage === 1) {
                                        $pageBadge = 'bg-emerald-100 text-emerald-800 border-emerald-200';
                                    } elseif ($gPage >= 2 && $gPage <= 3) {
                                        $pageBadge = 'bg-amber-50 text-amber-800 border-amber-200';
                                    } elseif ($gPage > 3) {
                                        $pageBadge = 'bg-sky-50 text-sky-700 border-sky-200';
                                    } else {
                                        $pageBadge = 'bg-gray-100 text-gray-500 border-gray-200';
                                    }
                                ?>
                                <tr class="hover:bg-gray-50/80 transition">
                                    <td class="px-3 py-3 text-center font-bold text-gray-400"><?= $idx + 1 ?></td>
                                    <td class="px-4 py-3">
                                        <div class="font-bold text-gray-900"><?= e($tk['keyword']) ?></div>
                                        <?php if (!empty($tk['found_url'])): ?>
                                            <a href="<?= e($tk['found_url']) ?>" target="_blank" class="text-[10px] text-[#0b6f55] hover:underline truncate block max-w-xs"><?= e($tk['found_url']) ?></a>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-extrabold border <?= $pageBadge ?>">
                                            <?= $gPage > 0 ? 'Halaman ' . $gPage : 'Belum Terdata' ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        <?php if ($gRank > 0): ?>
                                            <span class="font-black text-sm text-gray-900">#<?= $gRank ?></span>
                                            <?php if ($diff > 0): ?>
                                                <span class="ml-1 text-[10px] font-extrabold text-emerald-600">▲ +<?= $diff ?></span>
                                            <?php elseif ($diff < 0): ?>
                                                <span class="ml-1 text-[10px] font-extrabold text-rose-600">▼ <?= $diff ?></span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-gray-400 font-semibold">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="text-[11px] font-semibold text-gray-700"><?= e($tk['source_method'] ?? 'Menunggu Agent') ?></div>
                                        <?php if (!empty($tk['notes'])): ?>
                                            <div class="text-[10px] text-gray-500 line-clamp-1 max-w-xs" title="<?= e($tk['notes']) ?>"><?= e($tk['notes']) ?></div>
                                        <?php endif; ?>
                                        <div class="text-[10px] text-gray-400 mt-0.5">
                                            <?= !empty($tk['last_checked_at']) ? date('d M Y H:i', strtotime($tk['last_checked_at'])) . ' WIB' : 'Menunggu jadwal 07:00 / 16:00' ?>
                                        </div>
                                    </td>
                                    <td class="px-3 py-3 text-right whitespace-nowrap">
                                        <form method="POST" action="" class="inline-flex items-center gap-1 mr-1">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="rank_action" value="manual_update">
                                            <input type="hidden" name="keyword_id" value="<?= (int)$tk['id'] ?>">
                                            <input type="number" name="manual_rank" min="0" max="200" value="<?= $gRank ?>" class="w-14 px-2 py-1 border border-gray-200 rounded-lg text-[11px] text-center font-bold" title="Isi urutan ranking (mis. 24)">
                                            <button type="submit" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-emerald-600 hover:text-white text-slate-600 text-[10px] font-bold transition" title="Simpan Ranking">
                                                <i class="fas fa-check"></i>
                                            </button>
                                        </form>
                                        <form method="POST" action="" class="inline" onsubmit="return confirm('Hapus kata kunci ini?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="rank_action" value="delete_keyword">
                                            <input type="hidden" name="keyword_id" value="<?= (int)$tk['id'] ?>">
                                            <button type="submit" class="px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-600 hover:text-white text-rose-600 text-[10px] font-bold transition" title="Hapus">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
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
