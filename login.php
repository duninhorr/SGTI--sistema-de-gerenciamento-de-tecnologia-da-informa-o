<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$error_message = '';
$username = '';

if (isset($_SESSION['user_id'])) {
    if (($_SESSION['user_nivel'] ?? 'usuario') === 'usuario') {
        header('Location: chamados.php');
    } else {
        header('Location: index.php');
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lockSec = sgti_login_remaining_lock_seconds();
    if ($lockSec > 0) {
        $error_message = "Muitas tentativas inválidas. Aguarde {$lockSec} segundos antes de tentar novamente.";
    } elseif (!sgti_verify_csrf()) {
        $error_message = 'Sessão expirada. Atualize a página e tente novamente.';
    } else {
        $username = sgti_post_str('username');
        $password = (string)($_POST['password'] ?? '');

        if ($username === '' || trim($password) === '') {
            $error_message = 'Por favor, preencha o usuário e a senha.';
        } else {
            try {
                sgti_ensure_schema($pdo, 'users');

                $stmt = $pdo->prepare("
                    SELECT u.id, u.tenant_id, u.password_hash, u.username, u.role, u.setor_origem, u.local_origem, u.permissoes,
                           COALESCE(t.nome, 'Tech Level') AS tenant_nome,
                           COALESCE(t.ativo, 1) AS tenant_ativo
                    FROM users u
                    LEFT JOIN tenants t ON t.id = u.tenant_id
                    WHERE u.username = ?
                    LIMIT 1
                ");
                $stmt->execute([$username]);
                $user = $stmt->fetch();

                if ($user && password_verify($password, (string)$user['password_hash'])) {
                    if ((int)$user['tenant_ativo'] !== 1) {
                        $error_message = 'A organização vinculada a esta conta está temporariamente inativa.';
                    } else {
                        sgti_login_clear_failures();
                        session_regenerate_id(true);
                        $nivel_usuario = strtolower(trim((string)$user['role']));

                        $_SESSION['user_id']         = (int)$user['id'];
                        $_SESSION['tenant_id']       = max(1, (int)$user['tenant_id']);
                        $_SESSION['tenant_nome']     = (string)$user['tenant_nome'];
                        $_SESSION['user_name']       = (string)$user['username'];
                        $_SESSION['user_nivel']      = $nivel_usuario;
                        $_SESSION['user_setor']      = (string)($user['setor_origem'] ?: 'Geral');
                        $_SESSION['user_local']      = (string)($user['local_origem'] ?: 'Matriz');
                        $_SESSION['user_permissoes'] = (string)($user['permissoes'] ?? '[]');
                        $_SESSION['sgti_csrf_token'] = bin2hex(random_bytes(32));

                        if ($nivel_usuario === 'usuario') {
                            header('Location: chamados.php');
                        } else {
                            header('Location: index.php');
                        }
                        exit;
                    }
                } else {
                    sgti_login_record_failure();
                    $error_message = 'Usuário ou senha inválidos.';
                }
            } catch (PDOException $e) {
                error_log('Erro de Autenticação SGTI: ' . $e->getMessage());
                $error_message = 'Erro interno no sistema. Tente novamente mais tarde.';
            }
        }
    }
}

sgti_render_head('Acesso ao Sistema');
?>
<div class="sgti-login-page">
    <div class="sgti-login-box row g-0">
        <!-- Cabeçalho compacto apenas para celular -->
        <div class="col-12 d-md-none px-3 py-2 d-flex align-items-center justify-content-between" style="background: #ECEBEB; border-bottom: 1px solid var(--sgti-border);">
            <img src="assets/img/teclevel-header.png?v=2.1.0" alt="Tech Level" class="sgti-login-logo-mobile">
            <span class="badge font-mono-erp" style="background: #0F2F4B; color: #ECEBEB;">SGTI v2.0</span>
        </div>

        <!-- Painel Institucional Tech Level (Desktop / Tablet, compacto e equilibrado) -->
        <div class="col-md-5 d-none d-md-flex sgti-login-banner">
            <div>
                <div class="d-flex align-items-center justify-content-between mb-3 pb-2" style="border-bottom: 1px solid #D3D8DD;">
                    <span class="badge font-mono-erp" style="background: #0F2F4B; color: #ECEBEB;">SGTI &bull; v2.0</span>
                    <small class="fw-semibold text-uppercase" style="color: #41779B; font-size: 0.68rem; letter-spacing: 0.05em;">ERP TI</small>
                </div>

                <div class="text-center py-2">
                    <img src="assets/img/teclevel-full.png?v=2.1.0"
                         alt="Tech Level — Treinamentos e Consultoria Empresarial"
                         class="sgti-login-logo-full">
                </div>

                <ul class="sgti-login-checklist">
                    <li><i class="bi bi-check2-circle" style="color: #41779B;"></i><span>Central de Chamados e SLA</span></li>
                    <li><i class="bi bi-check2-circle" style="color: #41779B;"></i><span>Estoque, Curva ABC e CapEx</span></li>
                    <li><i class="bi bi-check2-circle" style="color: #41779B;"></i><span>Ativos Físicos e Patrimônio TI</span></li>
                </ul>
            </div>

            <div class="sgti-login-meta-strip d-flex justify-content-between align-items-center">
                <span><i class="bi bi-shield-lock me-1"></i> Ambiente Isolado</span>
                <span>&copy; <?= date('Y') ?> Tech Level</span>
            </div>
        </div>

        <!-- Formulário de Autenticação -->
        <div class="col-12 col-md-7 p-4 d-flex flex-column justify-content-center">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2" style="border-bottom: 1px solid var(--sgti-border);">
                <div>
                    <h1 class="h5 fw-bold m-0">Identificação do Usuário</h1>
                    <small class="text-muted">Acesse sua conta corporativa Tech Level</small>
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="SGTI.toggleTheme()" title="Alternar tema">
                    <i class="bi bi-moon" id="themeIcon"></i>
                </button>
            </div>

            <?php if ($error_message !== ''): ?>
                <div class="alert alert-danger d-flex align-items-center gap-2 py-2 mb-3" role="alert">
                    <i class="bi bi-exclamation-triangle-fill flex-shrink-0"></i>
                    <span><?= sgti_e($error_message) ?></span>
                </div>
            <?php endif; ?>

            <form action="login.php" method="POST" autocomplete="on">
                <?= sgti_csrf_field() ?>

                <div class="mb-3">
                    <label for="username" class="form-label">Usuário</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input type="text" name="username" id="username" class="form-control" required autofocus
                               placeholder="Digite seu usuário" value="<?= sgti_e($username) ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Senha</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-lock"></i></span>
                        <input type="password" name="password" id="password" class="form-control" required
                               placeholder="Digite sua senha">
                        <button type="button" class="btn btn-outline-secondary" id="togglePassBtn" title="Mostrar ou ocultar senha">
                            <i class="bi bi-eye" id="togglePassIcon"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary w-100 py-2 mt-1">
                    <i class="bi bi-box-arrow-in-right me-1"></i> Entrar no Sistema
                </button>
            </form>

            <div class="mt-3 pt-3 text-center text-muted" style="border-top: 1px solid var(--sgti-border); font-size: 0.76rem;">
                <i class="bi bi-info-circle me-1"></i>
                Dúvidas de acesso ou redefinição de senha? Contate o Administrador de TI.
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/sgti-core.js?v=2.1.0"></script>
<script>
document.getElementById('togglePassBtn')?.addEventListener('click', function () {
    const input = document.getElementById('password');
    const icon = document.getElementById('togglePassIcon');
    if (!input || !icon) return;
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
});
</script>
</body>
</html>
