<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../inc/single_session.php';


if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['erro'] = 'Metodo invalido para esta operacao.';
    header('Location: index.php?page=listarUsuario');
    exit;
}

if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
    $_SESSION['erro'] = 'Token de seguranca invalido.';
    header('Location: index.php?page=listarUsuario');
    exit;
}
if (isset($_POST['id'])) {
    $db = new database();
    $id = (int)$_POST['id'];

    if ($id === $_SESSION['usuario']->id) {
        $_SESSION['erro'] = 'Você não pode bloquear seu próprio usuário!';
        header('Location: index.php?page=listarUsuario');
        exit;
    }
    
    $sql = "UPDATE usuarios SET ativo = 0 WHERE id = :id";
    $params = [':id' => $id];
    $result = $db->update($sql, $params);
    
    if ($result['status'] === 'success') {
        // Bloquear so no usuarios nao derrubava a sessao ativa: o bloqueio
        // so valia no proximo login. Revoga a sessao unica do usuario para
        // o encerramento valer na proxima requisicao dele.
        try {
            invalidateUniqueSession($db, $id);
            $_SESSION['sucesso'] = 'Usuário bloqueado com sucesso!';
        } catch (Throwable $e) {
            error_log('Falha ao encerrar sessao de usuario bloqueado: ' . $e->getMessage());
            $_SESSION['erro'] = 'Usuário bloqueado, mas a sessão ativa não pôde ser encerrada. Contate o administrador.';
        }
    } else {
        $_SESSION['erro'] = 'Erro ao bloquear usuário!';
    }
}
header('Location: index.php?page=listarUsuario');
exit;
