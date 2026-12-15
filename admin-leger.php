<?php
require_once 'auth-ustadz.php';
require_once 'koneksi.php';

// Pastikan tabel master_mapel & leger_nilai tersedia (Self-healing)
$conn->query("CREATE TABLE IF NOT EXISTS master_mapel (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kode_mapel VARCHAR(50) DEFAULT NULL,
    nama_mapel VARCHAR(150) UNIQUE NOT NULL,
    kategori_mapel ENUM('Diknas', 'Diniyah', 'Ekstrakurikuler', 'Lainnya') DEFAULT 'Lainnya',
    metode_belajar ENUM('offline', 'online') DEFAULT 'offline',
    status_aktif TINYINT(1) DEFAULT 1,
    pengampu_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS leger_nilai (
    id INT AUTO_INCREMENT PRIMARY KEY,
    santri_id INT NOT NULL,
    mapel_id INT NOT NULL,
    kelas VARCHAR(50) DEFAULT NULL,
    tahun_ajaran VARCHAR(20) DEFAULT NULL,
    semester VARCHAR(20) DEFAULT NULL,
    jenis_ujian VARCHAR(100) DEFAULT NULL,
    nilai INT DEFAULT 0,
    ustadz_id INT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_santri (santri_id),
    KEY idx_mapel (mapel_id),
    KEY idx_filter (kelas, tahun_ajaran, semester, jenis_ujian)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// --- PERSIAPAN DATA UNTUK FILTER ---
$kategori_param = $_GET['kategori'] ?? 'Diknas';
if (!in_array($kategori_param, ['Diniyah', 'Diknas'])) {
    $kategori_param = 'Diknas';
}
$active_menu = ($kategori_param === 'Diniyah') ? 'leger_diniyah' : 'leger_nilai';
$is_diniyah_mode = ($kategori_param === 'Diniyah');

$filters = [
    'kelas' => $_GET['kelas'] ?? '',
    'tahun_ajaran' => $_GET['tahun_ajaran'] ?? '',
    'semester' => $_GET['semester'] ?? '',
    'jenis_ujian' => $_GET['jenis_ujian'] ?? 'Ujian Akhir Semester (UAS)', // Default ke UAS
    'kategori' => $kategori_param
];

// Ambil opsi filter dari database secara aman (defensive & self-healing)
$res_kelas = $conn->query("SELECT DISTINCT kelas_sekarang as kelas FROM buku_induk_santri WHERE status_santri = 'Aktif' AND kelas_sekarang IS NOT NULL AND kelas_sekarang != '' ORDER BY kelas_sekarang ASC");
$opsi_kelas = ($res_kelas) ? $res_kelas->fetch_all(MYSQLI_ASSOC) : [];
if (empty($opsi_kelas)) {
    $res_mk = $conn->query("SELECT DISTINCT nama_kelas as kelas FROM master_kelas ORDER BY nama_kelas ASC");
    if ($res_mk && $res_mk->num_rows > 0) {
        $opsi_kelas = $res_mk->fetch_all(MYSQLI_ASSOC);
    } else {
        $opsi_kelas = [['kelas' => 'E4 406'], ['kelas' => 'E4 402'], ['kelas' => 'E4 157'], ['kelas' => 'E4.2']];
    }
}

$res_ta = $conn->query("SELECT DISTINCT tahun_ajaran FROM leger_nilai WHERE tahun_ajaran IS NOT NULL AND tahun_ajaran != '' ORDER BY tahun_ajaran DESC");
$opsi_ta = ($res_ta) ? $res_ta->fetch_all(MYSQLI_ASSOC) : [];
$current_y = (int)date('Y');
$default_ta = $current_y . '/' . ($current_y + 1);
if (empty($opsi_ta)) {
    $opsi_ta = [['tahun_ajaran' => $default_ta], ['tahun_ajaran' => ($current_y - 1) . '/' . $current_y]];
}

$opsi_semester = [['semester' => 'Ganjil'], ['semester' => 'Genap']];

$default_ujian = [
    'Ujian Akhir Semester (UAS)',
    'Ujian Tengah Semester (UTS)',
    'Ulangan Harian (UH)',
    'Tugas Harian',
    'Praktek'
];
$res_uj = $conn->query("SELECT DISTINCT jenis_ujian FROM leger_nilai WHERE jenis_ujian IS NOT NULL AND jenis_ujian != '' AND jenis_ujian != '0' ORDER BY jenis_ujian ASC");
$db_ujian = ($res_uj) ? array_column($res_uj->fetch_all(MYSQLI_ASSOC), 'jenis_ujian') : [];
$all_ujian = array_values(array_unique(array_merge($default_ujian, $db_ujian)));
$opsi_ujian = array_map(function($u) { return ['jenis_ujian' => $u]; }, $all_ujian);

$opsi_kategori = ['Semua', 'Diniyah', 'Diknas', 'Ekstrakurikuler', 'Lainnya'];

$data_leger = [];
$mapel_header = [];
$mapel_stats = [];
$summary_kelengkapan = [
    'total_santri' => 0,
    'total_mapel' => 0,
    'total_sel' => 0,
    'sel_terisi' => 0,
    'persen' => 0,
    'mapel_belum_lengkap' => 0,
    'mapel_kosong' => 0
];
$show_table = false;

// --- PROSES PENGAMBILAN & PENGOLAHAN DATA LEGER + CEK KELENGKAPAN ---
if (!empty($filters['kelas']) && !empty($filters['tahun_ajaran']) && !empty($filters['semester']) && !empty($filters['jenis_ujian'])) {
    $show_table = true;

    // 1. Ambil seluruh santri aktif pada kelas terpilih (agar santri yang belum punya nilai tetap terlihat)
    $stmt_s = $conn->prepare("SELECT id, nama_lengkap FROM buku_induk_santri WHERE status_santri = 'Aktif' AND kelas_sekarang = ? ORDER BY nama_lengkap ASC");
    $stmt_s->bind_param("s", $filters['kelas']);
    $stmt_s->execute();
    $res_s = $stmt_s->get_result();
    if ($res_s) {
        while ($rs = $res_s->fetch_assoc()) {
            $sid = (int)$rs['id'];
            $data_leger[$sid] = [
                'nama' => $rs['nama_lengkap'],
                'nilai' => [],
                'jumlah' => 0,
                'rata_rata' => 0,
                'terisi' => 0
            ];
        }
    }
    $stmt_s->close();

    // 2. Ambil seluruh mata pelajaran aktif sesuai kategori (agar mapel yang belum ada nilainya tetap terlihat)
    if ($filters['kategori'] !== 'Semua') {
        $stmt_m = $conn->prepare("SELECT id, nama_mapel, kategori_mapel FROM master_mapel WHERE status_aktif = 1 AND kategori_mapel = ? ORDER BY nama_mapel ASC");
        $stmt_m->bind_param("s", $filters['kategori']);
    } else {
        $stmt_m = $conn->prepare("SELECT id, nama_mapel, kategori_mapel FROM master_mapel WHERE status_aktif = 1 ORDER BY kategori_mapel ASC, nama_mapel ASC");
    }
    $stmt_m->execute();
    $res_m = $stmt_m->get_result();
    if ($res_m) {
        while ($rm = $res_m->fetch_assoc()) {
            $mid = (int)$rm['id'];
            $mapel_header[$mid] = $rm['nama_mapel'];
            $mapel_stats[$mid] = [
                'nama' => $rm['nama_mapel'],
                'kategori' => $rm['kategori_mapel'],
                'terisi' => 0
            ];
        }
    }
    $stmt_m->close();

    // 3. Ambil nilai dari leger_nilai untuk santri kelas ini
    if (!empty($data_leger) && !empty($mapel_header)) {
        $sql = "SELECT l.santri_id, l.mapel_id, l.nilai
                FROM leger_nilai l
                JOIN buku_induk_santri s ON l.santri_id = s.id
                JOIN master_mapel m ON l.mapel_id = m.id
                WHERE s.kelas_sekarang = ? AND s.status_santri = 'Aktif'
                AND l.tahun_ajaran = ? AND l.semester = ? AND l.jenis_ujian = ?
                AND m.status_aktif = 1";
        if ($filters['kategori'] !== 'Semua') {
            $sql .= " AND m.kategori_mapel = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("sssss", $filters['kelas'], $filters['tahun_ajaran'], $filters['semester'], $filters['jenis_ujian'], $filters['kategori']);
        } else {
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("ssss", $filters['kelas'], $filters['tahun_ajaran'], $filters['semester'], $filters['jenis_ujian']);
        }
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $sid = (int)$row['santri_id'];
                $mid = (int)$row['mapel_id'];
                if (isset($data_leger[$sid]) && isset($mapel_header[$mid])) {
                    if (!isset($data_leger[$sid]['nilai'][$mid])) {
                        $mapel_stats[$mid]['terisi']++;
                    }
                    $data_leger[$sid]['nilai'][$mid] = (int)$row['nilai'];
                }
            }
        }
        $stmt->close();
    }

    // 4. Hitung Jumlah, Rata-rata, dan Statistik Kelengkapan
    $total_santri = count($data_leger);
    $total_mapel = count($mapel_header);
    $sel_terisi = 0;

    foreach ($data_leger as $sid => &$santri) {
        $total_nilai = array_sum($santri['nilai']);
        $jumlah_terisi = count($santri['nilai']);
        $santri['terisi'] = $jumlah_terisi;
        $santri['jumlah'] = $total_nilai;
        $santri['rata_rata'] = $jumlah_terisi > 0 ? round($total_nilai / $jumlah_terisi, 2) : 0;
        $sel_terisi += $jumlah_terisi;
    }
    unset($santri);

    foreach ($mapel_stats as $ms) {
        if ($ms['terisi'] === 0) {
            $summary_kelengkapan['mapel_kosong']++;
            $summary_kelengkapan['mapel_belum_lengkap']++;
        } elseif ($ms['terisi'] < $total_santri) {
            $summary_kelengkapan['mapel_belum_lengkap']++;
        }
    }

    $total_sel = $total_santri * $total_mapel;
    $summary_kelengkapan['total_santri'] = $total_santri;
    $summary_kelengkapan['total_mapel'] = $total_mapel;
    $summary_kelengkapan['total_sel'] = $total_sel;
    $summary_kelengkapan['sel_terisi'] = $sel_terisi;
    $summary_kelengkapan['persen'] = $total_sel > 0 ? round(($sel_terisi / $total_sel) * 100, 1) : 0;

    // 5. Urutkan berdasarkan rata-rata untuk menentukan peringkat (yang 0 di bawah, urut nama)
    uasort($data_leger, function($a, $b) {
        if ($b['rata_rata'] !== $a['rata_rata']) {
            return $b['rata_rata'] <=> $a['rata_rata'];
        }
        return strcmp($a['nama'], $b['nama']);
    });
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Leger Nilai <?= htmlspecialchars($filters['kategori']) ?> | Portal Ustadz</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
    @media print {
        body {
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        #sidebar-hr, header, form, .no-print, #open-sidebar-hr {
            display: none !important;
        }
        main {
            padding: 0 !important;
            margin: 0 !important;
            overflow: visible !important;
        }
        .overflow-x-auto {
            overflow: visible !important;
        }
        table { font-size: 10px; }
        th, td { padding: 4px 6px !important; }
    }
    </style>
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">
    <?php include 'sidebar-hr.php'; ?>
    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-6 z-10 flex-shrink-0 no-print">
            <div class="flex items-center"><button id="open-sidebar-hr" class="text-gray-500 hover:text-gray-700 md:hidden mr-4"><i class="fas fa-bars text-xl"></i></button><h2 class="font-bold text-gray-800 hidden sm:block">Sistem Administrasi Digital Sekolah (SADIGS 4.0)</h2></div>
        </header>

        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-gray-50 p-6">
            <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900">
                        <i class="fas <?= $is_diniyah_mode ? 'fa-book-quran text-teal-600' : 'fa-book-reader text-purple-600' ?> mr-2"></i>
                        Leger Nilai <?= htmlspecialchars($filters['kategori']) ?>
                    </h1>
                    <p class="text-sm text-gray-500">
                        <?= $is_diniyah_mode ? 'Rekapitulasi & monitoring kelengkapan nilai mata pelajaran Diniyah (untuk Rapor Diniyah)' : 'Rekapitulasi & monitoring kelengkapan nilai mata pelajaran Diknas (untuk Rapor PKBM)' ?>
                    </p>
                </div>
                <div class="inline-flex bg-white p-1 rounded-xl border border-gray-200 shadow-sm">
                    <a href="admin-leger.php?kategori=Diknas" class="px-4 py-2 rounded-lg text-xs font-bold transition <?= !$is_diniyah_mode ? 'bg-purple-600 text-white shadow' : 'text-gray-600 hover:bg-gray-100' ?>">
                        <i class="fas fa-book-reader mr-1"></i> Leger Diknas
                    </a>
                    <a href="admin-leger.php?kategori=Diniyah" class="px-4 py-2 rounded-lg text-xs font-bold transition <?= $is_diniyah_mode ? 'bg-teal-600 text-white shadow' : 'text-gray-600 hover:bg-gray-100' ?>">
                        <i class="fas fa-book-quran mr-1"></i> Leger Diniyah
                    </a>
                </div>
            </div>

            <!-- FORM FILTER -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 mb-8 overflow-hidden no-print">
                <div class="px-6 py-4 bg-slate-50 border-b border-gray-100"><h2 class="font-bold text-slate-800"><i class="fas fa-filter mr-2"></i>Filter Tampilan Leger <?= htmlspecialchars($filters['kategori']) ?></h2></div>
                <form action="admin-leger.php" method="GET" class="p-6">
                    <input type="hidden" name="kategori" value="<?= htmlspecialchars($filters['kategori']) ?>">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div><label class="text-sm font-medium">Kelas</label><select name="kelas" required class="w-full mt-1 px-3 py-2 border rounded-lg bg-white"><?php foreach($opsi_kelas as $o) echo "<option value='".htmlspecialchars($o['kelas'])."' ".($filters['kelas']==$o['kelas']?'selected':'').">".htmlspecialchars($o['kelas'])."</option>"; ?></select></div>
                        <div><label class="text-sm font-medium">Tahun Ajaran</label><select name="tahun_ajaran" required class="w-full mt-1 px-3 py-2 border rounded-lg bg-white"><?php foreach($opsi_ta as $o) echo "<option value='".htmlspecialchars($o['tahun_ajaran'])."' ".($filters['tahun_ajaran']==$o['tahun_ajaran']?'selected':'').">".htmlspecialchars($o['tahun_ajaran'])."</option>"; ?></select></div>
                        <div><label class="text-sm font-medium">Semester</label><select name="semester" required class="w-full mt-1 px-3 py-2 border rounded-lg bg-white"><?php foreach($opsi_semester as $o) echo "<option value='".htmlspecialchars($o['semester'])."' ".($filters['semester']==$o['semester']?'selected':'').">".htmlspecialchars($o['semester'])."</option>"; ?></select></div>
                        <div><label class="text-sm font-medium">Jenis Ujian</label><select name="jenis_ujian" required class="w-full mt-1 px-3 py-2 border rounded-lg bg-white"><?php foreach($opsi_ujian as $o) echo "<option value='".htmlspecialchars($o['jenis_ujian'])."' ".($filters['jenis_ujian']==$o['jenis_ujian']?'selected':'').">".htmlspecialchars($o['jenis_ujian'])."</option>"; ?></select></div>
                    </div>
                    <div class="mt-4 flex justify-between items-center">
                        <span class="text-xs text-gray-500"><i class="fas fa-info-circle text-purple-500 mr-1"></i> Menampilkan seluruh santri aktif & mapel aktif agar mudah memantau nilai yang belum masuk.</span>
                        <button type="submit" class="bg-purple-600 hover:bg-purple-700 text-white font-bold py-2.5 px-6 rounded-lg shadow-md transition"><i class="fas fa-eye mr-2"></i> Tampilkan Leger</button>
                    </div>
                </form>
            </div>

            <!-- HASIL LEGER -->
            <?php if ($show_table): ?>
            <!-- PANEL MONITORING KELENGKAPAN NILAI -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 mb-6 p-5 no-print">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 mb-4">
                    <h3 class="font-bold text-gray-800 flex items-center gap-2">
                        <i class="fas fa-clipboard-check text-purple-600"></i>
                        Monitoring Kelengkapan Nilai (<?= htmlspecialchars($filters['kategori']) ?>)
                    </h3>
                    <div class="flex items-center gap-3 text-xs font-bold">
                        <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700">Santri Aktif: <?= $summary_kelengkapan['total_santri'] ?></span>
                        <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700">Total Mapel: <?= $summary_kelengkapan['total_mapel'] ?></span>
                        <span class="px-2.5 py-1 rounded-full <?= $summary_kelengkapan['persen'] == 100 ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' ?>">
                            Terisi: <?= $summary_kelengkapan['sel_terisi'] ?>/<?= $summary_kelengkapan['total_sel'] ?> (<?= $summary_kelengkapan['persen'] ?>%)
                        </span>
                    </div>
                </div>
                <?php if (!empty($mapel_stats)): ?>
                <div class="flex flex-wrap gap-2">
                    <?php foreach ($mapel_stats as $ms):
                        $tot_s = $summary_kelengkapan['total_santri'];
                        $terisi_m = $ms['terisi'];
                        if ($tot_s > 0 && $terisi_m >= $tot_s) {
                            $badge_cls = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                            $icon_cls = 'fa-check-circle text-emerald-600';
                        } elseif ($terisi_m > 0) {
                            $badge_cls = 'bg-amber-50 text-amber-800 border-amber-200';
                            $icon_cls = 'fa-clock text-amber-600';
                        } else {
                            $badge_cls = 'bg-rose-50 text-rose-700 border-rose-200';
                            $icon_cls = 'fa-times-circle text-rose-600';
                        }
                    ?>
                        <div class="text-xs px-3 py-1.5 rounded-lg border font-semibold flex items-center gap-1.5 <?= $badge_cls ?>">
                            <i class="fas <?= $icon_cls ?>"></i>
                            <span><?= htmlspecialchars($ms['nama']) ?></span>
                            <span class="font-extrabold">(<?= $terisi_m ?>/<?= $tot_s ?>)</span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                    <p class="text-xs text-gray-500 italic">Belum ada mata pelajaran aktif pada kategori <?= htmlspecialchars($filters['kategori']) ?>.</p>
                <?php endif; ?>
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-100 bg-gray-50 flex justify-between items-center">
                    <h2 class="font-bold text-gray-800">Hasil Leger (<?= htmlspecialchars($filters['kategori']) ?>): Kelas <?= htmlspecialchars($filters['kelas']) ?> - <?= htmlspecialchars($filters['semester']) ?> <?= htmlspecialchars($filters['tahun_ajaran']) ?></h2>
                    <button onclick="window.print()" class="bg-emerald-100 text-emerald-700 hover:bg-emerald-200 px-4 py-2 rounded-lg text-sm font-medium transition shadow-sm flex items-center no-print">
                        <i class="fas fa-print mr-2"></i> Cetak
                    </button>
                </div>
                <div class="overflow-x-auto p-4">
                    <?php if (!empty($data_leger) && !empty($mapel_header)): ?>
                    <table class="min-w-full divide-y divide-gray-200 border border-gray-200 text-sm">
                        <thead class="bg-gray-100">
                            <tr class="text-left text-xs font-bold text-gray-600 uppercase">
                                <th class="px-3 py-3 border-r">Peringkat</th>
                                <th class="px-3 py-3 border-r">Nama Santri</th>
                                <?php foreach ($mapel_header as $nama_mapel): ?>
                                    <th class="px-3 py-3 border-r whitespace-nowrap"><?= htmlspecialchars($nama_mapel) ?></th>
                                <?php endforeach; ?>
                                <th class="px-3 py-3 border-r bg-gray-200">Jumlah</th>
                                <th class="px-3 py-3 border-r bg-gray-200">Rata-Rata</th>
                                <th class="px-3 py-3 bg-gray-200">Status Nilai</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <?php $peringkat = 1; foreach ($data_leger as $santri): 
                                $kurang = count($mapel_header) - $santri['terisi'];
                            ?>
                            <tr class="hover:bg-gray-50">
                                <td class="px-3 py-2 border-r text-center font-bold"><?= $peringkat++ ?></td>
                                <td class="px-3 py-2 border-r font-medium text-gray-900 whitespace-nowrap"><?= htmlspecialchars($santri['nama']) ?></td>
                                <?php foreach ($mapel_header as $mapel_id => $nama_mapel): 
                                    $nilai = $santri['nilai'][$mapel_id] ?? '-';
                                    $warna = is_numeric($nilai) ? ($nilai >= 75 ? 'text-emerald-700' : 'text-red-600') : 'text-rose-400 bg-rose-50/40';
                                ?>
                                    <td class="px-3 py-2 border-r text-center font-bold <?= $warna ?>"><?= $nilai ?></td>
                                <?php endforeach; ?>
                                <td class="px-3 py-2 border-r text-center font-bold bg-gray-50"><?= $santri['jumlah'] ?></td>
                                <td class="px-3 py-2 border-r text-center font-bold bg-gray-50 <?= $santri['rata_rata'] >= 75 ? 'text-emerald-700' : 'text-red-600' ?>"><?= $santri['rata_rata'] ?></td>
                                <td class="px-3 py-2 text-center text-xs whitespace-nowrap">
                                    <?php if ($kurang === 0): ?>
                                        <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold">Lengkap</span>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold">Kurang <?= $kurang ?> mapel</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php else: ?>
                        <div class="text-center py-16 text-gray-500">
                            <i class="fas fa-folder-open text-4xl mb-4"></i>
                            <p class="font-medium">Data tidak ditemukan.</p>
                            <p class="text-sm">Pastikan filter yang Anda pilih sudah benar dan data nilai sudah diinput untuk kombinasi tersebut.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php else: ?>
                <div class="text-center py-16 text-gray-500 bg-white rounded-xl shadow-sm border no-print">
                    <i class="fas fa-filter text-4xl mb-4 text-gray-300"></i>
                    <p class="font-medium">Silakan pilih filter di atas untuk menampilkan data leger.</p>
                </div>
            <?php endif; ?>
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