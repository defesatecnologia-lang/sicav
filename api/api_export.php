<?php

require_once __DIR__ . '/../inc/api_bootstrap.php';
require_once __DIR__ . '/../inc/rate_limit.php';

apiRequireEndpointAccess();

if (!isset($_GET['exportar']) || $_GET['exportar'] !== 'excel') {
    apiError('Parametro invalido', 400);
}

try {
    $db = new database();
    enforceRateLimit($db, 'api_export', 10, 60);
} catch (Throwable $e) {
    logApiException($e, ['context' => 'rate_limit']);
}

try {
    $db = new database();

    // Aplicar os filtros da tela de relatorios (data/status/tipo/pesquisa),
    // como em api_relatorios.php; teto de 10 mil registros por exportacao.
    $query = "SELECT * FROM visitorinfo WHERE 1=1";
    $params = [];

    if (!empty($_GET['data_inicial'])) {
        $dataInicial = DateTime::createFromFormat('d/m/Y', trim($_GET['data_inicial']));
        if ($dataInicial) {
            $horaInicial = !empty($_GET['hora_inicial']) && preg_match('/^\d{2}:\d{2}$/', $_GET['hora_inicial']) ? $_GET['hora_inicial'] . ':00' : '00:00:00';
            $query .= " AND data_entrada >= :data_inicial";
            $params[':data_inicial'] = $dataInicial->format('Y-m-d') . ' ' . $horaInicial;
        }
    }

    if (!empty($_GET['data_final'])) {
        $dataFinal = DateTime::createFromFormat('d/m/Y', trim($_GET['data_final']));
        if ($dataFinal) {
            $horaFinal = !empty($_GET['hora_final']) && preg_match('/^\d{2}:\d{2}$/', $_GET['hora_final']) ? $_GET['hora_final'] . ':00' : '23:59:59';
            $query .= " AND data_entrada <= :data_final";
            $params[':data_final'] = $dataFinal->format('Y-m-d') . ' ' . $horaFinal;
        }
    }

    if (isset($_GET['status']) && $_GET['status'] !== '') {
        $query .= " AND status = :status";
        $params[':status'] = (int) $_GET['status'];
    }

    if (!empty($_GET['tipo_visita'])) {
        $query .= " AND tipo_visita = :tipo_visita";
        $params[':tipo_visita'] = (string) $_GET['tipo_visita'];
    }

    if (!empty($_GET['pesquisa'])) {
        $params[':pesquisa'] = '%' . trim((string) $_GET['pesquisa']) . '%';
        $query .= "
            AND (nome_completo LIKE :pesquisa
                OR numero_cpf LIKE :pesquisa
                OR veiculo_placa LIKE :pesquisa
                OR encontrar_com LIKE :pesquisa
                OR empresa LIKE :pesquisa
                OR telefone LIKE :pesquisa
                OR email LIKE :pesquisa)";
    }

    $query .= " ORDER BY data_entrada DESC LIMIT 10001";
    $result = $db->select($query, $params);

    $rows = ($result['status'] === 'success' && is_array($result['data'])) ? $result['data'] : [];
    $truncated = count($rows) > 10000;
    if ($truncated) {
        $rows = array_slice($rows, 0, 10000);
        $result['data'] = $rows;
    }

    // Registrar quem exportou, o filtro usado e quantos registros sairam.
    logEvent('VISITOR_DATA_EXPORT', [
        'format' => 'xls',
        'record_count' => count($rows),
        'has_date_filter' => !empty($_GET['data_inicial']) || !empty($_GET['data_final']),
        'has_search' => !empty($_GET['pesquisa']),
        'truncated' => $truncated,
    ]);

    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="relatorio_visitantes_' . date('Y-m-d') . '.xls"');
    header('Cache-Control: max-age=0');
    header('X-Record-Count: ' . count($rows));
    if ($truncated) {
        header('X-Export-Truncated: 1');
    }

    echo "ID\tNome\tCPF\tPlaca\tEncontrar Com\tEmpresa\tTipo Visita\tTelefone\tE-mail\tData Entrada\tData Saida\tStatus\tFoto\n";

    if ($result['status'] === 'success') {
        foreach ($result['data'] as $linhaObj) {
            $linha = (array) $linhaObj;
            $foto = !empty($linha['foto_caminho']) ? sanitizeSpreadsheetCell($linha['foto_caminho']) : "";
            echo sanitizeSpreadsheetCell($linha['id'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['nome_completo'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['numero_cpf'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['veiculo_placa'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['encontrar_com'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['empresa'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['tipo_visita'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['telefone'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['email'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['data_entrada'] ?? '') . "\t";
            echo sanitizeSpreadsheetCell($linha['data_saida'] ?? '') . "\t";
            echo ((int) $linha['status'] === 1 ? 'Ativo' : 'Finalizado') . "\t";
            echo $foto . "\n";
        }
    }
    exit;
} catch (Exception $e) {
    logApiException($e);
    apiError('Erro ao exportar', 500);
}
