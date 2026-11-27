<?php
declare(strict_types=1);
require_once __DIR__ . '/xxpay.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(405, ['ok' => false]);
try {
    $secret = settings()['callback_secret'] ?? '';
    if ($secret === '') json_response(503, ['ok' => false]);
    $raw = (string)file_get_contents('php://input');
    $timestamp = $_SERVER['HTTP_X_TIMESTAMP'] ?? '';
    $signature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
    if (!preg_match('/^[0-9]{10,13}$/D', $timestamp) || abs(time() - (int)substr($timestamp, 0, 10)) > 300 ||
        !hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $raw, $secret), $signature)) {
        json_response(401, ['ok' => false]);
    }
    $payload = json_decode($raw, true);
    $id = (string)($payload['data']['id'] ?? '');
    $event = $payload['event'] ?? '';
    $txn = transaction_read($id);
    if ($txn === null || !in_array($event, ['payment.paid', 'payment.failed'], true)) json_response(200, ['ok' => true]);
    // Confirmar com a API antes de liberar o pedido.
    $txn = payment_status($id);
    json_response(200, ['ok' => true, 'status' => $txn['status']]);
} catch (Throwable $e) {
    error_log('XXPAY callback: ' . $e->getMessage());
    json_response(503, ['ok' => false]);
}
