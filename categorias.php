<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('categorias.php', ['admin', 'tecnico']);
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

        if ($acao === 'salvar_item') {
            $nome   = sgti_post_str('nome');
            $paiRaw = sgti_post_int('pai_id');
            $pai_id = ($paiRaw !== null && $paiRaw > 0) ? $paiRaw : null;

            if ($nome !== '') {
                try {
                    if ($pai_id !== null) {
                        $chkPai = $pdo->prepare("SELECT 1 FROM categorias_chamados WHERE id = ? AND tenant_id = ? LIMIT 1");
                        $chkPai->execute([$pai_id, $tenant_id]);
                        if (!$chkPai->fetchColumn()) {
                            $pai_id = null;
                        }
                    }
                    $stmt = $pdo->prepare("INSERT INTO categorias_chamados (tenant_id, nome, pai_id) VALUES (?, ?, ?)");
                    $stmt->execute([$tenant_id, $nome, $pai_id]);
                    $mensagem = "Categoria '{$nome}' cadastrada com sucesso!";
                } catch (PDOException $e) {
                    error_log('SGTI categorias insert error: ' . $e->getMessage());
                    $erro = 'Não foi possível cadastrar a categoria.';
                }
            } else {
                $erro = 'Informe o nome da categoria.';
            }
        } elseif ($acao === 'excluir') {
            $id = sgti_post_int('id') ?? 0;
            if ($id > 0) {
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare("DELETE FROM categorias_chamados WHERE pai_id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
                    $pdo->prepare("DELETE FROM categorias_chamados WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
                    $pdo->commit();
                    $mensagem = 'Item removido com sucesso!';
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('SGTI categorias delete error: ' . $e->getMessage());
                    $erro = 'Não foi possível remover o item selecionado.';
                }
            }
        }
    }
}

$stmtCl = $pdo->prepare("SELECT * FROM categorias_chamados WHERE tenant_id = ? AND pai_id IS NULL ORDER BY nome ASC");
$stmtCl->execute([$tenant_id]);
$classes = $stmtCl->fetchAll();

$stmtSub = $pdo->prepare("
    SELECT s.*, c.nome AS pai_nome
    FROM categorias_chamados s
    LEFT JOIN categorias_chamados c ON s.pai_id = c.id AND c.tenant_id = s.tenant_id
    WHERE s.tenant_id = ? AND s.pai_id IS NOT NULL
    ORDER BY c.nome ASC, s.nome ASC
");
$stmtSub->execute([$tenant_id]);
$subclasses = $stmtSub->fetchAll();

sgti_render_head('Categorias de Chamados');
sgti_render_sidebar('categorias.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Parâmetros — Categorias de Chamados', $user, 'Administração');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Gestão de Categorias</h1>
        <p class="sgti-page-subtitle">Classificação de classes principais e subcategorias de atendimento</p>
    </div>
    <a href="chamados.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Voltar aos Chamados
    </a>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<div class="row g-3">
    <!-- BLOCO 1: CLASSES PRINCIPAIS -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header"><span><i class="bi bi-folder-plus me-1"></i> Classes Principais (<?= count($classes) ?>)</span></div>
            <div class="card-body">
                <form method="POST" class="mb-3">
                    <?= sgti_csrf_field() ?>
                    <input type="hidden" name="acao" value="salvar_item">
                    <div class="input-group">
                        <input type="text" name="nome" class="form-control" placeholder="Ex.: Hardware, Software, Rede..." required>
                        <button type="submit" class="btn btn-primary">Cadastrar</button>
                    </div>
                </form>

                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Nome da Classe</th>
                                <th class="text-end">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($classes)): ?>
                                <tr><td colspan="2" class="text-center text-muted py-3">Nenhuma classe principal cadastrada.</td></tr>
                            <?php else: ?>
                                <?php foreach ($classes as $c): ?>
                                <tr>
                                    <td class="fw-semibold"><?= sgti_e($c['nome']) ?></td>
                                    <td class="text-end">
                                        <form method="POST" class="d-inline" data-confirm="Excluir esta classe principal? As subcategorias vinculadas também serão removidas.">
                                            <?= sgti_csrf_field() ?>
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3"></i></button>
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

    <!-- BLOCO 2: SUB-CLASSES -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header"><span><i class="bi bi-diagram-2 me-1"></i> Subcategorias (<?= count($subclasses) ?>)</span></div>
            <div class="card-body">
                <form method="POST" class="mb-3">
                    <?= sgti_csrf_field() ?>
                    <input type="hidden" name="acao" value="salvar_item">
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label">Nome da Subcategoria</label>
                            <input type="text" name="nome" class="form-control" placeholder="Ex.: Impressora, Monitor..." required>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label">Classe Pai</label>
                            <select name="pai_id" class="form-select" required>
                                <option value="">Selecione a classe...</option>
                                <?php foreach ($classes as $c): ?>
                                    <option value="<?= (int)$c['id'] ?>"><?= sgti_e($c['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary w-100">Cadastrar Subcategoria</button>
                        </div>
                    </div>
                </form>

                <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                    <table class="table table-striped table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Subcategoria</th>
                                <th>Classe Pai</th>
                                <th class="text-end">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($subclasses)): ?>
                                <tr><td colspan="3" class="text-center text-muted py-3">Nenhuma subcategoria cadastrada.</td></tr>
                            <?php else: ?>
                                <?php foreach ($subclasses as $s): ?>
                                <tr>
                                    <td class="fw-semibold"><?= sgti_e($s['nome']) ?></td>
                                    <td><span class="badge badge-soft-neutral"><?= sgti_e($s['pai_nome'] ?: 'Sem vínculo') ?></span></td>
                                    <td class="text-end">
                                        <form method="POST" class="d-inline" data-confirm="Excluir esta subcategoria?">
                                            <?= sgti_csrf_field() ?>
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3"></i></button>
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

<?php sgti_render_footer(); ?>
</body>
</html>
