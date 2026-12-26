<?php
require_once __DIR__ . '/../config/database.php';

// Contadores exibidos nos cards do topo. Falha de banco nao deve derrubar
// a pagina: os cards apenas omitem o numero quando a consulta falha.
$totalUsuarios = null;
$usuariosAtivos = null;
$bloqueiosAtivos = null;
$auditoriaUltimos30Dias = null;

try {
    $db = new database();

    $resUsuarios = $db->select(
        "SELECT COUNT(*) AS total, COALESCE(SUM(ativo = 1), 0) AS ativos FROM usuarios"
    );
    if (($resUsuarios['status'] ?? '') === 'success' && !empty($resUsuarios['data'][0])) {
        $totalUsuarios = (int) $resUsuarios['data'][0]->total;
        $usuariosAtivos = (int) $resUsuarios['data'][0]->ativos;
    }

    $resBloqueios = $db->select(
        "SELECT COUNT(*) AS total FROM login_attempts WHERE lock_until > NOW()"
    );
    if (($resBloqueios['status'] ?? '') === 'success' && !empty($resBloqueios['data'][0])) {
        $bloqueiosAtivos = (int) $resBloqueios['data'][0]->total;
    }

    $resAuditoria = $db->select(
        "SELECT COUNT(*) AS total FROM auditoria_visitantes "
        . "WHERE data_acao >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
    );
    if (($resAuditoria['status'] ?? '') === 'success' && !empty($resAuditoria['data'][0])) {
        $auditoriaUltimos30Dias = (int) $resAuditoria['data'][0]->total;
    }
} catch (Throwable $e) {
    error_log('Erro ao buscar contadores da administracao: ' . $e->getMessage());
}

require_once __DIR__ . '/../inc/navbar.php';
?>

<div class="container mt-4 mb-5">

    <!-- CABECALHO -->
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
        <div>
            <h2 class="fw-bold mb-1"><i class="fas fa-cog me-2 text-primary"></i>Administração</h2>
            <p class="text-muted mb-0">Gerencie os acessos ao sistema</p>
        </div>
    </div>

    <!-- ALERTAS -->
    <?php if (isset($_SESSION['nome_existe']) && $_SESSION['nome_existe']): ?>
    <div class="alert alert-danger text-center small">
        O nome escolhido já existe.
    </div>
    <?php unset($_SESSION['nome_existe']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['usuario_existe']) && $_SESSION['usuario_existe']): ?>
    <div class="alert alert-danger text-center small">
        O usuário escolhido já existe.
    </div>
    <?php unset($_SESSION['usuario_existe']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['erro_cadastro']) && $_SESSION['erro_cadastro']): ?>
    <div class="alert alert-danger text-center small">
        <?= htmlspecialchars((string) $_SESSION['erro_cadastro'], ENT_QUOTES, 'UTF-8') ?>
    </div>
    <?php unset($_SESSION['erro_cadastro']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['status_cadastro']) && $_SESSION['status_cadastro']): ?>
    <div class="alert alert-success text-center small">
        Usuário cadastrado com sucesso!
    </div>
    <?php unset($_SESSION['status_cadastro']); ?>
    <?php endif; ?>

    <!-- CARDS (parte superior) -->
    <div class="row g-3 mb-4">

        <!-- CADASTRAR USUARIO -->
        <div class="col-12 col-sm-6 col-lg-3">
            <a href="#cadastrar-usuario" class="text-decoration-none d-block h-100 admin-nav-link"
                aria-label="Cadastrar usuário: ir para o formulário de cadastro">
                <div class="card h-100 border-0 shadow-sm rounded-4">
                    <div class="card-body">
                        <span class="admin-nav-icon bg-primary-subtle text-primary mb-3">
                            <i class="fas fa-user-plus fa-lg"></i>
                        </span>
                        <h5 class="card-title fw-semibold text-dark">Cadastrar Usuário</h5>
                        <p class="card-text text-muted small mb-3">
                            Criar novo acesso com senha temporária gerada pelo sistema.
                        </p>
                        <span class="fw-semibold small text-primary">Ir para o formulário
                            <i class="fas fa-arrow-down ms-1"></i></span>
                    </div>
                </div>
            </a>
        </div>

        <!-- LISTAR USUARIOS -->
        <div class="col-12 col-sm-6 col-lg-3">
            <a href="?page=listarUsuario" class="text-decoration-none d-block h-100 admin-nav-link"
                aria-label="Listar usuários">
                <div class="card h-100 border-0 shadow-sm rounded-4">
                    <div class="card-body">
                        <span class="admin-nav-icon bg-success-subtle text-success mb-3">
                            <i class="fas fa-users fa-lg"></i>
                        </span>
                        <h5 class="card-title fw-semibold text-dark">Listar Usuários</h5>
                        <p class="card-text text-muted small mb-3">
                            Ver, editar, ativar, bloquear e excluir usuários.
                        </p>
                        <?php if ($totalUsuarios !== null): ?>
                        <span class="fw-semibold small text-success">
                            <?= number_format($usuariosAtivos, 0, ',', '.') ?> ativo(s) de
                            <?= number_format($totalUsuarios, 0, ',', '.') ?>
                            <i class="fas fa-arrow-right ms-1"></i></span>
                        <?php else: ?>
                        <span class="fw-semibold small text-success">Acessar
                            <i class="fas fa-arrow-right ms-1"></i></span>
                        <?php endif; ?>
                    </div>
                </div>
            </a>
        </div>

        <!-- AUDITORIA -->
        <div class="col-12 col-sm-6 col-lg-3">
            <a href="?page=admin_auditoria" class="text-decoration-none d-block h-100 admin-nav-link"
                aria-label="Relatório de auditoria">
                <div class="card h-100 border-0 shadow-sm rounded-4">
                    <div class="card-body">
                        <span class="admin-nav-icon bg-info-subtle text-info-emphasis mb-3">
                            <i class="fas fa-clipboard-list fa-lg"></i>
                        </span>
                        <h5 class="card-title fw-semibold text-dark">Auditoria</h5>
                        <p class="card-text text-muted small mb-3">
                            Relatório de ações registradas no sistema.
                        </p>
                        <?php if ($auditoriaUltimos30Dias !== null): ?>
                        <span class="fw-semibold small text-info-emphasis">
                            <?= number_format($auditoriaUltimos30Dias, 0, ',', '.') ?> registro(s) em 30 dias
                            <i class="fas fa-arrow-right ms-1"></i></span>
                        <?php else: ?>
                        <span class="fw-semibold small text-info-emphasis">Acessar
                            <i class="fas fa-arrow-right ms-1"></i></span>
                        <?php endif; ?>
                    </div>
                </div>
            </a>
        </div>

        <!-- BLOQUEIOS DE LOGIN -->
        <div class="col-12 col-sm-6 col-lg-3">
            <a href="?page=admin_login_locks" class="text-decoration-none d-block h-100 admin-nav-link"
                aria-label="Bloqueios de login">
                <div class="card h-100 border-0 shadow-sm rounded-4">
                    <div class="card-body">
                        <span class="admin-nav-icon bg-danger-subtle text-danger mb-3">
                            <i class="fas fa-shield-halved fa-lg"></i>
                        </span>
                        <h5 class="card-title fw-semibold text-dark">Bloqueios de Login</h5>
                        <p class="card-text text-muted small mb-3">
                            Desbloquear tentativas de acesso bloqueadas por excesso de erros.
                        </p>
                        <?php if ($bloqueiosAtivos !== null): ?>
                        <span class="fw-semibold small text-danger">
                            <?= number_format($bloqueiosAtivos, 0, ',', '.') ?> bloqueio(s) ativo(s)
                            <i class="fas fa-arrow-right ms-1"></i></span>
                        <?php else: ?>
                        <span class="fw-semibold small text-danger">Acessar
                            <i class="fas fa-arrow-right ms-1"></i></span>
                        <?php endif; ?>
                    </div>
                </div>
            </a>
        </div>

    </div>

    <!-- FORMULARIO DE CADASTRO -->
    <div class="row g-3 align-items-stretch">

        <div class="col-12 col-lg-8">
            <section id="cadastrar-usuario" class="card h-100 border-0 shadow-sm rounded-4 admin-form-card">
                <div class="card-header bg-white border-0 pt-4 pb-0">
                    <h3 class="fw-bold mb-1 h4"><i class="fas fa-user-plus me-2 text-primary"></i>Cadastrar Usuário</h3>
                    <p class="text-muted small mb-0">Preencha os dados do novo acesso</p>
                </div>
                <div class="card-body p-4 p-md-5 pt-3">

                    <form action="?page=cadastroUsuario" method="post">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">

                        <div class="row g-3">
                            <div class="col-12">
                                <div class="form-floating">
                                    <input type="text" id="text_nome" name="text_nome" class="form-control" placeholder="Nome" required>
                                    <label for="text_nome">Nome</label>
                                </div>
                            </div>

                            <div class="col-12 col-md-6">
                                <div class="form-floating">
                                    <input type="text" id="text_usuario" name="text_usuario" class="form-control" placeholder="Usuário" required>
                                    <label for="text_usuario">Usuário</label>
                                </div>
                            </div>

                            <div class="col-12 col-md-6">
                                <div class="form-floating">
                                    <select id="text_nivel_acesso" name="text_nivel_acesso" class="form-select" required>
                                        <option value="user">Usuário</option>
                                        <option value="supervisor">Supervisor</option>
                                        <option value="admin">Administrador</option>
                                    </select>
                                    <label for="text_nivel_acesso">Nível de Acesso</label>
                                </div>
                            </div>
                        </div>

                        <div class="alert alert-info small mt-3 mb-4">
                            <i class="fas fa-key me-1"></i>
                            Uma senha temporária será gerada automaticamente e exibida uma única vez
                            após o cadastro. Repasse-a ao usuário por canal seguro.
                        </div>

                        <button type="submit" name="submit"
                            class="btn btn-primary w-100 w-md-auto py-2 px-5 fw-semibold shadow-sm">
                            <i class="fas fa-user-plus me-1"></i> Cadastrar
                        </button>

                    </form>

                </div>
            </section>
        </div>

        <!-- AJUDA / LOGO -->
        <div class="col-12 col-lg-4">
            <div class="card h-100 border-0 shadow-sm rounded-4">
                <div class="card-body p-4 d-flex flex-column">
                    <h5 class="fw-semibold mb-3"><i class="fas fa-circle-info me-2 text-primary"></i>Como funciona</h5>
                    <ol class="text-muted small mb-4 ps-3">
                        <li class="mb-2">Preencha nome, usuário e nível de acesso e clique em <strong class="text-dark">Cadastrar</strong>.</li>
                        <li class="mb-2">Uma <strong class="text-dark">senha temporária</strong> é gerada e exibida uma única vez, só para este administrador.</li>
                        <li>Repasse a senha ao usuário por canal seguro; ele será obrigado a trocá-la no primeiro acesso.</li>
                    </ol>
                    <div class="text-center mt-auto">
                        <img src="<?= htmlspecialchars($GLOBALS['APP_BASE_PATH'] ?? '', ENT_QUOTES, 'UTF-8') ?>/imagens/logo_sts.png" alt="Sistema de Gerenciamento e Controle de Visitantes" class="img-fluid admin-logo-side">
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

<?php if (!empty($_SESSION['senha_temporaria_nova'])): ?>
<?php
    $senhaTemporariaModal = (string) $_SESSION['senha_temporaria_nova'];
    $novoUsuarioLogin = (string) ($_SESSION['novo_usuario_login'] ?? '');
    unset($_SESSION['senha_temporaria_nova'], $_SESSION['novo_usuario_login']);
?>
<div class="modal fade" id="tempPasswordModal" tabindex="-1" aria-labelledby="tempPasswordModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning">
                <h5 class="modal-title" id="tempPasswordModalLabel">Senha temporária gerada</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">
                    Usuário <strong><?= htmlspecialchars($novoUsuarioLogin, ENT_QUOTES, 'UTF-8') ?></strong> cadastrado.
                    <strong>Exibição única:</strong> copie e repasse agora ao usuário.
                </p>
                <input type="text" class="form-control" id="tempPasswordValue"
                    value="<?= htmlspecialchars($senhaTemporariaModal, ENT_QUOTES, 'UTF-8') ?>" readonly>
                <p class="text-muted small mt-2 mb-0">
                    O usuário será obrigado a trocar esta senha no primeiro acesso.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>
<script nonce="<?= htmlspecialchars($GLOBALS['CSP_NONCE'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
document.addEventListener('DOMContentLoaded', function() {
    const modalEl = document.getElementById('tempPasswordModal');
    if (!modalEl || typeof bootstrap === 'undefined') return;

    const modal = new bootstrap.Modal(modalEl, { backdrop: 'static', keyboard: false });
    modal.show();

    const input = document.getElementById('tempPasswordValue');
    if (input) {
        input.addEventListener('focus', () => input.select());
        input.focus();
        input.select();
    }

    modalEl.addEventListener('hidden.bs.modal', function() {
        const input = document.getElementById('tempPasswordValue');
        if (input) input.value = '';
        modalEl.remove();
    }, { once: true });
});
</script>
<?php endif;
