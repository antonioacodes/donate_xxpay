<?php
/**
 * NSQPAY — Webhook Handler PHP
 * Configurar o URL deste ficheiro no dashboard NSQPAY:
 * Settings -> Webhook -> URL do endpoint
 *
 * Também envia eventos para Facebook CAPI e UTMify
 */

// Carregar .env se existir
if (file_exists(__DIR__ . '/.env')) {
    $envLines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($envLines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($key, $val) = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val);
            putenv("$key=$val");
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
        }
    }
}

define('VORKPAY_WEBHOOK_SECRET', getenv('VORKPAY_WEBHOOK_SECRET') ?: 'nsq_whsec_b950b34a712fe2d9a2c79d3fabced608');

// Facebook CAPI Config
define('FACEBOOK_PIXEL_ID', '1654827149412456');
define('FACEBOOK_ACCESS_TOKEN', 'EAAsyvqZACFQQBSvEcqZC3Ic3QSSRbt8wnyowZBtQf9vLe5RIkz37KPk1WFKeP8znVLXGBehmnZADyCaIjGEabuUswI83ZB5PZCfN6EEquxI87KbG3dvHaZAMLUsDMSQHCbcJS6tO6d7C6yVyk1wA5oGSzxDrvJls3bdqRgcg7TlzyKye4kUY6gj8Q1MZC0ONswPIGwZDZD');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die(json_encode(['error' => 'Method Not Allowed']));
}

$body      = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_VORKPAY_SIGNATURE'] ?? '';
$expected  = 'sha256=' . hash_hmac('sha256', $body, VORKPAY_WEBHOOK_SECRET);

file_put_contents(
    __DIR__ . '/webhook_debug.log',
    date('Y-m-d H:i:s') . " - INCOMING:\nHeaders: " . json_encode(getallheaders()) . "\nSignature received: $signature\nExpected: $expected\nBody: $body\n\n",
    FILE_APPEND
);

if (!hash_equals($expected, $signature)) {
    file_put_contents(__DIR__ . '/webhook_debug.log', date('Y-m-d H:i:s') . " - SIGNATURE MISMATCH!\n\n", FILE_APPEND);
    http_response_code(401);
    die(json_encode(['error' => 'Assinatura invalida']));
}

$payload = json_decode($body, true);
$event   = $payload['event'] ?? '';
$data    = $payload['data']  ?? [];

// Log detalhado para debug
error_log("VorkPay Webhook recebido: " . json_encode($payload));

/**
 * Localizar arquivo de transação em gui/ ou andre/
 */
function getTransactionFilePath($txnId) {
    $localFile = __DIR__ . '/transactions/' . $txnId . '.json';
    if (file_exists($localFile)) {
        return $localFile;
    }
    // Fallback: verificar se existe na pasta andre
    $andreFile = dirname(__DIR__) . '/andre/transactions/' . $txnId . '.json';
    if (file_exists($andreFile)) {
        return $andreFile;
    }
    return $localFile;
}

switch ($event) {
    case 'payment.success':
        $orderId = $data['externalOrderId'] ?? '';
        $amount  = $data['amount'] ?? 0;
        error_log("VorkPay: pagamento confirmado - Ordem {$orderId} - Amount recebido: {$amount} (formato bruto)");

        // Atualizar transação local
        $transactionFile = getTransactionFilePath($data['id']);
        if (file_exists($transactionFile)) {
            $transaction = json_decode(file_get_contents($transactionFile), true);
            $transaction['status'] = 'paid';
            $transaction['paidAt'] = date('Y-m-d H:i:s');
            $transaction['paymentData'] = $data;
            file_put_contents($transactionFile, json_encode($transaction, JSON_PRETTY_PRINT));
        }

        // Enviar Purchase para Facebook CAPI
        enviarFacebookPurchase($data);

        // Enviar Purchase para UTMify
        enviarUtmifyPurchase($data);
        break;

    case 'payment.failed':
        $orderId = $data['externalOrderId'] ?? '';
        error_log("VorkPay: pagamento falhou - Ordem {$orderId}");

        // Atualizar transação local
        $transactionFile = getTransactionFilePath($data['id']);
        if (file_exists($transactionFile)) {
            $transaction = json_decode(file_get_contents($transactionFile), true);
            $transaction['status'] = 'failed';
            $transaction['updatedAt'] = date('Y-m-d H:i:s');
            file_put_contents($transactionFile, json_encode($transaction, JSON_PRETTY_PRINT));
        }
        break;

    case 'webhook.test':
        error_log("VorkPay: webhook de teste recebido com sucesso");
        break;
}

http_response_code(200);
echo json_encode(['ok' => true]);

/**
 * Enviar evento Purchase para Facebook CAPI
 */
function enviarFacebookPurchase($data) {
    // Ler dados da transação para obter user data
    $transactionFile = getTransactionFilePath($data['id']);
    $customer = [];
    $isAndre = (strpos($transactionFile, '/andre/') !== false);
    $eventSourceUrl = $isAndre ? 'https://esperancasolidario.org/andre/pagamento.html' : 'https://esperancasolidario.org/gui/pagamento.html';

    if (file_exists($transactionFile)) {
        $transaction = json_decode(file_get_contents($transactionFile), true);
        $customer = $transaction['customer'] ?? [];
        $eventSourceUrl .= '?order=' . ($data['externalOrderId'] ?? '');
    }

    // Preparar user data
    $userData = [
        'email' => $customer['email'] ?? '',
        'phone' => $customer['phone'] ?? '',
        'name' => $customer['name'] ?? '',
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'user_agent' => 'Webhook/VorkPay',
    ];

    // Preparar payload CAPI
    $payload = [
        'data' => [
            [
                'event_name' => 'Purchase',
                'event_time' => time(),
                'event_id' => 'purchase_' . ($data['id'] ?? uniqid()),
                'event_source_url' => $eventSourceUrl,
                'action_source' => 'website',
                'user_data' => construirUserData($userData),
                'custom_data' => [
                    'currency' => 'EUR',
                    'value' => floatval($data['amount'] ?? 0),
                    'order_id' => $data['externalOrderId'] ?? ''
                ]
            ]
        ]
    ];

    // Enviar para Facebook CAPI
    $url = 'https://graph.facebook.com/v21.0/' . FACEBOOK_PIXEL_ID . '/events?access_token=' . FACEBOOK_ACCESS_TOKEN;

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json'
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30
    ]);

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    error_log("Facebook CAPI Purchase Response: $status - " . $response);
}

/**
 * Construir user_data com hashing
 */
function construirUserData($data) {
    $userData = [];

    if (!empty($data['email'])) {
        $userData['em'] = [hash('sha256', strtolower(trim($data['email'])))];
    }

    if (!empty($data['phone'])) {
        $phone = preg_replace('/\D/', '', $data['phone']);
        $userData['ph'] = [hash('sha256', $phone)];
    }

    if (!empty($data['name'])) {
        $userData['fn'] = [hash('sha256', strtolower(trim($data['name'])))];
    }

    if (!empty($data['ip'])) {
        $userData['client_ip_address'] = $data['ip'];
    }

    if (!empty($data['user_agent'])) {
        $userData['client_user_agent'] = $data['user_agent'];
    }

    return $userData;
}

/**
 * Enviar evento paid para UTMify (formato correto da API)
 */
function enviarUtmifyPurchase($data) {
    $utmifyToken = 'wgYdjyXsSeBuqbr1hvpQLCGWl9muUq37mpIO';

    // Ler dados da transação
    $transactionFile = getTransactionFilePath($data['id']);
    $customer = [];
    $items = [];
    $trackingParameters = [];
    $createdAt = gmdate('Y-m-d H:i:s');
    $amountInCents = 0;

    if (file_exists($transactionFile)) {
        $transaction = json_decode(file_get_contents($transactionFile), true);
        $customer = $transaction['customer'] ?? [];
        $items = $transaction['items'] ?? [];
        $trackingParameters = $transaction['trackingParameters'] ?? [];
        $createdAt = $transaction['utmifyCreatedAt'] ?? $transaction['createdAt'] ?? gmdate('Y-m-d H:i:s');
        // SEMPRE usar o valor guardado na transação original (em cêntimos EUR)
        $amountInCents = intval($transaction['amountInCents'] ?? 0);
        error_log("UTMify Paid: transação encontrada ({$transactionFile}), amountInCents guardado = " . $amountInCents);
    } else {
        // Se não encontrar, tenta usar o data['amount'] como fallback
        $rawAmount = floatval($data['amount'] ?? 0);
        $amountInCents = intval($rawAmount * 100);
        error_log("UTMify Paid AVISO: transação NÃO encontrada, usando data[amount]={$rawAmount} -> {$amountInCents} cêntimos");
    }

    if ($amountInCents <= 0) {
        $rawAmount = floatval($data['amount'] ?? 0);
        $amountInCents = intval($rawAmount * 100);
    }

    // Preparar products no formato da UTMify (igual ao checkout.php)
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

    // Fallback garantido para products (UTMify exige pelo menos 1 item)
    if (empty($products)) {
        $products = [
            [
                'id' => 'donativo-1',
                'name' => 'Donativo',
                'planId' => null,
                'planName' => null,
                'quantity' => 1,
                'priceInCents' => $amountInCents
            ]
        ];
    }

    // Formatar trackingParameters
    $utmifyTracking = [
        'src' => $trackingParameters['src'] ?? null,
        'sck' => $trackingParameters['sck'] ?? null,
        'utm_source' => $trackingParameters['utm_source'] ?? null,
        'utm_campaign' => $trackingParameters['utm_campaign'] ?? null,
        'utm_medium' => $trackingParameters['utm_medium'] ?? null,
        'utm_content' => $trackingParameters['utm_content'] ?? null,
        'utm_term' => $trackingParameters['utm_term'] ?? null
    ];

    // Log para debug
    error_log("UTMify Paid FINAL: amountInCents=" . $amountInCents . " (data[amount]=" . ($data['amount'] ?? 'null') . ")");

    $commission = [
        'totalPriceInCents' => $amountInCents,
        'gatewayFeeInCents' => 0,
        'userCommissionInCents' => $amountInCents,
        'currency' => 'EUR'
    ];

    // Preparar payload no formato da UTMify
    $payload = [
        'orderId' => $transaction['orderId'] ?? ($data['externalOrderId'] ?? ''),
        'platform' => 'NSQPAY',
        'paymentMethod' => 'pix',
        'status' => 'paid',
        'createdAt' => $createdAt,
        'approvedDate' => gmdate('Y-m-d H:i:s'),
        'refundedAt' => null,
        'customer' => [
            'name' => !empty($customer['name']) ? $customer['name'] : 'Cliente',
            'email' => !empty($customer['email']) ? $customer['email'] : 'anon@donativo.pt',
            'phone' => $customer['phone'] ?? null,
            'document' => null,
            'country' => $customer['country'] ?? 'PT',
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
        ],
        'products' => $products,
        'trackingParameters' => $utmifyTracking,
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

    error_log("UTMify Paid Response [$status]: " . $response);
}
