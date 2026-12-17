<?php
declare(strict_types=1);

/**
 * Renderiza o cabeçalho HTML padrão do SGTI com tema empresarial clássico
 * e bibliotecas de otimização (Bootstrap 5.3, DataTables 2, SweetAlert2, DOMPurify, Chart.js).
 *
 * @param string $title Título da aba
 * @param array{charts?:bool,datalabels?:bool,datatables?:bool,extra_css?:string} $options
 */
function sgti_render_head(string $title, array $options = []): void {
    $useCharts = !empty($options['charts']);
    $useDatalabels = !empty($options['datalabels']);
    $useDataTables = !empty($options['datatables']);
    $extraCss = (string)($options['extra_css'] ?? '');
    $csrf = sgti_csrf_token();
    ?>
<!DOCTYPE html>
<html lang="pt-BR" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= sgti_e($csrf) ?>">
    <title><?= sgti_e($title) ?> — Tech Level | SGTI</title>
    <link rel="icon" type="image/png" href="assets/img/teclevel-favicon.png?v=2.1.0">
    <script>
        (function () {
            try {
                var t = localStorage.getItem('techlevel_theme');
                document.documentElement.setAttribute('data-bs-theme', t === 'dark' ? 'dark' : 'light');
                if (localStorage.getItem('techlevel_sidebar_collapsed') === '1') {
                    document.documentElement.classList.add('sgti-sidebar-collapsed');
                }
            } catch (e) {}
        })();
    </script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <?php if ($useDataTables): ?>
    <link href="https://cdn.jsdelivr.net/npm/datatables.net-bs5@2.1.8/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <?php endif; ?>
    <link href="assets/css/enterprise.css?v=2.4.0" rel="stylesheet">
    <?php if ($useCharts): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
    <?php endif; ?>
    <?php if ($useDatalabels): ?>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0/dist/chartjs-plugin-datalabels.min.js"></script>
    <?php endif; ?>
    <?php if ($extraCss !== ''): ?>
    <style><?= $extraCss ?></style>
    <?php endif; ?>
</head>
<body>
<?php
}

/**
 * Renderiza a Sidebar corporativa clássica com agrupamento de módulos e suporte mobile.
 *
 * @param string $activePage Arquivo atual (ex: 'index.php')
 * @param array<string> $permissoes Permissões do usuário
 * @param string $nivel Nível do usuário
 */
function sgti_render_sidebar(string $activePage, array $permissoes, string $nivel): void {
    $groups = [
        'Painel & Atendimento' => [
            ['file' => 'index.php',    'icon' => 'bi-speedometer2',      'label' => 'Visão Geral'],
            ['file' => 'chamados.php', 'icon' => 'bi-headset',           'label' => 'Chamados'],
            ['file' => 'chat.php',     'icon' => 'bi-chat-square-text',  'label' => 'Chat Interno'],
        ],
        'Suprimentos & Custos' => [
            ['file' => 'investimentos.php', 'icon' => 'bi-cash-stack',       'label' => 'CapEx & Materiais'],
            ['file' => 'estoque.php',       'icon' => 'bi-box-seam',         'label' => 'Estoque'],
            ['file' => 'abc.php',           'icon' => 'bi-bar-chart-steps',  'label' => 'Análise ABC'],
            ['file' => 'lista.php',         'icon' => 'bi-table',            'label' => 'Base de Manutenções'],
        ],
        'Patrimônio & Ativos' => [
            ['file' => 'ativos_fisicos.php',         'icon' => 'bi-pc-display-horizontal', 'label' => 'Ativos Físicos'],
            ['file' => 'mapeamento_patrimonial.php', 'icon' => 'bi-diagram-3',             'label' => 'Mapeamento Patrimonial'],
        ],
        'Administração' => [
            ['file' => 'categorias.php',    'icon' => 'bi-tags',      'label' => 'Categorias'],
            ['file' => 'setores.php',       'icon' => 'bi-building',  'label' => 'Setores'],
            ['file' => 'usuarios.php',      'icon' => 'bi-people',    'label' => 'Usuários e Acessos'],
            ['file' => 'configuracoes.php', 'icon' => 'bi-sliders',   'label' => 'Configurações'],
        ],
    ];
    ?>
<div class="sgti-sidebar-backdrop" id="sgtiSidebarBackdrop" aria-hidden="true"></div>
<aside class="sidebar" id="sgtiSidebar" aria-label="Menu principal">
    <div class="sidebar-brand-wrap">
        <button type="button" class="sidebar-mobile-close" id="sgtiSidebarCloseBtn" aria-label="Fechar menu" title="Fechar menu">
            <i class="bi bi-x-lg"></i>
        </button>
        <a href="<?= podeVisualizar('index.php', $permissoes, $nivel) ? 'index.php' : 'chamados.php' ?>" class="sidebar-brand" title="Tech Level — Treinamentos e Consultoria Empresarial">
            <span class="sidebar-logo-plate">
                <img src="assets/img/teclevel-header.png?v=2.1.0" alt="Tech Level" width="80" height="36" class="sidebar-logo-full">
                <img src="assets/img/teclevel-favicon.png?v=2.1.0" alt="Tech Level" width="28" height="28" class="sidebar-logo-mini">
            </span>
            <span class="sidebar-brand-caption">
                <strong>SGTI</strong>
                <span>Gestão Empresarial TI</span>
            </span>
        </a>
    </div>

    <nav class="sidebar-menu-scroll" id="sgtiSidebarScroll">
        <?php foreach ($groups as $groupLabel => $items): ?>
            <?php
            $visibleItems = array_filter($items, static function (array $item) use ($permissoes, $nivel): bool {
                if ($item['file'] === 'chamados.php' && $nivel === 'usuario' && empty($permissoes)) {
                    return true;
                }
                if ($item['file'] === 'configuracoes.php' && podeVisualizar('chat.php', $permissoes, $nivel)) {
                    return true;
                }
                return podeVisualizar($item['file'], $permissoes, $nivel);
            });
            if (empty($visibleItems)) {
                continue;
            }
            ?>
            <div class="sidebar-section-label"><?= sgti_e($groupLabel) ?></div>
            <?php foreach ($visibleItems as $item): ?>
                <?php $isActive = ($activePage === $item['file']); ?>
                <a href="<?= sgti_e($item['file']) ?>" class="nav-link<?= $isActive ? ' active' : '' ?>" title="<?= sgti_e($item['label']) ?>">
                    <i class="bi <?= sgti_e($item['icon']) ?>"></i>
                    <span><?= sgti_e($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-footer">
        <button type="button" class="btn btn-tema w-100" onclick="SGTI.toggleTheme()" title="Alternar tema claro/escuro">
            <i class="bi bi-moon" id="themeIcon"></i>
            <span id="themeLabel">Tema Escuro</span>
        </button>
        <a href="logout.php" class="sidebar-logout-link" title="Encerrar Sessão">
            <i class="bi bi-box-arrow-right"></i>
            <span>Encerrar Sessão</span>
        </a>
    </div>
</aside>
<script>try{var _s=document.getElementById('sgtiSidebarScroll'),_v=sessionStorage.getItem('techlevel_sidebar_scroll');if(_s&&_v!==null)_s.scrollTop=Number(_v)||0;}catch(e){}</script>
<div class="sgti-shell">
<?php
}

/**
 * Renderiza a barra superior clássica corporativa (breadcrumb + usuário + botão mobile).
 */
function sgti_render_topbar(string $moduleName, array $userCtx, string $section = 'Módulo'): void {
    ?>
    <header class="sgti-topbar no-print">
        <div class="sgti-topbar-left">
            <button type="button" class="sgti-sidebar-toggle-btn" id="sgtiSidebarToggleBtn" aria-label="Recolher ou expandir menu" title="Recolher / Expandir menu">
                <i class="bi bi-layout-sidebar-inset" id="sgtiSidebarToggleIcon"></i>
            </button>
            <div class="sgti-breadcrumb">
                <img src="assets/img/teclevel-favicon.png?v=2.1.0" alt="Tech Level" class="sgti-topbar-brand-icon">
                <span class="d-none d-sm-inline">Tech Level</span>
                <i class="bi bi-chevron-right d-none d-sm-inline" style="font-size: 0.65rem;"></i>
                <span class="d-none d-md-inline"><?= sgti_e($section) ?></span>
                <i class="bi bi-chevron-right d-none d-md-inline" style="font-size: 0.65rem;"></i>
                <strong class="text-truncate"><?= sgti_e($moduleName) ?></strong>
            </div>
        </div>
        <div class="sgti-topbar-right">
            <?php if (!empty($userCtx['tenant_nome'])): ?>
                <span class="sgti-tenant-pill d-none d-lg-inline-flex" title="Organização / Tenant isolado">
                    <i class="bi bi-building-lock"></i>
                    <span><?= sgti_e($userCtx['tenant_nome']) ?></span>
                </span>
            <?php endif; ?>
            <span class="d-none d-xl-inline font-mono-erp"><?= date('d/m/Y') ?></span>
            <span class="sgti-user-pill">
                <?php if (!empty($userCtx['avatar_path'])): ?>
                    <img src="<?= sgti_e($userCtx['avatar_path']) ?>" alt="Avatar" style="width:18px;height:18px;border-radius:50%;object-fit:cover;">
                <?php else: ?>
                    <i class="bi bi-person-badge"></i>
                <?php endif; ?>
                <span class="text-truncate"><?= sgti_e($userCtx['name']) ?></span>
                <span class="sgti-role-tag"><?= sgti_e(ucfirst($userCtx['nivel'])) ?></span>
            </span>
        </div>
    </header>
    <main class="main-content">
<?php
}

/**
 * Fecha a shell e inclui os scripts JS corporativos e bibliotecas de otimização.
 *
 * @param array{datatables?:bool,sweetalert?:bool,dompurify?:bool} $options
 */
function sgti_render_footer(array $options = []): void {
    $useDataTables = !empty($options['datatables']);
    $useSweetAlert = $options['sweetalert'] ?? true;
    $useDomPurify = !empty($options['dompurify']);
    ?>
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($useSweetAlert): ?>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.14.5/dist/sweetalert2.all.min.js"></script>
<?php endif; ?>
<?php if ($useDomPurify): ?>
<script src="https://cdn.jsdelivr.net/npm/dompurify@3.1.7/dist/purify.min.js"></script>
<?php endif; ?>
<?php if ($useDataTables): ?>
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/datatables.net@2.1.8/js/dataTables.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/datatables.net-bs5@2.1.8/js/dataTables.bootstrap5.min.js"></script>
<?php endif; ?>
<script src="assets/js/sgti-core.js?v=2.4.0"></script>
<?php
}
