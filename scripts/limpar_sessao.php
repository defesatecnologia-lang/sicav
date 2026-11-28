<?php
/**
 * Rota publica de recuperacao: remove todos os cookies de sessao e inicia uma
 * sessao anonima nova (com CSRF valido) antes de voltar para o login.
 *
 * Executada antes de verificarTimeout()/enforceUniqueSession() no index.php,
 * para que um cookie invalido nao impeça a propria limpeza.
 */
require_once __DIR__ . '/../inc/security.php';
require_once __DIR__ . '/../inc/log_event.php';

if (isset($_SESSION['usuario'])) {
    logEvent('LOGOUT', ['reason' => 'forced_clear']);
}

clearLocalSessionState();

if (session_status() === PHP_SESSION_ACTIVE) {
    session_regenerate_id(true);
} else {
    session_start();
}
$_SESSION = [];
getCsrfToken();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
header('Location: index.php?page=login&session_cleared=1');
exit;
