<?php
/**
 * Expurgo/anonimizacao de visitantes finalizados ha mais de N dias (LGPD).
 *
 * Padrao DESLIGADO e em dry-run: sem VISITORPASS_VISITOR_RETENTION_DAYS > 0
 * o script apenas informa que a retencao esta desativada e nao faz nada.
 * Ative somente com prazo/base legal definidos (ver
 * docs/ROTEIRO-CORRECOES-VISITANTES.md, Fase 2.1).
 *
 * Uso:
 *   php scripts/purgar_visitantes.php [--dry-run] [--days=N]  (padrao)
 *   php scripts/purgar_visitantes.php --apply [--days=N]
 *
 * Variaveis: VISITORPASS_VISITOR_RETENTION_DAYS (0=desligado), FOTOS_DIR,
 * VISITORPASS_DB_* (via .env, como config/config.php).
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../inc/foto_helpers.php';

/** @return array{apply: bool, days: ?int} */
function purgarVisitantesParseArgs(array $argv): array
{
    $apply = false;
    $days = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') {
            $apply = true;
        } elseif ($arg === '--dry-run') {
            $apply = false;
        } elseif (str_starts_with($arg, '--days=')) {
            $days = (int) substr($arg, strlen('--days='));
        } else {
            throw new InvalidArgumentException("Argumento desconhecido: {$arg}");
        }
    }
    return ['apply' => $apply, 'days' => $days];
}

function purgarVisitantesRetentionDays(?int $override): int
{
    if ($override !== null) {
        return $override;
    }
    $value = appEnv('VISITORPASS_VISITOR_RETENTION_DAYS', '0');
    return is_numeric($value) ? (int) $value : 0;
}

function purgarVisitantesMain(array $argv): int
{
    if (php_sapi_name() !== 'cli') {
        fwrite(STDERR, "Este script so pode ser executado via CLI.\n");
        return 1;
    }

    try {
        $args = purgarVisitantesParseArgs($argv);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\nUso: php scripts/purgar_visitantes.php [--dry-run|--apply] [--days=N]\n");
        return 2;
    }

    $days = purgarVisitantesRetentionDays($args['days']);
    if ($days <= 0) {
        if ($args['apply']) {
            fwrite(STDERR, "Retencao desativada (VISITORPASS_VISITOR_RETENTION_DAYS<=0 ou --days<=0). Nada a aplicar.\n");
            return 2;
        }
        echo "Retencao de visitantes desativada (prazo nao definido). Nada a fazer.\n";
        return 0;
    }

    $rootDir = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    $fotosDir = rtrim((string) (appEnv('FOTOS_DIR', $rootDir . '/fotos_visitantes') ?: $rootDir . '/fotos_visitantes'), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . (appEnv('VISITORPASS_DB_PORT', '3306')) . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    } catch (PDOException $e) {
        fwrite(STDERR, "Falha ao conectar ao banco: {$e->getMessage()}\n");
        return 1;
    }

    $eligibleWhere = 'status = 0 AND data_saida IS NOT NULL AND data_saida < DATE_SUB(NOW(), INTERVAL :days DAY)';

    if (!$args['apply']) {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS total, MIN(data_saida) AS oldest FROM visitorinfo WHERE {$eligibleWhere}");
        $stmt->execute([':days' => $days]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $total = (int) ($row['total'] ?? 0);
        $oldest = $row['oldest'] ?? null;
        echo "Dry-run: {$total} visitante(s) finalizado(s) ha mais de {$days} dia(s) seriam expurgados";
        echo $oldest !== null ? " (mais antigo: {$oldest}).\n" : ".\n";
        echo "Nenhum dado foi alterado. Use --apply para executar.\n";
        return 0;
    }

    $select = $pdo->prepare("SELECT id, foto_caminho FROM visitorinfo WHERE {$eligibleWhere} ORDER BY data_saida ASC LIMIT 500");
    $purged = 0;
    $photosRemoved = 0;

    while (true) {
        $select->execute([':days' => $days]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            break;
        }

        $ids = array_map(static fn($row) => (int) $row['id'], $rows);
        foreach ($rows as $row) {
            $foto = (string) ($row['foto_caminho'] ?? '');
            if ($foto !== '') {
                $path = resolverFotoSegura($foto, rtrim($fotosDir, DIRECTORY_SEPARATOR));
                if ($path !== null && @unlink($path)) {
                    $photosRemoved++;
                }
            }
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $delete = $pdo->prepare("DELETE FROM visitorinfo WHERE id IN ({$placeholders})");
        $delete->execute($ids);

        // O trigger de DELETE grava nome/CPF em auditoria_visitantes; remover
        // esses campos (inclusive do registro criado pelo trigger acima).
        $scrub = $pdo->prepare(
            "UPDATE auditoria_visitantes
             SET dados_antigos = CASE WHEN dados_antigos IS NULL THEN NULL
                 ELSE JSON_REMOVE(dados_antigos, '$.nome_completo', '$.numero_cpf') END,
                 dados_novos = CASE WHEN dados_novos IS NULL THEN NULL
                 ELSE JSON_REMOVE(dados_novos, '$.nome_completo', '$.numero_cpf') END
             WHERE registro_id IN ({$placeholders})"
        );
        $scrub->execute($ids);

        $purged += count($ids);
    }

    echo "Expurgo concluido: {$purged} visitante(s) removido(s), {$photosRemoved} foto(s) apagada(s).\n";
    return 0;
}

if (php_sapi_name() === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(purgarVisitantesMain($argv ?? []));
}
