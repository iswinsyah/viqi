<?php
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/includes/core.php';

// Wajib login staff/marketing/admin agar tabel leads tidak bisa dimanipulasi publik
require_api_auth(true);

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['id']) && isset($_POST['status'])) {
    $id = (int)$_POST['id'];
    $status = trim((string)$_POST['status']);

    if ($id <= 0 || $status === '') {
        http_response_code(400);
        echo "Parameter tidak valid";
        exit;
    }

    $stmt = db_query($conn, "UPDATE leads SET status = ? WHERE id = ?", "si", [$status, $id]);
    if ($stmt) {
        $stmt->close();
        echo "Sukses";
    } else {
        http_response_code(500);
        echo "Gagal memperbarui status lead";
    }
} else {
    http_response_code(400);
    echo "Akses tidak valid";
}
