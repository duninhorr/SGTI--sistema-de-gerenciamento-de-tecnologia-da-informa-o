<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

// Acessível para quem tem permissão de Estoque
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
        $erro = 'Apenas administradores e técnicos podem alterar ou estornar saídas.';
    } elseif (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido.';
    } else {
        $acao = sgti_post_str('acao');

        // 1. Editar registro de baixa com lock FOR UPDATE
        if ($acao === 'editar_baixa') {
            $id_historico = sgti_post_int('id_historico') ?? 0;
            $nova_qtd     = sgti_post_int('quantidade') ?? 0;
            $novo_destino = sgti_post_str('destino');

            if ($id_historico > 0 && $nova_qtd > 0 && $novo_destino !== '') {
                $pdo->beginTransaction();
                try {
                    $stmtHist = $pdo->prepare("SELECT estoque_id, quantidade FROM historico_baixas WHERE id = ? AND tenant_id = ? FOR UPDATE");
                    $stmtHist->execute([$id_historico, $tenant_id]);
                    $antigo = $stmtHist->fetch();

                    if ($antigo) {
                        $estoque_id = (int)$antigo['estoque_id'];
                        $qtd_antiga = (int)$antigo['quantidade'];

                        $stmtEstq = $pdo->prepare("SELECT quantidade FROM estoque WHERE id = ? AND tenant_id = ? FOR UPDATE");
                        $stmtEstq->execute([$estoque_id, $tenant_id]);
                        $estqRow = $stmtEstq->fetch();

                        if (!$estqRow) {
                            $pdo->rollBack();
                            $erro = 'Item vinculado não existe mais na tabela de estoque; não é possível recalcular saldo.';
                        } else {
                            $saldo_simulado = (int)$estqRow['quantidade'] + $qtd_antiga;
                            if ($saldo_simulado >= $nova_qtd) {
                                $pdo->prepare("UPDATE estoque SET quantidade = (quantidade + ?) - ? WHERE id = ? AND tenant_id = ?")
                                    ->execute([$qtd_antiga, $nova_qtd, $estoque_id, $tenant_id]);
                                $pdo->prepare("UPDATE historico_baixas SET quantidade = ?, destino = ? WHERE id = ? AND tenant_id = ?")
                                    ->execute([$nova_qtd, $novo_destino, $id_historico, $tenant_id]);
                                $pdo->commit();
                                $mensagem = 'Registro de movimentação atualizado e estoque recalculado!';
                            } else {
                                $pdo->rollBack();
                                $erro = 'A nova quantidade informada excede o saldo físico disponível.';
                            }
                        }
                    } else {
                        $pdo->rollBack();
                        $erro = 'Registro não encontrado.';
                    }
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI editar_baixa error: ' . $e->getMessage());
                    $erro = 'Erro ao atualizar movimentação.';
                }
            } else {
                $erro = 'Informe quantidade (> 0) e destino válidos.';
            }
        }

        // 2. Excluir / Estornar baixa com lock FOR UPDATE
        if ($acao === 'excluir_baixa') {
            $id_del = sgti_post_int('id') ?? 0;
            if ($id_del > 0) {
                $pdo->beginTransaction();
                try {
                    $stmtHist = $pdo->prepare("SELECT estoque_id, quantidade FROM historico_baixas WHERE id = ? AND tenant_id = ? FOR UPDATE");
                    $stmtHist->execute([$id_del, $tenant_id]);
                    $baixa = $stmtHist->fetch();

                    if ($baixa) {
                        $stmtEstq = $pdo->prepare("SELECT id FROM estoque WHERE id = ? AND tenant_id = ? FOR UPDATE");
                        $stmtEstq->execute([(int)$baixa['estoque_id'], $tenant_id]);
                        if ($stmtEstq->fetchColumn()) {
                            $pdo->prepare("UPDATE estoque SET quantidade = quantidade + ? WHERE id = ? AND tenant_id = ?")
                                ->execute([(int)$baixa['quantidade'], (int)$baixa['estoque_id'], $tenant_id]);
                        }
                        $pdo->prepare("DELETE FROM historico_baixas WHERE id = ? AND tenant_id = ?")->execute([$id_del, $tenant_id]);
                        $pdo->commit();
                        $mensagem = 'Movimentação excluída e itens estornados ao estoque físico!';
                    } else {
                        $pdo->rollBack();
                        $erro = 'Registro de saída não localizado.';
                    }
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI excluir_baixa error: ' . $e->getMessage());
                    $erro = 'Erro ao estornar movimentação.';
                }
            }
        }
    }
}

try {
    $stmtH = $pdo->prepare("
        SELECT h.id, h.estoque_id, h.material_nome, h.quantidade, h.destino, h.data_baixa, h.usuario_name, e.valor_unitario
        FROM historico_baixas h
        LEFT JOIN estoque e ON h.estoque_id = e.id AND e.tenant_id = h.tenant_id
        WHERE h.tenant_id = ?
        ORDER BY h.data_baixa DESC
    ");
    $stmtH->execute([$tenant_id]);
    $historico = $stmtH->fetchAll();
} catch (PDOException $e) {
    error_log('SGTI historico query error: ' . $e->getMessage());
    $historico = [];
}

$valorTotalSaidas = 0.0;
$volumeTotalSaidas = 0;
$dadosSetores = [];

foreach ($historico as $h) {
    $custoItem = (float)($h['valor_unitario'] ?? 0);
    $qtd = (int)$h['quantidade'];
    $valorTotalSaidas += ($qtd * $custoItem);
    $volumeTotalSaidas += $qtd;

    $setorLimpo = trim((string)$h['destino']);
    $dadosSetores[$setorLimpo] = ($dadosSetores[$setorLimpo] ?? 0) + $qtd;
}
arsort($dadosSetores);
$setoresLabels  = array_keys($dadosSetores);
$setoresValores = array_values($dadosSetores);

sgti_render_head('Histórico de Baixas', ['charts' => true, 'datatables' => true]);
sgti_render_sidebar('estoque.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Auditoria de Saídas & Consumo', $user, 'Suprimentos & Custos');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Auditoria de Saídas &amp; Consumo</h1>
        <p class="sgti-page-subtitle">Histórico cronológico de retiradas de materiais e estornos</p>
    </div>
    <a href="estoque.php" class="btn btn-outline-primary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Voltar ao Estoque
    </a>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-12 col-md-6">
        <div class="sgti-kpi-card kpi-warning">
            <span class="sgti-kpi-label">Custo Total Despendido em Baixas</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($valorTotalSaidas) ?></p>
            <div class="sgti-kpi-meta">Valor estimado com base no custo unitário atual</div>
        </div>
    </div>
    <div class="col-12 col-md-6">
        <div class="sgti-kpi-card kpi-danger">
            <span class="sgti-kpi-label">Volume Total Movimentado (Saídas)</span>
            <p class="sgti-kpi-value font-mono-erp"><?= number_format($volumeTotalSaidas, 0, ',', '.') ?> <small class="fs-6 text-muted fw-normal">peças retiradas</small></p>
            <div class="sgti-kpi-meta"><?= count($historico) ?> movimentações auditadas</div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><span><i class="bi bi-bar-chart me-1"></i> Histograma de Consumo por Setor / Destino</span></div>
    <div class="card-body">
        <div style="height: 210px;"><canvas id="chartSetoresSaida"></canvas></div>
    </div>
</div>

<div class="card">
    <div class="card-header"><span><i class="bi bi-shield-check me-1"></i> Registros Cronológicos de Saída</span></div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="15">
                <thead>
                    <tr>
                        <th>Data / Hora</th>
                        <th>Item Retirado</th>
                        <th class="text-center">Qtd</th>
                        <th class="text-end">Custo Unit.</th>
                        <th class="text-end">Subtotal</th>
                        <th>Destino</th>
                        <th>Operador</th>
                        <?php if ($podeOperar): ?><th class="text-end">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($historico)): ?>
                        <tr><td colspan="<?= $podeOperar ? 8 : 7 ?>" class="text-center py-4 text-muted">Nenhuma movimentação de saída registrada.</td></tr>
                    <?php else: ?>
                        <?php foreach ($historico as $h):
                            $custoUnit = (float)($h['valor_unitario'] ?? 0);
                            $subTotal = (int)$h['quantidade'] * $custoUnit;
                        ?>
                        <tr>
                            <td class="font-mono-erp text-muted"><?= date('d/m/Y H:i', strtotime((string)$h['data_baixa'])) ?></td>
                            <td class="fw-semibold" style="color: var(--sgti-primary);"><?= sgti_e($h['material_nome']) ?></td>
                            <td class="text-center font-mono-erp fw-semibold text-danger">-<?= (int)$h['quantidade'] ?></td>
                            <td class="text-end font-mono-erp text-muted">R$ <?= sgti_format_brl($custoUnit) ?></td>
                            <td class="text-end font-mono-erp fw-semibold">R$ <?= sgti_format_brl($subTotal) ?></td>
                            <td><span class="badge badge-soft-warning"><?= sgti_e($h['destino']) ?></span></td>
                            <td class="text-muted"><?= sgti_e($h['usuario_name'] ?? 'Sistema') ?></td>
                            <?php if ($podeOperar): ?>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-primary btn-editar-baixa"
                                        data-id="<?= (int)$h['id'] ?>"
                                        data-nome="<?= sgti_e($h['material_nome']) ?>"
                                        data-quantidade="<?= (int)$h['quantidade'] ?>"
                                        data-destino="<?= sgti_e($h['destino']) ?>"
                                        data-bs-toggle="modal" data-bs-target="#modalEditarHistorico" title="Ajustar">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form method="POST" class="d-inline" data-confirm="Deseja estornar este registro? A quantidade será devolvida ao estoque físico.">
                                    <?= sgti_csrf_field() ?>
                                    <input type="hidden" name="acao" value="excluir_baixa">
                                    <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Estornar"><i class="bi bi-arrow-counterclockwise"></i></button>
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
<div class="modal fade" id="modalEditarHistorico" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="editar_baixa">
                <input type="hidden" name="id_historico" id="edit_hist_id">
                <div class="modal-header">
                    <h5 class="modal-title">Ajustar Registro de Saída</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="p-2 px-3 mb-3 rounded-1" style="background: var(--sgti-primary-soft); border-left: 3px solid var(--sgti-primary);">
                        <small class="text-muted d-block">Item Vinculado</small>
                        <strong id="edit_hist_nome"></strong>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Corrigir Quantidade</label>
                            <input type="number" name="quantidade" id="edit_hist_qtd" class="form-control" min="1" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Corrigir Destino</label>
                            <input type="text" name="destino" id="edit_hist_destino" class="form-control" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Gravar Alterações</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php sgti_render_footer(['datatables' => true]); ?>
<script>
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.btn-editar-baixa');
    if (!btn) return;
    document.getElementById('edit_hist_id').value = btn.dataset.id || '';
    document.getElementById('edit_hist_nome').textContent = btn.dataset.nome || '';
    document.getElementById('edit_hist_qtd').value = btn.dataset.quantidade || '1';
    document.getElementById('edit_hist_destino').value = btn.dataset.destino || '';
});

document.addEventListener('DOMContentLoaded', function () {
    const ctx = document.getElementById('chartSetoresSaida');
    if (ctx) {
        SGTI.registerChart('setoresSaida', new Chart(ctx, {
            type: 'bar',
            data: {
                labels: <?= sgti_json($setoresLabels) ?>,
                datasets: [{
                    label: 'Peças',
                    data: <?= sgti_json($setoresValores) ?>,
                    backgroundColor: SGTI.palette.warning,
                    borderRadius: 3,
                    maxBarThickness: 36
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true }, x: { grid: { display: false } } }
            }
        }));
        SGTI.syncChartsTheme();
    }
});
</script>
</body>
</html>
