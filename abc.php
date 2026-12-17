<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('abc.php');
$tenant_id  = $user['tenant_id'];
$user_nivel = $user['nivel'];
$permissoesUsuarioLogado = $user['permissoes'];

// --- LÓGICA DE CÁLCULO ABC CORRIGIDA (Multi-Tenant + Pareto real) ---
$stmtAbc = $pdo->prepare("
    SELECT nome, quantidade, valor_unitario, (quantidade * valor_unitario) AS valor_total_item
    FROM estoque
    WHERE tenant_id = ?
    ORDER BY valor_total_item DESC
");
$stmtAbc->execute([$tenant_id]);
$dados = $stmtAbc->fetchAll();

$totalFinanceiroGeral = array_sum(array_map('floatval', array_column($dados, 'valor_total_item')));

$contagemPecas  = ['A' => 0, 'B' => 0, 'C' => 0];
$financeiro     = ['A' => 0.0, 'B' => 0.0, 'C' => 0.0];
$itensPorClasse = ['A' => 0, 'B' => 0, 'C' => 0];
$acumuladoFinanceiro = 0.0;

foreach ($dados as $idx => &$item) {
    $valorItem = (float)$item['valor_total_item'];
    $pctAntes = ($totalFinanceiroGeral > 0) ? ($acumuladoFinanceiro / $totalFinanceiroGeral) * 100.0 : 0.0;
    $acumuladoFinanceiro += $valorItem;
    $percentagemAcumulada = ($totalFinanceiroGeral > 0) ? ($acumuladoFinanceiro / $totalFinanceiroGeral) * 100.0 : 0.0;

    // Corrige caso extremo: primeiro item de maior valor pertence à Classe A mesmo se ultrapassar 70% sozinho
    if ($idx === 0 || $pctAntes < 70.0) {
        $classe = 'A';
    } elseif ($pctAntes < 90.0) {
        $classe = 'B';
    } else {
        $classe = 'C';
    }

    $item['classe']             = $classe;
    $item['percent_individual'] = ($totalFinanceiroGeral > 0) ? ($valorItem / $totalFinanceiroGeral) * 100.0 : 0.0;
    $item['percent_acumulado']  = $percentagemAcumulada;

    $contagemPecas[$classe] += (int)$item['quantidade'];
    $financeiro[$classe]    += $valorItem;
    $itensPorClasse[$classe]++;
}
unset($item);

// Percentuais REAIS acumulados para a curva de Pareto (corrige valores fixos [70, 90, 100])
$paretoA  = $totalFinanceiroGeral > 0 ? round(($financeiro['A'] / $totalFinanceiroGeral) * 100, 1) : 0.0;
$paretoAB = $totalFinanceiroGeral > 0 ? round((($financeiro['A'] + $financeiro['B']) / $totalFinanceiroGeral) * 100, 1) : 0.0;
$paretoC  = $totalFinanceiroGeral > 0 ? 100.0 : 0.0;

sgti_render_head('Análise ABC', ['charts' => true, 'datalabels' => true, 'datatables' => true]);
sgti_render_sidebar('abc.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Análise Estatística ABC (Curva de Pareto)', $user, 'Suprimentos & Custos');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Análise Estatística ABC</h1>
        <p class="sgti-page-subtitle">Classificação financeira de estoque e curva real de Pareto</p>
    </div>
    <div class="badge badge-soft-primary p-2 font-mono-erp">
        Patrimônio Total: R$ <?= sgti_format_brl($totalFinanceiroGeral) ?>
    </div>
</div>

<!-- CARDS DE RESUMO FINANCEIRO -->
<div class="row g-3 mb-3">
    <div class="col-12 col-md-4">
        <div class="sgti-kpi-card kpi-danger">
            <span class="sgti-kpi-label">Classe A — Alto Impacto (<?= $itensPorClasse['A'] ?> itens)</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($financeiro['A']) ?></p>
            <div class="sgti-kpi-meta"><?= number_format($paretoA, 1, ',', '.') ?>% do patrimônio &bull; <?= number_format($contagemPecas['A'], 0, ',', '.') ?> unid.</div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="sgti-kpi-card kpi-warning">
            <span class="sgti-kpi-label">Classe B — Médio Impacto (<?= $itensPorClasse['B'] ?> itens)</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($financeiro['B']) ?></p>
            <div class="sgti-kpi-meta"><?= number_format(max(0, $paretoAB - $paretoA), 1, ',', '.') ?>% do patrimônio &bull; <?= number_format($contagemPecas['B'], 0, ',', '.') ?> unid.</div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="sgti-kpi-card kpi-success">
            <span class="sgti-kpi-label">Classe C — Baixo Impacto (<?= $itensPorClasse['C'] ?> itens)</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($financeiro['C']) ?></p>
            <div class="sgti-kpi-meta"><?= number_format(max(0, $paretoC - $paretoAB), 1, ',', '.') ?>% do patrimônio &bull; <?= number_format($contagemPecas['C'], 0, ',', '.') ?> unid.</div>
        </div>
    </div>
</div>

<!-- GUIA DE INTERPRETAÇÃO -->
<div class="card mb-3">
    <div class="card-header"><span><i class="bi bi-journal-text me-1"></i> Diretrizes de Classificação ABC</span></div>
    <div class="card-body py-2">
        <div class="row g-2 small">
            <div class="col-md-4">
                <div class="p-2 rounded-1" style="background: var(--sgti-danger-soft); border-left: 3px solid var(--sgti-danger);">
                    <strong class="d-block">CLASSE A (Até 70% acumulado)</strong>
                    <span class="text-muted">Itens de maior relevância financeira; exigem controle rigoroso e inventário frequente.</span>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-2 rounded-1" style="background: var(--sgti-warning-soft); border-left: 3px solid var(--sgti-warning);">
                    <strong class="d-block">CLASSE B (70% a 90% acumulado)</strong>
                    <span class="text-muted">Itens intermediários; controle preventivo para evitar rupturas ou excesso de capital parado.</span>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-2 rounded-1" style="background: var(--sgti-success-soft); border-left: 3px solid var(--sgti-success);">
                    <strong class="d-block">CLASSE C (Acima de 90% acumulado)</strong>
                    <span class="text-muted">Itens de menor impacto financeiro individual; reposição simplificada e menor burocracia.</span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- GRÁFICOS ANALÍTICOS -->
<div class="row g-3 mb-3">
    <div class="col-12 col-lg-4">
        <div class="card h-100">
            <div class="card-header"><span>Curva de Pareto Acumulada (%)</span></div>
            <div class="card-body"><div style="height: 250px;"><canvas id="chartArea"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-lg-4">
        <div class="card h-100">
            <div class="card-header"><span>Volume: Peças por Classe</span></div>
            <div class="card-body"><div style="height: 250px;"><canvas id="chartBarPecas"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-lg-4">
        <div class="card h-100">
            <div class="card-header"><span>Financeiro: Valor por Classe</span></div>
            <div class="card-body"><div style="height: 250px;"><canvas id="chartBarValor"></canvas></div></div>
        </div>
    </div>
</div>

<!-- TABELA RESUMO MACRO -->
<div class="card mb-3">
    <div class="card-header"><span><i class="bi bi-grid-3x3-gap me-1"></i> Resumo Macro por Classe</span></div>
    <div class="table-responsive">
        <table class="table table-striped align-middle text-center">
            <thead>
                <tr>
                    <th class="text-start">Classe</th>
                    <th>Qtd. Produtos</th>
                    <th>Peças em Estoque</th>
                    <th class="text-end">Total Financeiro</th>
                    <th class="text-end">Participação Real</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="text-start"><span class="badge badge-soft-danger">CLASSE A</span></td>
                    <td class="font-mono-erp"><?= $itensPorClasse['A'] ?> itens</td>
                    <td class="font-mono-erp"><?= number_format($contagemPecas['A'], 0, ',', '.') ?> unid.</td>
                    <td class="text-end font-mono-erp fw-semibold">R$ <?= sgti_format_brl($financeiro['A']) ?></td>
                    <td class="text-end font-mono-erp fw-semibold"><?= number_format($paretoA, 1, ',', '.') ?>%</td>
                </tr>
                <tr>
                    <td class="text-start"><span class="badge badge-soft-warning">CLASSE B</span></td>
                    <td class="font-mono-erp"><?= $itensPorClasse['B'] ?> itens</td>
                    <td class="font-mono-erp"><?= number_format($contagemPecas['B'], 0, ',', '.') ?> unid.</td>
                    <td class="text-end font-mono-erp fw-semibold">R$ <?= sgti_format_brl($financeiro['B']) ?></td>
                    <td class="text-end font-mono-erp fw-semibold"><?= number_format(max(0, $paretoAB - $paretoA), 1, ',', '.') ?>%</td>
                </tr>
                <tr>
                    <td class="text-start"><span class="badge badge-soft-success">CLASSE C</span></td>
                    <td class="font-mono-erp"><?= $itensPorClasse['C'] ?> itens</td>
                    <td class="font-mono-erp"><?= number_format($contagemPecas['C'], 0, ',', '.') ?> unid.</td>
                    <td class="text-end font-mono-erp fw-semibold">R$ <?= sgti_format_brl($financeiro['C']) ?></td>
                    <td class="text-end font-mono-erp fw-semibold"><?= number_format(max(0, $paretoC - $paretoAB), 1, ',', '.') ?>%</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<!-- TABELA DETALHADA -->
<div class="card">
    <div class="card-header"><span><i class="bi bi-list-check me-1"></i> Classificação Detalhada por Item</span></div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="25">
                <thead>
                    <tr>
                        <th>Material</th>
                        <th class="text-center">Classe</th>
                        <th class="text-center">Qtd Física</th>
                        <th class="text-end">Custo Unitário</th>
                        <th class="text-end">Subtotal Item</th>
                        <th class="text-end">Part. Acumulada %</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dados)): ?>
                        <tr><td colspan="6" class="text-center py-4 text-muted">Nenhum item cadastrado no estoque para análise.</td></tr>
                    <?php else: ?>
                        <?php
                        $badgeClasse = ['A' => 'badge-soft-danger', 'B' => 'badge-soft-warning', 'C' => 'badge-soft-success'];
                        foreach ($dados as $item): ?>
                        <tr>
                            <td class="fw-semibold"><?= sgti_e($item['nome']) ?></td>
                            <td class="text-center"><span class="badge <?= $badgeClasse[$item['classe']] ?>"><?= sgti_e($item['classe']) ?></span></td>
                            <td class="text-center font-mono-erp"><?= number_format((int)$item['quantidade'], 0, ',', '.') ?></td>
                            <td class="text-end font-mono-erp text-muted">R$ <?= sgti_format_brl($item['valor_unitario']) ?></td>
                            <td class="text-end font-mono-erp fw-semibold">R$ <?= sgti_format_brl($item['valor_total_item']) ?></td>
                            <td class="text-end font-mono-erp fw-semibold" style="color: var(--sgti-primary);"><?= number_format((float)$item['percent_acumulado'], 1, ',', '.') ?>%</td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php sgti_render_footer(['datatables' => true]); ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    Chart.register(ChartDataLabels);
    const p = SGTI.palette;

    const baseDatalabel = {
        anchor: 'end',
        align: 'top',
        offset: 4,
        font: { weight: '600', size: 10 },
        display: true
    };

    const commonOptions = {
        responsive: true,
        maintainAspectRatio: false,
        layout: { padding: { top: 26, bottom: 6 } },
        plugins: { legend: { display: false }, datalabels: baseDatalabel },
        scales: {
            y: { beginAtZero: true, ticks: { display: false } },
            x: { grid: { display: false } }
        }
    };

    SGTI.registerChart('area', new Chart(document.getElementById('chartArea'), {
        type: 'line',
        data: {
            labels: ['CLASSE A', 'CLASSE B', 'CLASSE C'],
            datasets: [{
                data: [<?= $paretoA ?>, <?= $paretoAB ?>, <?= $paretoC ?>],
                borderColor: p.primary,
                backgroundColor: p.primarySoft,
                fill: true,
                tension: 0.25,
                pointRadius: 4,
                pointBackgroundColor: p.primary
            }]
        },
        options: Object.assign({}, commonOptions, {
            plugins: {
                legend: { display: false },
                datalabels: Object.assign({}, baseDatalabel, {
                    formatter: function (v) { return v + '%'; }
                })
            }
        })
    }));

    SGTI.registerChart('barPecas', new Chart(document.getElementById('chartBarPecas'), {
        type: 'bar',
        data: {
            labels: ['CLASSE A', 'CLASSE B', 'CLASSE C'],
            datasets: [{
                data: [<?= (int)$contagemPecas['A'] ?>, <?= (int)$contagemPecas['B'] ?>, <?= (int)$contagemPecas['C'] ?>],
                backgroundColor: [p.primary, p.teal, p.indigo],
                borderRadius: 3,
                maxBarThickness: 44
            }]
        },
        options: Object.assign({}, commonOptions, {
            plugins: {
                legend: { display: false },
                datalabels: Object.assign({}, baseDatalabel, {
                    formatter: function (v) { return v + ' un.'; }
                })
            }
        })
    }));

    SGTI.registerChart('barValor', new Chart(document.getElementById('chartBarValor'), {
        type: 'bar',
        data: {
            labels: ['CLASSE A', 'CLASSE B', 'CLASSE C'],
            datasets: [{
                data: [<?= (float)$financeiro['A'] ?>, <?= (float)$financeiro['B'] ?>, <?= (float)$financeiro['C'] ?>],
                backgroundColor: [p.danger, p.warning, p.success],
                borderRadius: 3,
                maxBarThickness: 44
            }]
        },
        options: Object.assign({}, commonOptions, {
            plugins: {
                legend: { display: false },
                datalabels: Object.assign({}, baseDatalabel, {
                    formatter: function (v) { return 'R$ ' + Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 0 }); }
                })
            }
        })
    }));

    SGTI.syncChartsTheme();
});
</script>
</body>
</html>
