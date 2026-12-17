<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('ativos_fisicos.php');
$tenant_id  = $user['tenant_id'];
$user_name  = $user['name'];
$user_nivel = $user['nivel'];
$permissoesUsuarioLogado = $user['permissoes'];
$podeOperar = ($user_nivel === 'admin' || $user_nivel === 'tecnico');

// Popula catálogo inicial do tenant apenas se vazio
try {
    $stmtCatCnt = $pdo->prepare("SELECT COUNT(*) FROM equipamentos_catalogo WHERE tenant_id = ?");
    $stmtCatCnt->execute([$tenant_id]);
    if ((int)$stmtCatCnt->fetchColumn() === 0) {
        $itensIniciais = [
            'Notebook', 'Carregador do Notebook', 'Mouse', 'Mouse Pad',
            'Roteador', 'Fonte', 'Cabo de Internet', 'Zebra',
            'Estabilizador', 'Extensão', 'Outros Cabos',
        ];
        $stmtIns = $pdo->prepare("INSERT IGNORE INTO equipamentos_catalogo (tenant_id, nome) VALUES (?, ?)");
        foreach ($itensIniciais as $item) {
            $stmtIns->execute([$tenant_id, $item]);
        }
    }
} catch (PDOException $e) {
    error_log('SGTI ativos seed error: ' . $e->getMessage());
}

$mensagem = '';
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!$podeOperar) {
        $erro = 'Apenas administradores e técnicos podem registrar ou alterar movimentações de ativos.';
    } elseif (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido.';
    } else {
        $acao = sgti_post_str('acao');

        if ($acao === 'cadastrar_equipamento') {
            $novoNome = sgti_post_str('nome_equipamento');
            if ($novoNome !== '') {
                try {
                    $pdo->prepare("INSERT INTO equipamentos_catalogo (tenant_id, nome) VALUES (?, ?)")->execute([$tenant_id, $novoNome]);
                    $mensagem = "Equipamento '{$novoNome}' adicionado ao catálogo!";
                } catch (PDOException $e) {
                    $erro = 'Este equipamento já está cadastrado na lista.';
                }
            } else {
                $erro = 'Digite um nome válido para o equipamento.';
            }
        } elseif ($acao === 'nova_saida') {
            $liberado_por         = sgti_post_str('liberado_por', $user_name) ?: $user_name;
            $disponibilizado_para = sgti_post_str('disponibilizado_para');
            $observacoes          = sgti_post_str('observacoes');

            $itensSelecionados = [];
            if (isset($_POST['equipamento']) && is_array($_POST['equipamento'])) {
                foreach ($_POST['equipamento'] as $eqRaw) {
                    $eq = trim((string)$eqRaw);
                    if ($eq === '') continue;
                    $hash = md5($eq);
                    $qtd = (int)($_POST['qtd_' . $hash] ?? 1);
                    if ($qtd > 0) {
                        $itensSelecionados[] = ['nome' => $eq, 'quantidade' => $qtd];
                    }
                }
            }

            if ($disponibilizado_para !== '' && !empty($itensSelecionados)) {
                $pdo->prepare("INSERT INTO ativos_movimentacoes (tenant_id, liberado_por, disponibilizado_para, equipamentos, observacoes, status) VALUES (?, ?, ?, ?, ?, 'Ativo')")
                    ->execute([$tenant_id, $liberado_por, $disponibilizado_para, json_encode($itensSelecionados, JSON_UNESCAPED_UNICODE), $observacoes]);
                $mensagem = 'Operação de saída registrada com sucesso!';
            } else {
                $erro = 'Selecione ao menos um equipamento e informe o destinatário.';
            }
        } elseif ($acao === 'registrar_devolucao') {
            $mov_id        = sgti_post_int('mov_id') ?? 0;
            $devolvido_por = sgti_post_str('devolvido_por');
            if ($mov_id > 0 && $devolvido_por !== '') {
                $pdo->prepare("UPDATE ativos_movimentacoes SET status = 'Concluído', data_devolucao = NOW(), devolvido_por = ? WHERE id = ? AND tenant_id = ?")
                    ->execute([$devolvido_por, $mov_id, $tenant_id]);
                $mensagem = 'Devolução registrada e operação concluída!';
            } else {
                $erro = 'Informe o nome da pessoa que realizou a devolução.';
            }
        } elseif ($acao === 'editar_historico') {
            $mov_id    = sgti_post_int('mov_id') ?? 0;
            $para      = sgti_post_str('disponibilizado_para');
            $liberado  = sgti_post_str('liberado_por');
            $devolvido = sgti_post_str('devolvido_por');
            $obs       = sgti_post_str('observacoes');
            if ($mov_id > 0 && $para !== '' && $liberado !== '') {
                $pdo->prepare("UPDATE ativos_movimentacoes SET disponibilizado_para = ?, liberado_por = ?, devolvido_por = ?, observacoes = ? WHERE id = ? AND tenant_id = ?")
                    ->execute([$para, $liberado, $devolvido, $obs, $mov_id, $tenant_id]);
                $mensagem = 'Registro do histórico atualizado com sucesso!';
            }
        } elseif ($acao === 'apagar_historico') {
            $mov_id = sgti_post_int('mov_id') ?? 0;
            if ($mov_id > 0) {
                $pdo->prepare("DELETE FROM ativos_movimentacoes WHERE id = ? AND tenant_id = ?")->execute([$mov_id, $tenant_id]);
                $mensagem = 'Registro apagado do histórico!';
            }
        }
    }
}

$stmtEq = $pdo->prepare("SELECT nome FROM equipamentos_catalogo WHERE tenant_id = ? ORDER BY nome ASC");
$stmtEq->execute([$tenant_id]);
$listaEquipamentosCadastrados = $stmtEq->fetchAll(PDO::FETCH_COLUMN);

$stmtAt = $pdo->prepare("SELECT * FROM ativos_movimentacoes WHERE tenant_id = ? AND status = 'Ativo' ORDER BY id DESC");
$stmtAt->execute([$tenant_id]);
$listaEmprestimosAtivos = $stmtAt->fetchAll();

$stmtHi = $pdo->prepare("SELECT * FROM ativos_movimentacoes WHERE tenant_id = ? AND status IN ('Concluído', 'Concluido') ORDER BY id DESC");
$stmtHi->execute([$tenant_id]);
$listaHistoricoConcluido = $stmtHi->fetchAll();

sgti_render_head('Ativos Físicos', ['datatables' => true]);
sgti_render_sidebar('ativos_fisicos.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Gerência de Ativos Físicos', $user, 'Patrimônio & Ativos');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Gerência de Ativos Físicos</h1>
        <p class="sgti-page-subtitle">Controle de empréstimos, saídas, termos de responsabilidade e devoluções</p>
    </div>
    <?php if ($podeOperar): ?>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalNovoEquipamentoCatalogo">
            <i class="bi bi-plus-lg me-1"></i> Novo Equipamento
        </button>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalNovaSaida">
            <i class="bi bi-box-arrow-up-right me-1"></i> Registrar Saída
        </button>
    </div>
    <?php endif; ?>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<ul class="nav nav-tabs mb-3" id="tabAtivos" role="tablist">
    <li class="nav-item">
        <button class="nav-link active" id="tab-operacoes-tab" data-bs-toggle="tab" data-bs-target="#tab-operacoes" type="button">
            <i class="bi bi-clock-history me-1"></i> Operações em Aberto (<?= count($listaEmprestimosAtivos) ?>)
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link" id="tab-historico-tab" data-bs-toggle="tab" data-bs-target="#tab-historico" type="button">
            <i class="bi bi-journal-check me-1"></i> Histórico Concluído (<?= count($listaHistoricoConcluido) ?>)
        </button>
    </li>
</ul>

<div class="tab-content" id="tabAtivosContent">
    <!-- ABA 1: EMPRÉSTIMOS ATIVOS -->
    <div class="tab-pane fade show active" id="tab-operacoes">
        <div class="card">
            <div class="card-body p-3">
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="15">
                        <thead>
                            <tr>
                                <th>Data / Hora Saída</th>
                                <th>Disponibilizado Para</th>
                                <th>Equipamentos / Qtd</th>
                                <th>Liberado Por</th>
                                <th>Status</th>
                                <th class="text-end">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($listaEmprestimosAtivos)): ?>
                                <tr><td colspan="6" class="text-center py-4 text-muted">Nenhum empréstimo ativo pendente.</td></tr>
                            <?php else: ?>
                                <?php foreach ($listaEmprestimosAtivos as $r):
                                    $itens = json_decode((string)($r['equipamentos'] ?? '[]'), true) ?: [];
                                ?>
                                <tr>
                                    <td class="font-mono-erp text-nowrap"><?= date('d/m/Y H:i', strtotime((string)$r['data_saida'])) ?></td>
                                    <td class="fw-semibold" style="color: var(--sgti-primary);"><?= sgti_e($r['disponibilizado_para']) ?></td>
                                    <td>
                                        <ul class="list-unstyled m-0 small">
                                            <?php foreach ($itens as $it): ?>
                                                <li><i class="bi bi-check2-square text-muted me-1"></i><strong><?= (int)($it['quantidade'] ?? 1) ?>x</strong> <?= sgti_e($it['nome'] ?? '') ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </td>
                                    <td class="text-muted"><?= sgti_e($r['liberado_por']) ?></td>
                                    <td><span class="badge badge-soft-warning">Empréstimo Ativo</span></td>
                                    <td class="text-end text-nowrap">
                                        <a href="imprimir_termo.php?id=<?= (int)$r['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="Imprimir Termo">
                                            <i class="bi bi-printer"></i>
                                        </a>
                                        <?php if ($podeOperar): ?>
                                        <button type="button" class="btn btn-sm btn-success btn-devolucao"
                                                data-id="<?= (int)$r['id'] ?>"
                                                data-nome="<?= sgti_e($r['disponibilizado_para']) ?>"
                                                data-bs-toggle="modal" data-bs-target="#modalDevolucao">
                                            <i class="bi bi-box-arrow-in-down me-1"></i> Devolução
                                        </button>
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
    </div>

    <!-- ABA 2: HISTÓRICO CONCLUÍDO -->
    <div class="tab-pane fade" id="tab-historico">
        <div class="card">
            <div class="card-body p-3">
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="15">
                        <thead>
                            <tr>
                                <th>Data Saída</th>
                                <th>Data Devolução</th>
                                <th>Disponibilizado Para</th>
                                <th>Itens Devolvidos</th>
                                <th>Devolvido Por</th>
                                <th>Liberado Por</th>
                                <th class="text-end">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($listaHistoricoConcluido)): ?>
                                <tr><td colspan="7" class="text-center py-4 text-muted">Nenhum histórico de devolução registrado ainda.</td></tr>
                            <?php else: ?>
                                <?php foreach ($listaHistoricoConcluido as $h):
                                    $itensH = json_decode((string)($h['equipamentos'] ?? '[]'), true) ?: [];
                                ?>
                                <tr>
                                    <td class="font-mono-erp text-muted"><?= date('d/m/Y H:i', strtotime((string)$h['data_saida'])) ?></td>
                                    <td class="font-mono-erp text-muted"><?= !empty($h['data_devolucao']) ? date('d/m/Y H:i', strtotime((string)$h['data_devolucao'])) : 'N/A' ?></td>
                                    <td class="fw-semibold"><?= sgti_e($h['disponibilizado_para']) ?></td>
                                    <td>
                                        <ul class="list-unstyled m-0 small">
                                            <?php foreach ($itensH as $it): ?>
                                                <li><i class="bi bi-check-all text-success me-1"></i><strong><?= (int)($it['quantidade'] ?? 1) ?>x</strong> <?= sgti_e($it['nome'] ?? '') ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </td>
                                    <td class="fw-semibold text-success"><?= sgti_e($h['devolvido_por'] ?: 'N/A') ?></td>
                                    <td class="text-muted"><?= sgti_e($h['liberado_por']) ?></td>
                                    <td class="text-end text-nowrap">
                                        <a href="imprimir_termo.php?id=<?= (int)$h['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="Imprimir Termo">
                                            <i class="bi bi-printer"></i>
                                        </a>
                                        <?php if ($podeOperar): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary btn-edit-hist"
                                                data-hist="<?= sgti_e(sgti_json($h)) ?>"
                                                data-bs-toggle="modal" data-bs-target="#modalEditarHistorico" title="Editar">
                                            <i class="bi bi-pencil-square"></i>
                                        </button>
                                        <form method="POST" class="d-inline" data-confirm="Tem certeza que deseja apagar este registro do histórico?">
                                            <?= sgti_csrf_field() ?>
                                            <input type="hidden" name="acao" value="apagar_historico">
                                            <input type="hidden" name="mov_id" value="<?= (int)$h['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash3"></i></button>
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
    </div>
</div>

<!-- MODAL CADASTRAR NOVO EQUIPAMENTO -->
<div class="modal fade" id="modalNovoEquipamentoCatalogo" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="cadastrar_equipamento">
                <div class="modal-header">
                    <h5 class="modal-title">Adicionar Equipamento ao Catálogo</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label">Nome do Equipamento / Ativo</label>
                    <input type="text" name="nome_equipamento" class="form-control" required placeholder="Ex.: Dockstation Dell / Monitor 24'' / Scanner">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Cadastrar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL REGISTRAR SAÍDA -->
<div class="modal fade" id="modalNovaSaida" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="nova_saida">
                <div class="modal-header">
                    <h5 class="modal-title">Registrar Saída de Equipamentos</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label">Disponibilizado Para (Destinatário / Setor)</label>
                            <input type="text" name="disponibilizado_para" class="form-control" required placeholder="Ex.: Sala 02 / Nome do colaborador">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Liberado Por (Técnico / TI)</label>
                            <input type="text" name="liberado_por" class="form-control" value="<?= sgti_e($user_name) ?>" required>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label class="form-label m-0">Selecione os Equipamentos e Quantidades</label>
                        <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none" data-bs-toggle="modal" data-bs-target="#modalNovoEquipamentoCatalogo">+ Adicionar Outro</button>
                    </div>

                    <div class="p-2 mb-3 rounded-1" style="background: var(--sgti-surface-alt); border: 1px solid var(--sgti-border); max-height: 240px; overflow-y: auto;">
                        <div class="row g-2">
                            <?php foreach ($listaEquipamentosCadastrados as $eq):
                                $hash = md5((string)$eq);
                            ?>
                            <div class="col-12 col-md-6">
                                <div class="d-flex align-items-center justify-content-between p-2 rounded-1" style="background: var(--sgti-surface); border: 1px solid var(--sgti-border);">
                                    <div class="form-check m-0">
                                        <input class="form-check-input chk-ativo-eq" type="checkbox" name="equipamento[]"
                                               value="<?= sgti_e($eq) ?>" id="chk_<?= $hash ?>" data-hash="<?= $hash ?>">
                                        <label class="form-check-label small fw-semibold" for="chk_<?= $hash ?>"><?= sgti_e($eq) ?></label>
                                    </div>
                                    <div style="width: 72px;">
                                        <input type="number" name="qtd_<?= $hash ?>" id="qtd_<?= $hash ?>" class="form-control form-control-sm text-center" value="1" min="1" disabled>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div>
                        <label class="form-label">Observações / Nº de Série</label>
                        <textarea name="observacoes" class="form-control" rows="2" placeholder="Opcional: patrimônio, número de série ou estado do equipamento"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Registro de Saída</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL REGISTRAR DEVOLUÇÃO -->
<div class="modal fade" id="modalDevolucao" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="registrar_devolucao">
                <input type="hidden" name="mov_id" id="dev_mov_id">
                <div class="modal-header">
                    <h5 class="modal-title">Confirmar Devolução</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-3">Registrando retorno dos ativos com: <strong id="lbl_destinatario"></strong></p>
                    <label class="form-label">Devolvido Por (Nome do Responsável)</label>
                    <input type="text" name="devolvido_por" class="form-control" required placeholder="Nome de quem entregou os equipamentos">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-success">Confirmar Devolução</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL EDITAR HISTÓRICO -->
<div class="modal fade" id="modalEditarHistorico" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="editar_historico">
                <input type="hidden" name="mov_id" id="edit_mov_id">
                <div class="modal-header">
                    <h5 class="modal-title">Editar Registro do Histórico</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Disponibilizado Para</label>
                        <input type="text" name="disponibilizado_para" id="edit_para" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Liberado Por</label>
                        <input type="text" name="liberado_por" id="edit_liberado" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Devolvido Por</label>
                        <input type="text" name="devolvido_por" id="edit_devolvido" class="form-control">
                    </div>
                    <div>
                        <label class="form-label">Observações</label>
                        <textarea name="observacoes" id="edit_obs" class="form-control" rows="2"></textarea>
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

<?php sgti_render_footer(['datatables' => true]); ?>
<script>
document.addEventListener('change', function (e) {
    const chk = e.target.closest('.chk-ativo-eq');
    if (!chk) return;
    const qtd = document.getElementById('qtd_' + chk.dataset.hash);
    if (qtd) qtd.disabled = !chk.checked;
});

document.addEventListener('click', function (e) {
    const devBtn = e.target.closest('.btn-devolucao');
    if (devBtn) {
        document.getElementById('dev_mov_id').value = devBtn.dataset.id || '';
        document.getElementById('lbl_destinatario').textContent = devBtn.dataset.nome || '';
        return;
    }
    const editBtn = e.target.closest('.btn-edit-hist');
    if (editBtn) {
        const h = JSON.parse(editBtn.dataset.hist || '{}');
        document.getElementById('edit_mov_id').value = h.id || '';
        document.getElementById('edit_para').value = h.disponibilizado_para || '';
        document.getElementById('edit_liberado').value = h.liberado_por || '';
        document.getElementById('edit_devolvido').value = h.devolvido_por || '';
        document.getElementById('edit_obs').value = h.observacoes || '';
    }
});
</script>
</body>
</html>
