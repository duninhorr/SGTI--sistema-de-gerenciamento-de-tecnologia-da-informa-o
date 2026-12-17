<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$user = sgti_require_auth('chamados.php', ['admin', 'tecnico'], true);
$tenant_id = $user['tenant_id'];
$user_name = $user['name'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Método de requisição não suportado.']);
    exit;
}

sgti_verify_csrf(true);

$allowedStatuses = [
    'Não Iniciado',
    'Em atendimento (atribuído)',
    'Em atendimento (planejado)',
    'Pendente',
    'Solucionado',
    'Concluído',
    'Fechado',
];

$id = sgti_post_int('id');
$novoStatus = sgti_post_str('status');

if (!$id || $id <= 0 || !in_array($novoStatus, $allowedStatuses, true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Parâmetros inválidos ou status não permitido.']);
    exit;
}

try {
    $pdo->beginTransaction();

    $stmtAntigo = $pdo->prepare("SELECT status FROM chamados WHERE id = ? AND tenant_id = ? LIMIT 1");
    $stmtAntigo->execute([$id, $tenant_id]);
    $statusAntigo = $stmtAntigo->fetchColumn();

    if ($statusAntigo === false) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Chamado não encontrado.']);
        exit;
    }

    $stmt = $pdo->prepare("UPDATE chamados SET status = ? WHERE id = ? AND tenant_id = ?");
    $stmt->execute([$novoStatus, $id, $tenant_id]);

    if ($statusAntigo !== $novoStatus) {
        $pdo->prepare("INSERT INTO chamados_interacoes (tenant_id, chamado_id, usuario_nome, tipo, texto, data_registro) VALUES (?, ?, ?, 'sistema', ?, NOW())")
            ->execute([$tenant_id, $id, $user_name, "Alterou o status rapidamente para: *{$novoStatus}*"]);
    }

    $pdo->commit();
    echo json_encode([
        'success'     => true,
        'message'     => 'Status atualizado com sucesso.',
        'novo_status' => $novoStatus,
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Erro ao atualizar status rápido (PDO): ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Erro interno ao atualizar no banco de dados.']);
}
exit;
