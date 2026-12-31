<?php
/**
 * Contoh konfigurasi lokal (JANGAN commit file config-local.php ke Git!)
 * Salin file ini menjadi config-local.php di server Hostinger & lokal Anda,
 * lalu isi dengan kredensial database terbaru.
 */
define('DB_HOST', 'localhost');
define('DB_USER', 'GANTI_USERNAME_DB');
define('DB_PASS', 'GANTI_PASSWORD_DB_BARU');
define('DB_NAME', 'GANTI_NAMA_DB');

// Kunci untuk memanggil cron-agent.php?force=... tanpa login (header X-Cron-Key). Acak, minimal 16 karakter.
// define('CRON_KEY', 'isi-di-server');
