<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('investimentos.php');
$tenant_id  = $user['tenant_id'];
$user_id    = $user['id'];
$user_nivel = $user['nivel'];
$user_name  = $user['name'];
$user_setor = $user['setor'];
$permissoesUsuarioLogado = $user['permissoes'];

$allowedStatuses = ['Pendente', 'Em Análise', 'Concluído', 'Recusado'];
$mensagem = '';
$erro = '';

// --- PROCESSAMENTO DE AÇÕES ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido. Recarregue a página.';
    } else {
        $acao = sgti_post_str('acao');

        // 1. Cadastro de novo investimento (força setor para gerente/usuário no servidor + tenant_id)
        if ($acao === 'novo_investimento') {
            $setor = ($user_nivel === 'gerente' || $user_nivel === 'usuario') ? $user_setor : sgti_post_str('setor_inv');
            $local = sgti_post_str('local_inv');
            $motivo = sgti_post_str('motivo_inv');

            $materiais = isset($_POST['material_inv']) && is_array($_POST['material_inv']) ? $_POST['material_inv'] : [];
            $quantidades = isset($_POST['qtd_inv']) && is_array($_POST['qtd_inv']) ? $_POST['qtd_inv'] : [];

            if ($setor !== '' && $local !== '' && $motivo !== '' && !empty($materiais)) {
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare(
                        "INSERT INTO investimentos (tenant_id, usuario_id, usuario_nome, setor, local_nome, material, quantidade, motivo, status, data_solicitacao)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pendente', NOW())"
                    );
                    $inseridos = 0;
                    foreach ($materiais as $index => $matRaw) {
                        $material = trim((string)$matRaw);
                        $qtd = (int)($quantidades[$index] ?? 1);
                        if ($material !== '' && $qtd > 0) {
                            $stmt->execute([$tenant_id, $user_id, $user_name, $setor, $local, $material, $qtd, $motivo]);
                            $inseridos++;
                        }
                    }
                    $pdo->commit();
                    $mensagem = $inseridos > 0
                        ? "Solicitação(ões) de material registrada(s) com sucesso!"
                        : "Nenhum item válido foi informado.";
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI novo_investimento error: ' . $e->getMessage());
                    $erro = 'Erro ao registrar a solicitação no banco de dados.';
                }
            } else {
                $erro = 'Todos os campos obrigatórios devem ser preenchidos.';
            }
        }

        // 2. Editar solicitação existente (escopo tenant + perfil)
        if ($acao === 'editar_solicitacao') {
            $id_sol   = sgti_post_int('id_solicitacao') ?? 0;
            $material = sgti_post_str('material');
            $qtd      = sgti_post_int('quantidade') ?? 0;
            $motivo   = sgti_post_str('motivo');
            $local    = sgti_post_str('local_nome');

            if ($id_sol > 0 && $material !== '' && $qtd > 0) {
                try {
                    $chk = $pdo->prepare("SELECT usuario_id, setor, status FROM investimentos WHERE id = ? AND tenant_id = ? LIMIT 1");
                    $chk->execute([$id_sol, $tenant_id]);
                    $sol_atual = $chk->fetch();

                    if ($sol_atual && $sol_atual['status'] !== 'Concluído') {
                        $podeEditar = ($user_nivel === 'admin' || $user_nivel === 'tecnico')
                            || ((int)$sol_atual['usuario_id'] === $user_id)
                            || ($user_nivel === 'gerente' && (string)$sol_atual['setor'] === $user_setor);

                        if ($podeEditar) {
                            $pdo->prepare("UPDATE investimentos SET material = ?, quantidade = ?, motivo = ?, local_nome = ? WHERE id = ? AND tenant_id = ?")
                                ->execute([$material, $qtd, $motivo, $local, $id_sol, $tenant_id]);
                            $mensagem = 'Solicitação de material atualizada com sucesso!';
                        } else {
                            $erro = 'Você não tem permissão para editar esta solicitação.';
                        }
                    } else {
                        $erro = 'Pedidos concluídos não podem ser editados para manter a integridade do estoque.';
                    }
                } catch (PDOException $e) {
                    error_log('SGTI editar_solicitacao error: ' . $e->getMessage());
                    $erro = 'Erro ao atualizar a solicitação.';
                }
            } else {
                $erro = 'Informe os dados corretamente para atualizar a solicitação.';
            }
        }

        // 3. Ações administrativas (Apenas Admin ou Técnico do mesmo Tenant)
        if ($user_nivel === 'admin' || $user_nivel === 'tecnico') {
            if ($acao === 'atualizar_investimento') {
                $id_inv     = sgti_post_int('id_inv') ?? 0;
                $status_inv = sgti_post_str('status_inv');
                $valor_inv  = sgti_parse_brl($_POST['valor_inv'] ?? 0);
                $nota_inv   = sgti_post_str('nota_inv');
                $data_conc  = ($status_inv === 'Concluído') ? date('Y-m-d H:i:s') : null;

                if ($id_inv > 0 && in_array($status_inv, $allowedStatuses, true)) {
                    $pdo->beginTransaction();
                    try {
                        $stmtInv = $pdo->prepare("SELECT material, quantidade, status FROM investimentos WHERE id = ? AND tenant_id = ? FOR UPDATE");
                        $stmtInv->execute([$id_inv, $tenant_id]);
                        $originalInv = $stmtInv->fetch();

                        if (!$originalInv) {
                            $pdo->rollBack();
                            $erro = 'Solicitação não encontrada.';
                        } else {
                            $pdo->prepare("UPDATE investimentos SET status = ?, valor_investido = ?, nota_observacao = ?, data_conclusao = ? WHERE id = ? AND tenant_id = ?")
                                ->execute([$status_inv, $valor_inv, $nota_inv, $data_conc, $id_inv, $tenant_id]);

                            if ($status_inv === 'Concluído' && $originalInv['status'] !== 'Concluído') {
                                $materialNome = trim((string)$originalInv['material']);
                                $qtdAdicionar = (int)$originalInv['quantidade'];
                                $custoUnitarioLote = ($qtdAdicionar > 0) ? ($valor_inv / $qtdAdicionar) : 0.0;

                                $stmtEstoque = $pdo->prepare("SELECT id, quantidade, valor_unitario FROM estoque WHERE tenant_id = ? AND LOWER(nome) = LOWER(?) LIMIT 1 FOR UPDATE");
                                $stmtEstoque->execute([$tenant_id, $materialNome]);
                                $produtoEstoque = $stmtEstoque->fetch();

                                if ($produtoEstoque) {
                                    $qtdAntiga = (int)$produtoEstoque['quantidade'];
                                    $custoAntigo = (float)$produtoEstoque['valor_unitario'];
                                    $novaQuantidade = $qtdAntiga + $qtdAdicionar;
                                    $novoCustoUnitario = ($novaQuantidade > 0)
                                        ? (($qtdAntiga * $custoAntigo) + $valor_inv) / $novaQuantidade
                                        : 0.0;

                                    $pdo->prepare("UPDATE estoque SET quantidade = ?, valor_unitario = ? WHERE id = ? AND tenant_id = ?")
                                        ->execute([$novaQuantidade, $novoCustoUnitario, (int)$produtoEstoque['id'], $tenant_id]);
                                } else {
                                    $pdo->prepare("INSERT INTO estoque (tenant_id, nome, quantidade, valor_unitario, tipo) VALUES (?, ?, ?, ?, 'Consumo')")
                                        ->execute([$tenant_id, $materialNome, $qtdAdicionar, $custoUnitarioLote]);
                                }
                            }
                            $pdo->commit();
                            $mensagem = 'Investimento atualizado e integrado ao estoque com sucesso!';
                        }
                    } catch (PDOException $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        error_log('SGTI atualizar_investimento error: ' . $e->getMessage());
                        $erro = 'Erro ao processar atualização e integração ao estoque.';
                    }
                }
            } elseif ($acao === 'excluir_investimento' && $user_nivel === 'admin') {
                $id_del = sgti_post_int('id') ?? 0;
                if ($id_del > 0) {
                    $pdo->prepare("DELETE FROM investimentos WHERE id = ? AND tenant_id = ?")->execute([$id_del, $tenant_id]);
                    $mensagem = 'Solicitação excluída com sucesso.';
                }
            }
        }
    }
}

// --- BUSCA DE DADOS (Isolada por Tenant e Perfil) ---
$stmtSet = $pdo->prepare("SELECT id, nome FROM setores WHERE tenant_id = ? ORDER BY nome");
$stmtSet->execute([$tenant_id]);
$listaSetores = $stmtSet->fetchAll();

$stmtEst = $pdo->prepare("SELECT nome, quantidade, tipo FROM estoque WHERE tenant_id = ? ORDER BY nome ASC");
$stmtEst->execute([$tenant_id]);
$estoqueAtual = $stmtEst->fetchAll();

$listaInvestimentos = [];
$investimentoTotal = 0.0;
$invStatusLabels = [];
$invStatusData = [];
$invSetorLabels = [];
$invSetorData = [];

try {
    if ($user_nivel === 'usuario') {
        $stmtList = $pdo->prepare("SELECT * FROM investimentos WHERE tenant_id = ? AND usuario_id = ? ORDER BY FIELD(status, 'Pendente', 'Em Análise', 'Concluído', 'Recusado'), data_solicitacao DESC");
        $stmtList->execute([$tenant_id, $user_id]);
        $listaInvestimentos = $stmtList->fetchAll();
    } elseif ($user_nivel === 'gerente') {
        $stmtList = $pdo->prepare("SELECT * FROM investimentos WHERE tenant_id = ? AND setor = ? ORDER BY FIELD(status, 'Pendente', 'Em Análise', 'Concluído', 'Recusado'), data_solicitacao DESC");
        $stmtList->execute([$tenant_id, $user_setor]);
        $listaInvestimentos = $stmtList->fetchAll();
    } else {
        $stmtList = $pdo->prepare("SELECT * FROM investimentos WHERE tenant_id = ? ORDER BY FIELD(status, 'Pendente', 'Em Análise', 'Concluído', 'Recusado'), data_solicitacao DESC");
        $stmtList->execute([$tenant_id]);
        $listaInvestimentos = $stmtList->fetchAll();
    }

    if ($user_nivel === 'admin' || $user_nivel === 'tecnico') {
        $stmtTot = $pdo->prepare("SELECT COALESCE(SUM(valor_investido), 0) FROM investimentos WHERE tenant_id = ? AND status = 'Concluído'");
        $stmtTot->execute([$tenant_id]);
        $investimentoTotal = (float)($stmtTot->fetchColumn() ?: 0);

        $stmtSc = $pdo->prepare("SELECT status, COUNT(*) AS qtd FROM investimentos WHERE tenant_id = ? GROUP BY status");
        $stmtSc->execute([$tenant_id]);
        foreach ($stmtSc->fetchAll() as $r) {
            $invStatusLabels[] = (string)$r['status'];
            $invStatusData[]   = (int)$r['qtd'];
        }

        $stmtIs = $pdo->prepare("SELECT setor, COALESCE(SUM(valor_investido), 0) AS total FROM investimentos WHERE tenant_id = ? AND status = 'Concluído' AND valor_investido > 0 GROUP BY setor ORDER BY total DESC LIMIT 10");
        $stmtIs->execute([$tenant_id]);
        foreach ($stmtIs->fetchAll() as $r) {
            $invSetorLabels[] = (string)$r['setor'];
            $invSetorData[]   = (float)$r['total'];
        }
    }
} catch (PDOException $e) {
    error_log('SGTI investimentos query error: ' . $e->getMessage());
    $erro = 'Erro ao carregar dados de investimentos.';
}

sgti_render_head('CapEx & Materiais', ['charts' => true]);
sgti_render_sidebar('investimentos.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('CapEx & Requisições de Materiais', $user, 'Suprimentos & Custos');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">CapEx &amp; Solicitações de Materiais</h1>
        <p class="sgti-page-subtitle">
            Painel de Compras &bull; Acesso: <strong><?= sgti_e(ucfirst($user_nivel)) ?></strong>
            <?= $user_nivel === 'gerente' ? ' &bull; Setor: <strong>' . sgti_e($user_setor) . '</strong>' : '' ?>
        </p>
    </div>
    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalNovoInvestimento">
        <i class="bi bi-plus-lg me-1"></i> Solicitar Material
    </button>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
<div class="row g-3 mb-3">
    <div class="col-12 col-md-4">
        <div class="sgti-kpi-card kpi-success d-flex flex-column justify-content-center">
            <span class="sgti-kpi-label">Total Investido (Concluídos)</span>
            <p class="sgti-kpi-value font-mono-erp">R$ <?= sgti_format_brl($investimentoTotal) ?></p>
            <div class="sgti-kpi-meta">Integrado automaticamente ao saldo de estoque</div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-md-4">
        <div class="card h-100">
            <div class="card-header"><span>Status das Solicitações</span></div>
            <div class="card-body"><div style="height: 160px;"><canvas id="chartInvStatus"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-md-4">
        <div class="card h-100">
            <div class="card-header"><span>Top Setores (R$)</span></div>
            <div class="card-body"><div style="height: 160px;"><canvas id="chartInvSetor"></canvas></div></div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card mb-3 no-print">
    <div class="card-body py-2">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-sm-6 col-md-3">
                <label class="form-label">Setor</label>
                <select id="filtroSetor" class="form-select form-select-sm" onchange="filtrarTabela()">
                    <option value="">Todos os Setores</option>
                    <?php foreach ($listaSetores as $s): ?>
                        <option value="<?= sgti_e($s['nome']) ?>"><?= sgti_e($s['nome']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-sm-6 col-md-3">
                <label class="form-label">Status</label>
                <select id="filtroStatus" class="form-select form-select-sm" onchange="filtrarTabela()">
                    <option value="">Todos os Status</option>
                    <option value="PENDENTE">Pendente</option>
                    <option value="EM ANÁLISE">Em Análise</option>
                    <option value="CONCLUÍDO">Concluído</option>
                    <option value="RECUSADO">Recusado</option>
                </select>
            </div>
            <div class="col-12 col-sm-6 col-md-3">
                <label class="form-label">Mês de Referência</label>
                <input type="month" id="filtroData" class="form-control form-control-sm" onchange="filtrarTabela()">
            </div>
            <div class="col-12 col-sm-6 col-md-3 d-flex gap-2">
                <button type="button" class="btn btn-outline-success btn-sm w-100" onclick="SGTI.exportTableToExcel('tabelaDados', 'CapEx_Materiais', true)">
                    <i class="bi bi-file-earmark-excel me-1"></i> Excel
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm w-100" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Imprimir
                </button>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span><i class="bi bi-table me-1"></i> Requisições Registradas (<?= count($listaInvestimentos) ?>)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-striped table-hover align-middle" id="tabelaDados">
            <thead>
                <tr>
                    <th>Solicitante / Data</th>
                    <th>Item Requisitado / Setor</th>
                    <th class="text-center">Qtd</th>
                    <th>Status</th>
                    <th class="text-end">Valor Investido</th>
                    <th class="text-end no-print">Ações</th>
                </tr>
            </thead>
            <tbody id="corpoTabela">
                <?php if (empty($listaInvestimentos)): ?>
                    <tr><td colspan="6" class="text-center py-4 text-muted">Nenhuma solicitação registrada.</td></tr>
                <?php else: ?>
                    <?php
                    $badgeMap = [
                        'Pendente'   => 'badge-soft-warning',
                        'Em Análise' => 'badge-soft-primary',
                        'Concluído'  => 'badge-soft-success',
                        'Recusado'   => 'badge-soft-danger',
                    ];
                    foreach ($listaInvestimentos as $inv):
                        $statusUpper = sgti_upper((string)$inv['status']);
                        $dataMes = date('Y-m', strtotime((string)$inv['data_solicitacao']));
                    ?>
                    <tr data-setor="<?= sgti_e($inv['setor']) ?>" data-status="<?= sgti_e($statusUpper) ?>" data-mes="<?= sgti_e($dataMes) ?>">
                        <td>
                            <div class="fw-semibold"><?= sgti_e($inv['usuario_nome']) ?></div>
                            <small class="text-muted"><?= date('d/m/Y', strtotime((string)$inv['data_solicitacao'])) ?></small>
                        </td>
                        <td>
                            <div class="fw-semibold" style="color: var(--sgti-primary);"><?= sgti_e($inv['material']) ?></div>
                            <small class="text-muted"><?= sgti_e($inv['setor']) ?> &bull; <?= sgti_e($inv['local_nome']) ?></small>
                        </td>
                        <td class="text-center fw-semibold font-mono-erp"><?= (int)$inv['quantidade'] ?></td>
                        <td><span class="badge <?= $badgeMap[$inv['status']] ?? 'badge-soft-neutral' ?>"><?= sgti_e($statusUpper) ?></span></td>
                        <td class="text-end font-mono-erp fw-semibold">
                            <?php if ($user_nivel === 'gerente'): ?>
                                ---
                            <?php else: ?>
                                <?= (float)$inv['valor_investido'] > 0 ? 'R$ ' . sgti_format_brl($inv['valor_investido']) : '---' ?>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap no-print">
                            <?php if ($inv['status'] !== 'Concluído' && ($user_nivel === 'admin' || $user_nivel === 'tecnico' || (int)$inv['usuario_id'] === $user_id)): ?>
                                <button type="button" class="btn btn-sm btn-outline-warning btn-editar-sol"
                                        data-sol="<?= sgti_e(sgti_json($inv)) ?>"
                                        data-bs-toggle="modal" data-bs-target="#modalEditarSolicitacao" title="Editar">
                                    <i class="bi bi-pencil-square"></i>
                                </button>
                            <?php endif; ?>

                            <?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
                                <button type="button" class="btn btn-sm btn-outline-primary btn-gerir"
                                        data-inv="<?= sgti_e(sgti_json($inv)) ?>"
                                        data-bs-toggle="modal" data-bs-target="#modalGerenciarInvestimento" title="Analisar / Aprovar">
                                    <i class="bi bi-sliders"></i>
                                </button>
                                <?php if ($user_nivel === 'admin'): ?>
                                    <form method="POST" class="d-inline" data-confirm="Tem certeza que deseja excluir esta solicitação?">
                                        <?= sgti_csrf_field() ?>
                                        <input type="hidden" name="acao" value="excluir_investimento">
                                        <input type="hidden" name="id" value="<?= (int)$inv['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash3"></i></button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL CADASTRAR REQUISIÇÃO -->
<div class="modal fade" id="modalNovoInvestimento" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="novo_investimento">
                <div class="modal-header">
                    <h5 class="modal-title">Solicitar Material / CapEx</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label">Setor Requisitante</label>
                            <select name="setor_inv" class="form-select" required>
                                <?php if ($user_nivel === 'gerente'): ?>
                                    <option value="<?= sgti_e($user_setor) ?>"><?= sgti_e($user_setor) ?></option>
                                <?php else: ?>
                                    <?php foreach ($listaSetores as $s): ?>
                                        <option value="<?= sgti_e($s['nome']) ?>"><?= sgti_e($s['nome']) ?></option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Local / Sala de Destino</label>
                            <input type="text" name="local_inv" class="form-control" required placeholder="Ex.: Bloco B - Sala 102">
                        </div>
                    </div>

                    <div class="pt-3" style="border-top: 1px solid var(--sgti-border);">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="form-label m-0">Itens Requisitados</span>
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="adicionarNovoItemCampo()">
                                <i class="bi bi-plus-lg me-1"></i> Adicionar Item
                            </button>
                        </div>
                        <div id="containerItemMultiplo">
                            <div class="row g-2 mb-2 align-items-end item-linha">
                                <div class="col-sm-8">
                                    <label class="form-label">Descrição do Material</label>
                                    <input type="text" name="material_inv[]" class="form-control" required placeholder="Ex.: Teclado USB Padrão">
                                </div>
                                <div class="col-9 col-sm-3">
                                    <label class="form-label">Qtd.</label>
                                    <input type="number" name="qtd_inv[]" class="form-control" value="1" min="1" required>
                                </div>
                                <div class="col-3 col-sm-1">
                                    <button type="button" class="btn btn-outline-danger w-100" onclick="removerItemCampo(this)" disabled><i class="bi bi-trash3"></i></button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mt-3">
                        <label class="form-label">Justificativa da Necessidade</label>
                        <textarea name="motivo_inv" class="form-control" rows="3" required placeholder="Explique a finalidade do material solicitado..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Enviar Requisição</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL EDITAR REQUISIÇÃO -->
<div class="modal fade" id="modalEditarSolicitacao" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="editar_solicitacao">
                <input type="hidden" name="id_solicitacao" id="edit_sol_id">
                <div class="modal-header">
                    <h5 class="modal-title">Ajustar Solicitação</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Material / Item</label>
                        <input type="text" name="material" id="edit_sol_material" class="form-control" required>
                    </div>
                    <div class="row g-3">
                        <div class="col-6">
                            <label class="form-label">Quantidade</label>
                            <input type="number" name="quantidade" id="edit_sol_qtd" class="form-control" min="1" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Local Alocado</label>
                            <input type="text" name="local_nome" id="edit_sol_local" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Justificativa</label>
                            <textarea name="motivo" id="edit_sol_motivo" class="form-control" rows="3" required></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-warning">Atualizar Pedido</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
<!-- MODAL GERENCIAR STATUS (TI) -->
<div class="modal fade" id="modalGerenciarInvestimento" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="atualizar_investimento">
                <input type="hidden" name="id_inv" id="inv_id">
                <div class="modal-header">
                    <h5 class="modal-title">Análise TI &amp; Aprovação</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="p-2 px-3 mb-3 d-flex justify-content-between align-items-center rounded-1" style="background: var(--sgti-surface-alt); border: 1px solid var(--sgti-border);">
                        <span class="fw-semibold" id="inv_material"></span>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="verEstoqueRapido()">Consultar Estoque</button>
                    </div>

                    <div id="check_estoque" class="mb-3 p-2 rounded-1" style="display:none; max-height: 130px; overflow-y: auto; border: 1px solid var(--sgti-border); background: var(--sgti-surface-alt);">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Item no Estoque</th><th class="text-end">Saldo</th></tr></thead>
                            <tbody id="lista_check_estoque"></tbody>
                        </table>
                    </div>

                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label">Status do Pedido</label>
                            <select name="status_inv" id="inv_status" class="form-select" onchange="checkInvStatus()">
                                <?php foreach ($allowedStatuses as $st): ?>
                                    <option value="<?= sgti_e($st) ?>"><?= sgti_e($st) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6" id="div_valor_inv" style="display:none;">
                            <label class="form-label">Valor Investido (R$)</label>
                            <input type="text" name="valor_inv" id="inv_valor" class="form-control" placeholder="0,00">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Observações / Parecer TI</label>
                            <textarea name="nota_inv" id="inv_nota" class="form-control" rows="3"></textarea>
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

<?php sgti_render_footer(); ?>
<script>
const estoqueData = <?= sgti_json($estoqueAtual) ?>;

document.querySelectorAll('.btn-editar-sol').forEach(function (button) {
    button.addEventListener('click', function () {
        const d = JSON.parse(this.getAttribute('data-sol') || '{}');
        document.getElementById('edit_sol_id').value = d.id || '';
        document.getElementById('edit_sol_material').value = d.material || '';
        document.getElementById('edit_sol_qtd').value = d.quantidade || 1;
        document.getElementById('edit_sol_local').value = d.local_nome || '';
        document.getElementById('edit_sol_motivo').value = d.motivo || '';
    });
});

<?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
document.querySelectorAll('.btn-gerir').forEach(function (button) {
    button.addEventListener('click', function () {
        const d = JSON.parse(this.getAttribute('data-inv') || '{}');
        document.getElementById('inv_id').value = d.id || '';
        document.getElementById('inv_material').textContent = (d.quantidade || 1) + 'x ' + (d.material || '');
        document.getElementById('inv_status').value = d.status || 'Pendente';
        document.getElementById('inv_valor').value = Number(d.valor_investido) > 0 ? Number(d.valor_investido).toFixed(2).replace('.', ',') : '';
        document.getElementById('inv_nota').value = d.nota_observacao || '';
        document.getElementById('check_estoque').style.display = 'none';
        checkInvStatus();
    });
});

function verEstoqueRapido() {
    const panel = document.getElementById('check_estoque');
    const tbody = document.getElementById('lista_check_estoque');
    const materialProcurado = (document.getElementById('inv_material').textContent || '').toLowerCase();
    const itemPuro = materialProcurado.split('x ')[1] || materialProcurado;

    tbody.innerHTML = '';
    const filtrados = estoqueData.filter(function (e) {
        const nomeLower = String(e.nome || '').toLowerCase();
        return nomeLower.includes(itemPuro) || itemPuro.includes(nomeLower);
    });

    if (filtrados.length > 0) {
        filtrados.forEach(function (f) {
            const tr = document.createElement('tr');
            const cls = Number(f.quantidade) < 1 ? 'text-danger' : 'text-success';
            tr.innerHTML = '<td>' + SGTI.escapeHtml(f.nome) + '</td><td class="text-end fw-semibold ' + cls + '">' + Number(f.quantidade) + '</td>';
            tbody.appendChild(tr);
        });
    } else {
        tbody.innerHTML = '<tr><td colspan="2" class="text-center text-muted small">Nenhum item similar no estoque.</td></tr>';
    }
    panel.style.display = panel.style.display === 'none' ? 'block' : 'none';
}

function checkInvStatus() {
    const div = document.getElementById('div_valor_inv');
    if (div) div.style.display = document.getElementById('inv_status').value === 'Concluído' ? 'block' : 'none';
}
<?php endif; ?>

function adicionarNovoItemCampo() {
    const container = document.getElementById('containerItemMultiplo');
    const novoCampo = document.createElement('div');
    novoCampo.className = 'row g-2 mb-2 align-items-end item-linha';
    novoCampo.innerHTML =
        '<div class="col-sm-8"><input type="text" name="material_inv[]" class="form-control" required placeholder="Descrição do item adicional"></div>' +
        '<div class="col-9 col-sm-3"><input type="number" name="qtd_inv[]" class="form-control" value="1" min="1" required></div>' +
        '<div class="col-3 col-sm-1"><button type="button" class="btn btn-outline-danger w-100" onclick="removerItemCampo(this)"><i class="bi bi-trash3"></i></button></div>';
    container.appendChild(novoCampo);
    validarRemocaoBotoes();
}

function removerItemCampo(btn) {
    btn.closest('.item-linha').remove();
    validarRemocaoBotoes();
}

function validarRemocaoBotoes() {
    const lines = document.querySelectorAll('.item-linha');
    lines.forEach(function (linha) {
        const btn = linha.querySelector('button');
        if (btn) btn.disabled = (lines.length === 1);
    });
}

function filtrarTabela() {
    const s_setor  = document.getElementById('filtroSetor').value;
    const s_status = document.getElementById('filtroStatus').value;
    const s_data   = document.getElementById('filtroData').value;
    document.querySelectorAll('#corpoTabela tr[data-status]').forEach(function (row) {
        const okSetor  = !s_setor  || row.dataset.setor === s_setor;
        const okStatus = !s_status || row.dataset.status === s_status;
        const okData   = !s_data   || row.dataset.mes === s_data;
        row.style.display = (okSetor && okStatus && okData) ? '' : 'none';
    });
}

<?php if ($user_nivel === 'admin' || $user_nivel === 'tecnico'): ?>
document.addEventListener('DOMContentLoaded', function () {
    const p = SGTI.palette;

    if (document.getElementById('chartInvStatus')) {
        SGTI.registerChart('invStatus', new Chart(document.getElementById('chartInvStatus'), {
            type: 'doughnut',
            data: {
                labels: <?= sgti_json($invStatusLabels) ?>,
                datasets: [{ data: <?= sgti_json($invStatusData) ?>, backgroundColor: [p.warning, p.primary, p.success, p.danger], borderWidth: 1 }]
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '66%', plugins: { legend: { position: 'right', labels: { boxWidth: 10 } } } }
        }));
    }

    if (document.getElementById('chartInvSetor')) {
        SGTI.registerChart('invSetor', new Chart(document.getElementById('chartInvSetor'), {
            type: 'bar',
            data: {
                labels: <?= sgti_json($invSetorLabels) ?>,
                datasets: [{ label: 'R$', data: <?= sgti_json($invSetorData) ?>, backgroundColor: p.primary, borderRadius: 3 }]
            },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { grid: { display: false } }, y: { beginAtZero: true } } }
        }));
    }

    SGTI.syncChartsTheme();
});
<?php endif; ?>
</script>
</body>
</html>
