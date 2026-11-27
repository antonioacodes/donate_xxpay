# XXPAY · PLN/BLIK

## Publicar
Após `git pull`, abra `https://donate.acodes.pro/admin-xxpay.php` em HTTPS e faça login com a chave entregue separadamente. Preencha Client ID, Client Secret e Segredo dos callbacks em Ajustes › Credenciais da XXPAY. O formulário também guarda Pixel ID, Facebook Access Token e token da UTMify. Os segredos ficam em `/home/donateq/htdocs/.donate-xxpay/settings.json`, fora da pasta pública; o usuário do PHP precisa poder criar essa pasta (permissão 0700).

O botão **Testar conexão XXPAY** chama GET /balance e requer escopo `balance:read`. Para cobrar, a credencial precisa de `payments:create` e carteira PLN com BLIK ativado. O teste de saldo não inicia uma cobrança.

## Fluxo
`POST /checkout.php` cria cobrança PLN/BLIK com chave de idempotência, retorna a URL da página XXPAY e o navegador abre essa página. Depois do retorno, `GET /status.php?saleId=...` confirma o status pela API XXPAY; a página de agradecimento só aparece após `paid`.

O endpoint `/webhook.php` recebe o `callback_url` da cobrança, verifica `X-Signature` com HMAC-SHA256 de `X-Timestamp + "." + corpo cru` e consulta o pagamento na XXPAY antes de atualizar o estado. O status não é inferido do parâmetro de retorno do navegador.

`facebook-event.php` usa credenciais do painel; sem configuração, retorna 503. Os eventos waiting_payment e paid da UTMify, e Purchase no Facebook CAPI, são enviados quando as respectivas credenciais forem configuradas no painel.

Não versionar `.env`, dados de transações ou credenciais. Troque todas as chaves que já apareceram no histórico público do GitHub. O código antigo do gateway Vorkpay ainda pode estar no servidor após o pull porque foi retirado apenas do controle de versão; remova-o manualmente depois de validar XXPAY.
