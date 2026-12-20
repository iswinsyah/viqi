<?php
/**
 * SADIGS 4.0 Global UI Head Assets
 * Menyeragamkan CSS (Tailwind compiled), tipografi (Plus Jakarta Sans + Amiri),
 * ikon (FontAwesome), dan helper feedback UI (Toast / Modal / Loading).
 *
 * Penggunaan sebelum include:
 *   $ui_base_path = '../'; // jika dipanggil dari subfolder seperti yayasan2/
 *   require_once __DIR__ . '/includes/ui-head.php';
 */
$ui_base = $ui_base_path ?? '';
if ($ui_base === '' && strpos($_SERVER['PHP_SELF'] ?? '', '/yayasan2/') !== false) {
    $ui_base = '../';
}
$css_file   = __DIR__ . '/../assets/css/app.min.css';
$has_css    = file_exists($css_file);
$css_ver    = $has_css ? filemtime($css_file) : time();
$js_file    = __DIR__ . '/../assets/js/ui-feedback.js';
$has_js     = file_exists($js_file);
$js_ver     = $has_js ? filemtime($js_file) : time();
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Amiri:wght@400;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<?php if ($has_css): ?>
<link rel="stylesheet" href="<?= htmlspecialchars($ui_base) ?>assets/css/app.min.css?v=<?= $css_ver ?>">
<?php else: ?>
<script src="https://cdn.tailwindcss.com"></script>
<?php endif; ?>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
<?php if ($has_js): ?>
<script src="<?= htmlspecialchars($ui_base) ?>assets/js/ui-feedback.js?v=<?= $js_ver ?>" defer></script>
<?php endif; ?>
