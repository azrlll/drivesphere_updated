<?php
// Shared helpers: sessions, roles, flash messages, CSRF, pricing, availability.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect($path) {
    header('Location: ' . BASE_URL . ltrim($path, '/'));
    exit;
}

function money($amount) {
    return '₱' . number_format((float)$amount, 2);
}

/**
 * Validate a Philippine mobile or landline phone number.
 * Accepts 09XXXXXXXXX, +639XXXXXXXXX, (02) XXXX-XXXX, +63 2 XXXX XXXX, or regional 0XX-XXX-XXXX.
 */
function is_valid_ph_phone($phone) {
    $phone = trim((string)$phone);
    if ($phone === '' || !preg_match('/^\+?[0-9\s\-\(\)]{7,20}$/', $phone)) {
        return false;
    }
    $digits = preg_replace('/\D/', '', $phone);
    if (preg_match('/^(09\d{9}|639\d{9})$/', $digits)) {
        return true;
    }
    if (preg_match('/^(02\d{8}|632\d{8}|0[3-8]\d{7,8}|63[3-8]\d{7,8})$/', $digits)) {
        return true;
    }
    return false;
}

/**
 * Validate and normalize a Philippine mobile number to canonical +639XXXXXXXXX format.
 * Accepts +639XXXXXXXXX, 639XXXXXXXXX, or 09XXXXXXXXX (with optional spaces/hyphens).
 * Returns canonical '+639XXXXXXXXX' or null if invalid.
 */
function normalize_ph_mobile($phone) {
    $phone = trim((string)$phone);
    if ($phone === '' || !preg_match('/^\+?[0-9\s\-]{10,17}$/', $phone)) {
        return null;
    }
    $digits = preg_replace('/\D/', '', $phone);
    if (preg_match('/^0(9\d{9})$/', $digits, $m)) {
        return '+63' . $m[1];
    }
    if (preg_match('/^63(9\d{9})$/', $digits, $m)) {
        return '+63' . $m[1];
    }
    return null;
}

/* ---------- flash messages ---------- */
function flash_set($type, $message) {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $message];
}
function flash_show() {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        $typeMap = [
            'success' => 'flash-success',
            'info'    => 'flash-info',
            'warning' => 'flash-warning',
            'error'   => 'flash-error',
        ];
        $class = $typeMap[$f['type'] ?? ''] ?? 'flash-error';
        echo '<div class="flash ' . $class . '">' . e($f['msg']) . '</div>';
    }
}

/* ---------- CSRF protection for every POST form ---------- */
function csrf_token() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}
function csrf_field() {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}
function csrf_check($redirectFallback = null) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        if ($redirectFallback !== null) {
            redirect($redirectFallback);
        }
        $ref = $_SERVER['HTTP_REFERER'] ?? '';
        if (!empty($ref)) {
            header('Location: ' . $ref);
            exit;
        }
        redirect('login.php');
    }

    $tokenSession = $_SESSION['csrf'] ?? '';
    $tokenPost    = $_POST['csrf'] ?? '';
    $valid = !empty($tokenSession) && !empty($tokenPost) && hash_equals($tokenSession, $tokenPost);

    if (!$valid) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        $isAjax = !empty($_POST['ajax']) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
        if ($isAjax) {
            http_response_code(403);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => false, 'ok' => false, 'error' => 'Your security token expired. Please refresh the page and try again.']);
            exit;
        }
        flash_set('error', 'Your session or security token expired. Please try again.');

        if ($redirectFallback !== null) {
            redirect($redirectFallback);
        }

        $ref = $_SERVER['HTTP_REFERER'] ?? '';
        if (!empty($ref)) {
            $refPath = parse_url($ref, PHP_URL_PATH);
            if ($refPath) {
                header('Location: ' . $ref);
                exit;
            }
        }
        redirect('login.php');
    }
}

/* ---------- persistent remember-me tokens ---------- */
function is_https_request() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on')
        || (isset($_SERVER['HTTP_CF_VISITOR']) && stripos($_SERVER['HTTP_CF_VISITOR'], '"https"') !== false)
        || (isset($_SERVER['REQUEST_SCHEME']) && strtolower($_SERVER['REQUEST_SCHEME']) === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
}

function remember_cookie_name($role) {
    return $role === 'admin' ? 'ds_remember_admin' : 'ds_remember_customer';
}

function set_remember_cookie($cookieName, $value, $expires) {
    if (headers_sent()) return;
    setcookie($cookieName, $value, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function ensure_auth_tokens_schema($pdo) {
    static $checked = false;
    if ($checked) return true;
    $checked = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `auth_tokens` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `user_id` INT NOT NULL,
              `role` ENUM('customer','admin') NOT NULL DEFAULT 'customer',
              `selector` VARCHAR(32) NOT NULL UNIQUE,
              `hashed_validator` VARCHAR(64) NOT NULL,
              `expires_at` DATETIME NOT NULL,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX `idx_auth_user_role` (`user_id`, `role`),
              INDEX `idx_auth_expires` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        return true;
    } catch (PDOException $e) {
        error_log('DriveSphere Auth Tokens Schema Error: ' . $e->getMessage());
        return false;
    }
}

function issue_persistent_token($pdo, $userId, $role, $days = 30) {
    $role = ($role === 'admin') ? 'admin' : 'customer';
    $days = max(1, (int)$days);
    if (!ensure_auth_tokens_schema($pdo)) return false;
    try {
        $pdo->exec("DELETE FROM auth_tokens WHERE expires_at <= NOW()");
        $selector = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $hashed = hash('sha256', $validator);

        // Use MySQL NOW() + INTERVAL so token expiry never mismatches PHP vs DB server timezone
        $st = $pdo->prepare("INSERT INTO auth_tokens (user_id, role, selector, hashed_validator, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))");
        $st->execute([(int)$userId, $role, $selector, $hashed, $days]);

        $cookieVal = $selector . ':' . $validator;
        $_COOKIE[remember_cookie_name($role)] = $cookieVal;
        set_remember_cookie(remember_cookie_name($role), $cookieVal, time() + ($days * 86400));
        return true;
    } catch (Exception $e) {
        error_log('DriveSphere Issue Persistent Token Error: ' . $e->getMessage());
        return false;
    }
}

function clear_persistent_token($pdo, $role) {
    $role = ($role === 'admin') ? 'admin' : 'customer';
    $cookieName = remember_cookie_name($role);
    $raw = $_COOKIE[$cookieName] ?? '';
    if ($raw !== '' && str_contains($raw, ':')) {
        [$selector] = explode(':', $raw, 2);
        if (preg_match('/^[a-f0-9]{32}$/', $selector) && ensure_auth_tokens_schema($pdo)) {
            try {
                $pdo->prepare("DELETE FROM auth_tokens WHERE selector = ? AND role = ?")->execute([$selector, $role]);
            } catch (PDOException $e) {
                error_log('DriveSphere Clear Persistent Token Error: ' . $e->getMessage());
            }
        }
    }
    unset($_COOKIE[$cookieName]);
    set_remember_cookie($cookieName, '', time() - 42000);
}

function restore_persistent_login($role) {
    static $attempted = [];
    $role = ($role === 'admin') ? 'admin' : 'customer';
    if (!empty($attempted[$role])) return false;
    $attempted[$role] = true;

    $cookieName = remember_cookie_name($role);
    $raw = $_COOKIE[$cookieName] ?? '';
    if ($raw === '') {
        return false;
    }
    if (!str_contains($raw, ':')) {
        unset($_COOKIE[$cookieName]);
        set_remember_cookie($cookieName, '', time() - 42000);
        return false;
    }
    [$selector, $validator] = explode(':', $raw, 2);
    if (!preg_match('/^[a-f0-9]{32}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        unset($_COOKIE[$cookieName]);
        set_remember_cookie($cookieName, '', time() - 42000);
        return false;
    }

    try {
        $pdo = getDBConnection();
        if (!ensure_auth_tokens_schema($pdo)) return false;

        $st = $pdo->prepare("
            SELECT t.id AS token_id, t.user_id, t.hashed_validator, u.*
            FROM auth_tokens t
            JOIN users u ON t.user_id = u.id
            WHERE t.selector = ? AND t.role = ? AND u.role = ? AND t.expires_at > NOW()
            LIMIT 1
        ");
        $st->execute([$selector, $role, $role]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        if (!$row || !hash_equals($row['hashed_validator'], hash('sha256', $validator))) {
            $pdo->prepare("DELETE FROM auth_tokens WHERE selector = ?")->execute([$selector]);
            unset($_COOKIE[$cookieName]);
            set_remember_cookie($cookieName, '', time() - 42000);
            return false;
        }

        // Valid persistent token: restore session cleanly without rotating PHPSESSID or racing concurrent tabs
        if ($role === 'admin') {
            login_admin($row);
        } else {
            login_customer($row);
        }
        // Extend sliding 30-day token expiry without invalidating concurrent requests across tabs
        $pdo->prepare("UPDATE auth_tokens SET expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE id = ?")
            ->execute([(int)$row['token_id']]);
        if (!headers_sent()) {
            set_remember_cookie($cookieName, $raw, time() + (30 * 86400));
        }
        return true;
    } catch (Exception $e) {
        error_log('DriveSphere Restore Persistent Login Error: ' . $e->getMessage());
        return false;
    }
}

/* ---------- roles ---------- */
function is_admin() {
    if (!empty($_SESSION['admin_user_id']) && ($_SESSION['admin_user_role'] ?? '') === 'admin') {
        return true;
    }
    if (empty($_SESSION['customer_user_id']) && !empty($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'admin') {
        return true;
    }
    return restore_persistent_login('admin');
}

function is_customer() {
    if (!empty($_SESSION['customer_user_id']) && ($_SESSION['customer_user_role'] ?? '') === 'customer') {
        return true;
    }
    if (empty($_SESSION['admin_user_id']) && !empty($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'customer') {
        return true;
    }
    return restore_persistent_login('customer');
}

function is_logged_in() {
    return is_admin() || is_customer() || !empty($_SESSION['user_id']);
}

function admin_user_id() {
    if (!empty($_SESSION['admin_user_id'])) return (int)$_SESSION['admin_user_id'];
    if (($_SESSION['user_role'] ?? '') === 'admin') return (int)($_SESSION['user_id'] ?? 0);
    return 0;
}

function admin_user_name() {
    return $_SESSION['admin_user_name'] ?? (($_SESSION['user_role'] ?? '') === 'admin' ? ($_SESSION['user_name'] ?? 'Fleet Administrator') : 'Fleet Administrator');
}

function admin_user_email() {
    return $_SESSION['admin_user_email'] ?? (($_SESSION['user_role'] ?? '') === 'admin' ? ($_SESSION['user_email'] ?? 'admin@drivesphere.ph') : 'admin@drivesphere.ph');
}

function customer_user_id() {
    if (!empty($_SESSION['customer_user_id'])) return (int)$_SESSION['customer_user_id'];
    if (($_SESSION['user_role'] ?? '') === 'customer') return (int)($_SESSION['user_id'] ?? 0);
    return 0;
}

function customer_user_name() {
    return $_SESSION['customer_user_name'] ?? (($_SESSION['user_role'] ?? '') === 'customer' ? ($_SESSION['user_name'] ?? '') : '');
}

function customer_user_email() {
    return $_SESSION['customer_user_email'] ?? (($_SESSION['user_role'] ?? '') === 'customer' ? ($_SESSION['user_email'] ?? '') : '');
}

// Safely resolve the relative path of the current request from BASE_URL
function current_relative_url() {
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $basePath = parse_url(BASE_URL, PHP_URL_PATH) ?? '/';
    if ($basePath !== '/' && str_starts_with($uri, $basePath)) {
        $uri = substr($uri, strlen($basePath));
    }
    return ltrim($uri, '/');
}

// Validates and extracts a safe internal redirection target
function get_safe_redirect($param = 'redirect', $default = 'customer/dashboard.php') {
    $target = trim($_GET[$param] ?? $_POST[$param] ?? '');
    if ($target === '') {
        return $default;
    }
    // Prevent open redirect vulnerabilities (no absolute URLs or protocol-relative slashes)
    if (preg_match('#^https?://#i', $target) || str_starts_with($target, '//') || str_starts_with($target, '\\')) {
        return $default;
    }
    $clean = ltrim($target, '/');
    // Prevent login/logout redirect loops
    $pathOnly = strtolower(parse_url($clean, PHP_URL_PATH) ?? $clean);
    if (in_array($pathOnly, ['login.php', 'admin/login.php', 'logout.php', 'admin/logout.php', 'actions/logout.php'], true)) {
        return $default;
    }
    return $clean;
}

// Customer pages: only logged-in customers.
function require_customer() {
    if (!is_customer()) {
        flash_set('error', 'Please log in with your customer account to continue.');
        $current = current_relative_url();
        if ($current !== '' && !str_starts_with($current, 'login.php') && !str_starts_with($current, 'actions/')) {
            redirect('login.php?redirect=' . urlencode($current));
        }
        redirect('login.php');
    }
}
// Admin pages and admin endpoints: only logged-in administrators.
function require_admin() {
    if (!is_admin()) {
        $current = current_relative_url();
        if ($current !== '' && !str_starts_with($current, 'admin/login.php') && !str_starts_with($current, 'admin/logout.php')) {
            redirect('admin/login.php?redirect=' . urlencode($current));
        }
        redirect('admin/login.php');
    }
}

// Start a login session without clobbering a concurrent customer/admin tab in the same browser.
function login_user($user) {
    $hasOtherPortalSession = !empty($_SESSION['admin_user_id']) || !empty($_SESSION['customer_user_id']);
    if (!$hasOtherPortalSession && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(false);
    }
    if (($user['role'] ?? '') === 'admin') {
        login_admin($user);
    } else {
        login_customer($user);
    }
}

function login_admin($user) {
    $_SESSION['admin_user_id']    = (int)$user['id'];
    $_SESSION['admin_user_name']  = $user['first_name'] . ' ' . $user['last_name'];
    $_SESSION['admin_user_email'] = $user['email'];
    $_SESSION['admin_user_role']  = 'admin';

    if (empty($_SESSION['customer_user_id'])) {
        $_SESSION['user_id']    = (int)$user['id'];
        $_SESSION['user_name']  = $user['first_name'] . ' ' . $user['last_name'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_role']  = 'admin';
    }
}

function login_customer($user) {
    $_SESSION['customer_user_id']    = (int)$user['id'];
    $_SESSION['customer_user_name']  = $user['first_name'] . ' ' . $user['last_name'];
    $_SESSION['customer_user_email'] = $user['email'];
    $_SESSION['customer_user_role']  = 'customer';

    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['user_name']  = $user['first_name'] . ' ' . $user['last_name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role']  = 'customer';
}

function logout_admin() {
    try { clear_persistent_token(getDBConnection(), 'admin'); } catch (Exception $e) {}
    unset($_SESSION['admin_user_id'], $_SESSION['admin_user_name'], $_SESSION['admin_user_email'], $_SESSION['admin_user_role']);
    if (($_SESSION['user_role'] ?? '') === 'admin') {
        unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_email'], $_SESSION['user_role']);
    }
    if (empty($_SESSION['customer_user_id']) && empty($_SESSION['user_id'])) {
        logout_user();
    }
}

function logout_customer() {
    try { clear_persistent_token(getDBConnection(), 'customer'); } catch (Exception $e) {}
    unset($_SESSION['customer_user_id'], $_SESSION['customer_user_name'], $_SESSION['customer_user_email'], $_SESSION['customer_user_role']);
    if (($_SESSION['user_role'] ?? '') === 'customer') {
        unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_email'], $_SESSION['user_role']);
    }
    if (empty($_SESSION['admin_user_id']) && empty($_SESSION['user_id'])) {
        logout_user();
    }
}

// Remove all session data and the session cookie.
function logout_user() {
    try {
        $pdo = getDBConnection();
        clear_persistent_token($pdo, 'customer');
        clear_persistent_token($pdo, 'admin');
    } catch (Exception $e) {}
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/* ---------- pricing ---------- */
function rental_days($pickup, $return) {
    $seconds = strtotime($return) - strtotime($pickup);
    return max(1, (int)ceil($seconds / 86400));
}
function calc_price($dailyRate, $days) {
    $total = round($dailyRate * $days, 2);
    $base  = round($total / (1 + VAT_RATE), 2);
    $vat   = round($total - $base, 2);
    return ['days' => $days, 'base' => $base, 'vat' => $vat, 'total' => $total, 'deposit' => SECURITY_DEPOSIT];
}

/* ---------- multi-rate vehicle pricing (service type + driving location) ---------- */
function service_type_label($serviceType) {
    return $serviceType === 'with_driver' ? 'With Driver' : 'Self-Drive (Without Driver)';
}

function service_type_short_label($serviceType) {
    return $serviceType === 'with_driver' ? 'With Driver' : 'Self-Drive';
}

function driving_location_label($location) {
    return $location === 'out_of_town' ? 'Out-of-Town Driving' : 'Within City / City Driving';
}

function driving_location_short_label($location) {
    return $location === 'out_of_town' ? 'Out-of-Town' : 'Within City';
}

/**
 * Returns the configured DB rate matrix for a vehicle without inventing any prices.
 * Keys: ['self_drive' => ['city' => float|null, 'out_of_town' => float|null],
 *        'with_driver' => ['city' => float|null, 'out_of_town' => float|null]]
 */
function get_vehicle_rate_matrix($vehicle) {
    $toRate = static function ($val) {
        if ($val === null || $val === '') return null;
        $num = (float)$val;
        return $num > 0 ? round($num, 2) : null;
    };

    $hasRateCols = array_key_exists('rate_self_city', $vehicle)
        || array_key_exists('rate_self_out_of_town', $vehicle)
        || array_key_exists('rate_driver_city', $vehicle)
        || array_key_exists('rate_driver_out_of_town', $vehicle);

    $matrix = [
        'self_drive' => [
            'city'        => $toRate($vehicle['rate_self_city'] ?? null),
            'out_of_town' => $toRate($vehicle['rate_self_out_of_town'] ?? null),
        ],
        'with_driver' => [
            'city'        => $toRate($vehicle['rate_driver_city'] ?? null),
            'out_of_town' => $toRate($vehicle['rate_driver_out_of_town'] ?? null),
        ],
    ];

    // Backward compatibility: if no explicit 4-tier rate is populated yet, preserve existing DB daily_rate as self_drive city
    $anySet = $matrix['self_drive']['city'] !== null
        || $matrix['self_drive']['out_of_town'] !== null
        || $matrix['with_driver']['city'] !== null
        || $matrix['with_driver']['out_of_town'] !== null;

    if (!$anySet && (!$hasRateCols || !empty($vehicle['daily_rate']))) {
        $existingRate = $toRate($vehicle['daily_rate'] ?? null);
        if ($existingRate !== null) {
            $matrix['self_drive']['city'] = $existingRate;
        }
    }

    return $matrix;
}

function get_vehicle_supported_services($vehicle) {
    $m = get_vehicle_rate_matrix($vehicle);
    $services = [];
    if ($m['self_drive']['city'] !== null || $m['self_drive']['out_of_town'] !== null) {
        $services[] = 'self_drive';
    }
    if ($m['with_driver']['city'] !== null || $m['with_driver']['out_of_town'] !== null) {
        $services[] = 'with_driver';
    }
    return $services;
}

function get_vehicle_supported_locations($vehicle, $serviceType = null) {
    $m = get_vehicle_rate_matrix($vehicle);
    $locs = [];
    if ($serviceType !== null) {
        if (!isset($m[$serviceType])) return [];
        if ($m[$serviceType]['city'] !== null) $locs[] = 'city';
        if ($m[$serviceType]['out_of_town'] !== null) $locs[] = 'out_of_town';
        return $locs;
    }
    if ($m['self_drive']['city'] !== null || $m['with_driver']['city'] !== null) {
        $locs[] = 'city';
    }
    if ($m['self_drive']['out_of_town'] !== null || $m['with_driver']['out_of_town'] !== null) {
        $locs[] = 'out_of_town';
    }
    return $locs;
}

function get_vehicle_configured_rate_count($vehicle) {
    $m = get_vehicle_rate_matrix($vehicle);
    $cnt = 0;
    foreach ($m as $locRates) {
        foreach ($locRates as $r) {
            if ($r !== null) $cnt++;
        }
    }
    return $cnt;
}

function get_vehicle_starting_rate($vehicle) {
    $m = get_vehicle_rate_matrix($vehicle);
    $vals = [];
    foreach ($m as $locRates) {
        foreach ($locRates as $r) {
            if ($r !== null && $r > 0) $vals[] = $r;
        }
    }
    if (!empty($vals)) {
        return min($vals);
    }
    return (float)($vehicle['daily_rate'] ?? 0);
}

function get_vehicle_default_option($vehicle) {
    $m = get_vehicle_rate_matrix($vehicle);
    $order = [
        ['self_drive', 'city'],
        ['self_drive', 'out_of_town'],
        ['with_driver', 'city'],
        ['with_driver', 'out_of_town'],
    ];
    foreach ($order as [$svc, $loc]) {
        if ($m[$svc][$loc] !== null) {
            return ['service_type' => $svc, 'driving_location' => $loc, 'rate' => $m[$svc][$loc]];
        }
    }
    return ['service_type' => 'self_drive', 'driving_location' => 'city', 'rate' => null];
}

function resolve_vehicle_rate($vehicle, $serviceType, $drivingLocation) {
    if (!in_array($serviceType, ['self_drive', 'with_driver'], true)) return null;
    if (!in_array($drivingLocation, ['city', 'out_of_town'], true)) return null;
    $m = get_vehicle_rate_matrix($vehicle);
    return $m[$serviceType][$drivingLocation];
}

/**
 * Full DB-driven rental pricing breakdown for a vehicle, service type, driving location, and days.
 * Returns null if the requested combination is not supported by the vehicle.
 * Always satisfies: base + driver_fee + vat === total.
 */
function calc_rental_pricing($vehicle, $serviceType, $drivingLocation, $days) {
    $days = max(1, (int)$days);
    $rate = resolve_vehicle_rate($vehicle, $serviceType, $drivingLocation);
    if ($rate === null || $rate <= 0) {
        return null;
    }

    $m = get_vehicle_rate_matrix($vehicle);
    $total = round($rate * $days, 2);

    $vehicleDailyRate = $rate;
    $driverFeePerDay = 0.0;
    $driverIncludedInRate = false;

    if ($serviceType === 'with_driver') {
        $matchingSelfRate = $m['self_drive'][$drivingLocation] ?? null;
        if ($matchingSelfRate !== null && $rate > $matchingSelfRate) {
            $vehicleDailyRate = $matchingSelfRate;
            $driverFeePerDay = round($rate - $matchingSelfRate, 2);
            $vehicleGross = round($vehicleDailyRate * $days, 2);
            $driverGross = round($driverFeePerDay * $days, 2);
            $base = round($vehicleGross / (1 + VAT_RATE), 2);
            $driverFee = round($driverGross / (1 + VAT_RATE), 2);
            $vat = round($total - $base - $driverFee, 2);
        } else {
            $driverIncludedInRate = true;
            $driverFee = 0.0;
            $base = round($total / (1 + VAT_RATE), 2);
            $vat = round($total - $base, 2);
        }
    } else {
        $driverFee = 0.0;
        $base = round($total / (1 + VAT_RATE), 2);
        $vat = round($total - $base, 2);
    }

    return [
        'days'                    => $days,
        'service_type'            => $serviceType,
        'service_label'           => service_type_label($serviceType),
        'driving_location'        => $drivingLocation,
        'location_label'          => driving_location_label($drivingLocation),
        'daily_rate'              => $rate,
        'vehicle_daily_rate'      => $vehicleDailyRate,
        'driver_fee_per_day'      => $driverFeePerDay,
        'driver_included_in_rate' => $driverIncludedInRate,
        'base'                    => $base,
        'driver_fee'              => $driverFee,
        'vat'                     => $vat,
        'total'                   => $total,
        'late_fee_per_day'        => round($rate * 0.10, 2),
        'deposit'                 => SECURITY_DEPOSIT,
    ];
}

/**
 * Returns the booking's original agreed per-day rate from the reservation snapshot,
 * never affected by subsequent changes to vehicles.daily_rate.
 */
function get_reservation_applied_rate($b) {
    if (isset($b['daily_rate']) && $b['daily_rate'] !== null && (float)$b['daily_rate'] > 0) {
        return (float)$b['daily_rate'];
    }
    $days = max(1, (int)($b['days'] ?? 1));
    if (!empty($b['total_price']) && (float)$b['total_price'] > 0) {
        return round((float)$b['total_price'] / $days, 2);
    }
    return (float)($b['vehicle_daily_rate'] ?? 0);
}

/* ---------- toll fee responsibility helpers ---------- */
function get_toll_responsibility_options() {
    return [
        'renter_pays' => [
            'key'             => 'renter_pays',
            'label'           => 'Renter pays all toll fees',
            'short'           => 'Renter Pays Tolls',
            'breakdown_val'   => 'Paid Separately by Renter',
            'included'        => false,
            'renter_separate' => true,
            'badge_bg'        => '#fff7ed',
            'badge_border'    => '#fed7aa',
            'badge_color'     => '#c2410c',
            'description'     => 'Toll fees (expressway / RFID / Autosweep / Easytrip) are not included in the rental rate. The renter will pay all toll fees separately.',
            'contract_clause' => 'The Renter is solely responsible for paying all expressway and tollway fees incurred during the rental period separately. Toll charges are not included in the quoted rental total.',
        ],
        'company_pays' => [
            'key'             => 'company_pays',
            'label'           => 'Company pays toll fees',
            'short'           => 'Company Pays Tolls',
            'breakdown_val'   => 'Covered by Company',
            'included'        => true,
            'renter_separate' => false,
            'badge_bg'        => '#ecfdf5',
            'badge_border'    => '#a7f3d0',
            'badge_color'     => '#047857',
            'description'     => 'DriveSphere covers applicable expressway and tollway fees for this rental. No separate toll fee is charged to the customer.',
            'contract_clause' => 'DriveSphere Mobility assumes responsibility for applicable expressway and tollway fees during the agreed rental period. No separate toll charges will be billed to the Renter.',
        ],
        'included_in_package' => [
            'key'             => 'included_in_package',
            'label'           => 'Toll fees are included in the rental package',
            'short'           => 'Tolls Included in Package',
            'breakdown_val'   => 'Included in Package',
            'included'        => true,
            'renter_separate' => false,
            'badge_bg'        => '#eff6ff',
            'badge_border'    => '#bfdbfe',
            'badge_color'     => '#1d4ed8',
            'description'     => 'Applicable toll fees are included in the rental package price. No separate toll charge will be added.',
            'contract_clause' => 'Applicable expressway and tollway fees are included in the agreed rental package total. No separate toll fees are payable by the Renter.',
        ],
        'calculated_separately' => [
            'key'             => 'calculated_separately',
            'label'           => 'Toll fees are calculated separately or settled after the trip',
            'short'           => 'Tolls Settled After Trip',
            'breakdown_val'   => 'Settled After Trip (Not Included)',
            'included'        => false,
            'renter_separate' => true,
            'badge_bg'        => '#fefce8',
            'badge_border'    => '#fde68a',
            'badge_color'     => '#a16207',
            'description'     => 'Toll fees are not included in the quoted total. The customer will pay actual expressway/RFID toll fees separately, calculated and settled after the trip based on verified usage.',
            'contract_clause' => 'Toll fees are excluded from the quoted rental total and will be calculated separately based on verified RFID/tollway receipts and settled by the Renter after the trip. No estimated toll amount is pre-charged.',
        ],
    ];
}

function is_valid_toll_responsibility($key) {
    $opts = get_toll_responsibility_options();
    return is_string($key) && isset($opts[$key]);
}

function get_toll_policy_meta($key) {
    $opts = get_toll_responsibility_options();
    if (is_string($key) && isset($opts[$key])) {
        return $opts[$key];
    }
    return $opts['renter_pays'];
}

function get_service_toll_policies($pdo) {
    $self = get_system_setting($pdo, 'toll_policy_self_drive', 'renter_pays');
    $drv  = get_system_setting($pdo, 'toll_policy_with_driver', 'renter_pays');
    return [
        'self_drive'  => is_valid_toll_responsibility($self) ? $self : 'renter_pays',
        'with_driver' => is_valid_toll_responsibility($drv) ? $drv : 'renter_pays',
    ];
}

/**
 * Resolves the applicable toll fee arrangement for a vehicle and rental service:
 * 1) Vehicle-specific override (if configured by Admin)
 * 2) Service-level default from system_settings (Self-Drive vs With Driver)
 * 3) Fallback 'renter_pays'
 */
function resolve_vehicle_toll_responsibility($pdo, $vehicle, $serviceType = 'self_drive') {
    $vehOverride = trim((string)($vehicle['toll_responsibility'] ?? ''));
    if ($vehOverride !== '' && is_valid_toll_responsibility($vehOverride)) {
        return $vehOverride;
    }
    $svcPolicies = get_service_toll_policies($pdo);
    return ($serviceType === 'with_driver') ? $svcPolicies['with_driver'] : $svcPolicies['self_drive'];
}

/* ---------- rental contract generation & policy helpers ---------- */
function is_confirmed_booking_status($status) {
    return in_array((string)$status, ['reserved', 'en_route', 'returned', 'completed'], true);
}

function get_early_return_policy_options() {
    return [
        'non_refundable' => 'Non-Refundable (Unused rental time is not refunded unless agreed in writing)',
        'partial_refund' => 'Partially Refundable (Unused full days eligible for partial refund per approved company schedule)',
        'full_refund'    => 'Refundable (Unused full rental days refundable upon documented check-in approval)',
        'case_by_case'   => 'Subject to Written Approval (Handled per documented agreement with DriveSphere Fleet Command)',
    ];
}

function get_contract_policy_settings($pdo) {
    $erKey = (string)get_system_setting($pdo, 'contract_early_return_policy', 'non_refundable');
    $opts = get_early_return_policy_options();
    if (!isset($opts[$erKey])) $erKey = 'non_refundable';

    $erDetails = trim((string)get_system_setting(
        $pdo,
        'contract_early_return_details',
        'Unused rental days resulting from an early vehicle return are non-refundable unless a written modification is explicitly approved by DriveSphere Fleet Command. No automatic charges or deductions are applied without an approved company rule and documented agreement.'
    ));
    $lrRules = trim((string)get_system_setting(
        $pdo,
        'contract_late_return_rules',
        'A 30-minute return grace period applies after the scheduled return time. Any anticipated delay must be reported to DriveSphere Fleet Command before the scheduled return deadline. Overtime or additional-day charges apply strictly according to the approved DriveSphere rate schedule and agreed rental rate, and will be documented in the post-rental settlement record.'
    ));

    return [
        'early_return_key'     => $erKey,
        'early_return_label'   => $opts[$erKey],
        'early_return_details' => $erDetails,
        'late_return_rules'    => $lrRules,
    ];
}

function get_contract_damage_policy_sections($hotline = '(02) 8888-3748') {
    return [
        [
            'title' => 'Pre-Release Inspection & Existing Damage',
            'body'  => 'All pre-existing scratches, dents, interior wear, odometer reading, and fuel level must be inspected jointly and recorded before vehicle release. The Renter is not liable for pre-existing conditions documented prior to handover.',
        ],
        [
            'title' => 'Mandatory Reporting of New Damage',
            'body'  => 'Any new vehicle damage, mechanical fault, glass/tire damage, warning indicator, or roadside incident occurring during the rental period must be reported promptly to DriveSphere Fleet Command.',
        ],
        [
            'title' => 'Determination of Damage Responsibility',
            'body'  => 'Responsibility for vehicle damage is determined objectively based on this Rental Contract, pre-release and return inspection records, incident documentation, and applicable insurance terms and exclusions.',
        ],
        [
            'title' => 'Documentation of Repair Costs & Charges',
            'body'  => 'Any repair costs, parts replacement, or applicable charges must be supported by documented inspection findings and an itemized repair or assessment statement before final settlement.',
        ],
        [
            'title' => 'Normal Wear and Tear vs. Actual Damage',
            'body'  => 'Normal wear and tear resulting from ordinary, lawful vehicle operation (such as standard tire tread wear, routine brake wear, or light interior dust) is distinguished from actual damage (such as collisions, dents, broken glass, interior burns/tears, or misuse) and shall not be billed as damage.',
        ],
        [
            'title' => 'Accident Reporting & Emergency Procedures',
            'body'  => 'In the event of a collision, theft, or roadside emergency: (1) prioritize passenger and public safety and move to a safe location if possible; (2) contact local emergency authorities (911 / PNP / MMDA) and obtain an official police or traffic incident report where required; (3) notify DriveSphere 24/7 Fleet Command immediately at ' . $hotline . '; (4) photograph vehicle positions and damage without admitting unauthorized liability; and (5) do not authorize third-party repairs or towing without DriveSphere approval.',
        ],
    ];
}

function get_rental_contract_by_reservation($pdo, $reservationId) {
    try {
        $st = $pdo->prepare("SELECT * FROM rental_contracts WHERE reservation_id = ? LIMIT 1");
        $st->execute([(int)$reservationId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Generates (or returns existing) immutable rental contract for a CONFIRMED booking.
 * Strictly returns null for unconfirmed statuses (pending, rejected, cancelled).
 * Never overwrites an existing contract so historical prices and terms stay preserved.
 */
function ensure_rental_contract_for_confirmed_booking($pdo, $reservationId) {
    $reservationId = (int)$reservationId;
    if ($reservationId <= 0) return null;

    $st = $pdo->prepare("
        SELECT r.*,
               v.brand, v.make, v.model, v.year, v.category, v.plate_number,
               v.transmission, v.fuel_type, v.exterior_color, v.daily_rate AS vehicle_daily_rate,
               u.first_name, u.last_name, u.email AS user_email, u.phone AS user_phone,
               u.license_number AS user_license, u.address AS user_address
        FROM reservations r
        JOIN vehicles v ON r.vehicle_id = v.id
        LEFT JOIN users u ON r.user_id = u.id
        WHERE r.id = ?
        LIMIT 1
    ");
    $st->execute([$reservationId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;

    // Never generate contracts for unconfirmed / declined / cancelled bookings
    if (!is_confirmed_booking_status($r['status'] ?? '')) {
        return null;
    }

    // Preserve existing historical contract untouched
    $existing = get_rental_contract_by_reservation($pdo, $reservationId);
    if ($existing) {
        return $existing;
    }

    // Load merchant profile snapshot
    $merchant = null;
    try {
        $merchant = $pdo->query("SELECT * FROM merchant_profile WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    $companyName = trim((string)($merchant['merchant_name'] ?? 'DriveSphere Mobility'));
    $companyPhone = trim((string)($merchant['phone'] ?? '(02) 8888-3748'));
    $companyEmail = trim((string)($merchant['email'] ?? 'support@drivesphere.ph'));
    $companyAddr = trim((string)($merchant['address'] ?? 'BGC, Taguig City, Philippines'));
    $companyContact = implode(' · ', array_filter([$companyPhone, $companyEmail, $companyAddr]));

    // Build renter snapshot
    $renterName = trim((string)($r['driver_name'] ?? ''));
    if ($renterName === '') {
        $renterName = trim(($r['first_name'] ?? '') . ' ' . (($r['last_name'] ?? '') === '-' ? '' : ($r['last_name'] ?? '')));
    }
    $renterPhone = trim((string)($r['driver_phone'] ?: ($r['user_phone'] ?? '')));
    $renterEmail = trim((string)($r['user_email'] ?? ''));
    $renterAddress = trim((string)($r['renter_address'] ?: ($r['user_address'] ?? '')));
    if ($renterAddress === '') $renterAddress = 'To be verified upon pickup handover';
    $renterId = trim((string)($r['driver_license'] ?: ($r['user_license'] ?? '')));
    if ($renterId === '') {
        $renterId = (($r['service_type'] ?? 'self_drive') === 'with_driver')
            ? 'Valid Government ID (verified at pickup handover)'
            : 'Philippine LTO Driver\'s License (verified at pickup handover)';
    }

    // Build vehicle snapshot
    $brand = trim((string)($r['brand'] ?: $r['make']));
    $vehName = trim($brand . ' ' . ($r['model'] ?? ''));
    $vehPlate = trim((string)($r['plate_number'] ?? ''));
    $vehIdent = 'Fleet Unit #' . (int)$r['vehicle_id'] . ' · ' . (int)($r['year'] ?: date('Y')) . ' ' . ($r['category'] ?: 'Vehicle')
        . (!empty($r['exterior_color']) ? (' · ' . $r['exterior_color']) : '')
        . (!empty($r['transmission']) ? (' · ' . $r['transmission']) : '');

    // Pricing & toll snapshot
    $appliedRate = get_reservation_applied_rate($r);
    $tollKey = $r['toll_responsibility'] ?? 'renter_pays';
    $tollMeta = get_toll_policy_meta($tollKey);
    $polSettings = get_contract_policy_settings($pdo);

    $otherChargesParts = ['Mandatory Government VAT (12%): Included in total agreed amount (' . money($r['vat_amount'] ?? 0) . ')'];
    if (!$tollMeta['included']) {
        $otherChargesParts[] = 'Toll Fees: ' . $tollMeta['label'] . ' (not included in quoted total; paid separately)';
    }
    if (!empty($r['payment_method'])) {
        $otherChargesParts[] = 'Agreed Payment Channel: ' . $r['payment_method'];
    }
    $otherChargesText = implode("\n", $otherChargesParts);

    $damageSections = get_contract_damage_policy_sections($companyPhone ?: '(02) 8888-3748');
    $damageSnapshotJson = json_encode($damageSections, JSON_UNESCAPED_UNICODE);

    // Unique contract number: DS-CTR-YYYY-XXXX
    $nextNum = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM rental_contracts")->fetchColumn();
    $contractNumber = 'DS-CTR-' . date('Y') . '-' . str_pad((string)$nextNum, 4, '0', STR_PAD_LEFT);
    $generatedAt = !empty($r['approved_at']) ? $r['approved_at'] : date('Y-m-d H:i:s');

    // Preserve exact Terms & Conditions version accepted at booking time (never overwritten by future policy edits)
    $ctrTermsId = !empty($r['terms_version_id']) ? (int)$r['terms_version_id'] : null;
    $ctrTermsCode = trim((string)($r['terms_version_code'] ?? ''));
    $ctrTermsAcceptedAt = !empty($r['terms_accepted_at']) ? $r['terms_accepted_at'] : null;
    if ($ctrTermsId === null || $ctrTermsCode === '') {
        $activeTerms = get_active_terms_version($pdo);
        if ($activeTerms) {
            $ctrTermsId = (int)$activeTerms['id'];
            $ctrTermsCode = $activeTerms['version_code'];
            if ($ctrTermsAcceptedAt === null) {
                $ctrTermsAcceptedAt = $r['created_at'] ?? $generatedAt;
            }
        }
    }

    $ins = $pdo->prepare("
        INSERT INTO rental_contracts (
            contract_number, reservation_id, user_id, vehicle_id, booking_reference,
            renter_full_name, renter_phone, renter_email, renter_address, renter_id_details,
            vehicle_name, vehicle_plate, vehicle_identifier, pickup_location, return_location,
            pickup_datetime, return_datetime, rental_days, service_type, driving_location,
            agreed_daily_rate, base_amount, driver_fee, vat_amount,
            toll_responsibility, toll_clause_snapshot, security_deposit,
            other_agreed_charges, total_agreed_amount,
            damage_policy_snapshot, early_return_policy_key, early_return_policy_snapshot,
            late_return_policy_snapshot, company_name_snapshot, company_contact_snapshot,
            terms_version_id, terms_version_code, terms_accepted_at,
            generated_at
        ) VALUES (
            ?,?,?,?,?,
            ?,?,?,?,?,
            ?,?,?,?,?,
            ?,?,?,?,?,
            ?,?,?,?,
            ?,?,?,
            ?,?,
            ?,?,?,
            ?,?,?,
            ?,?,?,
            ?
        )
    ");

    try {
        $ins->execute([
            $contractNumber, $reservationId, $r['user_id'] ?: null, (int)$r['vehicle_id'], $r['reference_code'],
            $renterName, $renterPhone, $renterEmail, $renterAddress, $renterId,
            $vehName, $vehPlate, $vehIdent, $r['pickup_location'], $r['return_location'],
            $r['pickup_date'], $r['return_date'], max(1, (int)$r['days']),
            $r['service_type'] ?? 'self_drive', $r['driving_location'] ?? 'city',
            $appliedRate, (float)($r['base_amount'] ?? 0), (float)($r['driver_fee'] ?? 0), (float)($r['vat_amount'] ?? 0),
            $tollKey, $tollMeta['contract_clause'], (float)($r['deposit_amount'] ?? SECURITY_DEPOSIT),
            $otherChargesText, (float)($r['total_price'] ?? 0),
            $damageSnapshotJson, $polSettings['early_return_key'], $polSettings['early_return_details'],
            $polSettings['late_return_rules'], $companyName, $companyContact,
            $ctrTermsId, $ctrTermsCode !== '' ? $ctrTermsCode : null, $ctrTermsAcceptedAt,
            $generatedAt
        ]);
    } catch (PDOException $e) {
        // Handle rare race condition on unique reservation_id
        $existing = get_rental_contract_by_reservation($pdo, $reservationId);
        if ($existing) return $existing;
        throw $e;
    }

    return get_rental_contract_by_reservation($pdo, $reservationId);
}

/* ---------- vehicle inspection & damage report helpers ---------- */
function get_damage_report_status_options() {
    return [
        'reported'            => ['label' => 'Reported (Pending Review)', 'bg' => '#fef3c7', 'border' => '#fde68a', 'color' => '#92400e'],
        'under_review'        => ['label' => 'Under Contract & Insurance Review', 'bg' => '#e0f2fe', 'border' => '#bae6fd', 'color' => '#0369a1'],
        'approved_for_repair' => ['label' => 'Approved for Repair', 'bg' => '#ffedd5', 'border' => '#fed7aa', 'color' => '#c2410c'],
        'in_repair'           => ['label' => 'In Repair / Shop', 'bg' => '#f3e8ff', 'border' => '#e9d5ff', 'color' => '#7e22ce'],
        'resolved'            => ['label' => 'Resolved & Documented', 'bg' => '#dcfce7', 'border' => '#bbf7d0', 'color' => '#15803d'],
        'closed_no_charge'    => ['label' => 'Closed — No Charge to Renter', 'bg' => '#f1f5f9', 'border' => '#cbd5e1', 'color' => '#475569'],
    ];
}

function get_damage_responsibility_options() {
    return [
        'under_review'      => 'Under Review (Pending Contract & Insurance Assessment)',
        'renter_liable'     => 'Renter Responsible (Per Contract & Inspection Evidence)',
        'insurance_covered' => 'Covered Under Applicable Insurance Policy',
        'normal_wear'       => 'Normal Wear & Tear (No Charge to Renter)',
        'company_absorbed'  => 'Absorbed by Company / Pre-Existing Condition',
        'shared_agreement'  => 'Shared / Documented Settlement Agreement',
    ];
}

/**
 * Validates and decodes stored local photo paths (strictly local uploads/ assets; never external URLs).
 */
function decode_local_photos_json($json) {
    $arr = json_decode((string)$json, true);
    if (!is_array($arr)) return [];
    $root = dirname(__DIR__);
    $out = [];
    foreach ($arr as $p) {
        $clean = ltrim(str_replace('\\', '/', trim((string)$p)), '/');
        if ($clean === '' || str_contains($clean, '..')) continue;
        if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://')) continue;
        if (!str_starts_with($clean, 'uploads/inspections/') && !str_starts_with($clean, 'uploads/damages/')) continue;
        if (is_file($root . '/' . $clean)) {
            $out[] = $clean;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Handles multi-file image uploads into local uploads/inspections or uploads/damages.
 * Returns ['paths' => string[], 'errors' => string[]].
 */
function save_uploaded_report_photos($fileInputName, $subFolder = 'inspections', $prefix = 'photo') {
    $paths = [];
    $errors = [];
    if (empty($_FILES[$fileInputName])) {
        return ['paths' => $paths, 'errors' => $errors];
    }

    $sub = ($subFolder === 'damages') ? 'damages' : 'inspections';
    $targetDir = dirname(__DIR__) . '/uploads/' . $sub;
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0775, true);
    }

    $f = $_FILES[$fileInputName];
    $isMulti = is_array($f['name']);
    $count = $isMulti ? count($f['name']) : 1;
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];

    for ($i = 0; $i < $count; $i++) {
        $name = $isMulti ? ($f['name'][$i] ?? '') : ($f['name'] ?? '');
        $err  = $isMulti ? (int)($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) : (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmp  = $isMulti ? ($f['tmp_name'][$i] ?? '') : ($f['tmp_name'] ?? '');
        $size = $isMulti ? (int)($f['size'][$i] ?? 0) : (int)($f['size'] ?? 0);

        if ($name === '' || $err === UPLOAD_ERR_NO_FILE) continue;
        if ($err !== UPLOAD_ERR_OK) {
            $errors[] = 'Upload failed for ' . $name . ' (error code ' . $err . ').';
            continue;
        }
        if ($size <= 0 || $size > 5 * 1024 * 1024) {
            $errors[] = $name . ' exceeds the 5 MB file size limit.';
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $imgInfo = @getimagesize($tmp);
        if (!in_array($ext, $allowedExts, true) || !$imgInfo || !in_array($imgInfo['mime'] ?? '', $allowedMimes, true)) {
            $errors[] = $name . ' is not a valid JPG, PNG, or WebP image.';
            continue;
        }

        $safePrefix = preg_replace('/[^a-z0-9_\-]/i', '', $prefix) ?: 'photo';
        $filename = $safePrefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $dest = $targetDir . '/' . $filename;
        if (move_uploaded_file($tmp, $dest)) {
            $paths[] = 'uploads/' . $sub . '/' . $filename;
        } else {
            $errors[] = 'Could not save ' . $name . ' to server storage.';
        }
    }

    return ['paths' => $paths, 'errors' => $errors];
}

function get_booking_inspections($pdo, $reservationId) {
    $out = ['pre_release' => null, 'post_return' => null];
    try {
        $st = $pdo->prepare("SELECT * FROM vehicle_inspections WHERE reservation_id = ? ORDER BY id ASC");
        $st->execute([(int)$reservationId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['inspection_type'] === 'pre_release') $out['pre_release'] = $row;
            if ($row['inspection_type'] === 'post_return') $out['post_return'] = $row;
        }
    } catch (Throwable $e) {}
    return $out;
}

function get_booking_damage_reports($pdo, $reservationId) {
    try {
        $st = $pdo->prepare("SELECT * FROM damage_reports WHERE reservation_id = ? ORDER BY created_at DESC, id DESC");
        $st->execute([(int)$reservationId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/* ---------- renter verification & protected document helpers ---------- */
function private_docs_dir() {
    $dir = dirname(__DIR__) . '/uploads/private_docs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $hta = $dir . '/.htaccess';
    if (!is_file($hta)) {
        @file_put_contents($hta, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\nOptions -ExecCGI -Indexes\n");
    }
    return $dir;
}

function get_supported_document_types() {
    return [
        'government_id' => [
            'key'         => 'government_id',
            'category'    => 'Required Identity Document',
            'label'       => 'Government-Issued ID',
            'subtypes'    => [
                'Philippine National ID (PhilSys)',
                'Passport',
                'PRC ID',
                'UMID / SSS / GSIS ID',
                'Postal / Voter\'s / Other Gov\'t ID',
            ],
            'has_expiry'  => true,
            'has_number'  => true,
            'description' => 'Clear front photo or PDF scan of a valid National ID, Passport, PRC ID, or other accepted Philippine government-issued ID.',
        ],
        'drivers_license' => [
            'key'         => 'drivers_license',
            'category'    => 'Required Driving Document (Self-Drive)',
            'label'       => 'Valid Driver\'s License',
            'subtypes'    => [
                'Philippine LTO Non-Professional License',
                'Philippine LTO Professional License',
                'International Driving Permit (IDP)',
            ],
            'has_expiry'  => true,
            'has_number'  => true,
            'description' => 'Required for Self-Drive rentals. Must be unexpired and clearly legible (front copy).',
        ],
        'selfie_with_id' => [
            'key'         => 'selfie_with_id',
            'category'    => 'Required Identity Verification',
            'label'       => 'Selfie Photo with Submitted ID',
            'subtypes'    => ['Live Selfie Holding Government ID'],
            'has_expiry'  => false,
            'has_number'  => false,
            'description' => 'Clear selfie holding your submitted government-issued ID next to your face so staff can verify account ownership.',
        ],
        'proof_of_address' => [
            'key'         => 'proof_of_address',
            'category'    => 'Required Identity Verification',
            'label'       => 'Proof of Billing or Proof of Address',
            'subtypes'    => [
                'Utility Bill (Electric / Water / Internet)',
                'Barangay Certificate of Residency',
                'Bank / Credit Statement (Account Numbers Masked)',
                'Lease / Tenancy Contract',
            ],
            'has_expiry'  => false,
            'has_number'  => false,
            'description' => 'Recent utility bill, barangay residency certificate, or billing statement showing your name and current residential address. Mask sensitive account numbers before uploading.',
        ],
        'company_id' => [
            'key'         => 'company_id',
            'category'    => 'Additional Verification (When Applicable)',
            'label'       => 'Company ID (When Applicable)',
            'subtypes'    => ['Corporate / Employee ID', 'Business Registration / DTI'],
            'has_expiry'  => true,
            'has_number'  => false,
            'description' => 'Additional corporate or employee ID when applicable for business/corporate rentals and employer verification.',
        ],
        'payment_verification' => [
            'key'         => 'payment_verification',
            'category'    => 'Additional Verification (When Applicable)',
            'label'       => 'Approved Payment / Deposit Verification',
            'subtypes'    => [
                'Cash on Pickup Hub Confirmation',
                'Approved Payment Provider Verification Receipt',
                'Corporate Billing Authorization Letter',
            ],
            'has_expiry'  => false,
            'has_number'  => false,
            'description' => 'Additional proof of approved payment/deposit arrangement when applicable. NEVER upload payment card photos or enter complete card numbers or CVV.',
        ],
        'nbi_clearance' => [
            'key'         => 'nbi_clearance',
            'category'    => 'Conditional Policy Document',
            'label'       => 'NBI Clearance',
            'subtypes'    => ['Valid NBI Clearance'],
            'has_expiry'  => true,
            'has_number'  => true,
            'description' => 'Additional clearance document requested only when explicitly required by an approved DriveSphere rental policy with a documented business reason.',
        ],
    ];
}

function get_document_status_options() {
    return [
        'pending'  => ['label' => 'Pending Review', 'bg' => '#fef3c7', 'border' => '#fde68a', 'color' => '#92400e'],
        'approved' => ['label' => 'Approved', 'bg' => '#dcfce7', 'border' => '#bbf7d0', 'color' => '#15803d'],
        'rejected' => ['label' => 'Rejected', 'bg' => '#fee2e2', 'border' => '#fecaca', 'color' => '#b91c1c'],
        'expired'  => ['label' => 'Expired', 'bg' => '#f1f5f9', 'border' => '#cbd5e1', 'color' => '#475569'],
    ];
}

function get_nbi_policy_options() {
    return [
        'none'        => 'Not Required (When Policy Not Enabled — Recommended Default)',
        'out_of_town' => 'Required for Out-of-Town Rentals Only',
        'self_drive'  => 'Required for Self-Drive Rentals',
        'all'         => 'Required for All Rentals',
    ];
}

function get_verification_policy_settings($pdo) {
    $nbiPol = (string)get_system_setting($pdo, 'verify_nbi_policy', 'none');
    $nbiOpts = get_nbi_policy_options();
    if (!isset($nbiOpts[$nbiPol])) $nbiPol = 'none';
    $nbiReason = trim((string)get_system_setting($pdo, 'verify_nbi_business_reason', ''));
    // NBI Clearance cannot be enforced without an approved business reason
    if ($nbiPol !== 'none' && $nbiReason === '') {
        $nbiPol = 'none';
    }
    return [
        'require_self_drive'  => get_system_setting($pdo, 'verify_require_self_drive', '1') === '1',
        'require_with_driver' => get_system_setting($pdo, 'verify_require_with_driver', '1') === '1',
        'nbi_policy'          => $nbiPol,
        'nbi_policy_label'    => $nbiOpts[$nbiPol],
        'nbi_business_reason' => $nbiReason,
        'retention_days'      => max(30, min(730, (int)get_system_setting($pdo, 'verify_doc_retention_days', '90'))),
    ];
}

function get_required_documents_for_booking($pdo, $serviceType = 'self_drive', $drivingLocation = 'city') {
    $cfg = get_verification_policy_settings($pdo);
    $req = [];
    if ($serviceType === 'with_driver') {
        if ($cfg['require_with_driver']) {
            // Customer is not driving: require identity + selfie + address verification (driver's license NOT required)
            $req = ['government_id', 'selfie_with_id', 'proof_of_address'];
        }
    } else {
        if ($cfg['require_self_drive']) {
            // Self-drive requires approved driver's license, identity verification, selfie, and address proof
            $req = ['government_id', 'drivers_license', 'selfie_with_id', 'proof_of_address'];
        }
    }

    $nbiRequired = false;
    if ($cfg['nbi_policy'] === 'all') {
        $nbiRequired = true;
    } elseif ($cfg['nbi_policy'] === 'self_drive' && $serviceType === 'self_drive') {
        $nbiRequired = true;
    } elseif ($cfg['nbi_policy'] === 'out_of_town' && $drivingLocation === 'out_of_town') {
        $nbiRequired = true;
    }

    if ($nbiRequired && !in_array('nbi_clearance', $req, true)) {
        $req[] = 'nbi_clearance';
    }

    return [
        'required'     => $req,
        'nbi_required' => $nbiRequired,
        'nbi_reason'   => $cfg['nbi_business_reason'],
    ];
}

function is_private_document_file_present($storedFilename) {
    $base = basename(trim((string)$storedFilename));
    if ($base === '' || str_contains($base, '..') || $base === '.htaccess' || $base === 'index.html') {
        return false;
    }
    $dirReal = realpath(private_docs_dir());
    if (!$dirReal) return false;
    $target = realpath($dirReal . DIRECTORY_SEPARATOR . $base);
    if (!$target || !str_starts_with($target, $dirReal) || !is_file($target)) {
        return false;
    }
    return ((int)@filesize($target)) > 0;
}

function get_customer_documents_map($pdo, $userId) {
    $map = [];
    $today = date('Y-m-d');
    try {
        $st = $pdo->prepare("SELECT * FROM customer_documents WHERE user_id = ? ORDER BY id ASC");
        $st->execute([(int)$userId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['expires_at']) && $row['expires_at'] < $today && in_array($row['status'], ['approved', 'pending'], true)) {
                $row['status'] = 'expired';
                $pdo->prepare("UPDATE customer_documents SET status = 'expired' WHERE id = ?")->execute([(int)$row['id']]);
            }
            $map[$row['document_type']] = $row;
        }
    } catch (Throwable $e) {}
    return $map;
}

function evaluate_customer_verification($pdo, $userId, $serviceType = 'self_drive', $drivingLocation = 'city', $checkFilesOnDisk = false) {
    $reqInfo = get_required_documents_for_booking($pdo, $serviceType, $drivingLocation);
    $required = $reqInfo['required'];
    $allTypes = get_supported_document_types();
    $docs = get_customer_documents_map($pdo, $userId);

    $approved = [];
    $missing = [];
    $pending = [];
    $rejected = [];
    $expired = [];
    $checklist = [];

    foreach ($required as $dt) {
        $label = $allTypes[$dt]['label'] ?? $dt;
        if (!isset($docs[$dt])) {
            $missing[$dt] = $label;
            $checklist[] = [
                'key'        => $dt,
                'label'      => $label,
                'status'     => 'not_submitted',
                'doc'        => null,
                'file_valid' => false,
            ];
            continue;
        }

        $docRow = $docs[$dt];
        $fileValid = $checkFilesOnDisk ? is_private_document_file_present($docRow['stored_filename'] ?? '') : true;
        if ($checkFilesOnDisk && !$fileValid) {
            $missing[$dt] = $label;
            $checklist[] = [
                'key'        => $dt,
                'label'      => $label,
                'status'     => 'not_submitted',
                'doc'        => $docRow,
                'file_valid' => false,
            ];
            continue;
        }

        $st = $docRow['status'] ?? 'pending';
        if ($st === 'approved') {
            $approved[$dt] = $label;
        } elseif ($st === 'rejected') {
            $rejected[$dt] = [
                'label'  => $label,
                'reason' => trim((string)($docRow['rejection_reason'] ?? 'Rejected by admin')),
            ];
        } elseif ($st === 'expired') {
            $expired[$dt] = $label;
        } else {
            $st = 'pending';
            $pending[$dt] = $label;
        }

        $checklist[] = [
            'key'        => $dt,
            'label'      => $label,
            'status'     => $st,
            'doc'        => $docRow,
            'file_valid' => $fileValid,
        ];
    }

    $eligible = empty($missing) && empty($pending) && empty($rejected) && empty($expired);
    $submittedComplete = empty($missing) && empty($rejected) && empty($expired);

    $parts = [];
    if (!empty($missing))  $parts[] = 'Missing: ' . implode(', ', $missing);
    if (!empty($pending))  $parts[] = 'Pending admin review: ' . implode(', ', $pending);
    if (!empty($expired))  $parts[] = 'Expired (please replace): ' . implode(', ', $expired);
    if (!empty($rejected)) {
        $rejStrs = [];
        foreach ($rejected as $ri) {
            $rejStrs[] = $ri['label'] . ($ri['reason'] !== '' ? ' (' . $ri['reason'] . ')' : '');
        }
        $parts[] = 'Rejected (please replace): ' . implode(', ', $rejStrs);
    }

    $svcLbl = service_type_short_label($serviceType);
    $summary = $eligible
        ? ('Your verification documents are approved for ' . $svcLbl . ' bookings.')
        : ('Verification required before ' . $svcLbl . ' booking. ' . implode(' | ', $parts) . '.');

    return [
        'eligible'           => $eligible,
        'submitted_complete' => $submittedComplete,
        'checklist'          => $checklist,
        'service_type'       => $serviceType,
        'driving_location'   => $drivingLocation,
        'required'           => $required,
        'approved'           => $approved,
        'missing'            => $missing,
        'pending'            => $pending,
        'rejected'           => $rejected,
        'expired'            => $expired,
        'nbi_required'       => $reqInfo['nbi_required'],
        'nbi_reason'         => $reqInfo['nbi_reason'],
        'summary_message'    => $summary,
    ];
}

function sync_user_verification_status($pdo, $userId) {
    $uid = (int)$userId;
    if ($uid <= 0) return 'incomplete';
    try {
        $st = $pdo->prepare("SELECT verification_status, verification_intent FROM users WHERE id = ? LIMIT 1");
        $st->execute([$uid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return 'incomplete';

        $intent = ($u['verification_intent'] ?? '') === 'with_driver' ? 'with_driver' : 'self_drive';
        $currStatus = (string)($u['verification_status'] ?? 'incomplete');
        $eval = evaluate_customer_verification($pdo, $uid, $intent, 'city', false);

        $newStatus = $currStatus;
        if ($eval['eligible']) {
            // Do not auto-mark 'verified' unless an admin explicitly approved them (unless already 'verified')
            if ($currStatus !== 'verified') {
                $newStatus = 'pending';
            }
        } elseif (!empty($eval['rejected'])) {
            $newStatus = 'rejected';
        } elseif (!empty($eval['missing']) || !empty($eval['expired'])) {
            $newStatus = 'incomplete';
        } elseif ($eval['submitted_complete']) {
            if ($currStatus === 'verified' || $currStatus === 'rejected' || $currStatus === 'incomplete') {
                $newStatus = 'pending';
            }
        }

        if ($newStatus !== $currStatus) {
            if ($newStatus === 'verified') {
                $pdo->prepare("UPDATE users SET verification_status = ? WHERE id = ?")->execute([$newStatus, $uid]);
            } else {
                $pdo->prepare("
                    UPDATE users
                    SET verification_status = ?,
                        verification_approved_at = NULL,
                        verification_approved_by = NULL,
                        verification_approved_by_name = NULL
                    WHERE id = ?
                ")->execute([$newStatus, $uid]);
            }
        }
        return $newStatus;
    } catch (Throwable $e) {
        error_log('DriveSphere Sync User Verification Error: ' . $e->getMessage());
        return 'incomplete';
    }
}

function can_admin_approve_renter($pdo, $userId, $serviceType = null) {
    $uid = (int)$userId;
    $st = $pdo->prepare("SELECT id, verification_intent FROM users WHERE id = ? AND role = 'customer' LIMIT 1");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        return [
            'allowed' => false,
            'intent'  => 'self_drive',
            'eval'    => null,
            'error'   => 'Customer account not found.',
        ];
    }
    $intent = in_array($serviceType, ['self_drive', 'with_driver'], true)
        ? $serviceType
        : (($u['verification_intent'] ?? '') === 'with_driver' ? 'with_driver' : 'self_drive');

    $eval = evaluate_customer_verification($pdo, $uid, $intent, 'city', true);
    if (!$eval['eligible']) {
        $issues = [];
        if (!empty($eval['missing']))  $issues[] = 'Not Submitted / Missing: ' . implode(', ', $eval['missing']);
        if (!empty($eval['pending']))  $issues[] = 'Pending Review (approve each file first): ' . implode(', ', $eval['pending']);
        if (!empty($eval['expired']))  $issues[] = 'Expired: ' . implode(', ', $eval['expired']);
        if (!empty($eval['rejected'])) {
            $rLabels = array_map(static fn($r) => $r['label'], $eval['rejected']);
            $issues[] = 'Rejected: ' . implode(', ', $rLabels);
        }
        return [
            'allowed' => false,
            'intent'  => $intent,
            'eval'    => $eval,
            'error'   => 'Cannot mark renter as Verified (' . service_type_short_label($intent) . '). All required documents must be submitted and individually Approved first. Attention needed — ' . implode('; ', $issues) . '.',
        ];
    }

    return [
        'allowed' => true,
        'intent'  => $intent,
        'eval'    => $eval,
        'error'   => '',
    ];
}

function looks_like_payment_card_number($text) {
    $digits = preg_replace('/\D/', '', (string)$text);
    return strlen($digits) >= 13 && strlen($digits) <= 19;
}

function save_private_verification_document($fileInputName, $userId, $docType) {
    if (empty($_FILES[$fileInputName]) || (int)($_FILES[$fileInputName]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Please choose a JPG, PNG, WebP, or PDF document to upload.'];
    }
    $f = $_FILES[$fileInputName];
    if ((int)$f['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'File upload failed (error code ' . (int)$f['error'] . ').'];
    }
    $size = (int)($f['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Document file must be between 1 byte and 5 MB.'];
    }
    $origName = basename((string)($f['name'] ?? 'document'));
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
    if (!in_array($ext, $allowedExts, true)) {
        return ['ok' => false, 'error' => 'Invalid file type. Only JPG, PNG, WebP, and PDF files are accepted.'];
    }

    $tmp = (string)$f['tmp_name'];
    $mime = '';
    if ($ext === 'pdf') {
        $fh = @fopen($tmp, 'rb');
        $head = $fh ? fread($fh, 5) : '';
        if ($fh) fclose($fh);
        if ($head !== '%PDF-') {
            return ['ok' => false, 'error' => 'The uploaded file is not a valid PDF document.'];
        }
        $mime = 'application/pdf';
    } else {
        $info = @getimagesize($tmp);
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!$info || !in_array($info['mime'] ?? '', $allowedMimes, true)) {
            return ['ok' => false, 'error' => 'The uploaded file is not a valid JPG, PNG, or WebP image.'];
        }
        $mime = (string)$info['mime'];
    }

    $dir = private_docs_dir();
    $safeType = preg_replace('/[^a-z0-9_]/', '', strtolower($docType)) ?: 'doc';
    $stored = 'doc_u' . (int)$userId . '_' . $safeType . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = $dir . '/' . $stored;

    if (!move_uploaded_file($tmp, $dest)) {
        return ['ok' => false, 'error' => 'Failed to save the document into protected storage.'];
    }

    return [
        'ok'                => true,
        'stored_filename'   => $stored,
        'original_filename' => substr(preg_replace('/[^\w\.\-\s]/', '_', $origName), 0, 180),
        'mime_type'         => $mime,
        'file_size'         => $size,
    ];
}

function delete_private_document_file($storedFilename) {
    $base = basename(trim((string)$storedFilename));
    if ($base === '' || str_contains($base, '..') || $base === '.htaccess' || $base === 'index.html') {
        return;
    }
    $dirReal = realpath(private_docs_dir());
    if (!$dirReal) return;
    $target = realpath($dirReal . DIRECTORY_SEPARATOR . $base);
    if ($target && str_starts_with($target, $dirReal) && is_file($target)) {
        @unlink($target);
    }
}

/* ---------- vehicle image resolver ---------- */
function resolve_vehicle_local_image($pathOrUrl, $brandModel = '') {
    $root = dirname(__DIR__);
    $clean = ltrim(str_replace('\\', '/', trim((string)$pathOrUrl)), '/');

    if ($clean !== '' && is_file($root . '/' . $clean)) {
        return $clean;
    }

    if ($clean !== '') {
        $base = basename($clean);
        foreach (['assets/images/vehicles/', 'images/vehicles/', 'images/'] as $dir) {
            if (is_file($root . '/' . $dir . $base)) {
                return $dir . $base;
            }
        }
    }

    if ($brandModel !== '') {
        $words = preg_split('/[^a-z0-9]+/i', strtolower(trim($brandModel)), -1, PREG_SPLIT_NO_EMPTY);
        $slugs = [];
        if (count($words) >= 2) {
            $slugs[] = implode('-', $words);
            $slugs[] = $words[0] . '-' . $words[1];
            if (count($words) >= 3) {
                $slugs[] = $words[0] . '-' . $words[1] . '-' . $words[2];
            }
        } elseif (count($words) === 1) {
            $slugs[] = $words[0];
        }
        foreach (array_unique($slugs) as $slug) {
            foreach (['jpg', 'png', 'webp', 'jpeg'] as $ext) {
                $cand = 'assets/images/vehicles/' . $slug . '.' . $ext;
                if (is_file($root . '/' . $cand)) {
                    return $cand;
                }
            }
        }
    }

    return null;
}

function vehicle_image_url($pathOrUrl, $brandModel = '') {
    $raw = trim((string)$pathOrUrl);
    if ($raw !== '' && (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://'))) {
        return $raw;
    }
    $resolved = resolve_vehicle_local_image($raw, $brandModel);
    if ($resolved !== null) {
        return BASE_URL . $resolved;
    }
    return BASE_URL . 'images/DriveSphere_logo.jpg';
}

/* ---------- availability ---------- */
// Returns map [vehicle_id => true] for vehicles with any active (pending/reserved/en_route)
// ongoing or upcoming reservation so catalog cards match vehicle details 1:1.
function get_currently_booked_vehicle_ids($pdo) {
    try {
        $rows = $pdo->query("
            SELECT DISTINCT vehicle_id
            FROM reservations
            WHERE status IN ('pending', 'reserved', 'en_route')
              AND return_date >= NOW()
        ")->fetchAll(PDO::FETCH_COLUMN);
        return array_fill_keys(array_map('intval', $rows), true);
    } catch (Throwable $e) {
        return [];
    }
}

// Returns map [vehicle_id => return_date SQL] for Admin-approved ('reserved'/'en_route') active bookings
function get_approved_return_dates_map($pdo) {
    try {
        $rows = $pdo->query("
            SELECT vehicle_id, MAX(return_date) AS next_return
            FROM reservations
            WHERE status = 'en_route'
               OR (status = 'reserved' AND return_date >= NOW())
            GROUP BY vehicle_id
        ")->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['vehicle_id']] = $r['next_return'];
        }
        return $map;
    } catch (Throwable $e) {
        return [];
    }
}

// A vehicle is free when it is not in maintenance, is posted, and no active
// (pending / reserved / en_route) rental overlaps the requested dates.
function vehicle_is_available($pdo, $vehicleId, $pickup, $return, $ignoreReservationId = 0) {
    $v = $pdo->prepare("SELECT status, is_posted FROM vehicles WHERE id = ?");
    $v->execute([$vehicleId]);
    $row = $v->fetch();
    if (!$row || $row['status'] === 'maintenance' || empty($row['is_posted'])) {
        return false;
    }
    $q = $pdo->prepare("SELECT COUNT(*) FROM reservations
        WHERE vehicle_id = ? AND id <> ? AND status IN ('pending','reserved','en_route')
        AND pickup_date < ? AND return_date > ?");
    $q->execute([$vehicleId, $ignoreReservationId, $return, $pickup]);
    return $q->fetchColumn() == 0;
}

/* ---------- notifications ---------- */
function add_notification($pdo, $userId, $audience, $type, $title, $message, $link = null) {
    $s = $pdo->prepare("INSERT INTO notifications (user_id, audience, type, title, message, link) VALUES (?,?,?,?,?,?)");
    $s->execute([$userId, $audience, $type, $title, $message, $link]);
}

/* ---------- system settings & branches ---------- */
function clear_system_settings_cache() {
    $GLOBALS['_ds_settings_cache'] = [];
}

function get_system_setting($pdo, $key, $default = null) {
    if (!isset($GLOBALS['_ds_settings_cache']) || !is_array($GLOBALS['_ds_settings_cache'])) {
        $GLOBALS['_ds_settings_cache'] = [];
    }
    if (!array_key_exists($key, $GLOBALS['_ds_settings_cache'])) {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
            $st->execute([$key]);
            $val = $st->fetchColumn();
            $GLOBALS['_ds_settings_cache'][$key] = ($val !== false) ? $val : $default;
        } catch (Exception $e) {
            $GLOBALS['_ds_settings_cache'][$key] = $default;
        }
    }
    return $GLOBALS['_ds_settings_cache'][$key];
}

function get_all_branches($pdo, $activeOnly = true, $onlyWithAvailableVehicles = false) {
    try {
        $conds = [];
        if ($activeOnly) $conds[] = "b.is_active = 1";
        if ($onlyWithAvailableVehicles) {
            $conds[] = "EXISTS (SELECT 1 FROM vehicles v WHERE v.branch_id = b.id AND v.is_posted = 1 AND v.status <> 'maintenance')";
        }
        $sql = "SELECT b.* FROM branches b" . ($conds ? " WHERE " . implode(" AND ", $conds) : "") . " ORDER BY b.id ASC";
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

function get_branch_by_id_or_code($pdo, $idOrCode) {
    try {
        if (is_numeric($idOrCode)) {
            $st = $pdo->prepare("SELECT * FROM branches WHERE id = ?");
            $st->execute([(int)$idOrCode]);
        } else {
            $st = $pdo->prepare("SELECT * FROM branches WHERE code = ? OR name = ?");
            $st->execute([$idOrCode, $idOrCode]);
        }
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {
        return null;
    }
}

function get_office_hours_config($pdo) {
    $start = substr(trim((string)get_system_setting($pdo, 'office_hours_start', '08:00')), 0, 5);
    $end   = substr(trim((string)get_system_setting($pdo, 'office_hours_end', '20:00')), 0, 5);
    if (!preg_match('/^\d{2}:\d{2}$/', $start)) $start = '08:00';
    if (!preg_match('/^\d{2}:\d{2}$/', $end))   $end   = '20:00';
    $startTs = strtotime('2000-01-01 ' . $start . ':00');
    $endTs   = strtotime('2000-01-01 ' . $end . ':00');
    if (!$startTs || !$endTs || $endTs <= $startTs) {
        $start = '08:00';
        $end = '20:00';
        $startTs = strtotime('2000-01-01 08:00:00');
        $endTs   = strtotime('2000-01-01 20:00:00');
    }
    $slots = [];
    for ($t = $startTs; $t <= $endTs; $t += 1800) {
        $slots[date('H:i', $t)] = date('h:i A', $t);
    }
    $endKey = date('H:i', $endTs);
    if (!isset($slots[$endKey])) {
        $slots[$endKey] = date('h:i A', $endTs);
    }
    return [
        'start'      => $start,
        'end'        => $end,
        'start_sql'  => $start . ':00',
        'end_sql'    => $end . ':00',
        'label'      => date('g:i A', $startTs) . ' – ' . date('g:i A', $endTs),
        'slots'      => $slots,
    ];
}

function get_advance_policy_config($pdo) {
    $min  = (float)get_system_setting($pdo, 'advance_min_hours', 48);
    $max  = (float)get_system_setting($pdo, 'advance_max_hours', 72);
    $lead = (float)get_system_setting($pdo, 'lead_time_min_hours', 1);
    if ($max < $min) {
        $max = $min + 24;
    }
    return ['min' => $min, 'max' => $max, 'lead' => $lead];
}

function get_same_day_mode_options() {
    return [
        'enabled'           => 'Enabled (All Available Vehicles)',
        'disabled'          => 'Disabled (Advance Reservations Only)',
        'selected_vehicles' => 'Available Only for Selected Vehicles',
        'selected_hours'    => 'Available Only During Selected Hours',
    ];
}

function get_same_day_policy_config($pdo) {
    $mode = trim((string)get_system_setting($pdo, 'same_day_booking_mode', 'enabled'));
    $opts = get_same_day_mode_options();
    if (!isset($opts[$mode])) $mode = 'enabled';

    $oh = get_office_hours_config($pdo);
    $hStart = substr(trim((string)get_system_setting($pdo, 'same_day_hours_start', $oh['start'])), 0, 5);
    $hEnd   = substr(trim((string)get_system_setting($pdo, 'same_day_hours_end', '18:00')), 0, 5);
    if (!preg_match('/^\d{2}:\d{2}$/', $hStart)) $hStart = $oh['start'];
    if (!preg_match('/^\d{2}:\d{2}$/', $hEnd))   $hEnd   = $oh['end'];

    $sTs = strtotime('2000-01-01 ' . $hStart . ':00');
    $eTs = strtotime('2000-01-01 ' . $hEnd . ':00');
    if (!$sTs || !$eTs || $eTs <= $sTs) {
        $hStart = $oh['start'];
        $hEnd   = $oh['end'];
        $sTs = strtotime('2000-01-01 ' . $hStart . ':00');
        $eTs = strtotime('2000-01-01 ' . $hEnd . ':00');
    }

    $cutoff = (float)get_system_setting($pdo, 'same_day_cutoff_hours', get_system_setting($pdo, 'lead_time_min_hours', 1));
    if ($cutoff < 0.5) $cutoff = 1.0;

    return [
        'mode'         => $mode,
        'mode_label'   => $opts[$mode],
        'hours_start'  => $hStart,
        'hours_end'    => $hEnd,
        'hours_label'  => date('g:i A', $sTs) . ' – ' . date('g:i A', $eTs),
        'cutoff_hours' => $cutoff,
        'cutoff_label' => ($cutoff == 1.0) ? '1 hour' : (rtrim(rtrim(number_format($cutoff, 2, '.', ''), '0'), '.') . ' hours'),
    ];
}

/**
 * Evaluates whether a vehicle currently supports same-day booking requests under active admin settings.
 */
function get_vehicle_same_day_status($pdo, $vehicle, $nowOverride = null) {
    $now = $nowOverride !== null ? (int)$nowOverride : time();
    $oh = get_office_hours_config($pdo);
    $sd = get_same_day_policy_config($pdo);
    $isMaint = (($vehicle['status'] ?? '') === 'maintenance' || empty($vehicle['is_posted']));

    if ($isMaint) {
        return [
            'allowed'       => false,
            'has_slot_today'=> false,
            'earliest_slot' => null,
            'badge_label'   => 'Unavailable (Maintenance)',
            'description'   => 'Same-day booking is unavailable because this vehicle is currently under maintenance or unlisted.',
        ];
    }

    if ($sd['mode'] === 'disabled') {
        return [
            'allowed'       => false,
            'has_slot_today'=> false,
            'earliest_slot' => null,
            'badge_label'   => 'Same-Day Disabled',
            'description'   => 'Same-day bookings are currently disabled by Fleet Command. Please schedule an advance reservation.',
        ];
    }

    if ($sd['mode'] === 'selected_vehicles' && empty($vehicle['allow_same_day'])) {
        return [
            'allowed'       => false,
            'has_slot_today'=> false,
            'earliest_slot' => null,
            'badge_label'   => 'Advance Booking Only',
            'description'   => 'This vehicle is reserved for advance bookings only. Same-day booking is enabled only for selected fleet units.',
        ];
    }

    // Compute earliest valid 30-min pickup slot today that respects cutoff, office hours, and optional selected_hours window
    $today = date('Y-m-d', $now);
    $minStartStr = ($sd['mode'] === 'selected_hours' && $sd['hours_start'] > $oh['start']) ? $sd['hours_start'] : $oh['start'];
    $maxEndStr   = ($sd['mode'] === 'selected_hours' && $sd['hours_end'] < $oh['end']) ? $sd['hours_end'] : $oh['end'];
    $cutoffTs = $now + (int)ceil($sd['cutoff_hours'] * 3600);
    $earliestSlot = null;

    foreach ($oh['slots'] as $tKey => $tLabel) {
        if ($tKey < $minStartStr || $tKey > $maxEndStr) continue;
        $slotTs = strtotime($today . ' ' . $tKey . ':00');
        // Ensure at least 30 minutes before closing so a valid return slot today or later exists
        if ($slotTs >= $cutoffTs) {
            $earliestSlot = $tKey;
            break;
        }
    }

    $windowNote = ($sd['mode'] === 'selected_hours')
        ? ('Same-day pickup hours: ' . $sd['hours_label'] . ' PHT. ')
        : ('Office hours: ' . $oh['label'] . ' PHT. ');

    if ($earliestSlot === null) {
        return [
            'allowed'       => true,
            'has_slot_today'=> false,
            'earliest_slot' => null,
            'badge_label'   => 'Same-Day Cutoff Passed Today',
            'description'   => $windowNote . 'Same-day bookings require at least ' . $sd['cutoff_label'] . ' before pickup. No pickup slots remain today; please choose an advance date.',
        ];
    }

    return [
        'allowed'       => true,
        'has_slot_today'=> true,
        'earliest_slot' => $earliestSlot,
        'badge_label'   => 'Same-Day Requests Available (Subject to Confirmation)',
        'description'   => $windowNote . 'Requires at least ' . $sd['cutoff_label'] . ' before pickup (earliest today: ' . date('g:i A', strtotime($today . ' ' . $earliestSlot . ':00')) . ' PHT), verified documents, and admin confirmation.',
    ];
}

/* ---------- office hours, same-day & advance reservation policy validation ---------- */
function validate_booking_schedule($pdo, $pickupDateTime, $returnDateTime, $branchIdOrCode = null, $vehicle = null, $nowOverride = null) {
    $now = $nowOverride !== null ? (int)$nowOverride : time();
    $pickupTime = strtotime($pickupDateTime);
    $returnTime = strtotime($returnDateTime);

    if (!$pickupTime || !$returnTime) {
        return ['valid' => false, 'error' => 'Please provide valid pick-up and return dates and times.', 'is_same_day' => false];
    }

    if ($returnTime <= $pickupTime) {
        return ['valid' => false, 'error' => 'Return date and time must be after the pick-up date and time.', 'is_same_day' => false];
    }

    // 1. Past date & time validation
    if ($pickupTime < $now) {
        return ['valid' => false, 'error' => 'Pick-up date and time cannot be in the past.', 'is_same_day' => false];
    }

    // 2. Official office operating hours from system_settings (always enforced)
    $oh = get_office_hours_config($pdo);
    $openStr = $oh['start_sql'];
    $closeStr = $oh['end_sql'];
    $opHoursLabel = $oh['label'];

    $pickupTimeOfDay = date('H:i:s', $pickupTime);
    $returnTimeOfDay = date('H:i:s', $returnTime);

    if ($pickupTimeOfDay < $openStr || $pickupTimeOfDay > $closeStr) {
        return ['valid' => false, 'error' => "Pick-up time must be within official operating hours ($opHoursLabel PHT).", 'is_same_day' => false];
    }
    if ($returnTimeOfDay < $openStr || $returnTimeOfDay > $closeStr) {
        return ['valid' => false, 'error' => "Return time must be within official operating hours ($opHoursLabel PHT).", 'is_same_day' => false];
    }

    $policy = get_advance_policy_config($pdo);
    $advMinHours = $policy['min'];
    $advMaxHours = $policy['max'];
    $diffFromNowSeconds = $pickupTime - $now;
    $diffHours = $diffFromNowSeconds / 3600;
    $isSameDay = (date('Y-m-d', $pickupTime) === date('Y-m-d', $now));

    // 3. Same-Day Booking Validation (Preserving 1-hour preparation cutoff & admin controls)
    if ($isSameDay) {
        $sd = get_same_day_policy_config($pdo);

        if ($sd['mode'] === 'disabled') {
            return [
                'valid' => false,
                'is_same_day' => true,
                'error' => "Same-day bookings are currently disabled. Please schedule an advance reservation ({$advMinHours} to {$advMaxHours} hours before pickup)."
            ];
        }

        if ($sd['mode'] === 'selected_vehicles') {
            if ($vehicle === null || empty($vehicle['allow_same_day'])) {
                return [
                    'valid' => false,
                    'is_same_day' => true,
                    'error' => "Same-day booking is not enabled for this vehicle. Please select an advance reservation ({$advMinHours} to {$advMaxHours} hours ahead) or choose a same-day eligible vehicle."
                ];
            }
        }

        if ($sd['mode'] === 'selected_hours') {
            $sdStartSql = $sd['hours_start'] . ':00';
            $sdEndSql   = $sd['hours_end'] . ':00';
            if ($pickupTimeOfDay < $sdStartSql || $pickupTimeOfDay > $sdEndSql) {
                return [
                    'valid' => false,
                    'is_same_day' => true,
                    'error' => "Same-day pickup requests are only available between {$sd['hours_label']} PHT."
                ];
            }
        }

        $cutoffSecs = $sd['cutoff_hours'] * 3600;
        if ($diffFromNowSeconds < $cutoffSecs) {
            return [
                'valid' => false,
                'is_same_day' => true,
                'error' => "Same-day booking cutoff: Please select a pickup time at least {$sd['cutoff_label']} from now so staff can prepare the vehicle."
            ];
        }

        return [
            'valid'       => true,
            'error'       => null,
            'is_same_day' => true,
            'notice'      => 'Same-day booking request is eligible and is subject to administrator review and confirmation (not instant approval).'
        ];
    }

    // 4. Future / Advance Reservation Policy (48–72 hours or admin-configured advance window preserved intact)
    $leadMinHours = $policy['lead'];
    if ($diffFromNowSeconds < ($leadMinHours * 3600)) {
        return ['valid' => false, 'error' => 'Please select a pickup time at least one hour from now.', 'is_same_day' => false];
    }

    if ($diffHours < $advMinHours || $diffHours > $advMaxHours) {
        $leadStr = round($diffHours, 1);
        return [
            'valid' => false,
            'is_same_day' => false,
            'error' => "Advance Booking Notice: Future reservations must be made {$advMinHours} to {$advMaxHours} hours before the scheduled pickup time. (Selected pickup is {$leadStr} hours from right now)."
        ];
    }

    return ['valid' => true, 'error' => null, 'is_same_day' => false, 'notice' => null];
}

/* ---------- status badges ---------- */
function status_label($status) {
    $map = ['pending' => 'Pending', 'reserved' => 'Reserved', 'en_route' => 'En Route',
            'returned' => 'Returned', 'completed' => 'Completed', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];
    return $map[$status] ?? ucfirst($status);
}
function status_badge($status) {
    $cls = ['pending' => 'b-amber', 'reserved' => 'b-amber', 'en_route' => 'b-blue', 'returned' => 'b-green',
            'completed' => 'b-green', 'rejected' => 'b-red', 'cancelled' => 'b-grey'][$status] ?? 'b-grey';
    return '<span class="badge ' . $cls . '">' . e(status_label($status)) . '</span>';
}

/* ---------- reviews (schema-safe for local & production MySQL) ---------- */
function ensure_reviews_schema($pdo) {
    static $checked = false;
    if ($checked) return true;
    $checked = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM reviews")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('vehicle_id', $cols, true)) {
            $pdo->exec("ALTER TABLE reviews ADD COLUMN vehicle_id INT DEFAULT NULL");
        }
        if (!in_array('user_id', $cols, true)) {
            $pdo->exec("ALTER TABLE reviews ADD COLUMN user_id INT DEFAULT NULL");
        }
        if (!in_array('reservation_id', $cols, true)) {
            $pdo->exec("ALTER TABLE reviews ADD COLUMN reservation_id INT DEFAULT NULL");
        }
        return true;
    } catch (PDOException $e) {
        error_log('DriveSphere Reviews Schema Check: ' . $e->getMessage());
        return false;
    }
}

function normalize_vehicle_review_key($name) {
    $s = mb_strtolower(trim((string)$name), 'UTF-8');
    $s = str_replace(['×', '✕'], 'x', $s);
    $s = preg_replace('/(\d(?:\.\d+)?)l\b/u', '$1', $s);
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s);
    return trim($s);
}

function get_vehicle_review_stats($pdo) {
    $stats = [];
    try {
        ensure_reviews_schema($pdo);
        $rows = $pdo->query("SELECT id, vehicle_id, vehicle_model, reviewer_name, rating, review_text, review_date FROM reviews ORDER BY review_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        try {
            $rows = $pdo->query("SELECT id, NULL AS vehicle_id, vehicle_model, reviewer_name, rating, review_text, review_date FROM reviews ORDER BY review_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e2) {
            error_log('DriveSphere Review Stats Error: ' . $e2->getMessage());
            return [];
        }
    }

    $buckets = [];
    foreach ($rows as $r) {
        $keys = [];
        if (!empty($r['vehicle_id'])) {
            $keys[] = 'id_' . (int)$r['vehicle_id'];
        }
        $norm = normalize_vehicle_review_key($r['vehicle_model'] ?? '');
        if ($norm !== '') {
            $keys[] = 'norm_' . $norm;
            $keys[] = strtolower(trim((string)$r['vehicle_model']));
        }
        foreach (array_unique($keys) as $k) {
            if (!isset($buckets[$k])) {
                $buckets[$k] = [
                    'sum' => 0.0,
                    'cnt' => 0,
                    'latest_text' => trim((string)($r['review_text'] ?? '')),
                    'latest_reviewer' => trim((string)($r['reviewer_name'] ?? '')),
                ];
            }
            $buckets[$k]['sum'] += (float)$r['rating'];
            $buckets[$k]['cnt']++;
        }
    }
    foreach ($buckets as $k => $b) {
        $stats[$k] = [
            'cnt' => $b['cnt'],
            'avg_r' => number_format($b['sum'] / max(1, $b['cnt']), 1),
            'latest_text' => $b['latest_text'],
            'latest_reviewer' => $b['latest_reviewer'],
        ];
    }
    return $stats;
}

function find_vehicle_review_stat($stats, $vehicleId, $fullName, $model = '') {
    $idKey = 'id_' . (int)$vehicleId;
    if (isset($stats[$idKey])) return $stats[$idKey];
    $normFull = 'norm_' . normalize_vehicle_review_key($fullName);
    if (isset($stats[$normFull])) return $stats[$normFull];
    if ($model !== '') {
        $normModel = 'norm_' . normalize_vehicle_review_key($model);
        if (isset($stats[$normModel])) return $stats[$normModel];
    }
    return $stats[strtolower(trim((string)$fullName))] ?? $stats[strtolower(trim((string)$model))] ?? null;
}

function get_vehicle_reviews($pdo, $vehicleId, $fullName, $model) {
    try {
        ensure_reviews_schema($pdo);
        $rows = $pdo->query("SELECT * FROM reviews ORDER BY review_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('DriveSphere Vehicle Reviews Error: ' . $e->getMessage());
        return [];
    }
    $normFull = normalize_vehicle_review_key($fullName);
    $normModel = normalize_vehicle_review_key($model);
    $matched = [];
    foreach ($rows as $r) {
        $rVid = isset($r['vehicle_id']) && $r['vehicle_id'] !== null ? (int)$r['vehicle_id'] : 0;
        if ($rVid > 0) {
            if ($rVid === (int)$vehicleId) {
                $matched[] = $r;
            }
            continue;
        }
        $rNorm = normalize_vehicle_review_key($r['vehicle_model'] ?? '');
        if ($rNorm !== '' && ($rNorm === $normFull || ($normModel !== '' && $rNorm === $normModel))) {
            $matched[] = $r;
        }
    }
    return $matched;
}

function customer_can_review_vehicle($pdo, $userId, $vehicleId) {
    if ($userId <= 0 || $vehicleId <= 0) return false;
    try {
        ensure_reviews_schema($pdo);
        $st = $pdo->prepare("
            SELECT r.id FROM reservations r
            WHERE r.user_id = ? AND r.vehicle_id = ? AND r.status = 'completed'
              AND NOT EXISTS (SELECT 1 FROM reviews rv WHERE rv.reservation_id = r.id)
            LIMIT 1
        ");
        $st->execute([$userId, $vehicleId]);
        return (bool)$st->fetchColumn();
    } catch (PDOException $e) {
        error_log('DriveSphere Review Eligibility Error: ' . $e->getMessage());
        return false;
    }
}

/* ---------- versioned DriveSphere Terms and Conditions helpers ---------- */
function get_default_terms_sections($pdo = null) {
    $ohLabel = '8:00 AM – 8:00 PM';
    $advMin = 48;
    $advMax = 72;
    $sdCutoffLabel = '1 hour';
    $depositFormatted = '₱' . number_format((float)SECURITY_DEPOSIT, 2);

    if ($pdo instanceof PDO) {
        $oh = get_office_hours_config($pdo);
        $ohLabel = $oh['label'];
        $adv = get_advance_policy_config($pdo);
        $advMin = (int)$adv['min'];
        $advMax = (int)$adv['max'];
        $sd = get_same_day_policy_config($pdo);
        $sdCutoffLabel = $sd['cutoff_label'];
    }

    return [
        [
            'number' => 1,
            'slug'   => 'general-rental-conditions',
            'title'  => 'General Rental Conditions',
            'body'   => "DriveSphere provides vehicle rental reservations subject to real-time vehicle availability, completed renter verification, administrator confirmation, and execution of the individual booking's Rental Contract.\n\nSubmitting a booking request through DriveSphere creates a pending request and does not constitute automatic approval. A reservation becomes confirmed only after authorized DriveSphere administration reviews and approves the request and issues the corresponding Rental Contract.\n\nEach booking is governed by the specific Terms and Conditions version accepted by the renter at the time of booking. Future updates to these Terms and Conditions will apply only to new bookings and will not alter previously accepted or signed rental agreements.\n\nAdditional corporate representations, statutory notices, and governing legal clauses: For Admin/Business Approval.",
        ],
        [
            'number' => 2,
            'slug'   => 'renter-eligibility-and-verification',
            'title'  => 'Renter Eligibility and Verification',
            'body'   => "Customers must maintain a registered DriveSphere account and complete the required document verification process before becoming eligible to confirm a vehicle rental.\n\nVerification requirements depend on the selected service option (Self-Drive vs. With Driver) and DriveSphere's active verification policy. Submitted documents are reviewed by authorized administrators and assigned a clear status: Pending Review, Approved, Rejected, or Expired. Unverified accounts or accounts with expired/rejected required documents cannot complete restricted bookings.\n\nMinimum renter age requirements, minimum years of driving experience, and eligibility rules for secondary/additional drivers: For Admin/Business Approval.",
        ],
        [
            'number' => 3,
            'slug'   => 'required-documents',
            'title'  => 'Required Documents',
            'body'   => "Customers upload verification documents through the protected Verification & Documents section of their DriveSphere account. Supported document categories include:\n- Identity Documents: Philippine National ID (PhilSys), Passport, PRC ID, or other accepted government-issued IDs.\n- Driving Documents: Valid, unexpired Driver's License (required for Self-Drive rentals).\n- Additional Verification: Selfie photo holding the submitted ID, Proof of Billing or Proof of Address, and Company ID (if applicable).\n- NBI Clearance: Treated strictly as an optional/conditional document required only when enabled by DriveSphere administration for a documented, approved business reason.\n\nDriveSphere does not request or store complete payment card numbers, CVV codes, or sensitive card credentials directly within the platform. Any additional payment or deposit verification instruments: For Admin/Business Approval.",
        ],
        [
            'number' => 4,
            'slug'   => 'self-drive-rental-rules',
            'title'  => 'Self-Drive Rental Rules',
            'body'   => "Self-Drive (Without Driver) is available only for vehicles explicitly configured with Self-Drive rates in DriveSphere. Renters selecting Self-Drive must hold an approved, valid Driver's License and complete all required identity verification checks prior to booking and vehicle release.\n\nThe renter is responsible for lawful, careful operation and safekeeping of the vehicle, keys, and accessories throughout the agreed rental period.\n\nRules governing authorized additional drivers, mileage limits (if any), and overnight parking requirements: For Admin/Business Approval.",
        ],
        [
            'number' => 5,
            'slug'   => 'with-driver-rental-rules',
            'title'  => 'With-Driver Rental Rules',
            'body'   => "With-Driver service is available only for vehicles explicitly configured with With-Driver rates in DriveSphere. An authorized DriveSphere driver operates the vehicle for the booking, and the renter/primary passenger must still satisfy applicable identity verification requirements.\n\nDriver daily working-hour limits, overtime chauffeur charges, driver meal allowances, and overnight lodging arrangements for multi-day or out-of-town trips: For Admin/Business Approval.",
        ],
        [
            'number' => 6,
            'slug'   => 'city-driving-and-out-of-town-driving',
            'title'  => 'City Driving and Out-of-Town Driving',
            'body'   => "Customers must accurately select either Within City / City Driving or Out-of-Town Driving during booking. Applicable rates vary by vehicle, service type, and driving location as configured by DriveSphere administration. If a vehicle does not support a particular driving location or service option, that option is not offered.\n\nExact geographic definitions of City Driving limits, approved out-of-town provinces/island travel permissions, and procedures or charges if a renter travels outside the declared driving zone: For Admin/Business Approval.",
        ],
        [
            'number' => 7,
            'slug'   => 'rental-rates-and-additional-charges',
            'title'  => 'Rental Rates and Additional Charges',
            'body'   => "Before submitting a booking, DriveSphere displays a clear price breakdown showing the selected vehicle, rental duration, driving location, service type, base rental rate, applicable driver fee, 12% VAT-inclusive calculation, toll fee arrangement, security deposit, and estimated total.\n\nAll rates are loaded from DriveSphere's configured vehicle pricing database. Once a booking is created, its agreed rental rate and pricing snapshot are preserved permanently even if vehicle rates are updated later.\n\nAny optional or ancillary charges not itemized in the booking summary (such as delivery/drop-off fees, special cleaning fees, child seats, or extra accessories): For Admin/Business Approval.",
        ],
        [
            'number' => 8,
            'slug'   => 'toll-fees-and-parking-fees',
            'title'  => 'Toll Fees and Parking Fees',
            'body'   => "Toll fee responsibility is disclosed prior to booking confirmation and locked onto both the booking record and the Rental Contract under one of four approved arrangements:\n1. Renter pays all toll fees.\n2. Company pays toll fees.\n3. Toll fees are included in the rental package.\n4. Toll fees are calculated separately or settled after the trip.\n\nWhen toll fees are not included in the rental rate, the renter pays actual toll charges separately. DriveSphere does not bill unconfirmed toll estimates as exact charges; post-trip toll settlement requires verified calculation and documented records.\n\nParking fees, terminal entry fees, and valet charges responsibility: For Admin/Business Approval (unless expressly stated as included in the booking agreement).",
        ],
        [
            'number' => 9,
            'slug'   => 'fuel-policy',
            'title'  => 'Fuel Policy',
            'body'   => "DriveSphere staff record the vehicle's fuel level during both the Before-Release Inspection and the After-Return Inspection so both parties have a clear record of fuel condition at handover and return.\n\nOfficial fuel return standard (e.g., same-level-to-same-level or full-to-full), acceptable fuel grade requirements, and any refueling service fee or fuel shortage billing structure: For Admin/Business Approval.",
        ],
        [
            'number' => 10,
            'slug'   => 'security-deposit-and-refunds',
            'title'  => 'Security Deposit and Refunds',
            'body'   => "The currently configured refundable security deposit in DriveSphere ({$depositFormatted}, unless a different deposit amount is explicitly agreed on the booking and Rental Contract) is disclosed prior to booking confirmation and recorded in the Rental Contract.\n\nSecurity deposit release is subject to completion of the After-Return Inspection and documented settlement review. DriveSphere does not automatically charge or deduct money from a security deposit without an approved policy rule and documented agreement.\n\nVehicle-tier deposit variations, exact deposit refund turnaround timelines, accepted payment/refund channels, and itemized deduction procedures: For Admin/Business Approval.",
        ],
        [
            'number' => 11,
            'slug'   => 'vehicle-pickup-and-return',
            'title'  => 'Vehicle Pickup and Return',
            'body'   => "Vehicle pickups and returns must take place within DriveSphere's official office operating hours ({$ohLabel} PHT, unless updated by administration) at the agreed pickup and return location stated in the Rental Contract.\n\nStandard future reservations follow DriveSphere's advance reservation notice policy ({$advMin} to {$advMax} hours before scheduled pickup, unless updated by management). Both vehicle release and vehicle return include a documented Vehicle Inspection recording mileage/odometer reading, fuel level, interior and tire condition, existing or new exterior marks, missing accessories, and supporting photos.",
        ],
        [
            'number' => 12,
            'slug'   => 'early-return-policy',
            'title'  => 'Early Return Policy',
            'body'   => "If a renter returns a vehicle earlier than the scheduled return date and time, unused rental time is governed by DriveSphere's approved Early Return Policy snapshotted onto the booking's Rental Contract (non-refundable, partially refundable, or refundable per approved company policy).\n\nNo automatic charge, forfeiture, or refund adjustment is processed without an approved company rule and documented agreement.\n\nExact partial-refund percentages, minimum billing periods, or prorated credit formulas (if offered): For Admin/Business Approval.",
        ],
        [
            'number' => 13,
            'slug'   => 'late-return-and-overtime-charges',
            'title'  => 'Late Return and Overtime Charges',
            'body'   => "Renters must return the vehicle on or before the expected return date and time stated in the Rental Contract and must notify DriveSphere promptly if any delay is anticipated so fleet schedules can be coordinated.\n\nLate returns are governed by the approved Late Return Policy snapshotted into each booking's Rental Contract. Any grace period duration, hourly overtime rates, daily late extension charges, or unauthorized holdover penalties not yet finalized by management: For Admin/Business Approval.",
        ],
        [
            'number' => 14,
            'slug'   => 'vehicle-damage-and-repair-responsibility',
            'title'  => 'Vehicle Damage and Repair Responsibility',
            'body'   => "Pre-existing scratches, dents, broken or missing parts, interior condition, tire condition, mileage, and fuel level are documented in the Before-Release Inspection before handover. Any new visible damage discovered during the After-Return Inspection is logged in a formal Damage Report linked to the booking and vehicle, with descriptions and supporting photos.\n\nNormal wear and tear is distinguished from actual new damage. Creating a damage report does NOT automatically charge the renter. Damage responsibility, estimated repair costs, final approved repair costs, and resolution status are determined only after documented review based on the signed Rental Contract, before/after inspection evidence, and applicable insurance terms.\n\nStandard repair assessment rates, authorized repair shop guidelines, loss-of-use/downtime rules, and insurance deductible allocation: For Admin/Business Approval.",
        ],
        [
            'number' => 15,
            'slug'   => 'accidents-and-emergencies',
            'title'  => 'Accidents and Emergencies',
            'body'   => "In the event of a traffic accident, mechanical breakdown, theft, or roadside emergency, the renter must:\n1. Prioritize the safety of all passengers and bystanders and contact local emergency authorities immediately if needed.\n2. Notify DriveSphere support promptly using the contact details listed on the Rental Contract.\n3. Document the incident, obtain official police or traffic incident reports where applicable, and cooperate with inspection and insurance documentation.\n4. Refrain from authorizing repairs, settling third-party claims on DriveSphere's behalf, or abandoning the vehicle without company instruction.\n\nSpecific insurance coverage scope, policy limits, emergency roadside assistance coverage, and replacement vehicle guarantees: For Admin/Business Approval.",
        ],
        [
            'number' => 16,
            'slug'   => 'cancellation-and-rescheduling',
            'title'  => 'Cancellation and Rescheduling',
            'body'   => "Customers who need to cancel or reschedule a pending or confirmed reservation should notify DriveSphere as early as possible through their account or official customer support channels.\n\nExact cancellation notice cutoffs, cancellation fees, no-show charges, refund percentages, and rescheduling limits or rebooking fees: For Admin/Business Approval.",
        ],
        [
            'number' => 17,
            'slug'   => 'same-day-booking-rules',
            'title'  => 'Same-Day Booking Rules',
            'body'   => "Same-day booking requests are subject to DriveSphere's active administrative controls (which may allow same-day requests for all available vehicles, disable them, restrict them to selected vehicles, or limit them to selected hours within office operating hours).\n\nWhen available, a same-day request must meet all of the following conditions:\n- The vehicle is genuinely available (not booked and not under maintenance).\n- The pickup and return times fall within official office hours ({$ohLabel} PHT) and any active same-day hours window.\n- The pickup time meets the required preparation cutoff (currently {$sdCutoffLabel} before pickup unless modified by management).\n- The renter has completed all required document verification.\n\nSame-day booking requests are never automatically approved; every request is saved as Pending Confirmation for review and approval or rejection by an authorized administrator.",
        ],
        [
            'number' => 18,
            'slug'   => 'prohibited-vehicle-use',
            'title'  => 'Prohibited Vehicle Use',
            'body'   => "DriveSphere vehicles must be operated lawfully and responsibly at all times. Prohibited uses include:\n- Operating the vehicle for any unlawful purpose or in violation of Philippine traffic laws.\n- Driving under the influence of alcohol, narcotics, or impairing substances.\n- Sub-leasing, lending, or transferring possession of the vehicle to any unauthorized driver.\n- Racing, reckless driving, off-road abuse outside vehicle capability, or exceeding seating/load capacity.\n- Tampering with odometer readings, vehicle identification, plates, or safety equipment.\n\nAdditional restricted uses (such as commercial ride-hailing, hazardous cargo transport, smoking/pet restrictions, and corresponding violation procedures): For Admin/Business Approval.",
        ],
        [
            'number' => 19,
            'slug'   => 'privacy-and-handling-of-customer-documents',
            'title'  => 'Privacy and Handling of Customer Documents',
            'body'   => "Personal information and verification documents submitted to DriveSphere are collected strictly for account verification, booking eligibility checks, Rental Contract issuance, vehicle handover documentation, and customer support.\n\nUploaded identity and verification files are stored in protected server storage blocked from direct public web access and are accessible only to the submitting customer and authorized DriveSphere administrators via authenticated sessions. Sensitive payment card credentials (such as full card numbers and CVV codes) are never collected or stored directly in DriveSphere.\n\nFormal document retention timelines, automated deletion schedules, Data Protection Officer contact details, and full Data Privacy Notice disclosures: For Admin/Business Approval.",
        ],
        [
            'number' => 20,
            'slug'   => 'disputes-and-customer-support',
            'title'  => 'Disputes and Customer Support',
            'body'   => "Customers may review their booking breakdown, accepted Terms and Conditions version, issued Rental Contract, Before-Release and After-Return Vehicle Inspections, and any Damage Reports directly within their DriveSphere account.\n\nFor questions, billing clarifications, inspection reviews, or dispute inquiries, customers may contact DriveSphere Customer Support using the official contact channels listed in the portal and on the Rental Contract.\n\nFormal dispute resolution timelines, escalation procedures, mediation or arbitration rules, and governing legal jurisdiction/venue clauses: For Admin/Business Approval.",
        ],
    ];
}

function decode_terms_version_row($row) {
    if (!$row || !is_array($row)) return null;
    $sections = json_decode((string)($row['sections_json'] ?? ''), true);
    if (!is_array($sections)) {
        $sections = [];
    }
    $row['sections'] = $sections;
    return $row;
}

function ensure_default_terms_version($pdo) {
    try {
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM terms_versions")->fetchColumn();
        if ($cnt > 0) {
            return;
        }
        $sections = get_default_terms_sections($pdo);
        $ins = $pdo->prepare("
            INSERT INTO terms_versions
                (version_code, title, effective_date, summary_of_changes, sections_json, is_active, published_by, published_by_name, published_at)
            VALUES (?, ?, ?, ?, ?, 1, NULL, ?, ?)
        ");
        $ins->execute([
            'v1.0',
            'DriveSphere Vehicle Rental Terms and Conditions',
            date('Y-m-d'),
            'Initial published 20-section DriveSphere Terms and Conditions aligned with active system policies; undecided commercial and legal items are marked For Admin/Business Approval.',
            json_encode($sections, JSON_UNESCAPED_UNICODE),
            'DriveSphere Fleet Administration',
            date('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {
        error_log('DriveSphere Terms Seed Warning: ' . $e->getMessage());
    }
}

function get_active_terms_version($pdo) {
    ensure_default_terms_version($pdo);
    try {
        $row = $pdo->query("SELECT * FROM terms_versions WHERE is_active = 1 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $row = $pdo->query("SELECT * FROM terms_versions ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        }
        return decode_terms_version_row($row);
    } catch (Throwable $e) {
        error_log('DriveSphere Active Terms Error: ' . $e->getMessage());
        return null;
    }
}

function get_terms_version_by_id($pdo, $id) {
    ensure_default_terms_version($pdo);
    if ((int)$id <= 0) return null;
    try {
        $st = $pdo->prepare("SELECT * FROM terms_versions WHERE id = ? LIMIT 1");
        $st->execute([(int)$id]);
        return decode_terms_version_row($st->fetch(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        return null;
    }
}

function get_terms_version_by_code($pdo, $code) {
    ensure_default_terms_version($pdo);
    $code = trim((string)$code);
    if ($code === '') return null;
    try {
        $st = $pdo->prepare("SELECT * FROM terms_versions WHERE version_code = ? LIMIT 1");
        $st->execute([$code]);
        return decode_terms_version_row($st->fetch(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        return null;
    }
}

function get_all_terms_versions($pdo) {
    ensure_default_terms_version($pdo);
    try {
        $rows = $pdo->query("
            SELECT tv.*,
                   (SELECT COUNT(*) FROM reservations r WHERE r.terms_version_id = tv.id) AS bookings_count,
                   (SELECT COUNT(*) FROM rental_contracts rc WHERE rc.terms_version_id = tv.id) AS contracts_count
            FROM terms_versions tv
            ORDER BY tv.is_active DESC, tv.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
        return array_map('decode_terms_version_row', $rows);
    } catch (Throwable $e) {
        error_log('DriveSphere List Terms Error: ' . $e->getMessage());
        return [];
    }
}

function publish_new_terms_version($pdo, $versionCode, $title, $effectiveDate, $summaryOfChanges, $sections, $adminUserId = null, $adminUserName = 'Administrator') {
    $versionCode = trim((string)$versionCode);
    $title = trim((string)$title);
    $effectiveDate = trim((string)$effectiveDate);
    $summaryOfChanges = trim((string)$summaryOfChanges);

    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/', $versionCode)) {
        return ['ok' => false, 'error' => 'Version code must be 1–32 characters using letters, numbers, dots, underscores, or hyphens (e.g., v1.1 or 2026.2).'];
    }
    if ($title === '') {
        return ['ok' => false, 'error' => 'Terms title cannot be empty.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveDate)) {
        return ['ok' => false, 'error' => 'Please enter a valid effective date (YYYY-MM-DD).'];
    }
    if (!is_array($sections) || count($sections) < 20) {
        return ['ok' => false, 'error' => 'All 20 required Terms and Conditions sections must be present.'];
    }

    $cleanSections = [];
    foreach ($sections as $idx => $sec) {
        $sTitle = trim((string)($sec['title'] ?? ''));
        $sBody  = trim((string)($sec['body'] ?? ''));
        $sSlug  = trim((string)($sec['slug'] ?? ('section-' . ($idx + 1))));
        if ($sTitle === '' || $sBody === '') {
            return ['ok' => false, 'error' => 'Section ' . ($idx + 1) . ' must have both a title and content.'];
        }
        $cleanSections[] = [
            'number' => $idx + 1,
            'slug'   => preg_replace('/[^a-z0-9\-]+/', '-', strtolower($sSlug)) ?: ('section-' . ($idx + 1)),
            'title'  => $sTitle,
            'body'   => $sBody,
        ];
    }

    // Ensure unique version_code
    $dup = $pdo->prepare("SELECT id FROM terms_versions WHERE version_code = ? LIMIT 1");
    $dup->execute([$versionCode]);
    if ($dup->fetch()) {
        return ['ok' => false, 'error' => "Version code '{$versionCode}' already exists. Please use a new version identifier so historical versions stay immutable."];
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec("UPDATE terms_versions SET is_active = 0 WHERE is_active = 1");
        $ins = $pdo->prepare("
            INSERT INTO terms_versions
                (version_code, title, effective_date, summary_of_changes, sections_json, is_active, published_by, published_by_name, published_at)
            VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)
        ");
        $ins->execute([
            $versionCode,
            $title,
            $effectiveDate,
            $summaryOfChanges !== '' ? $summaryOfChanges : null,
            json_encode($cleanSections, JSON_UNESCAPED_UNICODE),
            $adminUserId ?: null,
            $adminUserName ?: 'Administrator',
            date('Y-m-d H:i:s'),
        ]);
        $newId = (int)$pdo->lastInsertId();
        $pdo->commit();
        return ['ok' => true, 'id' => $newId, 'version_code' => $versionCode];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Failed to publish new terms version: ' . $e->getMessage()];
    }
}

/**
 * Resolves live vehicle availability independently of rental popularity.
 */
function resolve_vehicle_live_availability(array $v): array {
    $rawStatus = strtolower(trim((string)($v['status'] ?? 'available')));
    $isPosted = (int)($v['is_posted'] ?? 1);
    $activeEnRoute = (int)($v['active_en_route_count'] ?? 0);
    $activeReserved = (int)($v['active_reserved_count'] ?? 0);

    if ($rawStatus === 'maintenance') {
        return [
            'key'        => 'maintenance',
            'label'      => 'Under Maintenance',
            'card_bg'    => '#dc2626',
            'pill_bg'    => '#fee2e2',
            'pill_color' => '#b91c1c',
        ];
    }
    if ($isPosted === 0) {
        return [
            'key'        => 'unlisted',
            'label'      => 'Unlisted',
            'card_bg'    => '#475569',
            'pill_bg'    => '#e2e8f0',
            'pill_color' => '#334155',
        ];
    }
    if ($activeEnRoute > 0 || $rawStatus === 'rented') {
        return [
            'key'        => 'rented',
            'label'      => 'Rented',
            'card_bg'    => '#0284c7',
            'pill_bg'    => '#dbeafe',
            'pill_color' => '#0369a1',
        ];
    }
    if ($activeReserved > 0) {
        return [
            'key'        => 'reserved',
            'label'      => 'Reserved',
            'card_bg'    => '#d97706',
            'pill_bg'    => '#fef3c7',
            'pill_color' => '#b45309',
        ];
    }
    return [
        'key'        => 'available',
        'label'      => 'Available',
        'card_bg'    => '#0d9488',
        'pill_bg'    => '#ccfbf1',
        'pill_color' => '#0d9488',
    ];
}

/**
 * Authoritative query for Most Rented Vehicles on Admin Dashboard and live API.
 * Counts only completed rentals (1 booking = 1 rental), filters rolling windows
 * strictly by completion/return date, applies deterministic tie-breaking,
 * and computes live availability independently.
 */
function get_most_rented_vehicles_ranking(PDO $pdo, string $period = '30d', int $branchFilter = 0): array {
    $periodLabels = [
        '30d' => 'Last 30 Days',
        '7d'  => 'Last 7 Days',
        '90d' => 'Last 90 Days',
        'all' => 'All-Time Rental History',
    ];
    if (!isset($periodLabels[$period])) {
        $period = '30d';
    }

    $rankColMap = [
        'all' => 'COALESCE(cr.rentals_all, 0)',
        '7d'  => 'COALESCE(cr.rentals_7d, 0)',
        '30d' => 'COALESCE(cr.rentals_30d, 0)',
        '90d' => 'COALESCE(cr.rentals_90d, 0)',
    ];
    $activeRankExpr = $rankColMap[$period];

    // Anchor rolling cutoffs to PHP Asia/Manila time (matching settled_at / returned_at inserts)
    $cutoff7d  = date('Y-m-d H:i:s', strtotime('-7 days'));
    $cutoff30d = date('Y-m-d H:i:s', strtotime('-30 days'));
    $cutoff90d = date('Y-m-d H:i:s', strtotime('-90 days'));

    $whereSql = $branchFilter > 0 ? 'WHERE v.branch_id = ?' : '';
    $sql = "
        SELECT
            v.id,
            v.brand,
            v.make,
            v.model,
            v.category,
            v.status,
            v.is_posted,
            v.plate_number,
            v.image_path,
            v.image_url,
            v.transmission,
            v.daily_rate,
            v.branch_id,
            b.name AS branch_name,
            COALESCE(cr.rentals_all, 0) AS rentals_all,
            COALESCE(cr.rentals_7d, 0) AS rentals_7d,
            COALESCE(cr.rentals_30d, 0) AS rentals_30d,
            COALESCE(cr.rentals_90d, 0) AS rentals_90d,
            cr.latest_completed_at,
            {$activeRankExpr} AS period_rentals,
            COALESCE(ab.active_en_route_count, 0) AS active_en_route_count,
            COALESCE(ab.active_reserved_count, 0) AS active_reserved_count
        FROM vehicles v
        LEFT JOIN branches b ON v.branch_id = b.id
        LEFT JOIN (
            SELECT
                r.vehicle_id,
                COUNT(DISTINCT r.id) AS rentals_all,
                COUNT(DISTINCT CASE WHEN COALESCE(r.settled_at, r.returned_at, r.return_date) >= ? THEN r.id END) AS rentals_7d,
                COUNT(DISTINCT CASE WHEN COALESCE(r.settled_at, r.returned_at, r.return_date) >= ? THEN r.id END) AS rentals_30d,
                COUNT(DISTINCT CASE WHEN COALESCE(r.settled_at, r.returned_at, r.return_date) >= ? THEN r.id END) AS rentals_90d,
                MAX(COALESCE(r.settled_at, r.returned_at, r.return_date)) AS latest_completed_at
            FROM reservations r
            WHERE r.status = 'completed'
            GROUP BY r.vehicle_id
        ) cr ON cr.vehicle_id = v.id
        LEFT JOIN (
            SELECT
                vehicle_id,
                SUM(status = 'en_route') AS active_en_route_count,
                SUM(status = 'reserved') AS active_reserved_count
            FROM reservations
            WHERE status IN ('en_route', 'reserved')
            GROUP BY vehicle_id
        ) ab ON ab.vehicle_id = v.id
        {$whereSql}
        ORDER BY
            period_rentals DESC,
            rentals_all DESC,
            COALESCE(cr.latest_completed_at, '1970-01-01 00:00:00') DESC,
            v.id ASC
    ";

    $params = [$cutoff7d, $cutoff30d, $cutoff90d];
    if ($branchFilter > 0) {
        $params[] = $branchFilter;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $allRanked = [];
    $fpRows = [];
    foreach ($rows as $idx => $row) {
        $vId = (int)$row['id'];
        $rankNum = $idx + 1;
        $fullName = trim(((string)($row['brand'] ?: $row['make'])) . ' ' . (string)$row['model']);
        $specStr = trim((string)$row['category']) . ' · ' . trim((string)$row['transmission']);
        $avail = resolve_vehicle_live_availability($row);

        $item = [
            'rank'                => $rankNum,
            'id'                  => $vId,
            'name'                => $fullName,
            'brand'               => (string)($row['brand'] ?? ''),
            'make'                => (string)($row['make'] ?? ''),
            'model'               => (string)($row['model'] ?? ''),
            'category'            => (string)($row['category'] ?? ''),
            'transmission'        => (string)($row['transmission'] ?? ''),
            'spec'                => $specStr,
            'plate_number'        => (string)($row['plate_number'] ?? ''),
            'daily_rate'          => (float)$row['daily_rate'],
            'branch_id'           => (int)($row['branch_id'] ?? 0),
            'branch_name'         => (string)($row['branch_name'] ?: 'Unassigned'),
            'image_url'           => vehicle_image_url($row['image_path'] ?: $row['image_url']),
            'period_rentals'      => (int)$row['period_rentals'],
            'rentals_all'         => (int)$row['rentals_all'],
            'rentals_7d'          => (int)$row['rentals_7d'],
            'rentals_30d'         => (int)$row['rentals_30d'],
            'rentals_90d'         => (int)$row['rentals_90d'],
            'latest_completed_at' => $row['latest_completed_at'] ?: null,
            'availability'        => $avail,
            'manage_url'          => BASE_URL . 'admin/manage.php?vehicle_id=' . $vId,
            'edit_url'            => BASE_URL . 'admin/vehicle_form.php?id=' . $vId,
        ];
        $allRanked[] = $item;
        $fpRows[] = [
            $vId,
            $rankNum,
            $item['period_rentals'],
            $item['rentals_all'],
            $item['latest_completed_at'],
            $avail['key'],
            $item['name'],
            $item['branch_name'],
            $item['daily_rate'],
        ];
    }

    return [
        'period'        => $period,
        'period_label'  => $periodLabels[$period],
        'period_labels' => $periodLabels,
        'branch'        => $branchFilter,
        'total_units'   => count($allRanked),
        'fingerprint'   => sha1($period . '|' . $branchFilter . '|' . json_encode($fpRows)),
        'updated_at'    => date('Y-m-d H:i:s'),
        'top5'          => array_slice($allRanked, 0, 5),
        'all_ranked'    => $allRanked,
    ];
}
