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
$permissoesUsuarioLogado = $user['permissoes'];

// Sanitiza ID estritamente como inteiro (corrige risco de Header Injection)
$chamado_id = (int)($_GET['id'] ?? 0);
if ($chamado_id <= 0) {
    header('Location: chamados.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM chamados WHERE id = ? AND tenant_id = ? LIMIT 1");
$stmt->execute([$chamado_id, $tenant_id]);
$ch = $stmt->fetch();

if (!$ch) {
    header('Location: chamados.php');
    exit;
}

// Controle de acesso por perfil
if ($user_nivel === 'usuario' && (int)$ch['usuario_id'] !== $user_id) {
    header('Location: chamados.php');
    exit;
}
if ($user_nivel === 'gerente' && (string)$ch['setor'] !== $user_setor) {
    header('Location: chamados.php');
    exit;
}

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
$erro_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!sgti_verify_csrf()) {
        $erro_msg = 'Sessão expirada ou token CSRF inválido.';
    } else {
        $acao = sgti_post_str('acao');

        if ($acao === 'atualizar_individual' && ($user_nivel === 'admin' || $user_nivel === 'tecnico')) {
            $status     = sgti_post_str('status');
            $tecnico    = sgti_post_str('tecnico_atribuido');
            $prioridade = sgti_post_str('prioridade');

            if (in_array($status, $allowedStatuses, true) && in_array($prioridade, $allowedPriorities, true)) {
                try {
                    $pdo->beginTransaction();
                    $antigo_stmt = $pdo->prepare("SELECT status, tecnico_atribuido FROM chamados WHERE id = ? AND tenant_id = ?");
                    $antigo_stmt->execute([$chamado_id, $tenant_id]);
                    $antigo = $antigo_stmt->fetch();

                    if ($antigo) {
                        if ($antigo['status'] !== $status) {
                            $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'sistema', ?, NOW())")
                                ->execute([$tenant_id, $chamado_id, $user_name, "Alterou o status para: *{$status}*"]);
                        }
                        if ($antigo['tecnico_atribuido'] !== $tecnico && $tecnico !== '') {
                            $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'sistema', ?, NOW())")
                                ->execute([$tenant_id, $chamado_id, $user_name, "Atribuiu o chamado para o técnico: *{$tecnico}*"]);
                        }
                        $pdo->prepare("UPDATE chamados SET status = ?, tecnico_atribuido = ?, prioridade = ? WHERE id = ? AND tenant_id = ?")
                            ->execute([$status, $tecnico, $prioridade, $chamado_id, $tenant_id]);
                    }
                    $pdo->commit();
                    header('Location: detalhes.php?id=' . $chamado_id . '&msg=sucesso');
                    exit;
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI detalhes update error: ' . $e->getMessage());
                    $erro_msg = 'Erro ao atualizar o chamado.';
                }
            }
        }

        if ($acao === 'enviar_interacao') {
            $mensagem = sgti_post_str('mensagem');
            if ($mensagem !== '') {
                $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'mensagem', ?, NOW())")
                    ->execute([$tenant_id, $chamado_id, $user_name, $mensagem]);
            }
            header('Location: detalhes.php?id=' . $chamado_id);
            exit;
        }
    }
}

$stmt_chat = $pdo->prepare("SELECT * FROM chamados_interacoes WHERE chamado_id = ? AND tenant_id = ? ORDER BY data_registro ASC");
$stmt_chat->execute([$chamado_id, $tenant_id]);
$interacoes = $stmt_chat->fetchAll();

$tecnicos = [];
if ($user_nivel === 'admin' || $user_nivel === 'tecnico') {
    $stmtTec = $pdo->prepare("SELECT username FROM users WHERE tenant_id = ? AND role IN ('admin', 'tecnico') ORDER BY username");
    $stmtTec->execute([$tenant_id]);
    $tecnicos = $stmtTec->fetchAll(PDO::FETCH_COLUMN);
}

$statusAtual   = trim((string)$ch['status']);
$statusExibido = $statusAtual === '' ? 'Não Iniciado' : $statusAtual;

$extraCss = '
.chat-container-page { max-height: 360px; overflow-y: auto; padding: 14px; display: flex; flex-direction: column; gap: 10px; background: var(--sgti-surface-alt); border: 1px solid var(--sgti-border); border-radius: 4px; }
.msg-box { max-width: 80%; padding: 9px 13px; border-radius: 4px; font-size: 0.84rem; line-height: 1.45; }
.msg-box-me { background-color: var(--sgti-primary); color: #fff; align-self: flex-end; }
.msg-box-other { background-color: var(--sgti-surface); color: var(--sgti-text); border: 1px solid var(--sgti-border); align-self: flex-start; }
.msg-box-sys { background-color: var(--sgti-warning-soft); color: var(--sgti-warning); border: 1px dashed var(--sgti-warning); width: 100%; text-align: center; font-size: 0.75rem; border-radius: 3px; padding: 6px; }
';

sgti_render_head('Chamado #' . $chamado_id, ['extra_css' => $extraCss]);
sgti_render_sidebar('chamados.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Detalhes do Chamado #' . $chamado_id, $user, 'Painel & Atendimento');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Gestão do Chamado <span class="font-mono-erp">#<?= $chamado_id ?></span></h1>
        <p class="sgti-page-subtitle">Aberto em <?= date('d/m/Y H:i', strtotime((string)$ch['data_abertura'])) ?> por <?= sgti_e($ch['usuario_nome']) ?></p>
    </div>
    <a href="chamados.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Voltar para a Lista
    </a>
</div>

<?php if ($erro_msg !== ''): ?>
    <div class="alert alert-danger mb-3"><?= sgti_e($erro_msg) ?></div>
<?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'sucesso'): ?>
    <div class="alert alert-success mb-3"><i class="bi bi-check-circle me-1"></i> Chamado atualizado com sucesso.</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-12 col-lg-8 d-flex flex-column gap-3">
        <div class="card">
            <div class="card-header">
                <span><?= sgti_e($ch['categoria']) ?> &rsaquo; <?= sgti_e($ch['subcategoria']) ?></span>
                <div class="d-flex gap-2">
                    <span class="badge badge-soft-warning">Prioridade: <?= sgti_e($ch['prioridade']) ?></span>
                    <span class="badge badge-soft-primary">Status: <?= sgti_e($statusExibido) ?></span>
                </div>
            </div>
            <div class="card-body">
                <label class="form-label">Descrição do Solicitante</label>
                <div class="p-3 mb-3 rounded-1" style="background: var(--sgti-surface-alt); border: 1px solid var(--sgti-border); white-space: pre-wrap; min-height: 75px;"><?= sgti_e($ch['descricao']) ?></div>

                <div class="row g-2 small">
                    <div class="col-sm-3"><span class="text-muted d-block">Solicitante</span><strong><?= sgti_e($ch['usuario_nome']) ?></strong></div>
                    <div class="col-sm-3"><span class="text-muted d-block">Setor</span><strong><?= sgti_e($ch['setor'] ?? 'Geral') ?></strong></div>
                    <div class="col-sm-3"><span class="text-muted d-block">Unidade/Local</span><strong><?= sgti_e($ch['local_nome'] ?? 'Matriz') ?></strong></div>
                    <div class="col-sm-3"><span class="text-muted d-block">Responsável</span><strong><?= sgti_e($ch['tecnico_atribuido'] ?: 'Aguardando') ?></strong></div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <span><i class="bi bi-chat-dots me-1"></i> Histórico de Conversas &amp; Auditoria</span>
            </div>
            <div class="card-body">
                <div class="chat-container-page" id="chatPageBox">
                    <?php if (empty($interacoes)): ?>
                        <div class="text-center text-muted py-4 small">Nenhum comentário registrado ainda.</div>
                    <?php else: ?>
                        <?php foreach ($interacoes as $item): ?>
                            <?php if ($item['tipo'] === 'sistema'): ?>
                                <div class="msg-box-sys"><i class="bi bi-info-circle me-1"></i><strong><?= sgti_e($item['usuario_nome']) ?>:</strong> <?= sgti_e($item['texto']) ?></div>
                            <?php else: ?>
                                <?php $deMim = ($item['usuario_nome'] === $user_name); ?>
                                <div class="msg-box <?= $deMim ? 'msg-box-me' : 'msg-box-other' ?>">
                                    <div class="fw-semibold mb-1" style="font-size: 0.72rem; opacity: 0.85;"><?= sgti_e($item['usuario_nome']) ?></div>
                                    <div><?= sgti_e($item['texto']) ?></div>
                                    <div class="text-end mt-1" style="font-size: 0.66rem; opacity: 0.65;"><?= date('d/m H:i', strtotime((string)$item['data_registro'])) ?></div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <form method="POST" class="mt-3">
                    <?= sgti_csrf_field() ?>
                    <input type="hidden" name="acao" value="enviar_interacao">
                    <div class="input-group">
                        <input type="text" name="mensagem" class="form-control" placeholder="Escreva uma mensagem ou atualização..." required autocomplete="off">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-send me-1"></i> Enviar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-4">
        <div class="card h-100">
            <div class="card-header">
                <span><i class="bi bi-sliders me-1"></i> Painel de Andamento</span>
            </div>
            <div class="card-body">
                <?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
                    <form method="POST">
                        <?= sgti_csrf_field() ?>
                        <input type="hidden" name="acao" value="atualizar_individual">

                        <div class="mb-3">
                            <label class="form-label">Status</label>
                            <select name="status" class="form-select">
                                <?php foreach ($allowedStatuses as $st): ?>
                                    <option value="<?= sgti_e($st) ?>" <?= ($statusAtual === $st || ($st === 'Não Iniciado' && ($statusAtual === '' || $statusAtual === 'Novo'))) ? 'selected' : '' ?>><?= sgti_e($st) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Técnico Responsável</label>
                            <select name="tecnico_atribuido" class="form-select">
                                <option value="">Aguardando Técnico...</option>
                                <?php foreach ($tecnicos as $t): ?>
                                    <option value="<?= sgti_e($t) ?>" <?= ($ch['tecnico_atribuido'] ?? '') === $t ? 'selected' : '' ?>><?= sgti_e($t) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Prioridade</label>
                            <select name="prioridade" class="form-select">
                                <?php foreach ($allowedPriorities as $pr): ?>
                                    <option value="<?= sgti_e($pr) ?>" <?= ($ch['prioridade'] ?? '') === $pr ? 'selected' : '' ?>><?= sgti_e($pr) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-primary w-100">
                            <i class="bi bi-save me-1"></i> Salvar Modificações
                        </button>
                    </form>
                <?php else: ?>
                    <div class="alert alert-secondary small mb-3">
                        <i class="bi bi-info-circle me-1"></i> Somente técnicos ou administradores podem alterar o status e a atribuição deste chamado.
                    </div>
                    <div class="p-3 rounded-1" style="background: var(--sgti-surface-alt); border: 1px solid var(--sgti-border);">
                        <small class="text-muted d-block">Técnico Encarregado</small>
                        <strong><?= sgti_e($ch['tecnico_atribuido'] ?: 'Aguardando atribuição.') ?></strong>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php sgti_render_footer(); ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const chatBox = document.getElementById('chatPageBox');
    if (chatBox) chatBox.scrollTop = chatBox.scrollHeight;
});
</script>
</body>
</html>
