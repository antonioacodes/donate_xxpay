<?php
declare(strict_types=1);
require_once __DIR__ . '/xxpay.php';
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403); exit('HTTPS obrigatório');
}
session_name('DONATE_ADMIN');
session_set_cookie_params(['httponly' => true, 'secure' => true, 'samesite' => 'Strict', 'path' => '/admin-xxpay.php']);
session_start();
function esc($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf(): string {
    if (!isset($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
$notice = '';
$authenticated = !empty($_SESSION['admin']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('CSRF inválido'); }
    $action = $_POST['action'] ?? '';
    if ($action === 'login') {
        $attemptsFile = private_dir() . '/login-attempts.json';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $key = hash('sha256', $ip);
        $attempts = is_file($attemptsFile) ? (json_decode((string)file_get_contents($attemptsFile), true) ?: []) : [];
        $attempts = array_filter($attempts, static fn($v) => ($v['until'] ?? 0) > time());
        $entry = $attempts[$key] ?? ['count' => 0, 'until' => time() + 900];
        if ($entry['count'] >= 5) { http_response_code(429); $notice = 'Muitas tentativas. Aguarde 15 minutos.'; }
        elseif (hash_equals(ADMIN_KEY_HASH, hash('sha256', (string)($_POST['key'] ?? '')))) {
            session_regenerate_id(true); $_SESSION['admin'] = true; $authenticated = true;
            unset($attempts[$key]); $notice = 'Acesso autorizado.';
        } else {
            $entry['count']++; $attempts[$key] = $entry; $notice = 'Chave inválida.';
        }
        file_put_contents($attemptsFile, json_encode($attempts), LOCK_EX);
        chmod($attemptsFile, 0600);
    } elseif ($authenticated && $action === 'logout') {
        $_SESSION = []; session_destroy(); $authenticated = false;
    } elseif ($authenticated && $action === 'save') {
        try {
            $cfg = settings();
            foreach (['client_id', 'client_secret', 'callback_secret', 'facebook_pixel_id', 'facebook_access_token', 'utmify_token'] as $field) {
                $value = trim((string)($_POST[$field] ?? ''));
                if ($value !== '') $cfg[$field] = $value;
            }
            save_settings($cfg);
            $notice = 'Configurações salvas.';
        } catch (Throwable $e) { $notice = $e->getMessage(); }
    } elseif ($authenticated && $action === 'test') {
        try {
            [$code, $result] = xxpay_request('GET', '/balance');
            $notice = $code === 200 ? 'Conexão XXPAY OK. Consulta de saldo autorizada.' :
                'Teste retornou HTTP ' . $code . ': ' . ($result['message'] ?? 'Verifique credenciais e permissão balance:read.');
        } catch (Throwable $e) { $notice = 'Teste falhou: ' . $e->getMessage(); }
    }
}
$cfg = $authenticated ? settings() : [];
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Painel XXPAY</title>
<style>body{font:16px system-ui;background:#f3f6f5;color:#15231c;margin:0;padding:32px}main{max-width:620px;margin:40px auto;background:white;border-radius:16px;padding:32px;box-shadow:0 8px 40px #0001}h1{margin-top:0}label{display:block;font-weight:600;margin-top:18px}input{width:100%;box-sizing:border-box;padding:12px;border:1px solid #bccdc3;border-radius:8px;font:inherit}button{background:#136c43;color:white;border:0;border-radius:8px;padding:12px 18px;margin:20px 8px 0 0;cursor:pointer;font:inherit}.note{background:#eaf5ed;padding:12px;border-radius:8px}small{color:#526559}</style></head><body><main><h1>Painel XXPAY · PLN/BLIK</h1>
<?php if ($notice): ?><p class="note"><?=esc($notice)?></p><?php endif; ?>
<?php if (!$authenticated): ?><form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="login"><label>Chave de acesso</label><input type="password" name="key" required autocomplete="current-password"><button>Entrar</button></form>
<?php else: ?><p>As credenciais ficam no servidor, fora da pasta pública. Campos em branco preservam o valor salvo.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="save">
<label>XXPAY Client ID</label><input name="client_id" value="<?=esc($cfg['client_id'] ?? '')?>" autocomplete="off">
<label>XXPAY Client Secret</label><input type="password" name="client_secret" placeholder="<?=isset($cfg['client_secret'])?'Salvo · deixe vazio para manter':''?>" autocomplete="new-password">
<label>Segredo dos callbacks XXPAY</label><input type="password" name="callback_secret" placeholder="<?=isset($cfg['callback_secret'])?'Salvo · deixe vazio para manter':''?>" autocomplete="new-password">
<label>Facebook Pixel ID</label><input name="facebook_pixel_id" value="<?=esc($cfg['facebook_pixel_id'] ?? '')?>" autocomplete="off">
<label>Facebook Access Token</label><input type="password" name="facebook_access_token" placeholder="<?=isset($cfg['facebook_access_token'])?'Salvo · deixe vazio para manter':''?>" autocomplete="new-password">
<label>UTMify API Token</label><input type="password" name="utmify_token" placeholder="<?=isset($cfg['utmify_token'])?'Salvo · deixe vazio para manter':''?>" autocomplete="new-password">
<button>Salvar</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="test"><button>Testar conexão XXPAY</button><small>Consulta /balance; a credencial precisa de balance:read.</small></form>
<form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="logout"><button>Sair</button></form>
<?php endif; ?></main></body></html>
