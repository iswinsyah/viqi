<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

// Panggil file koneksi utama agar kredensial database otomatis sama dengan web
require_once 'koneksi.php';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$database;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Self-healing kolom SERP & Keyword jika belum ada
    $cols = $pdo->query("SHOW COLUMNS FROM visitor_footprints")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('search_engine', $cols)) {
        $pdo->exec("ALTER TABLE visitor_footprints ADD COLUMN search_engine VARCHAR(100) NULL AFTER source");
    }
    if (!in_array('keyword', $cols)) {
        $pdo->exec("ALTER TABLE visitor_footprints ADD COLUMN keyword VARCHAR(255) NULL AFTER search_engine");
    }

    $json = file_get_contents('php://input');
    $data = json_decode($json, true);

    if ($data) {
        $sql = "INSERT INTO visitor_footprints 
                (device, os_browser, language, source, search_engine, keyword, campaign, traffic_type, location, isp, visit_time, timezone, page_viewed) 
                VALUES 
                (:device, :os_browser, :language, :source, :search_engine, :keyword, :campaign, :traffic_type, :location, :isp, :time, :timezone, :page_viewed)";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':device' => $data['device'] ?? 'Unknown',
            ':os_browser' => $data['os_browser'] ?? 'Unknown',
            ':language' => $data['language'] ?? 'Unknown',
            ':source' => $data['source'] ?? 'Unknown',
            ':search_engine' => $data['search_engine'] ?? 'Direct',
            ':keyword' => $data['keyword'] ?? '',
            ':campaign' => $data['campaign'] ?? 'Unknown',
            ':traffic_type' => $data['traffic_type'] ?? 'Unknown',
            ':location' => $data['location'] ?? 'Unknown',
            ':isp' => $data['isp'] ?? 'Unknown',
            ':time' => $data['time'] ?? 'Unknown',
            ':timezone' => $data['timezone'] ?? 'Unknown',
            ':page_viewed' => $data['page_viewed'] ?? 'Unknown'
        ]);
        echo json_encode(["status" => "success", "message" => "Jejak terekam"]);
    } else {
        echo json_encode(["status" => "error", "message" => "Data kosong"]);
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "DB error"]);
}
?>
