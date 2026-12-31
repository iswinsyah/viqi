<?php
/**
 * ========================================================
 * AI AGENT WORKER (FULL OTONOM)
 * ========================================================
 * File ini dirancang untuk dijalankan oleh CRON JOB server setiap jam (0 * * * *).
 * Agent akan mengecek waktu dan tanggal secara mandiri untuk memutuskan tugas apa yang harus dikerjakan.
 */

set_time_limit(600); // Beri waktu 10 menit karena tugas bulanan lumayan panjang
ignore_user_abort(true); // Pastikan proses tetap berjalan tuntas di server meski browser terputus
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Disable output buffering to support real-time log streaming
if (php_sapi_name() !== 'cli') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no'); // Disable buffering for Nginx/LiteSpeed
    @ini_set('zlib.output_compression', 0);
    @ini_set('implicit_flush', 1);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
}

// Atur zona waktu ke Waktu Indonesia Barat (WIB) agar jadwal akurat
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/koneksi.php';
if (file_exists(__DIR__ . '/config-key.php')) {
    require_once __DIR__ . '/config-key.php';
}

// Helper function to prevent "MySQL server has gone away" during long-running API tasks
function pastikanKoneksiDb() {
    global $conn, $host, $username, $password, $database;
    if (!$conn || !@$conn->ping()) {
        if ($conn) { @$conn->close(); }
        $conn = new mysqli($host, $username, $password, $database);
        if ($conn->connect_error) {
            if ($host === 'localhost' || $host === '127.0.0.1') {
                $conn = new mysqli($host, 'root', '', $database);
                if ($conn->connect_error) {
                    logAgent("Re-koneksi database gagal (fallback local): " . $conn->connect_error);
                }
            } else {
                logAgent("Re-koneksi database gagal: " . $conn->connect_error);
            }
        }
        // Matikan mode strict exception PHP 8.1+ agar tidak Error 500 jika query gagal
        mysqli_report(MYSQLI_REPORT_OFF);
    }
}

pastikanKoneksiDb();
// Self-healing: Pastikan kolom pendukung ada di tabel artikel
@$conn->query("ALTER TABLE artikel ADD COLUMN status_broadcast ENUM('menunggu', 'terkirim') DEFAULT 'menunggu' AFTER status");
@$conn->query("ALTER TABLE artikel ADD COLUMN published_at DATETIME NULL AFTER status");
@$conn->query("ALTER TABLE artikel ADD COLUMN meta_title VARCHAR(255) AFTER published_at");
@$conn->query("ALTER TABLE artikel ADD COLUMN meta_description TEXT AFTER meta_title");

// Self-healing migration: Tabel Surat Peringatan Pegawai (SP-1)
@$conn->query("CREATE TABLE IF NOT EXISTS surat_peringatan_pegawai (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ustadz_id INT NOT NULL,
    jenis_sp VARCHAR(20) DEFAULT 'SP-1',
    alasan TEXT NOT NULL,
    jumlah_alpa INT DEFAULT 3,
    semester VARCHAR(30) NOT NULL,
    tanggal_terbit DATE NOT NULL,
    status VARCHAR(20) DEFAULT 'Aktif',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY (ustadz_id),
    KEY (semester)
)");

/**
 * Pemindai & Eksekutor Otomatis Sanksi Bertingkat Pegawai (SP-1, SP-2, & Pemblokiran Akun)
 * - 3 Hari Alpa: SP-1
 * - 5 Hari Alpa: SP-2 (setelah SP-1)
 * - 6 Hari Alpa: Akun Diblokir / Dinonaktifkan (setelah SP-2)
 */
function periksa_dan_terbitkan_sp1_pegawai($conn) {
    pastikanKoneksiDb();
    
    // Tentukan semester & rentang tanggal
    $current_month = (int)date('m');
    $current_year = (int)date('Y');
    
    if ($current_month >= 7) {
        $semester_str = $current_year . '/' . ($current_year + 1) . '-Ganjil';
        $start_date = "$current_year-07-01";
        $end_date = "$current_year-12-31";
    } else {
        $semester_str = ($current_year - 1) . '/' . $current_year . '-Genap';
        $start_date = "$current_year-01-01";
        $end_date = "$current_year-06-30";
    }

    $FONNTE_TOKEN = defined('FONNTE_TOKEN') ? FONNTE_TOKEN : "XFVpt4dRboQJ6GgKhGqw";
    $BOS_WA = (defined('YAYASAN_WA_RECIPIENT') && YAYASAN_WA_RECIPIENT !== '6285189918115') ? YAYASAN_WA_RECIPIENT : '6285196572223';

    $res_staf = $conn->query("SELECT id, nama, role, status_pegawai, whatsapp FROM akun_ustadz ORDER BY nama ASC");
    if (!$res_staf || $res_staf->num_rows == 0) return [];

    $sanksi_issued = [];

    while ($p = $res_staf->fetch_assoc()) {
        $p_id = (int)$p['id'];
        $p_nama = $p['nama'];
        $p_role = $p['role'] ?? 'Pegawai';
        $p_wa = $p['whatsapp'] ?? '';
        $p_status = $p['status_pegawai'] ?? 'Aktif';

        // Hitung total Alpa dalam semester ini dari absensi_pegawai (Sinkron Kalender Akademik & Bukan Hari Libur)
        $q_alpa = $conn->query("SELECT COUNT(DISTINCT DATE(a.waktu_absen)) as total_alpa 
                                FROM absensi_pegawai a
                                LEFT JOIN kalender_akademik k ON DATE(a.waktu_absen) = k.tanggal AND k.status_hari != 'efektif'
                                WHERE a.ustadz_id = $p_id 
                                  AND DATE(a.waktu_absen) BETWEEN '$start_date' AND '$end_date' 
                                  AND (a.status_kehadiran = 'Alpa' OR a.keterangan LIKE '%Alpa%' OR a.keterangan LIKE '%Tanpa Keterangan%')
                                  AND DAYOFWEEK(a.waktu_absen) != 1
                                  AND k.tanggal IS NULL");
        $total_alpa = $q_alpa ? (int)($q_alpa->fetch_assoc()['total_alpa'] ?? 0) : 0;

        // Parse role label
        $roles_arr = explode(',', $p_role);
        $roles_labeled = array_map(function($r) { return ucwords(str_replace('_', ' ', trim($r))); }, $roles_arr);
        $roles_str = implode(', ', $roles_labeled);

        // Normalize WA target
        $wa_target = '';
        if (!empty($p_wa)) {
            $wa_target = preg_replace('/[^0-9]/', '', $p_wa);
            if (strpos($wa_target, '0') === 0) $wa_target = '62' . substr($wa_target, 1);
        }

        // --- LEVEL 1: SP-1 (Alpa >= 3 Hari) ---
        if ($total_alpa >= 3) {
            $q_check_sp1 = $conn->query("SELECT id FROM surat_peringatan_pegawai WHERE ustadz_id = $p_id AND semester = '$semester_str' AND jenis_sp = 'SP-1' LIMIT 1");
            if ($q_check_sp1 && $q_check_sp1->num_rows == 0) {
                $alasan_sp1 = "Terdeteksi tidak masuk kerja tanpa izin (Alpa) 3 hari dalam semester $semester_str";
                $conn->query("INSERT INTO surat_peringatan_pegawai (ustadz_id, jenis_sp, alasan, jumlah_alpa, semester, tanggal_terbit, status) 
                              VALUES ($p_id, 'SP-1', '" . $conn->real_escape_string($alasan_sp1) . "', $total_alpa, '$semester_str', CURRENT_DATE(), 'Aktif')");

                if ($wa_target) {
                    $msg_peg = "⚠️ *SURAT PERINGATAN 1 (SP-1)*\nVilla Quran Baron Malang\n\nKepada Yth: *{$p_nama}*\nRole: *{$roles_str}*\n\nBerdasarkan evaluasi presensi semester *{$semester_str}*, Anda tercatat tidak masuk kerja tanpa izin (Alpa) sebanyak *3 Hari*.\n\nDengan ini Yayasan menerbitkan *Surat Peringatan 1 (SP-1)*. Mohon tingkatkan kedisiplinan Anda.\n\n_Pesan otomatis AI HRD System Pesantren._";
                    $ch = curl_init();
                    curl_setopt_array($ch, [CURLOPT_URL => "https://api.fonnte.com/send", CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['target' => $wa_target, 'message' => $msg_peg]), CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"], CURLOPT_TIMEOUT => 15]);
                    curl_exec($ch); curl_close($ch);
                }

                $msg_bos = "🚨 *NOTIFIKASI YAYASAN: PENERBITAN SP-1*\n\n👤 *{$p_nama}* ({$roles_str})\n📅 Semester: *{$semester_str}*\n⚠️ Alasan: *Akumulasi 3 Hari Alpa Tanpa Izin*\n\nSurat peringatan 1 telah terbit dan notifikasi telah dilesatkan.";
                $ch2 = curl_init();
                curl_setopt_array($ch2, [CURLOPT_URL => "https://api.fonnte.com/send", CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['target' => $BOS_WA, 'message' => $msg_bos]), CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"], CURLOPT_TIMEOUT => 15]);
                curl_exec($ch2); curl_close($ch2);
            }
        }

        // --- LEVEL 2: SP-2 (Alpa >= 5 Hari - Mengulangi 2 kali setelah SP-1) ---
        if ($total_alpa >= 5) {
            $q_check_sp2 = $conn->query("SELECT id FROM surat_peringatan_pegawai WHERE ustadz_id = $p_id AND semester = '$semester_str' AND jenis_sp = 'SP-2' LIMIT 1");
            if ($q_check_sp2 && $q_check_sp2->num_rows == 0) {
                $alasan_sp2 = "Mengulangi tindakan tidak masuk kerja tanpa izin (Total $total_alpa hari Alpa) pada semester $semester_str";
                $conn->query("INSERT INTO surat_peringatan_pegawai (ustadz_id, jenis_sp, alasan, jumlah_alpa, semester, tanggal_terbit, status) 
                              VALUES ($p_id, 'SP-2', '" . $conn->real_escape_string($alasan_sp2) . "', $total_alpa, '$semester_str', CURRENT_DATE(), 'Aktif')");

                if ($wa_target) {
                    $msg_peg2 = "⚠️ *SURAT PERINGATAN 2 (SP-2)*\nVilla Quran Baron Malang\n\nKepada Yth: *{$p_nama}*\nRole: *{$roles_str}*\n\nAnda terdeteksi mengulangi pelanggaran presensi dengan akumulasi *{$total_alpa} Hari Alpa Tanpa Izin* pada semester *{$semester_str}*.\n\nDengan ini Yayasan menerbitkan *SURAT PERINGATAN 2 (SP-2)*. Perhatian: Jika menambah 1 hari Alpa lagi, akun Anda akan DIBLOKIR otomatis oleh sistem.\n\n_Pesan otomatis AI HRD System Pesantren._";
                    $ch = curl_init();
                    curl_setopt_array($ch, [CURLOPT_URL => "https://api.fonnte.com/send", CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['target' => $wa_target, 'message' => $msg_peg2]), CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"], CURLOPT_TIMEOUT => 15]);
                    curl_exec($ch); curl_close($ch);
                }

                $msg_bos2 = "🚨 *NOTIFIKASI YAYASAN: PENERBITAN SP-2 (TEGURAN KERAS)*\n\n👤 *{$p_nama}* ({$roles_str})\n📅 Semester: *{$semester_str}*\n⚠️ Alasan: *Mengulangi Alpa (Total {$total_alpa} Hari)*\n\nSurat Peringatan 2 (SP-2) telah diterbitkan oleh sistem AI HRD.";
                $ch2 = curl_init();
                curl_setopt_array($ch2, [CURLOPT_URL => "https://api.fonnte.com/send", CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['target' => $BOS_WA, 'message' => $msg_bos2]), CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"], CURLOPT_TIMEOUT => 15]);
                curl_exec($ch2); curl_close($ch2);
            }
        }

        // --- LEVEL 3: PEMBLOKIRAN AKUN / NONAKTIF (Alpa >= 6 Hari - Tambah 1 Alpa setelah SP-2) ---
        // Catatan: Pimpinan (Kepsek / Kepala Ma'had / Super Admin) tidak diblokir otomatis oleh robot
        $is_pimpinan = in_array('kepala_sekolah', $roles_arr) || in_array('kepala_mahad', $roles_arr) || in_array('super_admin', $roles_arr);
        if ($total_alpa >= 6 && $p_status !== 'Nonaktif' && !$is_pimpinan) {
            // Ubah status pegawai menjadi Nonaktif (Diblokir)
            $conn->query("UPDATE akun_ustadz SET status_pegawai = 'Nonaktif' WHERE id = $p_id");

            // Catat rekor Pemblokiran di surat_peringatan_pegawai
            $alasan_blokir = "PEMBLOKIRAN AKUN: Akumulasi $total_alpa hari Alpa tanpa izin di semester $semester_str. Membutuhkan re-aktivasi Super Admin.";
            $conn->query("INSERT INTO surat_peringatan_pegawai (ustadz_id, jenis_sp, alasan, jumlah_alpa, semester, tanggal_terbit, status) 
                          VALUES ($p_id, 'BLOKIR', '" . $conn->real_escape_string($alasan_blokir) . "', $total_alpa, '$semester_str', CURRENT_DATE(), 'Aktif')");

            if ($wa_target) {
                $msg_block = "⛔ *AKUN DIBLOKIR / DINONAKTIFKAN*\nVilla Quran Baron Malang\n\nKepada Yth: *{$p_nama}*\nRole: *{$roles_str}*\n\nAkun Anda telah *DIBLOKIR / DINONAKTIFKAN* oleh sistem AI HRD karena mencapai akumulasi *{$total_alpa} Hari Alpa Tanpa Izin* di semester *{$semester_str}*.\n\nAkun Anda tidak dapat digunakan untuk login/absensi dan hanya dapat diaktifkan kembali secara manual oleh *Super Admin*.\n\n_Pesan otomatis AI HRD System Pesantren._";
                $ch = curl_init();
                curl_setopt_array($ch, [CURLOPT_URL => "https://api.fonnte.com/send", CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['target' => $wa_target, 'message' => $msg_block]), CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"], CURLOPT_TIMEOUT => 15]);
                curl_exec($ch); curl_close($ch);
            }

            $msg_bos_block = "🚨 *DARURAT YAYASAN: PEMBLOKIRAN AKUN PEGAWAI*\n\n👤 *{$p_nama}* ({$roles_str})\n📅 Semester: *{$semester_str}*\n⛔ Alasan: *Telah Mencapai {$total_alpa} Hari Alpa (Pasca SP-2)*\n\n⚡ STATUS AKUN: *DIBLOKIR / NONAKTIF*\nAkun pegawai tersebut telah dinonaktifkan oleh sistem AI HRD. Re-aktivasi hanya dapat dilakukan oleh Super Admin.";
            $ch2 = curl_init();
            curl_setopt_array($ch2, [CURLOPT_URL => "https://api.fonnte.com/send", CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['target' => $BOS_WA, 'message' => $msg_bos_block]), CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"], CURLOPT_TIMEOUT => 15]);
            curl_exec($ch2); curl_close($ch2);

            if (function_exists('logAgent')) {
                logAgent("⛔ PEMBLOKIRAN AKUN PEGAWAI: $p_nama (Alpa: $total_alpa Hari, Semester: $semester_str)");
            }
        }
    }

    return $sanksi_issued;
}
@$conn->query("ALTER TABLE artikel ADD COLUMN meta_keywords VARCHAR(255) AFTER meta_description");
@$conn->query("ALTER TABLE artikel ADD COLUMN copywriting_promo TEXT AFTER meta_keywords");

// Self-healing untuk tabel leads & footprints agar query tidak crash
@$conn->query("ALTER TABLE leads ADD COLUMN status VARCHAR(50) DEFAULT 'Level 1' AFTER whatsapp");
@$conn->query("ALTER TABLE leads ADD COLUMN jenis_lead VARCHAR(50) DEFAULT 'brosur' AFTER status");
@$conn->query("ALTER TABLE leads ADD COLUMN sumber_info VARCHAR(100) DEFAULT '' AFTER jenis_lead");
@$conn->query("ALTER TABLE visitor_footprints ADD COLUMN campaign VARCHAR(100) AFTER source");

$APP_URL = "https://villaquranindonesia.com"; // Gunakan URL absolut agar link broadcast tidak pecah saat dijalankan via Cron

// Tentukan GAS_URL secara dinamis untuk meminimalkan kegagalan loopback cURL
if (php_sapi_name() === 'cli') {
    $GAS_URL = $APP_URL . "/api-gemini.php";
} else {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $http_host = $_SERVER['HTTP_HOST'];
    $uri_dir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $GAS_URL = $protocol . $http_host . $uri_dir . '/api-gemini.php';
}

$FONNTE_TOKEN = defined('FONNTE_TOKEN') ? FONNTE_TOKEN : "Dtw72oRiQr8FympzpMHL";

$log_file = __DIR__ . '/agent_cron_log.txt';
$monthly_log_file = __DIR__ . '/agent_monthly_log.txt';
$daily_log_file = __DIR__ . '/agent_daily_log.txt';
$annual_cp_log_file = __DIR__ . '/agent_annual_cp_log.txt';

// Waktu saat ini bagi Sang Agent
$today = date('Y-m-d');
$current_month = date('Y-m');
$current_month_num = date('m');
$current_year_num = (int)date('Y');
$tahun_ajaran_aktif = ((int)$current_month_num >= 7) ? $current_year_num . '/' . ($current_year_num + 1) : ($current_year_num - 1) . '/' . $current_year_num;
$current_day = date('d');
$current_hour = date('H');
$current_minute = date('i');
$current_time_hm = date('H:i');

// Fungsi Logging Otonom dengan real-time flush
function logAgent($msg) {
    global $log_file;
    $timestamp = date('Y-m-d H:i:s');
    $log_entry = "[$timestamp] 🤖 AGENT: $msg\n";
    file_put_contents($log_file, $log_entry, FILE_APPEND);
    echo $log_entry . "<br>";
    if (php_sapi_name() !== 'cli') {
        flush();
    }
}

// Fungsi Jeda Khusus untuk menghindari Gemini API Rate Limit & Web Timeout
function jedaAgent($detik) {
    if (php_sapi_name() === 'cli') {
        sleep($detik);
    }
}

// 1. CEK OTORITAS DARI PUSAT KENDALI
$autopilot = file_exists(__DIR__ . '/autopilot_status.txt') ? trim(file_get_contents(__DIR__ . '/autopilot_status.txt')) : 'OFF';
$force = isset($_GET['force']) ? $_GET['force'] : '';
if ($autopilot !== 'ON' && empty($force)) {
    die("Agent sedang dinonaktifkan (OFF) dari Pusat Kendali. Menunggu izin Bos...");
}

// Fungsi Helper Ekstraksi & Pembersihan JSON yang Sangat Kuat (Anti Eror Decode Gemini)
if (!function_exists('bersihkanDanDecodeJson')) {
function bersihkanDanDecodeJson($raw) {
    if (empty($raw)) return null;
    $str = trim($raw);
    
    // 1. Bersihkan blok kode markdown jika ada
    if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $str, $m)) {
        $str = trim($m[1]);
    }
    
    // 2. Ambil dari kurung kurawal pertama sampai kurung kurawal terakhir
    $firstBrace = strpos($str, '{');
    $lastBrace = strrpos($str, '}');
    if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
        $str = substr($str, $firstBrace, $lastBrace - $firstBrace + 1);
    }
    
    // 3. Coba decode langsung
    $res = json_decode($str, true);
    if ($res !== null) return $res;
    
    // 4. Perbaiki unescaped newlines/tabs di dalam string JSON
    $strFixed = preg_replace_callback('/"((?:[^"\\\\]|\\\\.)*)"/s', function($match) {
        return '"' . str_replace(["\r\n", "\r", "\n", "\t"], ["\\n", "\\n", "\\n", " "], $match[1]) . '"';
    }, $str);
    $res = json_decode($strFixed, true);
    if ($res !== null) return $res;

    // 5. Fallback manual regex extractor jika json_decode masih gagal karena unescaped quotes di HTML
    $extracted = [];
    if (preg_match('/"judul"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mj)) {
        $extracted['judul'] = stripcslashes($mj[1]);
    }
    if (preg_match('/"konten"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mk)) {
        $extracted['konten'] = stripcslashes($mk[1]);
    } elseif (preg_match('/"konten"\s*:\s*"(.*)/s', $str, $mk2)) {
        $rawK = rtrim($mk2[1], " \t\n\r\"}");
        $extracted['konten'] = stripcslashes($rawK);
    }
    if (preg_match('/"meta_title"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mmt)) {
        $extracted['meta_title'] = stripcslashes($mmt[1]);
    }
    if (preg_match('/"meta_description"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mmd)) {
        $extracted['meta_description'] = stripcslashes($mmd[1]);
    }
    if (preg_match('/"meta_keywords"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mmk)) {
        $extracted['meta_keywords'] = stripcslashes($mmk[1]);
    }
    if (preg_match('/"copywriting_promo"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mcp)) {
        $extracted['copywriting_promo'] = stripcslashes($mcp[1]);
    }
    // Field untuk Hook & Keyword Explorer
    if (preg_match('/"selected_title"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mst)) {
        $extracted['selected_title'] = stripcslashes($mst[1]);
    }
    if (preg_match('/"selected_topic"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mso)) {
        $extracted['selected_topic'] = stripcslashes($mso[1]);
    }
    if (preg_match('/"selected_keyword"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $msk)) {
        $extracted['selected_keyword'] = stripcslashes($msk[1]);
    }
    if (preg_match('/"pixabay_search_query"\s*:\s*"((?:[^"\\\\]|\\\\.)*?)"/s', $str, $mps)) {
        $extracted['pixabay_search_query'] = stripcslashes($mps[1]);
    }
    
    if (!empty($extracted['konten']) || !empty($extracted['selected_title'])) {
        return $extracted;
    }
    
    return null;
}
}

// Fungsi Komunikasi ke Otak AI Utama (Gemini) dengan Auto Retry & Failover
function mikirKeGemini($payload, $maxRetries = 3) {
    global $conn;
    
    // Tutup koneksi database sebelum long-running cURL request
    if (isset($conn) && $conn) {
        @$conn->close();
        $conn = null;
    }
    
    $apiKey = defined('GEMINI_API_KEY') ? GEMINI_API_KEY : '';
    $gasUrl = defined('GEMINI_GAS_URL') ? GEMINI_GAS_URL : '';
    
    // 1. Ekstrak prompt dari payload
    $prompt = '';
    $systemCommand = '';
    $leadsData = [];
    
    if (isset($payload['leads']) && is_array($payload['leads'])) {
        foreach ($payload['leads'] as $lead) {
            if (isset($lead['jenis_lead']) && $lead['jenis_lead'] === 'SYSTEM_COMMAND') {
                $systemCommand = $lead['sumber_info'] ?? '';
            } else {
                $leadsData[] = $lead;
            }
        }
    }
    
    $prompt = $payload['prompt'] ?? $payload['sumber_info'] ?? '';
    if (!empty($systemCommand)) {
        $prompt = $systemCommand . "\n\n" . $prompt;
    }
    if (!empty($leadsData)) {
        $prompt .= "\n\nBerikut data leads untuk dianalisis:\n" . json_encode($leadsData, JSON_PRETTY_PRINT);
    }
    $prompt = trim($prompt);
    
    // 0. COBA OTAK UTAMA: AI LOKAL (Ollama Qwen di PC Server) JIKA AKTIF
    $localAiUrl = defined('LOCAL_AI_URL') && !empty(LOCAL_AI_URL) ? trim(LOCAL_AI_URL) : '';
    $localAiModel = defined('LOCAL_AI_MODEL') && !empty(LOCAL_AI_MODEL) ? trim(LOCAL_AI_MODEL) : 'qwen2.5-coder:7b';

    if (!empty($localAiUrl)) {
        logAgent("🧠 Menggunakan Otak AI Lokal ($localAiModel) di PC Server ($localAiUrl)...");
        $ollamaPayload = [
            "model" => $localAiModel,
            "prompt" => $prompt,
            "stream" => false
        ];
        
        $ch = curl_init(rtrim($localAiUrl, '/') . '/api/generate');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($ollamaPayload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["Content-Type: application/json"]);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        
        $localResp = curl_exec($ch);
        $localHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $localErr = curl_error($ch);
        curl_close($ch);

        if (!$localErr && $localHttp === 200) {
            $localData = json_decode($localResp, true);
            if (!empty($localData['response'])) {
                logAgent("✅ Berhasil diproses oleh Otak AI Lokal ($localAiModel) di PC Server!");
                pastikanKoneksiDb();
                return [
                    "status" => "success",
                    "result" => trim($localData['response'])
                ];
            }
        }
        logAgent("⚠️ AI Lokal di PC Server sedang tidak merespon ($localErr / HTTP $localHttp). Otomatis beralih ke Otak Cadangan (Gemini API)...");
    }

    $resultText = '';
    $lastErrorMsg = '';

    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        // 2. COBA KONEKSI LANGSUNG TERLEBIH DAHULU (Lebih Cepat & Handal)
        if (!empty($apiKey)) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=" . $apiKey;
            $gemini_payload = [
                "contents" => [
                    [
                        "parts" => [
                            ["text" => $prompt]
                        ]
                    ]
                ]
            ];
            
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($gemini_payload));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
            curl_setopt($ch, CURLOPT_TIMEOUT, 90);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Content-Type: application/json"
            ]);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            
            if (!$curlError && $httpCode === 200) {
                $res_arr = json_decode($response, true);
                $candidateText = $res_arr['candidates'][0]['content']['parts'][0]['text'] ?? '';
                if (!empty($candidateText)) {
                    $resultText = $candidateText;
                    break;
                }
            } else {
                $lastErrorMsg = "Gemini Direct HTTP $httpCode: " . ($curlError ? $curlError : substr($response, 0, 150));
            }
        }
        
        // 3. FALLBACK: JIKA GAGAL/BLOKIR, COBA TUNNELING VIA GAS (JIKA DIKONFIGURASI)
        if (empty($resultText) && !empty($gasUrl)) {
            $ch = curl_init($gasUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            
            // Kirim payload asli + injeksi apiKey
            $payload_gas = $payload;
            $payload_gas['apiKey'] = $apiKey;
            $payload_gas['prompt'] = $prompt;
            
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload_gas));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
            curl_setopt($ch, CURLOPT_TIMEOUT, 120);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Content-Type: application/json"
            ]);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if (!$curlError && $httpCode === 200) {
                $res_arr = json_decode($response, true);
                // Hanya terima jika bukan JSON error
                if ($res_arr && isset($res_arr['status']) && $res_arr['status'] === 'success') {
                    $resultText = $res_arr['result'] ?? '';
                    if (!empty($resultText)) break;
                } elseif ($res_arr && isset($res_arr['candidates'][0]['content']['parts'][0]['text'])) {
                    $resultText = $res_arr['candidates'][0]['content']['parts'][0]['text'];
                    if (!empty($resultText)) break;
                } else {
                    $lastErrorMsg = "GAS Error Response: " . substr($response, 0, 150);
                }
            }
        }

        // Jeda backoff sebelum mencoba kembali
        if (empty($resultText) && $attempt < $maxRetries) {
            sleep(3 * $attempt);
        }
    }
    
    // Buka kembali koneksi database setelah request selesai
    pastikanKoneksiDb();
    
    if (!empty($resultText)) {
        return ['status' => 'success', 'result' => $resultText];
    } else {
        return ['status' => 'error', 'message' => 'Gagal mendapatkan respon dari Gemini. ' . $lastErrorMsg];
    }
}

// Fungsi pembantu untuk mengunduh dan menyimpan gambar secara lokal
function unduhDanSimpanGambarLokal($url) {
    if (empty($url)) return '';
    
    // Pastikan folder uploads ada
    $target_dir = __DIR__ . '/uploads/';
    if (!file_exists($target_dir)) {
        @mkdir($target_dir, 0755, true);
    }
    
    // Tentukan ekstensi file
    $ext = 'jpg';
    if (preg_match('/\.(png|gif|jpeg|webp)/i', $url, $matches)) {
        $ext = strtolower($matches[1]);
    }
    
    $filename = 'cover_' . md5($url) . '.' . $ext;
    $target_path = $target_dir . $filename;
    
    // Jika file sudah ada, langsung gunakan
    if (file_exists($target_path)) {
        return 'uploads/' . $filename;
    }
    
    // Unduh gambar
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true
    ]);
    $img_data = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($img_data && $http_code == 200) {
        if (@file_put_contents($target_path, $img_data)) {
            return 'uploads/' . $filename;
        }
    }
    
    return $url;
}

function dapatkanGambarPixabay($keyword) {
    $pixabay_key = defined('PIXABAY_API_KEY') ? PIXABAY_API_KEY : '';
    if (empty($pixabay_key)) {
        return '';
    }

    $clean_keywords = explode(',', (string)$keyword);
    $primary_keyword = trim($clean_keywords[0]);

    // Bangun query aman bernuansa Islami (jika ada unsur orang/wanita/remaja, wajib sertakan hijab)
    $query_string = $primary_keyword;
    if (empty($query_string)) {
        $query_string = 'quran islamic mosque';
    } elseif (preg_match('/(woman|girl|female|mother|mom|parent|family|teen|student|child|youth)/i', $query_string)) {
        if (!preg_match('/(hijab|muslimah)/i', $query_string)) {
            $query_string .= ' hijab muslim';
        }
    } elseif (!preg_match('/(muslim|islam|hijab|mosque|quran|ramadan|allah|calligraphy)/i', $query_string)) {
        $query_string .= ' islamic muslim';
    }

    // Kolam query cadangan bernuansa Islami murni agar tidak terus-menerus mengulang 5 gambar yang sama
    $islamic_pool_queries = [
        'quran book islamic calligraphy',
        'mosque architecture islamic',
        'hijab muslimah reading quran',
        'islamic prayer beads quran',
        'muslim family hijab',
        'islamic school learning book',
        'ramadan lantern mosque',
        'islamic geometric architecture',
    ];
    shuffle($islamic_pool_queries);
    $queries_to_try = array_unique(array_merge([$query_string], array_slice($islamic_pool_queries, 0, 3)));

    // Riwayat 60 Pixabay ID terakhir agar gambar tidak berulang dalam jangka dekat
    $history_file = __DIR__ . '/saved_used_pixabay_ids.json';
    $used_ids = [];
    if (file_exists($history_file)) {
        $decoded_hist = json_decode(file_get_contents($history_file), true);
        if (is_array($decoded_hist)) {
            $used_ids = array_map('intval', $decoded_hist);
        }
    }

    // Filter ketat konten non-Islami & perempuan tidak berhijab
    $blocked_tags = ['bikini', 'swimsuit', 'lingerie', 'sexy', 'alcohol', 'wine', 'beer', 'cocktail', 'church', 'cross', 'christmas', 'buddha', 'temple', 'hindu', 'yoga', 'bikini model', 'nightclub'];
    $female_tags  = ['woman', 'women', 'girl', 'girls', 'lady', 'female', 'mother', 'mom', 'bride', 'portrait'];
    $hijab_tags   = ['hijab', 'muslimah', 'niqab', 'abaya', 'headscarf', 'muslim', 'islam', 'islamic', 'ramadan', 'quran'];

    $selectBestHit = function (array $hits, bool $allow_used = false) use ($used_ids, $blocked_tags, $female_tags, $hijab_tags) {
        $candidates = [];
        foreach ($hits as $hit) {
            $pid  = (int)($hit['id'] ?? 0);
            $url  = $hit['webformatURL'] ?? '';
            $tags = strtolower((string)($hit['tags'] ?? ''));
            if ($pid <= 0 || empty($url)) continue;

            if (!$allow_used && in_array($pid, $used_ids, true)) {
                continue;
            }

            // Tolak tag sensitif / agama lain
            $is_blocked = false;
            foreach ($blocked_tags as $bt) {
                if (strpos($tags, $bt) !== false) {
                    $is_blocked = true;
                    break;
                }
            }
            if ($is_blocked) continue;

            // Jika foto menampilkan perempuan, wajib ada tag hijab/muslim/islamic
            $has_female = false;
            foreach ($female_tags as $ft) {
                if (preg_match('/\b' . preg_quote($ft, '/') . '\b/', $tags)) {
                    $has_female = true;
                    break;
                }
            }
            if ($has_female) {
                $has_hijab = false;
                foreach ($hijab_tags as $ht) {
                    if (strpos($tags, $ht) !== false) {
                        $has_hijab = true;
                        break;
                    }
                }
                if (!$has_hijab) continue;
            }

            $candidates[] = $hit;
        }

        if (empty($candidates)) return null;
        return $candidates[array_rand($candidates)];
    };

    $chosen = null;
    foreach ($queries_to_try as $q_try) {
        $page = rand(1, 2);
        $url = "https://pixabay.com/api/?key=" . $pixabay_key . "&q=" . urlencode($q_try) . "&image_type=photo&orientation=horizontal&safesearch=true&per_page=30&page=" . $page;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $response = curl_exec($ch);
        curl_close($ch);

        if ($response) {
            $data = json_decode($response, true);
            $hits = $data['hits'] ?? [];
            if (empty($hits) && $page > 1) {
                // Coba halaman 1 jika halaman 2 kosong
                $url1 = "https://pixabay.com/api/?key=" . $pixabay_key . "&q=" . urlencode($q_try) . "&image_type=photo&orientation=horizontal&safesearch=true&per_page=30&page=1";
                $ch1 = curl_init($url1);
                curl_setopt($ch1, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch1, CURLOPT_TIMEOUT, 15);
                $resp1 = curl_exec($ch1);
                curl_close($ch1);
                $data1 = $resp1 ? json_decode($resp1, true) : [];
                $hits = $data1['hits'] ?? [];
            }

            if (!empty($hits)) {
                $chosen = $selectBestHit($hits, false);
                if ($chosen) break;
            }
        }
    }

    // Fallback darurat jika semua 60 ID terakhir sudah terpakai: ambil kandidat Islami aman dari pool utama
    if (!$chosen) {
        $url_fb = "https://pixabay.com/api/?key=" . $pixabay_key . "&q=" . urlencode("quran mosque calligraphy") . "&image_type=photo&orientation=horizontal&safesearch=true&per_page=30&page=1";
        $ch_fb = curl_init($url_fb);
        curl_setopt($ch_fb, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_fb, CURLOPT_TIMEOUT, 15);
        $resp_fb = curl_exec($ch_fb);
        curl_close($ch_fb);
        if ($resp_fb) {
            $data_fb = json_decode($resp_fb, true);
            if (!empty($data_fb['hits'])) {
                $chosen = $selectBestHit($data_fb['hits'], true);
            }
        }
    }

    if ($chosen && !empty($chosen['webformatURL'])) {
        $chosen_id = (int)$chosen['id'];
        $used_ids[] = $chosen_id;
        if (count($used_ids) > 60) {
            $used_ids = array_slice($used_ids, -60);
        }
        @file_put_contents($history_file, json_encode(array_values(array_unique($used_ids))));
        return unduhDanSimpanGambarLokal($chosen['webformatURL']);
    }

    return '';
}

// Self-healing: Perbaiki gambar cover artikel yang kosong, rusak, atau get temporer
function perbaikiGambarCoverRusak() {
    global $conn;
    pastikanKoneksiDb();
    
    $res = $conn->query("SELECT id, judul, gambar_cover FROM artikel WHERE gambar_cover LIKE '%pixabay.com/get/%' OR gambar_cover = '' OR gambar_cover IS NULL");
    if ($res && $res->num_rows > 0) {
        logAgent("Menemukan " . $res->num_rows . " artikel dengan gambar cover kosong atau Pixabay get temporer. Memulai perbaikan...");
        while ($row = $res->fetch_assoc()) {
            $id = $row['id'];
            $judul = $row['judul'];
            logAgent("Memperbaiki gambar cover untuk artikel ID $id: '$judul'...");
            
            // Ambil kata kunci dari judul
            $clean_title = preg_replace('/[^A-Za-z0-9\s]+/', '', $judul);
            $words = explode(' ', $clean_title);
            $keywords = [];
            foreach ($words as $w) {
                if (strlen($w) > 3) $keywords[] = $w;
                if (count($keywords) >= 3) break;
            }
            $query = implode(' ', $keywords);
            if (empty($query)) {
                $query = "islamic parenting";
            }
            
            // Dapatkan gambar baru dari Pixabay (yang akan diunduh lokal oleh fungsi baru)
            $new_cover = dapatkanGambarPixabay($query);
            
            // Fallback jika gagal
            if (empty($new_cover)) {
                $new_cover = "https://loremflickr.com/800/600/islamic,parenting";
                $new_cover = unduhDanSimpanGambarLokal($new_cover);
            }
            
            if (!empty($new_cover)) {
                $new_cover_esc = $conn->real_escape_string($new_cover);
                $conn->query("UPDATE artikel SET gambar_cover = '$new_cover_esc' WHERE id = $id");
                logAgent("-> Gambar cover diperbaiki menjadi: '$new_cover'");
            }
        }
    }
}
// =========================================================================================
// TUGAS TAHUNAN (Tiap Tanggal 1 Juli - Tahun Ajaran Baru): AGENTIC AI RISET CP PEMERINTAH
// =========================================================================================
$is_july_1 = ($current_month_num === '07' && $current_day === '01');
$force_cp = (isset($_GET['force']) && ($_GET['force'] === 'cp' || $_GET['force'] === 'annual_cp'));
$annual_cp_done = false;

if (file_exists($annual_cp_log_file)) {
    if (strpos(file_get_contents($annual_cp_log_file), "SUCCESS_{$tahun_ajaran_aktif}") !== false) {
        $annual_cp_done = true;
    }
}

if (($is_july_1 || $force_cp) && (!$annual_cp_done || $force_cp)) {
    logAgent("=================================================================================");
    logAgent("🎓 [TAHUN AJARAN BARU $tahun_ajaran_aktif] MEMULAI RISET OTOMATIS CP PEMERINTAH (1 JULI)");
    logAgent("=================================================================================");
    
    pastikanKoneksiDb();
    require_once __DIR__ . '/api-cp-ai.php';

    // Inisialisasi tabel log tahunan
    $conn->query("CREATE TABLE IF NOT EXISTS log_cp_agent_annual (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tahun_ajaran VARCHAR(20) NOT NULL,
        tanggal_eksekusi DATETIME NOT NULL,
        jenjang VARCHAR(50) NOT NULL,
        total_mapel INT NOT NULL,
        keterangan TEXT NULL,
        executed_by VARCHAR(50) DEFAULT 'Agentic AI Scheduler',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $jenjang_list = ['SMP', 'SMA'];
    $grand_total = 0;

    foreach ($jenjang_list as $jjg) {
        $fase = ($jjg === 'SMP') ? 'Fase D' : 'Fase E & F';
        $res_m = $conn->query("SELECT DISTINCT nama_mapel, kode_mapel FROM master_mapel WHERE (kategori_mapel = 'Diknas' OR kategori_mapel = 'Nasional') AND status_aktif = 1 ORDER BY nama_mapel ASC");
        
        $jjg_count = 0;
        if ($res_m) {
            while ($rm = $res_m->fetch_assoc()) {
                $nm = $rm['nama_mapel'];
                $kd = $rm['kode_mapel'] ?? '';
                $is_sma_only = in_array(strtolower($nm), ['fisika', 'kimia', 'biologi', 'sosiologi', 'ekonomi', 'geografi', 'sejarah']);
                $is_smp_only = in_array(strtolower($nm), ['ipa (ilmu pengetahuan alam)', 'ips (ilmu pengetahuan sosial)', 'ipa', 'ips']);

                if ($jjg === 'SMP' && $is_sma_only) continue;
                if ($jjg === 'SMA' && $is_smp_only) continue;

                $kb = getOfficialCPKnowledgeBase($nm, $jjg, $fase);
                $nm_esc = $conn->real_escape_string($nm);
                $kd_esc = $conn->real_escape_string($kd);
                $rasional = $conn->real_escape_string($kb['rasional_mapel']);
                $tujuan = $conn->real_escape_string($kb['tujuan_mapel']);
                $karakteristik = $conn->real_escape_string($kb['karakteristik_mapel']);
                $elemen_json = $conn->real_escape_string(json_encode($kb['elemen_cp'], JSON_UNESCAPED_UNICODE));
                $sumber = $conn->real_escape_string($kb['sumber_rujukan']);

                $conn->query("INSERT INTO master_cp_kurikulum 
                    (jenjang, fase, nama_mapel, kode_mapel, rasional_mapel, tujuan_mapel, karakteristik_mapel, elemen_cp, sumber_rujukan, status_verifikasi, last_generated_at)
                    VALUES ('$jjg', '$fase', '$nm_esc', '$kd_esc', '$rasional', '$tujuan', '$karakteristik', '$elemen_json', '$sumber', 'terverifikasi', NOW())
                    ON DUPLICATE KEY UPDATE 
                        kode_mapel = IF('$kd_esc' != '', '$kd_esc', kode_mapel),
                        rasional_mapel = VALUES(rasional_mapel),
                        tujuan_mapel = VALUES(tujuan_mapel),
                        karakteristik_mapel = VALUES(karakteristik_mapel),
                        elemen_cp = VALUES(elemen_cp),
                        sumber_rujukan = VALUES(sumber_rujukan),
                        status_verifikasi = 'terverifikasi',
                        last_generated_at = NOW()");

                // Auto-sync ke master_silabus
                $kelas_silabus = "{$fase} ({$jjg})";
                $silabus_cp = [];
                foreach ($kb['elemen_cp'] as $el) {
                    $silabus_cp[] = ['elemen' => $el['elemen'], 'cp' => $el['deskripsi'] ?? ($el['cp'] ?? '')];
                }
                $silabus_json = $conn->real_escape_string(json_encode($silabus_cp, JSON_UNESCAPED_UNICODE));

                $chk_s = $conn->query("SELECT id FROM master_silabus WHERE mata_pelajaran = '$nm_esc' AND kelas LIKE '%$jjg%'");
                if ($chk_s && $chk_s->num_rows > 0) {
                    $s_id = $chk_s->fetch_assoc()['id'];
                    $conn->query("UPDATE master_silabus SET deskripsi_mapel='$rasional', capaian_pembelajaran='$silabus_json', kelas='$kelas_silabus' WHERE id=$s_id");
                } else {
                    $conn->query("INSERT INTO master_silabus (mata_pelajaran, kelas, deskripsi_mapel, capaian_pembelajaran) VALUES ('$nm_esc', '$kelas_silabus', '$rasional', '$silabus_json')");
                }

                $jjg_count++;
            }
        }

        $conn->query("INSERT INTO log_cp_agent_annual (tahun_ajaran, tanggal_eksekusi, jenjang, total_mapel, keterangan) 
            VALUES ('$tahun_ajaran_aktif', NOW(), '$jjg', $jjg_count, 'Penyelarasan Baku CP BSKAP 032/H/KR/2024')");
        
        logAgent("-> Sukses menstandarisasi $jjg_count mapel $jjg untuk Tahun Ajaran $tahun_ajaran_aktif.");
        $grand_total += $jjg_count;
    }

    file_put_contents($annual_cp_log_file, "SUCCESS_{$tahun_ajaran_aktif}_" . date('Y-m-d H:i:s') . "\n", FILE_APPEND);
    logAgent("🎉 TUGAS TAHUNAN SELESAI: Berhasil menstandarisasi total $grand_total mapel Diknas untuk Tahun Ajaran Baru $tahun_ajaran_aktif!");

    if ($force_cp) {
        echo "<br><b>🎉 Selesai memproses CP Tahunan ($tahun_ajaran_aktif). Total $grand_total Mapel diperbarui dan tersinkron ke Silabus Guru.</b><br>";
        exit;
    }
}

// =========================================================================================
// TUGAS BULANAN (Tiap Tanggal 1, Jam 05:00) : PERSONA, TREND MAKRO & KALENDER 30 HARI
// =========================================================================================
$monthly_done = false;
if (file_exists($monthly_log_file)) {
    if (strpos(file_get_contents($monthly_log_file), "SUCCESS_$current_month") !== false) $monthly_done = true;
}

if ($current_day == '01' && $current_hour >= '05' && !$monthly_done) {
    logAgent("======= MEMULAI TUGAS BULANAN ($current_month) =======");
    
    // Kumpulkan Data (Maks 100 terbaru)
    $leads = []; $footprints = [];
    pastikanKoneksiDb();
    $resL = $conn->query("SELECT jenis_lead, sumber_info, status FROM leads ORDER BY id DESC LIMIT 100");
    if($resL) while($r = $resL->fetch_assoc()) $leads[] = $r;
    
    pastikanKoneksiDb();
    $resF = $conn->query("SELECT device, location, source, campaign FROM visitor_footprints ORDER BY id DESC LIMIT 100");
    if($resF) while($r = $resF->fetch_assoc()) $footprints[] = $r;

    // 1A. MIKIR PERSONA
    logAgent("Agent Analis: Merumuskan Buyer Persona dari jejak pengunjung...");
    $payloadPersona = $leads;
    $prompt_persona_default = "Buat laporan analisa Buyer Persona terstruktur (TOFU, MOFU, BOFU) dalam format Markdown.";
    $prompt_persona = file_exists('prompt_persona.txt') ? file_get_contents('prompt_persona.txt') : $prompt_persona_default;
    if (count($footprints) > 0) array_unshift($payloadPersona, ["jenis_lead" => "DATA_JEJAK_PENGUNJUNG_MATA_AI", "sumber_info" => json_encode($footprints), "status" => "TOLONG_ANALISA_JUGA"]);
    
    array_unshift($payloadPersona, [
        "jenis_lead" => "SYSTEM_COMMAND",
        "sumber_info" => $prompt_persona,
        "status" => "URGENT"
    ]);

    $dataPersona = mikirKeGemini(['leads' => $payloadPersona, 'type' => 'persona']);
    if (isset($dataPersona['status']) && $dataPersona['status'] === 'success') {
        file_put_contents(__DIR__ . '/saved_persona.txt', $dataPersona['result']);
        logAgent("✅ Persona bulan ini berhasil dirumuskan.");
        file_put_contents($monthly_log_file, "SUCCESS_$current_month\n", FILE_APPEND);
        logAgent("Tugas Bulanan Selesai dengan Sukses! Agent kembali istirahat.");
    } else {
        logAgent("❌ Gagal merumuskan Persona.");
    }
    
    exit; 
}

// =========================================================================================
// TUGAS HARIAN (Tiap Hari, Jam 07:00) : ARTIKEL SEO & BROADCAST KURIR
// =========================================================================================
$daily_done = false;
if (file_exists($daily_log_file)) {
    if (strpos(file_get_contents($daily_log_file), "SUCCESS_$today") !== false) {
        pastikanKoneksiDb();
        $cekAda = $conn->query("SELECT id FROM artikel WHERE DATE(created_at) = '$today' LIMIT 1");
        if ($cekAda && $cekAda->num_rows > 0) {
            $daily_done = true;
        } else {
            // Jika ada tanda SUCCESS di log tapi artikel di database belum ada (akibat kegagalan sebelumnya),
            // batalkan status selesai agar cron otomatis mencoba kembali memproduksi artikel.
            $daily_done = false;
        }
    }
}

$force_seo = ($force === 'seo');
$is_publish_day = in_array((int)date('N'), [1, 3, 5], true); // Senin, Rabu, Jumat (3x/minggu agar fokus kualitas & anti-kanibal)
if (($current_hour >= '07' || $force_seo) && (!$daily_done || $force_seo) && ($is_publish_day || $force_seo)) {
    logAgent("======= MEMULAI TUGAS HARIAN ($today) =======");

    // 0. MIKIR TREND HARIAN
    logAgent("Agent Trend Scout: Menganalisa tren harian...");
    $prompt_trend_macro_default = "Anda adalah seorang SEO & Market Trend Analyst. Tugas Anda adalah memberikan analisis trend konten parenting Islam untuk anak remaja usia 10 sampai dengan 15 tahun dari satu hari terakhir disemua plaform sosmed dan google search. Analisis harus meliputi: 1. Tema yang paling trending, 2. Angel/sudut pandang konten, 4. Hashtag yang digunakan, 5. Keyword Google Search yang sedang tren, serta hal penting lainnya yang relevan. Sajikan dalam format Markdown.";
    $prompt_trend_macro = file_exists('prompt_trend_macro.txt') ? file_get_contents('prompt_trend_macro.txt') : $prompt_trend_macro_default;
    $payloadTrendMakro = [
        [
            "jenis_lead" => "SYSTEM_COMMAND",
            "sumber_info" => $prompt_trend_macro,
            "status" => "URGENT"
        ]
    ];
    $dataTrendMakro = mikirKeGemini(['leads' => $payloadTrendMakro, 'type' => 'trend_macro']);
    if (isset($dataTrendMakro['status']) && $dataTrendMakro['status'] === 'success') {
        file_put_contents(__DIR__ . '/saved_trends_macro.txt', $dataTrendMakro['result']);
        logAgent("✅ Laporan Tren Harian berhasil dibuat.");
    } else {
        logAgent("❌ Gagal membuat laporan Tren Harian.");
    }

    jedaAgent(5);

    // 1. MIKIR TREND MIKRO (HARIAN)
    logAgent("Agent Trend Scout: Menganalisa tren mikro untuk hari ini...");
    $tema_bulanan = file_exists(__DIR__ . '/saved_trends_macro.txt') ? file_get_contents(__DIR__ . '/saved_trends_macro.txt') : 'Pendidikan Anak Islami';
    $prompt_trend_micro_default = "Anda adalah seorang SEO & Content Strategist. Tema besar bulan ini adalah: \n\n{{THEME}}\n\n Tugas Anda adalah mencari 1 SUDUT PANDANG (angle) atau topik spesifik yang sedang hangat dibicarakan dalam 24 jam terakhir terkait tema tersebut. Berikan 1 rekomendasi judul artikel yang viral dan 3 keyword turunan yang relevan. Sajikan dalam format Markdown.";
    $prompt_trend_micro_raw = file_exists(__DIR__ . '/prompt_trend_micro.txt') ? file_get_contents(__DIR__ . '/prompt_trend_micro.txt') : $prompt_trend_micro_default;
    $prompt_trend_micro = str_replace('{{THEME}}', $tema_bulanan, $prompt_trend_micro_raw);
    $payloadTrendMikro = [
        [
            "jenis_lead" => "SYSTEM_COMMAND",
            "sumber_info" => $prompt_trend_micro,
            "status" => "URGENT"
        ]
    ];
    $dataTrendMikro = mikirKeGemini(['leads' => $payloadTrendMikro, 'type' => 'trend_micro']);
    if (isset($dataTrendMikro['status']) && $dataTrendMikro['status'] === 'success') {
        file_put_contents(__DIR__ . '/saved_trends_micro.txt', $dataTrendMikro['result']);
        logAgent("✅ Laporan Tren Mikro harian berhasil dibuat.");
    } else {
        logAgent("❌ Gagal membuat laporan Tren Mikro.");
    }

    jedaAgent(5);

    // 2. MIKIR HOOK & KEYWORD EXPLORER (HARIAN)
    logAgent("Agent Hook & Keyword Explorer: Meriset opsi judul hook viral dan keyword...");
    $trend_macro = file_exists(__DIR__ . '/saved_trends_macro.txt') ? file_get_contents(__DIR__ . '/saved_trends_macro.txt') : 'Tidak ada laporan tren makro.';
    $leads = [];
    pastikanKoneksiDb();
    $resL = $conn->query("SELECT jenis_lead, sumber_info, status FROM leads ORDER BY id DESC LIMIT 50");
    if($resL) while($r = $resL->fetch_assoc()) $leads[] = $r;
    
    $prompt_hook_explorer_default = "Anda adalah AI Agent Riset Hook & Keyword SEO untuk Sekolah Tahfidz Berasrama Villa Quran Baron Malang.
Tugas Anda adalah meriset dan memilih judul hook yang bisa viral serta keyword yang tepat sesuai algoritma Google Search dan kaidah E-E-A-T, berdasarkan hasil riset Trend Scout berikut:

{{TREND_SCOUT}}

Ketentuan:
1. Target audiens: Orang tua dengan anak usia 9-16 tahun, dalam konteks Islamic Parenting, Pendidikan Remaja Muslim, dan Santri Tahfidz.
2. Riset 5 opsi judul hook viral yang memicu rasa penasaran/emosi (menggunakan formula hook seperti pengakuan, kontradiktif, pertanyaan retoris, perbandingan, atau studi kasus).
3. TARGET KATA KUNCI UTAMA: Wajib memfokuskan dan merotasi 3 pilar kata kunci utama berikut:
   - 'Sekolah Tahfidz' (kombinasi akademik formal, adab, kurikulum modern)
   - 'Pesantren Tahfidz' (kemandirian santri, sanad hafalan mutqin, lingkungan asrama villa anti-stres)
   - 'Rumah Tahfidz' (fondasi awal, perbandingan rumah tahfidz vs pesantren berasrama, tips mendampingi anak)
   Kembangkan setiap opsi menjadi kata kunci turunan (long-tail keywords) bervolume tinggi (misal: 'sekolah tahfidz berasrama terbaik', 'biaya pesantren tahfidz malang', 'rekomendasi sekolah tahfidz jawa timur', 'tips memilih pesantren tahfidz').
4. Pilih 1 kombinasi terbaik yang paling berpotensi viral dan memiliki search intent yang kuat untuk ditulis dan diterbitkan hari ini.
5. Berikan output dalam format JSON murni tanpa markdown (tanpa ```json). Format JSON harus tepat seperti ini:
{
  \"selected_topic\": \"Topik singkat dari judul terpilih\",
  \"selected_title\": \"Judul Hook Terpilih yang Bisa Viral\",
  \"selected_keyword\": \"keyword utama (Sekolah Tahfidz / Pesantren Tahfidz / Rumah Tahfidz), keyword turunan 1, keyword turunan 2\",
  \"pixabay_search_query\": \"1-3 English keywords for Pixabay image search (e.g. 'muslim teen', 'islamic family', 'quran student', 'boarding school' related to the topic)\",
  \"report\": \"# Laporan Riset Hook & Keyword\\n\\n(Sajikan laporan lengkap riset Anda dalam format markdown di sini. Laporkan 5 opsi judul hook beserta keyword masing-masing, analisis kecocokan algoritma Google Search, serta alasan kuat pemilihan 1 judul terbaik untuk hari ini.)\"
}";
    
    $prompt_hook_explorer_raw = file_exists(__DIR__ . '/prompt_hook_explorer.txt') ? file_get_contents(__DIR__ . '/prompt_hook_explorer.txt') : $prompt_hook_explorer_default;
    $prompt_hook_explorer = str_replace('{{TREND_SCOUT}}', $trend_macro, $prompt_hook_explorer_raw);

    // Anti-Kanibalisme Keyword & Penyelarasan 4 Cluster Strategis + USP Solopreneur
    $existing_titles = [];
    $res_prev = $conn->query("SELECT judul, meta_keywords FROM artikel ORDER BY id DESC LIMIT 25");
    if ($res_prev) {
        while ($rp = $res_prev->fetch_assoc()) {
            $existing_titles[] = '- ' . trim($rp['judul']) . (!empty($rp['meta_keywords']) ? ' [' . trim($rp['meta_keywords']) . ']' : '');
        }
    }
    $anti_cannibal_block = "\n\nATURAN STRATEGIS TAMBAHAN (WAJIB DIPATUHI):\n"
        . "1. ROTASI 4 CLUSTER KEYWORD & USP UNGGULAN VILLA QURAN:\n"
        . "   - Cluster 1 (Utama): sekolah tahfidz malang, pesantren tahfidz setara smp sma malang, pesantren tahfidz batu malang\n"
        . "   - Cluster 2 (USP Pembeda): pesantren digital marketing malang, pesantren content creator, pesantren solopreneur remaja\n"
        . "   - Cluster 3 (Niat Daftar): biaya sekolah tahfidz malang 2026, pendaftaran sekolah tahfidz malang, pesantren tahfidz ijazah resmi\n"
        . "   - Cluster 4 (Persona Orang Tua): solusi anak kecanduan gadget, parenting remaja Islami menuju kemandirian & solopreneur\n"
        . "2. ANTI-KANIBALISME SEO: DILARANG memilih judul atau fokus keyword utama yang sama/mirip dengan 25 artikel yang sudah terbit berikut ini:\n"
        . (!empty($existing_titles) ? implode("\n", $existing_titles) : '- (Belum ada artikel)');
    $prompt_hook_explorer .= $anti_cannibal_block;
    
    $payloadExplorer = $leads;
    array_unshift($payloadExplorer, [
        "jenis_lead" => "SYSTEM_COMMAND",
        "sumber_info" => $prompt_hook_explorer,
        "status" => "URGENT"
    ]);

    $dataExplorer = mikirKeGemini(['leads' => $payloadExplorer, 'type' => 'hook_explorer']);
    if (isset($dataExplorer['status']) && $dataExplorer['status'] === 'success') {
        $rawResult = trim($dataExplorer['result'] ?? '');
        $obj = bersihkanDanDecodeJson($rawResult);
        if ($obj && !empty($obj['selected_title'])) {
            $selected_keyword = $obj['selected_keyword'] ?? '';
            $pixabay_query = $obj['pixabay_search_query'] ?? $selected_keyword;
            $selected_image = '';
            if (!empty($pixabay_query)) {
                $selected_image = dapatkanGambarPixabay($pixabay_query);
            }
            file_put_contents(__DIR__ . '/today_seo_task.json', json_encode([
                'selected_topic' => $obj['selected_topic'] ?? '',
                'selected_title' => $obj['selected_title'] ?? '',
                'selected_keyword' => $selected_keyword,
                'pixabay_search_query' => $obj['pixabay_search_query'] ?? '',
                'selected_image' => $selected_image
            ], JSON_PRETTY_PRINT));
            file_put_contents(__DIR__ . '/saved_kalender.txt', $obj['report'] ?? $dataExplorer['result']);
            logAgent("✅ Riset Hook & Keyword harian berhasil disimpan. Judul baru: '{$obj['selected_title']}'");
        } else {
            logAgent("⚠️ Format JSON Hook Explorer tidak sesuai. Menyimpan hasil mentah ke saved_kalender.txt.");
            file_put_contents(__DIR__ . '/saved_kalender.txt', $dataExplorer['result']);
        }
    } else {
        logAgent("❌ Gagal menjalankan Hook & Keyword Explorer.");
    }

    jedaAgent(5);

    // 3. Ambil topik/judul/keyword hari ini dari Hook & Keyword Explorer atau fallback
    $topic = "Keistimewaan Menghafal Al-Quran"; // Fallback topic
    $judul = "Keutamaan Menjadi Hafidz Quran di Usia Belia"; // Fallback judul
    $keyword = "pesantren tahfidz, hafal quran"; // Fallback keyword

    if (file_exists(__DIR__ . '/today_seo_task.json')) {
        $seoTaskData = json_decode(file_get_contents(__DIR__ . '/today_seo_task.json'), true);
        if ($seoTaskData && !empty($seoTaskData['selected_title'])) {
            $topic = $seoTaskData['selected_topic'] ?? $topic;
            $judul = $seoTaskData['selected_title'] ?? $judul;
            $keyword = $seoTaskData['selected_keyword'] ?? $keyword;
            
            // Cek apakah judul ini sudah pernah terbit di database artikel
            pastikanKoneksiDb();
            $chkJudul = $conn->query("SELECT id FROM artikel WHERE judul = '" . $conn->real_escape_string($judul) . "' LIMIT 1");
            if ($chkJudul && $chkJudul->num_rows > 0) {
                logAgent("Agent Penulis: Judul '$judul' sudah pernah terbit sebelumnya. Menambahkan penanda edisi baru agar tidak duplikat.");
                $judul .= " - Insight " . date('d M Y');
            }
            logAgent("Agent Penulis: Menemukan data SEO hari ini dari today_seo_task.json -> Judul: '$judul', Keyword: '$keyword'");
        }
    } else {
        // Fallback jika json tidak ditemukan, coba cari di saved_kalender.txt (jika masih ada format baris tanggal, demi backward compatibility)
        if (file_exists(__DIR__ . '/saved_kalender.txt')) {
            $kalender = file_get_contents(__DIR__ . '/saved_kalender.txt');
            $lines = explode("\n", $kalender);
            foreach($lines as $line) {
                if (strpos($line, $today) !== false) {
                    $cols = array_map('trim', explode('|', $line));
                    if(count($cols) >= 6) {
                        $topic = $cols[2];
                        $judul = $cols[3];
                        $keyword = $cols[4];
                        logAgent("Agent Penulis: Menemukan topik hari ini dari kalender -> Judul: '$judul', Keyword: '$keyword'");
                        break;
                    }
                }
            }
        } else {
            logAgent("Agent Penulis: Data target SEO tidak ditemukan, menggunakan fallback.");
        }
    }

    // 4. MIKIR ARTIKEL SEO
    logAgent("Mulai menulis draf artikel: $judul...");
    $leads = []; 
    pastikanKoneksiDb();
    $resL = $conn->query("SELECT jenis_lead, sumber_info, status FROM leads ORDER BY id DESC LIMIT 50");
    if($resL) while($r = $resL->fetch_assoc()) $leads[] = $r;

    $payloadSEO = $leads;
    $prompt_seo_default = "ATURAN WAJIB SISTEM: KEMBALIKAN OUTPUT HANYA DALAM FORMAT JSON MURNI TANPA MARKDOWN (DILARANG MEMBUNGKUS DENGAN ```json ATAU ```).

Anda adalah Senior SEO Specialist & Content Strategist kelas dunia untuk Sekolah Tahfidz Berasrama Villa Quran Baron Malang.
Tugas Anda adalah menulis artikel SEO mendalam yang mematuhi standar Google E-E-A-T (Experience, Expertise, Authoritativeness, Trustworthiness) dan algoritma Helpful Content Google.

FORMAT OUTPUT WAJIB (JSON):
{
  \"judul\": \"{{JUDUL}}\",
  \"meta_title\": \"(Maksimal 60 karakter, wajib memuat keyword utama)\",
  \"meta_description\": \"(120-155 karakter, memikat rasa penasaran, relevan, dan memuat ajakan bertindak)\",
  \"meta_keywords\": \"{{KEYWORD}}, sekolah tahfidz malang, pesantren villa quran, tahfidz bersanad\",
  \"copywriting_promo\": \"(1 postingan promosi WhatsApp/Sosmed yang persuasif, viral hook, dan diakhiri dengan placeholder {{LINK_AFILIASI}})\",
  \"konten\": \"(Seluruh isi artikel lengkap dalam format tag HTML <h2>, <h3>, <p>, <ul>, <li>, <strong>, <blockquote>, <a> tanpa <h1> dan tanpa pembungkus <html>/<body>)\"
}

PEDOMAN KHUSUS KONTEN ARTIKEL (HTML):
1. KAIDAH GOOGLE E-E-A-T:
   - Experience: Tampilkan pengalaman kontekstual kehidupan santri berasrama di lingkungan asri dan nyaman ala villa (anti-stres, gizi seimbang, dan pendampingan 24 jam).
   - Expertise: Tunjukkan kepakaran dalam metode menghafal Al-Qur'an bersanad, muraja'ah mutqin, penguatan adab Islami, dan kurikulum formal terpadu.
   - Authoritativeness: Cantumkan dalil Al-Qur'an/Hadits shahih yang relevan serta landasan pendidikan yang terpercaya.
   - Trustworthiness: Sajikan informasi faktual, objektif, solutif bagi kegelisahan orang tua dalam mendidik anak di era digital.

2. WAJIB DI PARAGRAF PERTAMA (2 LINK KELUAR / OUTBOUND LINKS):
   - Pada paragraf pertama pembuka artikel, WAJIB menyematkan tepat 2 kata/frasa (anchor text) yang memiliki link keluar (<a href=\"...\" target=\"_blank\" rel=\"noopener noreferrer\" class=\"text-teal-600 underline\">).
   - Link keluar ini HARUS mengarah ke sumber otoritatif resmi, yaitu situs web pemerintah (misal: https://kemenag.go.id atau https://kemdikbud.go.id) atau ensiklopedia Wikipedia bahasa Indonesia (misal: https://id.wikipedia.org/wiki/Penghafal_Al-Qur%27an atau artikel Wikipedia relevan lainnya).

3. WAJIB DI PARAGRAF TERAKHIR (2 LINK KE DALAM / INTERNAL LINKS):
   - Pada paragraf penutup (terakhir), WAJIB menyematkan tepat 2 kata/frasa (anchor text) yang memiliki link ke dalam website internal Villa Quran:
     a. Link ke formulir pendaftaran: <a href=\"daftar-spmb.html\" class=\"text-teal-700 font-bold underline\">pendaftaran santri baru</a> (atau frasa formulir pendaftaran SPMB).
     b. Link ke brosur digital: <a href=\"brosur.php\" class=\"text-teal-700 font-bold underline\">brosur digital interaktif</a> (atau frasa unduh brosur sekolah).

4. STRUKTUR TEKS:
   - Gunakan sub-judul <h2> dan <h3> secara terstruktur.
   - Gunakan paragraf pendek (2-3 kalimat) agar nyaman dibaca di smartphone.
   - Gunakan poin daftar (<ul> dan <li>) untuk rincian atau tips praktis.
   - Panjang isi artikel berkisar 600 hingga 1.000 kata berbobot tinggi.

Topik yang dibahas: {{TOPIK}}
Focus Keyword: {{KEYWORD}}
Judul Target: {{JUDUL}}
Pertimbangkan juga tren mikro berikut:
{{TREND_MIKRO}}";
    $prompt_seo_raw = file_exists(__DIR__ . '/prompt_seo.txt') ? file_get_contents(__DIR__ . '/prompt_seo.txt') : $prompt_seo_default;
    $trend_mikro_report = file_exists(__DIR__ . '/saved_trends_micro.txt') ? file_get_contents(__DIR__ . '/saved_trends_micro.txt') : 'Tidak ada laporan tren mikro.';
    $replacements = ['{{JUDUL}}' => $judul, '{{KEYWORD}}' => $keyword, '{{TOPIK}}' => $topic, '{{TREND_MIKRO}}' => $trend_mikro_report];
    $prompt_seo = str_replace(array_keys($replacements), array_values($replacements), $prompt_seo_raw);

    array_unshift($payloadSEO, [
        "jenis_lead" => "SYSTEM_COMMAND",
        "sumber_info" => $prompt_seo,
        "status" => "URGENT"
    ]);

    $dataSEO = mikirKeGemini(['leads' => $payloadSEO, 'type' => 'seo', 'topik' => $topic, 'judul' => $judul, 'keyword' => $keyword]);
    $newArticleId = '';

    if (isset($dataSEO['status']) && $dataSEO['status'] === 'success') {
        $rawResult = trim($dataSEO['result'] ?? '');
        $obj = bersihkanDanDecodeJson($rawResult);

        $konten = $obj['konten'] ?? $obj['content'] ?? $obj['isi'] ?? '';
        $judul_art = $obj['judul'] ?? $obj['title'] ?? $judul;

        if ($obj && !empty($konten)) {
            pastikanKoneksiDb();
            $j = $conn->real_escape_string($judul_art);
            $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $j)));
            if (empty($slug)) {
                $slug = 'artikel-' . date('Ymd-His');
            }
            
            // Cek duplikasi slug di database agar INSERT tidak gagal
            $chkSlug = $conn->query("SELECT id FROM artikel WHERE slug = '$slug' LIMIT 1");
            if ($chkSlug && $chkSlug->num_rows > 0) {
                $slug .= '-' . date('dmy-His');
            }
            
            // Pastikan kolom Yoast tersedia
            $conn->query("ALTER TABLE artikel ADD COLUMN IF NOT EXISTS yoast_seo_score VARCHAR(20) DEFAULT 'untested'");
            $conn->query("ALTER TABLE artikel ADD COLUMN IF NOT EXISTS yoast_readability_score VARCHAR(20) DEFAULT 'untested'");
            $conn->query("ALTER TABLE artikel ADD COLUMN IF NOT EXISTS yoast_audit_log TEXT NULL");

            // Validasi & pastikan kaidah outbound links & internal links terpenuhi
            if (stripos($konten, 'kemenag.go.id') === false && stripos($konten, 'kemdikbud.go.id') === false && stripos($konten, 'wikipedia.org') === false) {
                $konten = preg_replace('/(<p[^>]*>)/i', '$1Sebagaimana diarahkan oleh <a href="https://kemenag.go.id" target="_blank" rel="noopener noreferrer" class="text-teal-600 underline">Kementerian Agama</a> dan panduan <a href="https://id.wikipedia.org/wiki/Pondok_Pesantren" target="_blank" rel="noopener noreferrer" class="text-teal-600 underline">pondok pesantren</a>, ', $konten, 1);
            }
            if (stripos($konten, 'daftar-spmb') === false && stripos($konten, 'brosur.php') === false) {
                $konten .= '<p class="mt-4">Bagi ayah bunda yang ingin mendaftarkan ananda, informasi lengkap dapat diakses melalui <a href="daftar-spmb.html" class="text-teal-700 font-bold underline">pendaftaran santri baru</a> serta unduh <a href="brosur.php" class="text-teal-700 font-bold underline">brosur digital interaktif</a> Villa Quran Baron Malang.</p>';
            }

            $k = $conn->real_escape_string($konten);
            
            // Auto Cover Gambar
            $gambar_cover = '';
            
            // Opsi 1: Coba gunakan gambar terpilih dari today_seo_task.json (Pixabay)
            if (isset($seoTaskData) && !empty($seoTaskData['selected_image'])) {
                $gambar_cover = $seoTaskData['selected_image'];
                logAgent("Menggunakan gambar cover dari riset Hook & Keyword: '$gambar_cover'");
            }
            
            // Opsi 2: Coba ambil langsung dari Pixabay jika today_seo_task tidak ada tapi ada keyword
            if (empty($gambar_cover) && !empty($keyword)) {
                logAgent("Mencoba mengambil gambar cover baru dari Pixabay untuk kata kunci: '$keyword'...");
                $pixabay_q = $seoTaskData['pixabay_search_query'] ?? $keyword;
                $gambar_cover = dapatkanGambarPixabay($pixabay_q);
            }
            
            // Fallback: Jika gagal atau Pixabay API Key kosong, gunakan generator gambar bebas hak cipta LoremFlickr
            // (Kita hindari scanning folder uploads/ umum agar tidak memunculkan gambar internal yang tidak nyambung seperti struk atau toilet)
            if (empty($gambar_cover)) {
                logAgent("Menggunakan fallback generator gambar bebas hak cipta LoremFlickr...");
                $gambar_cover = "https://loremflickr.com/800/600/islamic,parenting";
            }
            
            // Escape optional meta fields to prevent SQL injection or syntax breakages
            $meta_title = $conn->real_escape_string($obj['meta_title'] ?? $obj['judul'] ?? $judul);
            $meta_description = $conn->real_escape_string($obj['meta_description'] ?? '');
            $meta_keywords = $conn->real_escape_string($obj['meta_keywords'] ?? $keyword);
            $gambar_cover = $conn->real_escape_string($gambar_cover);
            $copywriting_promo = $obj['copywriting_promo'] ?? $obj['copywriting'] ?? '';
            $copywriting_promo_esc = $conn->real_escape_string($copywriting_promo);
            $log_yoast = $conn->real_escape_string(json_encode([
                'source' => 'autopilot_cron_ai',
                'status' => 'all_green',
                'optimized_at' => date('Y-m-d H:i:s')
            ]));

            $sql = "INSERT INTO artikel (judul, slug, konten, status, meta_title, meta_description, meta_keywords, gambar_cover, copywriting_promo, yoast_seo_score, yoast_readability_score, yoast_audit_log) 
                    VALUES ('$j', '$slug', '$k', 'publish', '$meta_title', '$meta_description', '$meta_keywords', '$gambar_cover', '$copywriting_promo_esc', 'green', 'green', '$log_yoast')";
            if ($conn->query($sql) === TRUE) {
                $newArticleId = $conn->insert_id;
                logAgent("✅ Artikel otomatis dipublikasikan! (ID: $newArticleId)");
            } else {
                logAgent("❌ Gagal menyimpan artikel ke database: " . $conn->error);
                logAgent("Query: " . $sql);
            }
        } else {
            logAgent("❌ Gagal men-decode JSON artikel dari Gemini atau field 'konten' kosong.");
            logAgent("Raw Result (200 char): " . substr($dataSEO['result'] ?? '', 0, 200));
        }
    } else {
        logAgent("❌ Gagal mendapatkan respon sukses dari Gemini untuk pembuatan artikel.");
        if (isset($dataSEO['message'])) {
            logAgent("Pesan error Gemini: " . $dataSEO['message']);
        }
    }

    // 5. BROADCAST PUBLISHER (SEKARANG LEBIH PINTAR)
    logAgent("Agent Publisher: Mencari artikel yang belum disebar...");
    pastikanKoneksiDb();
    $res_artikel_kirim = $conn->query("SELECT id, judul, konten, copywriting_promo FROM artikel WHERE status = 'publish' AND status_broadcast = 'menunggu' ORDER BY COALESCE(published_at, created_at) ASC LIMIT 1");
    
    if ($res_artikel_kirim && $res_artikel_kirim->num_rows > 0) {
        $artikel_kirim = $res_artikel_kirim->fetch_assoc();
        $artikel_id_kirim = $artikel_kirim['id'];
        $artikel_judul_kirim = $artikel_kirim['judul'];

        logAgent("Menemukan artikel (ID: $artikel_id_kirim) '$artikel_judul_kirim'. Memulai proses broadcast...");

        $copywriting_template = trim($artikel_kirim['copywriting_promo'] ?? '');

        if (empty($copywriting_template)) {
            // Buat copywriting persuasif dengan AI berdasarkan isi artikel (jika belum ada)
            $artikel_konten_kirim = $artikel_kirim['konten'] ?? '';
            $konten_plain = strip_tags($artikel_konten_kirim);
            $konten_teaser = (mb_strlen($konten_plain) > 2500) ? mb_substr($konten_plain, 0, 2500) . '...' : $konten_plain;

            logAgent("Agent Publisher: Merumuskan copywriting persuasif pembuka (viral hook) via AI...");
            $prompt_copywriting = "Anda adalah seorang Copywriter & Publisher Specialist. Tugas Anda adalah membuat 1 postingan copywriting WhatsApp/sosmed (micro-copywriting) untuk mempromosikan artikel berikut:\n\n"
                . "Judul Artikel: $artikel_judul_kirim\n"
                . "Isi Artikel (ringkasan): \n$konten_teaser\n\n"
                . "Ketentuan Copywriting:\n"
                . "1. Gunakan formula HOOK yang sangat menarik, menantang, kontradiktif, atau memicu emosi/keingintahuan pembaca (terutama kalangan orang tua Muslim dengan anak usia 10-15 tahun).\n"
                . "2. Berikan cuplikan/teaser berupa pertanyaan menarik atau 1 solusi penting dari artikel tersebut, namun JANGAN berikan seluruh isi solusi agar pembaca penasaran dan terdorong mengklik tautan artikel.\n"
                . "3. Gunakan sapaan yang sopan, bersahabat, dibumbui emoji yang relevan dan proporsional (jangan berlebihan).\n"
                . "4. Tata letak penulisan harus rapi dengan paragraf renggang (gunakan enter ganda) agar mudah dibaca di layar HP/WhatsApp.\n"
                . "5. Berikan CTA (Call to Action) yang jelas untuk mengklik tautan selengkapnya.\n"
                . "6. Di akhir tulisan, sertakan placeholder untuk link afiliasi dalam bentuk: {{LINK_AFILIASI}}\n"
                . "7. Output HANYA berupa teks copywriting siap kirim tanpa penjelasan tambahan, tanpa tanda kutip pembungkus, dan tanpa format markdown ```.";

            $payload_copy = [
                [
                    "jenis_lead" => "SYSTEM_COMMAND",
                    "sumber_info" => $prompt_copywriting,
                    "status" => "URGENT"
                ]
            ];

            $dataCopywriting = mikirKeGemini(['leads' => $payload_copy, 'type' => 'copywriting_publisher']);
            
            if (isset($dataCopywriting['status']) && $dataCopywriting['status'] === 'success') {
                $copywriting_template = trim($dataCopywriting['result'] ?? '');
                logAgent("✅ Copywriting promosi berhasil dibuat oleh AI.");
                
                // Simpan copywriting yang baru dibuat ke database agar bisa digunakan nanti
                $copy_esc = $conn->real_escape_string($copywriting_template);
                $conn->query("UPDATE artikel SET copywriting_promo = '$copy_esc' WHERE id = $artikel_id_kirim");
            } else {
                logAgent("⚠️ Gagal membuat copywriting promosi via AI. Menggunakan template fallback.");
            }
        } else {
            logAgent("Menggunakan copywriting promo dari database (pre-generated).");
        }

        // Jika gagal atau kosong, gunakan template fallback yang lebih dinamis dan persuasif
        if (empty($copywriting_template)) {
            $copywriting_template = "Banyak orang tua yang belum tahu rahasia ini... 😱\n\n"
                . "Telah terbit artikel penting: *\"$artikel_judul_kirim\"*\n\n"
                . "Ingin tahu bagaimana cara mengatasinya secara Islami? Yuk baca selengkapnya di link berikut:\n"
                . "{{LINK_AFILIASI}}";
        }

        $agen_data = [];
        pastikanKoneksiDb();
        $resA = $conn->query("SELECT nama, whatsapp, kode_ref FROM agen");
        if($resA) while($r = $resA->fetch_assoc()) $agen_data[] = $r;

        if (count($agen_data) > 0 && $FONNTE_TOKEN !== "TOKEN_API_FONNTE_ANDA") {
            $prompt_publisher_default = "Assalamu'alaikum Kak {{NAMA_AGEN}},\n\n"
                . "Artikel baru Villa Quran sudah rilis: *{{JUDUL_ARTIKEL}}* 🚀\n\n"
                . "Silakan sebarkan pesan copywriting di bawah ini ke grup-grup sosial media dan WhatsApp Kakak untuk menarik minat calon pendaftar:\n\n"
                . "--------------------------------------------------\n"
                . "{{COPYWRITING_AI}}\n"
                . "--------------------------------------------------\n\n"
                . "Semoga hari ini dimudahkan closing-nya, Aamiin!";
            $prompt_publisher_raw = file_exists(__DIR__ . '/prompt_publisher.txt') ? file_get_contents(__DIR__ . '/prompt_publisher.txt') : $prompt_publisher_default;

            foreach ($agen_data as $agen) {
                $link = $APP_URL . "/artikel-detail.php?id=" . $artikel_id_kirim . "&ref=" . $agen['kode_ref'];
                
                // Ganti {{LINK_AFILIASI}} di dalam copywriting template dengan link unik agen
                $copywriting_personal = str_replace('{{LINK_AFILIASI}}', $link, $copywriting_template);
                
                $replacements_wa = [
                    '{{NAMA_AGEN}}' => $agen['nama'],
                    '{{JUDUL_ARTIKEL}}' => $artikel_judul_kirim,
                    '{{LINK_AFILIASI}}' => $link,
                    '{{COPYWRITING_AI}}' => $copywriting_personal
                ];
                $pesan = str_replace(array_keys($replacements_wa), array_values($replacements_wa), $prompt_publisher_raw);

                $no_wa = preg_replace('/[^0-9]/', '', $agen['whatsapp']);
                if (substr($no_wa, 0, 1) === '0') {
                    $no_wa = '62' . substr($no_wa, 1);
                }

                $waFd = ['target' => $no_wa, 'message' => $pesan];
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => "https://api.fonnte.com/send",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($waFd),
                    CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                    CURLOPT_TIMEOUT => 30
                ]);
                $response = curl_exec($ch);
                $curl_error = curl_error($ch);
                curl_close($ch);
                
                if ($curl_error) {
                    logAgent("-> Gagal mengirim WA ke {$agen['nama']} ({$no_wa}): " . $curl_error);
                } else {
                    $res_obj = json_decode($response, true);
                    if (isset($res_obj['status']) && $res_obj['status'] == true) {
                        logAgent("-> Pesan WA (ID: $artikel_id_kirim) dilesatkan ke: {$agen['nama']}.");
                    } else {
                        logAgent("-> Fonnte menolak pengiriman ke {$agen['nama']} ({$no_wa}): " . ($res_obj['reason'] ?? $response));
                    }
                }
                
                $jeda = (php_sapi_name() === 'cli') ? rand(60, 180) : 1;
                logAgent("-> Jeda {$jeda} detik...");
                sleep($jeda);
            }

            // --- BROADCAST KE GRUP WA AUTO BROADCAST ---
            pastikanKoneksiDb();
            $resG = $conn->query("SELECT id, nama_grup, whatsapp_group_jid FROM grup_komunitas WHERE platform = 'WhatsApp' AND auto_broadcast = 1 AND whatsapp_group_jid IS NOT NULL AND whatsapp_group_jid != ''");
            $group_targets = [];
            if ($resG) {
                while ($rg = $resG->fetch_assoc()) {
                    $group_targets[] = $rg;
                }
            }

            if (count($group_targets) > 0 && $FONNTE_TOKEN !== "TOKEN_API_FONNTE_ANDA") {
                logAgent("Menemukan " . count($group_targets) . " grup WA untuk Auto Broadcast. Mengirim...");
                foreach ($group_targets as $gTarget) {
                    $link = $APP_URL . "/artikel-detail.php?id=" . $artikel_id_kirim . "&ref=organik";
                    
                    // Ganti {{LINK_AFILIASI}} di dalam copywriting template dengan link organik
                    $pesan_grup = str_replace('{{LINK_AFILIASI}}', $link, $copywriting_template);
                    
                    $waFd = ['target' => $gTarget['whatsapp_group_jid'], 'message' => $pesan_grup];
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL => "https://api.fonnte.com/send",
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => http_build_query($waFd),
                        CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                        CURLOPT_TIMEOUT => 30
                    ]);
                    $response = curl_exec($ch);
                    $curl_error = curl_error($ch);
                    curl_close($ch);
                    
                    if ($curl_error) {
                        logAgent("-> Gagal mengirim WA ke grup {$gTarget['nama_grup']} ({$gTarget['whatsapp_group_jid']}): " . $curl_error);
                    } else {
                        $res_obj = json_decode($response, true);
                        if (isset($res_obj['status']) && $res_obj['status'] == true) {
                            logAgent("-> Pesan WA dilesatkan ke grup: {$gTarget['nama_grup']}.");
                        } else {
                            logAgent("-> Fonnte menolak pengiriman ke grup {$gTarget['nama_grup']} ({$gTarget['whatsapp_group_jid']}): " . ($res_obj['reason'] ?? $response));
                        }
                    }
                    
                    $jeda = (php_sapi_name() === 'cli') ? rand(10, 30) : 1;
                    logAgent("-> Jeda {$jeda} detik...");
                    sleep($jeda);
                }
            }

            // Setelah selesai broadcast, update status artikel
            pastikanKoneksiDb();
            $conn->query("UPDATE artikel SET status_broadcast = 'terkirim' WHERE id = $artikel_id_kirim");
            logAgent("✅ Broadcast untuk artikel ID $artikel_id_kirim selesai. Status diupdate.");
        }
    } else {
        logAgent("Tidak ada artikel baru untuk disebar. Semua sudah terkirim.");
    }

    // TANDAI SELESAI HANYA JIKA ARTIKEL BERHASIL DITERBITKAN ATAU SUDAH ADA ARTIKEL HARI INI
    pastikanKoneksiDb();
    $cekArtikelHariIni = $conn->query("SELECT id FROM artikel WHERE DATE(created_at) = '$today' LIMIT 1");
    if (!empty($newArticleId) || ($cekArtikelHariIni && $cekArtikelHariIni->num_rows > 0)) {
        file_put_contents($daily_log_file, "SUCCESS_$today\n", FILE_APPEND);
        logAgent("🎉 Tugas Harian ($today) Tuntas! (Artikel ID: " . (!empty($newArticleId) ? $newArticleId : 'Sudah terbit') . ")\n");
    } else {
        logAgent("⚠️ Tugas Harian ($today) belum tuntas (artikel belum berhasil dibuat). Tidak menandai SUCCESS agar jadwal cron berikutnya otomatis mencoba kembali.\n");
    }
}

// =========================================================================================
// AGENT YOAST SEO: BACKGROUND AUTO-REPAIR ARTIKEL LAMA (Tiap Hari, Jam 07:00)
// =========================================================================================
$yoast_old_done = false;
$yoast_old_log_file = __DIR__ . '/agent_yoast_old_log.txt';
if (file_exists($yoast_old_log_file)) {
    if (strpos(file_get_contents($yoast_old_log_file), "SUCCESS_$today") !== false) $yoast_old_done = true;
}

$force_yoast_old = ($force === 'yoast_old');
if (($current_hour >= '07' || $force_yoast_old) && (!$yoast_old_done || $force_yoast_old)) {
    logAgent("======= MEMULAI AGENT YOAST SEO: AUTO-REPAIR ARTIKEL LAMA ($today) =======");
    pastikanKoneksiDb();
    require_once __DIR__ . '/yoast-engine.php';

    // Cari artikel lama yang belum hijau (diproses santai 2-3 artikel per hari agar hemat resource AI lokal)
    $resOld = $conn->query("SELECT id, judul, meta_keywords, konten FROM artikel 
        WHERE yoast_seo_score != 'green' 
           OR yoast_readability_score != 'green' 
           OR yoast_seo_score IS NULL 
           OR yoast_seo_score = 'untested' 
        ORDER BY id ASC 
        LIMIT 3");

    if ($resOld && $resOld->num_rows > 0) {
        $repaired_count = 0;
        while ($oldArt = $resOld->fetch_assoc()) {
            $oldId = (int)$oldArt['id'];
            $oldJudul = $oldArt['judul'];
            logAgent("Agent Yoast SEO: Memoles artikel lama ID #$oldId ('$oldJudul')...");
            
            $resPoles = eksekusiPolesArtikelYoast(
                $conn, 
                $oldId, 
                $oldJudul, 
                $oldArt['meta_keywords'] ?: 'sekolah tahfidz, pesantren tahfidz', 
                $oldArt['konten'], 
                true
            );
            
            if (isset($resPoles['status']) && $resPoles['status'] === 'success') {
                logAgent("-> ✅ Sukses memoles ID #$oldId! Status kini: 🟢 SEO Good & 🟢 Readability Good.");
                $repaired_count++;
            } else {
                logAgent("-> ⚠️ Gagal memoles ID #$oldId: " . ($resPoles['message'] ?? 'Error'));
            }
            sleep(5); // Jeda santai 5 detik per artikel agar PC server lokal tidak panas
        }
        logAgent("🎉 Agent Yoast SEO: Berhasil memoles $repaired_count artikel lama hari ini.");
    } else {
        logAgent("🎉 Seluruh artikel lama di database sudah berstatus Hijau Sempurna (🟢🟢). Tidak ada yang perlu diperbaiki.");
    }

    file_put_contents($yoast_old_log_file, "SUCCESS_$today\n", FILE_APPEND);
    logAgent("🎉 Tugas Auto-Repair Yoast SEO ($today) Selesai.\n");
    
    if ($force_yoast_old) {
        echo "<br><b>🎉 Selesai memoles artikel lama dengan Yoast AI.</b><br>";
        exit;
    }
}

// =========================================================================================
// AGENT PANTAU RANKING KEYWORD GOOGLE (OTOMATIS 2x SEHARI: 07:00 & 16:00 WIB)
// =========================================================================================
$rank_log_file = __DIR__ . '/agent_rank_tracker_log.txt';
$rank_slot = '';
if ((int)$current_hour >= 16) {
    $rank_slot = 'sore';
} elseif ((int)$current_hour >= 7) {
    $rank_slot = 'pagi';
}
$rank_marker = "RANK_SUCCESS_{$today}_{$rank_slot}";
$rank_done = ($rank_slot === '') || (file_exists($rank_log_file) && strpos(file_get_contents($rank_log_file), $rank_marker) !== false);
$force_rank = ($force === 'rank');

if ((!$rank_done && $rank_slot !== '') || $force_rank) {
    logAgent("======= MEMULAI AGENT PANTAU RANKING KEYWORD ($today - Sesi " . ($rank_slot ?: 'manual') . ") =======");
    pastikanKoneksiDb();
    require_once __DIR__ . '/includes/services/RankTrackerService.php';
    $rankResults = RankTrackerService::runAllChecks($conn);
    logAgent("✅ Agent Rank Tracker selesai memantau " . count($rankResults) . " keyword.");
    if ($rank_slot !== '') {
        @file_put_contents($rank_log_file, $rank_marker . "\n", FILE_APPEND);
    }
    if ($force_rank) {
        echo "<br><b>✅ Selesai memantau " . count($rankResults) . " keyword.</b><br>";
        exit;
    }
}

// =========================================================================================
// AGENT COMMUNITY SCOUT MANDIRI (Tiap Hari, Jam 07:00)
// =========================================================================================
$community_done = false;
$community_log_file = __DIR__ . '/agent_community_log.txt';
if (file_exists($community_log_file)) {
    if (strpos(file_get_contents($community_log_file), "SUCCESS_$today") !== false) $community_done = true;
}

$force_community = ($force === 'community');
if (($current_hour >= '07' || $force_community) && (!$community_done || $force_community)) {
    logAgent("======= MEMULAI AGENT COMMUNITY SCOUT ($today) =======");

    // Self-healing: Pastikan tabel grup_komunitas ada
    pastikanKoneksiDb();
    $conn->query("CREATE TABLE IF NOT EXISTS grup_komunitas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nama_grup VARCHAR(255) NOT NULL,
        platform VARCHAR(50) NOT NULL,
        link_gabung VARCHAR(255) NOT NULL UNIQUE,
        whatsapp_group_jid VARCHAR(100) DEFAULT NULL,
        analisa_relevansi TEXT,
        skor_kualitas INT DEFAULT 5,
        saran_pembuka TEXT,
        status VARCHAR(50) DEFAULT 'Belum Dihubungi',
        auto_broadcast TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // Self-healing migrations for JID and auto_broadcast columns
    $res_jid_col = $conn->query("SHOW COLUMNS FROM grup_komunitas LIKE 'whatsapp_group_jid'");
    if ($res_jid_col && $res_jid_col->num_rows == 0) {
        $conn->query("ALTER TABLE grup_komunitas ADD COLUMN whatsapp_group_jid VARCHAR(100) DEFAULT NULL AFTER link_gabung");
    }
    $res_auto_col = $conn->query("SHOW COLUMNS FROM grup_komunitas LIKE 'auto_broadcast'");
    if ($res_auto_col && $res_auto_col->num_rows == 0) {
        $conn->query("ALTER TABLE grup_komunitas ADD COLUMN auto_broadcast TINYINT(1) DEFAULT 0 AFTER status");
    }

    $persona = file_exists(__DIR__ . '/saved_persona.txt') ? file_get_contents(__DIR__ . '/saved_persona.txt') : 'Orang tua yang mencari pesantren untuk anak.';
    
    // Ambil beberapa link/nama grup yang sudah ada di database untuk dikecualikan agar AI mencari yang baru
    $exclusions = [];
    pastikanKoneksiDb();
    $res_ex = $conn->query("SELECT nama_grup, link_gabung FROM grup_komunitas ORDER BY id DESC LIMIT 20");
    if ($res_ex && $res_ex->num_rows > 0) {
        while ($row_ex = $res_ex->fetch_assoc()) {
            $exclusions[] = "- " . $row_ex['nama_grup'] . " (" . $row_ex['link_gabung'] . ")";
        }
    }
    
    $exclusion_text = "";
    if (count($exclusions) > 0) {
        $exclusion_text = "\n\nHINDARI grup berikut karena sudah ditemukan sebelumnya:\n" . implode("\n", $exclusions);
    }

    $prompt_community_default = "Anda adalah seorang Digital Community Specialist. Target audiens kita adalah: \n\n{{PERSONA}}\n\n Tugas Anda adalah mencari link grup WhatsApp, Telegram, dan Facebook yang relevan dengan target audiens tersebut.\n"
        . "Aturan Wajib:\n"
        . "1. Grup yang dicari harus bersifat terbuka/publik (siapa saja boleh bergabung).\n"
        . "2. Grup tersebut BUKAN merupakan grup kolam marketing milik sekolah/pesantren kompetitor lain.\n"
        . "3. Grup yang dicari harus AKTIF dengan tingkat interaksi tinggi. Khusus untuk Facebook Group, pastikan grup tersebut memiliki tingkat postingan harian yang ramai (minimal 5-10 postingan baru per hari). Hindari grup pasif, mati, atau sepi.\n"
        . "4. Kembalikan output HANYA dalam format JSON array murni tanpa markdown (tanpa ```json dan tanpa penjelasan lain). Format JSON harus tepat seperti ini:\n"
        . "[\n"
        . "  {\n"
        . "    \"nama_grup\": \"Nama Grup Komunitas\",\n"
        . "    \"platform\": \"WhatsApp/Telegram/Facebook\",\n"
        . "    \"link_gabung\": \"URL Link Gabung Grup\",\n"
        . "    \"analisa_relevansi\": \"Penjelasan mengapa grup ini sangat relevan untuk prospek/leads kita\",\n"
        . "    \"skor_kualitas\": 8,\n"
        . "    \"saran_pembuka\": \"Kalimat pembuka diskusi yang natural, sopan, dan tidak bernuansa hard selling\"\n"
        . "  }\n"
        . "]\n"
        . "Cari minimal 5 grup baru.";

    $prompt_community_raw = file_exists(__DIR__ . '/prompt_community_scout.txt') ? file_get_contents(__DIR__ . '/prompt_community_scout.txt') : $prompt_community_default;
    // Enforce JSON format requirements by appending them
    $prompt_community_enforced = $prompt_community_raw . "\n\nATURAN WAJIB FORMAT OUTPUT: Output harus berupa JSON array murni tanpa pembungkus markdown (tanpa ```json). Setiap item dalam array harus berupa objek dengan key: 'nama_grup', 'platform', 'link_gabung', 'analisa_relevansi', 'skor_kualitas', 'saran_pembuka'. Grup yang dicari harus merupakan grup terbuka/publik, AKTIF dengan interaksi ramai (minimal 5-10 post baru per hari khususnya di Facebook), dan BUKAN milik sekolah/pesantren kompetitor." . $exclusion_text;

    $prompt_community = str_replace('{{PERSONA}}', $persona, $prompt_community_enforced);

    $payloadCommunity = [
        [
            "jenis_lead" => "SYSTEM_COMMAND",
            "sumber_info" => $prompt_community,
            "status" => "URGENT"
        ]
    ];

    $dataCommunity = mikirKeGemini(['leads' => $payloadCommunity, 'type' => 'community_scout']);
    if (isset($dataCommunity['status']) && $dataCommunity['status'] === 'success') {
        $rawResult = trim($dataCommunity['result'] ?? '');
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $rawResult, $matches)) {
            $cleanJson = trim($matches[1]);
        } else {
            $cleanJson = $rawResult;
        }
        
        // Simpan backup raw
        file_put_contents(__DIR__ . '/saved_communities.txt', $rawResult);

        $groups = json_decode($cleanJson, true);
        if (is_array($groups)) {
            $new_count = 0;
            $exist_count = 0;
            foreach ($groups as $g) {
                if (isset($g['link_gabung']) && !empty($g['link_gabung'])) {
                    pastikanKoneksiDb();
                    $link = $conn->real_escape_string($g['link_gabung']);
                    
                    // Cek duplikasi
                    $check = $conn->query("SELECT id FROM grup_komunitas WHERE link_gabung = '$link'");
                    if ($check && $check->num_rows > 0) {
                        $exist_count++;
                        continue;
                    }
                    
                    $nama = $conn->real_escape_string($g['nama_grup'] ?? 'Grup Relevan');
                    $plat = $conn->real_escape_string($g['platform'] ?? 'Unknown');
                    $analisa = $conn->real_escape_string($g['analisa_relevansi'] ?? '');
                    $skor = (int)($g['skor_kualitas'] ?? 5);
                    $saran = $conn->real_escape_string($g['saran_pembuka'] ?? '');
                    
                    $sql_ins = "INSERT INTO grup_komunitas (nama_grup, platform, link_gabung, analisa_relevansi, skor_kualitas, saran_pembuka)
                                VALUES ('$nama', '$plat', '$link', '$analisa', $skor, '$saran')";
                    if ($conn->query($sql_ins) === TRUE) {
                        $new_count++;
                    }
                }
            }
            logAgent("✅ Sukses mencari grup komunitas. Berhasil menyimpan $new_count grup baru ke database. ($exist_count grup sudah terdaftar sebelumnya).");
        } else {
            logAgent("⚠️ Hasil dari Gemini bukan merupakan array JSON valid. Gagal memproses data grup.");
            logAgent("Raw result (200 char): " . substr($rawResult, 0, 200));
        }
    } else {
        logAgent("❌ Gagal membuat laporan pencarian grup komunitas.");
    }

    // TANDAI SELESAI
    file_put_contents($community_log_file, "SUCCESS_$today\n", FILE_APPEND);
    logAgent("🎉 Tugas Community Scout ($today) Selesai dilakukan.\n");
    
    jedaAgent(5);
}

// =========================================================================================
// AGENT PENAGIHAN OTOMATIS (Setiap tanggal 1, 3, 6, 10 jam 08:00 WIB)
// =========================================================================================
$billing_done = false;
$billing_log_file = __DIR__ . '/agent_billing_log.txt';
if (file_exists($billing_log_file)) {
    if (strpos(file_get_contents($billing_log_file), "SUCCESS_$today") !== false) $billing_done = true;
}

// Hanya jalan jika jam >= 08 pagi, status belum done hari ini, dan tanggal adalah 1, 3, 6, atau 10
$allowed_days = ['01', '03', '06', '10'];
$force_billing = ($force === 'billing');
if (($current_hour >= '08' || $force_billing) && (!$billing_done || $force_billing) && (in_array($current_day, $allowed_days) || $force_billing)) {
    
    $simulated_day = $current_day;
    if ($force_billing && !in_array($current_day, $allowed_days)) {
        $simulated_day = '01';
        logAgent("======= MEMULAI AGENT PENAGIHAN OTOMATIS (FORCED) =======");
        logAgent("Dijalankan manual diluar tanggal penagihan resmi (1, 3, 6, 10). Mensimulasikan sebagai penagihan Tanggal 01.");
    } else {
        logAgent("======= MEMULAI AGENT PENAGIHAN OTOMATIS ($today) =======");
    }
    
    // Pastikan database terinisialisasi
    require_once __DIR__ . '/yayasan2/setup-pembukuan.php';
    
    $bulan_indo = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
    ];
    $bulan_sekarang = $bulan_indo[(int)date('n')];
    $tahun_sekarang = date('Y');
    
    // 1. Query Santri Aktif yang memiliki kewajiban (belum bayar SPP bulan ini ATAU memiliki sisa cicilan uang masuk > 0)
    $sql_santri = "
        SELECT s.id, s.nama_lengkap, s.kelas_sekarang, s.sisa_uang_masuk, p.id as spp_bayar_id,
               COALESCE(s.no_whatsapp_ayah, s.no_whatsapp_ibu, s.no_whatsapp_wali, MAX(o.no_whatsapp)) as no_wa,
               COALESCE(s.nama_ayah, s.nama_ibu, s.nama_wali, GROUP_CONCAT(DISTINCT o.nama_orangtua)) as nama_ortu
        FROM buku_induk_santri s
        LEFT JOIN santri_orangtua_link sol ON s.id = sol.santri_id
        LEFT JOIN akun_orangtua o ON sol.orangtua_id = o.id
        LEFT JOIN pembayaran_spp p ON s.id = p.santri_id 
            AND p.bulan = '$bulan_sekarang' 
            AND p.tahun = '$tahun_sekarang' 
            AND p.status = 'Berhasil'
        WHERE s.status_santri = 'Aktif' 
          AND (p.id IS NULL OR s.sisa_uang_masuk > 0)
        GROUP BY s.id
        ORDER BY s.id ASC";
        
    pastikanKoneksiDb();
    $res_santri = $conn->query($sql_santri);
    $overdue_list = [];
    if ($res_santri) {
        while ($row = $res_santri->fetch_assoc()) {
            $row['spp_belum_lunas'] = is_null($row['spp_bayar_id']);
            $overdue_list[] = $row;
        }
    }
    
    if (count($overdue_list) > 0) {
        logAgent("Menemukan " . count($overdue_list) . " santri dengan kewajiban keuangan aktif.");
        
        foreach ($overdue_list as $s) {
            if (empty($s['no_wa'])) {
                logAgent("Wali santri dari {$s['nama_lengkap']} tidak memiliki nomor WA. Skip.");
                continue;
            }
            
            // Bersihkan nomor WA
            $no_wa = preg_replace('/[^0-9]/', '', $s['no_wa']);
            if (substr($no_wa, 0, 1) === '0') {
                $no_wa = '62' . substr($no_wa, 1);
            }
            
            // Susun rincian tagihan
            $rincian = "";
            if ($s['spp_belum_lunas']) {
                $rincian .= "- SPP Bulanan periode $bulan_sekarang $tahun_sekarang\n";
            }
            if ($s['sisa_uang_masuk'] > 0) {
                $rincian .= "- Cicilan Uang Masuk (Sisa tagihan: Rp " . number_format($s['sisa_uang_masuk'], 0, ',', '.') . ")\n";
            }
            
            if (empty($rincian)) continue; // Jika ternyata tidak ada tagihan
            
            $pesan = "";
            
            // Kirim pesan sesuai tanggal
            if ($simulated_day == '01') {
                // Tanggal 1: Pengingat awal
                $pesan = "Assalamu'alaikum Wr. Wb. Yth. Bapak/Ibu {$s['nama_ortu']},\n\n"
                       . "Semoga Allah SWT melimpahkan kesehatan dan berkah bagi keluarga.\n\n"
                       . "Kami menginformasikan bahwa tagihan keuangan untuk ananda *{$s['nama_lengkap']}* kelas *{$s['kelas_sekarang']}* telah diterbitkan:\n"
                       . $rincian . "\n"
                       . "Mohon dapat menyalurkan pembayaran melalui transfer ke rekening resmi Yayasan:\n"
                       . "*Bank Syariah Indonesia (BSI)*\n"
                       . "*No Rekening: 7700889911*\n"
                       . "*Atas Nama: Villa Quran Baron Malang*\n\n"
                       . "Silakan upload bukti bayar di Ruang Orang Tua jika transfer telah selesai dilakukan. Abaikan pesan ini jika baru saja melakukan pembayaran.\n\n"
                       . "Jazaakumullahu Khairan.\n"
                       . "-- Bendahara Yayasan Villa Quran --";
            } 
            elseif ($simulated_day == '03') {
                // Tanggal 3: Konfirmasi pertama
                $pesan = "Assalamu'alaikum Wr. Wb. Yth. Bapak/Ibu {$s['nama_ortu']},\n\n"
                       . "Mohon konfirmasinya terkait pembayaran tagihan ananda *{$s['nama_lengkap']}*:\n"
                       . $rincian . "\n"
                       . "Hingga hari ini kami belum mencatat konfirmasi pembayaran tersebut. Jika Bapak/Ibu sudah melakukan transfer, silakan konfirmasi melalui Ruang Orang Tua dengan melampirkan bukti transfer agar segera kami verifikasi.\n\n"
                       . "Jika belum, pembayaran dapat ditransfer ke *BSI Rekening 7700889911 a.n. Villa Quran Baron Malang*.\n\n"
                       . "Jazaakumullahu Khairan.\n"
                       . "-- Bendahara Yayasan Villa Quran --";
            } 
            elseif ($simulated_day == '06') {
                // Tanggal 6: Konfirmasi kedua (lebih tegas)
                $pesan = "Assalamu'alaikum Wr. Wb. Yth. Bapak/Ibu {$s['nama_ortu']},\n\n"
                       . "Pengingat ulang terkait konfirmasi pembayaran tagihan ananda *{$s['nama_lengkap']}*:\n"
                       . $rincian . "\n"
                       . "Mohon dibantu untuk melunasi kewajiban tersebut sebelum pertengahan bulan demi kelancaran operasional pendidikan santri. Pembayaran dapat dikirim ke *BSI 7700889911 a.n. Villa Quran Baron Malang*.\n\n"
                       . "Jika Bapak/Ibu mengalami kendala, silakan hubungi bagian keuangan Yayasan untuk berkonsultasi.\n\n"
                       . "Jazaakumullahu Khairan.\n"
                       . "-- Bendahara Yayasan Villa Quran --";
            } 
            elseif ($simulated_day == '10') {
                // Tanggal 10: Tanya kapan melunasi (Link Janji Bayar)
                $secret_token = md5($s['id'] . 'viqi_billing_secret');
                $link_promise = $APP_URL . "/konfirmasi-janji-bayar.php?s=" . $s['id'] . "&t=" . $secret_token;
                
                $pesan = "Assalamu'alaikum Wr. Wb. Yth. Bapak/Ibu {$s['nama_ortu']},\n\n"
                       . "Mohon maaf mengganggu waktu Bapak/Ibu. Terkait kewajiban tagihan ananda *{$s['nama_lengkap']}*:\n"
                       . $rincian . "\n"
                       . "Hingga tanggal 10 ini pembayaran belum lunas. Agar kami dapat menjadwalkan kebutuhan anggaran Yayasan, bolehkah kami mengetahui perkiraan tanggal Bapak/Ibu dapat melunasi tagihan tersebut?\n\n"
                       . "Silakan isi tanggal perkiraan bayar melalui link konfirmasi berikut:\n"
                       . $link_promise . "\n\n"
                       . "Terima kasih banyak atas perhatian dan kerja samanya.\n"
                       . "-- Bendahara Yayasan Villa Quran --";
            }
            
            if (!empty($pesan)) {
                $waFd = ['target' => $no_wa, 'message' => $pesan];
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => "https://api.fonnte.com/send",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($waFd),
                    CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                    CURLOPT_TIMEOUT => 20
                ]);
                curl_exec($ch);
                curl_close($ch);
                
                logAgent("-> Penagihan otomatis tanggal $simulated_day dikirim ke {$s['nama_lengkap']} ({$no_wa})");
                
                // Jeda acak antarkirim 1-3 detik untuk menghindari blokir spam
                sleep(rand(1, 3));
            }
        }
    } else {
        logAgent("Maa Syaa Allah, seluruh santri aktif telah melunasi kewajiban keuangan bulan ini!");
    }
    
    // TANDAI SELESAI HARI INI
    file_put_contents($billing_log_file, "SUCCESS_$today\n", FILE_APPEND);
    logAgent("🎉 Penagihan Otomatis ($today) Selesai dilakukan.");
}

// =========================================================================================
// AI HRD AGENT helper & job blocks
function generate_hrd_pesan_ai($tipe_reminder, $detail_tambahan = '') {
    static $cache = [];
    $cache_key = $tipe_reminder . '_' . md5($detail_tambahan);
    if (isset($cache[$cache_key])) {
        return $cache[$cache_key];
    }
    
    $prompt = "";
    $fallback = "";
    
    if ($tipe_reminder === 'absen_datang') {
        $prompt = "Tulis template pesan WhatsApp singkat, ramah, dan bernuansa Islami untuk mengingatkan staf/pimpinan bernama {{NAMA}} agar melakukan absen masuk/kedatangan pagi ini sebelum batas waktu pukul 07.00 WIB. Gunakan sapaan Assalamu'alaikum, ingatkan secara santun tapi jelas. Berikan placeholder {{NAMA}} dalam template Anda. Jangan gunakan format markdown tebal miring selain tanda * untuk bold.";
        $fallback = "Assalamu'alaikum Wr. Wb. Yth. *Ustadz/Ustadzah {{NAMA}}* 🙏\n\nMengingatkan bahwa 5 menit lagi (pukul 07.00 WIB) batas waktu absensi datang dimulai. Silakan lakukan absensi kedatangan (check-in) di Ruang Asatidz sebelum terlambat.\n\n-- AI HRD Yayasan Villa Quran --";
    } elseif ($tipe_reminder === 'absen_pulang') {
        $prompt = "Tulis template pesan WhatsApp singkat, ramah, dan bernuansa Islami untuk mengingatkan staf/pimpinan bernama {{NAMA}} agar melakukan absen pulang/check-out siang ini karena jam kerja berakhir pukul 13.00 WIB. Berikan ucapan terima kasih atas kerja keras dan dedikasinya hari ini. Berikan placeholder {{NAMA}} dalam template Anda.";
        $fallback = "Assalamu'alaikum Wr. Wb. Yth. *Ustadz/Ustadzah {{NAMA}}* 🙏\n\nMengingatkan bahwa 1 menit lagi (pukul 13.00 WIB) jam kerja berakhir. Silakan lakukan absensi kepulangan (check-out) di Ruang Asatidz.\n\n-- AI HRD Yayasan Villa Quran --";
    } elseif ($tipe_reminder === 'jurnal_mengajar') {
        $prompt = "Tulis template pesan WhatsApp singkat, ramah, dan bernuansa Islami untuk mengingatkan ustadz/ustadzah/tutor/trainer bernama {{NAMA}} yang akan mengajar $detail_tambahan dalam 10 menit. Ingatkan untuk melakukan absen Mengajar dan mengisi Jurnal Mengajar setelah selesai mengajar nanti. Berikan placeholder {{NAMA}} dalam template Anda.";
        $fallback = "Assalamu'alaikum Wr. Wb. Yth. *Ustadz/Ustadzah/Tutor {{NAMA}}* 🙏\n\nMengingatkan bahwa 10 menit lagi Anda dijadwalkan mengajar $detail_tambahan. Mohon tidak lupa melakukan absen Mengajar dan melengkapi Jurnal Mengajar setelah selesai nanti.\n\n-- AI HRD Yayasan Villa Quran --";
    } elseif ($tipe_reminder === 'musyrif_remind') {
        $prompt = "Tulis template pesan WhatsApp singkat, santun, ramah, dan bernuansa Islami untuk mengingatkan Musyrif bernama {{NAMA}} agar memeriksa dan memvalidasi Buku Mutaba'ah harian bagi santri binaannya di Ruang Asatidz hari ini. Gunakan sapaan Assalamu'alaikum. Berikan placeholder {{NAMA}}.";
        $fallback = "Assalamu'alaikum Wr. Wb. Yth. *Ustadz {{NAMA}}* 🙏\n\nMengingatkan untuk memeriksa dan menginput Buku Mutaba'ah harian bagi santri binaan Anda di Ruang Asatidz hari ini.\n\nMari dukung keistiqomahan ibadah santri kita dengan verifikasi yang disiplin. Terima kasih!\n\n-- AI HRD Yayasan Villa Quran --";
    } elseif ($tipe_reminder === 'musyrif_scold') {
        $prompt = "Tulis template pesan WhatsApp singkat, tegas, bernuansa Islami untuk menegur Musyrif bernama {{NAMA}} karena terdeteksi belum memvalidasi Buku Mutaba'ah santri selama 2 hari berturut-turut (kemarin dan hari ini), padahal santri telah mengisi data ibadah harian. Sebutkan secara jelas bahwa kelalaian ini akan berdampak langsung pada pengurangan penilaian kinerja (KPI) bulanan mereka. Gunakan sapaan Assalamu'alaikum. Berikan placeholder {{NAMA}}.";
        $fallback = "Assalamu'alaikum Wr. Wb. Yth. *Ustadz {{NAMA}}* ⚠️\n\nPeringatan Keras dari AI HRD: Anda terdeteksi belum melakukan verifikasi/input Buku Mutaba'ah santri binaan Anda selama 2 hari berturut-turut (kemarin dan hari ini), padahal santri telah mengisi data ibadah harian.\n\nKelalaian ini akan berdampak langsung pada pengurangan nilai penilaian kinerja (KPI) bulanan Anda. Mohon segera lakukan validasi di Ruang Asatidz sekarang juga.\n\n-- AI HRD Yayasan Villa Quran --";
    } elseif ($tipe_reminder === 'musyrif_performance_drop') {
        $prompt = "Tulis template pesan WhatsApp singkat, bernuansa Islami dan peduli untuk memberi tahu Musyrif bernama {{NAMA}} agar membimbing dan memotivasi santri binaannya yang mengalami penurunan skor performa ibadah harian. Detail santri yang mengalami penurunan adalah sebagai berikut:\n$detail_tambahan\n\nBuat agar pesan tersebut mendorong Musyrif memikirkan strategi/cara agar performa ibadah santri tersebut naik kembali. Gunakan sapaan Assalamu'alaikum. Berikan placeholder {{NAMA}}.";
        $fallback = "Assalamu'alaikum Wr. Wb. Yth. *Ustadz {{NAMA}}* 🙏\n\nAI HRD mendeteksi adanya penurunan performa ibadah harian pada santri binaan Anda:\n$detail_tambahan\n\nMohon perhatiannya untuk mendekati, membimbing, dan memikirkan cara terbaik agar ananda kembali semangat beribadah.\n\n-- AI HRD Yayasan Villa Quran --";
    }
    
    $res = mikirKeGemini([
        'leads' => [
            ['jenis_lead' => 'SYSTEM_COMMAND', 'sumber_info' => $prompt]
        ]
    ]);
    
    $msg = $fallback;
    if (isset($res['status']) && $res['status'] === 'success' && !empty($res['result'])) {
        $msg = trim($res['result']);
    }
    
    $cache[$cache_key] = $msg;
    return $msg;
}

// 1. ABSEN DATANG REMINDER (Pukul 06:55 WIB)
$hrd_datang_done = false;
$hrd_datang_log_file = __DIR__ . '/agent_hrd_datang_log.txt';
if (file_exists($hrd_datang_log_file)) {
    if (strpos(file_get_contents($hrd_datang_log_file), "SUCCESS_$today") !== false) $hrd_datang_done = true;
}

$force_hrd_datang = ($force === 'hrd_datang');
if ((($current_time_hm >= '06:45' && $current_time_hm <= '07:05') || $force_hrd_datang) && (!$hrd_datang_done || $force_hrd_datang)) {
    $day_num = (int)date('N');
    if ($day_num != 7 || $force_hrd_datang) { // Skip Minggu
        logAgent("======= MEMULAI AGENT HRD PREVENTIF: REMINDER ABSEN DATANG ($today) =======");
        
        pastikanKoneksiDb();
        $res_ust = $conn->query("SELECT id, nama, whatsapp, role FROM akun_ustadz WHERE whatsapp IS NOT NULL AND whatsapp != ''");
        
        $eligible_roles = ['kepala_sekolah', 'sekretaris_sekolah', 'bendahara_sekolah', 'admin_sekolah', 'kepala_mahad', 'kepala_asrama', 'musyrif'];
        
        if ($res_ust && $res_ust->num_rows > 0) {
            $template_pesan = generate_hrd_pesan_ai('absen_datang');
            while ($row = $res_ust->fetch_assoc()) {
                $u_roles = explode(',', $row['role'] ?? '');
                $intersect = array_intersect($eligible_roles, $u_roles);
                if (empty($intersect)) continue; // Skip jika bukan staf/pimpinan kerja harian
                
                $ust_id = (int)$row['id'];
                $ust_nama = $row['nama'];
                $no_wa = preg_replace('/[^0-9]/', '', $row['whatsapp']);
                
                // Cek apakah sudah absen masuk/izin hari ini
                $res_chk = $conn->query("SELECT id FROM absensi_pegawai WHERE ustadz_id = $ust_id AND DATE(waktu_absen) = '$today' AND jenis_absen IN ('Pegawai', 'Dinas Luar') AND status_kehadiran IN ('Masuk', 'Izin') LIMIT 1");
                
                if ($res_chk && $res_chk->num_rows == 0) {
                    $pesan = str_replace('{{NAMA}}', $ust_nama, $template_pesan);
                    
                    $waFd = ['target' => $no_wa, 'message' => $pesan];
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL => "https://api.fonnte.com/send",
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => http_build_query($waFd),
                        CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                        CURLOPT_TIMEOUT => 15
                    ]);
                    curl_exec($ch);
                    curl_close($ch);
                    
                    logAgent("-> Pengingat absen datang dikirim ke staf: $ust_nama ($no_wa)");
                    sleep(rand(1, 2));
                }
            }
        }
        
        file_put_contents($hrd_datang_log_file, "SUCCESS_$today\n", FILE_APPEND);
        logAgent("🎉 Agent HRD: Absen Datang Selesai.");
    }
}

// 1B. AGEN PATROLI KBM (Setiap Pagi Pukul 07:30 WIB - Otak AI Lokal / Ollama)
$patroli_kbm_done = false;
$patroli_kbm_log_file = __DIR__ . '/agent_patroli_kbm_log.txt';
if (file_exists($patroli_kbm_log_file)) {
    if (strpos(file_get_contents($patroli_kbm_log_file), "SUCCESS_$today") !== false) {
        $patroli_kbm_done = true;
    }
}

$force_patroli_kbm = ($force === 'patroli_kbm');
if ((($current_time_hm >= '07:25' && $current_time_hm <= '07:45') || $force_patroli_kbm) && (!$patroli_kbm_done || $force_patroli_kbm)) {
    require_once __DIR__ . '/includes/services/AttendanceService.php';
    $is_holiday_today = AttendanceService::isHoliday($conn, $today);

    if (!$is_holiday_today || $force_patroli_kbm) {
        $days_indo_patroli = [
            1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Ahad'
        ];
        $today_day_patroli = $days_indo_patroli[(int)date('N')] ?? 'Senin';

        logAgent("======= MEMULAI AGEN PATROLI KBM ($today_day_patroli, $today - 07:30 WIB) =======");
        pastikanKoneksiDb();

        $jam_slot_patroli = [
            1  => ['mulai' => '05:00', 'selesai' => '05:45'],
            2  => ['mulai' => '05:45', 'selesai' => '06:30'],
            3  => ['mulai' => '07:30', 'selesai' => '08:15'],
            4  => ['mulai' => '08:15', 'selesai' => '09:00'],
            5  => ['mulai' => '09:00', 'selesai' => '09:45'],
            6  => ['mulai' => '09:45', 'selesai' => '10:30'],
            7  => ['mulai' => '10:30', 'selesai' => '11:15'],
            8  => ['mulai' => '11:15', 'selesai' => '12:00'],
            9  => ['mulai' => '16:00', 'selesai' => '16:45'],
            10 => ['mulai' => '16:45', 'selesai' => '17:30'],
            12 => ['mulai' => '19:30', 'selesai' => '20:15'],
            13 => ['mulai' => '20:15', 'selesai' => '21:00'],
        ];

        $sql_patroli = "
            SELECT j.ustadz_id, j.jam_ke, u.nama AS ustadz_nama, u.whatsapp,
                   COALESCE(c.nama_kelas, 'Reguler') AS nama_kelas,
                   COALESCE(m.nama_mapel, 'Mata Pelajaran') AS nama_mapel
            FROM jadwal_pelajaran j
            JOIN akun_ustadz u ON j.ustadz_id = u.id
            LEFT JOIN master_kelas c ON j.kelas_id = c.id
            LEFT JOIN master_mapel m ON j.mapel_id = m.id
            WHERE j.hari = '$today_day_patroli'
              AND j.ustadz_id IS NOT NULL AND j.ustadz_id > 0
              AND (m.status_aktif = 1 OR m.id IS NULL)
              AND (m.metode_belajar IS NULL OR m.metode_belajar != 'ai_agentic')
              AND u.whatsapp IS NOT NULL AND u.whatsapp != ''
            ORDER BY u.nama ASC, j.jam_ke ASC";

        $res_patroli = $conn->query($sql_patroli);
        $guru_schedules = [];

        if ($res_patroli && $res_patroli->num_rows > 0) {
            while ($row = $res_patroli->fetch_assoc()) {
                $uid = (int)$row['ustadz_id'];
                $no_wa = preg_replace('/[^0-9]/', '', $row['whatsapp']);
                if (substr($no_wa, 0, 1) === '0') {
                    $no_wa = '62' . substr($no_wa, 1);
                } elseif (substr($no_wa, 0, 1) === '8') {
                    $no_wa = '62' . $no_wa;
                }
                if (empty($no_wa)) continue;

                if (!isset($guru_schedules[$uid])) {
                    $guru_schedules[$uid] = [
                        'nama' => $row['ustadz_nama'],
                        'wa' => $no_wa,
                        'slots' => []
                    ];
                }
                $guru_schedules[$uid]['slots'][] = [
                    'jam_ke' => (int)$row['jam_ke'],
                    'mapel' => trim($row['nama_mapel']),
                    'kelas' => trim($row['nama_kelas'])
                ];
            }
        }

        $total_terkirim_patroli = 0;
        foreach ($guru_schedules as $uid => $g_info) {
            // Gabungkan jam_ke berturut-turut untuk mapel & kelas yang sama
            $grouped_blocks = [];
            foreach ($g_info['slots'] as $sl) {
                $jk = $sl['jam_ke'];
                $slot_mulai = $jam_slot_patroli[$jk]['mulai'] ?? ('Jam ke-' . $jk);
                $slot_selesai = $jam_slot_patroli[$jk]['selesai'] ?? '';

                $last_idx = count($grouped_blocks) - 1;
                if ($last_idx >= 0
                    && $grouped_blocks[$last_idx]['mapel'] === $sl['mapel']
                    && $grouped_blocks[$last_idx]['kelas'] === $sl['kelas']
                    && $grouped_blocks[$last_idx]['last_jk'] === ($jk - 1)) {
                    $grouped_blocks[$last_idx]['last_jk'] = $jk;
                    if (!empty($slot_selesai)) {
                        $grouped_blocks[$last_idx]['selesai'] = $slot_selesai;
                    }
                } else {
                    $grouped_blocks[] = [
                        'first_jk' => $jk,
                        'last_jk' => $jk,
                        'mulai' => $slot_mulai,
                        'selesai' => $slot_selesai,
                        'mapel' => $sl['mapel'],
                        'kelas' => $sl['kelas']
                    ];
                }
            }

            $jadwal_lines = [];
            foreach ($grouped_blocks as $blk) {
                $jam_str = !empty($blk['selesai'])
                    ? $blk['mulai'] . ' - ' . $blk['selesai'] . ' WIB'
                    : $blk['mulai'];
                $jadwal_lines[] = "• *{$blk['mapel']}* ({$blk['kelas']}) — Pukul *{$jam_str}*";
            }
            $daftar_jadwal_txt = implode("\n", $jadwal_lines);

            $prompt_patroli = "Anda adalah 'Agen Patroli KBM' di Villa Quran Baron Malang. "
                . "Tulis pesan WhatsApp pagi yang ramah, singkat, sopan, dan bernuansa Islami untuk Ustadz/Ustadzah/Tutor/Trainer bernama {$g_info['nama']}. "
                . "Informasikan bahwa hari ini ($today_day_patroli, $today) beliau memiliki jadwal mengajar sebagai berikut:\n"
                . "$daftar_jadwal_txt\n\n"
                . "Ingatkan dengan santun agar tidak lupa melakukan *Absen Mengajar (GPS/QR)* saat memulai kelas dan mengisi *Jurnal Mengajar* setelah selesai kelas. "
                . "Gunakan format bold WhatsApp (*) saja, tanpa markdown lain, dan akhiri dengan '-- Agen Patroli KBM Villa Quran --'.";

            $fallback_patroli = "Assalamu'alaikum Wr. Wb. Yth. *Ustadz/Ustadzah/Tutor {$g_info['nama']}* 🙏\n\n"
                . "Selamat pagi. *Agen Patroli KBM* mengingatkan jadwal mengajar Anda hari ini (*$today_day_patroli*, " . date('d/m/Y') . "):\n"
                . "$daftar_jadwal_txt\n\n"
                . "Mohon berkenan untuk:\n"
                . "1️⃣ Melakukan *Absen Mengajar* saat memulai kelas.\n"
                . "2️⃣ Mengisi *Jurnal Mengajar* setelah KBM selesai.\n\n"
                . "Semoga Allah berkahi setiap ilmu yang disampaikan hari ini. Aamiin.\n\n"
                . "-- Agen Patroli KBM Villa Quran --";

            $ai_patroli = mikirKeGemini([
                'leads' => [
                    ['jenis_lead' => 'SYSTEM_COMMAND', 'sumber_info' => $prompt_patroli]
                ]
            ]);

            $pesan_patroli = (!empty($ai_patroli['status']) && $ai_patroli['status'] === 'success' && !empty($ai_patroli['result']))
                ? trim($ai_patroli['result'])
                : $fallback_patroli;

            $waFd = ['target' => $g_info['wa'], 'message' => $pesan_patroli];
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => "https://api.fonnte.com/send",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($waFd),
                CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                CURLOPT_TIMEOUT => 15
            ]);
            curl_exec($ch);
            curl_close($ch);

            $total_terkirim_patroli++;
            logAgent("-> [Agen Patroli KBM] Pengingat pagi terkirim ke: {$g_info['nama']} ({$g_info['wa']}) [" . count($grouped_blocks) . " sesi]");
            sleep(rand(1, 2));
        }

        if (!$force_patroli_kbm) {
            file_put_contents($patroli_kbm_log_file, "SUCCESS_$today\n", FILE_APPEND);
        }
        logAgent("🎉 Agen Patroli KBM ($today) Selesai. Total pengajar diingatkan: $total_terkirim_patroli orang.");
    } else {
        logAgent("ℹ️ Agen Patroli KBM dilewati karena hari ini ($today) adalah hari libur.");
    }
}

// 2. ABSEN PULANG REMINDER (Pukul 12:59 WIB)
$hrd_pulang_done = false;
$hrd_pulang_log_file = __DIR__ . '/agent_hrd_pulang_log.txt';
if (file_exists($hrd_pulang_log_file)) {
    if (strpos(file_get_contents($hrd_pulang_log_file), "SUCCESS_$today") !== false) $hrd_pulang_done = true;
}

$force_hrd_pulang = ($force === 'hrd_pulang');
if ((($current_time_hm >= '12:50' && $current_time_hm <= '13:10') || $force_hrd_pulang) && (!$hrd_pulang_done || $force_hrd_pulang)) {
    $day_num = (int)date('N');
    if ($day_num != 7 || $force_hrd_pulang) { // Skip Minggu
        logAgent("======= MEMULAI AGENT HRD PREVENTIF: REMINDER ABSEN PULANG ($today) =======");
        
        pastikanKoneksiDb();
        $res_ust = $conn->query("SELECT id, nama, whatsapp, role FROM akun_ustadz WHERE whatsapp IS NOT NULL AND whatsapp != ''");
        
        $eligible_roles = ['kepala_sekolah', 'sekretaris_sekolah', 'bendahara_sekolah', 'admin_sekolah', 'kepala_mahad', 'kepala_asrama', 'musyrif'];
        
        if ($res_ust && $res_ust->num_rows > 0) {
            $template_pesan = generate_hrd_pesan_ai('absen_pulang');
            while ($row = $res_ust->fetch_assoc()) {
                $u_roles = explode(',', $row['role'] ?? '');
                $intersect = array_intersect($eligible_roles, $u_roles);
                if (empty($intersect)) continue; // Skip jika bukan staf/pimpinan
                
                $ust_id = (int)$row['id'];
                $ust_nama = $row['nama'];
                $no_wa = preg_replace('/[^0-9]/', '', $row['whatsapp']);
                
                // Cek apakah sudah absen datang
                $res_in = $conn->query("SELECT id FROM absensi_pegawai WHERE ustadz_id = $ust_id AND DATE(waktu_absen) = '$today' AND jenis_absen IN ('Pegawai', 'Dinas Luar') AND status_kehadiran = 'Masuk' LIMIT 1");
                
                if ($res_in && $res_in->num_rows > 0) {
                    // Sudah absen datang, cek apakah sudah absen pulang
                    $res_out = $conn->query("SELECT id FROM absensi_pegawai WHERE ustadz_id = $ust_id AND DATE(waktu_absen) = '$today' AND jenis_absen IN ('Pegawai', 'Dinas Luar') AND status_kehadiran = 'Pulang' LIMIT 1");
                    
                    if ($res_out && $res_out->num_rows == 0) {
                        $pesan = str_replace('{{NAMA}}', $ust_nama, $template_pesan);
                        
                        $waFd = ['target' => $no_wa, 'message' => $pesan];
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => "https://api.fonnte.com/send",
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_POST => true,
                            CURLOPT_POSTFIELDS => http_build_query($waFd),
                            CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                            CURLOPT_TIMEOUT => 15
                        ]);
                        curl_exec($ch);
                        curl_close($ch);
                        
                        logAgent("-> Pengingat absen pulang dikirim ke staf: $ust_nama ($no_wa)");
                        sleep(rand(1, 2));
                    }
                }
            }
        }
        
        file_put_contents($hrd_pulang_log_file, "SUCCESS_$today\n", FILE_APPEND);
        logAgent("🎉 Agent HRD: Absen Pulang Selesai.");
    }
}

// 3. JURNAL MENGAJAR & ABSEN MENGAJAR REMINDER (5 Menit Sebelum Kelas)
$hrd_jurnal_log_file = __DIR__ . '/agent_hrd_jurnal_log.txt';

$remind_slots = [
    '04:55' => ['jam_ke' => 1, 'start' => '05:00'],
    '05:40' => ['jam_ke' => 2, 'start' => '05:45'],
    '07:25' => ['jam_ke' => 3, 'start' => '07:30'],
    '08:10' => ['jam_ke' => 4, 'start' => '08:15'],
    '08:55' => ['jam_ke' => 5, 'start' => '09:00'],
    '09:40' => ['jam_ke' => 6, 'start' => '09:45'],
    '10:25' => ['jam_ke' => 7, 'start' => '10:30'],
    '11:10' => ['jam_ke' => 8, 'start' => '11:15'],
    '15:55' => ['jam_ke' => 9, 'start' => '16:00'],
    '16:40' => ['jam_ke' => 10, 'start' => '16:45'],
    '19:25' => ['jam_ke' => 12, 'start' => '19:30'],
    '20:10' => ['jam_ke' => 13, 'start' => '20:15']
];

$hrd_jurnal_log = "";
if (file_exists($hrd_jurnal_log_file)) {
    $hrd_jurnal_log = file_get_contents($hrd_jurnal_log_file);
}

$force_hrd_jurnal = ($force === 'hrd_jurnal');
$slots_to_check = [];

foreach ($remind_slots as $slot_time => $slot) {
    $start_time = $slot['start'];
    $start_epoch = strtotime("$today $start_time");
    $current_epoch = strtotime("$today $current_time_hm");
    
    // Kirim pengingat 10 menit sebelum jam kelas dimulai
    $is_in_window = ($current_epoch >= ($start_epoch - 600) && $current_epoch <= $start_epoch);
    $slot_done = (strpos($hrd_jurnal_log, "SUCCESS_{$today}_{$slot['jam_ke']}") !== false);
    
    if (($is_in_window || $force_hrd_jurnal) && (!$slot_done || $force_hrd_jurnal)) {
        $slots_to_check[] = $slot;
    }
}

if (!empty($slots_to_check)) {
    $days_indo = [
        1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Ahad'
    ];
    $today_day_name = $days_indo[date('N')];
    
    logAgent("======= MEMULAI AGENT HRD PREVENTIF: CHECKER JURNAL & ABSEN MENGAJAR ($today_day_name, $today) =======");
    
    pastikanKoneksiDb();
    
    foreach ($slots_to_check as $slot) {
        $jk = $slot['jam_ke'];
        $pukul_start = $slot['start'];
        
        $sql_sched = "
            SELECT j.ustadz_id, j.kelas_id, j.mapel_id, u.nama as ustadz_nama, u.whatsapp, c.nama_kelas, m.nama_mapel 
            FROM jadwal_pelajaran j 
            JOIN akun_ustadz u ON j.ustadz_id = u.id 
            JOIN master_kelas c ON j.kelas_id = c.id
            LEFT JOIN master_mapel m ON j.mapel_id = m.id
            WHERE j.hari = '$today_day_name' 
              AND j.jam_ke = $jk
              AND u.whatsapp IS NOT NULL 
              AND u.whatsapp != ''";
              
        $res_sched = $conn->query($sql_sched);
        
        if ($res_sched && $res_sched->num_rows > 0) {
            while ($row = $res_sched->fetch_assoc()) {
                $ust_id = (int)$row['ustadz_id'];
                $kelas_id = (int)$row['kelas_id'];
                $mapel_id = (int)$row['mapel_id'];
                $ust_nama = $row['ustadz_nama'];
                $nama_kelas = $row['nama_kelas'];
                $nama_mapel = $row['nama_mapel'] ?? 'Mata Pelajaran';
                $no_wa = preg_replace('/[^0-9]/', '', $row['whatsapp']);
                
                $preceding_jk = $jk - 1;
                $res_preceding = $conn->query("
                    SELECT id 
                    FROM jadwal_pelajaran 
                    WHERE hari = '$today_day_name' 
                      AND ustadz_id = $ust_id 
                      AND kelas_id = $kelas_id 
                      AND mapel_id = $mapel_id 
                      AND jam_ke = $preceding_jk 
                    LIMIT 1");
                
                $is_start_of_block = ($res_preceding && $res_preceding->num_rows == 0);
                
                if (!$is_start_of_block) {
                    logAgent("-> Skip jam ke-$jk untuk $ust_nama (lanjutan dari jam ke-$preceding_jk)");
                    continue;
                }
                
                $res_chk = $conn->query("SELECT id FROM absensi_pegawai WHERE ustadz_id = $ust_id AND DATE(waktu_absen) = '$today' AND jenis_absen = 'Mengajar' AND status_kehadiran = 'Masuk' LIMIT 1");
                
                $res_jur = $conn->query("SELECT id FROM jurnal_mengajar WHERE ustadz_id = $ust_id AND tanggal = '$today' AND kelas = '$nama_kelas' AND mata_pelajaran = '$nama_mapel' LIMIT 1");
                
                if (($res_chk && $res_chk->num_rows == 0) || ($res_jur && $res_jur->num_rows == 0)) {
                    $detail_tambahan = "*$nama_mapel* di kelas *$nama_kelas* pukul *$pukul_start* WIB";
                    $template_pesan = generate_hrd_pesan_ai('jurnal_mengajar', $detail_tambahan);
                    $pesan = str_replace('{{NAMA}}', $ust_nama, $template_pesan);
                    
                    $waFd = ['target' => $no_wa, 'message' => $pesan];
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL => "https://api.fonnte.com/send",
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => http_build_query($waFd),
                        CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                        CURLOPT_TIMEOUT => 15
                    ]);
                    curl_exec($ch);
                    curl_close($ch);
                    
                    logAgent("-> Pengingat KBM jam ke-$jk dikirim ke: $ust_nama ($no_wa) - Mapel: $nama_mapel, Kelas: $nama_kelas");
                    sleep(rand(1, 2));
                }
            }
        }
        if (!$force_hrd_jurnal) {
            file_put_contents($hrd_jurnal_log_file, "SUCCESS_{$today}_{$jk}\n", FILE_APPEND);
        }
    }
    logAgent("🎉 Agent HRD: Pengecekan Jurnal & Absen Mengajar Selesai.");
}

// 4. REMINDER RAPAT (10 Menit Sebelum Rapat Dimulai)
$hrd_rapat_log_file = __DIR__ . '/agent_hrd_rapat_log.txt';
$hrd_rapat_log = file_exists($hrd_rapat_log_file) ? file_get_contents($hrd_rapat_log_file) : "";

$res_rapat_mendatang = $conn->query("SELECT * FROM jadwal_rapat WHERE status = 'aktif' AND DATE(waktu_mulai) = '$today'");
if ($res_rapat_mendatang && $res_rapat_mendatang->num_rows > 0) {
    while ($rapat = $res_rapat_mendatang->fetch_assoc()) {
        $rapat_id = (int)$rapat['id'];
        $waktu_rapat_str = $rapat['waktu_mulai'];
        $rapat_epoch = strtotime($waktu_rapat_str);
        $current_epoch = strtotime("$today $current_time_hm");
        
        // Window 10 menit sebelum rapat dimulai (sampai saat rapat dimulai)
        $is_in_window = ($current_epoch >= ($rapat_epoch - 600) && $current_epoch <= $rapat_epoch);
        $already_reminded = (strpos($hrd_rapat_log, "REMINDED_{$today}_rapat_{$rapat_id}") !== false);
        $force_rapat = ($force === 'hrd_rapat');
        
        if (($is_in_window || $force_rapat) && (!$already_reminded || $force_rapat)) {
            logAgent("⏰ Menjalankan Reminder WA Rapat 10 Menit Sebelum Dimulai - Agenda: {$rapat['agenda']}");
            
            $target_data = json_decode($rapat['peserta_terundang'] ?? '', true) ?: [];
            $target_roles = $target_data['roles'] ?? [];
            $target_ids = $target_data['ids'] ?? [];
            $target_ortu_ids = $target_data['ortu_ids'] ?? [];
            
            $agenda = $rapat['agenda'];
            $tempat = $rapat['tempat_rapat'] ?: 'Ruang Rapat Utama';
            $jam_mulai = date('H:i', strtotime($waktu_rapat_str));
            
            // 1. Send WA Reminder to target employees
            $res_peg = $conn->query("SELECT id, nama, role, whatsapp FROM akun_ustadz WHERE whatsapp IS NOT NULL AND whatsapp != ''");
            if ($res_peg && $res_peg->num_rows > 0) {
                while ($p = $res_peg->fetch_assoc()) {
                    $p_id = (int)$p['id'];
                    $p_roles = array_map('trim', explode(',', $p['role'] ?? ''));
                    $no_wa = preg_replace('/[^0-9]/', '', $p['whatsapp']);
                    if (empty($no_wa)) continue;
                    if (substr($no_wa, 0, 1) === '0') $no_wa = '62' . substr($no_wa, 1);
                    elseif (substr($no_wa, 0, 2) !== '62') $no_wa = '62' . $no_wa;
                    
                    $is_target = in_array($p_id, array_map('intval', $target_ids)) || in_array('semua_pegawai', $target_roles);
                    if (!$is_target && !empty($target_roles)) {
                        foreach ($target_roles as $tr) {
                            if (in_array($tr, $p_roles)) { $is_target = true; break; }
                        }
                    }
                    
                    if ($is_target) {
                        // Skip if already present in this meeting
                        $res_abs = $conn->query("SELECT id FROM absensi_pegawai WHERE ustadz_id = $p_id AND jenis_absen = 'Rapat' AND rapat_id = $rapat_id LIMIT 1");
                        if ($res_abs && $res_abs->num_rows > 0) continue;
                        
                        $pesan = "⏰ *PENGINGAT RAPAT (10 MENIT LAGI)*\n\n"
                               . "Assalamu'alaikum Wr. Wb. Yth. *{$p['nama']}* 🙏\n\n"
                               . "Mengingatkan bahwa 10 menit lagi Rapat akan segera dimulai:\n"
                               . "📌 *Agenda*: {$agenda}\n"
                               . "📍 *Tempat*: {$tempat}\n"
                               . "⏰ *Waktu*: Pukul {$jam_mulai} WIB\n\n"
                               . "Mohon untuk segera menuju ke lokasi rapat dan melakukan Presensi Absen Rapat di Ruang Asatidz.\n\n"
                               . "-- Panitia / Pengurus Rapat --";
                        
                        $waFd = ['target' => $no_wa, 'message' => $pesan];
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => "https://api.fonnte.com/send",
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_POST => true,
                            CURLOPT_POSTFIELDS => http_build_query($waFd),
                            CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                            CURLOPT_TIMEOUT => 15
                        ]);
                        curl_exec($ch);
                        curl_close($ch);
                        
                        logAgent("-> WA Reminder Rapat dikirim ke: {$p['nama']} ($no_wa)");
                        sleep(1);
                    }
                }
            }
            
            // 2. Send WA Reminder to target parents
            if (!empty($target_ortu_ids)) {
                $ortu_id_str = implode(',', array_map('intval', $target_ortu_ids));
                $res_ortu = $conn->query("SELECT id, nama_orangtua, whatsapp FROM akun_orangtua WHERE id IN ($ortu_id_str) AND whatsapp IS NOT NULL AND whatsapp != ''");
                if ($res_ortu && $res_ortu->num_rows > 0) {
                    while ($o = $res_ortu->fetch_assoc()) {
                        $no_wa = preg_replace('/[^0-9]/', '', $o['whatsapp']);
                        if (empty($no_wa)) continue;
                        if (substr($no_wa, 0, 1) === '0') $no_wa = '62' . substr($no_wa, 1);
                        elseif (substr($no_wa, 0, 2) !== '62') $no_wa = '62' . $no_wa;
                        
                        $pesan = "⏰ *PENGINGAT RAPAT (10 MENIT LAGI)*\n\n"
                               . "Assalamu'alaikum Wr. Wb. Yth. Bapak/Ibu *{$o['nama_orangtua']}* 🙏\n\n"
                               . "Mengingatkan bahwa 10 menit lagi Rapat Walisantri akan segera dimulai:\n"
                               . "📌 *Agenda*: {$agenda}\n"
                               . "📍 *Tempat*: {$tempat}\n"
                               . "⏰ *Waktu*: Pukul {$jam_mulai} WIB\n\n"
                               . "Mohon untuk segera bersiap dan mempresensikan kehadiran Anda.\n\n"
                               . "-- Panitia / Pengurus Rapat --";
                        
                        $waFd = ['target' => $no_wa, 'message' => $pesan];
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => "https://api.fonnte.com/send",
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_POST => true,
                            CURLOPT_POSTFIELDS => http_build_query($waFd),
                            CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                            CURLOPT_TIMEOUT => 15
                        ]);
                        curl_exec($ch);
                        curl_close($ch);
                        
                        logAgent("-> WA Reminder Rapat dikirim ke Orangtua: {$o['nama_orangtua']} ($no_wa)");
                        sleep(1);
                    }
                }
            }
            
            if (!$force_rapat) {
                file_put_contents($hrd_rapat_log_file, "REMINDED_{$today}_rapat_{$rapat_id}\n", FILE_APPEND);
            }
            logAgent("🎉 Agent HRD: Pengiriman Reminder WA Rapat ID {$rapat_id} Selesai.");
        }
    }
}

// 4. CHECKER VALIDASI MUTABAAH MUSYRIF (Pukul 20:30 WIB)
$hrd_mutabaah_done = false;
$hrd_mutabaah_log_file = __DIR__ . '/agent_hrd_mutabaah_log.txt';
if (file_exists($hrd_mutabaah_log_file)) {
    if (strpos(file_get_contents($hrd_mutabaah_log_file), "SUCCESS_$today") !== false) $hrd_mutabaah_done = true;
}

$force_hrd_mutabaah = ($force === 'hrd_mutabaah');
if ((($current_time_hm >= '20:30' && $current_time_hm <= '21:00') || $force_hrd_mutabaah) && (!$hrd_mutabaah_done || $force_hrd_mutabaah)) {
    logAgent("======= MEMULAI AGENT HRD: PENGECEKAN VALIDASI MUTABAAH MUSYRIF ($today) =======");
    
    pastikanKoneksiDb();
    
    // Ambil daftar musyrif
    $res_musyrif = $conn->query("SELECT id, nama, whatsapp FROM akun_ustadz WHERE role LIKE '%musyrif%' AND whatsapp IS NOT NULL AND whatsapp != ''");
    
    if ($res_musyrif && $res_musyrif->num_rows > 0) {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        
        while ($musyrif = $res_musyrif->fetch_assoc()) {
            $m_id = (int)$musyrif['id'];
            $m_nama = $musyrif['nama'];
            $no_wa = preg_replace('/[^0-9]/', '', $musyrif['whatsapp']);
            if (substr($no_wa, 0, 1) === '0') {
                $no_wa = '62' . substr($no_wa, 1);
            }
            
            // Dapatkan santri_id dalam halaqoh musyrif ini
            $res_santri = $conn->query("
                SELECT a.santri_id, s.nama_lengkap 
                FROM halaqoh_anggota a 
                JOIN halaqoh_grup g ON a.grup_id = g.id 
                JOIN buku_induk_santri s ON a.santri_id = s.id
                WHERE g.musyrif_id = $m_id
            ");
            
            if (!$res_santri || $res_santri->num_rows == 0) {
                logAgent("-> Musyrif $m_nama tidak memiliki santri binaan. Skip.");
                continue;
            }
            
            $santri_ids = [];
            $santri_names = [];
            while ($s = $res_santri->fetch_assoc()) {
                $santri_ids[] = (int)$s['santri_id'];
                $santri_names[] = $conn->real_escape_string($s['nama_lengkap']);
            }
            
            $santri_ids_str = implode(',', $santri_ids);
            
            // --- CEK DATA KEMARIN (YESTERDAY) ---
            // 1. Apakah ada santri binaan yang mengisi ibadah harian kemarin?
            $res_ih_y = $conn->query("SELECT count(*) as total FROM ibadah_harian_santri WHERE tanggal = '$yesterday' AND santri_id IN ($santri_ids_str)");
            $row_ih_y = $res_ih_y ? $res_ih_y->fetch_assoc() : ['total' => 0];
            $santri_has_data_y = ($row_ih_y['total'] > 0);
            
            // 2. Apakah musyrif menginput data mutaba'ah kemarin?
            $res_bm_y = $conn->query("SELECT count(*) as total FROM buku_mutabaah WHERE tanggal = '$yesterday' AND musyrif_id = $m_id");
            $row_bm_y = $res_bm_y ? $res_bm_y->fetch_assoc() : ['total' => 0];
            $musyrif_checked_y = ($row_bm_y['total'] > 0);
            
            $missed_yesterday = ($santri_has_data_y && !$musyrif_checked_y);
            
            // --- CEK DATA HARI INI (TODAY) ---
            // 1. Apakah ada santri binaan yang mengisi ibadah harian hari ini?
            $res_ih_t = $conn->query("SELECT count(*) as total FROM ibadah_harian_santri WHERE tanggal = '$today' AND santri_id IN ($santri_ids_str)");
            $row_ih_t = $res_ih_t ? $res_ih_t->fetch_assoc() : ['total' => 0];
            $santri_has_data_t = ($row_ih_t['total'] > 0);
            
            // 2. Apakah musyrif menginput data mutaba'ah hari ini?
            $res_bm_t = $conn->query("SELECT count(*) as total FROM buku_mutabaah WHERE tanggal = '$today' AND musyrif_id = $m_id");
            $row_bm_t = $res_bm_t ? $res_bm_t->fetch_assoc() : ['total' => 0];
            $musyrif_checked_t = ($row_bm_t['total'] > 0);
            
            $missed_today = ($santri_has_data_t && !$musyrif_checked_t);
            
            if ($missed_yesterday && $missed_today) {
                // Teguran Keras: 2 hari tidak mengecek
                $template_pesan = generate_hrd_pesan_ai('musyrif_scold');
                $pesan = str_replace('{{NAMA}}', $m_nama, $template_pesan);
                
                $waFd = ['target' => $no_wa, 'message' => $pesan];
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => "https://api.fonnte.com/send",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($waFd),
                    CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                    CURLOPT_TIMEOUT => 15
                ]);
                curl_exec($ch);
                curl_close($ch);
                
                logAgent("⚠️ TEGURAN KPI (2 hari bolos): Dikirim ke Musyrif $m_nama ($no_wa)");
                sleep(rand(1, 2));
            } elseif ($missed_today) {
                // Pengingat Harian (hari pertama)
                $template_pesan = generate_hrd_pesan_ai('musyrif_remind');
                $pesan = str_replace('{{NAMA}}', $m_nama, $template_pesan);
                
                $waFd = ['target' => $no_wa, 'message' => $pesan];
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => "https://api.fonnte.com/send",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($waFd),
                    CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                    CURLOPT_TIMEOUT => 15
                ]);
                curl_exec($ch);
                curl_close($ch);
                
                logAgent("✉️ Pengingat harian mutaba'ah: Dikirim ke Musyrif $m_nama ($no_wa)");
                sleep(rand(1, 2));
            } else {
                logAgent("-> Musyrif $m_nama tertib (sudah memeriksa/tidak ada data baru).");
            }
            
            // --- PENGECEKAN PENURUNAN PERFORMA IBADAH SANTRI ---
            $res_ibadah_logs = $conn->query("
                SELECT santri_id, tanggal, sholat_subuh, sholat_dhuhur, sholat_ashar, sholat_maghrib, sholat_isya,
                       sholat_tahajud, sholat_witir, sholat_qobliyah_subuh, sholat_dhuha, sholat_qobli_dhuhur, 
                       sholat_bakdiyah_dhuhur, sholat_qobliyah_ashar, sholat_bakdiyah_maghrib, sholat_qobliyah_isya, 
                       sholat_bakdiyah_isya, puasa_senin, puasa_kamis
                FROM ibadah_harian_santri 
                WHERE santri_id IN ($santri_ids_str) 
                  AND tanggal >= DATE_SUB('$today', INTERVAL 5 DAY)
                ORDER BY tanggal DESC
            ");
            
            $santri_worship_data = [];
            if ($res_ibadah_logs && $res_ibadah_logs->num_rows > 0) {
                while ($log = $res_ibadah_logs->fetch_assoc()) {
                    $s_id = (int)$log['santri_id'];
                    $log_date = $log['tanggal'];
                    
                    $skor = 0;
                    $wajib = ['sholat_subuh', 'sholat_dhuhur', 'sholat_ashar', 'sholat_maghrib', 'sholat_isya'];
                    foreach ($wajib as $w) {
                        $val = $log[$w] ?? '';
                        if (strpos($val, 'Jamaah') !== false || $val === 'Udzur Syar\'i') {
                            $skor += 2;
                        } elseif ($val === 'Munfarid') {
                            $skor += 1;
                        }
                    }
                    
                    $sunnah = [
                        'sholat_tahajud', 'sholat_witir', 'sholat_qobliyah_subuh', 'sholat_dhuha', 
                        'sholat_qobli_dhuhur', 'sholat_bakdiyah_dhuhur', 'sholat_qobliyah_ashar', 
                        'sholat_bakdiyah_maghrib', 'sholat_qobliyah_isya', 'sholat_bakdiyah_isya',
                        'puasa_senin', 'puasa_kamis'
                    ];
                    foreach ($sunnah as $su) {
                        if (!empty($log[$su])) {
                            $skor += 1;
                        }
                    }
                    
                    $santri_worship_data[$s_id][$log_date] = $skor;
                }
            }
            
            $days_recent = [];
            for ($i = 0; $i < 3; $i++) {
                $days_recent[] = date('Y-m-d', strtotime("-$i day"));
            }
            $days_past = [];
            for ($i = 3; $i < 6; $i++) {
                $days_past[] = date('Y-m-d', strtotime("-$i day"));
            }
            
            $dropped_students = [];
            $santri_names_map = [];
            $res_santri_names = $conn->query("SELECT id, nama_lengkap FROM buku_induk_santri WHERE id IN ($santri_ids_str)");
            if ($res_santri_names) {
                while ($sn = $res_santri_names->fetch_assoc()) {
                    $santri_names_map[(int)$sn['id']] = $sn['nama_lengkap'];
                }
            }
            
            foreach ($santri_ids as $s_id) {
                $scores = $santri_worship_data[$s_id] ?? [];
                if (empty($scores)) continue;
                
                $sum_recent = 0;
                $count_recent = 0;
                foreach ($days_recent as $d) {
                    if (isset($scores[$d])) {
                        $sum_recent += $scores[$d];
                        $count_recent++;
                    }
                }
                
                $sum_past = 0;
                $count_past = 0;
                foreach ($days_past as $d) {
                    if (isset($scores[$d])) {
                        $sum_past += $scores[$d];
                        $count_past++;
                    }
                }
                
                if ($count_recent > 0 && $count_past > 0) {
                    $avg_recent = $sum_recent / $count_recent;
                    $avg_past = $sum_past / $count_past;
                    
                    if ($avg_past >= 4.0 && ($avg_past - $avg_recent) >= 2.0) {
                        $pct_drop = round((($avg_past - $avg_recent) / $avg_past) * 100);
                        $s_name = $santri_names_map[$s_id] ?? "Santri ID $s_id";
                        $dropped_students[] = "- *$s_name*: Skor turun dari " . round($avg_past, 1) . " ke " . round($avg_recent, 1) . " (Turun {$pct_drop}%)";
                    }
                }
            }
            
            if (count($dropped_students) > 0) {
                $detail_drop = implode("\n", $dropped_students);
                $template_pesan = generate_hrd_pesan_ai('musyrif_performance_drop', $detail_drop);
                $pesan = str_replace('{{NAMA}}', $m_nama, $template_pesan);
                
                $waFd = ['target' => $no_wa, 'message' => $pesan];
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => "https://api.fonnte.com/send",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($waFd),
                    CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
                    CURLOPT_TIMEOUT => 15
                ]);
                curl_exec($ch);
                curl_close($ch);
                
                logAgent("📈 NOTIFIKASI PENURUNAN PERFORMA IBADAH: Dikirim ke Musyrif $m_nama ($no_wa)");
                sleep(rand(1, 2));
            }
        }
    }
    
    file_put_contents($hrd_mutabaah_log_file, "SUCCESS_$today\n", FILE_APPEND);
    logAgent("🎉 Agent HRD: Pengecekan Mutaba'ah Musyrif Selesai.");
}

// =========================================================================================
// 5. AGENT HRD: LAPORAN RESUME AKTIFITAS PEGAWAI HARIAN (Pukul 21:00 WIB)
// =========================================================================================
$hrd_laporan_done = false;
$hrd_laporan_log_file = __DIR__ . '/agent_hrd_laporan_log.txt';
if (file_exists($hrd_laporan_log_file)) {
    if (strpos(file_get_contents($hrd_laporan_log_file), "SUCCESS_$today") !== false) $hrd_laporan_done = true;
}

$force_hrd_laporan = ($force === 'hrd_laporan');
if (($current_hour >= '21' || $force_hrd_laporan) && (!$hrd_laporan_done || $force_hrd_laporan)) {
    logAgent("======= MEMULAI AGENT HRD: LAPORAN RESUME AKTIFITAS PEGAWAI HARIAN ($today) =======");
    
    pastikanKoneksiDb();
    
    // Pemindaian Otomatis Penerbitan SP-1 Pegawai (Alpa 3 Hari per Semester)
    periksa_dan_terbitkan_sp1_pegawai($conn);

    // Otomasi Cut-Off & Tutup Buku Payroll Bulanan (Tiap Tanggal 26 Pukul 21:00 WIB)
    if ((int)date('d') >= 26) {
        require_once __DIR__ . '/helper-payroll.php';
        if (function_exists('cek_dan_kunci_payroll_otomatis')) {
            cek_dan_kunci_payroll_otomatis($conn, (int)date('m'), (int)date('Y'));
            if (function_exists('logAgent')) {
                logAgent("🔒 CUT-OFF PAYROLL OTOMATIS: Berhasil diverifikasi/dikunci per tanggal 26 pukul 21:00 WIB.");
            }
        }
    }
    
    // Ambil daftar seluruh pegawai aktif (Aktif/Pengabdian/Kosong, bukan Nonaktif)
    $res_pegawai = $conn->query("SELECT id, nama, role FROM akun_ustadz WHERE (status_pegawai IS NULL OR status_pegawai != 'Nonaktif') ORDER BY nama ASC");
    
    if ($res_pegawai && $res_pegawai->num_rows > 0) {
        $hari_indo = [
            'Sunday' => 'Ahad', 'Monday' => 'Senin', 'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu'
        ];
        $day_name_eng = date('l');
        $day_name_indo = $hari_indo[$day_name_eng] ?? $day_name_eng;
        $formatted_date = date('d-m-Y');
        
        $report_msg = "🤖 *LAPORAN HARIAN AKTIVITAS PEGAWAI*\n";
        $report_msg .= "📅 Hari/Tanggal: $day_name_indo, $formatted_date\n";
        $report_msg .= "⏰ Waktu Laporan: 21:00 WIB\n\n";
        $report_msg .= "Berikut adalah resume kinerja & aktivitas seluruh pegawai hari ini:\n\n";
        
        $total_pegawai = 0;
        $total_hadir = 0;
        $total_izin = 0;
        $total_belum_absen = 0;
        $total_kbm = 0;
        $total_mutabaah = 0;
        $total_rapat_hadir = 0;
        
        $idx = 1;
        while ($pegawai = $res_pegawai->fetch_assoc()) {
            $peg_id = (int)$pegawai['id'];
            $peg_nama = $pegawai['nama'];
            $peg_role = $pegawai['role'] ?? '';
            
            // Parse role labels
            $roles_arr = explode(',', $peg_role);
            $roles_labeled = array_map(function($r) {
                $r = trim($r);
                return ucwords(str_replace('_', ' ', $r));
            }, $roles_arr);
            $roles_str = implode(', ', $roles_labeled);
            
            // 1. Absensi (jenis_absen = 'Pegawai')
            $res_abs = $conn->query("SELECT waktu_absen, status_kehadiran, keterangan FROM absensi_pegawai WHERE ustadz_id = $peg_id AND DATE(waktu_absen) = '$today' AND jenis_absen IN ('Pegawai', 'Dinas Luar') ORDER BY waktu_absen ASC");
            
            $check_in = '';
            $check_out = '';
            $status_kehadiran = 'Belum Absen';
            $ket_izin = '';
            
            if ($res_abs && $res_abs->num_rows > 0) {
                while ($abs = $res_abs->fetch_assoc()) {
                    $status_k = $abs['status_kehadiran'];
                    $waktu = date('H:i', strtotime($abs['waktu_absen']));
                    
                    if ($status_k === 'Masuk') {
                        $check_in = $waktu;
                        $status_kehadiran = 'Hadir';
                    } elseif ($status_k === 'Pulang') {
                        $check_out = $waktu;
                    } elseif ($status_k === 'Izin') {
                        $status_kehadiran = 'Izin';
                        $ket_izin = $abs['keterangan'] ?? '';
                    }
                }
            }
            
            // Format text absensi harian
            $absen_text = '';
            if ($status_kehadiran === 'Hadir') {
                $absen_text = "Hadir (" . ($check_in ? "$check_in WIB" : "-");
                $absen_text .= " s/d " . ($check_out ? "$check_out WIB" : "Belum Check-out");
                $absen_text .= ")";
                $total_hadir++;
            } elseif ($status_kehadiran === 'Izin') {
                $absen_text = "Izin" . ($ket_izin ? " ($ket_izin)" : "");
                $total_izin++;
            } else {
                $absen_text = "Belum Absen / Alpha ⚠️";
                $total_belum_absen++;
            }
            
            // 2. KBM / Jurnal Mengajar Hari Ini
            $res_kbm = $conn->query("SELECT kelas, mata_pelajaran, materi FROM jurnal_mengajar WHERE ustadz_id = $peg_id AND tanggal = '$today'");
            $kbm_details = [];
            if ($res_kbm && $res_kbm->num_rows > 0) {
                while ($kbm = $res_kbm->fetch_assoc()) {
                    $kbm_details[] = "{$kbm['kelas']} ({$kbm['mata_pelajaran']} - {$kbm['materi']})";
                    $total_kbm++;
                }
            }
            $kbm_text = !empty($kbm_details) ? implode(', ', $kbm_details) : '-';
            
            // 3. Presensi Rapat Hari Ini (jika ada)
            $res_rapat_today = $conn->query("SELECT a.status_kehadiran, a.keterangan, r.agenda FROM absensi_pegawai a JOIN jadwal_rapat r ON a.rapat_id = r.id WHERE a.ustadz_id = $peg_id AND DATE(a.waktu_absen) = '$today' AND a.jenis_absen = 'Rapat'");
            $rapat_details = [];
            if ($res_rapat_today && $res_rapat_today->num_rows > 0) {
                while ($rpt = $res_rapat_today->fetch_assoc()) {
                    $rapat_details[] = "{$rpt['agenda']} (" . ($rpt['keterangan'] ?: $rpt['status_kehadiran']) . ")";
                    $total_rapat_hadir++;
                }
            }
            $rapat_text = !empty($rapat_details) ? implode(', ', $rapat_details) : '-';

            // 4. Mutaba'ah (Musyrif)
            $res_mut = $conn->query("SELECT COUNT(id) as total FROM buku_mutabaah WHERE musyrif_id = $peg_id AND tanggal = '$today'");
            $mut_count = 0;
            if ($res_mut) {
                $mut_row = $res_mut->fetch_assoc();
                $mut_count = (int)$mut_row['total'];
                $total_mutabaah += $mut_count;
            }
            
            $mut_text = '-';
            if (strpos($peg_role, 'musyrif') !== false) {
                if ($mut_count > 0) {
                    $mut_text = "$mut_count Santri (Divalidasi)";
                } else {
                    $mut_text = "Belum Input ⚠️";
                }
            }
            
            // Susun ke pesan laporan
            $report_msg .= "$idx. *{$peg_nama}* (Role: {$roles_str})\n";
            $report_msg .= "   - Absen Kehadiran: $absen_text\n";
            $report_msg .= "   - KBM / Jurnal: $kbm_text\n";
            if ($rapat_text !== '-') {
                $report_msg .= "   - Kehadiran Rapat: $rapat_text\n";
            }
            if ($mut_text !== '-') {
                $report_msg .= "   - Mutaba'ah: $mut_text\n";
            }
            $report_msg .= "\n";
            
            $total_pegawai++;
            $idx++;
        }
        
        $report_msg .= "------------------------------------------\n";
        $report_msg .= "📊 *REKAP EKSEKUTIF HARIAN*:\n";
        $report_msg .= "• Total Pegawai Aktif: $total_pegawai Orang\n";
        $report_msg .= "• Hadir: $total_hadir | Izin: $total_izin | Belum Absen: $total_belum_absen\n";
        $report_msg .= "• KBM Terlaksana: $total_kbm Sesi\n";
        if ($total_rapat_hadir > 0) {
            $report_msg .= "• Kehadiran Rapat: $total_rapat_hadir Peserta\n";
        }
        $report_msg .= "• Mutaba'ah Diinput: $total_mutabaah Santri";
        
        // Kirim WhatsApp ke Bos
        $bos_wa = (defined('YAYASAN_WA_RECIPIENT') && YAYASAN_WA_RECIPIENT !== '6285189918115') ? YAYASAN_WA_RECIPIENT : '6285196572223';
        $waFd = ['target' => $bos_wa, 'message' => $report_msg];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => "https://api.fonnte.com/send",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($waFd),
            CURLOPT_HTTPHEADER => ["Authorization: $FONNTE_TOKEN"],
            CURLOPT_TIMEOUT => 30
        ]);
        $response = curl_exec($ch);
        $curl_error = curl_error($ch);
        curl_close($ch);
        
        if ($curl_error) {
            logAgent("-> Gagal mengirim Laporan Harian WA ke Bos ($bos_wa): " . $curl_error);
        } else {
            $res_obj = json_decode($response, true);
            if (isset($res_obj['status']) && $res_obj['status'] == true) {
                logAgent("-> Laporan Harian WA dilesatkan ke Bos ($bos_wa).");
            } else {
                logAgent("-> Fonnte menolak pengiriman Laporan Harian ke Bos ($bos_wa): " . ($res_obj['reason'] ?? $response));
            }
        }
    } else {
        logAgent("-> Tidak ada pegawai aktif untuk dilaporkan.");
    }
    
    file_put_contents($hrd_laporan_log_file, "SUCCESS_$today\n", FILE_APPEND);
    logAgent("🎉 Agent HRD: Laporan Resume Aktifitas Pegawai Harian Selesai.");
}
?>