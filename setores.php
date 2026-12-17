<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('setores.php', ['admin', 'tecnico']);
$tenant_id  = $user['tenant_id'];
$user_nivel = $user['nivel'];
$permissoesUsuarioLogado = $user['permissoes'];

$mensagem = '';
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido.';
    } else {
        $acao = sgti_post_str('acao');

        try {
            if ($acao === 'novo_setor') {
                $nome = sgti_post_str('nome');
                if ($nome !== '') {
                    $pdo->prepare("INSERT INTO setores (tenant_id, nome) VALUES (?, ?)")->execute([$tenant_id, $nome]);
                    $mensagem = "Setor '{$nome}' adicionado com sucesso!";
                } else {
                    $erro = 'Informe o nome do setor.';
                }
            } elseif ($acao === 'editar_setor') {
                $id   = sgti_post_int('id') ?? 0;
                $nome = sgti_post_str('nome');
                if ($id > 0 && $nome !== '') {
                    $pdo->prepare("UPDATE setores SET nome = ? WHERE id = ? AND tenant_id = ?")->execute([$nome, $id, $tenant_id]);
                    $mensagem = 'Setor atualizado com sucesso!';
                } else {
                    $erro = 'Dados inválidos para edição do setor.';
                }
            } elseif ($acao === 'excluir_setor') {
                $id_del = sgti_post_int('id') ?? 0;
                if ($id_del > 0) {
                    $pdo->prepare("DELETE FROM setores WHERE id = ? AND tenant_id = ?")->execute([$id_del, $tenant_id]);
                    $mensagem = 'Setor removido com sucesso!';
                }
            }
        } catch (PDOException $e) {
            error_log('SGTI setores error: ' . $e->getMessage());
            $erro = 'Não foi possível concluir a operação (verifique se o setor já existe ou está em uso).';
        }
    }
}

$stmtSet = $pdo->prepare("SELECT id, nome FROM setores WHERE tenant_id = ? ORDER BY nome ASC");
$stmtSet->execute([$tenant_id]);
$setores = $stmtSet->fetchAll();

sgti_render_head('Gerenciamento de Setores', ['datatables' => true]);
sgti_render_sidebar('setores.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Estrutura Organizacional — Setores', $user, 'Administração');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Gerenciamento de Setores</h1>
        <p class="sgti-page-subtitle">Cadastro e manutenção da estrutura departamental da empresa</p>
    </div>
    <a href="index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Voltar ao Painel
    </a>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-12 col-lg-4">
        <div class="card">
            <div class="card-header"><span><i class="bi bi-building-add me-1"></i> Novo Setor</span></div>
            <div class="card-body">
                <form method="POST">
                    <?= sgti_csrf_field() ?>
                    <input type="hidden" name="acao" value="novo_setor">
                    <div class="mb-3">
                        <label class="form-label">Nome do Setor</label>
                        <input type="text" name="nome" class="form-control" placeholder="Ex.: Administrativo, Financeiro..." required>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-plus-lg me-1"></i> Adicionar Setor
                    </button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-8">
        <div class="card">
            <div class="card-header"><span><i class="bi bi-building me-1"></i> Setores Cadastrados (<?= count($setores) ?>)</span></div>
            <div class="card-body p-3">
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="15">
                        <thead>
                            <tr>
                                <th style="width: 80px;">ID</th>
                                <th>Nome do Setor</th>
                                <th class="text-end" style="width: 120px;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($setores)): ?>
                                <tr><td colspan="3" class="text-center py-4 text-muted">Nenhum setor cadastrado até o momento.</td></tr>
                            <?php else: ?>
                                <?php foreach ($setores as $s): ?>
                                <tr>
                                    <td class="font-mono-erp text-muted">#<?= (int)$s['id'] ?></td>
                                    <td class="fw-semibold"><?= sgti_e($s['nome']) ?></td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-sm btn-outline-primary btn-edit-setor"
                                                data-id="<?= (int)$s['id'] ?>"
                                                data-nome="<?= sgti_e($s['nome']) ?>" title="Editar">
                                            <i class="bi bi-pencil-square"></i>
                                        </button>
                                        <form method="POST" class="d-inline" data-confirm="Deseja realmente excluir este setor?">
                                            <?= sgti_csrf_field() ?>
                                            <input type="hidden" name="acao" value="excluir_setor">
                                            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir">
                                                <i class="bi bi-trash3"></i>
                                            </button>
                                        </form>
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

<!-- MODAL EDITAR SETOR -->
<div class="modal fade" id="modalEditarSetor" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="editar_setor">
                <input type="hidden" name="id" id="edit_id">
                <div class="modal-header">
                    <h5 class="modal-title">Editar Setor</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label">Nome do Setor</label>
                    <input type="text" name="nome" id="edit_nome" class="form-control" required>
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
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.btn-edit-setor');
    if (!btn) return;
    document.getElementById('edit_id').value = btn.dataset.id || '';
    document.getElementById('edit_nome').value = btn.dataset.nome || '';
    new bootstrap.Modal(document.getElementById('modalEditarSetor')).show();
});
</script>
</body>
</html>
