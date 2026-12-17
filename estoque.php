<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

// Respeita permissões de módulo configuradas em usuarios.php (corrige contradição com gerente)
$user = sgti_require_auth('estoque.php');
$tenant_id  = $user['tenant_id'];
$user_nivel = $user['nivel'];
$user_name  = $user['name'];
$permissoesUsuarioLogado = $user['permissoes'];
$podeOperar = ($user_nivel === 'admin' || $user_nivel === 'tecnico');

$mensagem = '';
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!$podeOperar) {
        $erro = 'Seu perfil possui acesso somente leitura ao estoque.';
    } elseif (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido.';
    } else {
        $acao = sgti_post_str('acao');

        // 1. Adicionar / Editar item no estoque (corrige bug false >= 0)
        if ($acao === 'salvar_item') {
            $id             = sgti_post_int('id');
            $nome           = sgti_post_str('nome');
            $quantidade     = sgti_post_int('quantidade');
            $valor_unitario = sgti_parse_brl($_POST['valor_unitario'] ?? 0);
            $tipo           = sgti_post_str('tipo', 'Consumo') ?: 'Consumo';

            if ($nome !== '' && $quantidade !== null && $quantidade >= 0) {
                try {
                    if ($id && $id > 0) {
                        $stmt = $pdo->prepare("UPDATE estoque SET nome = ?, quantidade = ?, valor_unitario = ?, tipo = ? WHERE id = ? AND tenant_id = ?");
                        $stmt->execute([$nome, $quantidade, $valor_unitario, $tipo, $id, $tenant_id]);
                        $mensagem = 'Item atualizado no estoque com sucesso!';
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO estoque (tenant_id, nome, quantidade, valor_unitario, tipo) VALUES (?, ?, ?, ?, ?)");
                        $stmt->execute([$tenant_id, $nome, $quantidade, $valor_unitario, $tipo]);
                        $mensagem = 'Novo item adicionado ao estoque!';
                    }
                } catch (PDOException $e) {
                    error_log('SGTI salvar_item error: ' . $e->getMessage());
                    $erro = 'Erro ao gravar item no estoque.';
                }
            } else {
                $erro = 'Preencha o nome e informe uma quantidade inteira válida (>= 0).';
            }
        }

        // 2. Dar baixa com lock transacional FOR UPDATE (previne condição de corrida)
        if ($acao === 'dar_baixa') {
            $id_estoque = sgti_post_int('id_baixa') ?? 0;
            $qtd_baixa  = sgti_post_int('qtd_baixa') ?? 0;
            $destino    = sgti_post_str('destino_baixa');

            if ($id_estoque > 0 && $qtd_baixa > 0 && $destino !== '') {
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare("SELECT nome, quantidade FROM estoque WHERE id = ? AND tenant_id = ? FOR UPDATE");
                    $stmt->execute([$id_estoque, $tenant_id]);
                    $prod = $stmt->fetch();

                    if ($prod && (int)$prod['quantidade'] >= $qtd_baixa) {
                        $pdo->prepare("UPDATE estoque SET quantidade = quantidade - ? WHERE id = ? AND tenant_id = ?")
                            ->execute([$qtd_baixa, $id_estoque, $tenant_id]);

                        $pdo->prepare("INSERT INTO historico_baixas (tenant_id, estoque_id, material_nome, quantidade, destino, usuario_name) VALUES (?, ?, ?, ?, ?, ?)")
                            ->execute([$tenant_id, $id_estoque, $prod['nome'], $qtd_baixa, $destino, $user_name]);

                        $pdo->commit();
                        header('Location: historico.php');
                        exit;
                    } else {
                        $pdo->rollBack();
                        $erro = 'Quantidade insuficiente em estoque para realizar a baixa.';
                    }
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI dar_baixa error: ' . $e->getMessage());
                    $erro = 'Erro ao processar baixa de estoque.';
                }
            } else {
                $erro = 'Preencha todos os dados da baixa corretamente.';
            }
        }

        // 3. Excluir item do estoque (verifica vínculo no histórico de baixas)
        if ($acao === 'excluir_item') {
            $id_del = sgti_post_int('id') ?? 0;
            if ($id_del > 0) {
                try {
                    $stmtRef = $pdo->prepare("SELECT COUNT(*) FROM historico_baixas WHERE estoque_id = ? AND tenant_id = ?");
                    $stmtRef->execute([$id_del, $tenant_id]);
                    if ((int)$stmtRef->fetchColumn() > 0) {
                        $erro = 'Este item possui movimentações registradas no Histórico de Baixas. Zere a quantidade em vez de excluí-lo para preservar a auditoria.';
                    } else {
                        $pdo->prepare("DELETE FROM estoque WHERE id = ? AND tenant_id = ?")->execute([$id_del, $tenant_id]);
                        $mensagem = 'Item removido do estoque com sucesso.';
                    }
                } catch (PDOException $e) {
                    error_log('SGTI excluir_item error: ' . $e->getMessage());
                    $erro = 'Não foi possível excluir este item do estoque.';
                }
            }
        }
    }
}

$stmtEst = $pdo->prepare("SELECT id, nome, quantidade, valor_unitario, tipo, (quantidade * valor_unitario) AS subtotal FROM estoque WHERE tenant_id = ? ORDER BY subtotal DESC");
$stmtEst->execute([$tenant_id]);
$estoque = $stmtEst->fetchAll();
$patrimonioTotal = array_sum(array_map('floatval', array_column($estoque, 'subtotal')));
$volumeTotal     = array_sum(array_map('intval', array_column($estoque, 'quantidade')));

sgti_render_head('Gestão de Estoque', ['datatables' => true]);
sgti_render_sidebar('estoque.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Gestão de Estoque Ativo', $user, 'Suprimentos & Custos');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Gestão de Estoque Ativo</h1>
        <p class="sgti-page-subtitle">Controle físico de suprimentos, custos unitários e baixas</p>
    </div>
    <div class="d-flex gap-2">
        <a href="historico.php" class="btn btn-outline-warning btn-sm">
            <i class="bi bi-clock-history me-1"></i> Histórico de Baixas
        </a>
        <?php if ($podeOperar): ?>
            <button type="button" class="btn btn-primary btn-sm btn-novo-trigger" data-bs-toggle="modal" data-bs-target="#modalItem">
                <i class="bi bi-plus-lg me-1"></i> Adicionar Item
            </button>
        <?php endif; ?>
    </div>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-12 col-md-6">
        <div class="sgti-kpi-card">
            <span class="sgti-kpi-label">Patrimônio Total em Estoque</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($patrimonioTotal) ?></p>
            <div class="sgti-kpi-meta">Valor contábil consolidado (quantidade &times; custo unitário)</div>
        </div>
    </div>
    <div class="col-12 col-md-6">
        <div class="sgti-kpi-card kpi-teal">
            <span class="sgti-kpi-label">Volume de Itens Físicos</span>
            <p class="sgti-kpi-value font-mono-erp"><?= number_format($volumeTotal, 0, ',', '.') ?> <small class="fs-6 text-muted fw-normal">unidades em <?= count($estoque) ?> itens</small></p>
            <div class="sgti-kpi-meta">Saldo total disponível para movimentação</div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span><i class="bi bi-box-seam me-1"></i> Inventário de Estoque</span>
    </div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="15">
                <thead>
                    <tr>
                        <th>Material</th>
                        <th>Categoria</th>
                        <th class="text-center">Saldo</th>
                        <th class="text-end">Custo Unitário</th>
                        <th class="text-end">Subtotal</th>
                        <?php if ($podeOperar): ?><th class="text-end">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($estoque)): ?>
                        <tr><td colspan="<?= $podeOperar ? 6 : 5 ?>" class="text-center py-4 text-muted">Nenhum item cadastrado no estoque ativo.</td></tr>
                    <?php else: ?>
                        <?php foreach ($estoque as $i): ?>
                        <tr>
                            <td class="fw-semibold"><?= sgti_e($i['nome']) ?></td>
                            <td><span class="badge badge-soft-neutral"><?= sgti_e($i['tipo']) ?></span></td>
                            <td class="text-center">
                                <span class="badge <?= (int)$i['quantidade'] > 0 ? 'badge-soft-primary' : 'badge-soft-danger' ?> font-mono-erp">
                                    <?= (int)$i['quantidade'] ?>
                                </span>
                            </td>
                            <td class="text-end font-mono-erp text-muted">R$ <?= sgti_format_brl($i['valor_unitario']) ?></td>
                            <td class="text-end font-mono-erp fw-semibold">R$ <?= sgti_format_brl($i['subtotal']) ?></td>
                            <?php if ($podeOperar): ?>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-warning btn-baixa-trigger"
                                        data-id="<?= (int)$i['id'] ?>"
                                        data-nome="<?= sgti_e($i['nome']) ?>"
                                        data-quantidade="<?= (int)$i['quantidade'] ?>"
                                        data-bs-toggle="modal" data-bs-target="#modalBaixa"
                                        <?= (int)$i['quantidade'] < 1 ? 'disabled' : '' ?>>
                                    <i class="bi bi-box-arrow-down me-1"></i> Baixa
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-primary btn-editar-trigger"
                                        data-id="<?= (int)$i['id'] ?>"
                                        data-nome="<?= sgti_e($i['nome']) ?>"
                                        data-quantidade="<?= (int)$i['quantidade'] ?>"
                                        data-valor="<?= (float)$i['valor_unitario'] ?>"
                                        data-tipo="<?= sgti_e($i['tipo']) ?>"
                                        data-bs-toggle="modal" data-bs-target="#modalItem" title="Editar">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form method="POST" class="d-inline" data-confirm="Tem certeza que deseja excluir este item do estoque?">
                                    <?= sgti_csrf_field() ?>
                                    <input type="hidden" name="acao" value="excluir_item">
                                    <input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash3"></i></button>
                                </form>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($podeOperar): ?>
<!-- MODAL CADASTRAR / EDITAR PRODUTO -->
<div class="modal fade" id="modalItem" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="salvar_item">
                <input type="hidden" name="id" id="item_id">
                <div class="modal-header">
                    <h5 class="modal-title" id="modal_titulo">Adicionar Item</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Nome do Material</label>
                        <input type="text" name="nome" id="item_nome" class="form-control" required placeholder="Ex.: Cabo de Rede Cat6">
                    </div>
                    <div class="row g-3">
                        <div class="col-6">
                            <label class="form-label">Quantidade</label>
                            <input type="number" name="quantidade" id="item_quantidade" class="form-control" min="0" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Custo Unitário (R$)</label>
                            <input type="text" name="valor_unitario" id="item_valor" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Categoria / Tipo</label>
                            <select name="tipo" id="item_tipo" class="form-select">
                                <option value="Consumo">Consumo Geral</option>
                                <option value="Periféricos">Periféricos</option>
                                <option value="Ativos">Ativos (Hardware / Máquinas)</option>
                                <option value="Acessórios">Acessórios / Cabos</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Gravar Dados</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL DAR BAIXA -->
<div class="modal fade" id="modalBaixa" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="dar_baixa">
                <input type="hidden" name="id_baixa" id="baixa_id">
                <div class="modal-header">
                    <h5 class="modal-title">Efetuar Saída de Estoque</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="p-2 px-3 mb-3 rounded-1" style="background: var(--sgti-warning-soft); border-left: 3px solid var(--sgti-warning);">
                        <small class="text-muted d-block">Material Selecionado</small>
                        <strong id="baixa_nome_display"></strong>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Quantidade de Saída</label>
                            <input type="number" name="qtd_baixa" id="baixa_qtd" class="form-control" min="1" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Destino / Finalidade</label>
                            <input type="text" name="destino_baixa" class="form-control" required placeholder="Ex.: Setor Financeiro">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-warning">Confirmar Baixa</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php sgti_render_footer(['datatables' => true]); ?>
<?php if ($podeOperar): ?>
<script>
document.addEventListener('click', function (e) {
    const novoBtn = e.target.closest('.btn-novo-trigger');
    if (novoBtn) {
        document.getElementById('modal_titulo').textContent = 'Adicionar Item';
        document.getElementById('item_id').value = '';
        document.getElementById('item_nome').value = '';
        document.getElementById('item_quantidade').value = '1';
        document.getElementById('item_valor').value = '0,00';
        document.getElementById('item_tipo').value = 'Consumo';
        return;
    }

    const editBtn = e.target.closest('.btn-editar-trigger');
    if (editBtn) {
        document.getElementById('modal_titulo').textContent = 'Editar Item';
        document.getElementById('item_id').value = editBtn.dataset.id || '';
        document.getElementById('item_nome').value = editBtn.dataset.nome || '';
        document.getElementById('item_quantidade').value = editBtn.dataset.quantidade || '0';
        const valorFloat = parseFloat(editBtn.dataset.valor || '0') || 0;
        document.getElementById('item_valor').value = valorFloat.toFixed(2).replace('.', ',');
        const tipoRaw = editBtn.dataset.tipo || 'Consumo';
        document.getElementById('item_tipo').value = (tipoRaw.toLowerCase() === 'periferico') ? 'Periféricos' : tipoRaw;
        return;
    }

    const baixaBtn = e.target.closest('.btn-baixa-trigger');
    if (baixaBtn) {
        document.getElementById('baixa_id').value = baixaBtn.dataset.id || '';
        document.getElementById('baixa_nome_display').textContent = baixaBtn.dataset.nome || '';
        document.getElementById('baixa_qtd').max = baixaBtn.dataset.quantidade || '1';
        document.getElementById('baixa_qtd').value = '1';
    }
});
</script>
<?php endif; ?>
</body>
</html>
