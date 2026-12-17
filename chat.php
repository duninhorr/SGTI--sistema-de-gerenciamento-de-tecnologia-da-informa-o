<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$isApiRequest = isset($_GET['api_conversas'])
    || isset($_GET['api_mensagens'])
    || isset($_GET['api_historico'])
    || isset($_GET['api_grupo_detalhes'])
    || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']));

$user = sgti_require_auth('chat.php', [], $isApiRequest);
$tenant_id   = $user['tenant_id'];
$user_id     = $user['id'];
$user_name   = $user['name'];
$user_nivel  = $user['nivel'];
$user_avatar = $user['avatar_path'];
$permissoesUsuarioLogado = $user['permissoes'];

// Atualiza presença online do usuário dentro do seu tenant
try {
    $pdo->prepare("UPDATE users SET last_seen = NOW() WHERE id = ? AND tenant_id = ?")
        ->execute([$user_id, $tenant_id]);
} catch (PDOException $e) {
    error_log('SGTI Chat presence error: ' . $e->getMessage());
}

/**
 * Helpers estritos de autorização Multi-Tenant para o Chat.
 */
function chat_user_in_tenant(PDO $pdo, int $targetUserId, int $tenantId): bool {
    if ($targetUserId <= 0) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND tenant_id = ? LIMIT 1");
    $stmt->execute([$targetUserId, $tenantId]);
    return (bool)$stmt->fetchColumn();
}

function chat_group_membership(PDO $pdo, int $grupoId, int $userId, int $tenantId): ?array {
    if ($grupoId <= 0) return null;
    $stmt = $pdo->prepare("
        SELECT m.papel, m.ultimo_lido_id, g.nome, g.descricao, g.avatar_path, g.criado_por
        FROM chat_grupo_membros m
        INNER JOIN chat_grupos g ON g.id = m.grupo_id AND g.tenant_id = m.tenant_id
        WHERE m.grupo_id = ? AND m.usuario_id = ? AND m.tenant_id = ?
        LIMIT 1
    ");
    $stmt->execute([$grupoId, $userId, $tenantId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function chat_safe_unlink(string $relPath, int $tenantId, string $subdir): void {
    $prefix = "uploads/{$subdir}/t{$tenantId}/";
    if (!str_starts_with($relPath, $prefix) || str_contains($relPath, '..')) {
        return;
    }
    $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
    if (is_file($abs)) {
        @unlink($abs);
    }
}

$allowedReactions = ['👍', '❤️', '😂', '😮', '👏', '✅', '🙏', '👀'];

// ============================================================================
// API 1: Lista Contatos + Grupos do Tenant (Sem Chat Geral / Global)
// ============================================================================
if (isset($_GET['api_conversas'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        // Contatos do mesmo tenant
        $stmtC = $pdo->prepare("
            SELECT u.id, u.username, u.role, u.setor_origem, u.avatar_path, u.last_seen,
                   IF(u.last_seen >= NOW() - INTERVAL 2 MINUTE, 1, 0) AS is_online,
                   COALESCE(p.silenciado, 0) AS silenciado,
                   (SELECT COUNT(*) FROM chat_geral c
                    WHERE c.tenant_id = :t1 AND c.grupo_id IS NULL
                      AND c.usuario_id = u.id AND c.destinatario_id = :me1 AND c.lido = 0) AS nao_lidos,
                   (SELECT COUNT(*) FROM chat_geral c
                    WHERE c.tenant_id = :t2 AND c.grupo_id IS NULL
                      AND c.usuario_id = u.id AND c.destinatario_id = :me2 AND c.tipo = 'alerta' AND c.lido = 0) AS tem_alerta,
                   (SELECT CASE WHEN c.anexo_path IS NOT NULL AND c.mensagem = '' THEN '📷 Imagem anexada' ELSE c.mensagem END
                    FROM chat_geral c
                    WHERE c.tenant_id = :t3 AND c.grupo_id IS NULL
                      AND ((c.usuario_id = u.id AND c.destinatario_id = :me3) OR (c.usuario_id = :me4 AND c.destinatario_id = u.id))
                    ORDER BY c.id DESC LIMIT 1) AS ultima_msg,
                   (SELECT c.data_envio
                    FROM chat_geral c
                    WHERE c.tenant_id = :t4 AND c.grupo_id IS NULL
                      AND ((c.usuario_id = u.id AND c.destinatario_id = :me5) OR (c.usuario_id = :me6 AND c.destinatario_id = u.id))
                    ORDER BY c.id DESC LIMIT 1) AS ultima_data
            FROM users u
            LEFT JOIN chat_preferencias p
                ON p.tenant_id = u.tenant_id AND p.usuario_id = :me7 AND p.tipo_alvo = 'dm' AND p.alvo_id = u.id
            WHERE u.tenant_id = :t5 AND u.id != :me8
            ORDER BY (nao_lidos > 0) DESC, ultima_data DESC, is_online DESC, u.username ASC
        ");
        $stmtC->execute([
            ':t1' => $tenant_id, ':me1' => $user_id,
            ':t2' => $tenant_id, ':me2' => $user_id,
            ':t3' => $tenant_id, ':me3' => $user_id, ':me4' => $user_id,
            ':t4' => $tenant_id, ':me5' => $user_id, ':me6' => $user_id,
            ':me7' => $user_id,
            ':t5' => $tenant_id, ':me8' => $user_id,
        ]);
        $contatos = $stmtC->fetchAll();

        // Grupos do usuário no mesmo tenant
        $stmtG = $pdo->prepare("
            SELECT g.id, g.nome, g.descricao, g.avatar_path, g.criado_por,
                   m.papel, m.ultimo_lido_id,
                   COALESCE(p.silenciado, 0) AS silenciado,
                   (SELECT COUNT(*) FROM chat_grupo_membros m2 WHERE m2.tenant_id = g.tenant_id AND m2.grupo_id = g.id) AS total_membros,
                   (SELECT COUNT(*) FROM chat_geral c
                    WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id
                      AND c.id > m.ultimo_lido_id AND c.usuario_id != :me1) AS nao_lidos,
                   (SELECT COUNT(*) FROM chat_geral c
                    WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id
                      AND c.id > m.ultimo_lido_id AND c.usuario_id != :me2 AND c.tipo = 'alerta') AS tem_alerta,
                   (SELECT CASE WHEN c.anexo_path IS NOT NULL AND c.mensagem = '' THEN CONCAT(c.usuario_nome, ': 📷 Imagem') ELSE CONCAT(c.usuario_nome, ': ', c.mensagem) END
                    FROM chat_geral c
                    WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id
                    ORDER BY c.id DESC LIMIT 1) AS ultima_msg,
                   (SELECT c.data_envio
                    FROM chat_geral c
                    WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id
                    ORDER BY c.id DESC LIMIT 1) AS ultima_data
            FROM chat_grupo_membros m
            INNER JOIN chat_grupos g ON g.id = m.grupo_id AND g.tenant_id = m.tenant_id
            LEFT JOIN chat_preferencias p
                ON p.tenant_id = g.tenant_id AND p.usuario_id = :me3 AND p.tipo_alvo = 'grupo' AND p.alvo_id = g.id
            WHERE m.tenant_id = :t1 AND m.usuario_id = :me4
            ORDER BY (nao_lidos > 0) DESC, ultima_data DESC, g.nome ASC
        ");
        $stmtG->execute([
            ':me1' => $user_id, ':me2' => $user_id, ':me3' => $user_id,
            ':t1'  => $tenant_id, ':me4' => $user_id,
        ]);
        $grupos = $stmtG->fetchAll();

        echo json_encode([
            'contatos' => $contatos,
            'grupos'   => $grupos,
        ]);
    } catch (PDOException $e) {
        error_log('SGTI Chat api_conversas error: ' . $e->getMessage());
        echo json_encode(['contatos' => [], 'grupos' => []]);
    }
    exit;
}

// ============================================================================
// API 2: Busca Mensagens de uma DM ou Grupo (Sem Global)
// ============================================================================
if (isset($_GET['api_mensagens'])) {
    header('Content-Type: application/json; charset=utf-8');
    $tipo   = ($_GET['tipo'] ?? '') === 'grupo' ? 'grupo' : 'dm';
    $alvoId = filter_input(INPUT_GET, 'alvo_id', FILTER_VALIDATE_INT);
    $limit  = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 120;
    $limit  = max(40, min(600, $limit));
    if (!$alvoId || $alvoId <= 0) {
        echo json_encode([]);
        exit;
    }

    try {
        if ($tipo === 'dm') {
            if (!chat_user_in_tenant($pdo, $alvoId, $tenant_id)) {
                http_response_code(403);
                echo json_encode([]);
                exit;
            }
            $pdo->prepare("UPDATE chat_geral SET lido = 1 WHERE tenant_id = ? AND grupo_id IS NULL AND usuario_id = ? AND destinatario_id = ? AND lido = 0")
                ->execute([$tenant_id, $alvoId, $user_id]);

            $stmt = $pdo->prepare("
                SELECT c.id, c.usuario_id, c.usuario_nome, c.destinatario_id, c.grupo_id,
                       c.mensagem, c.anexo_path, c.anexo_nome, c.anexo_mime, c.reply_to_id,
                       c.tipo, c.lido, c.editado, c.data_envio,
                       u.avatar_path AS sender_avatar,
                       u.role AS sender_role,
                       u.setor_origem AS sender_setor,
                       r.usuario_nome AS reply_usuario,
                       r.mensagem AS reply_mensagem,
                       r.anexo_path AS reply_anexo
                FROM chat_geral c
                LEFT JOIN users u ON u.id = c.usuario_id AND u.tenant_id = c.tenant_id
                LEFT JOIN chat_geral r ON r.id = c.reply_to_id AND r.tenant_id = c.tenant_id
                WHERE c.tenant_id = :tid AND c.grupo_id IS NULL
                  AND ((c.usuario_id = :me1 AND c.destinatario_id = :dest1)
                    OR (c.usuario_id = :dest2 AND c.destinatario_id = :me2))
                ORDER BY c.id DESC
                LIMIT {$limit}
            ");
            $stmt->execute([
                ':tid'   => $tenant_id,
                ':me1'   => $user_id,
                ':dest1' => $alvoId,
                ':dest2' => $alvoId,
                ':me2'   => $user_id,
            ]);
            $msgs = array_reverse($stmt->fetchAll());
        } else {
            $member = chat_group_membership($pdo, $alvoId, $user_id, $tenant_id);
            if (!$member) {
                http_response_code(403);
                echo json_encode([]);
                exit;
            }
            $stmt = $pdo->prepare("
                SELECT c.id, c.usuario_id, c.usuario_nome, c.destinatario_id, c.grupo_id,
                       c.mensagem, c.anexo_path, c.anexo_nome, c.anexo_mime, c.reply_to_id,
                       c.tipo, c.lido, c.editado, c.data_envio,
                       u.avatar_path AS sender_avatar,
                       u.role AS sender_role,
                       u.setor_origem AS sender_setor,
                       r.usuario_nome AS reply_usuario,
                       r.mensagem AS reply_mensagem,
                       r.anexo_path AS reply_anexo
                FROM chat_geral c
                LEFT JOIN users u ON u.id = c.usuario_id AND u.tenant_id = c.tenant_id
                LEFT JOIN chat_geral r ON r.id = c.reply_to_id AND r.tenant_id = c.tenant_id
                WHERE c.tenant_id = ? AND c.grupo_id = ?
                ORDER BY c.id DESC
                LIMIT {$limit}
            ");
            $stmt->execute([$tenant_id, $alvoId]);
            $msgs = array_reverse($stmt->fetchAll());

            if (!empty($msgs)) {
                $lastId = (int)$msgs[count($msgs) - 1]['id'];
                if ($lastId > (int)$member['ultimo_lido_id']) {
                    $pdo->prepare("UPDATE chat_grupo_membros SET ultimo_lido_id = ? WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ?")
                        ->execute([$lastId, $tenant_id, $alvoId, $user_id]);
                }
            }
        }

        // Carrega reações das mensagens exibidas em uma única query
        if (!empty($msgs)) {
            $ids = array_map(static fn (array $m): int => (int)$m['id'], $msgs);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmtR = $pdo->prepare("
                SELECT mensagem_id, emoji, usuario_id, usuario_nome
                FROM chat_reacoes
                WHERE tenant_id = ? AND mensagem_id IN ({$placeholders})
                ORDER BY id ASC
            ");
            $stmtR->execute(array_merge([$tenant_id], $ids));
            $reacoesPorMsg = [];
            foreach ($stmtR->fetchAll() as $rc) {
                $mId = (int)$rc['mensagem_id'];
                $em  = (string)$rc['emoji'];
                if (!isset($reacoesPorMsg[$mId][$em])) {
                    $reacoesPorMsg[$mId][$em] = ['emoji' => $em, 'count' => 0, 'eu' => false, 'nomes' => []];
                }
                $reacoesPorMsg[$mId][$em]['count']++;
                $reacoesPorMsg[$mId][$em]['nomes'][] = (string)$rc['usuario_nome'];
                if ((int)$rc['usuario_id'] === $user_id) {
                    $reacoesPorMsg[$mId][$em]['eu'] = true;
                }
            }
            foreach ($msgs as &$m) {
                $mId = (int)$m['id'];
                $m['reacoes'] = isset($reacoesPorMsg[$mId]) ? array_values($reacoesPorMsg[$mId]) : [];
            }
            unset($m);
        }

        echo json_encode($msgs);
    } catch (PDOException $e) {
        error_log('SGTI Chat api_mensagens error: ' . $e->getMessage());
        echo json_encode([]);
    }
    exit;
}

// ============================================================================
// API 3: Detalhes e Membros de um Grupo (Multi-Tenant)
// ============================================================================
if (isset($_GET['api_grupo_detalhes'])) {
    header('Content-Type: application/json; charset=utf-8');
    $grupoId = filter_input(INPUT_GET, 'grupo_id', FILTER_VALIDATE_INT);
    if (!$grupoId || $grupoId <= 0) {
        http_response_code(400);
        echo json_encode(['erro' => 'Grupo inválido.']);
        exit;
    }

    $member = chat_group_membership($pdo, $grupoId, $user_id, $tenant_id);
    if (!$member) {
        http_response_code(403);
        echo json_encode(['erro' => 'Você não participa deste grupo.']);
        exit;
    }

    $stmtM = $pdo->prepare("
        SELECT u.id, u.username, u.setor_origem, u.avatar_path, m.papel
        FROM chat_grupo_membros m
        INNER JOIN users u ON u.id = m.usuario_id AND u.tenant_id = m.tenant_id
        WHERE m.tenant_id = ? AND m.grupo_id = ?
        ORDER BY FIELD(m.papel, 'admin', 'membro'), u.username ASC
    ");
    $stmtM->execute([$tenant_id, $grupoId]);
    $membros = $stmtM->fetchAll();

    $membroIds = array_map(static fn (array $r): int => (int)$r['id'], $membros);
    $stmtDisp = $pdo->prepare("SELECT id, username, setor_origem, avatar_path FROM users WHERE tenant_id = ? ORDER BY username ASC");
    $stmtDisp->execute([$tenant_id]);
    $disponiveis = array_values(array_filter(
        $stmtDisp->fetchAll(),
        static fn (array $u): bool => !in_array((int)$u['id'], $membroIds, true)
    ));

    echo json_encode([
        'grupo' => [
            'id'          => $grupoId,
            'nome'        => $member['nome'],
            'descricao'   => $member['descricao'] ?? '',
            'avatar_path' => $member['avatar_path'] ?? '',
            'meu_papel'   => $member['papel'],
            'pode_gerir'  => ($member['papel'] === 'admin' || $user_nivel === 'admin'),
        ],
        'membros'     => $membros,
        'disponiveis' => $disponiveis,
    ]);
    exit;
}

// ============================================================================
// API 3B: Histórico Pesquisável e Exportável da Conversa Ativa (Multi-Tenant)
// ============================================================================
if (isset($_GET['api_historico'])) {
    $tipo     = ($_GET['tipo'] ?? '') === 'grupo' ? 'grupo' : 'dm';
    $alvoId   = filter_input(INPUT_GET, 'alvo_id', FILTER_VALIDATE_INT) ?: 0;
    $busca    = trim((string)($_GET['q'] ?? ''));
    $de       = sgti_get_date('de', '');
    $ate      = sgti_get_date('ate', '');
    $tipoMsg  = trim((string)($_GET['tipo_msg'] ?? 'todas'));
    $pagina   = max(1, filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT) ?: 1);
    $export   = trim((string)($_GET['export'] ?? ''));
    $porPag   = 40;
    $offset   = ($pagina - 1) * $porPag;

    if ($alvoId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['erro' => 'Conversa inválida.']);
        exit;
    }

    if ($tipo === 'dm' && !chat_user_in_tenant($pdo, $alvoId, $tenant_id)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['erro' => 'Contato fora da sua organização.']);
        exit;
    }
    if ($tipo === 'grupo' && !chat_group_membership($pdo, $alvoId, $user_id, $tenant_id)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['erro' => 'Você não participa deste grupo.']);
        exit;
    }

    $where = ["c.tenant_id = ?"];
    $params = [$tenant_id];
    if ($tipo === 'dm') {
        $where[] = "c.grupo_id IS NULL AND ((c.usuario_id = ? AND c.destinatario_id = ?) OR (c.usuario_id = ? AND c.destinatario_id = ?))";
        array_push($params, $user_id, $alvoId, $alvoId, $user_id);
    } else {
        $where[] = "c.grupo_id = ?";
        $params[] = $alvoId;
    }

    if ($busca !== '') {
        $where[] = "(c.mensagem LIKE ? OR c.usuario_nome LIKE ? OR c.anexo_nome LIKE ?)";
        $like = '%' . $busca . '%';
        array_push($params, $like, $like, $like);
    }
    if ($de !== '') {
        $where[] = "DATE(c.data_envio) >= ?";
        $params[] = $de;
    }
    if ($ate !== '') {
        $where[] = "DATE(c.data_envio) <= ?";
        $params[] = $ate;
    }
    if ($tipoMsg === 'imagens') {
        $where[] = "c.anexo_path IS NOT NULL";
    } elseif ($tipoMsg === 'alertas') {
        $where[] = "c.tipo = 'alerta'";
    }

    $whereSql = implode(' AND ', $where);

    try {
        if ($export === 'csv') {
            $stmtExp = $pdo->prepare("
                SELECT c.data_envio, c.usuario_nome, c.tipo, c.mensagem, c.anexo_nome
                FROM chat_geral c
                WHERE {$whereSql}
                ORDER BY c.id DESC
                LIMIT 2000
            ");
            $stmtExp->execute($params);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="historico_conversa_' . $tipo . '_' . $alvoId . '_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Data/Hora', 'Remetente', 'Tipo', 'Mensagem', 'Anexo'], ';');
            while ($r = $stmtExp->fetch(PDO::FETCH_ASSOC)) {
                fputcsv($out, [$r['data_envio'], $r['usuario_nome'], $r['tipo'], $r['mensagem'], $r['anexo_nome'] ?? ''], ';');
            }
            fclose($out);
            exit;
        }

        header('Content-Type: application/json; charset=utf-8');
        $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM chat_geral c WHERE {$whereSql}");
        $stmtCnt->execute($params);
        $total = (int)$stmtCnt->fetchColumn();

        $stmtList = $pdo->prepare("
            SELECT c.id, c.usuario_id, c.usuario_nome, c.mensagem, c.anexo_path, c.anexo_nome, c.tipo, c.editado, c.data_envio
            FROM chat_geral c
            WHERE {$whereSql}
            ORDER BY c.id DESC
            LIMIT {$porPag} OFFSET {$offset}
        ");
        $stmtList->execute($params);
        $itens = $stmtList->fetchAll();

        echo json_encode([
            'total'       => $total,
            'pagina'      => $pagina,
            'por_pagina'  => $porPag,
            'total_pags'  => max(1, (int)ceil($total / $porPag)),
            'itens'       => $itens,
        ]);
    } catch (PDOException $e) {
        error_log('SGTI Chat api_historico error: ' . $e->getMessage());
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['total' => 0, 'pagina' => 1, 'total_pags' => 1, 'itens' => []]);
    }
    exit;
}

// ============================================================================
// API 4: Ações POST (Mensagens, Prints/Fotos, Grupos, Silenciar, Reações, Avatar)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    header('Content-Type: application/json; charset=utf-8');
    sgti_verify_csrf(true);
    $acao = sgti_post_str('acao');

    try {
        // 1. ENVIAR MENSAGEM (Texto e/ou Foto/Print + Reply opcional)
        if ($acao === 'enviar') {
            $tipo    = sgti_post_str('tipo') === 'grupo' ? 'grupo' : 'dm';
            $alvoId  = sgti_post_int('alvo_id') ?? 0;
            $msg     = sgti_post_str('mensagem');
            $replyId = sgti_post_int('reply_to_id');

            if ($alvoId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Selecione um contato ou grupo.']);
                exit;
            }

            if ($tipo === 'dm') {
                if (!chat_user_in_tenant($pdo, $alvoId, $tenant_id)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'erro', 'msg' => 'Destinatário fora da sua organização.']);
                    exit;
                }
            } else {
                if (!chat_group_membership($pdo, $alvoId, $user_id, $tenant_id)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'erro', 'msg' => 'Você não pertence a este grupo.']);
                    exit;
                }
            }

            $anexoPath = null;
            $anexoNome = null;
            $anexoMime = null;
            if (isset($_FILES['anexo']) && ($_FILES['anexo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $up = sgti_save_image_upload($_FILES['anexo'], 'chat', $tenant_id);
                if (isset($up['error'])) {
                    http_response_code(400);
                    echo json_encode(['status' => 'erro', 'msg' => $up['error']]);
                    exit;
                }
                $anexoPath = $up['path'];
                $anexoNome = $up['name'];
                $anexoMime = $up['mime'];
            }

            if ($msg === '' && $anexoPath === null) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Envie uma mensagem ou anexe uma imagem.']);
                exit;
            }

            // Valida reply_to_id na mesma conversa e mesmo tenant
            $validReplyId = null;
            if ($replyId && $replyId > 0) {
                if ($tipo === 'dm') {
                    $chkR = $pdo->prepare("SELECT id FROM chat_geral WHERE id = ? AND tenant_id = ? AND grupo_id IS NULL AND ((usuario_id = ? AND destinatario_id = ?) OR (usuario_id = ? AND destinatario_id = ?)) LIMIT 1");
                    $chkR->execute([$replyId, $tenant_id, $user_id, $alvoId, $alvoId, $user_id]);
                } else {
                    $chkR = $pdo->prepare("SELECT id FROM chat_geral WHERE id = ? AND tenant_id = ? AND grupo_id = ? LIMIT 1");
                    $chkR->execute([$replyId, $tenant_id, $alvoId]);
                }
                if ($chkR->fetchColumn()) {
                    $validReplyId = $replyId;
                }
            }

            $destCol = $tipo === 'dm' ? $alvoId : null;
            $grpCol  = $tipo === 'grupo' ? $alvoId : null;
            $stmt = $pdo->prepare("
                INSERT INTO chat_geral
                    (tenant_id, usuario_id, usuario_nome, destinatario_id, grupo_id, mensagem, anexo_path, anexo_nome, anexo_mime, reply_to_id, tipo, lido)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'texto', 0)
            ");
            $stmt->execute([$tenant_id, $user_id, $user_name, $destCol, $grpCol, $msg, $anexoPath, $anexoNome, $anexoMime, $validReplyId]);
            $newId = (int)$pdo->lastInsertId();

            if ($tipo === 'grupo') {
                $pdo->prepare("UPDATE chat_grupo_membros SET ultimo_lido_id = ? WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ?")
                    ->execute([$newId, $tenant_id, $alvoId, $user_id]);
            }

            echo json_encode(['status' => 'sucesso', 'id' => $newId]);
            exit;
        }

        // 2. EDITAR MENSAGEM PRÓPRIA
        if ($acao === 'editar') {
            $msgId     = sgti_post_int('msg_id') ?? 0;
            $novoTexto = sgti_post_str('mensagem');
            if ($msgId > 0 && $novoTexto !== '') {
                $pdo->prepare("UPDATE chat_geral SET mensagem = ?, editado = 1 WHERE id = ? AND usuario_id = ? AND tenant_id = ?")
                    ->execute([$novoTexto, $msgId, $user_id, $tenant_id]);
                echo json_encode(['status' => 'sucesso']);
            } else {
                echo json_encode(['status' => 'erro', 'msg' => 'Dados inválidos.']);
            }
            exit;
        }

        // 3. EXCLUIR MENSAGEM (Dono, Admin do Tenant ou Admin do Grupo)
        if ($acao === 'excluir') {
            $msgId = sgti_post_int('msg_id') ?? 0;
            if ($msgId > 0) {
                $stmtM = $pdo->prepare("SELECT id, usuario_id, grupo_id, anexo_path FROM chat_geral WHERE id = ? AND tenant_id = ? LIMIT 1");
                $stmtM->execute([$msgId, $tenant_id]);
                $msgRow = $stmtM->fetch();

                if ($msgRow) {
                    $podeApagar = ((int)$msgRow['usuario_id'] === $user_id) || ($user_nivel === 'admin');
                    if (!$podeApagar && !empty($msgRow['grupo_id'])) {
                        $mem = chat_group_membership($pdo, (int)$msgRow['grupo_id'], $user_id, $tenant_id);
                        if ($mem && $mem['papel'] === 'admin') {
                            $podeApagar = true;
                        }
                    }
                    if ($podeApagar) {
                        if (!empty($msgRow['anexo_path'])) {
                            chat_safe_unlink((string)$msgRow['anexo_path'], $tenant_id, 'chat');
                        }
                        $pdo->prepare("DELETE FROM chat_reacoes WHERE mensagem_id = ? AND tenant_id = ?")->execute([$msgId, $tenant_id]);
                        $pdo->prepare("DELETE FROM chat_geral WHERE id = ? AND tenant_id = ?")->execute([$msgId, $tenant_id]);
                        echo json_encode(['status' => 'sucesso']);
                        exit;
                    }
                }
            }
            http_response_code(403);
            echo json_encode(['status' => 'erro', 'msg' => 'Sem permissão para apagar esta mensagem.']);
            exit;
        }

        // 4. REAGIR COM EMOJI
        if ($acao === 'reagir') {
            $msgId = sgti_post_int('msg_id') ?? 0;
            $emoji = sgti_post_str('emoji');
            if ($msgId <= 0 || !in_array($emoji, $allowedReactions, true)) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Reação inválida.']);
                exit;
            }
            $stmtM = $pdo->prepare("SELECT usuario_id, destinatario_id, grupo_id FROM chat_geral WHERE id = ? AND tenant_id = ? LIMIT 1");
            $stmtM->execute([$msgId, $tenant_id]);
            $m = $stmtM->fetch();
            if (!$m) {
                http_response_code(404);
                echo json_encode(['status' => 'erro', 'msg' => 'Mensagem não encontrada.']);
                exit;
            }
            $canSee = !empty($m['grupo_id'])
                ? (bool)chat_group_membership($pdo, (int)$m['grupo_id'], $user_id, $tenant_id)
                : ((int)$m['usuario_id'] === $user_id || (int)$m['destinatario_id'] === $user_id);

            if (!$canSee) {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                exit;
            }

            $chk = $pdo->prepare("SELECT id FROM chat_reacoes WHERE tenant_id = ? AND mensagem_id = ? AND usuario_id = ? AND emoji = ? LIMIT 1");
            $chk->execute([$tenant_id, $msgId, $user_id, $emoji]);
            $existing = $chk->fetchColumn();
            if ($existing) {
                $pdo->prepare("DELETE FROM chat_reacoes WHERE id = ? AND tenant_id = ?")->execute([(int)$existing, $tenant_id]);
            } else {
                $pdo->prepare("INSERT INTO chat_reacoes (tenant_id, mensagem_id, usuario_id, usuario_nome, emoji) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$tenant_id, $msgId, $user_id, $user_name, $emoji]);
            }
            echo json_encode(['status' => 'sucesso']);
            exit;
        }

        // 5. SILENCIAR / REATIVAR NOTIFICAÇÕES
        if ($acao === 'silenciar') {
            $tipo   = sgti_post_str('tipo') === 'grupo' ? 'grupo' : 'dm';
            $alvoId = sgti_post_int('alvo_id') ?? 0;
            if ($alvoId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'erro']);
                exit;
            }
            if ($tipo === 'dm' && !chat_user_in_tenant($pdo, $alvoId, $tenant_id)) {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Contato fora da organização.']);
                exit;
            }
            if ($tipo === 'grupo' && !chat_group_membership($pdo, $alvoId, $user_id, $tenant_id)) {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Você não participa deste grupo.']);
                exit;
            }
            $chk = $pdo->prepare("SELECT id, silenciado FROM chat_preferencias WHERE tenant_id = ? AND usuario_id = ? AND tipo_alvo = ? AND alvo_id = ? LIMIT 1");
            $chk->execute([$tenant_id, $user_id, $tipo, $alvoId]);
            $row = $chk->fetch();
            if ($row) {
                $novo = (int)$row['silenciado'] === 1 ? 0 : 1;
                $pdo->prepare("UPDATE chat_preferencias SET silenciado = ? WHERE id = ? AND tenant_id = ? AND usuario_id = ?")
                    ->execute([$novo, (int)$row['id'], $tenant_id, $user_id]);
            } else {
                $novo = 1;
                $pdo->prepare("INSERT INTO chat_preferencias (tenant_id, usuario_id, tipo_alvo, alvo_id, silenciado) VALUES (?, ?, ?, ?, 1)")
                    ->execute([$tenant_id, $user_id, $tipo, $alvoId]);
            }
            echo json_encode(['status' => 'sucesso', 'silenciado' => $novo]);
            exit;
        }

        // 6. CHAMAR ATENÇÃO (NUDGE)
        if ($acao === 'chamar_atencao') {
            $tipo   = sgti_post_str('tipo') === 'grupo' ? 'grupo' : 'dm';
            $alvoId = sgti_post_int('alvo_id') ?? 0;
            if ($alvoId <= 0) {
                echo json_encode(['status' => 'erro', 'msg' => 'Selecione uma conversa.']);
                exit;
            }
            if ($tipo === 'dm' && !chat_user_in_tenant($pdo, $alvoId, $tenant_id)) {
                http_response_code(403);
                echo json_encode(['status' => 'erro']);
                exit;
            }
            if ($tipo === 'grupo' && !chat_group_membership($pdo, $alvoId, $user_id, $tenant_id)) {
                http_response_code(403);
                echo json_encode(['status' => 'erro']);
                exit;
            }

            $agora = time();
            $ultimoAlerta = (int)($_SESSION['last_nudge_time'] ?? 0);
            $tempoEspera = 40;
            if (($agora - $ultimoAlerta) < $tempoEspera) {
                echo json_encode(['status' => 'cooldown', 'restante' => $tempoEspera - ($agora - $ultimoAlerta)]);
                exit;
            }
            $_SESSION['last_nudge_time'] = $agora;

            $destCol = $tipo === 'dm' ? $alvoId : null;
            $grpCol  = $tipo === 'grupo' ? $alvoId : null;
            $pdo->prepare("INSERT INTO chat_geral (tenant_id, usuario_id, usuario_nome, destinatario_id, grupo_id, mensagem, tipo, lido) VALUES (?, ?, ?, ?, ?, 'solicitou sua atenção!', 'alerta', 0)")
                ->execute([$tenant_id, $user_id, $user_name, $destCol, $grpCol]);
            echo json_encode(['status' => 'sucesso']);
            exit;
        }

        // 7. CRIAR NOVO GRUPO (Multi-Tenant)
        if ($acao === 'criar_grupo') {
            $nome = sgti_post_str('nome');
            $desc = sgti_post_str('descricao');
            $membrosRaw = isset($_POST['membros']) && is_array($_POST['membros']) ? $_POST['membros'] : [];

            if (mb_strlen($nome) < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Informe um nome para o grupo (mín. 2 caracteres).']);
                exit;
            }

            $avatarPath = null;
            if (isset($_FILES['avatar']) && ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $up = sgti_save_image_upload($_FILES['avatar'], 'avatars', $tenant_id);
                if (isset($up['error'])) {
                    http_response_code(400);
                    echo json_encode(['status' => 'erro', 'msg' => $up['error']]);
                    exit;
                }
                $avatarPath = $up['path'];
            }

            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO chat_grupos (tenant_id, nome, descricao, avatar_path, criado_por) VALUES (?, ?, ?, ?, ?)")
                ->execute([$tenant_id, $nome, $desc, $avatarPath, $user_id]);
            $grupoId = (int)$pdo->lastInsertId();

            $stmtAdd = $pdo->prepare("INSERT IGNORE INTO chat_grupo_membros (tenant_id, grupo_id, usuario_id, papel) VALUES (?, ?, ?, ?)");
            $stmtAdd->execute([$tenant_id, $grupoId, $user_id, 'admin']);

            foreach ($membrosRaw as $mRaw) {
                $mId = (int)$mRaw;
                if ($mId > 0 && $mId !== $user_id && chat_user_in_tenant($pdo, $mId, $tenant_id)) {
                    $stmtAdd->execute([$tenant_id, $grupoId, $mId, 'membro']);
                }
            }

            $pdo->prepare("INSERT INTO chat_geral (tenant_id, usuario_id, usuario_nome, grupo_id, mensagem, tipo, lido) VALUES (?, ?, ?, ?, ?, 'sistema', 1)")
                ->execute([$tenant_id, $user_id, $user_name, $grupoId, "criou o grupo \"{$nome}\"."]);
            $pdo->commit();

            echo json_encode(['status' => 'sucesso', 'grupo_id' => $grupoId, 'nome' => $nome]);
            exit;
        }

        // 8. GERENCIAR GRUPO (Renomear, Foto, Adicionar/Remover Membro, Promover/Rebaixar)
        if ($acao === 'gerenciar_grupo') {
            $grupoId = sgti_post_int('grupo_id') ?? 0;
            $subAcao = sgti_post_str('subacao');
            $mem = chat_group_membership($pdo, $grupoId, $user_id, $tenant_id);
            if (!$mem || ($mem['papel'] !== 'admin' && $user_nivel !== 'admin')) {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Apenas administradores do grupo podem gerenciá-lo.']);
                exit;
            }

            if ($subAcao === 'atualizar_info') {
                $nome = sgti_post_str('nome');
                $desc = sgti_post_str('descricao');
                if (mb_strlen($nome) < 2) {
                    echo json_encode(['status' => 'erro', 'msg' => 'Nome inválido.']);
                    exit;
                }
                $newAvatar = $mem['avatar_path'];
                if (isset($_FILES['avatar']) && ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $up = sgti_save_image_upload($_FILES['avatar'], 'avatars', $tenant_id);
                    if (isset($up['error'])) {
                        echo json_encode(['status' => 'erro', 'msg' => $up['error']]);
                        exit;
                    }
                    if (!empty($mem['avatar_path'])) {
                        chat_safe_unlink((string)$mem['avatar_path'], $tenant_id, 'avatars');
                    }
                    $newAvatar = $up['path'];
                }
                $pdo->prepare("UPDATE chat_grupos SET nome = ?, descricao = ?, avatar_path = ? WHERE id = ? AND tenant_id = ?")
                    ->execute([$nome, $desc, $newAvatar, $grupoId, $tenant_id]);
                echo json_encode(['status' => 'sucesso', 'nome' => $nome, 'avatar_path' => $newAvatar]);
                exit;
            }

            if ($subAcao === 'adicionar_membro') {
                $novoUid = sgti_post_int('usuario_id') ?? 0;
                if ($novoUid > 0 && chat_user_in_tenant($pdo, $novoUid, $tenant_id)) {
                    $pdo->prepare("INSERT IGNORE INTO chat_grupo_membros (tenant_id, grupo_id, usuario_id, papel) VALUES (?, ?, ?, 'membro')")
                        ->execute([$tenant_id, $grupoId, $novoUid]);
                    $stmtUN = $pdo->prepare("SELECT username FROM users WHERE id = ? AND tenant_id = ? LIMIT 1");
                    $stmtUN->execute([$novoUid, $tenant_id]);
                    $uNome = (string)($stmtUN->fetchColumn() ?: 'Usuário');
                    $pdo->prepare("INSERT INTO chat_geral (tenant_id, usuario_id, usuario_nome, grupo_id, mensagem, tipo, lido) VALUES (?, ?, ?, ?, ?, 'sistema', 1)")
                        ->execute([$tenant_id, $user_id, $user_name, $grupoId, "adicionou {$uNome} ao grupo."]);
                    echo json_encode(['status' => 'sucesso']);
                    exit;
                }
                echo json_encode(['status' => 'erro', 'msg' => 'Usuário inválido.']);
                exit;
            }

            if ($subAcao === 'remover_membro') {
                $remUid = sgti_post_int('usuario_id') ?? 0;
                if ($remUid > 0 && $remUid !== $user_id) {
                    $pdo->prepare("DELETE FROM chat_grupo_membros WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ?")
                        ->execute([$tenant_id, $grupoId, $remUid]);
                    echo json_encode(['status' => 'sucesso']);
                    exit;
                }
                echo json_encode(['status' => 'erro', 'msg' => 'Não foi possível remover este membro.']);
                exit;
            }

            if ($subAcao === 'alternar_papel') {
                $targetUid = sgti_post_int('usuario_id') ?? 0;
                if ($targetUid > 0 && $targetUid !== $user_id) {
                    $pdo->prepare("UPDATE chat_grupo_membros SET papel = IF(papel = 'admin', 'membro', 'admin') WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ?")
                        ->execute([$tenant_id, $grupoId, $targetUid]);
                    echo json_encode(['status' => 'sucesso']);
                    exit;
                }
            }
            echo json_encode(['status' => 'erro', 'msg' => 'Subação inválida.']);
            exit;
        }

        // 9. SAIR DO GRUPO
        if ($acao === 'sair_grupo') {
            $grupoId = sgti_post_int('grupo_id') ?? 0;
            $mem = chat_group_membership($pdo, $grupoId, $user_id, $tenant_id);
            if ($mem) {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM chat_grupo_membros WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ?")
                    ->execute([$tenant_id, $grupoId, $user_id]);
                $stmtRest = $pdo->prepare("SELECT usuario_id, papel FROM chat_grupo_membros WHERE tenant_id = ? AND grupo_id = ? ORDER BY id ASC");
                $stmtRest->execute([$tenant_id, $grupoId]);
                $restantes = $stmtRest->fetchAll();

                if (empty($restantes)) {
                    if (!empty($mem['avatar_path'])) {
                        chat_safe_unlink((string)$mem['avatar_path'], $tenant_id, 'avatars');
                    }
                    $stmtImgs = $pdo->prepare("SELECT anexo_path FROM chat_geral WHERE tenant_id = ? AND grupo_id = ? AND anexo_path IS NOT NULL");
                    $stmtImgs->execute([$tenant_id, $grupoId]);
                    foreach ($stmtImgs->fetchAll(PDO::FETCH_COLUMN) as $p) {
                        chat_safe_unlink((string)$p, $tenant_id, 'chat');
                    }
                    $pdo->prepare("DELETE r FROM chat_reacoes r INNER JOIN chat_geral c ON c.id = r.mensagem_id AND r.tenant_id = c.tenant_id WHERE c.tenant_id = ? AND c.grupo_id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->prepare("DELETE FROM chat_geral WHERE tenant_id = ? AND grupo_id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->prepare("DELETE FROM chat_preferencias WHERE tenant_id = ? AND tipo_alvo = 'grupo' AND alvo_id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->prepare("DELETE FROM chat_grupos WHERE tenant_id = ? AND id = ?")->execute([$tenant_id, $grupoId]);
                } else {
                    $temAdmin = false;
                    foreach ($restantes as $r) {
                        if ($r['papel'] === 'admin') $temAdmin = true;
                    }
                    if (!$temAdmin) {
                        $pdo->prepare("UPDATE chat_grupo_membros SET papel = 'admin' WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ?")
                            ->execute([$tenant_id, $grupoId, (int)$restantes[0]['usuario_id']]);
                    }
                    $pdo->prepare("INSERT INTO chat_geral (tenant_id, usuario_id, usuario_nome, grupo_id, mensagem, tipo, lido) VALUES (?, ?, ?, ?, 'saiu do grupo.', 'sistema', 1)")
                        ->execute([$tenant_id, $user_id, $user_name, $grupoId]);
                }
                $pdo->commit();
                echo json_encode(['status' => 'sucesso']);
                exit;
            }
            http_response_code(403);
            echo json_encode(['status' => 'erro']);
            exit;
        }

        // 10. EXCLUIR GRUPO
        if ($acao === 'excluir_grupo') {
            $grupoId = sgti_post_int('grupo_id') ?? 0;
            $mem = chat_group_membership($pdo, $grupoId, $user_id, $tenant_id);
            if (!$mem || ($mem['papel'] !== 'admin' && $user_nivel !== 'admin')) {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Sem permissão para excluir o grupo.']);
                exit;
            }
            $pdo->beginTransaction();
            if (!empty($mem['avatar_path'])) {
                chat_safe_unlink((string)$mem['avatar_path'], $tenant_id, 'avatars');
            }
            $stmtImgs = $pdo->prepare("SELECT anexo_path FROM chat_geral WHERE tenant_id = ? AND grupo_id = ? AND anexo_path IS NOT NULL");
            $stmtImgs->execute([$tenant_id, $grupoId]);
            foreach ($stmtImgs->fetchAll(PDO::FETCH_COLUMN) as $p) {
                chat_safe_unlink((string)$p, $tenant_id, 'chat');
            }
            $pdo->prepare("DELETE r FROM chat_reacoes r INNER JOIN chat_geral c ON c.id = r.mensagem_id AND r.tenant_id = c.tenant_id WHERE c.tenant_id = ? AND c.grupo_id = ?")->execute([$tenant_id, $grupoId]);
            $pdo->prepare("DELETE FROM chat_geral WHERE tenant_id = ? AND grupo_id = ?")->execute([$tenant_id, $grupoId]);
            $pdo->prepare("DELETE FROM chat_grupo_membros WHERE tenant_id = ? AND grupo_id = ?")->execute([$tenant_id, $grupoId]);
            $pdo->prepare("DELETE FROM chat_preferencias WHERE tenant_id = ? AND tipo_alvo = 'grupo' AND alvo_id = ?")->execute([$tenant_id, $grupoId]);
            $pdo->prepare("DELETE FROM chat_grupos WHERE tenant_id = ? AND id = ?")->execute([$tenant_id, $grupoId]);
            $pdo->commit();
            echo json_encode(['status' => 'sucesso']);
            exit;
        }

        // 11. ATUALIZAR / REMOVER FOTO DE PERFIL DO USUÁRIO LOGADO
        if ($acao === 'atualizar_avatar') {
            if (sgti_post_str('remover') === '1') {
                if ($user_avatar !== '') {
                    chat_safe_unlink($user_avatar, $tenant_id, 'avatars');
                }
                $pdo->prepare("UPDATE users SET avatar_path = NULL WHERE id = ? AND tenant_id = ?")->execute([$user_id, $tenant_id]);
                echo json_encode(['status' => 'sucesso', 'avatar_path' => '']);
                exit;
            }
            if (!isset($_FILES['avatar'])) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Selecione uma imagem.']);
                exit;
            }
            $up = sgti_save_image_upload($_FILES['avatar'], 'avatars', $tenant_id);
            if (isset($up['error'])) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => $up['error']]);
                exit;
            }
            if ($user_avatar !== '') {
                chat_safe_unlink($user_avatar, $tenant_id, 'avatars');
            }
            $pdo->prepare("UPDATE users SET avatar_path = ? WHERE id = ? AND tenant_id = ?")->execute([$up['path'], $user_id, $tenant_id]);
            echo json_encode(['status' => 'sucesso', 'avatar_path' => $up['path']]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['status' => 'erro', 'msg' => 'Ação inválida.']);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('SGTI Chat POST error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => 'erro', 'msg' => 'Erro interno ao processar operação.']);
    }
    exit;
}

// Deep-link opcional vindo de Configurações (ex.: chat.php?grupo=5 ou chat.php?dm=2)
$autoOpenGrupo = filter_input(INPUT_GET, 'grupo', FILTER_VALIDATE_INT) ?: 0;
$autoOpenDm    = filter_input(INPUT_GET, 'dm', FILTER_VALIDATE_INT) ?: 0;

$extraCss = '
.chat-layout { height: calc(100vh - 142px); min-height: 490px; display: flex; gap: 12px; }
.chat-sidebar { width: 310px; display: flex; flex-direction: column; flex-shrink: 0; }
.chat-sidebar-search { padding: 8px 10px; border-bottom: 1px solid var(--sgti-border); background: var(--sgti-surface-alt); }
.chat-filter-pills { display: flex; gap: 4px; margin-top: 7px; }
.chat-filter-pill { flex: 1; border: 1px solid var(--sgti-border); background: var(--sgti-surface); color: var(--sgti-text-muted); font-size: 0.72rem; font-weight: 600; padding: 4px 6px; border-radius: 3px; cursor: pointer; text-align: center; }
.chat-filter-pill.active { background: var(--sgti-primary); color: #fff; border-color: var(--sgti-primary-hover); }
.chat-list { flex: 1; overflow-y: auto; padding: 6px; }
.conv-item { padding: 8px 10px; border-radius: 3px; cursor: pointer; display: flex; align-items: center; gap: 10px; border: 1px solid transparent; border-left: 3px solid transparent; margin-bottom: 2px; transition: background-color 0.14s; }
.conv-item:hover { background: var(--sgti-table-hover); }
.conv-item.active { background: var(--sgti-primary-soft); border-color: rgba(65,119,155,0.22); border-left-color: var(--sgti-primary); }
.conv-item.has-unread { background: rgba(65,119,155,0.06); border-left-color: var(--sgti-primary); }
.conv-item.has-alert { background: var(--sgti-warning-soft) !important; border-left-color: var(--sgti-warning) !important; }
.conv-avatar-wrap { position: relative; flex-shrink: 0; width: 36px; height: 36px; }
.conv-avatar { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 0.78rem; background: var(--sgti-primary-soft); color: var(--sgti-primary); border: 1px solid var(--sgti-border); }
.conv-avatar.group-av { background: rgba(80, 130, 125, 0.16); color: var(--sgti-teal); border-radius: 6px; }
.presence-dot { position: absolute; right: -1px; bottom: -1px; width: 10px; height: 10px; border-radius: 50%; border: 2px solid var(--sgti-surface); }
.presence-online { background-color: var(--sgti-success); }
.presence-offline { background-color: #9AA6B2; }
.unread-badge { background: var(--sgti-primary); color: #fff; font-size: 0.68rem; font-weight: 700; min-width: 19px; height: 19px; padding: 0 5px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; }
.unread-badge.muted { background: var(--sgti-neutral); opacity: 0.75; }
.conv-name-row { display: flex; align-items: center; gap: 5px; min-width: 0; }
.conv-role-tag { display: inline-block; font-size: 0.63rem; font-weight: 600; line-height: 1.25; padding: 1px 5px; border-radius: 3px; background: var(--sgti-surface-alt); color: var(--sgti-text-muted); border: 1px solid var(--sgti-border); white-space: nowrap; flex-shrink: 0; max-width: 118px; overflow: hidden; text-overflow: ellipsis; }
.conv-item.active .conv-role-tag { background: rgba(255,255,255,0.65); color: var(--sgti-primary-hover); border-color: rgba(65,119,155,0.28); }
.msg-sender-tag { font-size: 0.63rem; font-weight: 500; color: var(--sgti-text-muted); background: var(--sgti-surface); border: 1px solid var(--sgti-border); border-radius: 3px; padding: 0 4px; margin-left: 5px; }

.chat-main { flex: 1; display: flex; flex-direction: column; min-width: 0; position: relative; }
.chat-main.drag-over { outline: 2px dashed var(--sgti-primary); outline-offset: -4px; }
.chat-header { padding: 9px 14px; background: var(--sgti-header-bg); border-bottom: 1px solid var(--sgti-border); display: flex; align-items: center; justify-content: space-between; gap: 10px; min-height: 54px; }
.chat-messages { flex: 1; overflow-y: auto; padding: 14px 16px; display: flex; flex-direction: column; gap: 8px; background: var(--sgti-surface); }
.chat-date-divider { align-self: center; font-size: 0.69rem; font-weight: 600; color: var(--sgti-text-muted); background: var(--sgti-surface-alt); border: 1px solid var(--sgti-border); padding: 2px 10px; border-radius: 10px; margin: 6px 0; }
.msg-row { display: flex; align-items: flex-end; gap: 8px; max-width: 78%; position: relative; }
.msg-row.me { align-self: flex-end; flex-direction: row-reverse; }
.msg-row.other { align-self: flex-start; }
.msg-mini-av { width: 26px; height: 26px; border-radius: 50%; object-fit: cover; flex-shrink: 0; display: flex; align-items: center; justify-content: center; font-size: 0.65rem; font-weight: 700; background: var(--sgti-primary-soft); color: var(--sgti-primary); border: 1px solid var(--sgti-border); }
.chat-bubble { padding: 8px 12px; border-radius: 5px; font-size: 0.85rem; line-height: 1.45; position: relative; min-width: 110px; word-break: break-word; }
.chat-bubble.me { background: var(--sgti-primary); color: #fff; border-bottom-right-radius: 1px; }
.chat-bubble.other { background: var(--sgti-surface-alt); color: var(--sgti-text); border: 1px solid var(--sgti-border); border-bottom-left-radius: 1px; }
.chat-bubble-sys { align-self: center; background: var(--sgti-surface-alt); color: var(--sgti-text-muted); border: 1px solid var(--sgti-border); font-size: 0.74rem; padding: 4px 12px; border-radius: 3px; text-align: center; }
.chat-bubble-alerta { align-self: center; background: var(--sgti-warning-soft); color: var(--sgti-warning); border: 1px dashed var(--sgti-warning); font-size: 0.78rem; font-weight: 600; padding: 5px 14px; border-radius: 3px; text-align: center; width: 100%; }
.msg-quote { font-size: 0.75rem; padding: 4px 8px; margin-bottom: 5px; border-radius: 3px; border-left: 3px solid rgba(255,255,255,0.55); background: rgba(0,0,0,0.14); }
.chat-bubble.other .msg-quote { border-left-color: var(--sgti-primary); background: rgba(65,119,155,0.08); color: var(--sgti-text-muted); }
.msg-attachment-img { display: block; max-width: 260px; max-height: 220px; width: auto; height: auto; border-radius: 3px; margin-top: 4px; margin-bottom: 4px; cursor: zoom-in; border: 1px solid rgba(0,0,0,0.12); background: #fff; }
.msg-hover-bar { opacity: 0; transition: opacity 0.14s; display: inline-flex; align-items: center; gap: 3px; background: var(--sgti-surface); border: 1px solid var(--sgti-border); border-radius: 3px; padding: 2px 4px; box-shadow: 0 2px 6px rgba(0,0,0,0.08); }
.msg-row:hover .msg-hover-bar { opacity: 1; }
.msg-action-btn { background: transparent; border: none; color: var(--sgti-text-muted); font-size: 0.76rem; padding: 2px 4px; cursor: pointer; border-radius: 2px; line-height: 1; }
.msg-action-btn:hover { background: var(--sgti-table-hover); color: var(--sgti-primary); }
.msg-reactions { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
.reaction-chip { font-size: 0.72rem; padding: 1px 6px; border-radius: 10px; border: 1px solid var(--sgti-border); background: var(--sgti-surface); color: var(--sgti-text); cursor: pointer; display: inline-flex; align-items: center; gap: 3px; }
.reaction-chip.mine { border-color: var(--sgti-primary); background: var(--sgti-primary-soft); color: var(--sgti-primary); font-weight: 600; }
.msg-meta { display: flex; align-items: center; justify-content: flex-end; gap: 4px; font-size: 0.66rem; opacity: 0.72; margin-top: 3px; }

.composer-bar { background: var(--sgti-surface-alt); border-top: 1px solid var(--sgti-border); padding: 8px 12px; }
.composer-preview { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 6px 10px; margin-bottom: 7px; border-radius: 3px; background: var(--sgti-surface); border: 1px solid var(--sgti-border); border-left: 3px solid var(--sgti-primary); font-size: 0.78rem; }
.composer-preview img { max-height: 48px; max-width: 72px; border-radius: 2px; object-fit: cover; border: 1px solid var(--sgti-border); }

.emoji-popover { position: absolute; bottom: 64px; left: 12px; width: 320px; max-width: calc(100% - 24px); background: var(--sgti-surface); border: 1px solid var(--sgti-border-strong); border-radius: 4px; box-shadow: 0 8px 24px rgba(0,0,0,0.18); z-index: 1055; overflow: hidden; }
.emoji-tabs { display: flex; border-bottom: 1px solid var(--sgti-border); background: var(--sgti-surface-alt); }
.emoji-tab-btn { flex: 1; border: none; background: transparent; padding: 6px 4px; font-size: 0.72rem; font-weight: 600; color: var(--sgti-text-muted); cursor: pointer; border-bottom: 2px solid transparent; }
.emoji-tab-btn.active { color: var(--sgti-primary); border-bottom-color: var(--sgti-primary); background: var(--sgti-surface); }
.emoji-grid { display: grid; grid-template-columns: repeat(8, 1fr); gap: 2px; padding: 8px; max-height: 190px; overflow-y: auto; }
.emoji-btn-item { font-size: 1.15rem; background: transparent; border: none; border-radius: 3px; cursor: pointer; padding: 4px 2px; line-height: 1; }
.emoji-btn-item:hover { background: var(--sgti-table-hover); }

@keyframes shake { 0%,100% { transform: translate(0,0); } 25% { transform: translate(-4px,1px); } 50% { transform: translate(4px,-1px); } 75% { transform: translate(-3px,1px); } }
.shake-active { animation: shake 0.45s ease-in-out; }
@media (max-width: 991.98px) {
    .chat-layout { flex-direction: column; height: auto; }
    .chat-sidebar { width: 100%; max-height: 290px; }
    .chat-main { min-height: 440px; }
}
';

sgti_render_head('Comunicador Corporativo', ['extra_css' => $extraCss]);
sgti_render_sidebar('chat.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Comunicador Interno', $user, 'Painel & Atendimento');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Comunicador Corporativo</h1>
        <p class="sgti-page-subtitle">Mensagens diretas e grupos privados da organização <strong><?= sgti_e($user['tenant_nome']) ?></strong></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="configuracoes.php?aba=historico" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-clock-history me-1"></i> Histórico Geral
        </a>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#modalMeuAvatar">
            <i class="bi bi-person-circle me-1"></i> Minha Foto
        </button>
        <a href="configuracoes.php?aba=grupos" class="btn btn-primary btn-sm">
            <i class="bi bi-sliders me-1"></i> Configurar Grupos
        </a>
    </div>
</div>

<div class="chat-layout">
    <!-- PAINEL ESQUERDO: CONTATOS E GRUPOS -->
    <div class="card chat-sidebar overflow-hidden">
        <div class="card-header">
            <span><i class="bi bi-chat-dots me-1"></i> Conversas</span>
            <span class="badge badge-soft-success" id="totalOnlineCount">0 Online</span>
        </div>

        <div class="chat-sidebar-search">
            <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" id="buscaConversa" class="form-control" placeholder="Pesquisar contato ou grupo...">
            </div>
            <div class="chat-filter-pills">
                <button type="button" class="chat-filter-pill active" data-filter="todos">Todos</button>
                <button type="button" class="chat-filter-pill" data-filter="dm">Contatos <span id="badgeUnreadDm"></span></button>
                <button type="button" class="chat-filter-pill" data-filter="grupo">Grupos <span id="badgeUnreadGrp"></span></button>
            </div>
        </div>

        <div class="chat-list" id="conversasList">
            <div class="text-center text-muted py-4 small">Carregando conversas...</div>
        </div>
    </div>

    <!-- PAINEL DIREITO: CONVERSA ATIVA -->
    <div class="card chat-main overflow-hidden" id="chatMainPanel">
        <!-- Cabeçalho da Conversa Ativa -->
        <div class="chat-header" id="chatHeader">
            <div class="d-flex align-items-center gap-2 min-width-0">
                <div id="headerAvatar"></div>
                <div class="text-truncate">
                    <div class="fw-bold" id="headerTitle">Nenhuma conversa selecionada</div>
                    <small class="text-muted" id="headerSubtitle">Escolha um contato ou grupo à esquerda para começar</small>
                </div>
            </div>
            <div class="d-flex align-items-center gap-1 d-none" id="headerActions">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnHistoricoConversa" title="Pesquisar histórico desta conversa">
                    <i class="bi bi-clock-history"></i> <span class="d-none d-md-inline">Histórico</span>
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnSilenciar" title="Silenciar notificações">
                    <i class="bi bi-bell" id="iconSilenciar"></i>
                </button>
                <button type="button" class="btn btn-outline-warning btn-sm" id="btnAtencao" title="Chamar atenção">
                    <i class="bi bi-bell-fill"></i> <span id="lblAtencao"></span>
                </button>
                <button type="button" class="btn btn-outline-primary btn-sm d-none" id="btnGerirGrupo" title="Membros e informações do grupo">
                    <i class="bi bi-people"></i> <span class="d-none d-sm-inline">Grupo</span>
                </button>
            </div>
        </div>

        <!-- Área de Mensagens -->
        <div class="chat-messages" id="chatArea">
            <div class="m-auto text-center text-muted p-4" style="max-width: 380px;">
                <i class="bi bi-chat-square-text fs-1 opacity-50"></i>
                <h6 class="mt-2 fw-semibold">Comunicador Privado Tech Level</h6>
                <p class="small mb-3">Selecione um colega ou grupo na lista à esquerda para trocar mensagens, imagens, prints (Ctrl+V) e consultar o histórico.</p>
                <div class="d-flex justify-content-center flex-wrap gap-2">
                    <a href="configuracoes.php?aba=grupos" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-sliders me-1"></i> Criar / Gerenciar Grupos em Configurações
                    </a>
                </div>
            </div>
        </div>

        <!-- Popover Categorizado de Emojis -->
        <div class="emoji-popover d-none" id="emojiPicker">
            <div class="emoji-tabs" id="emojiTabs"></div>
            <div class="emoji-grid" id="emojiGrid"></div>
        </div>

        <!-- Barra de Envio -->
        <div class="composer-bar d-none" id="composerBar">
            <!-- Preview de Resposta -->
            <div class="composer-preview d-none" id="replyPreview">
                <div class="text-truncate">
                    <small class="fw-bold d-block" id="replyPreviewUser"></small>
                    <span class="text-muted" id="replyPreviewText"></span>
                </div>
                <button type="button" class="btn btn-sm btn-link text-muted p-0" id="btnCancelReply"><i class="bi bi-x-lg"></i></button>
            </div>

            <!-- Preview de Foto / Print -->
            <div class="composer-preview d-none" id="attachPreview">
                <div class="d-flex align-items-center gap-2 min-width-0">
                    <img id="attachPreviewImg" src="" alt="Prévia">
                    <div class="text-truncate">
                        <div class="fw-semibold text-truncate" id="attachPreviewName"></div>
                        <small class="text-muted">Pronto para enviar com a mensagem</small>
                    </div>
                </div>
                <button type="button" class="btn btn-sm btn-link text-danger p-0" id="btnCancelAttach"><i class="bi bi-x-lg"></i></button>
            </div>

            <form id="formChat" method="POST" data-ajax="1" class="d-flex gap-2 align-items-center">
                <input type="file" id="inputAnexo" accept="image/png,image/jpeg,image/webp,image/gif" class="d-none">
                <button type="button" class="btn btn-outline-secondary btn-sm px-2" id="btnToggleEmoji" title="Inserir Emoji">
                    <i class="bi bi-emoji-smile"></i>
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm px-2" id="btnAnexarFoto" title="Anexar Foto ou Print (ou cole com Ctrl+V)">
                    <i class="bi bi-image"></i>
                </button>
                <input type="text" id="inputMsg" class="form-control form-control-sm" placeholder="Digite uma mensagem ou cole um print (Ctrl+V)..." autocomplete="off">
                <button type="submit" class="btn btn-primary btn-sm px-3">
                    <i class="bi bi-send me-1"></i> Enviar
                </button>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: MINHA FOTO DE PERFIL -->
<div class="modal fade" id="modalMeuAvatar" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <form id="formAvatar" enctype="multipart/form-data" data-ajax="1">
                <div class="modal-header">
                    <h5 class="modal-title">Foto de Perfil</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center">
                    <div class="mb-3 d-flex justify-content-center" id="meuAvatarPreviewBox">
                        <?php if ($user_avatar !== ''): ?>
                            <img src="<?= sgti_e($user_avatar) ?>" alt="Minha Foto" style="width:88px;height:88px;border-radius:50%;object-fit:cover;border:2px solid var(--sgti-border);">
                        <?php else: ?>
                            <div class="conv-avatar" style="width:88px;height:88px;font-size:1.6rem;"><?= sgti_e(strtoupper(substr($user_name, 0, 2))) ?></div>
                        <?php endif; ?>
                    </div>
                    <input type="file" name="avatar" id="inputMeuAvatar" class="form-control form-control-sm mb-2" accept="image/png,image/jpeg,image/webp,image/gif">
                    <small class="text-muted d-block">PNG, JPG ou WEBP (máx. 5 MB)</small>
                </div>
                <div class="modal-footer justify-content-between">
                    <button type="button" class="btn btn-outline-danger btn-sm" id="btnRemoverAvatar">Remover</button>
                    <button type="submit" class="btn btn-primary btn-sm">Salvar Foto</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: HISTÓRICO DE MENSAGENS DA CONVERSA -->
<div class="modal fade" id="modalHistoricoChat" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-clock-history me-1"></i> Histórico de Mensagens — <span id="histModalTitle">Conversa</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="formFiltroHistorico" class="row g-2 align-items-end mb-3">
                    <div class="col-md-4">
                        <label class="form-label small mb-1">Buscar palavra-chave ou remetente</label>
                        <input type="text" id="histBusca" class="form-control form-control-sm" placeholder="Pesquisar no histórico...">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">De</label>
                        <input type="date" id="histDe" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Até</label>
                        <input type="date" id="histAte" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Tipo</label>
                        <select id="histTipoMsg" class="form-select form-select-sm">
                            <option value="todas">Todas</option>
                            <option value="imagens">Imagens / Prints</option>
                            <option value="alertas">Alertas</option>
                        </select>
                    </div>
                    <div class="col-md-2 d-flex gap-1">
                        <button type="submit" class="btn btn-primary btn-sm flex-grow-1"><i class="bi bi-search"></i> Filtrar</button>
                        <a id="btnExportHistCsv" href="#" class="btn btn-outline-success btn-sm" title="Exportar CSV"><i class="bi bi-file-earmark-spreadsheet"></i></a>
                    </div>
                </form>

                <div class="d-flex justify-content-between align-items-center mb-2 small text-muted">
                    <span id="histResumoContagem">0 registro(s)</span>
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" id="btnHistPrev" disabled>&laquo; Anterior</button>
                        <span id="histPaginaInfo">Página 1/1</span>
                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" id="btnHistNext" disabled>Próxima &raquo;</button>
                    </div>
                </div>

                <div class="table-responsive" style="max-height: 410px; overflow-y: auto; border: 1px solid var(--sgti-border); border-radius: 4px;">
                    <table class="table table-sm table-striped align-middle mb-0">
                        <thead class="sticky-top" style="background: var(--sgti-surface-alt);">
                            <tr>
                                <th style="width: 135px;">Data / Hora</th>
                                <th style="width: 140px;">Remetente</th>
                                <th>Mensagem / Anexo</th>
                            </tr>
                        </thead>
                        <tbody id="histTableBody">
                            <tr><td colspan="3" class="text-center text-muted py-4">Use os filtros acima para consultar o histórico.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <a href="configuracoes.php?aba=historico" class="btn btn-outline-secondary btn-sm"><i class="bi bi-sliders me-1"></i> Histórico Completo em Configurações</a>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: GERENCIAR GRUPO -->
<div class="modal fade" id="modalGerirGrupo" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="gerirGrupoTitle">Gerenciar Grupo</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="formEditarGrupoInfo" enctype="multipart/form-data" data-ajax="1" class="mb-3 pb-3 border-bottom d-none">
                    <input type="hidden" name="grupo_id" id="gg_id">
                    <div class="row g-2">
                        <div class="col-md-5">
                            <label class="form-label">Nome do Grupo</label>
                            <input type="text" name="nome" id="gg_nome" class="form-control form-control-sm" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label">Descrição</label>
                            <input type="text" name="descricao" id="gg_desc" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary btn-sm w-100">Salvar</button>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Alterar Foto do Grupo (Opcional)</label>
                            <input type="file" name="avatar" class="form-control form-control-sm" accept="image/png,image/jpeg,image/webp,image/gif">
                        </div>
                    </div>
                </form>

                <div id="ggAddMembroBox" class="mb-3 d-none">
                    <label class="form-label">Adicionar Participante</label>
                    <div class="input-group input-group-sm">
                        <select id="ggSelectNovoMembro" class="form-select"></select>
                        <button type="button" class="btn btn-outline-primary" id="btnAddMembroGrupo"><i class="bi bi-person-plus me-1"></i> Adicionar</button>
                    </div>
                </div>

                <label class="form-label">Membros do Grupo</label>
                <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>Usuário</th><th>Setor</th><th>Papel</th><th class="text-end">Ações</th></tr></thead>
                        <tbody id="ggMembrosBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-warning btn-sm" id="btnSairGrupo"><i class="bi bi-box-arrow-left me-1"></i> Sair do Grupo</button>
                <div class="d-flex gap-2">
                    <a id="linkGerirEmConfig" href="configuracoes.php?aba=grupos" class="btn btn-outline-primary btn-sm d-none"><i class="bi bi-sliders me-1"></i> Configurações</a>
                    <button type="button" class="btn btn-outline-danger btn-sm d-none" id="btnExcluirGrupo"><i class="bi bi-trash3 me-1"></i> Excluir Grupo</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Fechar</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: LIGHTBOX DE IMAGEM / PRINT -->
<div class="modal fade" id="modalLightbox" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title text-truncate" id="lightboxTitle">Visualizar Imagem</h6>
                <div class="d-flex gap-2">
                    <a id="lightboxDownload" href="#" download class="btn btn-sm btn-outline-primary"><i class="bi bi-download me-1"></i> Baixar</a>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
            </div>
            <div class="modal-body text-center p-2" style="background: var(--sgti-bg);">
                <img id="lightboxImg" src="" alt="Anexo" style="max-width: 100%; max-height: 78vh; object-fit: contain;">
            </div>
        </div>
    </div>
</div>

<?php sgti_render_footer(); ?>
<script>
const meuId = <?= (int)$user_id ?>;
const meuNivel = <?= sgti_json($user_nivel) ?>;
const REACOES_RAPIDAS = ['👍', '❤️', '😂', '😮', '👏', '✅'];
let autoOpenGrupo = <?= (int)$autoOpenGrupo ?>;
let autoOpenDm = <?= (int)$autoOpenDm ?>;
let limiteMsgsAtual = 120;
let histPaginaAtual = 1;
let histTotalPags = 1;

const EMOJI_CATS = {
    'Frequentes': ['👍','✅','👏','😊','🙂','😄','😂','😉','😎','🙏','❤️','🔥','⚠️','📌','💻','🛠️','📎','👀','🎉','👌','🤝','💡','🚀','✨'],
    'Expressões': ['😀','😃','😄','😁','😅','😂','🤣','😊','😇','🙂','😉','😌','😍','🥰','😘','😋','😛','😜','🤪','🤨','🧐','🤓','😎','🤩','🥳','😏','😒','😞','😔','😟','😕','🙁','😣','😖','😫','😩','🥺','😢','😭','😤','😠','😡','🤯','😳','🥵','🥶','😱','😨','🤔','🤭','🤫','🤥','😶','😐','😑','😬','🙄','😮','😴','🤒','🤕'],
    'Gestos': ['👍','👎','👌','✌️','🤞','🤟','🤘','🤙','👈','👉','👆','👇','☝️','✋','🤚','🖐️','🖖','👋','👏','🙌','👐','🤲','🤝','🙏','💪','✍️','👀','🧠'],
    'TI & Trabalho': ['💻','🖥️','🖨️','⌨️','🖱️','📱','☎️','🔌','🔋','💾','💿','📁','📂','📄','📊','📈','📉','📅','📆','📌','📍','📎','📏','✂️','🔒','🔓','🔑','🛠️','⚙️','🔧','🔨','🧰','📡','🌐','📧','📨','📩','🔔','🔕','⏰','⏱️','⌛','🏢','🏷️'],
    'Status': ['✅','❌','⚠️','❗','❓','ℹ️','🔴','🟠','🟡','🟢','🔵','🟣','⚪','⚫','🔺','🔻','➕','➖','➡️','⬅️','⬆️','⬇️','🔄','✔️','☑️','⭐','🌟','💯']
};

let conversaAtiva = null; // { tipo: 'dm'|'grupo', id: number, nome: string, subtitulo: string, avatar: string, silenciado: number }
let filtroAtual = 'todos';
let listaContatos = [];
let listaGrupos = [];
let ultimaAssinaturaMsgs = '';
let carregamentoInicial = true;
const alertasProcessados = new Set();
let cooldownTimer = null;
let replyAtual = null;
let arquivoAnexoPendente = null;

function iniciais(nome) {
    const clean = String(nome || '?').trim();
    const parts = clean.split(/\s+/);
    if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
    return clean.substring(0, 2).toUpperCase();
}

function formatarCargoPt(role) {
    const r = String(role || '').toLowerCase().trim();
    if (r === 'admin') return 'Admin';
    if (r === 'tecnico') return 'Técnico';
    if (r === 'gerente') return 'Gerente';
    if (r === 'usuario') return 'Usuário';
    return r ? (r.charAt(0).toUpperCase() + r.slice(1)) : '';
}

function formatarSetorFuncao(setor, role) {
    const s = String(setor || '').trim();
    const c = formatarCargoPt(role);
    if (s && c) return s + ' · ' + c;
    return s || c || 'Geral';
}

function renderAvatarHtml(path, nome, isGroup, mini) {
    const cls = mini ? 'msg-mini-av' : ('conv-avatar' + (isGroup ? ' group-av' : ''));
    if (path) {
        return '<img src="' + SGTI.escapeHtml(path) + '" alt="" class="' + cls + '">';
    }
    if (isGroup) {
        return '<div class="' + cls + '"><i class="bi bi-people-fill"></i></div>';
    }
    return '<div class="' + cls + '">' + SGTI.escapeHtml(iniciais(nome)) + '</div>';
}

function formatarHoraCurta(dtStr) {
    if (!dtStr) return '';
    const s = String(dtStr);
    const hoje = new Date().toISOString().slice(0, 10);
    if (s.slice(0, 10) === hoje) return s.substring(11, 16);
    return s.substring(8, 10) + '/' + s.substring(5, 7);
}

function formatarDataDivider(dtStr) {
    const d = String(dtStr || '').slice(0, 10);
    if (!d) return '';
    const hoje = new Date().toISOString().slice(0, 10);
    const ontemDt = new Date(Date.now() - 86400000).toISOString().slice(0, 10);
    if (d === hoje) return 'Hoje';
    if (d === ontemDt) return 'Ontem';
    const p = d.split('-');
    return p.length === 3 ? (p[2] + '/' + p[1] + '/' + p[0]) : d;
}

function tocarBeep() {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(840, ctx.currentTime);
        gain.gain.setValueAtTime(0.18, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.3);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.3);
    } catch (_e) {}
}

function dispararTremor() {
    const panel = document.getElementById('chatMainPanel');
    if (panel) {
        panel.classList.remove('shake-active');
        void panel.offsetWidth;
        panel.classList.add('shake-active');
    }
    tocarBeep();
}

function montarEmojiPicker() {
    const tabsEl = document.getElementById('emojiTabs');
    const gridEl = document.getElementById('emojiGrid');
    const cats = Object.keys(EMOJI_CATS);
    tabsEl.innerHTML = '';

    function renderGrid(catName) {
        gridEl.innerHTML = '';
        (EMOJI_CATS[catName] || []).forEach(function (em) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'emoji-btn-item';
            b.textContent = em;
            b.addEventListener('click', function () {
                const input = document.getElementById('inputMsg');
                input.value += em;
                input.focus();
            });
            gridEl.appendChild(b);
        });
    }

    cats.forEach(function (cat, idx) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'emoji-tab-btn' + (idx === 0 ? ' active' : '');
        btn.textContent = cat.split(' ')[0];
        btn.title = cat;
        btn.addEventListener('click', function () {
            tabsEl.querySelectorAll('.emoji-tab-btn').forEach(function (x) { x.classList.remove('active'); });
            btn.classList.add('active');
            renderGrid(cat);
        });
        tabsEl.appendChild(btn);
    });
    renderGrid(cats[0]);
}

function carregarConversas() {
    SGTI.fetch('chat.php?api_conversas=1')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            listaContatos = Array.isArray(data.contatos) ? data.contatos : [];
            listaGrupos   = Array.isArray(data.grupos) ? data.grupos : [];

            const onlineCnt = listaContatos.filter(function (c) { return Number(c.is_online) === 1; }).length;
            document.getElementById('totalOnlineCount').textContent = onlineCnt + ' Online';

            const unreadDm = listaContatos.reduce(function (s, c) { return s + (Number(c.silenciado) === 1 ? 0 : Number(c.nao_lidos || 0)); }, 0);
            const unreadGrp = listaGrupos.reduce(function (s, g) { return s + (Number(g.silenciado) === 1 ? 0 : Number(g.nao_lidos || 0)); }, 0);
            document.getElementById('badgeUnreadDm').textContent = unreadDm > 0 ? '(' + unreadDm + ')' : '';
            document.getElementById('badgeUnreadGrp').textContent = unreadGrp > 0 ? '(' + unreadGrp + ')' : '';

            // Sincroniza cabeçalho se conversa ativa mudou status/silenciado
            if (conversaAtiva) {
                if (conversaAtiva.tipo === 'dm') {
                    const found = listaContatos.find(function (c) { return Number(c.id) === conversaAtiva.id; });
                    if (found) {
                        conversaAtiva.silenciado = Number(found.silenciado);
                        conversaAtiva.avatar = found.avatar_path || '';
                        conversaAtiva.tag = formatarSetorFuncao(found.setor_origem, found.role);
                        conversaAtiva.subtitulo = Number(found.is_online) === 1
                            ? 'Online agora'
                            : (found.last_seen ? 'Visto por último às ' + formatarHoraCurta(found.last_seen) : 'Offline');
                        atualizarHeaderConversa();
                    }
                } else {
                    const found = listaGrupos.find(function (g) { return Number(g.id) === conversaAtiva.id; });
                    if (found) {
                        conversaAtiva.silenciado = Number(found.silenciado);
                        conversaAtiva.nome = found.nome;
                        conversaAtiva.avatar = found.avatar_path || '';
                        conversaAtiva.subtitulo = Number(found.total_membros) + ' participante(s)' + (found.descricao ? ' • ' + found.descricao : '');
                        atualizarHeaderConversa();
                    }
                }
            }

            renderizarListaConversas();

            // Deep-link automático vindo de Configurações (?grupo=X ou ?dm=Y)
            if (!conversaAtiva && autoOpenGrupo > 0) {
                const gFound = listaGrupos.find(function (g) { return Number(g.id) === autoOpenGrupo; });
                autoOpenGrupo = 0;
                if (gFound) {
                    abrirConversa('grupo', Number(gFound.id), gFound.nome, gFound.avatar_path || '', Number(gFound.silenciado || 0), gFound);
                }
            } else if (!conversaAtiva && autoOpenDm > 0) {
                const cFound = listaContatos.find(function (c) { return Number(c.id) === autoOpenDm; });
                autoOpenDm = 0;
                if (cFound) {
                    abrirConversa('dm', Number(cFound.id), cFound.username, cFound.avatar_path || '', Number(cFound.silenciado || 0), cFound);
                }
            }
        })
        .catch(function (err) { console.error(err); });
}

function renderizarListaConversas() {
    const listEl = document.getElementById('conversasList');
    const termo = (document.getElementById('buscaConversa').value || '').trim().toLowerCase();

    const itens = [];
    if (filtroAtual === 'todos' || filtroAtual === 'grupo') {
        listaGrupos.forEach(function (g) {
            itens.push({
                tipo: 'grupo',
                id: Number(g.id),
                nome: g.nome,
                tag: Number(g.total_membros || 1) + ' mbr',
                sub: g.ultima_msg || (g.descricao || 'Grupo privado'),
                avatar: g.avatar_path || '',
                online: false,
                naoLidos: Number(g.nao_lidos || 0),
                alerta: Number(g.tem_alerta || 0) > 0,
                silenciado: Number(g.silenciado || 0) === 1,
                ultimaData: g.ultima_data || '',
                raw: g
            });
        });
    }
    if (filtroAtual === 'todos' || filtroAtual === 'dm') {
        listaContatos.forEach(function (c) {
            const tagSetor = formatarSetorFuncao(c.setor_origem, c.role);
            itens.push({
                tipo: 'dm',
                id: Number(c.id),
                nome: c.username,
                tag: tagSetor,
                sub: c.ultima_msg || 'Iniciar conversa...',
                avatar: c.avatar_path || '',
                online: Number(c.is_online) === 1,
                naoLidos: Number(c.nao_lidos || 0),
                alerta: Number(c.tem_alerta || 0) > 0,
                silenciado: Number(c.silenciado || 0) === 1,
                ultimaData: c.ultima_data || '',
                raw: c
            });
        });
    }

    const filtrados = itens.filter(function (it) {
        return !termo
            || it.nome.toLowerCase().includes(termo)
            || String(it.tag || '').toLowerCase().includes(termo)
            || String(it.sub || '').toLowerCase().includes(termo);
    });

    filtrados.sort(function (a, b) {
        const aUn = (!a.silenciado && a.naoLidos > 0) ? 1 : 0;
        const bUn = (!b.silenciado && b.naoLidos > 0) ? 1 : 0;
        if (bUn !== aUn) return bUn - aUn;
        if (b.ultimaData !== a.ultimaData) return b.ultimaData > a.ultimaData ? 1 : -1;
        if (b.online !== a.online) return (b.online ? 1 : 0) - (a.online ? 1 : 0);
        return a.nome.localeCompare(b.nome);
    });

    listEl.innerHTML = '';
    if (filtrados.length === 0) {
        listEl.innerHTML = '<div class="text-center text-muted py-4 small">Nenhuma conversa encontrada.</div>';
        return;
    }

    filtrados.forEach(function (it) {
        const ativa = conversaAtiva && conversaAtiva.tipo === it.tipo && conversaAtiva.id === it.id;
        const div = document.createElement('div');
        div.className = 'conv-item'
            + (ativa ? ' active' : '')
            + (!ativa && it.naoLidos > 0 && !it.silenciado ? ' has-unread' : '')
            + (!ativa && it.alerta && !it.silenciado ? ' has-alert' : '');

        div.addEventListener('click', function () {
            abrirConversa(it.tipo, it.id, it.nome, it.avatar, it.silenciado ? 1 : 0, it.raw);
        });

        const dotHtml = it.tipo === 'dm'
            ? '<span class="presence-dot ' + (it.online ? 'presence-online' : 'presence-offline') + '"></span>'
            : '';
        const grpTag = it.tipo === 'grupo' ? '<i class="bi bi-people-fill text-muted me-1" style="font-size:0.72rem;"></i>' : '';
        const muteIcon = it.silenciado ? '<i class="bi bi-bell-slash-fill text-muted ms-1" style="font-size:0.7rem;" title="Silenciado"></i>' : '';
        const unreadHtml = it.naoLidos > 0
            ? '<span class="unread-badge' + (it.silenciado ? ' muted' : '') + '">' + (it.naoLidos > 99 ? '99+' : it.naoLidos) + '</span>'
            : '';

        const tagHtml = it.tag
            ? '<span class="conv-role-tag" title="' + SGTI.escapeHtml(it.tag) + '">' + SGTI.escapeHtml(it.tag) + '</span>'
            : '';

        div.innerHTML =
            '<div class="conv-avatar-wrap">' + renderAvatarHtml(it.avatar, it.nome, it.tipo === 'grupo', false) + dotHtml + '</div>' +
            '<div class="flex-grow-1 min-width-0">' +
                '<div class="d-flex justify-content-between align-items-center gap-1">' +
                    '<div class="conv-name-row">' +
                        '<span class="fw-semibold small text-truncate">' + grpTag + SGTI.escapeHtml(it.nome) + '</span>' +
                        tagHtml + muteIcon +
                    '</div>' +
                    '<small class="text-muted flex-shrink-0" style="font-size:0.66rem;">' + SGTI.escapeHtml(formatarHoraCurta(it.ultimaData)) + '</small>' +
                '</div>' +
                '<div class="d-flex justify-content-between align-items-center gap-1">' +
                    '<small class="text-muted text-truncate">' + SGTI.escapeHtml(it.sub) + '</small>' +
                    unreadHtml +
                '</div>' +
            '</div>';
        listEl.appendChild(div);
    });
}

function atualizarHeaderConversa() {
    if (!conversaAtiva) return;
    document.getElementById('headerAvatar').innerHTML = renderAvatarHtml(conversaAtiva.avatar, conversaAtiva.nome, conversaAtiva.tipo === 'grupo', false);
    const titleEl = document.getElementById('headerTitle');
    if (conversaAtiva.tipo === 'dm' && conversaAtiva.tag) {
        titleEl.innerHTML = '<span class="d-inline-flex align-items-center gap-2 flex-wrap"><span>' + SGTI.escapeHtml(conversaAtiva.nome) + '</span><span class="conv-role-tag" style="max-width:none;">' + SGTI.escapeHtml(conversaAtiva.tag) + '</span></span>';
    } else {
        titleEl.textContent = conversaAtiva.nome;
    }
    document.getElementById('headerSubtitle').textContent = conversaAtiva.subtitulo || '';
    document.getElementById('headerActions').classList.remove('d-none');
    document.getElementById('composerBar').classList.remove('d-none');

    const iconSil = document.getElementById('iconSilenciar');
    const btnSil  = document.getElementById('btnSilenciar');
    if (conversaAtiva.silenciado) {
        iconSil.className = 'bi bi-bell-slash-fill text-warning';
        btnSil.title = 'Reativar notificações';
    } else {
        iconSil.className = 'bi bi-bell';
        btnSil.title = 'Silenciar notificações';
    }

    const btnGrp = document.getElementById('btnGerirGrupo');
    btnGrp.classList.toggle('d-none', conversaAtiva.tipo !== 'grupo');
}

function abrirConversa(tipo, id, nome, avatar, silenciado, raw) {
    let sub = '';
    let tag = '';
    if (tipo === 'dm' && raw) {
        tag = formatarSetorFuncao(raw.setor_origem, raw.role);
        sub = Number(raw.is_online) === 1
            ? 'Online agora'
            : (raw.last_seen ? 'Visto por último às ' + formatarHoraCurta(raw.last_seen) : 'Offline');
    } else if (tipo === 'grupo' && raw) {
        sub = Number(raw.total_membros || 1) + ' participante(s)' + (raw.descricao ? ' • ' + raw.descricao : '');
    }

    conversaAtiva = { tipo: tipo, id: Number(id), nome: nome, tag: tag, subtitulo: sub, avatar: avatar || '', silenciado: Number(silenciado) };
    limiteMsgsAtual = 120;
    ultimaAssinaturaMsgs = '';
    carregamentoInicial = true;
    limparReply();
    limparAnexo();
    atualizarHeaderConversa();
    renderizarListaConversas();
    carregarMensagens();
    carregarConversas();
    document.getElementById('inputMsg')?.focus();
}

function carregarMensagens() {
    if (!conversaAtiva) return;
    const url = 'chat.php?api_mensagens=1&tipo=' + encodeURIComponent(conversaAtiva.tipo)
        + '&alvo_id=' + encodeURIComponent(conversaAtiva.id)
        + '&limit=' + encodeURIComponent(limiteMsgsAtual);

    SGTI.fetch(url)
        .then(function (r) { return r.json(); })
        .then(function (msgs) {
            if (!Array.isArray(msgs)) return;
            const area = document.getElementById('chatArea');
            const assinatura = limiteMsgsAtual + '#' + msgs.map(function (m) {
                const rc = (m.reacoes || []).map(function (x) { return x.emoji + x.count; }).join(',');
                return m.id + ':' + m.editado + ':' + m.lido + ':' + (m.mensagem || '').length + ':' + rc;
            }).join('|');

            if (assinatura === ultimaAssinaturaMsgs) return;

            const estavaNoFinal = (area.scrollHeight - area.scrollTop - area.clientHeight) < 80;
            area.innerHTML = '';

            if (msgs.length >= limiteMsgsAtual && limiteMsgsAtual < 600) {
                const moreWrap = document.createElement('div');
                moreWrap.className = 'text-center mb-2';
                const moreBtn = document.createElement('button');
                moreBtn.type = 'button';
                moreBtn.className = 'btn btn-outline-secondary btn-sm py-0 px-2';
                moreBtn.style.fontSize = '0.72rem';
                moreBtn.innerHTML = '<i class="bi bi-clock-history me-1"></i> Carregar mensagens anteriores';
                moreBtn.addEventListener('click', function () {
                    limiteMsgsAtual = Math.min(600, limiteMsgsAtual + 120);
                    ultimaAssinaturaMsgs = '';
                    carregarMensagens();
                });
                moreWrap.appendChild(moreBtn);
                area.appendChild(moreWrap);
            }

            if (msgs.length === 0) {
                area.innerHTML = '<div class="m-auto text-center text-muted small py-5">Nenhuma mensagem ainda. Envie um texto ou cole um print (Ctrl+V).</div>';
            } else {
                let ultimaData = '';
                msgs.forEach(function (m) {
                    const mId = Number(m.id);
                    const deMim = Number(m.usuario_id) === meuId;
                    const dataDia = String(m.data_envio || '').slice(0, 10);

                    if (dataDia && dataDia !== ultimaData) {
                        const divData = document.createElement('div');
                        divData.className = 'chat-date-divider';
                        divData.textContent = formatarDataDivider(m.data_envio);
                        area.appendChild(divData);
                        ultimaData = dataDia;
                    }

                    if (m.tipo === 'sistema') {
                        const sDiv = document.createElement('div');
                        sDiv.className = 'chat-bubble-sys';
                        sDiv.innerHTML = '<strong>' + SGTI.escapeHtml(m.usuario_nome) + '</strong> ' + SGTI.escapeHtml(m.mensagem);
                        area.appendChild(sDiv);
                        return;
                    }

                    if (m.tipo === 'alerta') {
                        const aDiv = document.createElement('div');
                        aDiv.className = 'chat-bubble-alerta';
                        aDiv.innerHTML = '<i class="bi bi-bell-fill me-1"></i><strong>' + SGTI.escapeHtml(m.usuario_nome) + '</strong> ' + SGTI.escapeHtml(m.mensagem);
                        area.appendChild(aDiv);
                        if (!deMim && !alertasProcessados.has(mId) && !carregamentoInicial && !conversaAtiva.silenciado) {
                            dispararTremor();
                        }
                        alertasProcessados.add(mId);
                        return;
                    }

                    const row = document.createElement('div');
                    row.className = 'msg-row ' + (deMim ? 'me' : 'other');

                    // Avatar do remetente (especialmente útil em grupos)
                    if (!deMim) {
                        const avWrap = document.createElement('div');
                        avWrap.innerHTML = renderAvatarHtml(m.sender_avatar, m.usuario_nome, false, true);
                        row.appendChild(avWrap.firstChild);
                    }

                    const bubble = document.createElement('div');
                    bubble.className = 'chat-bubble ' + (deMim ? 'me' : 'other');

                    // Nome e setor/função do remetente em grupos
                    if (!deMim && conversaAtiva.tipo === 'grupo') {
                        const senderEl = document.createElement('div');
                        senderEl.className = 'fw-bold mb-1 d-flex align-items-center flex-wrap';
                        senderEl.style.cssText = 'font-size:0.72rem; color: var(--sgti-primary);';
                        const senderTag = formatarSetorFuncao(m.sender_setor, m.sender_role);
                        senderEl.innerHTML = '<span>' + SGTI.escapeHtml(m.usuario_nome) + '</span>'
                            + (senderTag ? '<span class="msg-sender-tag">' + SGTI.escapeHtml(senderTag) + '</span>' : '');
                        bubble.appendChild(senderEl);
                    }

                    // Citação (Reply)
                    if (m.reply_to_id && (m.reply_usuario || m.reply_mensagem)) {
                        const qEl = document.createElement('div');
                        qEl.className = 'msg-quote';
                        const qTxt = m.reply_mensagem ? m.reply_mensagem : (m.reply_anexo ? '📷 Imagem anexada' : '');
                        qEl.innerHTML = '<strong class="d-block">' + SGTI.escapeHtml(m.reply_usuario || 'Mensagem') + '</strong>'
                            + '<span class="d-block text-truncate">' + SGTI.escapeHtml(qTxt) + '</span>';
                        bubble.appendChild(qEl);
                    }

                    // Foto / Print anexado
                    if (m.anexo_path) {
                        const img = document.createElement('img');
                        img.src = m.anexo_path;
                        img.alt = m.anexo_nome || 'Imagem anexada';
                        img.className = 'msg-attachment-img';
                        img.addEventListener('click', function () {
                            abrirLightbox(m.anexo_path, m.anexo_nome || 'Imagem');
                        });
                        bubble.appendChild(img);
                    }

                    // Texto da mensagem
                    if (m.mensagem) {
                        const txtEl = document.createElement('div');
                        txtEl.style.whiteSpace = 'pre-wrap';
                        txtEl.textContent = m.mensagem;
                        bubble.appendChild(txtEl);
                    }

                    // Reações
                    if (Array.isArray(m.reacoes) && m.reacoes.length > 0) {
                        const rBox = document.createElement('div');
                        rBox.className = 'msg-reactions';
                        m.reacoes.forEach(function (rc) {
                            const chip = document.createElement('button');
                            chip.type = 'button';
                            chip.className = 'reaction-chip' + (rc.eu ? ' mine' : '');
                            chip.title = (rc.nomes || []).join(', ');
                            chip.textContent = rc.emoji + ' ' + rc.count;
                            chip.addEventListener('click', function () { reagirMensagem(mId, rc.emoji); });
                            rBox.appendChild(chip);
                        });
                        bubble.appendChild(rBox);
                    }

                    // Rodapé: hora + editado + check de leitura
                    const meta = document.createElement('div');
                    meta.className = 'msg-meta';
                    const hora = String(m.data_envio || '').substring(11, 16);
                    let checkHtml = '';
                    if (deMim && conversaAtiva.tipo === 'dm') {
                        checkHtml = Number(m.lido) === 1
                            ? '<i class="bi bi-check2-all" title="Lida"></i>'
                            : '<i class="bi bi-check2" title="Enviada"></i>';
                    }
                    meta.innerHTML = (Number(m.editado) === 1 ? '<span>(editado)</span>' : '') + '<span>' + SGTI.escapeHtml(hora) + '</span>' + checkHtml;
                    bubble.appendChild(meta);

                    row.appendChild(bubble);

                    // Barra de ações no hover (Reagir, Responder, Editar, Apagar)
                    const hoverBar = document.createElement('div');
                    hoverBar.className = 'msg-hover-bar';

                    REACOES_RAPIDAS.slice(0, 4).forEach(function (em) {
                        const rb = document.createElement('button');
                        rb.type = 'button';
                        rb.className = 'msg-action-btn';
                        rb.textContent = em;
                        rb.title = 'Reagir com ' + em;
                        rb.addEventListener('click', function () { reagirMensagem(mId, em); });
                        hoverBar.appendChild(rb);
                    });

                    const btnReply = document.createElement('button');
                    btnReply.type = 'button';
                    btnReply.className = 'msg-action-btn';
                    btnReply.title = 'Responder';
                    btnReply.innerHTML = '<i class="bi bi-reply-fill"></i>';
                    btnReply.addEventListener('click', function () {
                        definirReply(mId, m.usuario_nome, m.mensagem || '📷 Imagem anexada');
                    });
                    hoverBar.appendChild(btnReply);

                    if (deMim) {
                        const btnEdit = document.createElement('button');
                        btnEdit.type = 'button';
                        btnEdit.className = 'msg-action-btn';
                        btnEdit.title = 'Editar';
                        btnEdit.innerHTML = '<i class="bi bi-pencil"></i>';
                        btnEdit.addEventListener('click', function () { editarMensagem(mId, m.mensagem || ''); });
                        hoverBar.appendChild(btnEdit);
                    }
                    if (deMim || meuNivel === 'admin') {
                        const btnDel = document.createElement('button');
                        btnDel.type = 'button';
                        btnDel.className = 'msg-action-btn text-danger';
                        btnDel.title = 'Apagar';
                        btnDel.innerHTML = '<i class="bi bi-trash3"></i>';
                        btnDel.addEventListener('click', function () { apagarMensagem(mId); });
                        hoverBar.appendChild(btnDel);
                    }

                    row.appendChild(hoverBar);
                    area.appendChild(row);
                });
            }

            ultimaAssinaturaMsgs = assinatura;
            if (carregamentoInicial || estavaNoFinal) {
                area.scrollTop = area.scrollHeight;
            }
            carregamentoInicial = false;
        })
        .catch(function (err) { console.error(err); });
}

function definirReply(id, usuario, texto) {
    replyAtual = { id: id, usuario: usuario, texto: texto };
    document.getElementById('replyPreviewUser').textContent = 'Respondendo a ' + usuario;
    document.getElementById('replyPreviewText').textContent = texto;
    document.getElementById('replyPreview').classList.remove('d-none');
    document.getElementById('inputMsg').focus();
}

function limparReply() {
    replyAtual = null;
    document.getElementById('replyPreview').classList.add('d-none');
}

function definirAnexo(file) {
    if (!file || !file.type.startsWith('image/')) {
        SGTI.toast({ message: 'Envie apenas imagens (PNG, JPG, WEBP ou GIF).', type: 'warning' });
        return;
    }
    if (file.size > 5 * 1024 * 1024) {
        SGTI.toast({ message: 'A imagem excede o limite de 5 MB.', type: 'warning' });
        return;
    }
    arquivoAnexoPendente = file;
    const reader = new FileReader();
    reader.onload = function (ev) {
        document.getElementById('attachPreviewImg').src = ev.target.result;
        document.getElementById('attachPreviewName').textContent = file.name || 'print_captura.png';
        document.getElementById('attachPreview').classList.remove('d-none');
    };
    reader.readAsDataURL(file);
}

function limparAnexo() {
    arquivoAnexoPendente = null;
    document.getElementById('inputAnexo').value = '';
    document.getElementById('attachPreview').classList.add('d-none');
}

function abrirLightbox(src, title) {
    document.getElementById('lightboxImg').src = src;
    document.getElementById('lightboxTitle').textContent = title || 'Imagem';
    document.getElementById('lightboxDownload').href = src;
    new bootstrap.Modal(document.getElementById('modalLightbox')).show();
}

function reagirMensagem(msgId, emoji) {
    const fd = new FormData();
    fd.append('csrf_token', SGTI.getCsrfToken());
    fd.append('acao', 'reagir');
    fd.append('msg_id', msgId);
    fd.append('emoji', emoji);
    SGTI.fetch('chat.php', { method: 'POST', body: fd })
        .then(function () { ultimaAssinaturaMsgs = ''; carregarMensagens(); });
}

async function editarMensagem(msgId, textoAtual) {
    const novo = await SGTI.prompt({ title: 'Editar mensagem', defaultValue: textoAtual });
    if (novo !== null && novo.trim() !== '' && novo.trim() !== textoAtual) {
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'editar');
        fd.append('msg_id', msgId);
        fd.append('mensagem', novo.trim());
        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function () { ultimaAssinaturaMsgs = ''; carregarMensagens(); });
    }
}

async function apagarMensagem(msgId) {
    const ok = await SGTI.confirm({ title: 'Apagar mensagem?', text: 'A mensagem e eventual anexo serão removidos permanentemente.', danger: true });
    if (!ok) return;
    const fd = new FormData();
    fd.append('csrf_token', SGTI.getCsrfToken());
    fd.append('acao', 'excluir');
    fd.append('msg_id', msgId);
    SGTI.fetch('chat.php', { method: 'POST', body: fd })
        .then(function () { ultimaAssinaturaMsgs = ''; carregarMensagens(); carregarConversas(); });
}

function abrirGerenciarGrupo() {
    if (!conversaAtiva || conversaAtiva.tipo !== 'grupo') return;
    SGTI.fetch('chat.php?api_grupo_detalhes=1&grupo_id=' + encodeURIComponent(conversaAtiva.id))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.grupo) return;
            const g = data.grupo;
            document.getElementById('gerirGrupoTitle').textContent = 'Grupo: ' + g.nome;
            document.getElementById('gg_id').value = g.id;
            document.getElementById('gg_nome').value = g.nome;
            document.getElementById('gg_desc').value = g.descricao || '';

            document.getElementById('formEditarGrupoInfo').classList.toggle('d-none', !g.pode_gerir);
            document.getElementById('ggAddMembroBox').classList.toggle('d-none', !g.pode_gerir);
            document.getElementById('btnExcluirGrupo').classList.toggle('d-none', !g.pode_gerir);
            const linkCfg = document.getElementById('linkGerirEmConfig');
            if (linkCfg) {
                linkCfg.href = 'configuracoes.php?aba=grupos&gerir=' + encodeURIComponent(g.id);
                linkCfg.classList.toggle('d-none', !g.pode_gerir);
            }

            const sel = document.getElementById('ggSelectNovoMembro');
            sel.innerHTML = '<option value="">Selecione um usuário da organização...</option>';
            (data.disponiveis || []).forEach(function (u) {
                const opt = document.createElement('option');
                opt.value = u.id;
                opt.textContent = u.username + ' (' + (u.setor_origem || 'Geral') + ')';
                sel.appendChild(opt);
            });

            const tbody = document.getElementById('ggMembrosBody');
            tbody.innerHTML = '';
            (data.membros || []).forEach(function (m) {
                const tr = document.createElement('tr');
                const badge = m.papel === 'admin'
                    ? '<span class="badge badge-soft-primary">Admin</span>'
                    : '<span class="badge badge-soft-neutral">Membro</span>';
                let acoesHtml = '';
                if (g.pode_gerir && Number(m.id) !== meuId) {
                    acoesHtml =
                        '<button type="button" class="btn btn-sm btn-outline-secondary me-1 btn-gg-role" data-uid="' + Number(m.id) + '" title="Alternar Admin/Membro"><i class="bi bi-shield"></i></button>' +
                        '<button type="button" class="btn btn-sm btn-outline-danger btn-gg-rem" data-uid="' + Number(m.id) + '" title="Remover"><i class="bi bi-person-dash"></i></button>';
                }
                tr.innerHTML =
                    '<td class="fw-semibold">' + SGTI.escapeHtml(m.username) + (Number(m.id) === meuId ? ' <small class="text-muted">(você)</small>' : '') + '</td>' +
                    '<td class="text-muted">' + SGTI.escapeHtml(m.setor_origem || 'Geral') + '</td>' +
                    '<td>' + badge + '</td>' +
                    '<td class="text-end">' + acoesHtml + '</td>';
                tbody.appendChild(tr);
            });

            const modalEl = document.getElementById('modalGerirGrupo');
            const modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
            modal.show();
        });
}

function carregarHistoricoConversa(pagina) {
    if (!conversaAtiva) return;
    histPaginaAtual = Math.max(1, Number(pagina) || 1);
    const q = (document.getElementById('histBusca').value || '').trim();
    const de = document.getElementById('histDe').value || '';
    const ate = document.getElementById('histAte').value || '';
    const tipoMsg = document.getElementById('histTipoMsg').value || 'todas';

    const qs = 'api_historico=1&tipo=' + encodeURIComponent(conversaAtiva.tipo)
        + '&alvo_id=' + encodeURIComponent(conversaAtiva.id)
        + '&q=' + encodeURIComponent(q)
        + '&de=' + encodeURIComponent(de)
        + '&ate=' + encodeURIComponent(ate)
        + '&tipo_msg=' + encodeURIComponent(tipoMsg)
        + '&pagina=' + encodeURIComponent(histPaginaAtual);

    document.getElementById('btnExportHistCsv').href = 'chat.php?' + qs + '&export=csv';

    const tbody = document.getElementById('histTableBody');
    tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4">Consultando histórico...</td></tr>';

    SGTI.fetch('chat.php?' + qs)
        .then(function (r) { return r.json(); })
        .then(function (data) {
            const itens = Array.isArray(data.itens) ? data.itens : [];
            const total = Number(data.total || 0);
            histTotalPags = Math.max(1, Number(data.total_pags || 1));

            document.getElementById('histResumoContagem').textContent = total + ' registro(s) encontrado(s)';
            document.getElementById('histPaginaInfo').textContent = 'Página ' + histPaginaAtual + '/' + histTotalPags;
            document.getElementById('btnHistPrev').disabled = histPaginaAtual <= 1;
            document.getElementById('btnHistNext').disabled = histPaginaAtual >= histTotalPags;

            tbody.innerHTML = '';
            if (itens.length === 0) {
                tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4">Nenhuma mensagem encontrada para este filtro.</td></tr>';
                return;
            }

            itens.forEach(function (it) {
                const tr = document.createElement('tr');
                const dtParts = String(it.data_envio || '').split(' ');
                const dFmt = (dtParts[0] || '').split('-').reverse().join('/') + ' ' + String(dtParts[1] || '').substring(0, 5);

                let tagHtml = '';
                if (it.tipo === 'alerta') tagHtml = '<span class="badge badge-soft-warning me-1">Alerta</span>';
                else if (it.tipo === 'sistema') tagHtml = '<span class="badge badge-soft-neutral me-1">Sistema</span>';

                let imgHtml = '';
                if (it.anexo_path) {
                    imgHtml = '<div class="mb-1"><img src="' + SGTI.escapeHtml(it.anexo_path) + '" alt="Anexo" class="hist-img-thumb" data-src="' + SGTI.escapeHtml(it.anexo_path) + '" data-title="' + SGTI.escapeHtml(it.anexo_nome || 'Imagem') + '" style="max-width:74px;max-height:48px;border-radius:3px;object-fit:cover;cursor:zoom-in;border:1px solid var(--sgti-border);"></div>';
                }

                tr.innerHTML =
                    '<td class="font-mono-erp small text-nowrap">' + SGTI.escapeHtml(dFmt) + '</td>' +
                    '<td class="fw-semibold small text-nowrap">' + SGTI.escapeHtml(it.usuario_nome || '-') + '</td>' +
                    '<td class="small">' + tagHtml + imgHtml + '<span>' + SGTI.escapeHtml(it.mensagem || '') + '</span>' + (Number(it.editado) === 1 ? ' <em class="text-muted">(editado)</em>' : '') + '</td>';
                tbody.appendChild(tr);
            });
        })
        .catch(function () {
            tbody.innerHTML = '<tr><td colspan="3" class="text-center text-danger py-4">Erro ao consultar histórico.</td></tr>';
        });
}

function iniciarCooldown(seg) {
    const btn = document.getElementById('btnAtencao');
    const lbl = document.getElementById('lblAtencao');
    btn.disabled = true;
    let r = Math.ceil(seg);
    lbl.textContent = '(' + r + 's)';
    clearInterval(cooldownTimer);
    cooldownTimer = setInterval(function () {
        r--;
        if (r <= 0) {
            clearInterval(cooldownTimer);
            btn.disabled = false;
            lbl.textContent = '';
        } else {
            lbl.textContent = '(' + r + 's)';
        }
    }, 1000);
}

document.addEventListener('DOMContentLoaded', function () {
    montarEmojiPicker();

    // Filtros e busca
    document.getElementById('buscaConversa').addEventListener('input', renderizarListaConversas);
    document.querySelectorAll('.chat-filter-pill').forEach(function (pill) {
        pill.addEventListener('click', function () {
            document.querySelectorAll('.chat-filter-pill').forEach(function (x) { x.classList.remove('active'); });
            pill.classList.add('active');
            filtroAtual = pill.dataset.filter || 'todos';
            renderizarListaConversas();
        });
    });

    // Emoji toggle
    const picker = document.getElementById('emojiPicker');
    document.getElementById('btnToggleEmoji').addEventListener('click', function () {
        picker.classList.toggle('d-none');
    });
    document.addEventListener('click', function (e) {
        if (!picker.contains(e.target) && !e.target.closest('#btnToggleEmoji')) {
            picker.classList.add('d-none');
        }
    });

    // Anexar foto + Colar print (Ctrl+V) + Drag & Drop
    document.getElementById('btnAnexarFoto').addEventListener('click', function () {
        document.getElementById('inputAnexo').click();
    });
    document.getElementById('inputAnexo').addEventListener('change', function (e) {
        if (e.target.files && e.target.files[0]) definirAnexo(e.target.files[0]);
    });
    document.getElementById('btnCancelAttach').addEventListener('click', limparAnexo);
    document.getElementById('btnCancelReply').addEventListener('click', limparReply);

    document.getElementById('inputMsg').addEventListener('paste', function (e) {
        const items = e.clipboardData && e.clipboardData.items;
        if (!items) return;
        for (let i = 0; i < items.length; i++) {
            if (items[i].type.indexOf('image/') === 0) {
                const file = items[i].getAsFile();
                if (file) {
                    e.preventDefault();
                    definirAnexo(file);
                }
                break;
            }
        }
    });

    const mainPanel = document.getElementById('chatMainPanel');
    mainPanel.addEventListener('dragover', function (e) {
        if (!conversaAtiva) return;
        e.preventDefault();
        mainPanel.classList.add('drag-over');
    });
    mainPanel.addEventListener('dragleave', function () {
        mainPanel.classList.remove('drag-over');
    });
    mainPanel.addEventListener('drop', function (e) {
        e.preventDefault();
        mainPanel.classList.remove('drag-over');
        if (!conversaAtiva) return;
        const f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
        if (f) definirAnexo(f);
    });

    // Enviar mensagem
    document.getElementById('formChat').addEventListener('submit', function (e) {
        e.preventDefault();
        if (!conversaAtiva) return;
        const input = document.getElementById('inputMsg');
        const txt = input.value.trim();
        if (!txt && !arquivoAnexoPendente) return;

        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'enviar');
        fd.append('tipo', conversaAtiva.tipo);
        fd.append('alvo_id', conversaAtiva.id);
        fd.append('mensagem', txt);
        if (replyAtual) fd.append('reply_to_id', replyAtual.id);
        if (arquivoAnexoPendente) fd.append('anexo', arquivoAnexoPendente, arquivoAnexoPendente.name || 'print.png');

        input.value = '';
        limparReply();
        limparAnexo();

        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.status === 'sucesso') {
                    ultimaAssinaturaMsgs = '';
                    carregarMensagens();
                    carregarConversas();
                } else {
                    SGTI.toast({ message: res.msg || 'Erro ao enviar.', type: 'error' });
                }
            });
    });

    // Silenciar conversa ativa
    document.getElementById('btnSilenciar').addEventListener('click', function () {
        if (!conversaAtiva) return;
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'silenciar');
        fd.append('tipo', conversaAtiva.tipo);
        fd.append('alvo_id', conversaAtiva.id);
        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.status === 'sucesso') {
                    conversaAtiva.silenciado = Number(res.silenciado);
                    atualizarHeaderConversa();
                    carregarConversas();
                    SGTI.toast({ message: conversaAtiva.silenciado ? 'Conversa silenciada.' : 'Notificações reativadas.', type: 'info' });
                }
            });
    });

    // Chamar atenção
    document.getElementById('btnAtencao').addEventListener('click', function () {
        if (!conversaAtiva || this.disabled) return;
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'chamar_atencao');
        fd.append('tipo', conversaAtiva.tipo);
        fd.append('alvo_id', conversaAtiva.id);
        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.status === 'sucesso') {
                    dispararTremor();
                    iniciarCooldown(40);
                    ultimaAssinaturaMsgs = '';
                    carregarMensagens();
                } else if (res.status === 'cooldown') {
                    iniciarCooldown(res.restante);
                }
            });
    });

    // Histórico da conversa ativa
    document.getElementById('btnHistoricoConversa').addEventListener('click', function () {
        if (!conversaAtiva) return;
        document.getElementById('histModalTitle').textContent = conversaAtiva.nome;
        document.getElementById('histBusca').value = '';
        document.getElementById('histDe').value = '';
        document.getElementById('histAte').value = '';
        document.getElementById('histTipoMsg').value = 'todas';
        const modal = bootstrap.Modal.getInstance(document.getElementById('modalHistoricoChat'))
            || new bootstrap.Modal(document.getElementById('modalHistoricoChat'));
        modal.show();
        carregarHistoricoConversa(1);
    });
    document.getElementById('formFiltroHistorico').addEventListener('submit', function (e) {
        e.preventDefault();
        carregarHistoricoConversa(1);
    });
    document.getElementById('btnHistPrev').addEventListener('click', function () {
        if (histPaginaAtual > 1) carregarHistoricoConversa(histPaginaAtual - 1);
    });
    document.getElementById('btnHistNext').addEventListener('click', function () {
        if (histPaginaAtual < histTotalPags) carregarHistoricoConversa(histPaginaAtual + 1);
    });
    document.getElementById('histTableBody').addEventListener('click', function (e) {
        const img = e.target.closest('.hist-img-thumb');
        if (img) abrirLightbox(img.dataset.src, img.dataset.title || 'Imagem');
    });

    // Gerenciar grupo
    document.getElementById('btnGerirGrupo').addEventListener('click', abrirGerenciarGrupo);
    document.getElementById('formEditarGrupoInfo').addEventListener('submit', function (e) {
        e.preventDefault();
        const fd = new FormData(this);
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'gerenciar_grupo');
        fd.append('subacao', 'atualizar_info');
        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.status === 'sucesso') {
                    SGTI.toast({ message: 'Grupo atualizado!', type: 'success' });
                    carregarConversas();
                    abrirGerenciarGrupo();
                } else {
                    SGTI.toast({ message: res.msg || 'Erro ao salvar.', type: 'error' });
                }
            });
    });

    document.getElementById('btnAddMembroGrupo').addEventListener('click', function () {
        const uid = document.getElementById('ggSelectNovoMembro').value;
        const gid = document.getElementById('gg_id').value;
        if (!uid) return;
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'gerenciar_grupo');
        fd.append('subacao', 'adicionar_membro');
        fd.append('grupo_id', gid);
        fd.append('usuario_id', uid);
        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function () { abrirGerenciarGrupo(); carregarConversas(); ultimaAssinaturaMsgs = ''; carregarMensagens(); });
    });

    document.getElementById('ggMembrosBody').addEventListener('click', function (e) {
        const gid = document.getElementById('gg_id').value;
        const remBtn = e.target.closest('.btn-gg-rem');
        if (remBtn) {
            const fd = new FormData();
            fd.append('csrf_token', SGTI.getCsrfToken());
            fd.append('acao', 'gerenciar_grupo');
            fd.append('subacao', 'remover_membro');
            fd.append('grupo_id', gid);
            fd.append('usuario_id', remBtn.dataset.uid);
            SGTI.fetch('chat.php', { method: 'POST', body: fd }).then(function () { abrirGerenciarGrupo(); carregarConversas(); });
            return;
        }
        const roleBtn = e.target.closest('.btn-gg-role');
        if (roleBtn) {
            const fd = new FormData();
            fd.append('csrf_token', SGTI.getCsrfToken());
            fd.append('acao', 'gerenciar_grupo');
            fd.append('subacao', 'alternar_papel');
            fd.append('grupo_id', gid);
            fd.append('usuario_id', roleBtn.dataset.uid);
            SGTI.fetch('chat.php', { method: 'POST', body: fd }).then(function () { abrirGerenciarGrupo(); });
        }
    });

    document.getElementById('btnSairGrupo').addEventListener('click', async function () {
        const gid = document.getElementById('gg_id').value;
        const ok = await SGTI.confirm({ title: 'Sair deste grupo?', text: 'Você deixará de receber mensagens deste grupo.', danger: true });
        if (!ok) return;
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'sair_grupo');
        fd.append('grupo_id', gid);
        SGTI.fetch('chat.php', { method: 'POST', body: fd }).then(function () {
            bootstrap.Modal.getInstance(document.getElementById('modalGerirGrupo'))?.hide();
            conversaAtiva = null;
            location.reload();
        });
    });

    document.getElementById('btnExcluirGrupo').addEventListener('click', async function () {
        const gid = document.getElementById('gg_id').value;
        const ok = await SGTI.confirm({ title: 'Excluir grupo permanentemente?', text: 'Todas as mensagens e anexos do grupo serão apagados.', danger: true });
        if (!ok) return;
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'excluir_grupo');
        fd.append('grupo_id', gid);
        SGTI.fetch('chat.php', { method: 'POST', body: fd }).then(function () {
            bootstrap.Modal.getInstance(document.getElementById('modalGerirGrupo'))?.hide();
            conversaAtiva = null;
            location.reload();
        });
    });

    // Foto de Perfil
    document.getElementById('formAvatar').addEventListener('submit', function (e) {
        e.preventDefault();
        const fileInput = document.getElementById('inputMeuAvatar');
        if (!fileInput.files || !fileInput.files[0]) {
            SGTI.toast({ message: 'Escolha uma foto antes de salvar.', type: 'warning' });
            return;
        }
        const fd = new FormData(this);
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'atualizar_avatar');
        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.status === 'sucesso') {
                    SGTI.toast({ message: 'Foto de perfil atualizada!', type: 'success' });
                    setTimeout(function () { location.reload(); }, 600);
                } else {
                    SGTI.toast({ message: res.msg || 'Erro ao enviar foto.', type: 'error' });
                }
            });
    });

    document.getElementById('btnRemoverAvatar').addEventListener('click', function () {
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('acao', 'atualizar_avatar');
        fd.append('remover', '1');
        SGTI.fetch('chat.php', { method: 'POST', body: fd })
            .then(function () { location.reload(); });
    });

    carregarConversas();
    setInterval(carregarMensagens, 2500);
    setInterval(carregarConversas, 4000);
});
</script>
</body>
</html>
