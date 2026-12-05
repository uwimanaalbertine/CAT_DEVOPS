<?php
declare(strict_types=1);

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

if (session_status() !== PHP_SESSION_ACTIVE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params(['httponly'=>true, 'secure'=>$https, 'samesite'=>'Lax']);
    session_start();
}

define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('DB_NAME') ?: 'personal_finance');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url = 'index.php'): never {
    header('Location: ' . $url);
    exit;
}

function flash(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function get_flash(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function verify_csrf(): void {
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit('Invalid request token. Please go back and try again.');
    }
}

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function require_login(): array {
    $user = current_user();
    if (!$user) redirect('index.php?page=login');
    $stmt = db()->prepare("SELECT id,name,email,role,is_active FROM users WHERE id=? LIMIT 1");
    $stmt->execute([(int)$user['id']]);
    $fresh = $stmt->fetch();
    if (!$fresh || (int)$fresh['is_active'] !== 1) {
        $_SESSION = [];
        session_destroy();
        redirect('index.php?page=login');
    }
    $_SESSION['user'] = $fresh;
    return $fresh;
}

function require_admin(): array {
    $user = require_login();
    if (($user['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Access denied.');
    }
    return $user;
}

function log_activity(string $event, string $details = ''): void {
    try {
        $u = current_user();
        $stmt = db()->prepare("INSERT INTO activity_logs(user_id,event,details,ip_address) VALUES(?,?,?,?)");
        $stmt->execute([$u['id'] ?? null, $event, mb_substr($details,0,255), $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable $e) { /* Logging must not interrupt normal use. */ }
}

function money($amount): string {
    return number_format((float)$amount, 0) . ' RWF';
}

function user_categories(int $userId, string $type): array {
    $stmt = db()->prepare("SELECT id, name FROM categories WHERE user_id = ? AND type = ? ORDER BY name");
    $stmt->execute([$userId, $type]);
    return $stmt->fetchAll();
}
