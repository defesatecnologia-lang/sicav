<?php

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class LoginSecurityTest extends TestCase
{
    public function testGetLoginAttemptReturnsZeroWhenNoRow(): void
    {
        $db = new FakeLoginSecurityDb([]);
        $attempt = getLoginAttempt($db, 'user', '1.2.3.4');
        $this->assertSame(0, $attempt['attempt_count']);
        $this->assertSame(0, $attempt['lock_until_ts']);
    }

    public function testGetLoginAttemptParsesLockUntil(): void
    {
        $row = (object) ['attempt_count' => 4, 'lock_until' => date('Y-m-d H:i:s', time() + 900)];
        $db = new FakeLoginSecurityDb([$row]);
        $attempt = getLoginAttempt($db, 'user', '1.2.3.4');
        $this->assertSame(4, $attempt['attempt_count']);
        $this->assertGreaterThan(time(), $attempt['lock_until_ts']);
    }

    public function testGetLoginAttemptIgnoresPastOrInvalidLockUntil(): void
    {
        $db = new FakeLoginSecurityDb([(object) ['attempt_count' => 5, 'lock_until' => 'banana']]);
        $attempt = getLoginAttempt($db, 'user', '1.2.3.4');
        $this->assertSame(5, $attempt['attempt_count']);
        $this->assertSame(0, $attempt['lock_until_ts']);
    }

    public function testRegisterLoginFailureIncrementsAndLocksAtMax(): void
    {
        $db = new FakeLoginSecurityDb([]);
        $result = registerLoginFailure($db, 'user', '1.2.3.4', 4, 5);
        $this->assertSame(5, $result['attempt_count']);
        $this->assertTrue($result['locked']);

        $insert = $db->inserts[0];
        $this->assertSame(5, $insert[':attempt_count']);
        $this->assertNotNull($insert[':lock_until']);
        $this->assertGreaterThan(time(), strtotime($insert[':lock_until']));
        $this->assertSame(5, $insert[':max_attempts']);
        $this->assertSame(LOGIN_LOCK_SECONDS, $insert[':lock_seconds']);
        // Incremento atomico no banco (nao o contador lido pelo PHP).
        $this->assertStringContainsString('attempt_count = attempt_count + 1', $db->insertSqls[0]);
    }

    public function testWrongPasswordSequenceLocksAtMaxAttempts(): void
    {
        // Espelha o login_submit: le o contador, registra a falha, bloqueia
        // na 5a (MAX_LOGIN_ATTEMPTS) por LOGIN_LOCK_SECONDS (900s = 15 min).
        $db = new FakeLoginSecurityDb([]);

        for ($i = 1; $i < MAX_LOGIN_ATTEMPTS; $i++) {
            $attempt = getLoginAttempt($db, 'user', '1.2.3.4');
            $result = registerLoginFailure($db, 'user', '1.2.3.4', (int) $attempt['attempt_count'], MAX_LOGIN_ATTEMPTS);
            $this->assertSame($i, $result['attempt_count']);
            $this->assertFalse($result['locked'], "nao deveria bloquear na tentativa {$i}");
        }

        $attempt = getLoginAttempt($db, 'user', '1.2.3.4');
        $result = registerLoginFailure($db, 'user', '1.2.3.4', (int) $attempt['attempt_count'], MAX_LOGIN_ATTEMPTS);
        $this->assertSame(MAX_LOGIN_ATTEMPTS, $result['attempt_count']);
        $this->assertTrue($result['locked']);

        $locked = getLoginAttempt($db, 'user', '1.2.3.4');
        $this->assertSame(MAX_LOGIN_ATTEMPTS, $locked['attempt_count']);
        $this->assertGreaterThan(time(), $locked['lock_until_ts']);
        $this->assertLessThanOrEqual(time() + LOGIN_LOCK_SECONDS + 5, $locked['lock_until_ts']);
    }

    public function testRegisterLoginFailureThrowsWhenInsertFails(): void
    {
        // Fail-closed: sem persistir a tentativa, o limite nao existe.
        $db = new FakeLoginSecurityDb([]);
        $db->insertStatus = 'error';

        $this->expectException(RuntimeException::class);
        registerLoginFailure($db, 'user', '1.2.3.4', 0, MAX_LOGIN_ATTEMPTS);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testGetLoginAttemptThrowsWhenTableUnavailable(): void
    {
        // SELECT 1 continua falhando apos a tentativa de criacao: a leitura
        // do contador deve falhar alto, nao voltar "zero tentativas".
        $db = new FakeLoginSecurityDb([]);
        $db->select1Failures = 10;

        // error_log() em processo separado vira erro do PHPUnit; desvia p/ arquivo.
        $logFile = tempnam(sys_get_temp_dir(), 'phpunit-loginsec-');
        if ($logFile === false) {
            $this->fail('Nao foi possivel criar o arquivo temporario de log.');
        }
        ini_set('error_log', $logFile);

        $thrown = false;
        try {
            getLoginAttempt($db, 'user', '1.2.3.4');
        } catch (RuntimeException) {
            $thrown = true;
        } finally {
            @unlink($logFile);
        }

        $this->assertTrue($thrown);
    }

    public function testRegisterLoginFailureDoesNotLockBelowMax(): void
    {
        $db = new FakeLoginSecurityDb([]);
        $result = registerLoginFailure($db, 'user', '1.2.3.4', 2, 5);
        $this->assertSame(3, $result['attempt_count']);
        $this->assertFalse($result['locked']);
        $this->assertNull($db->inserts[0][':lock_until']);
    }

    public function testClearLoginAttemptsDeletesByUsuarioAndIp(): void
    {
        $db = new FakeLoginSecurityDb([]);
        clearLoginAttempts($db, 'user', '1.2.3.4');
        $this->assertSame(1, count($db->deletes));
        $this->assertSame('user', $db->deletes[0][':usuario']);
        $this->assertSame('1.2.3.4', $db->deletes[0][':ip']);
    }

    public function testCleanupOldLoginAttemptsDeletesExpiredAndOldRows(): void
    {
        $db = new FakeLoginSecurityDb([]);
        cleanupOldLoginAttempts($db);
        $this->assertSame(1, count($db->deletes));
        $this->assertStringContainsString('lock_until < NOW()', $db->deletes[0]['sql']);
    }
}

class FakeLoginSecurityDb extends database
{
    public array $inserts = [];
    public array $insertSqls = [];
    public array $deletes = [];
    public array $queries = [];
    public string $insertStatus = 'success';
    public int $select1Failures = 0;

    /** @var array<string, object> linhas por "usuario|ip" ( estado apos INSERTs) */
    private array $state = [];

    public function __construct(private array $rows)
    {
    }

    public function select(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'SELECT 1 FROM login_attempts')) {
            if ($this->select1Failures > 0) {
                $this->select1Failures--;
                return ['status' => 'error', 'data' => []];
            }
            return ['status' => 'success', 'data' => []];
        }

        $key = ($params[':usuario'] ?? '') . '|' . ($params[':ip'] ?? '');
        if (isset($this->state[$key])) {
            return ['status' => 'success', 'data' => [$this->state[$key]]];
        }

        return ['status' => 'success', 'data' => $this->rows];
    }

    public function insert(string $sql, array $params = []): array
    {
        $this->inserts[] = $params;
        $this->insertSqls[] = $sql;
        if ($this->insertStatus !== 'success') {
            return ['status' => $this->insertStatus];
        }

        // Emula o SQL real: linha nova usa VALUES; duplicada incrementa
        // atomicamente e bloqueia ao atingir :max_attempts.
        $key = $params[':usuario'] . '|' . $params[':ip'];
        if (isset($this->state[$key])) {
            $row = $this->state[$key];
            $row->attempt_count = (int) $row->attempt_count + 1;
            if ($row->attempt_count >= (int) ($params[':max_attempts'] ?? PHP_INT_MAX)) {
                $row->lock_until = date('Y-m-d H:i:s', time() + (int) ($params[':lock_seconds'] ?? 900));
            }
            $this->state[$key] = $row;
        } else {
            $this->state[$key] = (object) [
                'attempt_count' => $params[':attempt_count'],
                'lock_until' => $params[':lock_until'],
            ];
        }

        return ['status' => 'success'];
    }

    public function delete(string $sql, array $params = []): array
    {
        $this->deletes[] = ['sql' => $sql, ...$params];
        $key = ($params[':usuario'] ?? '') . '|' . ($params[':ip'] ?? '');
        unset($this->state[$key]);
        return ['status' => 'success'];
    }

    public function query(string $sql, array $params = []): array
    {
        $this->queries[] = $sql;
        return ['status' => 'success'];
    }
}