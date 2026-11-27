<?php
declare(strict_types=1);
require_once __DIR__ . '/xxpay.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(405, ['success' => false, 'message' => 'Método não permitido']);
try {
    $data = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($data)) json_response(400, ['success' => false, 'message' => 'Dados inválidos']);
    $amount = valid_amount($data['amount'] ?? null);
    if ($amount === null) json_response(422, ['success' => false, 'message' => 'Valor inválido']);
    $email = trim((string)($data['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) json_response(422, ['success' => false, 'message' => 'E-mail inválido']);
    $idempotency = (string)($data['requestId'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D', $idempotency)) json_response(422, ['success' => false, 'message' => 'Identificador de pedido inválido']);
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9.-]+(?::[0-9]+)?$/D', $host)) throw new RuntimeException('Host inválido');
    $base = 'https://' . $host;
    $payer = ['name' => !empty($data['anonymous']) ? 'Doador anônimo' : substr(trim((string)($data['name'] ?? 'Doador')), 0, 100), 'country' => 'PL'];
    if ($email !== '') $payer['email'] = $email;
    $order = 'DON-' . $idempotency;
    [$code, $payment] = xxpay_request('POST', '/payments', [
        'amount' => $amount, 'currency' => 'PLN', 'method' => 'blik',
        'description' => 'Darowizna', 'external_reference' => $order, 'payer' => $payer,
        'callback_url' => $base . '/webhook.php', 'return_url' => $base . '/pagamento.html'
    ], $idempotency);
    if ($code !== 201 || !isset($payment['id'], $payment['next_action']['url']) || ($payment['next_action']['type'] ?? '') !== 'blik') {
        json_response($code >= 400 && $code < 500 ? 422 : 502, ['success' => false, 'message' => $payment['message'] ?? 'Não foi possível criar o pagamento']);
    }
    $id = (string)$payment['id'];
    $url = $payment['next_action']['url'];
    if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') throw new RuntimeException('Link de pagamento inválido');
    transaction_save($id, ['id' => $id, 'orderId' => $order, 'amount' => $amount, 'status' => 'pending', 'createdAt' => gmdate('Y-m-d H:i:s'), 'email' => $email,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'trackingParameters' => array_intersect_key((array)($data['trackingParameters'] ?? []), array_flip(['src','sck','utm_source','utm_campaign','utm_medium','utm_content','utm_term']))]);
    try { notify_utmify(transaction_read($id), 'waiting_payment'); } catch (Throwable $e) { error_log('UTMify: ' . $e->getMessage()); }
    json_response(201, ['success' => true, 'saleId' => $id, 'orderId' => $order, 'paymentUrl' => $url]);
} catch (Throwable $e) {
    error_log('XXPAY checkout: ' . $e->getMessage());
    json_response(502, ['success' => false, 'message' => 'Falha ao iniciar pagamento. Tente novamente.']);
}
