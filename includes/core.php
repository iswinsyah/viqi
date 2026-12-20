<?php
/**
 * SADIGS 4.0 Core Security & Utility Helper
 * Menyediakan: HTML escaping, CSRF protection, Prepared Statement wrapper,
 * API Auth + Same-Origin CORS, dan Validasi Upload File Aman.
 */

if (!function_exists('sadigs_start_session')) {
    function sadigs_start_session(): void {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['SERVER_PORT'] ?? '') == 443)
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            @session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => $is_https,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }
}

if (!function_exists('is_local_environment')) {
    function is_local_environment(): bool {
        $addr = $_SERVER['REMOTE_ADDR'] ?? '';
        $host = $_SERVER['SERVER_NAME'] ?? ($_SERVER['HTTP_HOST'] ?? '');
        return in_array($addr, ['127.0.0.1', '::1'], true)
            || stripos($host, 'localhost') !== false
            || stripos($host, '127.0.0.1') !== false;
    }
}

if (!function_exists('e')) {
    function e($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string {
        sadigs_start_session();
        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string {
        return '<input type="hidden" name="_csrf_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('verify_csrf')) {
    function verify_csrf(?string $token = null): bool {
        sadigs_start_session();
        $session_token = $_SESSION['_csrf_token'] ?? '';
        if ($session_token === '') {
            return false;
        }
        if ($token === null) {
            $token = $_POST['_csrf_token']
                ?? $_SERVER['HTTP_X_CSRF_TOKEN']
                ?? '';
        }
        return is_string($token) && hash_equals($session_token, $token);
    }
}

if (!function_exists('db_query')) {
    /**
     * Eksekusi query dengan mysqli prepared statement secara aman.
     * @return mysqli_stmt|false
     */
    function db_query(mysqli $conn, string $sql, string $types = '', array $params = []) {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return false;
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            $stmt->close();
            return false;
        }
        return $stmt;
    }
}

if (!function_exists('apply_same_origin_cors')) {
    function apply_same_origin_cors(string $methods = 'GET, POST, OPTIONS'): void {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($origin !== '' && $host !== '') {
            $origin_host = parse_url($origin, PHP_URL_HOST);
            $server_host = explode(':', $host)[0];
            if ($origin_host && strcasecmp($origin_host, $server_host) === 0) {
                header("Access-Control-Allow-Origin: $origin");
                header("Vary: Origin");
                header("Access-Control-Allow-Credentials: true");
            }
        }
        header("Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Requested-With");
        header("Access-Control-Allow-Methods: $methods");
    }
}

if (!function_exists('is_authenticated_any')) {
    function is_authenticated_any(): bool {
        sadigs_start_session();
        return !empty($_SESSION['app_user_id'])
            || (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true)
            || (!empty($_SESSION['ustadz_logged_in']) && $_SESSION['ustadz_logged_in'] === true)
            || !empty($_SESSION['ustadz_id'])
            || (!empty($_SESSION['yayasan2_logged_in']) && $_SESSION['yayasan2_logged_in'] === true)
            || (!empty($_SESSION['santri_logged_in']) && $_SESSION['santri_logged_in'] === true)
            || (!empty($_SESSION['orangtua_logged_in']) && $_SESSION['orangtua_logged_in'] === true)
            || (!empty($_SESSION['marketing_logged_in']) && $_SESSION['marketing_logged_in'] === true)
            || !empty($_SESSION['user_id']);
    }
}

if (!function_exists('is_staff_or_admin_session')) {
    function is_staff_or_admin_session(): bool {
        sadigs_start_session();
        if (
            (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true)
            || (!empty($_SESSION['yayasan2_logged_in']) && $_SESSION['yayasan2_logged_in'] === true)
            || (!empty($_SESSION['ustadz_logged_in']) && $_SESSION['ustadz_logged_in'] === true)
            || (!empty($_SESSION['marketing_logged_in']) && $_SESSION['marketing_logged_in'] === true)
            || !empty($_SESSION['ustadz_id'])
        ) {
            return true;
        }
        $user_type = strtolower(trim((string)($_SESSION['app_user_type'] ?? '')));
        if (in_array($user_type, ['pegawai', 'admin', 'yayasan', 'marketing', 'web'], true)) {
            return true;
        }
        $roles_str = strtolower((string)($_SESSION['app_user_roles'] ?? $_SESSION['yayasan_role'] ?? $_SESSION['ustadz_role'] ?? ''));
        $staff_keywords = ['super_admin', 'ketua_yayasan', 'sekretaris_yayasan', 'bendahara_yayasan', 'pengurus_yayasan', 'kepala_sekolah', 'ustadz', 'ustadzah', 'musyrif', 'musyrifah', 'guru', 'tutor', 'marketing', 'tim_marketing', 'web', 'admin_web', 'admin', 'staf', 'staff'];
        foreach ($staff_keywords as $kw) {
            if (strpos($roles_str, $kw) !== false) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('require_api_auth')) {
    function require_api_auth(bool $staff_only = true): void {
        sadigs_start_session();
        $ok = $staff_only ? is_staff_or_admin_session() : is_authenticated_any();
        if (!$ok) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'status' => 'error',
                'message' => 'Akses ditolak. Silakan login terlebih dahulu.'
            ]);
            exit;
        }
    }
}

if (!function_exists('validate_uploaded_file')) {
    /**
     * Validasi file upload berdasarkan ekstensi, MIME asli (finfo), dan ukuran maksimal.
     * @return array{ok:bool, error?:string, ext?:string, mime?:string}
     */
    function validate_uploaded_file(array $file, array $allowed_ext_mime, int $max_bytes = 5242880): array {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'Upload gagal atau file tidak ditemukan.'];
        }
        if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > $max_bytes) {
            $max_mb = round($max_bytes / 1048576, 1);
            return ['ok' => false, 'error' => "Ukuran file melebihi batas maksimal ({$max_mb} MB)."];
        }
        $name = (string)($file['name'] ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || !isset($allowed_ext_mime[$ext])) {
            return ['ok' => false, 'error' => 'Format ekstensi file tidak diizinkan.'];
        }
        // Tolak nama file berbahaya (mis. shell.php.jpg)
        if (preg_match('/\.(php|phtml|phar|htaccess|js|html|svg)\./i', $name)) {
            return ['ok' => false, 'error' => 'Nama file tidak valid.'];
        }
        $tmp = $file['tmp_name'] ?? '';
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'error' => 'Sumber file upload tidak valid.'];
        }
        $mime = '';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = (string)finfo_file($finfo, $tmp);
                finfo_close($finfo);
            }
        }
        $allowed_mimes = (array)$allowed_ext_mime[$ext];
        if ($mime !== '' && !in_array($mime, $allowed_mimes, true)) {
            return ['ok' => false, 'error' => "Tipe konten file tidak sesuai ({$mime})."];
        }
        return ['ok' => true, 'ext' => $ext, 'mime' => $mime];
    }
}

if (!function_exists('run_once_schema_guard')) {
    /**
     * Jalankan DDL/migrasi ringan maksimal 1x per versi deploy di server
     * agar MySQL tidak menerima ratusan CREATE/ALTER TABLE di setiap request.
     */
    function run_once_schema_guard(string $key, callable $fn, string $version = '20261220_v1'): void {
        static $mem_cache = [];
        $cache_key = $key . '_' . $version;
        if (isset($mem_cache[$cache_key])) {
            return;
        }
        $marker_dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'sadigs_schema_guards';
        $marker_file = $marker_dir . DIRECTORY_SEPARATOR . md5(__DIR__ . '|' . $cache_key) . '.done';
        if (is_file($marker_file)) {
            $mem_cache[$cache_key] = true;
            return;
        }
        $fn();
        if (!is_dir($marker_dir)) {
            @mkdir($marker_dir, 0755, true);
        }
        @file_put_contents($marker_file, date('c'));
        $mem_cache[$cache_key] = true;
    }
}
