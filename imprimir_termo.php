<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

// Corrige IDOR e garante isolamento Multi-Tenant
$user = sgti_require_auth('ativos_fisicos.php');
$tenant_id = $user['tenant_id'];

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id <= 0) {
    http_response_code(400);
    die('ID de operação inválido.');
}

$stmt = $pdo->prepare("SELECT * FROM ativos_movimentacoes WHERE id = ? AND tenant_id = ? LIMIT 1");
$stmt->execute([$id, $tenant_id]);
$mov = $stmt->fetch();

if (!$mov) {
    http_response_code(404);
    die('Registro não encontrado.');
}

$itens = json_decode((string)($mov['equipamentos'] ?? '[]'), true) ?: [];
$statusLimpo = trim((string)($mov['status'] ?? 'Ativo'));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Termo de Responsabilidade — Tech Level | Ativo #<?= (int)$mov['id'] ?></title>
    <link rel="icon" type="image/png" href="assets/img/teclevel-favicon.png?v=2.1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Times New Roman', Times, serif; color: #111; background: #EAEFF4; padding: 20px; }
        .toolbar-print { max-width: 820px; margin: 0 auto 18px; background: #FFFFFF; border: 1px solid #CFD8E2; border-radius: 4px; padding: 16px 20px; font-family: 'Segoe UI', Tahoma, Arial, sans-serif; font-size: 13px; }
        .termo-container { max-width: 820px; margin: 0 auto; background: #FFFFFF; border: 1px solid #222; padding: 38px; }
        .header-termo { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #222; padding-bottom: 14px; margin-bottom: 22px; }
        .header-text { flex-grow: 1; text-align: right; }
        .header-logo-box { flex-shrink: 0; margin-right: 20px; text-align: left; }
        .assinatura-box { margin-top: 72px; display: flex; justify-content: space-between; gap: 32px; text-align: center; }
        .assinatura-col { flex: 1; }
        .linha-assinatura { width: 85%; border-top: 1px solid #222; padding-top: 6px; margin: 0 auto; }
        .logo-preview { max-height: 96px; max-width: 240px; object-fit: contain; }
        @media print {
            .no-print { display: none !important; }
            body { padding: 0; background: #FFF; }
            .termo-container { border: none; padding: 8px; }
        }
    </style>
</head>
<body>

<div class="toolbar-print no-print">
    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
        <strong class="text-uppercase" style="font-size: 0.82rem; color: #3B668C;"><i class="bi bi-sliders me-1"></i> Configurações do Termo</strong>
        <a href="ativos_fisicos.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Voltar</a>
    </div>
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small fw-semibold mb-1">Nome da Empresa / Departamento</label>
            <input type="text" id="inputNomeEmpresa" class="form-control form-control-sm" value="Tech Level" oninput="atualizarNomeEmpresa(this.value)">
        </div>
        <div class="col-md-5">
            <label class="form-label small fw-semibold mb-1">Trocar Logo da Empresa (Opcional)</label>
            <input type="file" id="inputLogo" class="form-control form-control-sm" accept="image/*" onchange="carregarLogo(event)">
        </div>
        <div class="col-md-2">
            <button type="button" onclick="window.print()" class="btn btn-sm w-100 text-white fw-semibold" style="background: #0F2F4B;">
                <i class="bi bi-printer me-1"></i> Imprimir
            </button>
        </div>
    </div>
</div>

<div class="termo-container">
    <div class="header-termo">
        <div id="boxLogo" class="header-logo-box">
            <img id="imgLogoPreview" src="assets/img/teclevel-header.png?v=2.1.0" class="logo-preview" alt="Logo Tech Level">
        </div>
        <div class="header-text">
            <h4 class="fw-bold m-0 text-uppercase" style="color: #0F2F4B;"><span id="spanNomeEmpresa">Tech Level</span> — Controle de Ativos</h4>
            <div class="text-muted">Termo de Responsabilidade de Empréstimo de Equipamentos</div>
            <small class="text-muted">Comprovante nº <?= (int)$mov['id'] ?> &bull; Status: <strong><?= sgti_e($statusLimpo) ?></strong></small>
        </div>
    </div>

    <p class="mb-3">
        Declaro para os devidos fins que recebi do departamento de Tecnologia da Informação da
        <strong id="spanNomeEmpresaTexto">Tech Level</strong> os equipamentos abaixo discriminados, assumindo total responsabilidade
        pela sua guarda, conservação e utilização exclusivamente profissional.
    </p>

    <div class="row mb-4 p-3 border bg-light">
        <div class="col-6">
            <strong>Disponibilizado Para:</strong><br>
            <span class="text-uppercase fw-bold"><?= sgti_e($mov['disponibilizado_para']) ?></span>
        </div>
        <div class="col-6">
            <strong>Liberado Por (TI):</strong><br>
            <span><?= sgti_e($mov['liberado_por']) ?></span>
        </div>
        <div class="col-6 mt-2">
            <strong>Data/Hora de Saída:</strong><br>
            <?= !empty($mov['data_saida']) ? date('d/m/Y H:i', strtotime((string)$mov['data_saida'])) : '---' ?>
        </div>
        <div class="col-6 mt-2">
            <strong>Data/Hora de Devolução:</strong><br>
            <?= !empty($mov['data_devolucao']) ? date('d/m/Y H:i', strtotime((string)$mov['data_devolucao'])) : 'Pendente de Retorno' ?>
        </div>
    </div>

    <h6 class="fw-bold text-uppercase mb-2" style="font-size: 0.9rem;">Relação de Equipamentos e Acessórios Entregues:</h6>
    <table class="table table-bordered border-dark mb-4">
        <thead class="table-light text-center">
            <tr>
                <th style="width: 15%;">Quantidade</th>
                <th>Descrição do Equipamento / Material</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($itens as $it): ?>
            <tr>
                <td class="text-center fw-bold"><?= (int)($it['quantidade'] ?? 1) ?>x</td>
                <td><?= sgti_e($it['nome'] ?? '') ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php if (!empty($mov['observacoes'])): ?>
    <div class="mb-4">
        <strong>Observações / Condições / Nº de Série:</strong>
        <div class="p-2 border bg-light" style="font-size: 0.9rem; min-height: 48px;">
            <?= nl2br(sgti_e($mov['observacoes'])) ?>
        </div>
    </div>
    <?php endif; ?>

    <p class="mb-4 small text-muted">
        * Comprometo-me a devolver os materiais nas mesmas condições em que os recebi, salvo o desgaste natural pelo uso,
        bem como a comunicar imediatamente à equipe de TI em caso de extravio, furto ou dano técnico.
    </p>

    <?php if ($statusLimpo === 'Concluído' || $statusLimpo === 'Concluido'): ?>
    <div class="alert alert-success border py-2 small mb-4">
        <i class="bi bi-check-circle-fill me-1"></i>
        <strong>Devolução Registrada:</strong> Devolvido por <em><?= sgti_e($mov['devolvido_por'] ?: 'Não informado') ?></em>
        <?= !empty($mov['data_devolucao']) ? ' em ' . date('d/m/Y H:i', strtotime((string)$mov['data_devolucao'])) : '' ?>.
    </div>
    <?php endif; ?>

    <div class="assinatura-box">
        <div class="assinatura-col">
            <div class="linha-assinatura"></div>
            <p class="mt-1 mb-0 fw-bold">Responsável pela Liberação (TI)</p>
            <small class="text-muted"><?= sgti_e($mov['liberado_por']) ?></small>
        </div>
        <div class="assinatura-col">
            <div class="linha-assinatura"></div>
            <p class="mt-1 mb-0 fw-bold">Recebedor / Solicitante</p>
            <small class="text-muted"><?= sgti_e($mov['disponibilizado_para']) ?></small>
        </div>
    </div>
</div>

<script>
function atualizarNomeEmpresa(valor) {
    const nome = valor.trim() !== '' ? valor : 'Tech Level';
    document.getElementById('spanNomeEmpresa').textContent = nome;
    document.getElementById('spanNomeEmpresaTexto').textContent = nome;
}

function carregarLogo(event) {
    const input = event.target;
    if (!input || !input.files || !input.files[0]) return;
    const reader = new FileReader();
    reader.onload = function () {
        document.getElementById('imgLogoPreview').src = reader.result;
        document.getElementById('boxLogo').style.display = 'block';
    };
    reader.readAsDataURL(input.files[0]);
}
</script>
</body>
</html>
