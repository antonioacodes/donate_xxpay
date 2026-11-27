<?php
/**
 * facebook-capi.php - Server-side Facebook Conversions API
 *
 * Envia eventos para o Facebook via Conversions API
 */

class FacebookCAPI {
    private $pixelId;
    private $accessToken;
    private $testMode;

    public function __construct($pixelId, $accessToken, $testMode = false) {
        $this->pixelId = $pixelId;
        $this->accessToken = $accessToken;
        $this->testMode = $testMode;
    }

    /**
     * Enviar evento para o Facebook CAPI
     */
    public function sendEvent($eventName, $eventData, $userData = [], $customData = []) {
        $eventId = $eventData['event_id'] ?? uniqid('evt_');

        $payload = [
            'data' => [
                [
                    'event_name' => $eventName,
                    'event_time' => time(),
                    'event_id' => $eventId,
                    'event_source_url' => $eventData['event_source_url'] ?? '',
                    'action_source' => 'website',
                    'test_event_code' => $this->testMode ? 'TEST12345' : null,
                    'user_data' => $this->buildUserData($userData),
                    'custom_data' => $customData
                ]
            ]
        ];

        // Remover test_event_code se não for modo teste
        if (!$this->testMode) {
            unset($payload['data'][0]['test_event_code']);
        }

        $url = 'https://graph.facebook.com/v21.0/' . $this->pixelId . '/events';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->accessToken
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30
        ]);

        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $result = json_decode($response, true);

        return [
            'success' => $status === 200,
            'status' => $status,
            'response' => $result
        ];
    }

    /**
     * Construir user_data com os campos hashed
     */
    private function buildUserData($data) {
        $userData = [];

        // Email (hash SHA256)
        if (!empty($data['email'])) {
            $userData['em'] = [hash('sha256', strtolower(trim($data['email'])))];
        }

        // Telefone (hash SHA256)
        if (!empty($data['phone'])) {
            $phone = preg_replace('/\D/', '', $data['phone']);
            $userData['ph'] = [hash('sha256', $phone)];
        }

        // Nome
        if (!empty($data['name'])) {
            $userData['fn'] = [hash('sha256', strtolower(trim($data['name'])))];
        }

        // IP do cliente
        if (!empty($data['ip'])) {
            $userData['client_ip_address'] = $data['ip'];
        }

        // User Agent
        if (!empty($data['user_agent'])) {
            $userData['client_user_agent'] = $data['user_agent'];
        }

        // FBP e FBC cookies
        if (!empty($data['fbp'])) {
            $userData['fbp'] = $data['fbp'];
        }
        if (!empty($data['fbc'])) {
            $userData['fbc'] = $data['fbc'];
        }

        return $userData;
    }

    /**
     * Evento: PageView
     */
    public function trackPageView($eventId, $pageUrl, $userData = []) {
        return $this->sendEvent('PageView', [
            'event_id' => $eventId,
            'event_source_url' => $pageUrl
        ], $userData);
    }

    /**
     * Evento: InitiateCheckout
     */
    public function trackInitiateCheckout($eventId, $pageUrl, $value, $currency, $userData = []) {
        return $this->sendEvent('InitiateCheckout', [
            'event_id' => $eventId,
            'event_source_url' => $pageUrl
        ], $userData, [
            'currency' => $currency,
            'value' => $value
        ]);
    }

    /**
     * Evento: Purchase
     */
    public function trackPurchase($eventId, $pageUrl, $value, $currency, $orderId, $userData = []) {
        return $this->sendEvent('Purchase', [
            'event_id' => $eventId,
            'event_source_url' => $pageUrl
        ], $userData, [
            'currency' => $currency,
            'value' => $value,
            'order_id' => $orderId
        ]);
    }
}

/**
 * Função helper para extrair cookies Facebook
 */
function getFacebookCookies() {
    $fbp = $_COOKIE['_fbp'] ?? '';
    $fbc = $_COOKIE['_fbc'] ?? '';

    // Tentar criar _fbc se vier fbclid na URL
    if (empty($fbc) && !empty($_GET['fbclid'])) {
        $timestamp = floor(microtime(true));
        $fbc = 'fb.1.' . $timestamp . '.' . $_GET['fbclid'];
    }

    return ['fbp' => $fbp, 'fbc' => $fbc];
}
