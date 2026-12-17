<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('index.php');
$tenant_id  = $user['tenant_id'];
$user_nivel = $user['nivel'];
$user_name  = $user['name'];
$user_setor = $user['setor'];
$permissoesUsuarioLogado = $user['permissoes'];
$escopoSetor = ($user_nivel === 'gerente' || $user_nivel === 'usuario');

// --- FILTROS DE DATA SEGUROS (validados contra YYYY-MM-DD e ano válido) ---
$data_inicio = sgti_get_date('data_inicio', date('Y-01-01'));
$data_fim    = sgti_get_date('data_fim', date('Y-12-31'));
$anoRaw      = filter_input(INPUT_GET, 'f_ano', FILTER_VALIDATE_INT);
$ano_selecionado = ($anoRaw !== false && $anoRaw !== null && $anoRaw >= 2000 && $anoRaw <= 2100)
    ? (int)$anoRaw
    : (int)date('Y');

// --- CONSULTAS DASHBOARD (Isolamento Multi-Tenant + Setor) ---
$stmtHas = $pdo->prepare("SELECT COUNT(*) FROM manutencoes WHERE tenant_id = ?");
$stmtHas->execute([$tenant_id]);
$temDados = (int)$stmtHas->fetchColumn() > 0;

$totalGeral = 0.0;
$qtdManutencoes = 0;
$resP = [];
$mesesData = array_fill(1, 12, 0.0);
$resTecnicos = [];
$resGastosSetor = [];

if ($temDados) {
    if ($escopoSetor) {
        $where = "WHERE tenant_id = :tid AND (data_manutencao BETWEEN :inicio AND :fim) AND setor = :setor_user";
        $params = [':tid' => $tenant_id, ':inicio' => $data_inicio, ':fim' => $data_fim, ':setor_user' => $user_setor];
    } else {
        $where = "WHERE tenant_id = :tid AND (data_manutencao BETWEEN :inicio AND :fim)";
        $params = [':tid' => $tenant_id, ':inicio' => $data_inicio, ':fim' => $data_fim];
    }

    // KPI: Total e contagem no período
    $stmtTotal = $pdo->prepare("SELECT COALESCE(SUM(total_valor), 0) AS soma, COUNT(*) AS qtd FROM manutencoes {$where}");
    $stmtTotal->execute($params);
    $kpiRow = $stmtTotal->fetch();
    $totalGeral = (float)($kpiRow['soma'] ?? 0);
    $qtdManutencoes = (int)($kpiRow['qtd'] ?? 0);

    // Gráfico 1: Demanda por Setor / Localidade
    $stmtP = $pdo->prepare("SELECT setor, COUNT(*) AS qtd FROM manutencoes {$where} GROUP BY setor ORDER BY qtd DESC LIMIT 6");
    $stmtP->execute($params);
    $resP = $stmtP->fetchAll();

    // Gráfico 2: Evolução Mensal
    if ($escopoSetor) {
        $stmtM = $pdo->prepare("SELECT MONTH(data_manutencao) AS mes, COALESCE(SUM(total_valor), 0) AS total FROM manutencoes WHERE tenant_id = :tid AND YEAR(data_manutencao) = :ano AND setor = :setor_user AND data_manutencao IS NOT NULL GROUP BY MONTH(data_manutencao)");
        $stmtM->execute([':tid' => $tenant_id, ':ano' => $ano_selecionado, ':setor_user' => $user_setor]);
    } else {
        $stmtM = $pdo->prepare("SELECT MONTH(data_manutencao) AS mes, COALESCE(SUM(total_valor), 0) AS total FROM manutencoes WHERE tenant_id = :tid AND YEAR(data_manutencao) = :ano AND data_manutencao IS NOT NULL GROUP BY MONTH(data_manutencao)");
        $stmtM->execute([':tid' => $tenant_id, ':ano' => $ano_selecionado]);
    }
    $resM = $stmtM->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($resM as $m => $v) {
        $mesInt = (int)$m;
        if ($mesInt >= 1 && $mesInt <= 12) {
            $mesesData[$mesInt] = (float)$v;
        }
    }

    // Gráfico 3: Atendimentos por Técnico
    $stmtT = $pdo->prepare("SELECT tecnico_responsavel, COUNT(*) AS qtd FROM manutencoes {$where} GROUP BY tecnico_responsavel ORDER BY qtd DESC LIMIT 5");
    $stmtT->execute($params);
    $resTecnicos = $stmtT->fetchAll();

    // Gráfico 4: Gastos Consolidados por Setor
    $stmtG = $pdo->prepare("SELECT setor, COALESCE(SUM(total_valor), 0) AS total FROM manutencoes {$where} GROUP BY setor ORDER BY total DESC LIMIT 5");
    $stmtG->execute($params);
    $resGastosSetor = $stmtG->fetchAll();
}

$ticketMedio = $qtdManutencoes > 0 ? ($totalGeral / $qtdManutencoes) : 0.0;

sgti_render_head('Visão Geral — Painel BI', ['charts' => true]);
sgti_render_sidebar('index.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Visão Geral (BI)', $user, 'Painel & Atendimento');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Painel Gerencial de Manutenções</h1>
        <p class="sgti-page-subtitle">
            Operador: <strong><?= sgti_e($user_name) ?></strong> (<?= sgti_e(ucfirst($user_nivel)) ?>)
            <?= $user_nivel === 'gerente' ? ' &bull; Escopo: Setor <strong>' . sgti_e($user_setor) . '</strong>' : '' ?>
        </p>
    </div>

    <form method="GET" class="card p-2">
        <div class="row g-2 align-items-end">
            <div class="col-6 col-sm-auto">
                <label class="form-label mb-1">Data Inicial</label>
                <input type="date" name="data_inicio" class="form-control form-control-sm" value="<?= sgti_e($data_inicio) ?>">
            </div>
            <div class="col-6 col-sm-auto">
                <label class="form-label mb-1">Data Final</label>
                <input type="date" name="data_fim" class="form-control form-control-sm" value="<?= sgti_e($data_fim) ?>">
            </div>
            <div class="col-12 col-sm-auto">
                <input type="hidden" name="f_ano" value="<?= (int)$ano_selecionado ?>">
                <button type="submit" class="btn btn-primary btn-sm w-100">
                    <i class="bi bi-funnel me-1"></i> Aplicar Filtro
                </button>
            </div>
        </div>
    </form>
</div>

<!-- INDICADORES PRINCIPAIS -->
<div class="row g-3 mb-3">
    <div class="col-12 col-md-4">
        <div class="sgti-kpi-card">
            <span class="sgti-kpi-label">Investimento no Período</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($totalGeral) ?></p>
            <div class="sgti-kpi-meta">Período: <?= date('d/m/Y', strtotime($data_inicio)) ?> a <?= date('d/m/Y', strtotime($data_fim)) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="sgti-kpi-card kpi-teal">
            <span class="sgti-kpi-label">Registros no Período</span>
            <p class="sgti-kpi-value font-mono-erp"><?= number_format($qtdManutencoes, 0, ',', '.') ?></p>
            <div class="sgti-kpi-meta">Ordens de manutenção contabilizadas</div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="sgti-kpi-card kpi-warning">
            <span class="sgti-kpi-label">Custo Médio por Registro</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($ticketMedio) ?></p>
            <div class="sgti-kpi-meta">Média aritmética do período filtrado</div>
        </div>
    </div>
</div>

<!-- GRÁFICOS SUPERIORES -->
<div class="row g-3 mb-3">
    <div class="col-12 col-lg-7">
        <div class="card h-100">
            <div class="card-header">
                <span><i class="bi bi-graph-up me-1"></i> Evolução Financeira Mensal</span>
                <form method="GET" id="formAno" class="d-flex align-items-center gap-1 m-0">
                    <input type="hidden" name="data_inicio" value="<?= sgti_e($data_inicio) ?>">
                    <input type="hidden" name="data_fim" value="<?= sgti_e($data_fim) ?>">
                    <select name="f_ano" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                        <?php for ($y = (int)date('Y'); $y >= (int)date('Y') - 5; $y--): ?>
                            <option value="<?= $y ?>" <?= $ano_selecionado === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                </form>
            </div>
            <div class="card-body">
                <?php if ($temDados): ?>
                    <div class="chart-container"><canvas id="chartEvolucao"></canvas></div>
                <?php else: ?>
                    <div class="text-center text-muted py-5 small">Nenhum registro de manutenção encontrado.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-5">
        <div class="card h-100">
            <div class="card-header">
                <span><i class="bi bi-people me-1"></i> Atendimentos por Técnico</span>
            </div>
            <div class="card-body">
                <?php if ($temDados && !empty($resTecnicos)): ?>
                    <div class="chart-container"><canvas id="chartTecnicos"></canvas></div>
                <?php else: ?>
                    <div class="text-center text-muted py-5 small">Sem dados no período selecionado.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- GRÁFICOS INFERIORES -->
<div class="row g-3">
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <span><i class="bi bi-bar-chart me-1"></i> Demanda Registrada <?= $user_nivel === 'gerente' ? '(Seu Setor)' : '(Top Setores)' ?></span>
            </div>
            <div class="card-body">
                <?php if ($temDados && !empty($resP)): ?>
                    <div class="chart-container"><canvas id="chartPareto"></canvas></div>
                <?php else: ?>
                    <div class="text-center text-muted py-5 small">Sem dados no período selecionado.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <span><i class="bi bi-currency-dollar me-1"></i> Gasto Alocado por Setor (R$)</span>
            </div>
            <div class="card-body">
                <?php if ($temDados && !empty($resGastosSetor)): ?>
                    <div class="chart-container"><canvas id="chartGastosSetor"></canvas></div>
                <?php else: ?>
                    <div class="text-center text-muted py-5 small">Sem dados no período selecionado.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php sgti_render_footer(); ?>
<?php if ($temDados): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const p = SGTI.palette;

    if (document.getElementById('chartPareto')) {
        SGTI.registerChart('pareto', new Chart(document.getElementById('chartPareto'), {
            type: 'bar',
            data: {
                labels: <?= sgti_json(array_column($resP, 'setor')) ?>,
                datasets: [{
                    label: 'Ocorrências',
                    data: <?= sgti_json(array_map('intval', array_column($resP, 'qtd'))) ?>,
                    backgroundColor: p.primary,
                    borderRadius: 3
                }]
            },
            options: {
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { x: { grid: { display: false } }, y: { beginAtZero: true } }
            }
        }));
    }

    if (document.getElementById('chartEvolucao')) {
        SGTI.registerChart('evolucao', new Chart(document.getElementById('chartEvolucao'), {
            type: 'line',
            data: {
                labels: ['Jan','Fev','Mar','Abr','Mai','Jun','Jul','Ago','Set','Out','Nov','Dez'],
                datasets: [{
                    label: 'Total (R$)',
                    data: <?= sgti_json(array_values($mesesData)) ?>,
                    borderColor: p.teal,
                    backgroundColor: 'rgba(83, 130, 124, 0.12)',
                    fill: true,
                    tension: 0.25,
                    borderWidth: 2,
                    pointRadius: 3.5,
                    pointBackgroundColor: p.teal
                }]
            },
            options: {
                maintainAspectRatio: false,
                scales: { x: { grid: { display: false } }, y: { beginAtZero: true } }
            }
        }));
    }

    if (document.getElementById('chartTecnicos')) {
        SGTI.registerChart('tecnicos', new Chart(document.getElementById('chartTecnicos'), {
            type: 'doughnut',
            data: {
                labels: <?= sgti_json(array_column($resTecnicos, 'tecnico_responsavel')) ?>,
                datasets: [{
                    data: <?= sgti_json(array_map('intval', array_column($resTecnicos, 'qtd'))) ?>,
                    backgroundColor: p.series,
                    borderWidth: 1
                }]
            },
            options: {
                maintainAspectRatio: false,
                cutout: '66%',
                plugins: { legend: { position: 'bottom', labels: { boxWidth: 11 } } }
            }
        }));
    }

    if (document.getElementById('chartGastosSetor')) {
        SGTI.registerChart('gastosSetor', new Chart(document.getElementById('chartGastosSetor'), {
            type: 'bar',
            data: {
                labels: <?= sgti_json(array_column($resGastosSetor, 'setor')) ?>,
                datasets: [{
                    label: 'Total Gasto (R$)',
                    data: <?= sgti_json(array_map('floatval', array_column($resGastosSetor, 'total'))) ?>,
                    backgroundColor: p.warning,
                    borderRadius: 3
                }]
            },
            options: {
                indexAxis: 'y',
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { x: { beginAtZero: true }, y: { grid: { display: false } } }
            }
        }));
    }

    SGTI.syncChartsTheme();
});
</script>
<?php endif; ?>
</body>
</html>
