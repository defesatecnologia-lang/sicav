<?php
require_once __DIR__ . '/../config/app.php';
configureSessionSecurity();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../inc/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiError('Metodo nao permitido', 405);
}

$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
if (!validateCsrfToken($csrfToken)) {
    apiError('CSRF token invalido', 403);
}

$tempo_maximo = SESSION_TIMEOUT;

if (!isset($_SESSION['usuario'])) {
    apiError('Sessao nao encontrada', 401);
}

$usuarioId = currentUserId();
$sessionToken = $_SESSION['session_token'] ?? null;
try {
    $db = new database();
} catch (Throwable $e) {
    logApiException($e, ['context' => 'renovar_sessao']);
    apiJsonResponse([
        'success' => false,
        'status' => 'error',
        'reason' => 'temporarily_unavailable',
        'error' => 'Nao foi possivel validar a sessao agora. Tente novamente.'
    ], 503);
}
$reason = ($usuarioId && $sessionToken)
    ? checkUniqueSession($db, $usuarioId, $sessionToken)
    : 'no_token';

if ($reason === 'db_error') {
    apiJsonResponse([
        'success' => false,
        'status' => 'error',
        'reason' => 'temporarily_unavailable',
        'error' => 'Nao foi possivel validar a sessao agora. Tente novamente.'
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

$now = time();
if (!isset($_SESSION['ultimo_acesso'])) {
    $_SESSION['ultimo_acesso'] = $now;
}

// Rate limiting: impedir renovacao mais frequente que 30s
$isRateLimited = isset($_SESSION['ultima_renovacao']) && ($now - $_SESSION['ultima_renovacao']) < 30;

$inatividade = $now - (int) $_SESSION['ultimo_acesso'];
$time_left = $tempo_maximo - $inatividade;

if ($time_left <= 0) {
    invalidateUniqueSession($db, $usuarioId, $sessionToken);
    clearLocalSessionState();
    apiError('Sessao expirada', 401);
}

if ($isRateLimited) {
    apiJsonResponse([
        'success' => true,
        'message' => 'Sessao renovada',
        'time_left' => $time_left
    ]);
}

$_SESSION['ultimo_acesso'] = $now;
$_SESSION['ultima_renovacao'] = $now;

if (!isset($_SESSION['last_regenerate']) || ($now - (int) $_SESSION['last_regenerate']) >= 300) {
    session_regenerate_id(true);
    $_SESSION['last_regenerate'] = $now;
    // Diferente do login (fail-closed em finalizeLoginSession), falhar aqui
    // so deixa a linha com o session_id antigo ate a proxima validacao, que
    // o atualiza; nao derrubar a renovacao por isso (erro real ja vai ao log).
    try {
        registerUniqueSession($db, $usuarioId, $sessionToken);
    } catch (Throwable $e) {
        error_log('Falha ao atualizar sessao unica na renovacao: ' . $e->getMessage());
    }
}

apiJsonResponse([
    'success' => true,
    'message' => 'Sessao renovada',
    'time_left' => $tempo_maximo
]);
