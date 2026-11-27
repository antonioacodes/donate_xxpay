<?php
/**
 * facebook-event.php - Endpoint para receber eventos do frontend
 *
 * Recebe eventos JavaScript (PageView, InitiateCheckout, Purchase) e
 * envia para o Facebook Conversions API via server-side
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/facebook-capi.php';
require_once __DIR__ . '/xxpay.php';

// Configuração - colocar no .env em produção
$PIXEL_ID = settings()['facebook_pixel_id'] ?? '';
$ACCESS_TOKEN = settings()['facebook_access_token'] ?? '';

// Apenas POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Método não permitido']);
    exit;
}

$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (!$data) {
    echo json_encode(['success' => false, 'message' => 'Dados inválidos']);
    exit;
}

$eventName = $data['event'] ?? '';
$eventId = $data['event_id'] ?? uniqid('evt_');
$pageUrl = $data['event_source_url'] ?? 'https://donativo.pt';
$value = floatval($data['value'] ?? 0);
$currency = 'PLN';
$orderId = $data['order_id'] ?? '';

// User data
$userData = [
    'email' => $data['email'] ?? '',
    'phone' => $data['phone'] ?? '',
    'name' => $data['name'] ?? '',
    'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
    'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
    'fbp' => $_COOKIE['_fbp'] ?? '',
    'fbc' => $_COOKIE['_fbc'] ?? '',
];

// Criar FBC se vier fbclid
if (empty($userData['fbc']) && !empty($_GET['fbclid'])) {
    $timestamp = floor(microtime(true));
    $userData['fbc'] = 'fb.1.' . $timestamp . '.' . $_GET['fbclid'];
}

if ($PIXEL_ID === '' || $ACCESS_TOKEN === '') json_response(503, ['success' => false, 'message' => 'Facebook CAPI não configurado']);

// Inicializar CAPI
$capi = new FacebookCAPI($PIXEL_ID, $ACCESS_TOKEN, false);

try {
    switch ($eventName) {
        case 'PageView':
            $result = $capi->trackPageView($eventId, $pageUrl, $userData);
            break;

        case 'InitiateCheckout':
            $result = $capi->trackInitiateCheckout($eventId, $pageUrl, $value, $currency, $userData);
            break;

        case 'Purchase':
            $result = $capi->trackPurchase($eventId, $pageUrl, $value, $currency, $orderId, $userData);
            break;

        default:
            $result = $capi->sendEvent($eventName, [
                'event_id' => $eventId,
                'event_source_url' => $pageUrl
            ], $userData, [
                'currency' => $currency,
                'value' => $value
            ]);
    }

    echo json_encode([
        'success' => $result['success'],
        'event' => $eventName,
        'event_id' => $eventId
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
