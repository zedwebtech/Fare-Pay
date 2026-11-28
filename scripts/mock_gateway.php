<?php
// Persistent MOCK payment gateway for QA testing of the Custom gateway.
// Run on 127.0.0.1:9099. Approves by default; declines card ending 0002.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
$in = json_decode(file_get_contents('php://input'), true) ?: [];

if (strpos($path, '/refund') !== false) {
    echo json_encode(['status' => 'refunded', 'transaction_id' => 'RFND-' . ($in['reference'] ?? 'x')]);
    exit;
}
$num = preg_replace('/\D+/', '', (string)($in['card']['number'] ?? ''));
if (substr($num, -4) === '0002') {
    echo json_encode(['status' => 'declined', 'message' => 'Card declined by issuing bank (mock).']);
    exit;
}
echo json_encode(['status' => 'approved', 'transaction_id' => 'MOCK-' . substr((string)($in['reference'] ?? ''), 0, 10)]);
