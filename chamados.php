<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('chamados.php');
$tenant_id  = $user['tenant_id'];
$user_id    = $user['id'];
$user_nivel = $user['nivel'];
$user_name  = $user['name'];
$user_setor = $user['setor'];
$user_local = $user['local'];
$permissoesUsuarioLogado = $user['permissoes'];

$allowedStatuses = [
    'Não Iniciado',
    'Em atendimento (atribuído)',
    'Em atendimento (planejado)',
    'Pendente',
    'Solucionado',
    'Concluído',
    'Fechado',
];
$allowedPriorities = ['Baixa', 'Média', 'Alta', 'Urgente'];

/**
 * Verifica isolamento Multi-Tenant + autorização por perfil/setor/propriedade no chamado.
 */
function sgti_can_access_ticket(PDO $pdo, int $ticketId, array $user): bool {
    if ($ticketId <= 0) return false;
    $stmt = $pdo->prepare("SELECT usuario_id, setor FROM chamados WHERE id = ? AND tenant_id = ? LIMIT 1");
    $stmt->execute([$ticketId, $user['tenant_id']]);
    $ticket = $stmt->fetch();
    if (!$ticket) return false;

    if ($user['nivel'] === 'admin' || $user['nivel'] === 'tecnico') return true;
    if ($user['nivel'] === 'gerente') return (string)$ticket['setor'] === $user['setor'];
    return (int)$ticket['usuario_id'] === $user['id'];
}

// --- BUSCA DE TÉCNICOS DO MESMO TENANT ---
$tecnicos = [];
if ($user_nivel === 'admin' || $user_nivel === 'tecnico') {
    try {
        $stmtTec = $pdo->prepare("SELECT username FROM users WHERE tenant_id = ? AND role IN ('admin', 'tecnico') ORDER BY username");
        $stmtTec->execute([$tenant_id]);
        $tecnicos = $stmtTec->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        error_log('SGTI Tecnicos fetch error: ' . $e->getMessage());
    }
}

$erro_msg = '';

// --- PROCESSAMENTO DE AÇÕES ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    $acao = sgti_post_str('acao');
    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if (!sgti_verify_csrf($isAjax)) {
        $erro_msg = 'Sessão expirada ou token de segurança inválido. Recarregue a página.';
    } else {
        // 1. Abrir Novo Chamado
        if ($acao === 'abrir_chamado') {
            $categoria    = sgti_post_str('categoria');
            $subcategoria = sgti_post_str('subcategoria', 'Geral') ?: 'Geral';
            $descricao    = sgti_post_str('descricao');
            $prioridade   = sgti_post_str('prioridade', 'Média');
            if (!in_array($prioridade, $allowedPriorities, true)) {
                $prioridade = 'Média';
            }

            if ($categoria !== '' && $descricao !== '') {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare(
                        "INSERT INTO chamados (tenant_id, usuario_id, usuario_nome, setor, local_nome, categoria, subcategoria, descricao, prioridade, status, data_abertura)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Não Iniciado', NOW())"
                    );
                    $stmt->execute([$tenant_id, $user_id, $user_name, $user_setor, $user_local, $categoria, $subcategoria, $descricao, $prioridade]);
                    $id_novo = (int)$pdo->lastInsertId();

                    $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'sistema', 'Chamado aberto no sistema.', NOW())")
                        ->execute([$tenant_id, $id_novo, $user_name]);
                    $pdo->commit();
                    header('Location: chamados.php?msg=sucesso');
                    exit;
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI abrir_chamado error: ' . $e->getMessage());
                    $erro_msg = 'Erro ao abrir chamado.';
                }
            } else {
                $erro_msg = 'Preencha categoria e descrição do chamado.';
            }
        }

        // 2. Editar / Atribuir Chamado (Apenas Admin e Técnico)
        if ($acao === 'editar_chamado' && ($user_nivel === 'admin' || $user_nivel === 'tecnico')) {
            $id           = sgti_post_int('id') ?? 0;
            $novo_status  = sgti_post_str('status');
            $categoria    = sgti_post_str('categoria');
            $subcategoria = sgti_post_str('subcategoria', 'Geral') ?: 'Geral';
            $prioridade   = sgti_post_str('prioridade', 'Média');
            $tecnico      = sgti_post_str('tecnico_atribuido');
            $descricao    = sgti_post_str('descricao');

            if ($id > 0 && in_array($novo_status, $allowedStatuses, true) && in_array($prioridade, $allowedPriorities, true)) {
                try {
                    $pdo->beginTransaction();
                    $antigo = $pdo->prepare("SELECT status FROM chamados WHERE id = ? AND tenant_id = ?");
                    $antigo->execute([$id, $tenant_id]);
                    $status_antigo = $antigo->fetchColumn();

                    if ($status_antigo !== false) {
                        if ($status_antigo !== $novo_status) {
                            $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'sistema', ?, NOW())")
                                ->execute([$tenant_id, $id, $user_name, "Alterou o status para: *{$novo_status}*"]);
                        }

                        $pdo->prepare("UPDATE chamados SET categoria = ?, subcategoria = ?, prioridade = ?, status = ?, tecnico_atribuido = ?, descricao = ? WHERE id = ? AND tenant_id = ?")
                            ->execute([$categoria, $subcategoria, $prioridade, $novo_status, $tecnico, $descricao, $id, $tenant_id]);
                    }
                    $pdo->commit();
                    header('Location: chamados.php?msg=editado');
                    exit;
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI editar_chamado error: ' . $e->getMessage());
                    $erro_msg = 'Erro ao atualizar o chamado.';
                }
            }
        }

        // 3. Excluir Chamado + interações em transação (Apenas Admin e Técnico)
        if ($acao === 'excluir_chamado' && ($user_nivel === 'admin' || $user_nivel === 'tecnico')) {
            $id = sgti_post_int('id') ?? 0;
            if ($id > 0) {
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare("DELETE FROM chamados_interacoes WHERE chamado_id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
                    $pdo->prepare("DELETE FROM chamados WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
                    $pdo->commit();
                    header('Location: chamados.php?msg=excluido');
                    exit;
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI excluir_chamado error: ' . $e->getMessage());
                    $erro_msg = 'Erro ao excluir o chamado.';
                }
            }
        }

        // 4. Mudança rápida de status (Apenas Admin e Técnico, com whitelist estrita)
        if ($acao === 'mudar_status_direto' && ($user_nivel === 'admin' || $user_nivel === 'tecnico')) {
            $id = sgti_post_int('id') ?? 0;
            $status_chave = sgti_post_str('novo_status');

            $mapeamentoStatus = [
                'nao_iniciado' => 'Não Iniciado',
                'atribuido'    => 'Em atendimento (atribuído)',
                'planejado'    => 'Em atendimento (planejado)',
                'pendente'     => 'Pendente',
                'solucionado'  => 'Solucionado',
                'concluido'    => 'Concluído',
                'fechado'      => 'Fechado',
            ];

            if ($id > 0 && isset($mapeamentoStatus[$status_chave])) {
                $novo_status = $mapeamentoStatus[$status_chave];
                try {
                    $pdo->beginTransaction();
                    $chk = $pdo->prepare("SELECT id FROM chamados WHERE id = ? AND tenant_id = ?");
                    $chk->execute([$id, $tenant_id]);
                    if ($chk->fetchColumn()) {
                        $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'sistema', ?, NOW())")
                            ->execute([$tenant_id, $id, $user_name, "Mudou o status de forma rápida para: *{$novo_status}*"]);

                        if ($status_chave === 'atribuido' || $status_chave === 'planejado') {
                            $stmt = $pdo->prepare("UPDATE chamados SET status = ?, tecnico_atribuido = IF(tecnico_atribuido IS NULL OR tecnico_atribuido = '', ?, tecnico_atribuido) WHERE id = ? AND tenant_id = ?");
                            $stmt->execute([$novo_status, $user_name, $id, $tenant_id]);
                        } else {
                            $stmt = $pdo->prepare("UPDATE chamados SET status = ? WHERE id = ? AND tenant_id = ?");
                            $stmt->execute([$novo_status, $id, $tenant_id]);
                        }
                    }
                    $pdo->commit();
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI mudar_status_direto error: ' . $e->getMessage());
                }
            }
            header('Location: chamados.php?msg=editado');
            exit;
        }

        // 5. Enviar mensagem no Chat do chamado (com verificação de acesso anti-IDOR)
        if ($acao === 'enviar_interacao') {
            $id = sgti_post_int('chamado_id') ?? 0;
            $mensagem = sgti_post_str('mensagem');

            if (!sgti_can_access_ticket($pdo, $id, $user)) {
                if ($isAjax) {
                    http_response_code(403);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['erro' => 'Sem permissão para interagir neste chamado.']);
                    exit;
                }
                header('Location: chamados.php');
                exit;
            }

            if ($mensagem !== '') {
                $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'mensagem', ?, NOW())")
                    ->execute([$tenant_id, $id, $user_name, $mensagem]);
            }

            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'sucesso']);
                exit;
            }
            header('Location: chamados.php?open_chat=' . $id);
            exit;
        }
    }
}

// --- BUSCA ASSÍNCRONA DE COMENTÁRIOS (AJAX com controle de acesso anti-IDOR) ---
if (isset($_GET['api_interacoes'])) {
    header('Content-Type: application/json; charset=utf-8');
    $id = (int)$_GET['api_interacoes'];
    if (!sgti_can_access_ticket($pdo, $id, $user)) {
        http_response_code(403);
        echo json_encode(['erro' => 'Acesso negado a este chamado.']);
        exit;
    }
    $stmt = $pdo->prepare("SELECT id, chamado_id, usuario_nome, tipo, texto, data_registro FROM chamados_interacoes WHERE chamado_id = ? AND tenant_id = ? ORDER BY data_registro ASC");
    $stmt->execute([$id, $tenant_id]);
    echo json_encode($stmt->fetchAll());
    exit;
}

// --- BUSCA DE CATEGORIAS DO TENANT ---
$stmtCatP = $pdo->prepare("SELECT id, nome FROM categorias_chamados WHERE tenant_id = ? AND pai_id IS NULL ORDER BY nome");
$stmtCatP->execute([$tenant_id]);
$categoriasPrincipais = $stmtCatP->fetchAll();

$stmtCatS = $pdo->prepare("SELECT id, nome, pai_id FROM categorias_chamados WHERE tenant_id = ? AND pai_id IS NOT NULL ORDER BY nome");
$stmtCatS->execute([$tenant_id]);
$subCategoriasAll = $stmtCatS->fetchAll();

// --- DADOS FILTRADOS PARA OS GRÁFICOS (Multi-Tenant + Perfil) ---
$graficoCategorias = [];
$graficoStatus = [];
$graficoProdutividade = [];

if ($user_nivel !== 'usuario') {
    if ($user_nivel === 'gerente') {
        $stmtCat = $pdo->prepare("SELECT categoria, COUNT(*) AS total FROM chamados WHERE tenant_id = ? AND setor = ? GROUP BY categoria");
        $stmtCat->execute([$tenant_id, $user_setor]);
        $graficoCategorias = $stmtCat->fetchAll();

        $stmtStatus = $pdo->prepare("SELECT status, COUNT(*) AS total FROM chamados WHERE tenant_id = ? AND setor = ? GROUP BY status");
        $stmtStatus->execute([$tenant_id, $user_setor]);
        $graficoStatus = $stmtStatus->fetchAll();
    } else {
        $stmtCat = $pdo->prepare("SELECT categoria, COUNT(*) AS total FROM chamados WHERE tenant_id = ? GROUP BY categoria");
        $stmtCat->execute([$tenant_id]);
        $graficoCategorias = $stmtCat->fetchAll();

        $stmtStatus = $pdo->prepare("SELECT status, COUNT(*) AS total FROM chamados WHERE tenant_id = ? GROUP BY status");
        $stmtStatus->execute([$tenant_id]);
        $graficoStatus = $stmtStatus->fetchAll();

        $stmtProd = $pdo->prepare("SELECT tecnico_atribuido, COUNT(*) AS total FROM chamados WHERE tenant_id = ? AND status IN ('Solucionado', 'Fechado', 'Concluído') AND tecnico_atribuido IS NOT NULL AND tecnico_atribuido != '' GROUP BY tecnico_atribuido ORDER BY total DESC LIMIT 5");
        $stmtProd->execute([$tenant_id]);
        $graficoProdutividade = $stmtProd->fetchAll();
    }
}

// --- LISTA DE CHAMADOS BASEADA EM TENANT + PERMISSÕES ---
$orderSql = "ORDER BY FIELD(status, 'Não Iniciado', 'Pendente', 'Em atendimento (planejado)', 'Em atendimento (atribuído)', 'Solucionado', 'Concluído', 'Fechado'), prioridade='Urgente' DESC, data_abertura DESC";
if ($user_nivel === 'usuario') {
    $stmt = $pdo->prepare("SELECT * FROM chamados WHERE tenant_id = ? AND usuario_id = ? {$orderSql}");
    $stmt->execute([$tenant_id, $user_id]);
} elseif ($user_nivel === 'gerente') {
    $stmt = $pdo->prepare("SELECT * FROM chamados WHERE tenant_id = ? AND setor = ? {$orderSql}");
    $stmt->execute([$tenant_id, $user_setor]);
} else {
    $stmt = $pdo->prepare("SELECT * FROM chamados WHERE tenant_id = ? {$orderSql}");
    $stmt->execute([$tenant_id]);
}
$chamados = $stmt->fetchAll();

$extraCss = '
.prioridade-bar { width: 4px; height: 32px; border-radius: 2px; margin-right: 10px; flex-shrink: 0; }
.chat-box { max-height: 340px; overflow-y: auto; padding: 12px; display: flex; flex-direction: column; gap: 10px; background: var(--sgti-surface-alt); border: 1px solid var(--sgti-border); border-radius: 4px; margin-bottom: 12px; }
.msg-container { max-width: 82%; padding: 8px 12px; border-radius: 4px; font-size: 0.83rem; line-height: 1.45; }
.msg-usuario { background-color: var(--sgti-primary); color: #fff; align-self: flex-end; }
.msg-outros { background-color: var(--sgti-surface); color: var(--sgti-text); border: 1px solid var(--sgti-border); align-self: flex-start; }
.msg-sistema { background-color: var(--sgti-warning-soft); color: var(--sgti-warning); border: 1px dashed var(--sgti-warning); width: 100%; text-align: center; font-size: 0.74rem; border-radius: 3px; padding: 5px; }
.dropdown-menu-status { min-width: 230px; border-radius: 4px; border: 1px solid var(--sgti-border-strong); z-index: 1060 !important; }
.dropdown-menu-status .dropdown-item { font-size: 0.82rem; padding: 0.45rem 0.85rem; }
';

sgti_render_head('Central de Chamados', ['charts' => true, 'datatables' => true, 'extra_css' => $extraCss]);
sgti_render_sidebar('chamados.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Central de Chamados', $user, 'Painel & Atendimento');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Central de Chamados</h1>
        <p class="sgti-page-subtitle">
            Operador: <strong><?= sgti_e($user_name) ?></strong> (<?= sgti_e(strtoupper($user_nivel)) ?>)
            <?= $user_nivel === 'gerente' ? ' &bull; Setor: <strong>' . sgti_e($user_setor) . '</strong>' : '' ?>
        </p>
    </div>
    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalNovo">
        <i class="bi bi-plus-lg me-1"></i> Abrir Chamado
    </button>
</div>

<?php if ($erro_msg !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3">
        <i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro_msg) ?>
    </div>
<?php elseif (isset($_GET['msg'])): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3">
        <i class="bi bi-check-circle-fill"></i> Operação realizada com sucesso.
    </div>
<?php endif; ?>

<?php if ($user_nivel !== 'usuario'): ?>
<div class="row g-3 mb-3">
    <div class="col-12 col-md-4">
        <div class="card h-100">
            <div class="card-header"><span>Demandas por Categoria <?= $user_nivel === 'gerente' ? '(Setor)' : '' ?></span></div>
            <div class="card-body"><div class="chart-container" style="height: 185px;"><canvas id="chartCat"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="card h-100">
            <div class="card-header"><span>Distribuição de Status <?= $user_nivel === 'gerente' ? '(Setor)' : '' ?></span></div>
            <div class="card-body"><div class="chart-container" style="height: 185px;"><canvas id="chartStatus"></canvas></div></div>
        </div>
    </div>
    <?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
    <div class="col-12 col-md-4">
        <div class="card h-100">
            <div class="card-header"><span>Ranking de Soluções</span></div>
            <div class="card-body"><div class="chart-container" style="height: 185px;"><canvas id="chartProd"></canvas></div></div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <span><i class="bi bi-list-ul me-1"></i> Fila de Chamados (<?= count($chamados) ?>)</span>
    </div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="15">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Solicitante / Setor</th>
                        <th>Status</th>
                        <th>Categoria &amp; Descrição</th>
                        <th>Responsável</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($chamados)): ?>
                        <tr><td colspan="6" class="text-center py-4 text-muted">Nenhum chamado registrado.</td></tr>
                    <?php else: ?>
                        <?php
                        $pColor = ['Urgente' => '#B05A59', 'Alta' => '#B87A44', 'Média' => '#3B668C', 'Baixa' => '#788592'];
                        $sClass = [
                            'Não Iniciado'               => 'badge-soft-neutral',
                            'Em atendimento (atribuído)' => 'badge-soft-warning',
                            'Em atendimento (planejado)' => 'badge-soft-warning',
                            'Pendente'                   => 'badge-soft-primary',
                            'Solucionado'                => 'badge-soft-success',
                            'Concluído'                  => 'badge-soft-success',
                            'Fechado'                    => 'badge-soft-neutral',
                        ];
                        foreach ($chamados as $ch):
                            $statusLimpo   = trim((string)$ch['status']);
                            $statusExibido = $statusLimpo === '' ? 'Não Iniciado' : $statusLimpo;
                            $badgeCls      = $sClass[$statusLimpo] ?? 'badge-soft-neutral';
                        ?>
                        <tr>
                            <td class="font-mono-erp fw-semibold">#<?= (int)$ch['id'] ?></td>
                            <td>
                                <div class="d-flex align-items-center">
                                    <div class="prioridade-bar" style="background: <?= $pColor[$ch['prioridade']] ?? '#788592' ?>" title="Prioridade: <?= sgti_e($ch['prioridade']) ?>"></div>
                                    <div>
                                        <div class="fw-semibold"><?= sgti_e($ch['usuario_nome']) ?></div>
                                        <small class="text-muted"><?= date('d/m/Y H:i', strtotime((string)$ch['data_abertura'])) ?> &bull; <?= sgti_e($ch['setor']) ?></small>
                                    </div>
                                </div>
                            </td>
                            <td><span class="badge <?= $badgeCls ?>"><?= sgti_e($statusExibido) ?></span></td>
                            <td>
                                <div class="fw-semibold" style="color: var(--sgti-primary);">
                                    <?= sgti_e($ch['categoria']) ?> <i class="bi bi-chevron-right small text-muted"></i> <?= sgti_e($ch['subcategoria']) ?>
                                </div>
                                <div class="text-muted small text-truncate" style="max-width: 260px;"><?= sgti_e($ch['descricao']) ?></div>
                            </td>
                            <td>
                                <?php if (!empty($ch['tecnico_atribuido'])): ?>
                                    <span class="fw-semibold"><?= sgti_e($ch['tecnico_atribuido']) ?></span>
                                <?php else: ?>
                                    <span class="text-muted">Aguardando...</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="detalhes.php?id=<?= (int)$ch['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Abrir página de detalhes">
                                    <i class="bi bi-box-arrow-up-right"></i>
                                </a>
                                <button type="button" class="btn btn-sm btn-primary btn-open-chat"
                                        data-id="<?= (int)$ch['id'] ?>"
                                        data-solicitante="<?= sgti_e($ch['usuario_nome']) ?>"
                                        data-categoria="<?= sgti_e($ch['categoria']) ?>"
                                        title="Chat e Interações">
                                    <i class="bi bi-chat-left-text"></i>
                                </button>

                                <?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
                                    <div class="dropdown d-inline-block">
                                        <button class="btn btn-sm btn-warning dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' title="Mudar Status">
                                            <i class="bi bi-sliders"></i>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end dropdown-menu-status">
                                            <li><button type="button" class="dropdown-item" onclick="enviarMudarStatus(<?= (int)$ch['id'] ?>, 'nao_iniciado')">Não Iniciado</button></li>
                                            <li><button type="button" class="dropdown-item" onclick="enviarMudarStatus(<?= (int)$ch['id'] ?>, 'atribuido')">Em atendimento (atribuído)</button></li>
                                            <li><button type="button" class="dropdown-item" onclick="enviarMudarStatus(<?= (int)$ch['id'] ?>, 'planejado')">Em atendimento (planejado)</button></li>
                                            <li><button type="button" class="dropdown-item" onclick="enviarMudarStatus(<?= (int)$ch['id'] ?>, 'pendente')">Pendente</button></li>
                                            <li><button type="button" class="dropdown-item" onclick="enviarMudarStatus(<?= (int)$ch['id'] ?>, 'solucionado')">Solucionado</button></li>
                                            <li><button type="button" class="dropdown-item" onclick="enviarMudarStatus(<?= (int)$ch['id'] ?>, 'concluido')">Concluído</button></li>
                                            <li><button type="button" class="dropdown-item" onclick="enviarMudarStatus(<?= (int)$ch['id'] ?>, 'fechado')">Fechado</button></li>
                                        </ul>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-primary btn-edit-chamado"
                                            data-chamado="<?= sgti_e(sgti_json($ch)) ?>" title="Editar Chamado">
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                    <form method="POST" class="d-inline" data-confirm="Tem certeza que deseja excluir este chamado e todo o histórico de interações?">
                                        <?= sgti_csrf_field() ?>
                                        <input type="hidden" name="acao" value="excluir_chamado">
                                        <input type="hidden" name="id" value="<?= (int)$ch['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir Chamado">
                                            <i class="bi bi-trash3"></i>
                                        </button>
                                    </form>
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

<form id="form_mudar_status_direto" method="POST" style="display:none;">
    <?= sgti_csrf_field() ?>
    <input type="hidden" name="acao" value="mudar_status_direto">
    <input type="hidden" name="id" id="mudar_status_id">
    <input type="hidden" name="novo_status" id="mudar_status_nome">
</form>

<!-- MODAL CHAT & HISTÓRICO -->
<div class="modal fade" id="modalChat" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title m-0" id="chatTitle">Histórico &amp; Chat</h5>
                    <small class="text-muted" id="chatSubtitle"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <div class="chat-box" id="chatBoxContainer">
                    <div class="text-center text-muted py-3 small">Carregando histórico...</div>
                </div>
                <form id="chatFormSubmit" method="POST" data-ajax="1">
                    <?= sgti_csrf_field() ?>
                    <input type="hidden" name="acao" value="enviar_interacao">
                    <input type="hidden" name="chamado_id" id="chat_chamado_id">
                    <div class="input-group">
                        <input type="text" name="mensagem" id="chatInputMensagem" class="form-control" placeholder="Digite uma mensagem..." required autocomplete="off">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-send"></i></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- MODAL NOVO CHAMADO -->
<div class="modal fade" id="modalNovo" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="abrir_chamado">
                <div class="modal-header">
                    <h5 class="modal-title">Nova Solicitação de Chamado</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Categoria</label>
                            <select name="categoria" id="sel_cat" class="form-select" onchange="loadSubs()" required>
                                <option value="">Escolha...</option>
                                <option value="Hardware" data-id="classic">Hardware</option>
                                <option value="Software" data-id="classic">Software</option>
                                <option value="Internet" data-id="classic">Internet</option>
                                <option value="Acessos" data-id="classic">Acessos</option>
                                <?php foreach ($categoriasPrincipais as $c): ?>
                                    <option value="<?= sgti_e($c['nome']) ?>" data-id="<?= (int)$c['id'] ?>"><?= sgti_e($c['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Subcategoria</label>
                            <select name="subcategoria" id="sel_sub" class="form-select" disabled required>
                                <option value="Geral">Geral</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Urgência</label>
                            <select name="prioridade" class="form-select">
                                <option value="Baixa">Baixa</option>
                                <option value="Média" selected>Média</option>
                                <option value="Alta">Alta</option>
                                <option value="Urgente">Urgente</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Descrição Detalhada</label>
                            <textarea name="descricao" class="form-control" rows="3" required placeholder="Descreva o problema ou solicitação..."></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Enviar Solicitação</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
<!-- MODAL EDITAR CHAMADO -->
<div class="modal fade" id="modalEditarChamado" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="editar_chamado">
                <input type="hidden" name="id" id="edit_ch_id">
                <div class="modal-header">
                    <h5 class="modal-title">Gerenciar Chamado</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Status</label>
                            <select name="status" id="edit_ch_status" class="form-select">
                                <?php foreach ($allowedStatuses as $st): ?>
                                    <option value="<?= sgti_e($st) ?>"><?= sgti_e($st) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Atribuir Para</label>
                            <select name="tecnico_atribuido" id="edit_ch_tecnico" class="form-select">
                                <option value="">Aguardando...</option>
                                <?php foreach ($tecnicos as $t): ?>
                                    <option value="<?= sgti_e($t) ?>"><?= sgti_e($t) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Categoria</label>
                            <select name="categoria" id="edit_ch_cat" class="form-select" onchange="loadSubsEdit()" required>
                                <option value="">Escolha...</option>
                                <option value="Hardware" data-id="classic">Hardware</option>
                                <option value="Software" data-id="classic">Software</option>
                                <option value="Internet" data-id="classic">Internet</option>
                                <option value="Acessos" data-id="classic">Acessos</option>
                                <?php foreach ($categoriasPrincipais as $c): ?>
                                    <option value="<?= sgti_e($c['nome']) ?>" data-id="<?= (int)$c['id'] ?>"><?= sgti_e($c['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Subcategoria</label>
                            <select name="subcategoria" id="edit_ch_sub" class="form-select" required>
                                <option value="Geral">Geral</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Urgência</label>
                            <select name="prioridade" id="edit_ch_prio" class="form-select">
                                <?php foreach ($allowedPriorities as $pr): ?>
                                    <option value="<?= sgti_e($pr) ?>"><?= sgti_e($pr) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Descrição</label>
                            <textarea name="descricao" id="edit_ch_desc" class="form-control" rows="3" required></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Alterações</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php sgti_render_footer(['datatables' => true]); ?>
<script>
const meuNomeUsuario = <?= sgti_json($user_name) ?>;
const allSubs = <?= sgti_json($subCategoriasAll) ?>;
let chatInterval = null;
let totalMensagensAtuais = 0;

function abrirChatInteracao(chamadoId, solicitante, categoria) {
    document.getElementById('chat_chamado_id').value = chamadoId;
    document.getElementById('chatTitle').textContent = 'Interações — Chamado #' + chamadoId;
    document.getElementById('chatSubtitle').textContent = (categoria ? categoria + ' | ' : '') + 'Solicitante: ' + (solicitante || 'Usuário');

    totalMensagensAtuais = -1;
    carregarMensagensSilencioso(chamadoId, true);

    clearInterval(chatInterval);
    chatInterval = setInterval(function () {
        carregarMensagensSilencioso(chamadoId, false);
    }, 3000);

    const modalEl = document.getElementById('modalChat');
    const modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
    modal.show();
}

function fecharChatInteracao() {
    clearInterval(chatInterval);
}

function carregarMensagensSilencioso(chamadoId, forcarScroll) {
    const container = document.getElementById('chatBoxContainer');
    SGTI.fetch('chamados.php?api_interacoes=' + encodeURIComponent(chamadoId))
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (!Array.isArray(data)) return;
            if (data.length !== totalMensagensAtuais) {
                container.innerHTML = '';
                if (data.length === 0) {
                    container.innerHTML = '<div class="text-center text-muted py-3 small">Nenhuma interação registrada.</div>';
                } else {
                    data.forEach(function (item) {
                        const div = document.createElement('div');
                        const safeUser = SGTI.escapeHtml(item.usuario_nome);
                        const safeText = SGTI.escapeHtml(item.texto);
                        const hora = SGTI.escapeHtml(String(item.data_registro || '').substring(11, 16));
                        if (item.tipo === 'sistema') {
                            div.className = 'msg-sistema';
                            div.innerHTML = '<i class="bi bi-info-circle me-1"></i><strong>' + safeUser + ':</strong> ' + safeText;
                        } else {
                            const deMim = (item.usuario_nome === meuNomeUsuario);
                            div.className = 'msg-container ' + (deMim ? 'msg-usuario' : 'msg-outros');
                            div.innerHTML = '<div class="fw-semibold" style="font-size:0.72rem;opacity:0.85;">' + safeUser + '</div>' +
                                            '<div>' + safeText + '</div>' +
                                            '<div class="text-end" style="font-size:0.66rem;opacity:0.65;margin-top:2px;">' + hora + '</div>';
                        }
                        container.appendChild(div);
                    });
                }
                totalMensagensAtuais = data.length;
                container.scrollTop = container.scrollHeight;
            } else if (forcarScroll) {
                container.scrollTop = container.scrollHeight;
            }
        })
        .catch(function (err) { console.error(err); });
}

document.getElementById('chatFormSubmit').addEventListener('submit', function (e) {
    e.preventDefault();
    const input = document.getElementById('chatInputMensagem');
    const txt = input.value.trim();
    const id = document.getElementById('chat_chamado_id').value;
    if (!txt) return;

    const formData = new FormData();
    formData.append('csrf_token', SGTI.getCsrfToken());
    formData.append('acao', 'enviar_interacao');
    formData.append('chamado_id', id);
    formData.append('mensagem', txt);
    input.value = '';

    SGTI.fetch('chamados.php', { method: 'POST', body: formData })
        .then(function () { carregarMensagensSilencioso(id, true); });
});

document.getElementById('modalChat').addEventListener('hidden.bs.modal', fecharChatInteracao);

document.addEventListener('click', function (e) {
    const chatBtn = e.target.closest('.btn-open-chat');
    if (chatBtn) {
        abrirChatInteracao(chatBtn.dataset.id, chatBtn.dataset.solicitante, chatBtn.dataset.categoria);
        return;
    }
    const editBtn = e.target.closest('.btn-edit-chamado');
    if (editBtn) {
        const ch = JSON.parse(editBtn.dataset.chamado || '{}');
        editarChamado(ch);
    }
});

function enviarMudarStatus(id, chaveStatus) {
    document.getElementById('mudar_status_id').value = id;
    document.getElementById('mudar_status_nome').value = chaveStatus;
    document.getElementById('form_mudar_status_direto').submit();
}

function populateSubcategories(catSelectId, subSelectId) {
    const selCat = document.getElementById(catSelectId);
    const selSub = document.getElementById(subSelectId);
    if (!selCat || !selSub || selCat.selectedIndex < 0) return;
    const paiId = selCat.options[selCat.selectedIndex].getAttribute('data-id');
    selSub.innerHTML = '<option value="Geral">Geral</option>';
    if (paiId === 'classic') {
        selSub.disabled = false;
        return;
    }
    const filtered = allSubs.filter(function (s) { return String(s.pai_id) === String(paiId); });
    if (filtered.length > 0) {
        selSub.disabled = false;
        filtered.forEach(function (s) {
            const opt = document.createElement('option');
            opt.value = s.nome;
            opt.textContent = s.nome;
            selSub.appendChild(opt);
        });
    } else {
        selSub.disabled = !paiId;
    }
}

function loadSubs() { populateSubcategories('sel_cat', 'sel_sub'); }
function loadSubsEdit() { populateSubcategories('edit_ch_cat', 'edit_ch_sub'); }

function editarChamado(ch) {
    document.getElementById('edit_ch_id').value = ch.id || '';
    document.getElementById('edit_ch_status').value = ch.status || 'Não Iniciado';
    document.getElementById('edit_ch_tecnico').value = ch.tecnico_atribuido || '';
    document.getElementById('edit_ch_prio').value = ch.prioridade || 'Média';
    document.getElementById('edit_ch_desc').value = ch.descricao || '';
    document.getElementById('edit_ch_cat').value = ch.categoria || '';
    loadSubsEdit();
    setTimeout(function () {
        document.getElementById('edit_ch_sub').value = ch.subcategoria || 'Geral';
    }, 30);
    new bootstrap.Modal(document.getElementById('modalEditarChamado')).show();
}

<?php if (isset($_GET['open_chat'])): ?>
document.addEventListener('DOMContentLoaded', function () {
    abrirChatInteracao(<?= (int)$_GET['open_chat'] ?>, 'Solicitante', 'Chamado');
});
<?php endif; ?>

<?php if ($user_nivel !== 'usuario'): ?>
document.addEventListener('DOMContentLoaded', function () {
    const p = SGTI.palette;

    if (document.getElementById('chartCat')) {
        SGTI.registerChart('cat', new Chart(document.getElementById('chartCat'), {
            type: 'doughnut',
            data: {
                labels: <?= sgti_json(array_column($graficoCategorias, 'categoria')) ?>,
                datasets: [{ data: <?= sgti_json(array_map('intval', array_column($graficoCategorias, 'total'))) ?>, backgroundColor: p.series, borderWidth: 1 }]
            },
            options: { maintainAspectRatio: false, cutout: '66%', plugins: { legend: { position: 'bottom', labels: { boxWidth: 10 } } } }
        }));
    }

    if (document.getElementById('chartStatus')) {
        SGTI.registerChart('status', new Chart(document.getElementById('chartStatus'), {
            type: 'bar',
            data: {
                labels: <?= sgti_json(array_column($graficoStatus, 'status')) ?>,
                datasets: [{ label: 'Qtd', data: <?= sgti_json(array_map('intval', array_column($graficoStatus, 'total'))) ?>, backgroundColor: p.primary, borderRadius: 3 }]
            },
            options: { maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { grid: { display: false } }, y: { beginAtZero: true } } }
        }));
    }

    <?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
    if (document.getElementById('chartProd')) {
        SGTI.registerChart('prod', new Chart(document.getElementById('chartProd'), {
            type: 'bar',
            data: {
                labels: <?= sgti_json(array_column($graficoProdutividade, 'tecnico_atribuido')) ?>,
                datasets: [{ label: 'Resolvidos', data: <?= sgti_json(array_map('intval', array_column($graficoProdutividade, 'total'))) ?>, backgroundColor: p.success, borderRadius: 3 }]
            },
            options: { maintainAspectRatio: false, indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, ticks: { stepSize: 1 } }, y: { grid: { display: false } } } }
        }));
    }
    <?php endif; ?>

    SGTI.syncChartsTheme();
});
<?php endif; ?>
</script>
</body>
</html>
