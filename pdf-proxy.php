<?php
/**
 * Safe PDF Proxy for Cross-Origin PDF Flipbook Rendering
 * Dilindungi autentikasi session + anti-SSRF (blokir IP privat/lokal & protokol non-HTTP/HTTPS).
 */

require_once __DIR__ . '/includes/core.php';

apply_same_origin_cors('GET, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    exit;
}

// Wajib login (santri / pegawai / admin) agar tidak disalahgunakan publik sebagai open proxy
if (!is_authenticated_any()) {
    http_response_code(401);
    exit('Unauthorized.');
}

if (!isset($_GET['url'])) {
    http_response_code(400);
    exit('Missing URL parameter.');
}

$pdfUrl = trim($_GET['url']);
if (!filter_var($pdfUrl, FILTER_VALIDATE_URL)) {
    http_response_code(400);
    exit('Invalid URL.');
}

$parsed = parse_url($pdfUrl);
$scheme = strtolower($parsed['scheme'] ?? '');
$host   = strtolower($parsed['host'] ?? '');
$port   = $parsed['port'] ?? null;

if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
    http_response_code(403);
    exit('Disallowed protocol or host.');
}

// Hanya izinkan port standar web
if ($port !== null && !in_array((int)$port, [80, 443], true)) {
    http_response_code(403);
    exit('Disallowed port.');
}

// Anti-SSRF: Pastikan semua IP hasil DNS adalah IP publik (tolak loopback, private, reserved)
$ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (@gethostbynamel($host) ?: []);
if (empty($ips)) {
    http_response_code(400);
    exit('Unresolvable host.');
}
foreach ($ips as $ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        http_response_code(403);
        exit('Blocked private/internal target.');
    }
}

header('Access-Control-Expose-Headers: Accept-Ranges, Content-Encoding, Content-Length, Content-Range');
header('Content-Type: application/pdf');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');

$ch = curl_init($pdfUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false); // Cegah redirect ke IP internal
curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
curl_setopt($ch, CURLOPT_TIMEOUT, 60);

if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=\d*-\d*$/', $_SERVER['HTTP_RANGE'])) {
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Range: ' . $_SERVER['HTTP_RANGE']]);
}

curl_exec($ch);
curl_close($ch);
exit;
