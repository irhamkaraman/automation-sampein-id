<?php
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'status') {
    $statusUrl = isset($_GET['statusUrl']) ? trim($_GET['statusUrl']) : 'https://n8n.abdulrosyid.my.id/webhook/agent-video-status';
    if (!filter_var($statusUrl, FILTER_VALIDATE_URL)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'URL Status tidak valid']);
        exit;
    }

    $ch = curl_init($statusUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$webhookUrl = isset($input['webhookUrl']) ? trim($input['webhookUrl']) : '';
$phone = isset($input['phone']) ? trim($input['phone']) : '';
$note = isset($input['note']) ? trim($input['note']) : '';

if (!filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'URL Webhook tidak valid']);
    exit;
}

$payload = json_encode([
    'phone' => $phone,
    'note' => $note,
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
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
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
    'response' => $response,
]);
