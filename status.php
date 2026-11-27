<?php
declare(strict_types=1);
require_once __DIR__ . '/xxpay.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(405, ['success' => false]);
$id = (string)($_GET['saleId'] ?? '');
try {
    $txn = payment_status($id);
    json_response(200, ['success' => true, 'status' => $txn['status'], 'orderId' => $txn['orderId'], 'amount' => $txn['amount'], 'paymentMethod' => 'BLIK']);
} catch (InvalidArgumentException $e) {
    json_response(404, ['success' => false, 'message' => 'Pagamento não encontrado']);
} catch (Throwable $e) {
    error_log('XXPAY status: ' . $e->getMessage());
    json_response(502, ['success' => false, 'message' => 'Status indisponível']);
}
