<?php

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/single_session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/log_event.php';

function logApiException(Throwable $e, array $context = []): void
{
    $payload = array_merge([
        'type' => get_class($e),
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'endpoint' => requestPathOnly(),
        'user_id' => currentUserId(),
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'request_id' => getRequestId(),
    ], $context);

    error_log('API_ERROR ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * Fronteira de saida JSON da API: Content-Type application/json
 * (+ X-Content-Type-Options: nosniff), o browser nunca a interpreta
 * como HTML. JSON_HEX_TAG/JSON_HEX_AMP hex-escapam <, > e & nos valores
 * (o Psalm remove o taint html nativamente com essas flags); as aspas
 * que delimitam strings JSON nao sao sink de atributo HTML, entao o
 * rastreamento de taint e desligado apenas nesta funcao de saida.
 *
 * @psalm-suppress TaintedInput
 */
function apiJsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    // Impede o navegador de interpretar a resposta como HTML (anti-sniffing)
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

function apiSuccess(mixed $data = null, string $message = '', int $status = 200): never
{
    $payload = ['success' => true];
    if ($data !== null) {
        $payload['data'] = $data;
    }
    if ($message !== '') {
        $payload['message'] = $message;
    }
    apiJsonResponse($payload, $status);
}

function apiError(string $error, int $status = 400): never
{
    apiJsonResponse(['success' => false, 'error' => $error], $status);
}

function apiGetJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function apiRequireEndpointAccess(): void
{
    $map = require __DIR__ . '/../config/permissions.php';

    // Sob o roteador (index.php?page=api/<endpoint>), SCRIPT_NAME e sempre
    // index.php; o endpoint vem do parametro 'page'.
    $endpoint = resolveApiEndpoint($_GET['page'] ?? '', $_SERVER['SCRIPT_NAME'] ?? '');

    if (!array_key_exists($endpoint, $map)) {
        logEvent('AUTHORIZATION_DENIED', [
            'endpoint' => $endpoint,
            'reason' => 'unmapped_endpoint',
        ]);
        apiError('Endpoint nao autorizado', 403);
    }

    apiRequireAuth($map[$endpoint]);
}

function apiRequireAuth(string $requiredAccess = 'user'): void
{
    if (!isset($_SESSION['usuario'])) {
        apiJsonResponse([
            'success' => false,
            'status' => 'expired',
            'error' => 'Sessao nao encontrada',
        ], 401);
    }

    $usuarioId = currentUserId();
    $sessionToken = $_SESSION['session_token'] ?? null;
    if (!$usuarioId || !$sessionToken) {
        clearLocalSessionState();
        apiJsonResponse([
            'success' => false,
            'status' => 'expired',
            'reason' => 'revoked',
            'error' => 'Sua sessao foi encerrada. Faca login novamente.',
        ], 401);
    }

    try {
        $db = new database();
        $reason = checkUniqueSession($db, $usuarioId, $sessionToken);
    } catch (Throwable $e) {
        error_log('Erro ao validar sessao unica na API: ' . $e->getMessage());
        $reason = 'db_error';
    }

    if ($reason === 'db_error') {
        // Nao derrubar a sessao local por falha transitoria de banco.
        apiJsonResponse([
            'success' => false,
            'status' => 'error',
            'reason' => 'temporarily_unavailable',
            'error' => 'Nao foi possivel validar a sessao agora. Tente novamente.',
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

    if ((int) ($_SESSION['usuario']->senha_temporaria ?? 0) === 1) {
        apiJsonResponse([
            'success' => false,
            'status' => 'password_change_required',
            'error' => 'Senha temporaria: troque a senha antes de usar a API.',
            'redirect' => 'index.php?page=trocar_senha',
        ], 403);
    }

    if (!userHasAccess($requiredAccess)) {
        logEvent('AUTHORIZATION_DENIED', [
            'endpoint' => $_SERVER['SCRIPT_NAME'] ?? '',
            'required' => $requiredAccess,
            'granted' => $_SESSION['usuario']->nivel_acesso ?? 'user',
        ]);
        apiError('Acesso negado', 403);
    }
}

function apiRequireCsrf(): void
{
    $json = apiGetJsonInput();
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ($json['csrf_token'] ?? null));

    if (!validateCsrfToken($token)) {
        apiError('CSRF token invalido', 403);
    }
}
