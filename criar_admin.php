<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

// Segurança: permite criar administrador apenas se NÃO houver nenhum admin cadastrado
// OU se o usuário já estiver autenticado como administrador.
$adminCount = 0;
try {
    $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) = 'admin'")->fetchColumn();
} catch (PDOException $e) {
    error_log('SGTI Setup check error: ' . $e->getMessage());
}

$isLoggedAdmin = isset($_SESSION['user_id']) && strtolower((string)($_SESSION['user_nivel'] ?? '')) === 'admin';

if ($adminCount > 0 && !$isLoggedAdmin) {
    http_response_code(403);
    sgti_render_head('Acesso Restrito');
    ?>
    <div class="sgti-login-page">
        <div class="card p-4" style="max-width: 460px; width: 100%;">
            <div class="text-center">
                <i class="bi bi-shield-lock fs-2 text-danger"></i>
                <h5 class="mt-2 fw-bold">Setup Desabilitado</h5>
                <p class="text-muted small mb-3">
                    Já existe um administrador cadastrado neste ambiente. Para gerenciar contas, autentique-se como administrador e utilize o módulo <strong>Usuários e Acessos</strong>.
                </p>
                <a href="login.php" class="btn btn-primary btn-sm">Ir para o Login</a>
            </div>
        </div>
    </div>
    <script src="assets/js/sgti-core.js?v=2.1.0"></script>
    </body></html>
    <?php
    exit;
}

$sucesso = '';
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sgti_verify_csrf()) {
        $erro = 'Token de segurança inválido. Recarregue a página e tente novamente.';
    } else {
        $usuario = sgti_post_str('username');
        $senha = (string)($_POST['password'] ?? '');
        $confirmar = (string)($_POST['password_confirm'] ?? '');

        if ($usuario === '' || strlen($usuario) < 3) {
            $erro = 'Informe um nome de usuário com pelo menos 3 caracteres.';
        } elseif (strlen($senha) < 8) {
            $erro = 'A senha do administrador deve ter no mínimo 8 caracteres.';
        } elseif ($senha !== $confirmar) {
            $erro = 'As senhas informadas não conferem.';
        } else {
            try {
                sgti_ensure_schema($pdo, 'users');
                $hash = password_hash($senha, PASSWORD_DEFAULT);

                $check = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
                $check->execute([$usuario]);
                $existingId = $check->fetchColumn();

                if ($existingId) {
                    $stmt = $pdo->prepare("UPDATE users SET password_hash = ?, role = 'admin' WHERE id = ?");
                    $stmt->execute([$hash, (int)$existingId]);
                    $sucesso = "Credenciais do administrador '{$usuario}' atualizadas com sucesso.";
                } else {
                    $targetTenant = $isLoggedAdmin ? max(1, (int)($_SESSION['tenant_id'] ?? 1)) : 1;
                    $stmt = $pdo->prepare("INSERT INTO users (tenant_id, username, password_hash, role, setor_origem, local_origem) VALUES (?, ?, ?, 'admin', 'TI', 'Matriz')");
                    $stmt->execute([$targetTenant, $usuario, $hash]);
                    $sucesso = "Administrador '{$usuario}' criado com sucesso.";
                }
            } catch (PDOException $e) {
                error_log('SGTI Admin Setup error: ' . $e->getMessage());
                $erro = 'Não foi possível salvar o administrador. Verifique a estrutura do banco de dados.';
            }
        }
    }
}

sgti_render_head('Setup de Administrador');
?>
<div class="sgti-login-page">
    <div class="card" style="max-width: 460px; width: 100%; border-top: 4px solid #0F2F4B;">
        <div class="p-2 text-center" style="background: #ECEBEB; border-bottom: 1px solid var(--sgti-border);">
            <img src="assets/img/teclevel-header.png?v=2.1.0" alt="Tech Level" style="max-height: 44px; max-width: 160px; width: auto;">
        </div>
        <div class="card-header">
            <span><i class="bi bi-shield-check me-1"></i> Configuração Inicial — Administrador</span>
        </div>
        <div class="card-body p-4">
            <?php if ($sucesso !== ''): ?>
                <div class="alert alert-success"><?= sgti_e($sucesso) ?></div>
                <a href="login.php" class="btn btn-primary w-100">Ir para o Login</a>
            <?php else: ?>
                <?php if ($erro !== ''): ?>
                    <div class="alert alert-danger"><?= sgti_e($erro) ?></div>
                <?php endif; ?>
                <p class="text-muted small mb-3">
                    Cadastre ou atualize uma conta de administrador com senha forte (mínimo 8 caracteres).
                </p>
                <form method="POST">
                    <?= sgti_csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label">Nome de Usuário</label>
                        <input type="text" name="username" class="form-control" required minlength="3" placeholder="Ex.: admin.ti">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Senha</label>
                        <input type="password" name="password" class="form-control" required minlength="8" placeholder="Mínimo 8 caracteres">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Confirmar Senha</label>
                        <input type="password" name="password_confirm" class="form-control" required minlength="8">
                    </div>
                    <div class="d-flex gap-2">
                        <a href="login.php" class="btn btn-outline-secondary w-50">Voltar</a>
                        <button type="submit" class="btn btn-primary w-50">Salvar Admin</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="assets/js/sgti-core.js?v=2.1.0"></script>
</body>
</html>
