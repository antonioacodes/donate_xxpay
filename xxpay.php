<?php
declare(strict_types=1);

const XXPAY_BASE = 'https://api.xxpayconnect.com/api/v1/public';
const ADMIN_KEY_HASH = 'b8fbecc9f8ef740adc269943bd09bdb47fb57ff8c33109b5f42068b06487cca9';

function private_dir(): string {
    $dir = dirname(__DIR__) . '/.donate-xxpay';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Não foi possível criar a pasta privada. Verifique as permissões.');
    }
    return $dir;
}
function settings(): array {
    $file = private_dir() . '/settings.json';
    if (!is_file($file)) return [];
    return json_decode((string)file_get_contents($file), true) ?: [];
}
function save_settings(array $data): void {
    $file = private_dir() . '/settings.json';
    $tmp = tempnam(private_dir(), 'settings-');
    if ($tmp === false) throw new RuntimeException('Erro ao salvar configurações');
    chmod($tmp, 0600);
    try {
        if (file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($tmp, $file)) {
            throw new RuntimeException('Erro ao salvar configurações');
        }
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}
function json_response(int $code, array $body): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function xxpay_request(string $method, string $path, ?array $payload = null, ?string $idempotency = null): array {
    $cfg = settings();
    if (empty($cfg['client_id']) || empty($cfg['client_secret'])) throw new RuntimeException('Credenciais XXPAY não configuradas');
    $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-Client-Id: ' . $cfg['client_id'], 'X-Client-Secret: ' . $cfg['client_secret']];
    if ($idempotency !== null) $headers[] = 'Idempotency-Key: ' . $idempotency;
    $ch = curl_init(XXPAY_BASE . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
    if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false) throw new RuntimeException('XXPAY indisponível');
    $data = json_decode($raw, true);
    return [$status, is_array($data) ? $data : []];
}
function transaction_path(string $id): string {
    if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $id)) throw new InvalidArgumentException('ID inválido');
    return private_dir() . '/transactions/' . $id . '.json';
}
function transaction_read(string $id): ?array {
    $file = transaction_path($id);
    return is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: null) : null;
}
function transaction_save(string $id, array $data): void {
    $file = transaction_path($id);
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $tmp = tempnam($dir, 'txn-');
    if ($tmp === false) throw new RuntimeException('Erro ao salvar pagamento');
    chmod($tmp, 0600);
    try {
        if (file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($tmp, $file)) {
            throw new RuntimeException('Erro ao salvar pagamento');
        }
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}
function payment_status(string $id): array {
    $txn = transaction_read($id);
    if ($txn === null) throw new InvalidArgumentException('Pagamento desconhecido');
    [$code, $payment] = xxpay_request('GET', '/payments/' . rawurlencode($id));
    if ($code !== 200 || ($payment['id'] ?? '') !== $id || ($payment['currency'] ?? '') !== 'PLN') {
        throw new RuntimeException('Não foi possível confirmar o pagamento');
    }
    $wasPaid = ($txn['status'] ?? '') === 'paid';
    $txn['status'] = $payment['status'] ?? 'pending';
    transaction_save($id, $txn);
    if (!$wasPaid && $txn['status'] === 'paid') notify_purchase($txn);
    return $txn;
}
function valid_amount($amount): ?float {
    if (!is_numeric($amount)) return null;
    $value = (float)$amount;
    return is_finite($value) && $value >= 1 && $value <= 10000 && round($value, 2) === $value ? $value : null;
}

function notify_utmify(array $txn, string $status): void {
    $token = settings()['utmify_token'] ?? '';
    if ($token === '') return;
    $amountCents = (int)round($txn['amount'] * 100);
    $payload = [
        'orderId' => $txn['orderId'], 'platform' => 'XXPAY', 'paymentMethod' => 'blik',
        'status' => $status, 'createdAt' => $txn['createdAt'],
        'approvedDate' => $status === 'paid' ? gmdate('Y-m-d H:i:s') : null,
        'refundedAt' => null,
        'customer' => ['name' => 'Doador', 'email' => $txn['email'] ?? '', 'phone' => '',
            'document' => null, 'country' => 'PL', 'ip' => $txn['ip'] ?? null],
        'products' => [['id' => 'donativo-1', 'name' => 'Darowizna', 'planId' => null, 'planName' => null,
            'quantity' => 1, 'priceInCents' => $amountCents]],
        'trackingParameters' => $txn['trackingParameters'] ?? [],
        'commission' => ['totalPriceInCents' => $amountCents, 'gatewayFeeInCents' => 0,
            'userCommissionInCents' => $amountCents, 'currency' => 'PLN'], 'isTest' => false
    ];
    $ch = curl_init('https://api.utmify.com.br/api-credentials/orders');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-api-token: ' . $token],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8]);
    curl_exec($ch);
    if (curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 400) error_log('UTMify não aceitou evento ' . $status);
    curl_close($ch);
}
function notify_purchase(array $txn): void {
    try { notify_utmify($txn, 'paid'); } catch (Throwable $e) { error_log('UTMify: ' . $e->getMessage()); }
    $cfg = settings();
    if (empty($cfg['facebook_pixel_id']) || empty($cfg['facebook_access_token'])) return;
    try {
        require_once __DIR__ . '/facebook-capi.php';
        $capi = new FacebookCAPI($cfg['facebook_pixel_id'], $cfg['facebook_access_token']);
        $capi->trackPurchase('purchase_' . $txn['id'], 'https://' . ($_SERVER['HTTP_HOST'] ?? 'donate.acodes.pro') . '/pagamento.html',
            (float)$txn['amount'], 'PLN', $txn['orderId'],
            ['email' => $txn['email'] ?? '', 'ip' => $txn['ip'] ?? '', 'user_agent' => $txn['userAgent'] ?? '']);
    } catch (Throwable $e) { error_log('Facebook CAPI: ' . $e->getMessage()); }
}
