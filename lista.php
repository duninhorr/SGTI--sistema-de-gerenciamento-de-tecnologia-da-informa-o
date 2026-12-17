<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('lista.php');
$tenant_id  = $user['tenant_id'];
$user_nivel = $user['nivel'];
$user_setor = $user['setor'];
$permissoesUsuarioLogado = $user['permissoes'];
$podeOperar = ($user_nivel === 'admin' || $user_nivel === 'tecnico');
$escopoSetor = ($user_nivel === 'gerente' || $user_nivel === 'usuario');

$mensagem = '';
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!$podeOperar) {
        $erro = 'Apenas administradores e técnicos podem alterar o repositório de manutenções.';
    } elseif (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido.';
    } else {
        $acao = sgti_post_str('acao');

        if ($acao === 'excluir_item') {
            $id = sgti_post_int('id') ?? 0;
            if ($id > 0) {
                $pdo->prepare("DELETE FROM manutencoes WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
                $mensagem = 'Registro removido com sucesso!';
            }
        } elseif ($acao === 'editar_item') {
            $id      = sgti_post_int('id') ?? 0;
            $setor   = sgti_post_str('setor');
            $dataMan = sgti_post_str('data_manutencao');
            $tecnico = sgti_post_str('tecnico_responsavel');
            $valor   = sgti_parse_brl($_POST['total_valor'] ?? 0);

            if ($id > 0 && $setor !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataMan)) {
                $pdo->prepare("UPDATE manutencoes SET setor = ?, data_manutencao = ?, tecnico_responsavel = ?, total_valor = ? WHERE id = ? AND tenant_id = ?")
                    ->execute([$setor, $dataMan, $tecnico, $valor, $id, $tenant_id]);
                $mensagem = 'Registro atualizado com sucesso!';
            } else {
                $erro = 'Informe setor e data válidos para atualizar o registro.';
            }
        } elseif ($acao === 'importar_csv') {
            if (
                isset($_FILES['arquivo_csv']) &&
                $_FILES['arquivo_csv']['error'] === UPLOAD_ERR_OK &&
                is_uploaded_file($_FILES['arquivo_csv']['tmp_name'])
            ) {
                $ext = strtolower(pathinfo((string)$_FILES['arquivo_csv']['name'], PATHINFO_EXTENSION));
                if ($ext !== 'csv') {
                    $erro = 'Envie um arquivo com extensão .csv válida.';
                } else {
                    try {
                        $handle = fopen($_FILES['arquivo_csv']['tmp_name'], 'r');
                        if ($handle === false) {
                            throw new RuntimeException('Não foi possível abrir o arquivo enviado.');
                        }
                        $pdo->beginTransaction();
                        $stmtIns = $pdo->prepare("
                            INSERT INTO manutencoes
                                (tenant_id, setor, local_nome, tipo_manutencao, data_manutencao, quantidade, tipo_maquina, estado_maquina,
                                 material_trocado, velocidade_aparelho, valor_material, material_reposicao, total_valor,
                                 tecnico_responsavel, proxima_manutencao)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                        ");
                        $cabecalhoIgnorado = false;
                        $importados = 0;
                        while (($data = fgetcsv($handle, 10000, ',')) !== false) {
                            if (!$cabecalhoIgnorado) {
                                $cabecalhoIgnorado = true;
                                continue;
                            }
                            if (empty(trim((string)($data[1] ?? '')))) continue;

                            $dataConvertida = date('Y-m-d');
                            $dataCrua = trim((string)($data[4] ?? ''));
                            if ($dataCrua !== '') {
                                $dateObj = DateTime::createFromFormat('d/m/Y', $dataCrua)
                                    ?: DateTime::createFromFormat('m/d/Y', $dataCrua)
                                    ?: DateTime::createFromFormat('Y-m-d', $dataCrua);
                                if ($dateObj) {
                                    $dataConvertida = $dateObj->format('Y-m-d');
                                }
                            }

                            $stmtIns->execute([
                                $tenant_id,
                                trim((string)($data[1] ?? '')),
                                trim((string)($data[2] ?? '')),
                                trim((string)($data[3] ?? '')),
                                $dataConvertida,
                                max(1, (int)($data[5] ?? 1)),
                                trim((string)($data[6] ?? '')),
                                trim((string)($data[7] ?? '')),
                                trim((string)($data[8] ?? '')),
                                trim((string)($data[9] ?? '')),
                                sgti_parse_brl($data[10] ?? 0),
                                trim((string)($data[11] ?? '')),
                                sgti_parse_brl($data[12] ?? 0),
                                trim((string)($data[13] ?? '')) ?: 'Não Informado',
                                date('Y-m-d', strtotime('+6 months', strtotime($dataConvertida))),
                            ]);
                            $importados++;
                        }
                        fclose($handle);
                        $pdo->commit();
                        $mensagem = "Importação CSV concluída ({$importados} registro(s) importado(s)).";
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        error_log('SGTI CSV import error: ' . $e->getMessage());
                        $erro = 'Erro ao processar o arquivo CSV. Verifique o formato das colunas.';
                    }
                }
            } else {
                $erro = 'Selecione um arquivo CSV válido para importação.';
            }
        }
    }
}

// --- CONSULTAS (Isoladas por Tenant + Setor) ---
if ($escopoSetor) {
    $stmtGastos = $pdo->prepare("SELECT setor, COALESCE(SUM(total_valor), 0) AS total FROM manutencoes WHERE tenant_id = ? AND setor = ? GROUP BY setor");
    $stmtGastos->execute([$tenant_id, $user_setor]);
    $gastosSetor = $stmtGastos->fetchAll();

    $stmtDemanda = $pdo->prepare("SELECT setor, COUNT(*) AS qtd FROM manutencoes WHERE tenant_id = ? AND setor = ? GROUP BY setor");
    $stmtDemanda->execute([$tenant_id, $user_setor]);
    $demandaSetor = $stmtDemanda->fetchAll();

    $stmtProd = $pdo->prepare("SELECT tecnico_responsavel AS nome, COUNT(*) AS qtd FROM manutencoes WHERE tenant_id = ? AND setor = ? AND tecnico_responsavel != '' GROUP BY tecnico_responsavel ORDER BY qtd DESC LIMIT 5");
    $stmtProd->execute([$tenant_id, $user_setor]);
    $prodTecnico = $stmtProd->fetchAll();

    $stmtResGastos = $pdo->prepare("SELECT MONTH(data_manutencao) AS mes, COALESCE(SUM(total_valor), 0) AS total FROM manutencoes WHERE tenant_id = ? AND YEAR(data_manutencao) = YEAR(CURDATE()) AND setor = ? AND data_manutencao IS NOT NULL GROUP BY MONTH(data_manutencao)");
    $stmtResGastos->execute([$tenant_id, $user_setor]);
    $resGastos = $stmtResGastos->fetchAll(PDO::FETCH_KEY_PAIR);

    $stmtLista = $pdo->prepare("SELECT * FROM manutencoes WHERE tenant_id = ? AND setor = ? ORDER BY id DESC LIMIT 500");
    $stmtLista->execute([$tenant_id, $user_setor]);
    $listaCompleta = $stmtLista->fetchAll();
} else {
    $stmtGastos = $pdo->prepare("SELECT setor, COALESCE(SUM(total_valor), 0) AS total FROM manutencoes WHERE tenant_id = ? AND setor != '' GROUP BY setor ORDER BY total DESC LIMIT 5");
    $stmtGastos->execute([$tenant_id]);
    $gastosSetor = $stmtGastos->fetchAll();

    $stmtDemanda = $pdo->prepare("SELECT setor, COUNT(*) AS qtd FROM manutencoes WHERE tenant_id = ? AND setor != '' GROUP BY setor ORDER BY qtd DESC LIMIT 5");
    $stmtDemanda->execute([$tenant_id]);
    $demandaSetor = $stmtDemanda->fetchAll();

    $stmtProd = $pdo->prepare("SELECT tecnico_responsavel AS nome, COUNT(*) AS qtd FROM manutencoes WHERE tenant_id = ? AND tecnico_responsavel != '' GROUP BY tecnico_responsavel ORDER BY qtd DESC LIMIT 5");
    $stmtProd->execute([$tenant_id]);
    $prodTecnico = $stmtProd->fetchAll();

    $stmtResGastos = $pdo->prepare("SELECT MONTH(data_manutencao) AS mes, COALESCE(SUM(total_valor), 0) AS total FROM manutencoes WHERE tenant_id = ? AND YEAR(data_manutencao) = YEAR(CURDATE()) AND data_manutencao IS NOT NULL GROUP BY MONTH(data_manutencao)");
    $stmtResGastos->execute([$tenant_id]);
    $resGastos = $stmtResGastos->fetchAll(PDO::FETCH_KEY_PAIR);

    $stmtLista = $pdo->prepare("SELECT * FROM manutencoes WHERE tenant_id = ? ORDER BY id DESC LIMIT 500");
    $stmtLista->execute([$tenant_id]);
    $listaCompleta = $stmtLista->fetchAll();
}

$gastosMensais = array_fill(1, 12, 0.0);
foreach ($resGastos as $mes => $valor) {
    $m = (int)$mes;
    if ($m >= 1 && $m <= 12) $gastosMensais[$m] = (float)$valor;
}

sgti_render_head('Base de Manutenções', ['charts' => true, 'datatables' => true]);
sgti_render_sidebar('lista.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Repositório de Manutenções', $user, 'Suprimentos & Custos');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Repositório de Manutenções</h1>
        <p class="sgti-page-subtitle">Escopo: <strong><?= $user_nivel === 'gerente' ? 'Setor ' . sgti_e($user_setor) : 'Global' ?></strong> (últimos 500 registros)</p>
    </div>
    <?php if ($podeOperar): ?>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalImportar">
            <i class="bi bi-cloud-upload me-1"></i> Importar CSV
        </button>
    <?php endif; ?>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100">
            <div class="card-header"><span>Gastos / Setor</span></div>
            <div class="card-body"><div style="height: 165px;"><canvas id="chartGastosSetor"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100">
            <div class="card-header"><span>Demanda / Setor</span></div>
            <div class="card-body"><div style="height: 165px;"><canvas id="chartDemanda"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100">
            <div class="card-header"><span>Técnicos</span></div>
            <div class="card-body"><div style="height: 165px;"><canvas id="chartTecnicos"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100">
            <div class="card-header"><span>Evolução Mensal (R$)</span></div>
            <div class="card-body"><div style="height: 165px;"><canvas id="chartAnual"></canvas></div></div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><span><i class="bi bi-table me-1"></i> Registros de Manutenção (<?= count($listaCompleta) ?>)</span></div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="25">
                <thead>
                    <tr>
                        <?php if ($podeOperar): ?><th>Ações</th><?php endif; ?>
                        <th>Setor</th>
                        <th>Data</th>
                        <th>Técnico Responsável</th>
                        <th class="text-end">Total Gasto</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($listaCompleta)): ?>
                        <tr><td colspan="<?= $podeOperar ? 5 : 4 ?>" class="text-center py-4 text-muted">Nenhum registro de manutenção cadastrado.</td></tr>
                    <?php else: ?>
                        <?php foreach ($listaCompleta as $item): ?>
                        <tr>
                            <?php if ($podeOperar): ?>
                            <td class="text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-primary btn-edit-manut"
                                        data-row="<?= sgti_e(sgti_json($item)) ?>" title="Editar">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form method="POST" class="d-inline" data-confirm="Tem certeza que deseja excluir esta manutenção?">
                                    <?= sgti_csrf_field() ?>
                                    <input type="hidden" name="acao" value="excluir_item">
                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash3"></i></button>
                                </form>
                            </td>
                            <?php endif; ?>
                            <td class="fw-semibold"><?= sgti_e($item['setor']) ?></td>
                            <td class="font-mono-erp text-muted"><?= !empty($item['data_manutencao']) ? date('d/m/Y', strtotime((string)$item['data_manutencao'])) : '---' ?></td>
                            <td><span class="badge badge-soft-neutral"><?= sgti_e($item['tecnico_responsavel'] ?: 'Não Informado') ?></span></td>
                            <td class="text-end font-mono-erp fw-semibold">R$ <?= sgti_format_brl($item['total_valor']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($podeOperar): ?>
<div class="modal fade" id="modalEditar" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="editar_item">
                <input type="hidden" name="id" id="edit_id">
                <div class="modal-header">
                    <h5 class="modal-title">Editar Registro de Manutenção</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Setor</label>
                        <input type="text" name="setor" id="edit_setor" class="form-control" required>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label class="form-label">Data Manutenção</label>
                            <input type="date" name="data_manutencao" id="edit_data" class="form-control" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Técnico Responsável</label>
                            <input type="text" name="tecnico_responsavel" id="edit_tecnico" class="form-control" required>
                        </div>
                    </div>
                    <div>
                        <label class="form-label">Total Gasto (R$)</label>
                        <input type="text" name="total_valor" id="edit_valor" class="form-control" required>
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

<div class="modal fade" id="modalImportar" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" enctype="multipart/form-data">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="importar_csv">
                <div class="modal-header">
                    <h5 class="modal-title">Importar Planilha CSV</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small mb-3">Selecione um arquivo <code>.csv</code> para carregar em lote o histórico de manutenções.</p>
                    <input type="file" name="arquivo_csv" class="form-control" accept=".csv" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-success">Processar Importação</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php sgti_render_footer(['datatables' => true]); ?>
<script>
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.btn-edit-manut');
    if (!btn) return;
    const item = JSON.parse(btn.dataset.row || '{}');
    document.getElementById('edit_id').value = item.id || '';
    document.getElementById('edit_setor').value = item.setor || '';
    document.getElementById('edit_data').value = item.data_manutencao || '';
    document.getElementById('edit_tecnico').value = item.tecnico_responsavel || '';
    document.getElementById('edit_valor').value = Number(item.total_valor || 0).toFixed(2).replace('.', ',');
    new bootstrap.Modal(document.getElementById('modalEditar')).show();
});

document.addEventListener('DOMContentLoaded', function () {
    const p = SGTI.palette;

    SGTI.registerChart('gastosSetor', new Chart(document.getElementById('chartGastosSetor'), {
        type: 'bar',
        data: {
            labels: <?= sgti_json(array_column($gastosSetor, 'setor')) ?>,
            datasets: [{ data: <?= sgti_json(array_map('floatval', array_column($gastosSetor, 'total'))) ?>, backgroundColor: p.primary, borderRadius: 3 }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true }, x: { display: false } } }
    }));

    SGTI.registerChart('demanda', new Chart(document.getElementById('chartDemanda'), {
        type: 'bar',
        data: {
            labels: <?= sgti_json(array_column($demandaSetor, 'setor')) ?>,
            datasets: [{ data: <?= sgti_json(array_map('intval', array_column($demandaSetor, 'qtd'))) ?>, backgroundColor: p.warning, borderRadius: 3 }]
        },
        options: { responsive: true, maintainAspectRatio: false, indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true }, y: { grid: { display: false } } } }
    }));

    SGTI.registerChart('tecnicos', new Chart(document.getElementById('chartTecnicos'), {
        type: 'doughnut',
        data: {
            labels: <?= sgti_json(array_column($prodTecnico, 'nome')) ?>,
            datasets: [{ data: <?= sgti_json(array_map('intval', array_column($prodTecnico, 'qtd'))) ?>, backgroundColor: p.series, borderWidth: 1 }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, cutout: '68%' }
    }));

    SGTI.registerChart('anual', new Chart(document.getElementById('chartAnual'), {
        type: 'line',
        data: {
            labels: ['J','F','M','A','M','J','J','A','S','O','N','D'],
            datasets: [{ data: <?= sgti_json(array_values($gastosMensais)) ?>, borderColor: p.teal, backgroundColor: 'rgba(83, 130, 124, 0.12)', tension: 0.25, fill: true, pointRadius: 2.5 }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true }, x: { display: false } } }
    }));

    SGTI.syncChartsTheme();
});
</script>
</body>
</html>
