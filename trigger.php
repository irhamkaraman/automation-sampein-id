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
const ALLOWED_MODELS = [
    'sensenova/sensenova-6.8-flash',
    'sensenova/sensenova-6.8-flash-lite',
    'freellm/auto:default',
    'logfare/logfare/auto',
    'opencode/deepseek-v4.1-flash-free',
    'opencode/big-pickle',
    'opencode/mimo-v2.6-flash-free',
    'logfare/deepseek-v3.2',
];

function sanitizeModel(?string $model): string {
    $m = trim((string) $model);
    return in_array($m, ALLOWED_MODELS, true) ? $m : ALLOWED_MODELS[0];
}

function loadJsonFile(string $path): array {
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function saveJsonFile(string $path, array $data): void {
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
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
    session_write_close();
}

function handleImageUploads(array $existingUrls): array {
    $imageUrls = array_values(array_filter($existingUrls, static fn($u) => is_string($u) && filter_var($u, FILTER_VALIDATE_URL)));

    if (!empty($_FILES['images']) && is_array($_FILES['images']['name'])) {
        $newCount = count(array_filter($_FILES['images']['error'], static fn($e) => $e !== UPLOAD_ERR_NO_FILE));
        if (count($imageUrls) + $newCount > MAX_IMAGES) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Total maksimal ' . MAX_IMAGES . ' gambar yang diizinkan.']);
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

        $count = count($_FILES['images']['name']);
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

    return array_slice($imageUrls, 0, MAX_IMAGES);
}

function callScheduleWebhook(array $config, array $payload): array {
    $schedUrl = $config['webhook_schedules_url'] ?? '';
    if (!filter_var($schedUrl, FILTER_VALIDATE_URL)) {
        return ['http_code' => 500, 'error' => 'Konfigurasi webhook_schedules_url tidak valid.', 'body' => ''];
    }
    $ch = curl_init($schedUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['http_code' => $code, 'error' => $err, 'body' => $res === false ? '' : (string) $res];
}

function syncScheduleDefaultConfig(array $config, string $model, string $customPrompt, array $imageUrls): void {
    $numbers = array_values(array_filter(array_map('strval', (array) ($config['whatsapp_numbers'] ?? []))));
    if (!empty($config['webhook_schedules_url'])) {
        callScheduleWebhook($config, [
            'action' => 'save_config',
            'model' => $model,
            'custom_prompt' => $customPrompt,
            'image_urls' => $imageUrls,
            'whatsapp_numbers' => $numbers,
        ]);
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
$config = loadJsonFile(__DIR__ . '/config.json');
$draftPath = __DIR__ . '/draft.json';

if ($action === 'draft' && $method === 'GET') {
    $draft = loadJsonFile($draftPath);
    echo json_encode([
        'ok' => true,
        'model' => sanitizeModel($draft['model'] ?? null),
        'custom_prompt' => $draft['custom_prompt'] ?? '',
        'image_urls' => $draft['image_urls'] ?? [],
    ]);
    exit;
}

if ($action === 'schedules' && ($method === 'GET' || $method === 'POST')) {
    $raw = $method === 'POST' ? json_decode((string) file_get_contents('php://input'), true) : [];
    $payload = is_array($raw) && !empty($raw) ? $raw : ['action' => 'list'];
    $resp = callScheduleWebhook($config, $payload);
    if ($resp['error'] !== '') {
        http_response_code(502);
        echo json_encode(['ok' => false, 'error' => $resp['error']]);
        exit;
    }
    http_response_code($resp['http_code'] ?: 200);
    echo $resp['body'] !== '' ? $resp['body'] : json_encode(['ok' => false, 'error' => 'Empty response from schedule webhook']);
    exit;
}

if ($action === 'save_draft' && $method === 'POST') {
    $model = sanitizeModel($_POST['model'] ?? null);
    $customPrompt = isset($_POST['custom_prompt']) ? trim((string) $_POST['custom_prompt']) : '';
    $existing = isset($_POST['existing_urls']) ? json_decode((string) $_POST['existing_urls'], true) : [];
    $imageUrls = handleImageUploads(is_array($existing) ? $existing : []);

    saveJsonFile($draftPath, [
        'model' => $model,
        'custom_prompt' => $customPrompt,
        'image_urls' => $imageUrls,
        'updated_at' => date('c'),
    ]);
    syncScheduleDefaultConfig($config, $model, $customPrompt, $imageUrls);

    echo json_encode([
        'ok' => true,
        'model' => $model,
        'custom_prompt' => $customPrompt,
        'image_urls' => $imageUrls,
    ]);
    exit;
}

if ($action === 'media' && $method === 'GET') {
    $mediaUrl = $config['webhook_media_url'] ?? '';
    if (!filter_var($mediaUrl, FILTER_VALIDATE_URL)) {
        http_response_code(500);
        exit;
    }

    $path = isset($_GET['path']) ? trim((string) $_GET['path']) : '';
    if ($path !== '') {
        $target = $mediaUrl . '?path=' . rawurlencode($path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mimeMap = [
            'json' => 'application/json; charset=utf-8',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
        ];
        $contentType = $mimeMap[$ext] ?? 'application/octet-stream';
    } else {
        $type = in_array(($_GET['type'] ?? 'image'), ['video', 'draft', 'chart'], true) ? $_GET['type'] : 'image';
        $target = $mediaUrl . '?type=' . $type;
        $contentType = $type === 'video' ? 'video/mp4' : ($type === 'chart' ? 'image/png' : 'image/jpeg');
    }

    $ch = curl_init($target);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $bin = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300 && $bin !== false) {
        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: private, max-age=300');
        echo $bin;
    } else {
        http_response_code(404);
    }
    exit;
}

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

$model = sanitizeModel($_POST['model'] ?? null);
$customPrompt = isset($_POST['custom_prompt']) ? trim((string) $_POST['custom_prompt']) : '';
$existing = isset($_POST['existing_urls']) ? json_decode((string) $_POST['existing_urls'], true) : [];
$imageUrls = handleImageUploads(is_array($existing) ? $existing : []);

saveJsonFile($draftPath, [
    'model' => $model,
    'custom_prompt' => $customPrompt,
    'image_urls' => $imageUrls,
    'updated_at' => date('c'),
]);
syncScheduleDefaultConfig($config, $model, $customPrompt, $imageUrls);

$payload = json_encode([
    'model' => $model,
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
