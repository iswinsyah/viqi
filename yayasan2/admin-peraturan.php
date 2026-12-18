<?php
session_start();
require_once __DIR__ . '/../koneksi.php';

// 1. Buat Tabel Otomatis jika belum ada
$conn->query("CREATE TABLE IF NOT EXISTS peraturan_pegawai (
    id INT AUTO_INCREMENT PRIMARY KEY,
    jabatan VARCHAR(255) UNIQUE NOT NULL,
    nomor_dokumen VARCHAR(80) NULL,
    tanggal_berlaku DATE NULL,
    versi INT NOT NULL DEFAULT 1,
    konten TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

// Self-healing kolom baru pada peraturan_pegawai
$cols_peraturan = [
    'nomor_dokumen' => "ALTER TABLE peraturan_pegawai ADD COLUMN nomor_dokumen VARCHAR(80) NULL AFTER jabatan",
    'tanggal_berlaku' => "ALTER TABLE peraturan_pegawai ADD COLUMN tanggal_berlaku DATE NULL AFTER nomor_dokumen",
    'versi' => "ALTER TABLE peraturan_pegawai ADD COLUMN versi INT NOT NULL DEFAULT 1 AFTER tanggal_berlaku"
];
foreach ($cols_peraturan as $col_name => $alter_sql) {
    $chk_col = $conn->query("SHOW COLUMNS FROM peraturan_pegawai LIKE '$col_name'");
    if ($chk_col && $chk_col->num_rows === 0) {
        @$conn->query($alter_sql);
    }
}

// Tabel riwayat versi peraturan
$conn->query("CREATE TABLE IF NOT EXISTS peraturan_pegawai_riwayat (
    id INT AUTO_INCREMENT PRIMARY KEY,
    peraturan_id INT NOT NULL,
    jabatan VARCHAR(255) NOT NULL,
    nomor_dokumen VARCHAR(80) NULL,
    tanggal_berlaku DATE NULL,
    versi INT NOT NULL DEFAULT 1,
    konten TEXT,
    archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_peraturan_id (peraturan_id)
)");

// Tabel persetujuan digital (read receipt) pegawai
$conn->query("CREATE TABLE IF NOT EXISTS peraturan_pegawai_persetujuan (
    id INT AUTO_INCREMENT PRIMARY KEY,
    peraturan_id INT NOT NULL,
    ustadz_id INT NOT NULL,
    versi INT NOT NULL DEFAULT 1,
    disetujui_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    UNIQUE KEY uniq_ack (peraturan_id, ustadz_id, versi),
    KEY idx_ustadz (ustadz_id)
)");

// Tabel parameter kebijakan kepegawaian (Cuti, SP, Jam Kerja)
$conn->query("CREATE TABLE IF NOT EXISTS pengaturan_kebijakan_pegawai (
    id INT PRIMARY KEY DEFAULT 1,
    kuota_cuti_tahunan INT NOT NULL DEFAULT 12,
    batas_alpa_sp1 INT NOT NULL DEFAULT 3,
    batas_alpa_sp2 INT NOT NULL DEFAULT 6,
    batas_alpa_sp3 INT NOT NULL DEFAULT 9,
    jam_masuk_standar TIME NOT NULL DEFAULT '07:00:00',
    jam_pulang_standar TIME NOT NULL DEFAULT '13:00:00',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");
$conn->query("INSERT IGNORE INTO pengaturan_kebijakan_pegawai (id, kuota_cuti_tahunan, batas_alpa_sp1, batas_alpa_sp2, batas_alpa_sp3) VALUES (1, 12, 3, 6, 9)");

// Self-healing: Pastikan Aturan Anti-Fake GPS & Integritas Kehadiran terdaftar
// Self-healing: Pastikan Aturan Anti-Fake GPS & Integritas Kehadiran terdaftar dan selalu terbarui
$rule_anti_fake = "<h3>KEBIJAKAN KETAT INTEGRITAS KEHADIRAN & LARANGAN MANIPULASI LOKASI (ANTI-FAKE GPS)</h3>"
    . "<p><b>Pernyataan Ketua Yayasan:</b> Lembaga sama sekali tidak mentolerir ketidakjujuran dan segala bentuk manipulasi data kehadiran (akal-akalan). Seluruh pegawai dan asatidz wajib menjunjung tinggi amanah dan kejujuran.</p>"
    . "<ol>"
    . "<li><b>Kewajiban Kehadiran Fisik:</b> Absensi kehadiran (Masuk, Mengajar, Rapat, dan Pulang) hanya sah apabila dilakukan secara langsung dan fisik di titik lokasi gedung lembaga yang telah ditentukan (Kantor Utama, Asrama Rijal, Asrama Nisa, atau Masjid At Taqwa).</li>"
    . "<li><b>Larangan Keras Manipulasi Lokasi:</b> Dilarang keras menggunakan aplikasi Fake GPS, Mock Location, emulator, VPN spoofing, maupun alat manipulasi perangkat lainnya untuk memalsukan posisi koordinat GPS saat melakukan absensi.</li>"
    . "<li><b>Larangan Titip Absen:</b> Dilarang keras membagikan akun login (username & password) kepada pegawai lain untuk tujuan diabsenkan secara curang tanpa kehadiran fisik yang bersangkutan di lokasi.</li>"
    . "<li><b>Pemantauan Forensik Digital Cerdas:</b> Sistem SADIGS 4.0 dilengkapi algoritma pendeteksi kecurangan (Anti-Fake GPS) yang secara otomatis mendeteksi koordinat statis kembar, anomali sinyal satelit, serta langsung mengirimkan laporan peringatan ke WhatsApp Pengurus Yayasan.</li>"
    . "<li><b>Sanksi Ketat & Tanpa Toleransi (Zero Tolerance):</b>"
    . "<ul>"
    . "<li><b>AKUN LANGSUNG DIMATIKAN SEKETIKA:</b> Setiap pegawai yang terdeteksi melakukan manipulasi absensi (Fake GPS/titip absen), akun sistemnya akan dinonaktifkan/dimatikan secara otomatis saat itu juga dan status kehadiran hari berjalan dibatalkan (Alpa).</li>"
    . "<li><b>PROSEDUR PEMULIHAN AKUN:</b> Akun yang telah dimatikan <u>HANYA DAPAT DIAKTIFKAN KEMBALI</u> setelah pegawai yang bersangkutan <b>menghadap langsung secara tatap muka kepada Ketua Yayasan</b>. Jika permohonan klarifikasi dan komitmen kejujuran diterima oleh Ketua Yayasan, barulah akun akan dipulihkan.</li>"
    . "<li><b>Sanksi Tambahan:</b> Pemotongan tunjangan kehadiran, evaluasi kedisiplinan kerja, dan penerbitan Surat Peringatan (SP) sesuai keputusan Ketua Yayasan.</li>"
    . "</ul></li></ol>";
$esc_rule = $conn->real_escape_string($rule_anti_fake);
$conn->query("INSERT INTO peraturan_pegawai (jabatan, konten) VALUES ('Semua Pegawai & Asatidz (Kebijakan Anti-Fake GPS & Disiplin Lokasi)', '$esc_rule') ON DUPLICATE KEY UPDATE konten = VALUES(konten)");

// Self-healing: Pastikan SOP Khusus Musyrif & Musyrifah Asrama (Split-Shift 03.00-07.00 & 18.30-21.00) terdaftar
$rule_musyrif_asrama = "<h3>SOP DISIPLIN MUSYRIF &amp; MUSYRIFAH ASRAMA (SPLIT-SHIFT &amp; KAWAL IBADAH)</h3>"
    . "<p><b>Ketentuan Khusus Pembina Asrama Putra &amp; Putri:</b> Untuk memastikan ibadah Tahajud, Witir, Shalat Subuh tepat waktu, dan kedisiplinan santri, Musyrif dan Musyrifah Asrama menjalankan pola kerja <b>Split-Shift (6,5 Jam/Hari)</b> dengan pengawalan ketat di waktu kritis.</p>"
    . "<ol>"
    . "<li><b>Jadwal Kerja Split-Shift:</b>"
    . "<ul>"
    . "<li><b>Sesi Pagi (03.00 – 07.00 WIB):</b> Wajib absen bangun pukul <b>03.00</b>, membangunkan seluruh santri, mengawal Tahajud &amp; Witir berjamaah, memastikan Shalat Subuh tepat waktu berjamaah, serta mengawal aktivitas pagi (anti-tidur ba'da Subuh, halaqoh/olahraga, mandi, sarapan) hingga seluruh santri berangkat ke kelas pukul <b>07.00</b>.</li>"
    . "<li><b>Sesi Malam (18.30 – 21.00 WIB):</b> Mengawal Shalat Maghrib, halaqoh/belajar malam, Shalat Isya, pengisian Mutaba'ah santri (20.00–21.00), hingga memastikan lampu padam dan santri tidur pukul <b>21.00</b>.</li>"
    . "</ul></li>"
    . "<li><b>Larangan Tidur Pagi &amp; Jadwal Istirahat (Qailulah):</b> Musyrif &amp; Musyrifah <b>dilarang tidur pada rentang pukul 03.00 – 09.00 WIB</b> agar menjadi teladan bagi santri. Waktu istirahat/tidur siang (<i>qailulah</i>) dialihkan ke rentang <b>10.00 – 14.30 WIB</b> saat santri mengikuti KBM di kelas.</li>"
    . "<li><b>Kewajiban Input Kontrol Real-Time:</b> Musyrif &amp; Musyrifah wajib mengisi Form Kontrol Ibadah Santri secara <i>real-time</i> di tempat (tercatat waktu &amp; koordinat GPS) pada sesi Tahajud/Subuh dan sesi Anti-Tidur Pagi (05.30–06.30).</li>"
    . "<li><b>Aturan Rekonsiliasi Data (Musyrif/ah vs Mutaba'ah Santri):</b>"
    . "<ul>"
    . "<li>Untuk ibadah berjamaah &amp; kontrol asrama (<b>Tahajud/Witir, Shalat Wajib, Tidak Tidur Ba'da Subuh</b>), <b>Data Real-Time Musyrif/ah</b> menjadi acuan utama (<i>Source of Truth</i>). Jika terjadi selisih dengan isian malam santri, status ditandai <i>Perlu Tabayyun</i> dan data Musyrif/ah yang dikuatkan kecuali ada klarifikasi sah dalam 1x24 jam.</li>"
    . "<li>Untuk ibadah sunnah individual (misal Shalat Dhuha/Rawatib di asrama atau Puasa Sunnah), data santri diterima dengan hak veto Musyrif/ah apabila ditemukan fakta sebaliknya di lapangan (serta penyesuaian udzur syar'i bagi santri putri).</li>"
    . "</ul></li></ol>";
$esc_musyrif_asrama = $conn->real_escape_string($rule_musyrif_asrama);
$jabatan_musyrif_asrama = 'Musyrif & Musyrifah Asrama (Split-Shift 03.00-07.00 & 18.30-21.00, Disiplin Tahajud & Anti-Tidur Pagi)';
$conn->query("UPDATE peraturan_pegawai SET jabatan = '$jabatan_musyrif_asrama', konten = '$esc_musyrif_asrama' WHERE jabatan = 'Musyrif Asrama Putra (Split-Shift 03.00-07.00 & 18.30-21.00, Disiplin Tahajud & Anti-Tidur Pagi)'");
$conn->query("INSERT IGNORE INTO peraturan_pegawai (jabatan, nomor_dokumen, tanggal_berlaku, versi, konten) VALUES ('$jabatan_musyrif_asrama', 'SOP/ASRAMA/2026/001', CURRENT_DATE(), 1, '$esc_musyrif_asrama')");

// 2. Proses Simpan ke Database (Dengan Versioning & Arsip Riwayat)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['simpan_peraturan'])) {
    $jabatan_raw = trim($_POST['jabatan'] ?? '');
    $jabatan = $conn->real_escape_string($jabatan_raw);
    $konten = $conn->real_escape_string($_POST['konten'] ?? '');
    $nomor_dokumen_raw = trim($_POST['nomor_dokumen'] ?? '');
    $nomor_dokumen = $nomor_dokumen_raw !== '' ? "'" . $conn->real_escape_string($nomor_dokumen_raw) . "'" : "NULL";
    $tanggal_berlaku_raw = trim($_POST['tanggal_berlaku'] ?? '');
    $tanggal_berlaku = $tanggal_berlaku_raw !== '' ? "'" . $conn->real_escape_string($tanggal_berlaku_raw) . "'" : "'" . date('Y-m-d') . "'";

    // Cek apakah peraturan untuk jabatan ini sudah ada
    $res_exist = $conn->query("SELECT id, jabatan, nomor_dokumen, tanggal_berlaku, versi, konten FROM peraturan_pegawai WHERE jabatan = '$jabatan' LIMIT 1");
    if ($res_exist && $res_exist->num_rows > 0) {
        $old = $res_exist->fetch_assoc();
        $old_id = (int)$old['id'];
        $old_versi = (int)($old['versi'] ?? 1);
        $new_versi = $old_versi + 1;

        // Arsipkan versi lama ke tabel riwayat
        $old_jab = $conn->real_escape_string($old['jabatan']);
        $old_no = !empty($old['nomor_dokumen']) ? "'" . $conn->real_escape_string($old['nomor_dokumen']) . "'" : "NULL";
        $old_tgl = !empty($old['tanggal_berlaku']) ? "'" . $conn->real_escape_string($old['tanggal_berlaku']) . "'" : "NULL";
        $old_konten = $conn->real_escape_string($old['konten'] ?? '');
        $conn->query("INSERT INTO peraturan_pegawai_riwayat (peraturan_id, jabatan, nomor_dokumen, tanggal_berlaku, versi, konten) VALUES ($old_id, '$old_jab', $old_no, $old_tgl, $old_versi, '$old_konten')");

        $sql = "UPDATE peraturan_pegawai SET nomor_dokumen = $nomor_dokumen, tanggal_berlaku = $tanggal_berlaku, versi = $new_versi, konten = '$konten' WHERE id = $old_id";
        if ($conn->query($sql) === TRUE) {
            $pesan_sukses = "SOP & Peraturan untuk jabatan <b>" . htmlspecialchars($jabatan_raw) . "</b> diperbarui ke <b>Versi $new_versi</b> (versi sebelumnya diarsipkan & pegawai akan diminta menyetujui ulang).";
        } else {
            $pesan_error = "Gagal menyimpan peraturan: " . $conn->error;
        }
    } else {
        $sql = "INSERT INTO peraturan_pegawai (jabatan, nomor_dokumen, tanggal_berlaku, versi, konten) VALUES ('$jabatan', $nomor_dokumen, $tanggal_berlaku, 1, '$konten')";
        if ($conn->query($sql) === TRUE) {
            $pesan_sukses = "SOP & Peraturan untuk jabatan <b>" . htmlspecialchars($jabatan_raw) . "</b> (Versi 1) berhasil disahkan dan disimpan!";
        } else {
            $pesan_error = "Gagal menyimpan peraturan: " . $conn->error;
        }
    }
}

// 2b. Proses Simpan Parameter Kebijakan (Cuti & SP)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['simpan_kebijakan'])) {
    $kuota_cuti = max(0, (int)($_POST['kuota_cuti_tahunan'] ?? 12));
    $batas_sp1 = max(1, (int)($_POST['batas_alpa_sp1'] ?? 3));
    $batas_sp2 = max($batas_sp1 + 1, (int)($_POST['batas_alpa_sp2'] ?? 6));
    $batas_sp3 = max($batas_sp2 + 1, (int)($_POST['batas_alpa_sp3'] ?? 9));
    $jam_masuk = $conn->real_escape_string($_POST['jam_masuk_standar'] ?? '07:00:00');
    $jam_pulang = $conn->real_escape_string($_POST['jam_pulang_standar'] ?? '13:00:00');

    $sql_keb = "INSERT INTO pengaturan_kebijakan_pegawai (id, kuota_cuti_tahunan, batas_alpa_sp1, batas_alpa_sp2, batas_alpa_sp3, jam_masuk_standar, jam_pulang_standar)
                VALUES (1, $kuota_cuti, $batas_sp1, $batas_sp2, $batas_sp3, '$jam_masuk', '$jam_pulang')
                ON DUPLICATE KEY UPDATE
                    kuota_cuti_tahunan = VALUES(kuota_cuti_tahunan),
                    batas_alpa_sp1 = VALUES(batas_alpa_sp1),
                    batas_alpa_sp2 = VALUES(batas_alpa_sp2),
                    batas_alpa_sp3 = VALUES(batas_alpa_sp3),
                    jam_masuk_standar = VALUES(jam_masuk_standar),
                    jam_pulang_standar = VALUES(jam_pulang_standar)";
    if ($conn->query($sql_keb) === TRUE) {
        $pesan_sukses = "Parameter kebijakan kepegawaian (Kuota Cuti, Batas SP, & Jam Kerja Standar) berhasil diperbarui!";
    } else {
        $pesan_error = "Gagal menyimpan parameter kebijakan: " . $conn->error;
    }
}

// 3. Proses Hapus Peraturan
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['hapus_peraturan'])) {
    $jabatan = $conn->real_escape_string($_POST['jabatan']);
    $sql = "DELETE FROM peraturan_pegawai WHERE jabatan = '$jabatan'";
    if ($conn->query($sql) === TRUE) {
        $pesan_sukses = "Peraturan untuk jabatan <b>$jabatan</b> berhasil dihapus.";
    } else {
        $pesan_error = "Gagal menghapus peraturan: " . $conn->error;
    }
}

// Ambil parameter kebijakan
$res_keb = $conn->query("SELECT * FROM pengaturan_kebijakan_pegawai WHERE id = 1 LIMIT 1");
$kebijakan = ($res_keb && $res_keb->num_rows > 0) ? $res_keb->fetch_assoc() : [
    'kuota_cuti_tahunan' => 12,
    'batas_alpa_sp1' => 3,
    'batas_alpa_sp2' => 6,
    'batas_alpa_sp3' => 9,
    'jam_masuk_standar' => '07:00:00',
    'jam_pulang_standar' => '13:00:00'
];

// Ambil daftar pegawai aktif untuk rekap persetujuan
$pegawai_aktif = [];
$res_peg = $conn->query("SELECT id, nama, role FROM akun_ustadz WHERE (is_active = 1 OR is_active IS NULL) AND COALESCE(status_pegawai, '') != 'Nonaktif' ORDER BY nama ASC");
if ($res_peg) {
    while ($rp = $res_peg->fetch_assoc()) {
        $pegawai_aktif[] = $rp;
    }
}
$total_pegawai_aktif = count($pegawai_aktif);

// Ambil data peraturan yang sudah ada untuk dropdown & list
$saved_rules = [];
$saved_meta = [];
$all_peraturan = [];
$history_by_peraturan = [];
$acks_by_peraturan = [];

$res = $conn->query("SELECT id, jabatan, nomor_dokumen, tanggal_berlaku, versi, konten, updated_at FROM peraturan_pegawai ORDER BY jabatan ASC");
if ($res) {
    while($row = $res->fetch_assoc()) {
        $pid = (int)$row['id'];
        $pver = (int)($row['versi'] ?? 1);
        $saved_rules[$row['jabatan']] = $row['konten'];
        $saved_meta[$row['jabatan']] = [
            'id' => $pid,
            'nomor_dokumen' => $row['nomor_dokumen'] ?? '',
            'tanggal_berlaku' => $row['tanggal_berlaku'] ?? '',
            'versi' => $pver
        ];
        $all_peraturan[] = $row;

        // Ambil riwayat versi
        $history_by_peraturan[$pid] = [];
        $res_h = $conn->query("SELECT id, nomor_dokumen, tanggal_berlaku, versi, konten, archived_at FROM peraturan_pegawai_riwayat WHERE peraturan_id = $pid ORDER BY versi DESC");
        if ($res_h) {
            while ($rh = $res_h->fetch_assoc()) {
                $history_by_peraturan[$pid][] = $rh;
            }
        }

        // Ambil persetujuan versi aktif
        $acks_by_peraturan[$pid] = [];
        $res_a = $conn->query("SELECT p.ustadz_id, p.disetujui_pada, u.nama, u.role FROM peraturan_pegawai_persetujuan p JOIN akun_ustadz u ON p.ustadz_id = u.id WHERE p.peraturan_id = $pid AND p.versi = $pver ORDER BY p.disetujui_pada DESC");
        if ($res_a) {
            while ($ra = $res_a->fetch_assoc()) {
                $acks_by_peraturan[$pid][(int)$ra['ustadz_id']] = $ra;
            }
        }
    }
}

$active_menu = 'admin_peraturan';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SOP & Peraturan Pegawai | Ruang Yayasan</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <!-- Library Markdown -->
    <script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.9.3/html2pdf.bundle.min.js"></script>
    <style>
        .markdown-body h1, .markdown-body h2 { font-size: 1.5rem; font-weight: bold; color: #1e3a8a; margin-top: 1.5rem; margin-bottom: 0.5rem; border-bottom: 1px solid #e2e8f0; padding-bottom: 0.5rem; }
        .markdown-body h3 { font-size: 1.25rem; font-weight: bold; color: #1e40af; margin-top: 1rem; margin-bottom: 0.5rem; }
        .markdown-body p { margin-bottom: 1rem; line-height: 1.6; color: #334155; text-align: justify; }
        .markdown-body ul { list-style-type: disc; margin-left: 1.5rem; margin-bottom: 1rem; color: #334155; }
        .markdown-body ol { list-style-type: decimal; margin-left: 1.5rem; margin-bottom: 1rem; color: #334155; }
        .markdown-body table { width: 100%; border-collapse: collapse; margin-top: 1rem; margin-bottom: 1.5rem; }
        .markdown-body th, .markdown-body td { border: 1px solid #cbd5e1; padding: 0.75rem; text-align: left; }
        .markdown-body th { background-color: #f1f5f9; }
        .markdown-body strong { color: #0f172a; }
        .markdown-body img { max-width: 100%; border-radius: 0.75rem; margin-top: 1rem; }
        .markdown-body pre { background: #0f172a; color: #f8fafc; padding: 1rem; border-radius: 0.75rem; overflow-x: auto; margin: 1rem 0; }
        .markdown-body code { background: #e2e8f0; color: #0f172a; padding: 0.18rem 0.4rem; border-radius: 0.4rem; }
        .markdown-body blockquote { border-left: 4px solid #93c5fd; padding-left: 1rem; color: #334155; background: #eff6ff; margin: 1rem 0; }
        .markdown-body ul, .markdown-body ol { padding-left: 1.5rem; }
        .tab-btn.active { background: #eff6ff; }
        .tab-btn { transition: background-color 0.2s ease, color 0.2s ease; }
        #view-mode { min-height: 420px; }
        #edit-mode { min-height: 420px; }
    </style>
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">

    <?php include 'sidebar.php'; ?>

    <div class="flex-1 flex flex-col h-screen overflow-hidden relative w-full">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-6 z-10">
            <div class="flex items-center">
                <a href="../admin.php" class="text-gray-500 hover:text-blue-600 mr-4" title="Kembali"><i class="fas fa-arrow-left text-xl"></i></a>
                <h2 class="font-bold text-gray-800">Ruang Yayasan | SOP & Peraturan</h2>
            </div>
            <div class="h-8 w-8 rounded-full bg-blue-800 flex items-center justify-center text-white font-bold shadow-sm"><i class="fas fa-building"></i></div>
        </header>

        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-gray-50 p-6">
            <div class="mb-6">
                <h1 class="text-2xl font-bold text-gray-900"><i class="fas fa-gavel text-blue-800 mr-2"></i>SOP & Tata Tertib Pegawai</h1>
                <p class="text-gray-500 mt-1">Buat, revisi, dan cetak peraturan standar operasional untuk setiap jabatan menggunakan AI.</p>
            </div>

            <?php if(isset($pesan_sukses)): ?>
                <div class="bg-emerald-100 text-emerald-800 px-4 py-3 rounded-lg mb-6 shadow-sm border border-emerald-200 flex items-center"><i class="fas fa-check-circle mr-2 text-xl"></i> <div><?= $pesan_sukses ?></div></div>
            <?php endif; ?>
            <?php if(isset($pesan_error)): ?>
                <div class="bg-rose-100 text-rose-800 px-4 py-3 rounded-lg mb-6 shadow-sm border border-rose-200 flex items-center"><i class="fas fa-exclamation-triangle mr-2 text-xl"></i> <div><?= $pesan_error ?></div></div>
            <?php endif; ?>
            <!-- TAB NAVIGASI -->
            <div class="mb-6 flex flex-wrap gap-2 border-b border-gray-300">
                <button data-tab="tab-generate" onclick="switchTab('tab-generate', event)" class="tab-btn active px-6 py-3 border-b-2 border-blue-800 text-blue-800 font-bold focus:outline-none"><i class="fas fa-wand-magic-sparkles mr-2"></i> Generate</button>
                <button data-tab="tab-daftar" onclick="switchTab('tab-daftar', event)" class="tab-btn px-6 py-3 border-b-2 border-transparent text-gray-600 hover:text-gray-900 font-bold focus:outline-none"><i class="fas fa-list mr-2"></i> Daftar Tersimpan (<?= count($all_peraturan) ?>)</button>
                <button data-tab="tab-kebijakan" onclick="switchTab('tab-kebijakan', event)" class="tab-btn px-6 py-3 border-b-2 border-transparent text-gray-600 hover:text-gray-900 font-bold focus:outline-none"><i class="fas fa-sliders-h mr-2"></i> Parameter Cuti & SP</button>
            </div>

            <!-- TAB: GENERATE -->
            <div id="tab-generate" class="tab-content block">
                <div class="grid grid-cols-1 xl:grid-cols-[1fr_1.4fr] gap-6">
                    <div class="space-y-6">
                        <!-- KOTAK KENDALI GENERATOR -->
                        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 space-y-4">
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
                                <div class="md:col-span-2">
                                    <label class="block text-sm font-bold text-gray-700 mb-2">Pilih Jabatan / Peran</label>
                                    <input type="text" id="jabatan_input" list="daftar_jabatan" class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500" placeholder="Ketik atau pilih jabatan (Contoh: Kepala Asrama, Musyrif, Guru Umum...)">
                                    <datalist id="daftar_jabatan">
                                        <option value="Kepala Sekolah">
                                        <option value="Kepala Asrama (Mudir)">
                                        <option value="Ustadz / Guru Pengampu">
                                        <option value="Musyrif Asrama">
                                        <option value="Staf Administrasi & Keuangan">
                                        <option value="Staf Dapur & Gizi">
                                        <option value="Petugas Kebersihan (Cleaning Service)">
                                        <option value="Satpam / Security">
                                    </datalist>
                                </div>
                                <div>
                                    <button onclick="generateAI()" id="btn-generate" class="w-full bg-blue-800 hover:bg-blue-900 text-white font-bold py-3 px-6 rounded-lg transition shadow-md flex items-center justify-center">
                                        <i class="fas fa-robot mr-2"></i> Rumuskan dengan AI
                                    </button>
                                </div>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3 border-t border-gray-100">
                                <div>
                                    <label class="block text-xs font-bold text-gray-600 mb-1">Nomor Dokumen / SK (Opsional)</label>
                                    <input type="text" id="nomor_dokumen_input" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500" placeholder="Contoh: SOP/HRD/2026/001">
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-gray-600 mb-1">Tanggal Berlaku</label>
                                    <input type="date" id="tanggal_berlaku_input" value="<?= date('Y-m-d') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="space-y-6">
                        <!-- DOKUMEN HASIL -->
                        <div class="bg-white rounded-xl shadow-lg border border-gray-200 flex flex-col min-h-[600px]">
                            <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 flex flex-col sm:flex-row justify-between items-center gap-4">
                                <h3 class="font-bold text-gray-800"><i class="fas fa-file-contract mr-2 text-blue-800"></i> Dokumen Peraturan</h3>
                                <div id="action-buttons" class="flex flex-wrap gap-2 opacity-40 pointer-events-none">
                                    <button type="button" onclick="toggleEdit()" id="btn-edit" disabled class="bg-amber-100 text-amber-800 hover:bg-amber-200 border border-amber-300 px-3 py-2 rounded-lg text-sm font-bold transition shadow-sm"><i class="fas fa-edit mr-1"></i> Edit Teks</button>
                                    <button type="button" onclick="copyDoc()" id="btn-copy" disabled class="bg-gray-100 text-gray-800 hover:bg-gray-200 border border-gray-300 px-3 py-2 rounded-lg text-sm font-bold transition shadow-sm"><i class="fas fa-copy mr-1"></i> Salin</button>
                                    <button type="button" onclick="printDoc()" id="btn-print" disabled class="bg-indigo-100 text-indigo-800 hover:bg-indigo-200 border border-indigo-300 px-3 py-2 rounded-lg text-sm font-bold transition shadow-sm"><i class="fas fa-file-pdf mr-1"></i> Cetak PDF</button>
                                    <button type="button" onclick="downloadPDF()" id="btn-download" disabled class="bg-sky-100 text-sky-800 hover:bg-sky-200 border border-sky-300 px-3 py-2 rounded-lg text-sm font-bold transition shadow-sm"><i class="fas fa-download mr-1"></i> Download PDF</button>
                                    <button type="button" onclick="resetDoc()" id="btn-reset" disabled class="bg-white text-gray-800 hover:bg-gray-100 border border-gray-300 px-3 py-2 rounded-lg text-sm font-bold transition shadow-sm"><i class="fas fa-undo mr-1"></i> Reset</button>
                                    <form action="" method="POST" class="inline">
                                        <input type="hidden" name="simpan_peraturan" value="1">
                                        <input type="hidden" name="jabatan" id="form_jabatan_input">
                                        <input type="hidden" name="nomor_dokumen" id="form_nomor_dokumen_input">
                                        <input type="hidden" name="tanggal_berlaku" id="form_tanggal_berlaku_input">
                                        <textarea name="konten" id="form_konten_input" class="hidden"></textarea>
                                        <button type="submit" id="btn-save" disabled onclick="return sinkronisasiForm()" class="bg-emerald-600 text-white hover:bg-emerald-700 px-4 py-2 rounded-lg text-sm font-bold transition shadow-md"><i class="fas fa-save mr-1"></i> Save (Sahkan)</button>
                                    </form>
                                </div>
                            </div>

                            <div class="p-8 flex-1 relative bg-white rounded-b-xl overflow-y-auto">
                                <!-- State Idle -->
                                <div id="state-idle" class="flex flex-col items-center justify-center h-full text-gray-400 py-20 text-center">
                                    <i class="fas fa-file-signature text-7xl mb-4 opacity-30 text-blue-800"></i>
                                    <p class="text-lg">Ketik jabatan dan klik tombol "Rumuskan dengan AI"</p>
                                    <p class="text-sm mt-2">AI akan menyusun aturan jam kerja, cuti, larangan, hingga sanksi secara otomatis.</p>
                                </div>
                                
                                <!-- State Loading -->
                                <div id="state-loading" class="hidden flex flex-col items-center justify-center h-full text-blue-800 py-20 text-center">
                                    <i class="fas fa-spinner fa-spin text-5xl mb-4"></i>
                                    <p class="font-bold text-lg animate-pulse">Menulis SOP & Tata Tertib Berdasarkan Hukum Ketenagakerjaan & Syariat...</p>
                                </div>

                                <!-- View Mode (Markdown Rendered) -->
                                <div id="view-mode" class="hidden markdown-body max-w-4xl mx-auto"></div>

                                <!-- Edit Mode (Raw Textarea) -->
                                <textarea id="edit-mode" class="hidden w-full h-[600px] p-4 border border-gray-300 rounded-lg font-mono text-sm focus:ring-blue-500 focus:border-blue-500" placeholder="Edit markdown di sini..."></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div><!-- end tab-generate -->

            <!-- TAB: DAFTAR TERSIMPAN -->
            <div id="tab-daftar" class="tab-content hidden">
                <div class="space-y-4 mb-6 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <h3 class="text-xl font-bold text-gray-800"><i class="fas fa-database text-blue-800 mr-2"></i> Peraturan Tersimpan</h3>
                            <p class="text-sm text-gray-500 mt-1">Kelola aturan yang sudah disimpan dan buka kembali peraturan untuk dievaluasi atau dicetak.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="inline-flex items-center rounded-full bg-blue-50 text-blue-700 px-3 py-1 text-sm font-semibold">Total: <?= count($all_peraturan) ?> peraturan</span>
                            <a href="?export_all=zip" class="inline-flex items-center bg-purple-600 hover:bg-purple-700 text-white font-bold py-2 px-4 rounded-lg transition"><i class="fas fa-download mr-2"></i> Export Semua (ZIP)</a>
                        </div>
                    </div>
                </div>

                <?php if (count($all_peraturan) > 0): ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
                        <?php foreach ($all_peraturan as $p):
                            $pid = (int)$p['id'];
                            $pver = (int)($p['versi'] ?? 1);
                            $ack_count = count($acks_by_peraturan[$pid] ?? []);
                            $hist_count = count($history_by_peraturan[$pid] ?? []);
                        ?>
                            <div class="group relative overflow-hidden rounded-3xl border border-gray-200 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-lg flex flex-col justify-between">
                                <div>
                                    <div class="flex items-start justify-between gap-2 mb-2">
                                        <h4 class="font-semibold text-gray-900 text-lg leading-snug"><?= htmlspecialchars($p['jabatan']) ?></h4>
                                        <span class="inline-flex items-center rounded-full bg-indigo-50 text-indigo-700 border border-indigo-200 px-2.5 py-0.5 text-xs font-bold flex-shrink-0">v<?= $pver ?></span>
                                    </div>
                                    <div class="flex flex-wrap gap-2 text-[11px] text-gray-500 mb-3">
                                        <?php if (!empty($p['nomor_dokumen'])): ?>
                                            <span class="bg-gray-100 px-2 py-0.5 rounded font-mono"><?= htmlspecialchars($p['nomor_dokumen']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($p['tanggal_berlaku'])): ?>
                                            <span><i class="fas fa-calendar-check mr-1"></i>Berlaku: <?= date('d-m-Y', strtotime($p['tanggal_berlaku'])) ?></span>
                                        <?php endif; ?>
                                        <span><i class="fas fa-clock mr-1"></i>Update: <?= date('d-m-Y H:i', strtotime($p['updated_at'])) ?></span>
                                    </div>
                                    <div class="mb-3 flex flex-wrap items-center gap-2">
                                        <span class="inline-flex items-center rounded-full <?= $ack_count > 0 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200' ?> border px-2.5 py-0.5 text-xs font-semibold">
                                            <i class="fas fa-user-check mr-1"></i> <?= $ack_count ?> / <?= $total_pegawai_aktif ?> Pegawai Setuju (v<?= $pver ?>)
                                        </span>
                                        <?php if ($hist_count > 0): ?>
                                            <span class="inline-flex items-center rounded-full bg-slate-100 text-slate-700 px-2.5 py-0.5 text-xs font-semibold">
                                                <i class="fas fa-history mr-1"></i> <?= $hist_count ?> Riwayat
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <p class="text-sm text-gray-600 leading-7 mb-5 max-h-[100px] overflow-hidden"><?= htmlspecialchars(substr(strip_tags($p['konten']), 0, 160)) ?>...</p>
                                </div>
                                <div class="space-y-2">
                                    <div class="grid grid-cols-2 gap-2">
                                        <button type="button" onclick="bukaModalPersetujuan(<?= $pid ?>)" class="bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold py-2 px-3 rounded-lg text-xs transition"><i class="fas fa-users-cog mr-1"></i> Rekap Setuju</button>
                                        <button type="button" onclick="bukaModalRiwayat(<?= $pid ?>)" class="bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-200 font-bold py-2 px-3 rounded-lg text-xs transition"><i class="fas fa-history mr-1"></i> Riwayat (<?= $hist_count ?>)</button>
                                    </div>
                                    <div class="flex flex-col gap-2 sm:flex-row">
                                        <button onclick="loadPeraturan('<?= addslashes($p['jabatan']) ?>')" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-2 rounded-lg text-sm transition"> <i class="fas fa-eye mr-2"></i> Lihat / Edit</button>
                                        <form method="POST" class="w-full" onsubmit="return confirm('Yakin hapus peraturan ini?');">
                                            <input type="hidden" name="hapus_peraturan" value="1">
                                            <input type="hidden" name="jabatan" value="<?= htmlspecialchars($p['jabatan']) ?>">
                                            <button type="submit" class="w-full bg-red-600 hover:bg-red-700 text-white font-bold py-2 rounded-lg text-sm transition"><i class="fas fa-trash mr-2"></i> Hapus</button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="bg-gray-100 text-gray-600 px-6 py-12 rounded-xl text-center border border-dashed border-gray-300">
                        <i class="fas fa-inbox text-5xl mb-4 opacity-40"></i>
                        <p class="text-lg font-semibold">Tidak ada peraturan tersimpan.</p>
                        <p class="text-sm mt-2">Generate dan simpan peraturan dari tab Generate untuk melihat daftar peraturan di sini.</p>
                    </div>
                <?php endif; ?>
            </div><!-- end tab-daftar -->

            <!-- TAB: PARAMETER KEBIJAKAN (CUTI & SP) -->
            <div id="tab-kebijakan" class="tab-content hidden">
                <div class="max-w-3xl bg-white rounded-2xl border border-gray-200 shadow-sm p-6">
                    <h3 class="text-xl font-bold text-gray-800 mb-1"><i class="fas fa-sliders-h text-blue-800 mr-2"></i> Parameter Kebijakan Kepegawaian</h3>
                    <p class="text-sm text-gray-500 mb-6">Angka di bawah ini terhubung langsung ke perhitungan sisa cuti pegawai dan ambang batas SP otomatis pada AI Agent HRD.</p>
                    <form method="POST" class="space-y-5">
                        <input type="hidden" name="simpan_kebijakan" value="1">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Kuota Cuti Tahunan (Hari / Tahun)</label>
                                <input type="number" name="kuota_cuti_tahunan" min="0" max="60" value="<?= (int)$kebijakan['kuota_cuti_tahunan'] ?>" class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500">
                                <p class="text-xs text-gray-400 mt-1">Default: 12 hari per tahun.</p>
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Batas Alpa Terbit SP-1 (Hari / Semester)</label>
                                <input type="number" name="batas_alpa_sp1" min="1" max="30" value="<?= (int)$kebijakan['batas_alpa_sp1'] ?>" class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500">
                                <p class="text-xs text-gray-400 mt-1">Dipakai oleh AI Agent HRD untuk auto-SP-1.</p>
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Batas Alpa SP-2 (Hari / Semester)</label>
                                <input type="number" name="batas_alpa_sp2" min="2" max="60" value="<?= (int)$kebijakan['batas_alpa_sp2'] ?>" class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500">
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Batas Alpa SP-3 (Hari / Semester)</label>
                                <input type="number" name="batas_alpa_sp3" min="3" max="90" value="<?= (int)$kebijakan['batas_alpa_sp3'] ?>" class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500">
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Jam Masuk Standar</label>
                                <input type="time" name="jam_masuk_standar" value="<?= htmlspecialchars(substr($kebijakan['jam_masuk_standar'], 0, 5)) ?>" class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500">
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Jam Pulang Standar</label>
                                <input type="time" name="jam_pulang_standar" value="<?= htmlspecialchars(substr($kebijakan['jam_pulang_standar'], 0, 5)) ?>" class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-blue-500 focus:border-blue-500">
                            </div>
                        </div>
                        <div class="pt-4 border-t border-gray-100 text-right">
                            <button type="submit" class="bg-blue-800 hover:bg-blue-900 text-white font-bold px-6 py-2.5 rounded-lg shadow transition">
                                <i class="fas fa-save mr-2"></i> Simpan Parameter Kebijakan
                            </button>
                        </div>
                    </form>
                </div>
            </div><!-- end tab-kebijakan -->
        </main>
    </div>

    <!-- MODAL REKAP PERSETUJUAN PEGAWAI -->
    <div id="modal-persetujuan" class="hidden fixed inset-0 bg-slate-900/60 z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-2xl w-full max-h-[85vh] flex flex-col shadow-2xl overflow-hidden">
            <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 flex items-center justify-between">
                <h3 class="font-bold text-gray-800" id="modal-persetujuan-title">Rekap Persetujuan Pegawai</h3>
                <button type="button" onclick="document.getElementById('modal-persetujuan').classList.add('hidden')" class="text-gray-400 hover:text-gray-700"><i class="fas fa-times text-lg"></i></button>
            </div>
            <div class="p-6 overflow-y-auto flex-1 space-y-4" id="modal-persetujuan-body"></div>
        </div>
    </div>

    <!-- MODAL RIWAYAT VERSI -->
    <div id="modal-riwayat" class="hidden fixed inset-0 bg-slate-900/60 z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-3xl w-full max-h-[85vh] flex flex-col shadow-2xl overflow-hidden">
            <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 flex items-center justify-between">
                <h3 class="font-bold text-gray-800" id="modal-riwayat-title">Riwayat Versi Peraturan</h3>
                <button type="button" onclick="document.getElementById('modal-riwayat').classList.add('hidden')" class="text-gray-400 hover:text-gray-700"><i class="fas fa-times text-lg"></i></button>
            </div>
            <div class="p-6 overflow-y-auto flex-1 space-y-4" id="modal-riwayat-body"></div>
        </div>
    </div>

    <script>
        // Mengambil referensi URL API di root directory
        const GAS_WEB_APP_URL = "../api-gemini.php"; 
        
        // Menampung data dari database jika mau melihat yang sudah ada
        const savedRules = <?= json_encode($saved_rules) ?>;
        const savedMeta = <?= json_encode($saved_meta) ?>;
        const historyByPeraturan = <?= json_encode($history_by_peraturan) ?>;
        const acksByPeraturan = <?= json_encode($acks_by_peraturan) ?>;
        const pegawaiAktif = <?= json_encode($pegawai_aktif) ?>;
        let currentMarkdown = '';
        
        // Auto-load jika jabatan dipilih dan sudah ada di database
        document.getElementById('jabatan_input').addEventListener('change', function() {
            const jabatan = this.value;
            if (savedRules[jabatan]) {
                tampilkanHasil(savedRules[jabatan]);
                const meta = savedMeta[jabatan] || {};
                document.getElementById('nomor_dokumen_input').value = meta.nomor_dokumen || '';
                document.getElementById('tanggal_berlaku_input').value = meta.tanggal_berlaku || '<?= date('Y-m-d') ?>';
            }
        });

        function escapeHtml(str) {
            return String(str ?? '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
        }

        function bukaModalPersetujuan(pid) {
            const acks = acksByPeraturan[pid] || {};
            const sudah = [];
            const belum = [];
            pegawaiAktif.forEach(p => {
                if (acks[p.id]) {
                    sudah.push({ ...p, disetujui_pada: acks[p.id].disetujui_pada });
                } else {
                    belum.push(p);
                }
            });
            let html = `<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">`;
            html += `<div class="border border-emerald-200 bg-emerald-50/50 rounded-xl p-4">
                <h4 class="font-bold text-emerald-800 text-sm mb-2"><i class="fas fa-check-circle mr-1"></i> Sudah Setuju (${sudah.length})</h4>
                <ul class="space-y-1.5 text-xs max-h-72 overflow-y-auto">`;
            if (sudah.length === 0) html += `<li class="text-gray-400 italic">Belum ada pegawai yang menyetujui.</li>`;
            sudah.forEach(s => {
                html += `<li class="bg-white p-2 rounded border border-emerald-100 flex justify-between items-center">
                    <div><div class="font-bold text-gray-800">${escapeHtml(s.nama)}</div><div class="text-[10px] text-gray-500">${escapeHtml(s.role || '')}</div></div>
                    <span class="text-[10px] text-emerald-700 font-mono">${escapeHtml(s.disetujui_pada)}</span>
                </li>`;
            });
            html += `</ul></div>`;

            html += `<div class="border border-amber-200 bg-amber-50/50 rounded-xl p-4">
                <h4 class="font-bold text-amber-800 text-sm mb-2"><i class="fas fa-clock mr-1"></i> Belum Setuju (${belum.length})</h4>
                <ul class="space-y-1.5 text-xs max-h-72 overflow-y-auto">`;
            if (belum.length === 0) html += `<li class="text-emerald-700 font-semibold">Semua pegawai aktif sudah menyetujui!</li>`;
            belum.forEach(b => {
                html += `<li class="bg-white p-2 rounded border border-amber-100">
                    <div class="font-bold text-gray-800">${escapeHtml(b.nama)}</div>
                    <div class="text-[10px] text-gray-500">${escapeHtml(b.role || '')}</div>
                </li>`;
            });
            html += `</ul></div></div>`;
            document.getElementById('modal-persetujuan-body').innerHTML = html;
            document.getElementById('modal-persetujuan').classList.remove('hidden');
        }

        function bukaModalRiwayat(pid) {
            const list = historyByPeraturan[pid] || [];
            let html = '';
            if (list.length === 0) {
                html = `<div class="text-center py-8 text-gray-400"><i class="fas fa-history text-4xl mb-2 opacity-40"></i><p class="text-sm">Belum ada riwayat revisi untuk peraturan ini (masih Versi 1).</p></div>`;
            } else {
                list.forEach((h, idx) => {
                    html += `<div class="border border-gray-200 rounded-xl p-4 bg-gray-50 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span class="px-2.5 py-0.5 rounded-full bg-indigo-100 text-indigo-800 text-xs font-bold">Versi ${h.versi}</span>
                                ${h.nomor_dokumen ? `<span class="text-xs font-mono text-gray-600">${escapeHtml(h.nomor_dokumen)}</span>` : ''}
                                <span class="text-xs text-gray-500">Diarsipkan: ${escapeHtml(h.archived_at)}</span>
                            </div>
                            <button type="button" onclick="pulihkanRiwayat(${pid}, ${idx})" class="bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold px-3 py-1.5 rounded-lg">Pulihkan ke Editor</button>
                        </div>
                        <div class="bg-white border border-gray-200 rounded-lg p-3 max-h-48 overflow-y-auto text-xs markdown-body">${marked.parse(h.konten || '')}</div>
                    </div>`;
                });
            }
            document.getElementById('modal-riwayat-body').innerHTML = html;
            document.getElementById('modal-riwayat').classList.remove('hidden');
        }

        function pulihkanRiwayat(pid, idx) {
            const h = (historyByPeraturan[pid] || [])[idx];
            if (!h) return;
            document.getElementById('modal-riwayat').classList.add('hidden');
            switchTab('tab-generate');
            tampilkanHasil(h.konten || '');
            showToast('Konten Versi ' + h.versi + ' dimuat ke editor. Klik Save (Sahkan) untuk menyimpan.');
        }

        function generateAI() {
            const jabatan = document.getElementById('jabatan_input').value.trim();
            if (!jabatan) { alert("Tentukan jabatan terlebih dahulu!"); return; }

            // Tampilan Loading (tombol aksi tetap terlihat namun dinonaktifkan)
            document.getElementById('state-idle').classList.add('hidden');
            document.getElementById('view-mode').classList.add('hidden');
            document.getElementById('edit-mode').classList.add('hidden');
            document.getElementById('state-loading').classList.remove('hidden');
            // pastikan tombol tetap non-aktif selama proses
            document.getElementById('btn-edit').disabled = true;
            document.getElementById('btn-copy').disabled = true;
            document.getElementById('btn-print').disabled = true;
            document.getElementById('btn-download').disabled = true;
            document.getElementById('btn-reset').disabled = true;
            document.getElementById('btn-save').disabled = true;
            document.getElementById('btn-generate').disabled = true;

            const promptText = `Anda adalah HRD & Legal Konsultan Pesantren tingkat senior. Susun dokumen SOP & Peraturan Pegawai (format Markdown) yang SPECIFIC dan SESUAI dengan salah satu dari 3 model akad pegawai di sekolah ini, lalu sesuaikan isinya berdasarkan jabatan yang dimasukkan: \n\nModel akad dan contoh jabatan (pilih sesuai jabatan yang diketik):\n1) Yayasan Mukim — pegawai tinggal di asrama, ada jam kerja dan jam siaga.\n   - Khusus Musyrif & Musyrifah Asrama (Split-Shift 6,5 Jam): Sesi Pagi 03:00–07:00 (bangun 03:00, kawal Tahajud & Witir, Subuh tepat waktu, anti-tidur ba'da Subuh hingga santri berangkat kelas 07:00) dan Sesi Malam 18:30–21:00 (kawal Maghrib, belajar malam, Isya, Mutaba'ah santri, jam tidur 21:00). Dilarang tidur pagi pada 03:00–09:00; waktu qailulah/istirahat siang dialihkan ke 10:00–14:30. Jam siaga darurat di luar jam kerja inti.\n   - Pegawai Mukim Lainnya (Kepala Asrama): Jam kerja: 07:00–13:00 (tanpa jeda istirahat). Jam siaga: 13:00–06:59 esok hari; selama jam siaga tetap melayani santri namun boleh mengurus kepentingan pribadi (keluar asrama, istirahat, dsb).\n2) Yayasan Tidak Mukim — pegawai pulang setelah jam kerja, TIDAK ada jam siaga. Contoh: Kepala Sekolah, Sekretaris Sekolah, Bendahara Sekolah, Admin Sekolah. (Pegawai digaji penuh).\n3) Honorer / Ustadz (tamu) — jam kerja hanya saat mengajar; setelah mengajar pulang. Bayaran berdasarkan jam hadir (sistem per-jam). Contoh: Ustadz, Ustadzah.\n\nInstruksi output (WAJIB ditaati):\n- Awali dengan ringkasan kebijakan 1 paragraf yang menjelaskan model akad yang relevan untuk jabatan tersebut.\n- Susun Bab terpisah: Definisi & Ruang Lingkup; Jam Kerja & Jam Siaga (jika ada); Tugas Utama; Hak & Kewajiban; Mekanisme Absensi; Sistem Penggajian / Kompensasi; Hak Cuti & Izin; Prosedur Penggantian Tugas; Skema Sanksi (tabel jika perlu); Lampiran: Form Tanda Tangan Persetujuan.\n- Untuk model Yayasan Mukim: sertakan klausul detail tentang pola jam siaga, tanggung jawab pada jam siaga, tata cara izinnya (keluar asrama), dan hak istirahat serta kompensasi jika ada lembur/penugasan malam.\n- Untuk model Yayasan Tidak Mukim: sebutkan bahwa tidak ada jam siaga, aturan pulang, kewajiban laporan, dan mekanisme cuti/penggantian tugas.\n- Untuk model Honorer/Ustadz: jelaskan perhitungan honor per-jam, absensi per-kuliah, dan syarat pembayaran (mis. billing bulanan).\n- Gunakan bahasa formal, jelas, dan menjaga adab serta akhlak syariah. Beri contoh konkret (mis. tabel jadwal kerja + tabel sanksi) bila relevan.\n- Akhiri dengan bagian Form Tanda Tangan (Yayasan kiri, Pegawai kanan) dan ringkasan tindakan bila terjadi pelanggaran berat.\n\nKeluaran harus berupa satu string Markdown siap render (tanpa metadata tambahan). Fokus utamanya: menyesuaikan setiap pasal dengan model akad yang sesuai untuk jabatan yang dimasukkan: **${jabatan}**.`;

            fetch(GAS_WEB_APP_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    leads: [{jenis_lead:"SYSTEM_COMMAND", sumber_info:promptText, status:"URGENT"}],
                    type: 'sop'
                })
            })
            .then(response => response.json())
            .then(data => {
                if(data.status === "success") {
                    tampilkanHasil(data.result);
                } else { throw new Error(data.message); }
            })
            .catch(error => {
                alert("Gagal merumuskan AI: " + error.message);
                document.getElementById('state-loading').classList.add('hidden');
                document.getElementById('state-idle').classList.remove('hidden');
            })
            .finally(() => { document.getElementById('btn-generate').disabled = false; });
        }

        function tampilkanHasil(markdownText) {
            document.getElementById('state-idle').classList.add('hidden');
            document.getElementById('state-loading').classList.add('hidden');
            
            document.getElementById('edit-mode').value = markdownText;
            document.getElementById('view-mode').innerHTML = marked.parse(markdownText);
            
            document.getElementById('view-mode').classList.remove('hidden');
            document.getElementById('action-buttons').classList.remove('opacity-40', 'pointer-events-none');
            document.getElementById('btn-edit').disabled = false;
            document.getElementById('btn-copy').disabled = false;
            document.getElementById('btn-print').disabled = false;
            document.getElementById('btn-download').disabled = false;
            document.getElementById('btn-reset').disabled = false;
            document.getElementById('btn-save').disabled = false;
            currentMarkdown = markdownText;
        }

        function switchTab(tabName, evt = null) {
            // Hide all tabs
            document.querySelectorAll('.tab-content').forEach(tab => {
                tab.classList.add('hidden');
            });
            // Deactivate all buttons
            document.querySelectorAll('.tab-btn').forEach(btn => {
                btn.classList.remove('active');
                btn.classList.remove('border-blue-800', 'text-blue-800');
                btn.classList.add('border-transparent', 'text-gray-600');
            });
            
            // Show active tab
            document.getElementById(tabName).classList.remove('hidden');
            const activeBtn = evt?.currentTarget || evt?.target || document.querySelector(`.tab-btn[data-tab="${tabName}"]`);
            if (!activeBtn) return;
            activeBtn.classList.add('active');
            activeBtn.classList.remove('border-transparent', 'text-gray-600');
            activeBtn.classList.add('border-blue-800', 'text-blue-800');
        }

        function loadPeraturan(jabatan) {
            document.getElementById('jabatan_input').value = jabatan;
            switchTab('tab-generate');
            // Trigger loading from database
            const event = new Event('change', { bubbles: true });
            document.getElementById('jabatan_input').dispatchEvent(event);
        }

        function downloadPDF() {
            if (!document.getElementById('edit-mode').classList.contains('hidden')) toggleEdit();
            const jabatan = document.getElementById('jabatan_input').value.trim() || 'peraturan';
            const filename = jabatan.replace(/[^a-zA-Z0-9-_]/g, '_').toLowerCase() + '_peraturan.pdf';
            const element = document.createElement('div');
            element.style.padding = '24px';
            element.style.fontFamily = 'Arial, sans-serif';
            element.innerHTML = `
                <h1 style="text-align:center; font-size:20px; margin-bottom:16px;">SOP & Peraturan - ${jabatan}</h1>
                ${document.getElementById('view-mode').innerHTML}
            `;

            const opt = {
                margin: 0.5,
                filename: filename,
                image: { type: 'jpeg', quality: 0.98 },
                html2canvas: { scale: 2, useCORS: true },
                jsPDF: { unit: 'in', format: 'a4', orientation: 'portrait' }
            };

            html2pdf().set(opt).from(element).save();
        }

        function resetDoc() {
            if (!currentMarkdown) return;
            document.getElementById('edit-mode').value = currentMarkdown;
            document.getElementById('view-mode').innerHTML = marked.parse(currentMarkdown);
            document.getElementById('view-mode').classList.remove('hidden');
            document.getElementById('edit-mode').classList.add('hidden');
            const btn = document.getElementById('btn-edit');
            btn.innerHTML = '<i class="fas fa-edit mr-1"></i> Edit Teks';
            btn.classList.remove('bg-emerald-100', 'text-emerald-800');
            btn.classList.add('bg-amber-100', 'text-amber-800');
            showToast('Dokumen berhasil di-reset ke versi AI terakhir.');
        }

        function showToast(message) {
            let toast = document.getElementById('toast-message');
            if (!toast) {
                toast = document.createElement('div');
                toast.id = 'toast-message';
                toast.className = 'fixed bottom-6 right-6 bg-slate-900 text-white px-4 py-3 rounded-xl shadow-xl ring-1 ring-slate-700/30 opacity-0 transition duration-300';
                document.body.appendChild(toast);
            }
            toast.textContent = message;
            toast.classList.remove('opacity-0');
            toast.classList.add('opacity-100');
            clearTimeout(window.toastTimer);
            window.toastTimer = setTimeout(() => {
                toast.classList.remove('opacity-100');
                toast.classList.add('opacity-0');
            }, 2400);
        }

        function toggleEdit() {
            const viewMode = document.getElementById('view-mode');
            const editMode = document.getElementById('edit-mode');
            const btn = document.getElementById('btn-edit');
            
            if (viewMode.classList.contains('hidden')) {
                // Switch to View Mode
                viewMode.innerHTML = marked.parse(editMode.value);
                editMode.classList.add('hidden');
                viewMode.classList.remove('hidden');
                btn.innerHTML = '<i class="fas fa-edit mr-1"></i> Edit Teks';
                btn.classList.replace('bg-emerald-100', 'bg-amber-100');
                btn.classList.replace('text-emerald-800', 'text-amber-800');
            } else {
                // Switch to Edit Mode
                viewMode.classList.add('hidden');
                editMode.classList.remove('hidden');
                btn.innerHTML = '<i class="fas fa-eye mr-1"></i> Preview';
                btn.classList.replace('bg-amber-100', 'bg-emerald-100');
                btn.classList.replace('text-amber-800', 'text-emerald-800');
            }
        }

        function copyDoc() {
            const text = document.getElementById('edit-mode').value;
            navigator.clipboard.writeText(text).then(() => {
                const btn = document.getElementById('btn-copy');
                const ori = btn.innerHTML;
                btn.innerHTML = '<i class="fas fa-check mr-1 text-emerald-500"></i> Tersalin';
                setTimeout(() => btn.innerHTML = ori, 2000);
            });
        }

        function printDoc() {
            // Pastikan sedang di mode view agar yang dicetak HTML renderannya
            if (!document.getElementById('edit-mode').classList.contains('hidden')) toggleEdit();
            
            const content = document.getElementById('view-mode').innerHTML;
            const jabatan = document.getElementById('jabatan_input').value;
            const printWindow = window.open('', '_blank');
            
            printWindow.document.write(`
                <!DOCTYPE html>
                <html>
                <head>
                    <title>SOP & Peraturan - ${jabatan}</title>
                    <style>
                        body { font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; padding: 40px; color: #000; }
                        h1 { text-align: center; text-transform: uppercase; font-size: 22px; border-bottom: 3px double #000; padding-bottom: 10px; margin-bottom: 30px; }
                        h2 { font-size: 18px; margin-top: 25px; border-bottom: 1px solid #ccc; padding-bottom: 5px; }
                        h3 { font-size: 16px; margin-top: 20px; }
                        p, li { font-size: 14px; text-align: justify; }
                        ul, ol { padding-left: 20px; }
                        table { width: 100%; border-collapse: collapse; margin: 20px 0; font-size: 13px; }
                        th, td { border: 1px solid #000; padding: 8px; text-align: left; }
                        th { background-color: #f2f2f2; }
                        .signatures { display: flex; justify-content: space-between; margin-top: 60px; page-break-inside: avoid; }
                        .sign-box { width: 250px; text-align: center; font-size: 14px; }
                        .sign-line { border-bottom: 1px solid #000; margin-top: 80px; margin-bottom: 5px; }
                    </style>
                </head>
                <body>
                    ${content}
                </body>
                </html>
            `);
            printWindow.document.close();
            // Tunda print sebentar agar browser selesai merender HTML dan gaya CSS
            setTimeout(() => { printWindow.print(); printWindow.close(); }, 500);
        }

        function sinkronisasiForm() {
            document.getElementById('form_jabatan_input').value = document.getElementById('jabatan_input').value;
            document.getElementById('form_nomor_dokumen_input').value = document.getElementById('nomor_dokumen_input').value;
            document.getElementById('form_tanggal_berlaku_input').value = document.getElementById('tanggal_berlaku_input').value;
            document.getElementById('form_konten_input').value = document.getElementById('edit-mode').value;
            return true;
        }
    </script>
</body>
</html>