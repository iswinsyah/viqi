<?php
/**
 * RankTrackerService
 * Memantau posisi halaman & ranking keyword target Villa Quran di Google Search.
 * Mendukung otomatis 2x/hari via cron-agent.php (07:00 & 16:00 WIB).
 */

require_once __DIR__ . '/../core.php';

class RankTrackerService {
    public static function ensureSchema(mysqli $conn): void {
        run_once_schema_guard('seo_settings_schema', function () use ($conn) {
            $conn->query("CREATE TABLE IF NOT EXISTS seo_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )");
        });
        run_once_schema_guard('seo_keyword_tracker_schema', function () use ($conn) {

            $conn->query("CREATE TABLE IF NOT EXISTS seo_keyword_tracker (
                id INT AUTO_INCREMENT PRIMARY KEY,
                keyword VARCHAR(200) NOT NULL UNIQUE,
                target_domain VARCHAR(150) DEFAULT 'villaquranbaronmalang.com',
                google_page INT DEFAULT 0,
                google_rank INT DEFAULT 0,
                prev_rank INT DEFAULT 0,
                found_url TEXT NULL,
                source_method VARCHAR(60) DEFAULT 'Belum Dicek',
                notes TEXT NULL,
                last_checked_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");

            $cnt_res = $conn->query("SELECT COUNT(id) AS c FROM seo_keyword_tracker");
            $cnt = $cnt_res ? (int)($cnt_res->fetch_assoc()['c'] ?? 0) : 0;
            if ($cnt === 0) {
                $defaults = [
                    ['sekolah tahfidz malang', 3, 24, 'https://villaquranbaronmalang.com/', 'Catatan Awal Incognito'],
                    ['pesantren tahfidz malang', 0, 0, '', 'Menunggu Cek Agent'],
                    ['pesantren digital marketing malang', 0, 0, '', 'Menunggu Cek Agent'],
                    ['pesantren content creator malang', 0, 0, '', 'Menunggu Cek Agent'],
                    ['pesantren solopreneur remaja', 0, 0, '', 'Menunggu Cek Agent'],
                    ['biaya sekolah tahfidz malang', 0, 0, '', 'Menunggu Cek Agent'],
                    ['sekolah tahfidz setara smp sma malang', 0, 0, '', 'Menunggu Cek Agent'],
                    ['pesantren tahfidz batu malang', 0, 0, '', 'Menunggu Cek Agent'],
                ];
                foreach ($defaults as $d) {
                    db_query(
                        $conn,
                        "INSERT IGNORE INTO seo_keyword_tracker (keyword, google_page, google_rank, prev_rank, found_url, source_method) VALUES (?, ?, ?, ?, ?, ?)",
                        "siiiss",
                        [$d[0], $d[1], $d[2], $d[2], $d[3], $d[4]]
                    );
                }
            }
        });
    }

    /**
     * Cek ranking 1 keyword via Serper.dev (jika API key ada) atau AI Lokal (analisa kesiapan & trafik lokal).
     */
    public static function checkSingleKeyword(mysqli $conn, array $row): array {
        $id      = (int)$row['id'];
        $keyword = trim((string)$row['keyword']);
        $domain  = trim((string)($row['target_domain'] ?: 'villaquranbaronmalang.com'));
        $oldRank = (int)($row['google_rank'] ?? 0);

        $serperKey = defined('SERPER_API_KEY') ? trim((string)SERPER_API_KEY) : '';
        if ($serperKey === '') {
            if ($stK = db_query($conn, "SELECT setting_value FROM seo_settings WHERE setting_key = 'serper_api_key' LIMIT 1")) {
                $rk = $stK->get_result()->fetch_assoc();
                $serperKey = trim((string)($rk['setting_value'] ?? ''));
                $stK->close();
            }
        }
        $newRank = $oldRank;
        $newPage = (int)($row['google_page'] ?? 0);
        $foundUrl = (string)($row['found_url'] ?? '');
        $source = 'AI Lokal (Analisa Konten & Trafik)';
        $notes = '';

        // 1. Jika SERPER_API_KEY tersedia: ambil data SERP Google Indonesia (gl=id) nyata
        if ($serperKey !== '') {
            $ch = curl_init('https://google.serper.dev/search');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'q' => $keyword,
                    'gl' => 'id',
                    'hl' => 'id',
                    'num' => 100
                ]),
                CURLOPT_HTTPHEADER => [
                    'X-API-KEY: ' . $serperKey,
                    'Content-Type: application/json'
                ],
                CURLOPT_TIMEOUT => 20,
            ]);
            $resp = curl_exec($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($resp && $http === 200) {
                $json = json_decode($resp, true);
                $organic = $json['organic'] ?? [];
                $matchedRank = 0;
                $matchedUrl = '';
                foreach ($organic as $idx => $item) {
                    $link = (string)($item['link'] ?? '');
                    if (stripos($link, $domain) !== false || stripos($link, 'villaquranindonesia.com') !== false) {
                        $matchedRank = isset($item['position']) ? (int)$item['position'] : ($idx + 1);
                        $matchedUrl = $link;
                        break;
                    }
                }
                $newRank = $matchedRank;
                $newPage = ($matchedRank > 0) ? (int)ceil($matchedRank / 10) : 0;
                $foundUrl = $matchedUrl;
                $source = 'Google SERP Live';
                $notes = ($matchedRank > 0)
                    ? "Terdeteksi di Halaman $newPage (Urutan #$matchedRank)"
                    : "Belum masuk Top 100 Google Indonesia";
            }
        } else {
            // 2. Gunakan Otak AI Lokal (Ollama di PC Server) untuk audit kekuatan keyword dari DB lokal
            $localAiUrl   = defined('LOCAL_AI_URL') ? trim((string)LOCAL_AI_URL) : '';
            $localAiModel = defined('LOCAL_AI_MODEL') ? trim((string)LOCAL_AI_MODEL) : 'qwen2.5-coder:7b';

            // Hitung dukungan artikel & hits organik lokal untuk keyword tersebut
            $kw_like = '%' . $keyword . '%';
            $artCount = 0;
            if ($stA = db_query($conn, "SELECT COUNT(id) AS c FROM artikel WHERE (judul LIKE ? OR meta_keywords LIKE ?) AND status='publish'", "ss", [$kw_like, $kw_like])) {
                $rA = $stA->get_result()->fetch_assoc();
                $artCount = (int)($rA['c'] ?? 0);
                $stA->close();
            }

            if ($localAiUrl !== '') {
                $prompt = "Anda adalah SEO Analyst untuk Villa Quran Baron Malang ($domain). "
                    . "Evaluasi singkat (1 kalimat maksimal 140 karakter) untuk kata kunci '$keyword' yang saat ini memiliki $artCount artikel pendukung di blog dan posisi tercatat Rank #$oldRank (Halaman $newPage). "
                    . "Berikan saran aksi singkat agar naik ke Top 5.";
                $chL = curl_init(rtrim($localAiUrl, '/') . '/api/generate');
                curl_setopt_array($chL, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode([
                        'model' => $localAiModel,
                        'prompt' => $prompt,
                        'stream' => false
                    ]),
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_TIMEOUT => 15,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => false,
                ]);
                $respL = curl_exec($chL);
                $httpL = curl_getinfo($chL, CURLINFO_HTTP_CODE);
                curl_close($chL);
                if ($respL && $httpL === 200) {
                    $decL = json_decode($respL, true);
                    if (!empty($decL['response'])) {
                        $notes = trim(strip_tags((string)$decL['response']));
                        if (strlen($notes) > 180) {
                            $notes = substr($notes, 0, 177) . '...';
                        }
                        $source = 'AI Lokal (' . $localAiModel . ')';
                    }
                }
            }
            if ($notes === '') {
                $notes = "Artikel pendukung di web: $artCount artikel. (Untuk cek posisi Google live otomatis, pasang SERPER_API_KEY atau isi hasil incognito)";
                $source = 'Audit Lokal';
            }
        }

        $now = date('Y-m-d H:i:s');
        if ($stmt = db_query(
            $conn,
            "UPDATE seo_keyword_tracker SET prev_rank = ?, google_page = ?, google_rank = ?, found_url = ?, source_method = ?, notes = ?, last_checked_at = ? WHERE id = ?",
            "iiissssi",
            [$oldRank, $newPage, $newRank, $foundUrl, $source, $notes, $now, $id]
        )) {
            $stmt->close();
        }

        return [
            'keyword' => $keyword,
            'page' => $newPage,
            'rank' => $newRank,
            'source' => $source,
        ];
    }

    public static function runAllChecks(mysqli $conn): array {
        self::ensureSchema($conn);
        $results = [];
        $res = $conn->query("SELECT * FROM seo_keyword_tracker ORDER BY id ASC");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $results[] = self::checkSingleKeyword($conn, $row);
            }
        }
        return $results;
    }
}
