<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('usuarios.php', ['admin', 'tecnico']);
$tenant_id      = $user['tenant_id'];
$user_id        = $user['id'];
$user_nivel     = $user['nivel'];
$isAdmin        = ($user_nivel === 'admin');
$isMasterAdmin  = $user['is_master_admin'];
$permissoesUsuarioLogado = $user['permissoes'];

// Garante colunas permissoes e local_origem no máximo uma vez por sessão
sgti_ensure_schema($pdo, 'users');

$mensagem = '';
$erro = '';

$allowedRoles = ['usuario', 'gerente', 'tecnico', 'admin'];

$modulosSistema = [
    'index.php'                  => ['nome' => 'Visão Geral',                'icone' => 'bi-speedometer2'],
    'chamados.php'               => ['nome' => 'Chamados',                   'icone' => 'bi-headset'],
    'chat.php'                   => ['nome' => 'Chat Interno',               'icone' => 'bi-chat-square-text'],
    'investimentos.php'          => ['nome' => 'CapEx & Materiais',          'icone' => 'bi-cash-stack'],
    'estoque.php'                => ['nome' => 'Estoque',                    'icone' => 'bi-box-seam'],
    'abc.php'                    => ['nome' => 'Análise ABC',                'icone' => 'bi-bar-chart-steps'],
    'categorias.php'             => ['nome' => 'Categorias',                 'icone' => 'bi-tags'],
    'lista.php'                  => ['nome' => 'Base de Manutenções',        'icone' => 'bi-table'],
    'usuarios.php'               => ['nome' => 'Usuários e Acessos',         'icone' => 'bi-people'],
    'configuracoes.php'          => ['nome' => 'Configurações & Grupos',     'icone' => 'bi-sliders'],
    'setores.php'                => ['nome' => 'Setores',                    'icone' => 'bi-building'],
    'ativos_fisicos.php'         => ['nome' => 'Ativos Físicos',             'icone' => 'bi-pc-display-horizontal'],
    'mapeamento_patrimonial.php' => ['nome' => 'Mapeamento Patrimonial',     'icone' => 'bi-diagram-3'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido.';
    } else {
        $acao = sgti_post_str('acao');

        // 0. CRIAR NOVA EMPRESA / TENANT (Exclusivo Admin Master - Tenant #1)
        if ($acao === 'criar_tenant' && $isMasterAdmin) {
            $nomeTenant   = sgti_post_str('tenant_nome');
            $adminUser    = sgti_post_str('tenant_admin_user');
            $adminPass    = (string)($_POST['tenant_admin_pass'] ?? '');

            if ($nomeTenant === '' || strlen($adminUser) < 3 || strlen($adminPass) < 8) {
                $erro = 'Informe o nome da empresa, um usuário admin (mín. 3 caracteres) e senha forte (mín. 8 caracteres).';
            } else {
                try {
                    $pdo->beginTransaction();
                    $slug = sgti_slugify($nomeTenant);
                    $stmtT = $pdo->prepare("INSERT INTO tenants (nome, slug, ativo) VALUES (?, ?, 1)");
                    $stmtT->execute([$nomeTenant, $slug]);
                    $newTenantId = (int)$pdo->lastInsertId();

                    $allMods = json_encode(array_keys($modulosSistema), JSON_UNESCAPED_UNICODE);
                    $hash = password_hash($adminPass, PASSWORD_DEFAULT);
                    $pdo->prepare("INSERT INTO users (tenant_id, username, password_hash, role, setor_origem, local_origem, permissoes) VALUES (?, ?, ?, 'admin', 'TI', 'Matriz', ?)")
                        ->execute([$newTenantId, $adminUser, $hash, $allMods]);

                    $pdo->prepare("INSERT IGNORE INTO setores (tenant_id, nome) VALUES (?, 'TI'), (?, 'Administrativo'), (?, 'Financeiro')")
                        ->execute([$newTenantId, $newTenantId, $newTenantId]);

                    $pdo->commit();
                    $mensagem = "Organização '{$nomeTenant}' criada com isolamento multi-tenant e administrador '{$adminUser}' provisionado!";
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI criar_tenant error: ' . $e->getMessage());
                    $erro = 'Não foi possível criar a organização (nome/slug ou login do administrador já existem).';
                }
            }
        }

        // 0.1 ATIVAR / DESATIVAR TENANT (Exclusivo Admin Master, impede desativar Tenant #1)
        if ($acao === 'alternar_tenant' && $isMasterAdmin) {
            $tId = sgti_post_int('target_tenant_id') ?? 0;
            if ($tId > 1) {
                $pdo->prepare("UPDATE tenants SET ativo = IF(ativo = 1, 0, 1) WHERE id = ?")->execute([$tId]);
                $mensagem = 'Status da organização atualizado!';
            }
        }

        // 1. SALVAR / EDITAR USUÁRIO (Isolado ao Tenant atual + proteção contra escalação de privilégios)
        if ($acao === 'salvar_usuario') {
            $id_user  = sgti_post_int('id_user');
            $username = sgti_post_str('username');
            $role     = strtolower(sgti_post_str('role'));
            $setor    = sgti_post_str('setor_origem');
            $local    = sgti_post_str('local_origem', 'Matriz') ?: 'Matriz';
            $pass     = (string)($_POST['password'] ?? '');

            $permRaw = isset($_POST['permissoes']) && is_array($_POST['permissoes']) ? $_POST['permissoes'] : [];
            $permFiltradas = array_values(array_intersect($permRaw, array_keys($modulosSistema)));
            $permissoesJson = json_encode($permFiltradas, JSON_UNESCAPED_UNICODE);

            if ($username === '' || !in_array($role, $allowedRoles, true)) {
                $erro = 'Preencha corretamente o nome de usuário e o nível de acesso.';
            } elseif (!$isAdmin && $role === 'admin') {
                $erro = 'Apenas administradores podem criar ou promover contas para o nível Administrador.';
            } else {
                try {
                    if ($id_user && $id_user > 0) {
                        $stmtTarget = $pdo->prepare("SELECT role FROM users WHERE id = ? AND tenant_id = ? LIMIT 1");
                        $stmtTarget->execute([$id_user, $tenant_id]);
                        $targetRoleRaw = $stmtTarget->fetchColumn();

                        if ($targetRoleRaw === false) {
                            $erro = 'Usuário não encontrado nesta organização.';
                        } elseif (!$isAdmin && strtolower((string)$targetRoleRaw) === 'admin') {
                            $erro = 'Você não tem permissão para alterar uma conta de Administrador.';
                        } else {
                            if ($pass !== '') {
                                $hash = password_hash($pass, PASSWORD_DEFAULT);
                                $stmt = $pdo->prepare("UPDATE users SET username = ?, role = ?, setor_origem = ?, local_origem = ?, password_hash = ?, permissoes = ? WHERE id = ? AND tenant_id = ?");
                                $stmt->execute([$username, $role, $setor, $local, $hash, $permissoesJson, $id_user, $tenant_id]);
                            } else {
                                $stmt = $pdo->prepare("UPDATE users SET username = ?, role = ?, setor_origem = ?, local_origem = ?, permissoes = ? WHERE id = ? AND tenant_id = ?");
                                $stmt->execute([$username, $role, $setor, $local, $permissoesJson, $id_user, $tenant_id]);
                            }

                            if ($id_user === $user_id) {
                                $_SESSION['user_name']       = $username;
                                $_SESSION['user_nivel']      = $role;
                                $_SESSION['user_setor']      = $setor ?: 'Geral';
                                $_SESSION['user_local']      = $local;
                                $_SESSION['user_permissoes'] = $permissoesJson;
                                $permissoesUsuarioLogado     = $permFiltradas;
                            }
                            $mensagem = 'Usuário atualizado com sucesso!';
                        }
                    } else {
                        if (strlen($pass) < 6) {
                            $erro = 'Informe uma senha com pelo menos 6 caracteres para o novo usuário.';
                        } else {
                            $hash = password_hash($pass, PASSWORD_DEFAULT);
                            $stmt = $pdo->prepare("INSERT INTO users (tenant_id, username, password_hash, role, setor_origem, local_origem, permissoes) VALUES (?, ?, ?, ?, ?, ?, ?)");
                            $stmt->execute([$tenant_id, $username, $hash, $role, $setor, $local, $permissoesJson]);
                            $mensagem = 'Novo usuário registrado nesta organização!';
                        }
                    }
                } catch (PDOException $e) {
                    error_log('SGTI usuarios save error: ' . $e->getMessage());
                    $erro = 'Erro ao salvar usuário (verifique se o login já está em uso).';
                }
            }
        }

        // 2. EXCLUIR USUÁRIO (Isolado ao Tenant atual + anti-auto-exclusão + proteção admin)
        if ($acao === 'excluir_usuario') {
            $id_del = sgti_post_int('id_user') ?? 0;
            if ($id_del > 0) {
                if ($id_del === $user_id) {
                    $erro = 'Segurança de Sessão: você não pode excluir a própria conta.';
                } else {
                    try {
                        $stmtTarget = $pdo->prepare("SELECT role FROM users WHERE id = ? AND tenant_id = ? LIMIT 1");
                        $stmtTarget->execute([$id_del, $tenant_id]);
                        $targetRoleRaw = $stmtTarget->fetchColumn();

                        if ($targetRoleRaw === false) {
                            $erro = 'Usuário não pertence à sua organização.';
                        } elseif (!$isAdmin && strtolower((string)$targetRoleRaw) === 'admin') {
                            $erro = 'Apenas administradores podem remover contas de Administrador.';
                        } else {
                            $pdo->prepare("DELETE FROM users WHERE id = ? AND tenant_id = ?")->execute([$id_del, $tenant_id]);
                            $mensagem = 'Usuário removido com sucesso!';
                        }
                    } catch (PDOException $e) {
                        error_log('SGTI usuarios delete error: ' . $e->getMessage());
                        $erro = 'Erro ao excluir usuário.';
                    }
                }
            }
        }
    }
}

$stmtU = $pdo->prepare("SELECT id, username, role, setor_origem, local_origem, permissoes, avatar_path FROM users WHERE tenant_id = ? ORDER BY username ASC");
$stmtU->execute([$tenant_id]);
$listaUsuarios = $stmtU->fetchAll();

$stmtS = $pdo->prepare("SELECT id, nome FROM setores WHERE tenant_id = ? ORDER BY nome ASC");
$stmtS->execute([$tenant_id]);
$listaSetores = $stmtS->fetchAll();

$listaTenants = $isMasterAdmin
    ? $pdo->query("SELECT t.id, t.nome, t.slug, t.ativo, t.created_at, (SELECT COUNT(*) FROM users u WHERE u.tenant_id = t.id) AS total_users FROM tenants t ORDER BY t.id ASC")->fetchAll()
    : [];

$extraCss = '
.permissions-box {
    background: var(--sgti-surface-alt);
    border: 1px solid var(--sgti-border);
    border-radius: 4px;
    padding: 12px;
    max-height: 210px;
    overflow-y: auto;
}
';

sgti_render_head('Usuários e Acessos', ['datatables' => true, 'extra_css' => $extraCss]);
sgti_render_sidebar('usuarios.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Controle de Usuários e Permissões', $user, 'Administração');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Gestão de Usuários e Acessos</h1>
        <p class="sgti-page-subtitle">Perfis operacionais, vinculação de setores e permissões granulares por módulo</p>
    </div>
    <button type="button" class="btn btn-primary" onclick="prepararNovo()" data-bs-toggle="modal" data-bs-target="#modalUsuario">
        <i class="bi bi-person-plus me-1"></i> Novo Usuário
    </button>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header"><span><i class="bi bi-people me-1"></i> Contas Cadastradas (<?= count($listaUsuarios) ?>)</span></div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="15">
                <thead>
                    <tr>
                        <th>Login / Usuário</th>
                        <th>Nível</th>
                        <th>Setor / Unidade</th>
                        <th>Módulos Habilitados</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($listaUsuarios)): ?>
                        <tr><td colspan="5" class="text-center py-4 text-muted">Nenhum usuário cadastrado.</td></tr>
                    <?php else: ?>
                        <?php
                        $roleBadge = [
                            'admin'   => 'badge-soft-danger',
                            'tecnico' => 'badge-soft-success',
                            'gerente' => 'badge-soft-warning',
                            'usuario' => 'badge-soft-primary',
                        ];
                        foreach ($listaUsuarios as $u):
                            $roleLow = strtolower((string)$u['role']);
                            $permUser = json_decode((string)($u['permissoes'] ?? '[]'), true);
                            $qtdModulos = is_array($permUser) ? count($permUser) : 0;
                            $bloqueadoParaTecnico = (!$isAdmin && $roleLow === 'admin');
                        ?>
                        <tr>
                            <td class="fw-semibold">
                                <div class="d-flex align-items-center gap-2">
                                    <?php if (!empty($u['avatar_path'])): ?>
                                        <img src="<?= sgti_e($u['avatar_path']) ?>" alt="" style="width:28px;height:28px;border-radius:50%;object-fit:cover;border:1px solid var(--sgti-border);flex-shrink:0;">
                                    <?php else: ?>
                                        <span class="d-inline-flex align-items-center justify-content-center fw-bold" style="width:28px;height:28px;border-radius:50%;background:var(--sgti-primary-soft);color:var(--sgti-primary);font-size:0.72rem;border:1px solid var(--sgti-border);flex-shrink:0;">
                                            <?= sgti_e(strtoupper(mb_substr((string)$u['username'], 0, 2))) ?>
                                        </span>
                                    <?php endif; ?>
                                    <span><?= sgti_e($u['username']) ?></span>
                                </div>
                            </td>
                            <td><span class="badge <?= $roleBadge[$roleLow] ?? 'badge-soft-neutral' ?>"><?= sgti_e(strtoupper($roleLow)) ?></span></td>
                            <td class="text-muted">
                                <?= sgti_e($u['setor_origem'] ?: 'Não definido') ?>
                                <small class="d-block"><?= sgti_e($u['local_origem'] ?: 'Matriz') ?></small>
                            </td>
                            <td>
                                <?php if ($roleLow === 'admin'): ?>
                                    <span class="badge badge-soft-danger"><i class="bi bi-shield-lock me-1"></i> Acesso Total</span>
                                <?php else: ?>
                                    <span class="badge badge-soft-neutral"><i class="bi bi-check2-square me-1"></i> <?= $qtdModulos ?> módulo(s)</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if (!$bloqueadoParaTecnico): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary btn-edit-user"
                                            data-user="<?= sgti_e(sgti_json($u)) ?>"
                                            data-bs-toggle="modal" data-bs-target="#modalUsuario" title="Editar">
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                    <?php if ((int)$u['id'] !== $user_id): ?>
                                        <form method="POST" class="d-inline" data-confirm="Tem certeza que deseja excluir este usuário?">
                                            <?= sgti_csrf_field() ?>
                                            <input type="hidden" name="acao" value="excluir_usuario">
                                            <input type="hidden" name="id_user" value="<?= (int)$u['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash3"></i></button>
                                        </form>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted small"><i class="bi bi-lock"></i> Protegido</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($isMasterAdmin): ?>
<!-- PAINEL MULTI-TENANT (Exclusivo Administrador Master — Tenant #1) -->
<div class="card mt-3">
    <div class="card-header">
        <span><i class="bi bi-building-lock me-1"></i> Organizações Isoladas / Multi-Tenant (<?= count($listaTenants) ?>)</span>
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalNovoTenant">
            <i class="bi bi-plus-lg me-1"></i> Nova Organização
        </button>
    </div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Organização</th>
                        <th>Identificador (Slug)</th>
                        <th class="text-center">Usuários</th>
                        <th>Status</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($listaTenants as $t): ?>
                    <tr>
                        <td class="font-mono-erp">#<?= (int)$t['id'] ?></td>
                        <td class="fw-semibold"><?= sgti_e($t['nome']) ?></td>
                        <td class="font-mono-erp text-muted"><?= sgti_e($t['slug']) ?></td>
                        <td class="text-center font-mono-erp"><?= (int)$t['total_users'] ?></td>
                        <td>
                            <span class="badge <?= (int)$t['ativo'] === 1 ? 'badge-soft-success' : 'badge-soft-danger' ?>">
                                <?= (int)$t['ativo'] === 1 ? 'Ativa' : 'Suspensa' ?>
                            </span>
                        </td>
                        <td class="text-end">
                            <?php if ((int)$t['id'] > 1): ?>
                                <form method="POST" class="d-inline" data-confirm="Alterar o status de acesso desta organização?">
                                    <?= sgti_csrf_field() ?>
                                    <input type="hidden" name="acao" value="alternar_tenant">
                                    <input type="hidden" name="target_tenant_id" value="<?= (int)$t['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">
                                        <?= (int)$t['ativo'] === 1 ? 'Suspender' : 'Reativar' ?>
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="text-muted small">Principal</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL NOVA ORGANIZAÇÃO (TENANT) -->
<div class="modal fade" id="modalNovoTenant" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="criar_tenant">
                <div class="modal-header">
                    <h5 class="modal-title">Provisionar Nova Organização (Tenant)</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-3">
                        Os dados (chamados, estoque, chat, patrimônio e usuários) desta organização ficarão 100% isolados.
                    </p>
                    <div class="mb-3">
                        <label class="form-label">Nome da Empresa / Organização</label>
                        <input type="text" name="tenant_nome" class="form-control" required placeholder="Ex.: Filial Norte Ltda">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Login do Administrador Inicial</label>
                        <input type="text" name="tenant_admin_user" class="form-control" required minlength="3" placeholder="Ex.: admin.norte">
                    </div>
                    <div>
                        <label class="form-label">Senha Inicial (mín. 8 caracteres)</label>
                        <input type="password" name="tenant_admin_pass" class="form-control" required minlength="8">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Criar Organização</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- MODAL CADASTRAR / EDITAR USUÁRIO -->
<div class="modal fade" id="modalUsuario" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="salvar_usuario">
                <input type="hidden" name="id_user" id="id_user">
                <div class="modal-header">
                    <h5 class="modal-title" id="modal_user_titulo">Dados do Usuário</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label">Login / Nome de Usuário</label>
                            <input type="text" name="username" id="user_name" class="form-control" required placeholder="Ex.: nome.sobrenome">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Senha de Acesso</label>
                            <input type="password" name="password" id="user_pass" class="form-control" placeholder="Deixe em branco para manter a atual">
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Nível de Acesso</label>
                            <select name="role" id="user_role" class="form-select" onchange="aplicarPermissoesPadraoPeloNivel()">
                                <option value="usuario">Usuário Comum</option>
                                <option value="tecnico">Técnico TI</option>
                                <option value="gerente">Gerente</option>
                                <?php if ($isAdmin): ?>
                                    <option value="admin">Administrador</option>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Setor de Origem</label>
                            <select name="setor_origem" id="user_setor" class="form-select">
                                <option value="">Selecione...</option>
                                <?php foreach ($listaSetores as $s): ?>
                                    <option value="<?= sgti_e($s['nome']) ?>"><?= sgti_e($s['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Unidade / Local</label>
                            <input type="text" name="local_origem" id="user_local" class="form-control" value="Matriz" placeholder="Ex.: Matriz, Filial 01">
                        </div>
                    </div>

                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label m-0"><i class="bi bi-list-check me-1"></i> Permissões de Acesso aos Módulos</label>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none" onclick="marcarTodos(true)">Marcar Todos</button>
                                <span class="text-muted">|</span>
                                <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none text-muted" onclick="marcarTodos(false)">Limpar</button>
                            </div>
                        </div>

                        <div class="permissions-box">
                            <div class="row g-2">
                                <?php foreach ($modulosSistema as $arquivo => $mod): ?>
                                    <div class="col-6 col-md-4">
                                        <div class="form-check">
                                            <input class="form-check-input chk-perm" type="checkbox" name="permissoes[]"
                                                   value="<?= sgti_e($arquivo) ?>" id="perm_<?= sgti_e(str_replace('.', '_', $arquivo)) ?>">
                                            <label class="form-check-label small" for="perm_<?= sgti_e(str_replace('.', '_', $arquivo)) ?>">
                                                <i class="bi <?= sgti_e($mod['icone']) ?> me-1 text-muted"></i><?= sgti_e($mod['nome']) ?>
                                            </label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Usuário &amp; Permissões</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php sgti_render_footer(['datatables' => true]); ?>
<script>
function marcarTodos(status) {
    document.querySelectorAll('.chk-perm').forEach(function (c) { c.checked = status; });
}

function aplicarPermissoesPadraoPeloNivel() {
    const role = document.getElementById('user_role').value;
    marcarTodos(false);
    if (role === 'admin' || role === 'tecnico') {
        marcarTodos(true);
    } else if (role === 'gerente') {
        ['index.php', 'chamados.php', 'chat.php', 'investimentos.php', 'estoque.php', 'abc.php'].forEach(function (p) {
            const el = document.getElementById('perm_' + p.replace('.', '_'));
            if (el) el.checked = true;
        });
    } else {
        ['chamados.php', 'chat.php'].forEach(function (p) {
            const el = document.getElementById('perm_' + p.replace('.', '_'));
            if (el) el.checked = true;
        });
    }
}

function prepararNovo() {
    document.getElementById('modal_user_titulo').textContent = 'Novo Usuário';
    document.getElementById('id_user').value = '';
    document.getElementById('user_name').value = '';
    document.getElementById('user_role').value = 'usuario';
    document.getElementById('user_setor').value = '';
    document.getElementById('user_local').value = 'Matriz';
    document.getElementById('user_pass').value = '';
    document.getElementById('user_pass').required = true;
    aplicarPermissoesPadraoPeloNivel();
}

function editarUsuario(u) {
    document.getElementById('modal_user_titulo').textContent = 'Editar Usuário';
    document.getElementById('id_user').value = u.id || '';
    document.getElementById('user_name').value = u.username || '';
    document.getElementById('user_role').value = (u.role || 'usuario').toLowerCase();
    document.getElementById('user_setor').value = u.setor_origem || '';
    document.getElementById('user_local').value = u.local_origem || 'Matriz';
    document.getElementById('user_pass').value = '';
    document.getElementById('user_pass').required = false;

    marcarTodos(false);
    // Corrige bug: diferencia permissoes === null (legado sem configuração) de [] (intencionalmente vazio)
    if (u.permissoes === null || u.permissoes === undefined || u.permissoes === '') {
        aplicarPermissoesPadraoPeloNivel();
        return;
    }
    try {
        const permissoes = JSON.parse(u.permissoes);
        if (Array.isArray(permissoes)) {
            permissoes.forEach(function (p) {
                const el = document.getElementById('perm_' + String(p).replace('.', '_'));
                if (el) el.checked = true;
            });
        }
    } catch (_e) {}
}

document.addEventListener('click', function (e) {
    const btn = e.target.closest('.btn-edit-user');
    if (!btn) return;
    editarUsuario(JSON.parse(btn.dataset.user || '{}'));
});
</script>
</body>
</html>
