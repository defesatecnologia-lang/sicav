<?php

const MAX_LOGIN_ATTEMPTS = 5;
const MAX_IP_LOGIN_ATTEMPTS = 15;
const LOGIN_LOCK_SECONDS = 900; // 15 minutos

/**
 * Mesma auto-recuperacao de user_sessions: sem ela, um banco restaurado de
 * backup antigo (sem login_attempts) fazia o bloqueio de brute force virar
 * fail-open — SELECT retornava zeros e o INSERT falhava em silencio, entao
 * o limite de senhas erradas nunca era atingido.
 */
function ensureLoginAttemptsTable(database $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $probe = $db->select("SELECT 1 FROM login_attempts LIMIT 1");
    if (($probe['status'] ?? '') !== 'success') {
        error_log('Tabela login_attempts indisponivel; tentando criar (mesma DDL do migrate.php).');
        try {
            $db->query(
                "CREATE TABLE IF NOT EXISTS login_attempts (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    usuario VARCHAR(100) NOT NULL,
                    ip_address VARCHAR(45) NOT NULL,
                    attempt_count INT NOT NULL DEFAULT 0,
                    lock_until DATETIME NULL,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_usuario_ip (usuario, ip_address),
                    INDEX idx_lock_until (lock_until),
                    INDEX idx_updated_at (updated_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        } catch (Throwable $e) {
            error_log('Falha ao criar tabela login_attempts: ' . $e->getMessage());
        }

        $probe = $db->select("SELECT 1 FROM login_attempts LIMIT 1");
        if (($probe['status'] ?? '') !== 'success') {
            throw new RuntimeException('Tabela login_attempts indisponivel. Execute a migracao de banco.');
        }
    }

    $checked = true;
}

function getLoginAttempt(database $db, string $usuario, string $ip): array
{
    ensureLoginAttemptsTable($db);

    $sql = "SELECT attempt_count, lock_until
            FROM login_attempts
            WHERE usuario = :usuario AND ip_address = :ip
            LIMIT 1";
    $result = $db->select($sql, [':usuario' => $usuario, ':ip' => $ip]);

    // Fail-closed: erro de banco aqui NAO pode virar "zero tentativas",
    // senao o bloqueio some silenciosamente. Quem chama (login_submit)
    // traduz a excecao na mensagem generica de erro de banco.
    if (($result['status'] ?? '') !== 'success') {
        throw new RuntimeException('Falha ao consultar tentativas de login.');
    }

    if (empty($result['data'])) {
        return ['attempt_count' => 0, 'lock_until_ts' => 0];
    }

    $row = $result['data'][0];
    $lockUntilTs = 0;
    if (!empty($row->lock_until)) {
        $parsed = strtotime((string)$row->lock_until);
        $lockUntilTs = $parsed !== false ? $parsed : 0;
    }

    return [
        'attempt_count' => (int)($row->attempt_count ?? 0),
        'lock_until_ts' => $lockUntilTs
    ];
}

function registerLoginFailure(database $db, string $usuario, string $ip, int $currentCount, int $maxAttempts): array
{
    ensureLoginAttemptsTable($db);

    // O retorno abaixo e apenas consultivo (mensagem ao operador): o
    // bloqueio real fica no banco. Por isso o incremento e atomico no SQL
    // (attempt_count + 1) e o lock_until e calculado pelo banco a partir do
    // valor ja incrementado (atribuicoes avaliadas da esquerda para a
    // direita). Antes, VALUES(attempt_count) gravava o contador lido pelo
    // PHP no inicio da requisicao: tentativas concorrentes liam o mesmo
    // valor e uma sobrescrevia a outra, atrasando o bloqueio.
    $newCount = $currentCount + 1;
    $shouldLock = $newCount >= $maxAttempts;
    $lockUntil = $shouldLock ? date('Y-m-d H:i:s', time() + LOGIN_LOCK_SECONDS) : null;

    $sql = "INSERT INTO login_attempts (usuario, ip_address, attempt_count, lock_until)
            VALUES (:usuario, :ip, :attempt_count, :lock_until)
            ON DUPLICATE KEY UPDATE
                attempt_count = attempt_count + 1,
                lock_until = IF(attempt_count >= :max_attempts, DATE_ADD(NOW(), INTERVAL :lock_seconds SECOND), lock_until),
                updated_at = CURRENT_TIMESTAMP";

    $result = $db->insert($sql, [
        ':usuario' => $usuario,
        ':ip' => $ip,
        ':attempt_count' => $newCount,
        ':lock_until' => $lockUntil,
        ':max_attempts' => $maxAttempts,
        ':lock_seconds' => LOGIN_LOCK_SECONDS,
    ]);

    // Fail-closed: registrar a falha e obrigatorio para o limite existir.
    // Ignorar o retorno (comportamento anterior) deixava o login seguir com
    // contador zerado a cada requisicao quando o INSERT falhava.
    if (($result['status'] ?? '') !== 'success') {
        error_log('Falha ao registrar tentativa de login invalida.');
        throw new RuntimeException('Falha ao registrar tentativa de login.');
    }

    return ['attempt_count' => $newCount, 'locked' => $shouldLock];
}

function clearLoginAttempts(database $db, string $usuario, string $ip): void
{
    $sql = "DELETE FROM login_attempts WHERE usuario = :usuario AND ip_address = :ip";
    $db->delete($sql, [':usuario' => $usuario, ':ip' => $ip]);
}

function cleanupOldLoginAttempts(database $db): void
{
    $sql = "DELETE FROM login_attempts
            WHERE (lock_until IS NOT NULL AND lock_until < NOW())
               OR updated_at < (NOW() - INTERVAL 7 DAY)";
    $db->delete($sql);
}