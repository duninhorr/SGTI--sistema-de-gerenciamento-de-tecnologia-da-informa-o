<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = sgti_require_auth('mapeamento_patrimonial.php');
$tenant_id  = $user['tenant_id'];
$user_nivel = $user['nivel'];
$user_setor = $user['setor'];
$permissoesUsuarioLogado = $user['permissoes'];
$podeOperar  = ($user_nivel === 'admin' || $user_nivel === 'tecnico');
$escopoSetor = ($user_nivel === 'gerente' || $user_nivel === 'usuario');

$allowedCategorias = ['Computador', 'Monitor', 'Impressora', 'Rede', 'Software', 'Licença', 'Telefone', 'Rack', 'Outro'];
$allowedStatuses   = ['Em Uso', 'Disponivel', 'Manutencao', 'Descartado'];

$mensagem = '';
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!$podeOperar) {
        $erro = 'Seu perfil possui acesso somente leitura ao mapeamento patrimonial do seu setor.';
    } elseif (!sgti_verify_csrf()) {
        $erro = 'Sessão expirada ou token de segurança inválido.';
    } else {
        $acao = sgti_post_str('acao');

        if ($acao === 'cadastrar_patrimonio' || $acao === 'editar_patrimonio') {
            $id         = sgti_post_int('id_item') ?? 0;
            $nome       = sgti_post_str('nome');
            $categoria  = sgti_post_str('categoria', 'Computador');
            $tag        = sgti_post_str('patrimonio_tag');
            $serie      = sgti_post_str('numero_serie');
            $fabricante = sgti_post_str('fabricante', 'Genérico') ?: 'Genérico';
            $modelo     = sgti_post_str('modelo');
            $setor      = sgti_post_str('setor', 'TI') ?: 'TI';
            $status     = sgti_post_str('status', 'Em Uso');
            $valor      = sgti_parse_brl($_POST['valor_estimado'] ?? 0);

            if (!in_array($categoria, $allowedCategorias, true)) $categoria = 'Outro';
            if (!in_array($status, $allowedStatuses, true)) $status = 'Em Uso';

            if ($nome === '' || $tag === '') {
                $erro = 'Preencha o nome do equipamento e o código de patrimônio (TAG).';
            } else {
                try {
                    if ($acao === 'cadastrar_patrimonio') {
                        $stmt = $pdo->prepare("
                            INSERT INTO patrimonio_itens
                                (tenant_id, nome, categoria, patrimonio_tag, numero_serie, fabricante, modelo, setor, status, valor_estimado)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt->execute([$tenant_id, $nome, $categoria, $tag, $serie, $fabricante, $modelo, $setor, $status, $valor]);
                        $mensagem = 'Ativo patrimonial cadastrado com sucesso!';
                    } elseif ($id > 0) {
                        $stmt = $pdo->prepare("
                            UPDATE patrimonio_itens
                            SET nome = ?, categoria = ?, patrimonio_tag = ?, numero_serie = ?, fabricante = ?, modelo = ?, setor = ?, status = ?, valor_estimado = ?
                            WHERE id = ? AND tenant_id = ?
                        ");
                        $stmt->execute([$nome, $categoria, $tag, $serie, $fabricante, $modelo, $setor, $status, $valor, $id, $tenant_id]);
                        $mensagem = 'Informações do patrimônio atualizadas com sucesso!';
                    }
                } catch (PDOException $e) {
                    error_log('SGTI patrimonio save error: ' . $e->getMessage());
                    $erro = "A etiqueta de patrimônio '{$tag}' já está cadastrada em outro item desta organização.";
                }
            }
        } elseif ($acao === 'excluir_patrimonio') {
            $id = sgti_post_int('id_item') ?? 0;
            if ($id > 0) {
                $pdo->prepare("DELETE FROM patrimonio_itens WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
                $mensagem = 'Item patrimonial removido do cadastro!';
            }
        }
    }
}

// Filtro de categoria (Isolado por Tenant + Setor para gerente/usuário)
$catFiltro = isset($_GET['categoria']) && !is_array($_GET['categoria']) ? trim((string)$_GET['categoria']) : '';

if ($escopoSetor) {
    $stmtAll = $pdo->prepare("SELECT * FROM patrimonio_itens WHERE tenant_id = ? AND setor = ? ORDER BY id DESC");
    $stmtAll->execute([$tenant_id, $user_setor]);
} else {
    $stmtAll = $pdo->prepare("SELECT * FROM patrimonio_itens WHERE tenant_id = ? ORDER BY id DESC");
    $stmtAll->execute([$tenant_id]);
}
$todosItens = $stmtAll->fetchAll();

$contagemCategorias = array_fill_keys($allowedCategorias, 0);
$valorTotalParque = 0.0;

foreach ($todosItens as $p) {
    $cat = (string)($p['categoria'] ?? 'Outro');
    if (isset($contagemCategorias[$cat])) {
        $contagemCategorias[$cat]++;
    }
    $valorTotalParque += (float)($p['valor_estimado'] ?? 0);
}

if ($catFiltro === 'Software_Licenca') {
    $itensFiltrados = array_values(array_filter($todosItens, static fn (array $r): bool => in_array($r['categoria'], ['Software', 'Licença'], true)));
    $nomeCategoriaExibicao = 'Softwares / Licenças';
} elseif ($catFiltro !== '' && in_array($catFiltro, $allowedCategorias, true)) {
    $itensFiltrados = array_values(array_filter($todosItens, static fn (array $r): bool => $r['categoria'] === $catFiltro));
    $nomeCategoriaExibicao = $catFiltro;
} else {
    $catFiltro = '';
    $itensFiltrados = $todosItens;
    $nomeCategoriaExibicao = 'Todos os Ativos';
}

$stmtSet = $pdo->prepare("SELECT nome FROM setores WHERE tenant_id = ? ORDER BY nome ASC");
$stmtSet->execute([$tenant_id]);
$listaSetores = $stmtSet->fetchAll(PDO::FETCH_COLUMN);

// Agregações null-safe (PHP 8.1+)
$contagemStatus   = ['Em Uso' => 0, 'Disponivel' => 0, 'Manutencao' => 0, 'Descartado' => 0];
$fabricantesMap   = [];
$setoresMap       = [];
$modelosPerfilMap = [];

foreach ($itensFiltrados as $p) {
    $st = (string)($p['status'] ?? '');
    if (isset($contagemStatus[$st])) {
        $contagemStatus[$st]++;
    }

    $fabRaw = trim((string)($p['fabricante'] ?? ''));
    $fab = $fabRaw !== '' ? ucfirst(sgti_lower($fabRaw)) : 'Outros';
    $fabricantesMap[$fab] = ($fabricantesMap[$fab] ?? 0) + 1;

    $stBruto = trim((string)($p['setor'] ?? ''));
    $stMacro = str_contains($stBruto, '-') ? trim(explode('-', $stBruto)[0]) : ($stBruto !== '' ? $stBruto : 'Geral');
    $stMacro = function_exists('mb_convert_case') ? mb_convert_case($stMacro, MB_CASE_TITLE, 'UTF-8') : ucwords(strtolower($stMacro));
    $setoresMap[$stMacro] = ($setoresMap[$stMacro] ?? 0) + 1;

    $modeloRaw = trim((string)($p['modelo'] ?? ''));
    $modTexto = sgti_lower($modeloRaw);
    if (($p['categoria'] ?? '') === 'Impressora') {
        if (str_contains($modTexto, 'tinta')) {
            $tipoTec = 'Tinta (Tanque)';
        } elseif (str_contains($modTexto, 'toner')) {
            $tipoTec = 'Toner (Laser)';
        } elseif (str_contains($modTexto, 'térmica') || str_contains($modTexto, 'termica') || str_contains($modTexto, 'zebra')) {
            $tipoTec = 'Térmica / Etiqueta';
        } else {
            $tipoTec = 'Outros Tipos';
        }
        $modelosPerfilMap[$tipoTec] = ($modelosPerfilMap[$tipoTec] ?? 0) + 1;
    } else {
        $modFormat = $modeloRaw !== '' ? ucfirst($modeloRaw) : 'Padronizado';
        $modelosPerfilMap[$modFormat] = ($modelosPerfilMap[$modFormat] ?? 0) + 1;
    }
}

arsort($fabricantesMap);
arsort($setoresMap);

$extraCss = '
.pat-tile {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px 14px;
    background: var(--sgti-surface);
    border: 1px solid var(--sgti-border);
    border-top: 3px solid var(--sgti-primary);
    border-radius: 4px;
    color: var(--sgti-text);
    text-decoration: none;
    transition: background-color 0.15s ease, border-color 0.15s ease;
    height: 100%;
}
.pat-tile:hover { background: var(--sgti-table-hover); color: var(--sgti-text); }
.pat-tile.active-tile { background: var(--sgti-primary-soft); border-color: var(--sgti-primary); }
.pat-tile-num { font-size: 1.4rem; font-weight: 700; line-height: 1.1; }
.pat-tile-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; color: var(--sgti-text-muted); margin-top: 2px; }
.pat-tile-icon { font-size: 1.55rem; color: var(--sgti-text-muted); opacity: 0.75; }
';

sgti_render_head('Mapeamento Patrimonial', ['charts' => true, 'datalabels' => true, 'datatables' => true, 'extra_css' => $extraCss]);
sgti_render_sidebar('mapeamento_patrimonial.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Mapeamento Patrimonial (Inventário TI)', $user, 'Patrimônio & Ativos');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Mapeamento Patrimonial</h1>
        <p class="sgti-page-subtitle">
            Exibindo: <strong><?= sgti_e($nomeCategoriaExibicao) ?></strong>
            <?php if ($catFiltro !== ''): ?>
                &bull; <a href="mapeamento_patrimonial.php" class="text-danger text-decoration-none fw-semibold"><i class="bi bi-x-circle me-1"></i>Ver Geral</a>
            <?php endif; ?>
        </p>
    </div>
    <?php if ($podeOperar): ?>
    <button type="button" class="btn btn-primary btn-sm"
            onclick="prepararNovoPatrimonio(<?= sgti_json($catFiltro === 'Software_Licenca' ? 'Software' : ($catFiltro ?: 'Computador')) ?>)"
            data-bs-toggle="modal" data-bs-target="#modalNovoPatrimonio">
        <i class="bi bi-plus-lg me-1"></i> Cadastrar Item
    </button>
    <?php endif; ?>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<!-- CARDS CORPORATIVOS SUAVIZADOS -->
<div class="row g-2 mb-3">
    <?php
    $tiles = [
        ['cat' => 'Computador',       'label' => 'Computadores',          'num' => $contagemCategorias['Computador'], 'icon' => 'bi-pc-display', 'color' => '#41779B'],
        ['cat' => 'Monitor',          'label' => 'Monitores',             'num' => $contagemCategorias['Monitor'],    'icon' => 'bi-display',    'color' => '#53827C'],
        ['cat' => 'Rede',             'label' => 'Dispositivos de Rede',  'num' => $contagemCategorias['Rede'],       'icon' => 'bi-diagram-3',  'color' => '#687094'],
        ['cat' => 'Impressora',       'label' => 'Impressoras',           'num' => $contagemCategorias['Impressora'], 'icon' => 'bi-printer',    'color' => '#B58946'],
        ['cat' => 'Software_Licenca', 'label' => 'Softwares / Licenças',  'num' => $contagemCategorias['Software'] + $contagemCategorias['Licença'], 'icon' => 'bi-key', 'color' => '#4B8268'],
        ['cat' => 'Telefone',         'label' => 'Telefones / VoIP',      'num' => $contagemCategorias['Telefone'],   'icon' => 'bi-telephone',  'color' => '#788592'],
        ['cat' => 'Rack',             'label' => 'Racks & Servidores',    'num' => $contagemCategorias['Rack'],       'icon' => 'bi-hdd-rack',   'color' => '#8B6F5C'],
        ['cat' => 'Outro',            'label' => 'Outros Ativos',         'num' => $contagemCategorias['Outro'],      'icon' => 'bi-box',        'color' => '#6C7A89'],
    ];
    foreach ($tiles as $t):
        $isActive = ($catFiltro === $t['cat']);
    ?>
    <div class="col-6 col-md-3">
        <a href="mapeamento_patrimonial.php?categoria=<?= urlencode($t['cat']) ?>"
           class="pat-tile<?= $isActive ? ' active-tile' : '' ?>"
           style="border-top-color: <?= $t['color'] ?>;">
            <div>
                <div class="pat-tile-num font-mono-erp"><?= (int)$t['num'] ?></div>
                <div class="pat-tile-label"><?= sgti_e($t['label']) ?></div>
            </div>
            <i class="bi <?= $t['icon'] ?> pat-tile-icon"></i>
        </a>
    </div>
    <?php endforeach; ?>
</div>

<div class="card mb-3">
    <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="small text-muted"><i class="bi bi-cash-stack me-1"></i> Valor Total Estimado do Parque de TI:</span>
        <strong class="font-mono-erp fs-6">R$ <?= sgti_format_brl($valorTotalParque) ?> <small class="text-muted fw-normal">(<?= count($todosItens) ?> ativos no total)</small></strong>
    </div>
</div>

<!-- GRÁFICOS -->
<div class="row g-3 mb-3">
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header"><span><i class="bi bi-building me-1"></i> <?= sgti_e($nomeCategoriaExibicao) ?> por Setor</span></div>
            <div class="card-body"><div style="height: 230px;"><canvas id="chartSetoresBar"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header"><span><i class="bi bi-pie-chart me-1"></i> Disponibilidade (<?= sgti_e($nomeCategoriaExibicao) ?>)</span></div>
            <div class="card-body"><div style="height: 230px;"><canvas id="chartStatus"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header"><span><i class="bi bi-bar-chart-line me-1"></i> Fabricante / Marca</span></div>
            <div class="card-body"><div style="height: 230px;"><canvas id="chartFabricantesBar"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header"><span><i class="bi bi-cpu me-1"></i> <?= $catFiltro === 'Impressora' ? 'Tecnologia de Impressão' : 'Perfil / Modelo' ?></span></div>
            <div class="card-body"><div style="height: 230px;"><canvas id="chartModelos"></canvas></div></div>
        </div>
    </div>
</div>

<!-- TABELA DE INVENTÁRIO -->
<div class="card">
    <div class="card-header">
        <span><i class="bi bi-list-ul me-1"></i> Itens Mapeados (<?= count($itensFiltrados) ?>)</span>
        <?php if ($catFiltro !== ''): ?>
            <a href="mapeamento_patrimonial.php" class="btn btn-sm btn-outline-secondary">Limpar Filtro</a>
        <?php endif; ?>
    </div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="25">
                <thead>
                    <tr>
                        <th>Patrimônio / TAG</th>
                        <th>Equipamento / Ativo</th>
                        <th>Categoria</th>
                        <th>Fabricante / Modelo</th>
                        <th>Setor</th>
                        <th>Status</th>
                        <th class="text-end">Valor Est.</th>
                        <?php if ($podeOperar): ?><th class="text-end">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($itensFiltrados)): ?>
                        <tr><td colspan="<?= $podeOperar ? 8 : 7 ?>" class="text-center py-4 text-muted">Nenhum item encontrado nesta categoria.</td></tr>
                    <?php else: ?>
                        <?php
                        $statusBadge = [
                            'Em Uso'     => 'badge-soft-success',
                            'Disponivel' => 'badge-soft-primary',
                            'Manutencao' => 'badge-soft-warning',
                            'Descartado' => 'badge-soft-danger',
                        ];
                        foreach ($itensFiltrados as $item): ?>
                        <tr>
                            <td class="font-mono-erp fw-semibold text-nowrap" style="color: var(--sgti-primary);"><i class="bi bi-qr-code me-1"></i><?= sgti_e($item['patrimonio_tag']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= sgti_e($item['nome']) ?></div>
                                <?php if (!empty($item['numero_serie'])): ?>
                                    <small class="text-muted font-mono-erp">S/N: <?= sgti_e($item['numero_serie']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge badge-soft-neutral"><?= sgti_e($item['categoria']) ?></span></td>
                            <td class="text-muted"><?= sgti_e($item['fabricante']) ?><?= !empty($item['modelo']) ? ' — ' . sgti_e($item['modelo']) : '' ?></td>
                            <td class="fw-semibold"><?= sgti_e($item['setor']) ?></td>
                            <td><span class="badge <?= $statusBadge[$item['status']] ?? 'badge-soft-neutral' ?>"><?= sgti_e($item['status']) ?></span></td>
                            <td class="text-end font-mono-erp">R$ <?= sgti_format_brl($item['valor_estimado']) ?></td>
                            <?php if ($podeOperar): ?>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-primary btn-edit-pat"
                                        data-item="<?= sgti_e(sgti_json($item)) ?>"
                                        data-bs-toggle="modal" data-bs-target="#modalEditarPatrimonio" title="Editar">
                                    <i class="bi bi-pencil-square"></i>
                                </button>
                                <form method="POST" class="d-inline" data-confirm="Tem certeza que deseja excluir este item patrimonial?">
                                    <?= sgti_csrf_field() ?>
                                    <input type="hidden" name="acao" value="excluir_patrimonio">
                                    <input type="hidden" name="id_item" value="<?= (int)$item['id'] ?>">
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

<!-- DATALIST DE SETORES CADASTRADOS -->
<datalist id="listaSetoresPat">
    <?php foreach ($listaSetores as $setNome): ?>
        <option value="<?= sgti_e($setNome) ?>"></option>
    <?php endforeach; ?>
</datalist>

<!-- MODAL CADASTRAR PATRIMÔNIO -->
<div class="modal fade" id="modalNovoPatrimonio" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="cadastrar_patrimonio">
                <div class="modal-header">
                    <h5 class="modal-title">Novo Item Patrimonial</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label class="form-label">Nome do Equipamento / Ativo</label>
                            <input type="text" name="nome" class="form-control" required placeholder="Ex.: Impressora HP LaserJet 107w">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Etiqueta de Patrimônio (TAG)</label>
                            <input type="text" name="patrimonio_tag" class="form-control" required placeholder="Ex.: IMP-0012">
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Categoria</label>
                            <select name="categoria" id="cad_categoria" class="form-select">
                                <?php foreach ($allowedCategorias as $catOpt): ?>
                                    <option value="<?= sgti_e($catOpt) ?>"><?= sgti_e($catOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Fabricante / Marca</label>
                            <input type="text" name="fabricante" class="form-control" placeholder="Ex.: Dell, HP, Lenovo">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Modelo / Detalhes</label>
                            <input type="text" name="modelo" class="form-control" placeholder="Ex.: OptiPlex 3090 / Toner">
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Nº de Série</label>
                            <input type="text" name="numero_serie" class="form-control" placeholder="Ex.: BR1092837X">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Setor Alocado</label>
                            <input type="text" name="setor" list="listaSetoresPat" class="form-control" placeholder="Ex.: Financeiro" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Status</label>
                            <select name="status" class="form-select">
                                <option value="Em Uso">Em Uso</option>
                                <option value="Disponivel">Disponível (Estoque)</option>
                                <option value="Manutencao">Em Manutenção</option>
                                <option value="Descartado">Descartado</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="form-label">Valor Estimado (R$)</label>
                        <input type="text" name="valor_estimado" class="form-control" placeholder="Ex.: 1.200,00">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Salvar Item</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL EDITAR PATRIMÔNIO -->
<div class="modal fade" id="modalEditarPatrimonio" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= sgti_csrf_field() ?>
                <input type="hidden" name="acao" value="editar_patrimonio">
                <input type="hidden" name="id_item" id="edit_pat_id">
                <div class="modal-header">
                    <h5 class="modal-title">Editar Cadastro de Patrimônio</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label class="form-label">Nome do Equipamento / Ativo</label>
                            <input type="text" name="nome" id="edit_pat_nome" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Etiqueta de Patrimônio (TAG)</label>
                            <input type="text" name="patrimonio_tag" id="edit_pat_tag" class="form-control" required>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Categoria</label>
                            <select name="categoria" id="edit_pat_categoria" class="form-select">
                                <?php foreach ($allowedCategorias as $catOpt): ?>
                                    <option value="<?= sgti_e($catOpt) ?>"><?= sgti_e($catOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Fabricante / Marca</label>
                            <input type="text" name="fabricante" id="edit_pat_fabricante" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Modelo</label>
                            <input type="text" name="modelo" id="edit_pat_modelo" class="form-control">
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Nº de Série</label>
                            <input type="text" name="numero_serie" id="edit_pat_serie" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Setor Alocado</label>
                            <input type="text" name="setor" id="edit_pat_setor" list="listaSetoresPat" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Status</label>
                            <select name="status" id="edit_pat_status" class="form-select">
                                <option value="Em Uso">Em Uso</option>
                                <option value="Disponivel">Disponível (Estoque)</option>
                                <option value="Manutencao">Em Manutenção</option>
                                <option value="Descartado">Descartado</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="form-label">Valor Estimado (R$)</label>
                        <input type="text" name="valor_estimado" id="edit_pat_valor" class="form-control">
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
function prepararNovoPatrimonio(categoriaPadrao) {
    const sel = document.getElementById('cad_categoria');
    if (sel && categoriaPadrao) sel.value = categoriaPadrao;
}

document.addEventListener('click', function (e) {
    const btn = e.target.closest('.btn-edit-pat');
    if (!btn) return;
    const item = JSON.parse(btn.dataset.item || '{}');
    document.getElementById('edit_pat_id').value = item.id || '';
    document.getElementById('edit_pat_nome').value = item.nome || '';
    document.getElementById('edit_pat_tag').value = item.patrimonio_tag || '';
    document.getElementById('edit_pat_categoria').value = item.categoria || 'Computador';
    document.getElementById('edit_pat_fabricante').value = item.fabricante || '';
    document.getElementById('edit_pat_modelo').value = item.modelo || '';
    document.getElementById('edit_pat_serie').value = item.numero_serie || '';
    document.getElementById('edit_pat_setor').value = item.setor || '';
    document.getElementById('edit_pat_status').value = item.status || 'Em Uso';
    document.getElementById('edit_pat_valor').value = Number(item.valor_estimado || 0).toFixed(2).replace('.', ',');
});

document.addEventListener('DOMContentLoaded', function () {
    const centerTextPlugin = {
        id: 'centerText',
        beforeDraw: function (chart) {
            if (chart.config.type !== 'doughnut') return;
            const area = chart.chartArea;
            if (!area) return;
            const dataset = chart.data.datasets[0];
            if (!dataset) return;
            const total = dataset.data.reduce(function (acc, val) { return acc + Number(val || 0); }, 0);
            const ctx = chart.ctx;
            ctx.save();
            ctx.fillStyle = SGTI.getTheme() === 'dark' ? '#D6DFE8' : '#26323D';
            ctx.font = '700 1.65rem "Segoe UI", Tahoma, sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(String(total), area.left + area.width / 2, area.top + area.height / 2);
            ctx.restore();
        }
    };

    Chart.register(ChartDataLabels, centerTextPlugin);
    const p = SGTI.palette;

    SGTI.registerChart('setoresBar', new Chart(document.getElementById('chartSetoresBar'), {
        type: 'bar',
        data: {
            labels: <?= sgti_json(array_keys($setoresMap)) ?>,
            datasets: [{ data: <?= sgti_json(array_values($setoresMap)) ?>, backgroundColor: p.primary, borderRadius: 3, maxBarThickness: 22 }]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            layout: { padding: { right: 26 } },
            plugins: { legend: { display: false }, datalabels: { anchor: 'end', align: 'right', font: { weight: '600', size: 10 } } },
            scales: { x: { beginAtZero: true, ticks: { precision: 0 } }, y: { grid: { display: false } } }
        }
    }));

    SGTI.registerChart('status', new Chart(document.getElementById('chartStatus'), {
        type: 'doughnut',
        data: {
            labels: ['Em Uso', 'Disponível', 'Manutenção', 'Descartado'],
            datasets: [{ data: <?= sgti_json(array_values($contagemStatus)) ?>, backgroundColor: [p.success, p.primary, p.warning, p.danger], borderWidth: 1 }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '66%',
            plugins: {
                legend: { position: 'bottom', labels: { boxWidth: 10 } },
                datalabels: { color: '#ffffff', font: { weight: '600', size: 10 }, formatter: function (v) { return v > 0 ? v : ''; } }
            }
        }
    }));

    SGTI.registerChart('fabricantesBar', new Chart(document.getElementById('chartFabricantesBar'), {
        type: 'bar',
        data: {
            labels: <?= sgti_json(array_keys($fabricantesMap)) ?>,
            datasets: [{ data: <?= sgti_json(array_values($fabricantesMap)) ?>, backgroundColor: p.series, borderRadius: 3 }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            layout: { padding: { top: 20 } },
            plugins: { legend: { display: false }, datalabels: { anchor: 'end', align: 'top', font: { weight: '600', size: 10 } } },
            scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 } } }
        }
    }));

    SGTI.registerChart('modelos', new Chart(document.getElementById('chartModelos'), {
        type: 'pie',
        data: {
            labels: <?= sgti_json(array_keys($modelosPerfilMap)) ?>,
            datasets: [{ data: <?= sgti_json(array_values($modelosPerfilMap)) ?>, backgroundColor: p.series, borderWidth: 1 }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom', labels: { boxWidth: 10 } },
                datalabels: { color: '#ffffff', font: { weight: '600', size: 10 }, formatter: function (v) { return v > 0 ? v : ''; } }
            }
        }
    }));

    SGTI.syncChartsTheme();
});
</script>
</body>
</html>
