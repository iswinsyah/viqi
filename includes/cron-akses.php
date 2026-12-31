<?php
/** Siapa yang boleh menjalankan cron-agent.php?force=... */

/**
 * Untuk pemanggil otomatis: kunci rahasia CRON_KEY (config-local.php, minimal 16 karakter),
 * dikirim lewat header X-Cron-Key atau parameter key.
 */
function cron_kunci_cocok(): bool
{
    $kunci = defined('CRON_KEY') ? (string)CRON_KEY : (string)getenv('CRON_KEY');
    $kiriman = $_SERVER['HTTP_X_CRON_KEY'] ?? $_GET['key'] ?? '';
    return strlen($kunci) >= 16 && is_string($kiriman) && hash_equals($kunci, $kiriman);
}
