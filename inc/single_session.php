<?php

require_once __DIR__ . '/../config/database.php';

function getSessionClientIp(): string
{
    return getClientIp();
}

function getSessionUserAgent(): string
{
    $ua = trim($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
    return mb_substr($ua, 0, 255);
}

function hashSessionToken(string $token): string
{
    return hash('sha256', $token);
}

function ensureUserSessionsTable(database $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $result = $db->select("SELECT 1 FROM user_sessions LIMIT 1");
    if (($result['status'] ?? '') !== 'success') {
        // Auto-recuperacao: o migrate.php roda no boot do app Docker, mas nao
        // roda quando o sistema e servido fora do entrypoint (php -S/Apache
        // direto) ou quando o banco foi restaurado de um backup anterior a
        // esta tabela. Sem o create, finalizeLoginSession() aborta TODO login
        // com "Falha de configuracao de seguranca" mesmo com a senha correta.
        // A DDL abaixo e a mesma de docker/migrate.php (CREATE TABLE IF NOT
        // EXISTS e idempotente). Se o banco do app nao tiver permissao de DDL
        // ou a FK falhar, o SELECT de conferencia continua falhando e a
        // excecao original e lancada (fail-closed, erro real fica no log).
        error_log('Tabela user_sessions indisponivel; tentando criar (mesma DDL do migrate.php).');
        try {
            $db->query(
                "CREATE TABLE IF NOT EXISTS user_sessions (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    usuario_id INT NOT NULL UNIQUE,
                    session_token_hash CHAR(64) NOT NULL,
                    session_id VARCHAR(128) NOT NULL,
                    ip_address VARCHAR(45) NOT NULL,
                    user_agent VARCHAR(255) NOT NULL,
                    active TINYINT(1) NOT NULL DEFAULT 1,
                    last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    expires_at DATETIME NULL,
                    last_activity_at DATETIME NULL,
                    revoked_at DATETIME NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    CONSTRAINT fk_user_sessions_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
                    INDEX idx_user_sessions_active (active),
                    INDEX idx_user_sessions_expires (expires_at),
                    INDEX idx_user_sessions_updated_at (updated_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
            );
        } catch (Throwable $e) {
            error_log('Falha ao criar tabela user_sessions: ' . $e->getMessage());
        }

        $result = $db->select("SELECT 1 FROM user_sessions LIMIT 1");
        if (($result['status'] ?? '') !== 'success') {
            throw new RuntimeException('Tabela user_sessions indisponivel. Execute a migracao de banco.');
        }
    }

    // Schema antigo: a tabela existe (SELECT 1 passa) mas sem as colunas de
    // expiracao/revogacao. O INSERT de registerUniqueSession() falhava em
    // silencio e o login seguinte era derrubado como "sessao concorrente".
    // Completa as colunas que faltam, com os mesmos ALTERs do migrate.php.
    try {
        $colResult = $db->select("SHOW COLUMNS FROM user_sessions");
        $fields = [];
        foreach (($colResult['data'] ?? []) as $row) {
            $field = $row->Field ?? null;
            if (is_string($field) && $field !== '') {
                $fields[] = $field;
            }
        }
        if ($fields !== []) {
            $missingColumns = [
                'expires_at' => "ALTER TABLE user_sessions ADD COLUMN expires_at DATETIME NULL AFTER last_seen",
                'last_activity_at' => "ALTER TABLE user_sessions ADD COLUMN last_activity_at DATETIME NULL AFTER expires_at",
                'revoked_at' => "ALTER TABLE user_sessions ADD COLUMN revoked_at DATETIME NULL AFTER last_activity_at",
            ];
            foreach ($missingColumns as $column => $alter) {
                if (!in_array($column, $fields, true)) {
                    $alterResult = $db->query($alter);
                    if (($alterResult['status'] ?? '') !== 'success') {
                        error_log("Nao foi possivel adicionar a coluna {$column} em user_sessions; execute docker/migrate.php.");
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Falha ao conferir colunas de user_sessions: ' . $e->getMessage());
    }

    $checked = true;
}

function createSessionToken(): string
{
    return bin2hex(random_bytes(32));
}

function registerUniqueSession(database $db, int $usuarioId, string $token): void
{
    ensureUserSessionsTable($db);

    // :expires e :expires_update sao placeholders distintos de proposito:
    // com prepares nativos do PDO/MySQL o mesmo placeholder nomeado nao pode
    // ser reutilizado na mesma sentencia (SQLSTATE HY093).
    // O resultado do insert e conferido: Database::insert() captura o
    // PDOException e devolve status=error (o erro real ja foi para o log).
    // Ignora-lo registrava uma sessao PHP valida sem linha em user_sessions;
    // a requisicao seguinte era derrubada por enforceUniqueSession() como
    // login concorrente, sem nenhuma explicacao no login.
    $result = $db->insert(
        "INSERT INTO user_sessions (usuario_id, session_token_hash, session_id, ip_address, user_agent, active, last_seen, expires_at, last_activity_at)
         VALUES (:usuario_id, :session_token_hash, :session_id, :ip_address, :user_agent, 1, NOW(), DATE_ADD(NOW(), INTERVAL :expires SECOND), NOW())
         ON DUPLICATE KEY UPDATE
             session_token_hash = VALUES(session_token_hash),
             session_id = VALUES(session_id),
             ip_address = VALUES(ip_address),
             user_agent = VALUES(user_agent),
             active = 1,
             revoked_at = NULL,
             last_seen = NOW(),
             expires_at = DATE_ADD(NOW(), INTERVAL :expires_update SECOND),
             last_activity_at = NOW(),
             updated_at = CURRENT_TIMESTAMP",
        [
            ':usuario_id' => $usuarioId,
            ':session_token_hash' => hashSessionToken($token),
            ':session_id' => session_id(),
            ':ip_address' => getSessionClientIp(),
            ':user_agent' => getSessionUserAgent(),
            ':expires' => (int) SESSION_ABSOLUTE_LIFETIME,
            ':expires_update' => (int) SESSION_ABSOLUTE_LIFETIME,
        ]
    );

    if (($result['status'] ?? '') !== 'success') {
        throw new RuntimeException('Falha ao registrar sessao unica no banco.');
    }
}

function invalidateUniqueSession(database $db, int $usuarioId, ?string $token = null): void
{
    ensureUserSessionsTable($db);
    if ($token) {
        $db->update(
            "UPDATE user_sessions
             SET active = 0, revoked_at = NOW(), updated_at = CURRENT_TIMESTAMP
             WHERE usuario_id = :usuario_id
               AND session_token_hash = :session_token_hash",
            [
                ':usuario_id' => $usuarioId,
                ':session_token_hash' => hashSessionToken($token),
            ]
        );
        return;
    }

    $db->update(
        "UPDATE user_sessions
         SET active = 0, revoked_at = NOW(), updated_at = CURRENT_TIMESTAMP
         WHERE usuario_id = :usuario_id",
        [':usuario_id' => $usuarioId]
    );
}

/**
 * Classifica a sessao unica: 'valid', 'no_token', 'no_row', 'revoked',
 * 'expired', 'mismatch' ou 'db_error'. Antes tudo que nao era valido
 * virava "login concorrente" — inclusive erro de banco e expiracao — e o
 * operador recebia a mensagem de outro dispositivo para qualquer falha.
 * So 'mismatch' e login concorrente de verdade (outro login substituiu o
 * token desta linha). Efeito colateral quando valida: atualiza
 * session_id/ip/ua/last_seen, como o antigo isUniqueSessionValid().
 */
function checkUniqueSession(database $db, int $usuarioId, ?string $token): string
{
    if (!$token) {
        return 'no_token';
    }

    try {
        ensureUserSessionsTable($db);
        $result = $db->select(
            "SELECT session_token_hash, session_id, active, expires_at, revoked_at
             FROM user_sessions
             WHERE usuario_id = :usuario_id
             LIMIT 1",
            [':usuario_id' => $usuarioId]
        );
    } catch (Throwable $e) {
        error_log('Erro ao validar sessao unica: ' . $e->getMessage());
        return 'db_error';
    }

    if (($result['status'] ?? '') !== 'success') {
        return 'db_error';
    }

    if (empty($result['data'])) {
        return 'no_row';
    }

    $row = $result['data'][0];
    if ((int)($row->active ?? 0) !== 1 || !empty($row->revoked_at)) {
        return 'revoked';
    }

    if (!empty($row->expires_at)) {
        $expiresTs = strtotime((string) $row->expires_at);
        if ($expiresTs !== false && $expiresTs < time()) {
            return 'expired';
        }
    }

    if (!hash_equals((string)$row->session_token_hash, hashSessionToken($token))) {
        return 'mismatch';
    }

    $db->update(
        "UPDATE user_sessions
         SET session_id = :session_id,
             ip_address = :ip_address,
             user_agent = :user_agent,
             last_seen = NOW(),
             last_activity_at = NOW(),
             updated_at = CURRENT_TIMESTAMP
         WHERE usuario_id = :usuario_id
           AND session_token_hash = :session_token_hash
           AND active = 1
           AND (revoked_at IS NULL)
           AND (expires_at IS NULL OR expires_at > NOW())",
        [
            ':session_id' => session_id(),
            ':ip_address' => getSessionClientIp(),
            ':user_agent' => getSessionUserAgent(),
            ':usuario_id' => $usuarioId,
            ':session_token_hash' => hashSessionToken($token),
        ]
    );

    return 'valid';
}

function isUniqueSessionValid(database $db, int $usuarioId, ?string $token): bool
{
    return checkUniqueSession($db, $usuarioId, $token) === 'valid';
}

function purgeExpiredSessions(database $db): void
{
    $db->delete(
        "DELETE FROM user_sessions
         WHERE active = 1
           AND (expires_at IS NOT NULL AND expires_at < NOW())"
    );
}

function finalizeLoginSession(database $db, object $usuario, ?callable $onError = null): void
{
    session_regenerate_id(true);
    $_SESSION['usuario'] = $usuario;
    unset($_SESSION['usuario']->senha); // nao armazenar hash na sessao
    $_SESSION['ultimo_acesso'] = time();
    $_SESSION['session_token'] = createSessionToken();
    try {
        registerUniqueSession($db, (int)$usuario->id, $_SESSION['session_token']);
    } catch (Throwable $e) {
        error_log('Falha ao registrar sessao unica: ' . $e->getMessage());
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }
        session_destroy();
        if ($onError) {
            $onError();
        }
        setLoginErrorAndRedirect('Falha de configuracao de seguranca. Contate o administrador.');
    }
    if (function_exists('logEvent')) {
        logEvent('SESSION_CREATED', ['user_id' => (int)$usuario->id]);
    }
}

function setLoginErrorAndRedirect(string $mensagem): never
{
    // finalizeLoginSession() pode chamar esta funcao depois de session_destroy();
    // sem uma sessao ativa a mensagem seria descartada e o erro ficaria silencioso.
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION['error'] = $mensagem;
    header('Location: index.php?page=login');
    exit;
}

/**
 * Nomes de cookie ja usados pelo sistema. O nome depende do protocolo detectado
 * (config/app.php): HTTP usa PHPSESSID e HTTPS usa __Host-SID. Limpar os dois
 * evita que um cookie antigo do outro protocolo continue voltando no login.
 */
function sessionCookieNames(): array
{
    $names = [session_name()];
    foreach (['PHPSESSID', '__Host-SID'] as $name) {
        if (!in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    return $names;
}

/**
 * Expira todos os cookies de sessao conhecidos, inclusive a variante Secure.
 * A variante Secure e enviada mesmo em HTTP para que o navegador possa remover
 * um cookie __Host-SID deixado por um acesso HTTPS anterior.
 */
function expireSessionCookies(): void
{
    if (!ini_get('session.use_cookies')) {
        return;
    }

    $params = session_get_cookie_params();
    $path = $params['path'];
    $domain = $params['domain'];
    $sameSite = $params['samesite'];

    foreach (sessionCookieNames() as $name) {
        foreach ([false, true] as $secure) {
            setcookie($name, '', [
                'expires' => time() - 42000,
                'path' => $path,
                'domain' => $domain,
                'secure' => $secure,
                'httponly' => true,
                'samesite' => $sameSite,
            ]);
        }
    }
}

function clearLocalSessionState(): void
{
    $_SESSION = [];
    expireSessionCookies();
    session_destroy();
}
