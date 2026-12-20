<?php
/**
 * Dynamic XML Sitemap untuk SEO Villa Quran
 * Otomatis menyertakan halaman publik utama & seluruh artikel yang terbit.
 */
require_once __DIR__ . '/koneksi.php';

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$scheme = $is_https ? 'https://' : 'http://';
$host   = $_SERVER['HTTP_HOST'] ?? 'villaquranbaronmalang.com';
$base   = $scheme . $host;

$static_pages = [
    ['loc' => '/index.html',           'priority' => '1.0', 'changefreq' => 'weekly'],
    ['loc' => '/artikel.php',          'priority' => '0.9', 'changefreq' => 'daily'],
    ['loc' => '/brosur.php',           'priority' => '0.9', 'changefreq' => 'weekly'],
    ['loc' => '/daftar-spmb.html',     'priority' => '0.9', 'changefreq' => 'weekly'],
    ['loc' => '/program.html',         'priority' => '0.8', 'changefreq' => 'monthly'],
    ['loc' => '/biaya.html',           'priority' => '0.8', 'changefreq' => 'monthly'],
    ['loc' => '/asrama.html',          'priority' => '0.7', 'changefreq' => 'monthly'],
    ['loc' => '/fasilitas.html',       'priority' => '0.7', 'changefreq' => 'monthly'],
    ['loc' => '/profil-pengajar.html', 'priority' => '0.7', 'changefreq' => 'monthly'],
    ['loc' => '/tes-kesiapan-anak.php','priority' => '0.7', 'changefreq' => 'monthly'],
];

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

foreach ($static_pages as $p) {
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars($base . $p['loc'], ENT_XML1, 'UTF-8') . "</loc>\n";
    echo "    <changefreq>" . $p['changefreq'] . "</changefreq>\n";
    echo "    <priority>" . $p['priority'] . "</priority>\n";
    echo "  </url>\n";
}

if (isset($conn) && $conn) {
    $sql = "SELECT id, COALESCE(published_at, created_at) AS last_date
            FROM artikel
            WHERE status = 'publish' OR (status = 'jadwalkan' AND published_at <= NOW())
            ORDER BY last_date DESC";
    $res = @$conn->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $id = (int)$row['id'];
            $lastmod = !empty($row['last_date']) ? date('Y-m-d', strtotime($row['last_date'])) : date('Y-m-d');
            echo "  <url>\n";
            echo "    <loc>" . htmlspecialchars($base . '/artikel-detail.php?id=' . $id, ENT_XML1, 'UTF-8') . "</loc>\n";
            echo "    <lastmod>" . $lastmod . "</lastmod>\n";
            echo "    <changefreq>monthly</changefreq>\n";
            echo "    <priority>0.8</priority>\n";
            echo "  </url>\n";
        }
    }
}

echo "</urlset>\n";
