<?php
require_once __DIR__ . '/../config/app.php';
configureSessionSecurity();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../inc/api_bootstrap.php';

if (!isset($_SESSION['usuario'])) {
    apiJsonResponse(['status' => 'expired', 'success' => false, 'error' => 'Sessao nao encontrada'], 401);
}

$usuarioId = currentUserId();
$sessionToken = $_SESSION['session_token'] ?? null;
try {
    $db = new database();
} catch (Throwable $e) {
    logApiException($e, ['context' => 'session_check']);
    apiJsonResponse([
        'success' => false,
        'status' => 'error',
        'reason' => 'temporarily_unavailable',
        'error' => 'Nao foi possivel validar a sessao agora.'
    ], 503);
}
$reason = ($usuarioId && $sessionToken)
    ? checkUniqueSession($db, $usuarioId, $sessionToken)
    : 'no_token';

if ($reason === 'db_error') {
    // Poll passivo: erro transitorio de banco nao encerra a sessao local
    // (o footer ignora respostas que nao sejam 401 e tenta de novo).
    apiJsonResponse([
        'success' => false,
        'status' => 'error',
        'reason' => 'temporarily_unavailable',
        'error' => 'Nao foi possivel validar a sessao agora.'
    ], 503);
}

if ($reason !== 'valid') {
    $messages = [
        'mismatch' => ['concurrent_login', 'Sua conta foi acessada em outro dispositivo.'],
        'expired' => ['expired', 'Sessao expirada. Faca login novamente.'],
    ];
    [$apiReason, $message] = $messages[$reason] ?? ['revoked', 'Sua sessao foi encerrada. Faca login novamente.'];

    clearLocalSessionState();
    apiJsonResponse([
        'success' => false,
        'status' => 'expired',
        'reason' => $apiReason,
        'error' => $message,
    ], 401);
}

$tempo_maximo = SESSION_TIMEOUT;
$now = time();

if (!isset($_SESSION['ultimo_acesso'])) {
    $_SESSION['ultimo_acesso'] = $now;
    apiJsonResponse(['status' => 'active', 'time_left' => $tempo_maximo]);
}

$inatividade = $now - (int) $_SESSION['ultimo_acesso'];

if ($inatividade >= $tempo_maximo) {
    invalidateUniqueSession($db, $usuarioId, $sessionToken);
    clearLocalSessionState();
    apiJsonResponse(['status' => 'expired', 'success' => false, 'error' => 'Sessao expirada por inatividade'], 401);
}

$tempo_restante = max(0, $tempo_maximo - $inatividade);
apiJsonResponse(['status' => 'active', 'time_left' => $tempo_restante]);
