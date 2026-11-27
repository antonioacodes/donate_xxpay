<?php
/**
 * status.php - Endpoint para consultar status de transação
 *
 * Usado pelo frontend para fazer polling do status do pagamento
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

// Carregar SDK
require_once __DIR__ . '/vorkpay.php';

// Apenas GET permitido
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método não permitido']);
    exit;
}

// Obter transaction ID
$transactionId = $_GET['saleId'] ?? $_GET['transactionId'] ?? '';

if (empty($transactionId)) {
    echo json_encode(['success' => false, 'message' => 'ID da transação não fornecido']);
    exit;
}

try {
    // Consultar status usando função do SDK oficial
    $status = vorkpayStatus($transactionId);

    echo json_encode([
        'success' => true,
        'status' => $status['status'] ?? 'unknown',
        'orderId' => $status['externalOrderId'] ?? '',
        'amount' => $status['amount'] ?? 0,
        'paymentMethod' => $status['paymentMethod'] ?? 'MBWAY'
    ]);

} catch (Exception $e) {
    // Se falhar, tentar arquivo local
    $transactionFile = __DIR__ . '/transactions/' . $transactionId . '.json';

    if (file_exists($transactionFile)) {
        $transaction = json_decode(file_get_contents($transactionFile), true);
        echo json_encode([
            'success' => true,
            'status' => $transaction['status'] ?? 'pending',
            'orderId' => $transaction['orderId'] ?? '',
            'amount' => $transaction['amount'] ?? 0
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Erro: ' . $e->getMessage()
        ]);
    }
}
