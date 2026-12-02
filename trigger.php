<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
]);
session_start();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

const APP_PASSWORD = 'automation-by-irham';
const MAX_IMAGES = 3;
const MAX_FILE_BYTES = 5 * 1024 * 1024; // 5 MB

function loadConfig(): array {
    $path = __DIR__ . '/config.json';
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function isAuthenticated(): bool {
    return !empty($_SESSION['auth_ok']) && $_SESSION['auth_ok'] === true;
}

function requireAuth(): void {
    if (!isAuthenticated()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized. Silakan login terlebih dahulu.']);
        exit;
    }
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($action === 'session' && $method === 'GET') {
    echo json_encode(['ok' => true, 'authenticated' => isAuthenticated()]);
    exit;
}

if ($action === 'login' && $method === 'POST') {
    $raw = json_decode((string) file_get_contents('php://input'), true);
    $password = is_array($raw) && isset($raw['password']) ? (string) $raw['password'] : '';
    if (hash_equals(APP_PASSWORD, $password)) {
        session_regenerate_id(true);
        $_SESSION['auth_ok'] = true;
        echo json_encode(['ok' => true]);
    } else {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Password salah.']);
    }
    exit;
}

if ($action === 'logout' && $method === 'POST') {
    $_SESSION = [];
    session_destroy();
    echo json_encode(['ok' => true]);
    exit;
}

requireAuth();
$config = loadConfig();

if ($action === 'status' && $method === 'GET') {
    $statusUrl = $config['webhook_status_url'] ?? '';
    if (!filter_var($statusUrl, FILTER_VALIDATE_URL)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Konfigurasi webhook_status_url tidak valid.']);
        exit;
    }

    $ch = curl_init($statusUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        http_response_code(502);
        echo json_encode(['ok' => false, 'error' => $curlErr]);
        exit;
    }

    http_response_code($httpCode ?: 200);
    echo $response;
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$webhookUrl = $config['webhook_trigger_url'] ?? '';
$whatsappNumbers = $config['whatsapp_numbers'] ?? [];
if (!filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Konfigurasi webhook_trigger_url tidak valid.']);
    exit;
}

$customPrompt = isset($_POST['custom_prompt']) ? trim((string) $_POST['custom_prompt']) : '';
$imageUrls = [];

if (!empty($_FILES['images']) && is_array($_FILES['images']['name'])) {
    $count = count($_FILES['images']['name']);
    if ($count > MAX_IMAGES) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Maksimal ' . MAX_IMAGES . ' gambar yang diizinkan.']);
        exit;
    }

    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');

    for ($i = 0; $i < $count; $i++) {
        $err = $_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Gagal upload salah satu gambar.']);
            exit;
        }
        $size = (int) ($_FILES['images']['size'][$i] ?? 0);
        if ($size <= 0 || $size > MAX_FILE_BYTES) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Ukuran gambar maksimal 5 MB per file.']);
            exit;
        }

        $tmpName = (string) $_FILES['images']['tmp_name'][$i];
        $mime = $finfo ? (string) finfo_file($finfo, $tmpName) : '';
        if (!isset($allowedMimes[$mime])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Format gambar harus JPG, PNG, atau WEBP.']);
            exit;
        }

        $filename = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$mime];
        $dest = $uploadDir . '/' . $filename;
        if (!move_uploaded_file($tmpName, $dest)) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Gagal menyimpan file gambar.']);
            exit;
        }

        $imageUrls[] = $scheme . '://' . $host . $basePath . '/uploads/' . $filename;
    }

    if ($finfo) {
        finfo_close($finfo);
    }
}

$payload = json_encode([
    'custom_prompt' => $customPrompt,
    'image_urls' => $imageUrls,
    'whatsapp_numbers' => array_values(array_filter(array_map('strval', (array) $whatsappNumbers))),
    'triggered_at' => date('c'),
]);

$ch = curl_init($webhookUrl);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
]);

$response = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr = curl_error($ch);
curl_close($ch);

if ($curlErr) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => $curlErr]);
    exit;
}

echo json_encode([
    'ok' => $httpCode >= 200 && $httpCode < 300,
    'http_code' => $httpCode,
    'image_urls' => $imageUrls,
    'response' => $response,
]);
