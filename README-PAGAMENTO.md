# Payment Backend

## Arquivos

- `vorkpay.php` - SDK PHP para comunicação com NSQPAY
- `checkout.php` - Endpoint para iniciar pagamento MB WAY
- `status.php` - Endpoint para consultar status do pagamento
- `webhook.php` - Endpoint para receber notificações do NSQPAY
- `.env` - Configurações (NÃO versionar!)
- `transactions/` - Pasta para salvar dados das transações

## Configuração

1. Configurar o arquivo `.env` com as chaves da NSQPAY
2. No dashboard NSQPAY, configurar o webhook URL para: `https://seudominio.com/webhook.php`
3. Certificar-se que o servidor PHP tem suporte a cURL

## Endpoints

### POST /checkout.php
Inicia um pagamento MB WAY.

**Body:**
```json
{
  "amount": 25.00,
  "phone": "912345678",
  "email": "cliente@email.com",
  "name": "Nome do Cliente",
  "trackingParameters": {
    "utm_source": "facebook",
    "utm_campaign": "teste"
  }
}
```

**Resposta:**
```json
{
  "success": true,
  "message": "Notificação enviada",
  "saleId": "txn_xxx",
  "orderId": "ORD-20241008-ABC123"
}
```

### GET /status.php?saleId=txn_xxx
Consulta o status de um pagamento.

### POST /webhook.php
Recebe notificações de pagamento (configurar no dashboard NSQPAY).
