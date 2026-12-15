<?php
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

require_once 'auth-ustadz.php';
require_once 'koneksi.php';

// Self-healing tabel catatan rapor diniyah
$conn->query("CREATE TABLE IF NOT EXISTS raport_diniyah_catatan (
    id INT AUTO_INCREMENT PRIMARY KEY,
    santri_id INT NOT NULL,
    kelas VARCHAR(50) NOT NULL,
    tahun_ajaran VARCHAR(50) NOT NULL,
    semester VARCHAR(20) NOT NULL,
    sakit INT DEFAULT 0,
    izin INT DEFAULT 0,
    alpa INT DEFAULT 0,
    catatan_pembina TEXT NULL,
    nama_pembina VARCHAR(150) NULL,
    tanggal_cetak DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_raport_diniyah (santri_id, kelas, tahun_ajaran, semester)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Cek role & binaan scoping
$user_roles = isset($_SESSION['ustadz_role']) ? explode(',', $_SESSION['ustadz_role']) : [];
$ustadz_id = isset($_SESSION['ustadz_id']) ? (int)$_SESSION['ustadz_id'] : 0;
$is_super_admin = ($ustadz_id === 9999);

$norm_roles = array_map(function($r) {
    return str_replace([" ", "'"], ["_", ""], strtolower(trim($r)));
}, $user_roles);

$is_admin_or_ustadz = $is_super_admin || !empty(array_intersect($norm_roles, [
    'super_admin', 'kepala_sekolah', 'admin_sekolah', 'kepala_mahad', 'sekretaris_sekolah', 'ustadz', 'ustadzah'
]));
$is_musyrif_or_musyrifah = !empty(array_intersect($norm_roles, ['musyrif', 'musyrifah']));
$is_ka_rijal = !empty(array_intersect($norm_roles, ['kepala_asrama', 'kepala_asrama_rijal']));
$is_ka_nisa = !empty(array_intersect($norm_roles, ['kepala_asrama_nisa']));

$santri_binaan_ids = [];
if (!$is_admin_or_ustadz) {
    if ($is_musyrif_or_musyrifah) {
        $res_sb = $conn->query("
            SELECT DISTINCT s.id 
            FROM buku_induk_santri s 
            JOIN halaqoh_anggota a ON s.id = a.santri_id 
            JOIN halaqoh_grup g ON a.grup_id = g.id 
            WHERE g.musyrif_id = $ustadz_id AND s.status_santri = 'Aktif'
        ");
        if ($res_sb) while ($r = $res_sb->fetch_assoc()) $santri_binaan_ids[] = (int)$r['id'];
    } elseif ($is_ka_rijal) {
        $res_sb = $conn->query("SELECT id FROM buku_induk_santri WHERE status_santri = 'Aktif' AND (jenis_kelamin = 'Laki-laki' OR jenis_kelamin IS NULL)");
        if ($res_sb) while ($r = $res_sb->fetch_assoc()) $santri_binaan_ids[] = (int)$r['id'];
    } elseif ($is_ka_nisa) {
        $res_sb = $conn->query("SELECT id FROM buku_induk_santri WHERE status_santri = 'Aktif' AND jenis_kelamin = 'Perempuan'");
        if ($res_sb) while ($r = $res_sb->fetch_assoc()) $santri_binaan_ids[] = (int)$r['id'];
    }
}

// Opsi Kelas
$opsi_kelas = [];
if ($is_admin_or_ustadz) {
    $res_k = $conn->query("SELECT DISTINCT kelas_sekarang FROM buku_induk_santri WHERE status_santri = 'Aktif' AND kelas_sekarang IS NOT NULL AND kelas_sekarang != '' ORDER BY kelas_sekarang ASC");
} elseif (!empty($santri_binaan_ids)) {
    $sb_str = implode(',', $santri_binaan_ids);
    $res_k = $conn->query("SELECT DISTINCT kelas_sekarang FROM buku_induk_santri WHERE id IN ($sb_str) AND status_santri = 'Aktif' AND kelas_sekarang IS NOT NULL AND kelas_sekarang != '' ORDER BY kelas_sekarang ASC");
} else {
    $res_k = false;
}
if ($res_k) while ($r = $res_k->fetch_assoc()) $opsi_kelas[] = $r['kelas_sekarang'];

// Opsi Tahun Ajaran
$opsi_ta = [];
$res_ta = $conn->query("SELECT DISTINCT tahun_ajaran FROM leger_nilai WHERE tahun_ajaran IS NOT NULL AND tahun_ajaran != '' ORDER BY tahun_ajaran DESC");
if ($res_ta && $res_ta->num_rows > 0) {
    while ($r = $res_ta->fetch_assoc()) $opsi_ta[] = $r['tahun_ajaran'];
} else {
    $opsi_ta = [date('Y') . '/' . (date('Y') + 1), (date('Y') - 1) . '/' . date('Y')];
}

$filters = [
    'santri_id' => isset($_GET['santri_id']) ? (int)$_GET['santri_id'] : 0,
    'kelas' => $_GET['kelas'] ?? ($opsi_kelas[0] ?? ''),
    'tahun_ajaran' => $_GET['tahun_ajaran'] ?? ($opsi_ta[0] ?? ''),
    'semester' => $_GET['semester'] ?? 'Ganjil'
];

// Simpan Catatan Pembina & Kehadiran
$pesan_sukses = '';
$pesan_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_catatan_diniyah'])) {
    $sid = (int)$_POST['santri_id'];
    $kls = trim($_POST['kelas']);
    $ta_p = trim($_POST['tahun_ajaran']);
    $sem_p = trim($_POST['semester']);
    $sakit = (int)$_POST['sakit'];
    $izin = (int)$_POST['izin'];
    $alpa = (int)$_POST['alpa'];
    $catatan = trim($_POST['catatan_pembina']);
    $pembina = trim($_POST['nama_pembina']);
    $tgl_cetak = !empty($_POST['tanggal_cetak']) ? trim($_POST['tanggal_cetak']) : null;

    $stmt_s = $conn->prepare("INSERT INTO raport_diniyah_catatan (santri_id, kelas, tahun_ajaran, semester, sakit, izin, alpa, catatan_pembina, nama_pembina, tanggal_cetak)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE sakit=VALUES(sakit), izin=VALUES(izin), alpa=VALUES(alpa), catatan_pembina=VALUES(catatan_pembina), nama_pembina=VALUES(nama_pembina), tanggal_cetak=VALUES(tanggal_cetak)");
    $stmt_s->bind_param("isssiiisss", $sid, $kls, $ta_p, $sem_p, $sakit, $izin, $alpa, $catatan, $pembina, $tgl_cetak);
    if ($stmt_s->execute()) {
        $pesan_sukses = "Catatan & kehadiran Rapor Diniyah berhasil disimpan!";
    } else {
        $pesan_error = "Gagal menyimpan catatan: " . $stmt_s->error;
    }
    $stmt_s->close();

    $filters['santri_id'] = $sid;
    $filters['kelas'] = $kls;
    $filters['tahun_ajaran'] = $ta_p;
    $filters['semester'] = $sem_p;
}

// Daftar santri pada kelas terpilih
$santri_kelas_list = [];
if (!empty($filters['kelas'])) {
    $kls_esc = $conn->real_escape_string($filters['kelas']);
    $where_binaan = '';
    if (!$is_admin_or_ustadz) {
        $where_binaan = !empty($santri_binaan_ids) ? " AND id IN (" . implode(',', $santri_binaan_ids) . ")" : " AND 1=0";
    }
    $res_sk = $conn->query("SELECT id, nama_lengkap, nis, kelas_sekarang, kamar_asrama FROM buku_induk_santri WHERE status_santri = 'Aktif' AND kelas_sekarang = '$kls_esc' $where_binaan ORDER BY nama_lengkap ASC");
    if ($res_sk) while ($r = $res_sk->fetch_assoc()) $santri_kelas_list[] = $r;
}

if ($filters['santri_id'] === 0 && !empty($santri_kelas_list)) {
    $filters['santri_id'] = (int)$santri_kelas_list[0]['id'];
}

// Data santri terpilih + nilai Diniyah + catatan
$selected_santri = null;
foreach ($santri_kelas_list as $sk) {
    if ((int)$sk['id'] === $filters['santri_id']) {
        $selected_santri = $sk;
        break;
    }
}

$nilai_diniyah = [];
$summary = ['jumlah' => 0, 'rata' => 0];
$catatan_row = null;

if ($selected_santri && !empty($filters['tahun_ajaran']) && !empty($filters['semester'])) {
    $sid = (int)$selected_santri['id'];
    $ta_esc = $conn->real_escape_string($filters['tahun_ajaran']);
    $sem_esc = $conn->real_escape_string($filters['semester']);

    $sql_n = "SELECT l.*, m.nama_mapel, m.kode_mapel FROM leger_nilai l
              JOIN master_mapel m ON l.mapel_id = m.id
              WHERE l.santri_id = $sid AND l.tahun_ajaran = '$ta_esc' AND l.semester = '$sem_esc'
              AND m.kategori_mapel = 'Diniyah' AND l.jenis_ujian = 'Ujian Akhir Semester (UAS)'
              ORDER BY m.nama_mapel ASC";
    $res_n = $conn->query($sql_n);
    if ($res_n) {
        while ($r = $res_n->fetch_assoc()) $nilai_diniyah[] = $r;
    }
    if (count($nilai_diniyah) > 0) {
        $summary['jumlah'] = array_sum(array_column($nilai_diniyah, 'nilai'));
        $summary['rata'] = round($summary['jumlah'] / count($nilai_diniyah), 2);
    }

    $kls_esc = $conn->real_escape_string($filters['kelas']);
    $res_c = $conn->query("SELECT * FROM raport_diniyah_catatan WHERE santri_id = $sid AND kelas = '$kls_esc' AND tahun_ajaran = '$ta_esc' AND semester = '$sem_esc' LIMIT 1");
    if ($res_c && $res_c->num_rows > 0) {
        $catatan_row = $res_c->fetch_assoc();
    }
}

$active_menu = 'rapot_diniyah';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapor Diniyah | Portal Ustadz</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        @media print {
            body { -webkit-print-color-adjust: exact; print-color-adjust: exact; background: #fff !important; }
            #sidebar-hr, header, .no-print { display: none !important; }
            main { padding: 0 !important; margin: 0 !important; overflow: visible !important; }
            .rapot-sheet { box-shadow: none !important; border: none !important; }
        }
    </style>
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">
    <?php include 'sidebar-hr.php'; ?>
    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-6 z-10 flex-shrink-0 no-print">
            <div class="flex items-center">
                <button id="open-sidebar-hr" class="text-gray-500 hover:text-gray-700 md:hidden mr-4"><i class="fas fa-bars text-xl"></i></button>
                <h2 class="font-bold text-gray-800 hidden sm:block">Sistem Administrasi Digital Sekolah (SADIGS 4.0)</h2>
            </div>
        </header>

        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-gray-50 p-4 sm:p-6">
            <div class="max-w-5xl mx-auto">
                <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
                    <div>
                        <h1 class="text-2xl font-bold text-gray-900"><i class="fas fa-book-quran text-teal-600 mr-2"></i>Rapor Diniyah & Kepesantrenan</h1>
                        <p class="text-sm text-gray-500">Pratinjau, pengisian catatan pembina, dan cetak Rapor Diniyah santri</p>
                    </div>
                    <a href="admin-pegawai-nilai.php" class="bg-amber-500 hover:bg-amber-600 text-white px-4 py-2 rounded-lg text-sm font-bold shadow-sm transition inline-flex items-center gap-2">
                        <i class="fas fa-star-half-alt"></i> Input Nilai (Bank Nilai)
                    </a>
                </div>

                <?php if ($pesan_sukses): ?>
                    <div class="bg-emerald-100 text-emerald-800 px-4 py-3 rounded-xl mb-4 font-semibold text-sm flex items-center gap-2 no-print">
                        <i class="fas fa-check-circle"></i> <?= htmlspecialchars($pesan_sukses) ?>
                    </div>
                <?php endif; ?>
                <?php if ($pesan_error): ?>
                    <div class="bg-rose-100 text-rose-800 px-4 py-3 rounded-xl mb-4 font-semibold text-sm flex items-center gap-2 no-print">
                        <i class="fas fa-exclamation-triangle"></i> <?= htmlspecialchars($pesan_error) ?>
                    </div>
                <?php endif; ?>

                <!-- FILTER -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5 mb-6 no-print">
                    <form method="GET" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4 items-end">
                        <div>
                            <label class="block text-xs font-bold text-gray-600 mb-1">Kelas</label>
                            <select name="kelas" onchange="this.form.submit()" class="w-full px-3 py-2 border rounded-lg text-sm bg-white">
                                <?php foreach ($opsi_kelas as $k): ?>
                                    <option value="<?= htmlspecialchars($k) ?>" <?= $filters['kelas'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($k) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-600 mb-1">Santri</label>
                            <select name="santri_id" class="w-full px-3 py-2 border rounded-lg text-sm bg-white">
                                <?php foreach ($santri_kelas_list as $sk): ?>
                                    <option value="<?= $sk['id'] ?>" <?= (int)$filters['santri_id'] === (int)$sk['id'] ? 'selected' : '' ?>><?= htmlspecialchars($sk['nama_lengkap']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-600 mb-1">Tahun Ajaran</label>
                            <select name="tahun_ajaran" class="w-full px-3 py-2 border rounded-lg text-sm bg-white">
                                <?php foreach ($opsi_ta as $t): ?>
                                    <option value="<?= htmlspecialchars($t) ?>" <?= $filters['tahun_ajaran'] === $t ? 'selected' : '' ?>><?= htmlspecialchars($t) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-600 mb-1">Semester</label>
                            <select name="semester" class="w-full px-3 py-2 border rounded-lg text-sm bg-white">
                                <option value="Ganjil" <?= $filters['semester'] === 'Ganjil' ? 'selected' : '' ?>>Ganjil</option>
                                <option value="Genap" <?= $filters['semester'] === 'Genap' ? 'selected' : '' ?>>Genap</option>
                            </select>
                        </div>
                        <div class="flex gap-2">
                            <button type="submit" class="flex-1 bg-teal-600 hover:bg-teal-700 text-white font-bold py-2 px-4 rounded-lg text-sm transition"><i class="fas fa-eye mr-1"></i> Tampilkan</button>
                            <button type="button" onclick="window.print()" class="bg-slate-700 hover:bg-slate-800 text-white font-bold py-2 px-3 rounded-lg text-sm transition" title="Cetak"><i class="fas fa-print"></i></button>
                        </div>
                    </form>
                </div>

                <?php if ($selected_santri): ?>
                    <!-- LEMBAR RAPOR DINIYAH -->
                    <div class="bg-white p-6 sm:p-8 rounded-2xl shadow-sm border border-slate-200 mb-6 rapot-sheet">
                        <div class="text-center border-b-4 border-double border-teal-900 pb-5 mb-6">
                            <h2 class="text-base sm:text-lg font-bold text-teal-800 tracking-wider uppercase">LAPORAN HASIL BELAJAR DINIYAH</h2>
                            <h1 class="text-2xl sm:text-3xl font-black text-teal-950 mt-1">MA'HAD Villa Quran Baron Malang</h1>
                            <p class="text-xs text-slate-500 mt-1">Sistem Administrasi Digital Kepesantrenan (SADIGS 4.0)</p>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs sm:text-sm mb-6 bg-slate-50 p-4 rounded-xl border border-slate-100">
                            <div><span class="text-slate-400 w-28 inline-block font-medium">Nama Santri:</span> <b class="text-slate-900"><?= htmlspecialchars($selected_santri['nama_lengkap']) ?></b></div>
                            <div><span class="text-slate-400 w-28 inline-block font-medium">Kelas / Asrama:</span> <b class="text-slate-900"><?= htmlspecialchars($selected_santri['kelas_sekarang'] ?? '-') ?></b></div>
                            <div><span class="text-slate-400 w-28 inline-block font-medium">Kamar:</span> <b class="text-slate-900"><?= htmlspecialchars($selected_santri['kamar_asrama'] ?? '-') ?></b></div>
                            <div><span class="text-slate-400 w-28 inline-block font-medium">Periode:</span> <b class="text-teal-900"><?= htmlspecialchars($filters['semester']) ?> (<?= htmlspecialchars($filters['tahun_ajaran']) ?>)</b></div>
                        </div>

                        <div class="overflow-x-auto mb-6">
                            <table class="w-full border-collapse border border-slate-300 text-xs sm:text-sm">
                                <thead class="bg-teal-50 text-teal-950">
                                    <tr>
                                        <th class="border border-slate-300 p-2.5 text-center w-12">No</th>
                                        <th class="border border-slate-300 p-2.5 text-left">Mata Pelajaran Diniyah</th>
                                        <th class="border border-slate-300 p-2.5 text-center w-24">KKM</th>
                                        <th class="border border-slate-300 p-2.5 text-center w-24">Nilai Akhir</th>
                                        <th class="border border-slate-300 p-2.5 text-center w-32">Predikat</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($nilai_diniyah)): ?>
                                        <?php $no = 1; foreach ($nilai_diniyah as $n):
                                            $val = (float)$n['nilai'];
                                            $pred = ($val >= 90) ? 'Mumtaz (A)' : (($val >= 80) ? 'Jayid Jiddan (B)' : (($val >= 70) ? 'Jayid (C)' : 'Maqbul (D)'));
                                        ?>
                                            <tr class="hover:bg-slate-50">
                                                <td class="border border-slate-300 p-2.5 text-center font-bold text-slate-500"><?= $no++ ?></td>
                                                <td class="border border-slate-300 p-2.5 font-bold text-slate-900"><?= htmlspecialchars($n['nama_mapel']) ?></td>
                                                <td class="border border-slate-300 p-2.5 text-center text-slate-600 font-semibold">70</td>
                                                <td class="border border-slate-300 p-2.5 text-center font-black text-teal-800 text-base"><?= $n['nilai'] ?></td>
                                                <td class="border border-slate-300 p-2.5 text-center font-bold text-xs"><?= $pred ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="5" class="border border-slate-300 p-6 text-center text-slate-400 italic">Belum ada nilai Ujian Akhir Semester (UAS) kategori Diniyah untuk santri & periode ini.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                                <?php if (!empty($nilai_diniyah)): ?>
                                <tfoot class="bg-slate-100 font-bold">
                                    <tr>
                                        <td colspan="3" class="border border-slate-300 p-2.5 text-right font-extrabold uppercase text-xs">Total Nilai</td>
                                        <td class="border border-slate-300 p-2.5 text-center font-black text-slate-900"><?= $summary['jumlah'] ?></td>
                                        <td class="border border-slate-300 p-2.5"></td>
                                    </tr>
                                    <tr>
                                        <td colspan="3" class="border border-slate-300 p-2.5 text-right font-extrabold uppercase text-xs text-teal-900">Rata-rata Nilai</td>
                                        <td class="border border-slate-300 p-2.5 text-center font-black text-teal-700 text-base"><?= $summary['rata'] ?></td>
                                        <td class="border border-slate-300 p-2.5 text-center text-xs">
                                            <?= ($summary['rata'] >= 85) ? '<span class="text-emerald-700 font-bold">Sangat Baik</span>' : '<span class="text-teal-700 font-bold">Baik</span>' ?>
                                        </td>
                                    </tr>
                                </tfoot>
                                <?php endif; ?>
                            </table>
                        </div>

                        <?php if ($catatan_row): ?>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6 text-xs">
                            <div class="bg-slate-50 p-3 rounded-xl border border-slate-200">
                                <div class="font-bold text-slate-700 mb-1">Ketidakhadiran</div>
                                <div>Sakit: <b><?= (int)$catatan_row['sakit'] ?></b> hari | Izin: <b><?= (int)$catatan_row['izin'] ?></b> hari | Alpa: <b><?= (int)$catatan_row['alpa'] ?></b> hari</div>
                            </div>
                            <div class="sm:col-span-2 bg-slate-50 p-3 rounded-xl border border-slate-200">
                                <div class="font-bold text-slate-700 mb-1">Catatan Ustadz Pembina</div>
                                <div class="italic text-slate-600"><?= nl2br(htmlspecialchars($catatan_row['catatan_pembina'] ?? '-')) ?></div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="mt-8 pt-4 border-t border-slate-200 text-xs text-slate-500 flex justify-between items-end">
                            <div>
                                <p class="italic">Dokumen ini diterbitkan resmi melalui Sistem SADIGS Ma'had Villa Quran.</p>
                            </div>
                            <div class="text-center font-bold text-slate-800">
                                <p>Malang, <?= !empty($catatan_row['tanggal_cetak']) ? date('d F Y', strtotime($catatan_row['tanggal_cetak'])) : date('d F Y') ?></p>
                                <p class="mt-1 font-semibold text-slate-500">Mudir / Pembina Diniyah,</p>
                                <div class="h-16"></div>
                                <p class="underline font-black">( <?= htmlspecialchars(!empty($catatan_row['nama_pembina']) ? $catatan_row['nama_pembina'] : 'Ustadz Pembina Diniyah') ?> )</p>
                            </div>
                        </div>
                    </div>

                    <!-- FORM CATATAN PEMBINA -->
                    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 no-print">
                        <h3 class="font-bold text-gray-800 mb-4 border-b pb-2"><i class="fas fa-pen-to-square text-teal-600 mr-2"></i>Kelengkapan Rapor Diniyah (Catatan & Kehadiran)</h3>
                        <form method="POST" class="space-y-4">
                            <input type="hidden" name="simpan_catatan_diniyah" value="1">
                            <input type="hidden" name="santri_id" value="<?= $selected_santri['id'] ?>">
                            <input type="hidden" name="kelas" value="<?= htmlspecialchars($filters['kelas']) ?>">
                            <input type="hidden" name="tahun_ajaran" value="<?= htmlspecialchars($filters['tahun_ajaran']) ?>">
                            <input type="hidden" name="semester" value="<?= htmlspecialchars($filters['semester']) ?>">
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                <div><label class="block text-xs font-bold text-gray-600 mb-1">Sakit (hari)</label><input type="number" name="sakit" min="0" value="<?= (int)($catatan_row['sakit'] ?? 0) ?>" class="w-full px-3 py-2 border rounded-lg text-sm"></div>
                                <div><label class="block text-xs font-bold text-gray-600 mb-1">Izin (hari)</label><input type="number" name="izin" min="0" value="<?= (int)($catatan_row['izin'] ?? 0) ?>" class="w-full px-3 py-2 border rounded-lg text-sm"></div>
                                <div><label class="block text-xs font-bold text-gray-600 mb-1">Alpa (hari)</label><input type="number" name="alpa" min="0" value="<?= (int)($catatan_row['alpa'] ?? 0) ?>" class="w-full px-3 py-2 border rounded-lg text-sm"></div>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div><label class="block text-xs font-bold text-gray-600 mb-1">Nama Pembina / Penandatangan</label><input type="text" name="nama_pembina" value="<?= htmlspecialchars($catatan_row['nama_pembina'] ?? ($_SESSION['ustadz_nama'] ?? 'Ustadz Pembina Diniyah')) ?>" class="w-full px-3 py-2 border rounded-lg text-sm"></div>
                                <div><label class="block text-xs font-bold text-gray-600 mb-1">Tanggal Cetak Rapor</label><input type="date" name="tanggal_cetak" value="<?= htmlspecialchars($catatan_row['tanggal_cetak'] ?? date('Y-m-d')) ?>" class="w-full px-3 py-2 border rounded-lg text-sm"></div>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-600 mb-1">Catatan Ustadz Pembina Diniyah</label>
                                <textarea name="catatan_pembina" rows="3" class="w-full px-3 py-2 border rounded-lg text-sm" placeholder="Tuliskan catatan motivasi, adab, atau perkembangan diniyah santri..."><?= htmlspecialchars($catatan_row['catatan_pembina'] ?? '') ?></textarea>
                            </div>
                            <div class="text-right">
                                <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white font-bold py-2.5 px-6 rounded-lg shadow-sm transition text-sm"><i class="fas fa-save mr-1"></i> Simpan Catatan Rapor</button>
                            </div>
                        </form>
                    </div>
                <?php else: ?>
                    <div class="bg-white p-12 rounded-xl border text-center text-gray-500">
                        <i class="fas fa-users-slash text-4xl text-gray-300 mb-3"></i>
                        <p class="font-semibold">Tidak ada data santri aktif untuk kelas / akses Anda.</p>
                    </div>
                <?php endif; ?>
            </div>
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
