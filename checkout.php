<?php
/**
 * checkout.php - Endpoint para processar pagamento MB WAY via NSQPAY
 *
 * Recebe os dados do formulário e inicia a transação
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Tratar preflight CORS
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Carregar variáveis de ambiente do SDK
require_once __DIR__ . '/vorkpay.php';

// Apenas POST permitido
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Método não permitido']);
    exit;
}

// Ler body JSON
$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (!$data) {
    echo json_encode(['success' => false, 'message' => 'Dados inválidos']);
    exit;
}

// Validar campos obrigatórios
$amount = floatval($data['amount'] ?? 0);
$phone = preg_replace('/\D/', '', $data['phone'] ?? '');

if ($amount <= 0) {
    echo json_encode(['success' => false, 'message' => 'Valor inválido']);
    exit;
}

if (!preg_match('/^9\d{8}$/', $phone)) {
    echo json_encode(['success' => false, 'message' => 'Número de telemóvel inválido. Deve ter 9 dígitos starting com 9.']);
    exit;
}

// Preparar customer (obrigatório para novas contas)
$isAnonymous = $data['anonymous'] ?? false;

// Gerar email fake para donativos anónimos (baseado no phone para ser único)
$email = $data['email'] ?? '';
if ($isAnonymous || empty($email)) {
    $email = 'anon_' . substr(md5($phone), 0, 8) . '@donativo.local';
}

$customerName = $isAnonymous ? 'Doador Anónimo' : ($data['name'] ?? 'Cliente');

$customerData = [
    'name' => $customerName,
    'email' => $email,
    'phone' => $phone,
    'country' => 'PT'
];

// Preparar items (obrigatório para novas contas)
$amountInCents = intval($amount * 100);
$items = [
    [
        'id' => 'donativo-1',
        'name' => 'Donativo',
        'quantity' => 1,
        'priceInCents' => $amountInCents
    ]
];

// Tracking parameters (UTMs)
$trackingParameters = $data['trackingParameters'] ?? [];

// Formatar trackingParameters no formato da UTMify
$utmifyTracking = formatUtmifyTracking($trackingParameters);

// Origin token (componente de origem)
$originToken = $data['originToken'] ?? null;

// Gerar order ID único
$orderId = 'ORD-' . date('Ymd') . '-' . strtoupper(substr(md5(uniqid()), 0, 8));

try {
    // 1. Criar transação usando função do SDK oficial
    $payment = vorkpayCreatePayment($orderId, $amount, $customerData, $items, $trackingParameters, $originToken);

    $transactionId = $payment['transactionId'] ?? '';

    if (empty($transactionId)) {
        throw new Exception('Transaction ID não retornado pela API');
    }

    $utcNow = gmdate('Y-m-d H:i:s');

    // Salvar dados da transação em arquivo (em produção usar banco de dados)
    $transactionData = [
        'orderId' => $orderId,
        'transactionId' => $transactionId,
        'amount' => $amount,
        'amountInCents' => $amountInCents,
        'phone' => $phone,
        'status' => 'pending',
        'createdAt' => date('Y-m-d H:i:s'),
        'utmifyCreatedAt' => $utcNow,
        'customer' => $customerData,
        'items' => $items,
        'trackingParameters' => $trackingParameters
    ];

    if (!is_dir(__DIR__ . '/transactions')) {
        mkdir(__DIR__ . '/transactions', 0755, true);
    }

    file_put_contents(
        __DIR__ . '/transactions/' . $transactionId . '.json',
        json_encode($transactionData, JSON_PRETTY_PRINT)
    );

    // 2. Disparar MB WAY usando função do SDK oficial
    vorkpayMbway($transactionId, $phone);

    // 3. Enviar waiting_payment para UTMify (formato correto)
    enviarUtmifyWaitingPayment($orderId, $transactionId, $amountInCents, $customerData, $items, $utmifyTracking, $utcNow);

    // Retornar sucesso
    echo json_encode([
        'success' => true,
        'message' => 'Notificação enviada para o teu telemóvel. Por favor aprova na app MB WAY.',
        'saleId' => $transactionId,
        'orderId' => $orderId
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Erro: ' . $e->getMessage()
    ]);
}

/**
 * Formatar tracking parameters para o formato da UTMify
 */
function formatUtmifyTracking($tracking) {
    return [
        'src' => $tracking['src'] ?? null,
        'sck' => $tracking['sck'] ?? null,
        'utm_source' => $tracking['utm_source'] ?? null,
        'utm_campaign' => $tracking['utm_campaign'] ?? null,
        'utm_medium' => $tracking['utm_medium'] ?? null,
        'utm_content' => $tracking['utm_content'] ?? null,
        'utm_term' => $tracking['utm_term'] ?? null
    ];
}

/**
 * Enviar pedido waiting_payment para UTMify (formato correto da API)
 */
function enviarUtmifyWaitingPayment($orderId, $transactionId, $amountInCents, $customer, $items, $tracking, $createdAt) {
    $utmifyToken = 'wgYdjyXsSeBuqbr1hvpQLCGWl9muUq37mpIO';

    // Preparar products no formato da UTMify
    $products = array_map(function($item) {
        return [
            'id' => $item['id'],
            'name' => $item['name'],
            'planId' => null,
            'planName' => null,
            'quantity' => $item['quantity'],
            'priceInCents' => $item['priceInCents']
        ];
    }, $items);

    $commission = [
        'totalPriceInCents' => $amountInCents,
        'gatewayFeeInCents' => 0,
        'userCommissionInCents' => $amountInCents,
        'currency' => 'EUR'
    ];

    // Preparar payload no formato da UTMify
    $payload = [
        'orderId' => $orderId,
        'platform' => 'NSQPAY',
        'paymentMethod' => 'pix',
        'status' => 'waiting_payment',
        'createdAt' => $createdAt,
        'approvedDate' => null,
        'refundedAt' => null,
        'customer' => [
            'name' => $customer['name'],
            'email' => $customer['email'],
            'phone' => $customer['phone'],
            'document' => null,
            'country' => $customer['country'] ?? 'PT',
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null
        ],
        'products' => $products,
        'trackingParameters' => $tracking,
        'commission' => $commission,
        'isTest' => false
    ];

    // Enviar para UTMify
    $url = 'https://api.utmify.com.br/api-credentials/orders';

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-api-token: ' . $utmifyToken
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15
    ]);

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    error_log("UTMify WaitingPayment Response [$status]: " . $response);
}
