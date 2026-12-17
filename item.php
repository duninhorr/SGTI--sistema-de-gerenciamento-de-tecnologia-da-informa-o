<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$user = sgti_require_auth('estoque.php', ['admin', 'tecnico']);
$tenant_id = $user['tenant_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    if (!sgti_verify_csrf()) {
        header('Location: estoque.php?erro=csrf');
        exit;
    }

    $acao  = sgti_post_str('acao');
    $id    = sgti_post_int('id');
    $nome  = sgti_post_str('nome');
    $qtd   = sgti_post_int('quantidade');
    $valor = sgti_parse_brl($_POST['valor_unitario'] ?? 0);
    $tipo  = sgti_post_str('tipo', 'Consumo') ?: 'Consumo';

    try {
        if ($acao === 'salvar_produto' && $nome !== '' && $qtd !== null && $qtd >= 0) {
            if ($id && $id > 0) {
                $stmt = $pdo->prepare("UPDATE estoque SET nome = ?, quantidade = ?, valor_unitario = ?, tipo = ? WHERE id = ? AND tenant_id = ?");
                $stmt->execute([$nome, $qtd, $valor, $tipo, $id, $tenant_id]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO estoque (tenant_id, nome, quantidade, valor_unitario, tipo) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$tenant_id, $nome, $qtd, $valor, $tipo]);
            }
        } elseif ($acao === 'excluir_material' && $id && $id > 0) {
            $stmtRef = $pdo->prepare("SELECT COUNT(*) FROM historico_baixas WHERE estoque_id = ? AND tenant_id = ?");
            $stmtRef->execute([$id, $tenant_id]);
            if ((int)$stmtRef->fetchColumn() === 0) {
                $pdo->prepare("DELETE FROM estoque WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
            }
        }
    } catch (PDOException $e) {
        error_log('SGTI item.php error: ' . $e->getMessage());
        header('Location: estoque.php?erro=1');
        exit;
    }
}

header('Location: estoque.php');
exit;
