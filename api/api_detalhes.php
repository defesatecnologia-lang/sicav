<?php

require_once __DIR__ . '/../inc/api_bootstrap.php';
require_once __DIR__ . '/../inc/rate_limit.php';

apiRequireEndpointAccess();

try {
    $db = new database();
    enforceRateLimit($db, 'api_detalhes', 60, 60);
} catch (Throwable $e) {
    logApiException($e, ['context' => 'rate_limit']);
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    apiError('ID nao informado', 400);
}

try {
    $db = new database();
    $result = $db->select("SELECT * FROM visitorinfo WHERE id = :id", [':id' => $id]);
    if ($result['success'] !== true || count($result['data']) === 0) {
        apiError('Visitante nao encontrado', 404);
    }

    logEvent('VISITOR_DETAIL_READ', ['visitor_id' => $id]);

    $dados = (array) $result['data'][0];
    $dados['foto'] = !empty($dados['foto_caminho']) ? $dados['foto_caminho'] : null;
    $fotoExiste = false;
    if (!empty($dados['foto'])) {
        $fotoExiste = file_exists(__DIR__ . '/../' . $dados['foto']);
    }

    apiJsonResponse([
        'success' => true,
        'dados' => $dados,
        'foto_existe' => $fotoExiste,
    ]);
} catch (Exception $e) {
    logApiException($e);
    apiError('Erro interno', 500);
}
