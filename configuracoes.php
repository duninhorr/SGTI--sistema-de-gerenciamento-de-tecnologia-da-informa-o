<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$isApiRequest = isset($_GET['api_grupo_detalhes'])
    || isset($_GET['export_historico_csv']);

$user = sgti_require_auth(null, [], $isApiRequest);
$tenant_id   = $user['tenant_id'];
$user_id     = $user['id'];
$user_name   = $user['name'];
$user_nivel  = $user['nivel'];
$user_avatar = $user['avatar_path'];
$permissoesUsuarioLogado = $user['permissoes'];

// Permite acesso a quem tem permissão em configuracoes.php OU chat.php (admin sempre tem acesso)
$temAcessoConfig = podeVisualizar('configuracoes.php', $permissoesUsuarioLogado, $user_nivel);
$temAcessoChat   = podeVisualizar('chat.php', $permissoesUsuarioLogado, $user_nivel);
if (!$temAcessoConfig && !$temAcessoChat) {
    if ($isApiRequest) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['erro' => 'Acesso negado às configurações.']);
        exit;
    }
    header('Location: index.php');
    exit;
}

$podeCriarGrupo = ($user_nivel === 'admin' || $user_nivel === 'tecnico' || $user_nivel === 'gerente' || $temAcessoConfig);

function cfg_user_in_tenant(PDO $pdo, int $targetUserId, int $tenantId): bool {
    if ($targetUserId <= 0) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND tenant_id = ? LIMIT 1");
    $stmt->execute([$targetUserId, $tenantId]);
    return (bool)$stmt->fetchColumn();
}

function cfg_group_in_tenant(PDO $pdo, int $grupoId, int $tenantId): ?array {
    if ($grupoId <= 0) return null;
    $stmt = $pdo->prepare("SELECT id, nome, descricao, avatar_path, criado_por FROM chat_grupos WHERE id = ? AND tenant_id = ? LIMIT 1");
    $stmt->execute([$grupoId, $tenantId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function cfg_user_can_manage_group(PDO $pdo, int $grupoId, int $userId, int $tenantId, string $userNivel): bool {
    if ($grupoId <= 0) return false;
    if (!cfg_group_in_tenant($pdo, $grupoId, $tenantId)) return false;
    if ($userNivel === 'admin') return true;
    $stmt = $pdo->prepare("SELECT papel FROM chat_grupo_membros WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ? LIMIT 1");
    $stmt->execute([$tenantId, $grupoId, $userId]);
    return $stmt->fetchColumn() === 'admin';
}

function cfg_safe_unlink(string $relPath, int $tenantId, string $subdir): void {
    $prefix = "uploads/{$subdir}/t{$tenantId}/";
    if (!str_starts_with($relPath, $prefix) || str_contains($relPath, '..')) {
        return;
    }
    $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
    if (is_file($abs)) {
        @unlink($abs);
    }
}

// ============================================================================
// API JSON: Detalhes de um Grupo (para modal de gerenciamento em Configurações)
// ============================================================================
if (isset($_GET['api_grupo_detalhes'])) {
    header('Content-Type: application/json; charset=utf-8');
    $grupoId = filter_input(INPUT_GET, 'grupo_id', FILTER_VALIDATE_INT);
    if (!$grupoId || $grupoId <= 0) {
        http_response_code(400);
        echo json_encode(['erro' => 'Grupo inválido.']);
        exit;
    }

    $grupo = cfg_group_in_tenant($pdo, $grupoId, $tenant_id);
    if (!$grupo) {
        http_response_code(404);
        echo json_encode(['erro' => 'Grupo não encontrado nesta organização.']);
        exit;
    }

    $stmtPapel = $pdo->prepare("SELECT papel FROM chat_grupo_membros WHERE tenant_id = ? AND grupo_id = ? AND usuario_id = ? LIMIT 1");
    $stmtPapel->execute([$tenant_id, $grupoId, $user_id]);
    $meuPapel = $stmtPapel->fetchColumn();

    if ($meuPapel === false && $user_nivel !== 'admin') {
        http_response_code(403);
        echo json_encode(['erro' => 'Você não participa deste grupo.']);
        exit;
    }

    $podeGerir = ($meuPapel === 'admin' || $user_nivel === 'admin');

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
            'id'          => (int)$grupo['id'],
            'nome'        => $grupo['nome'],
            'descricao'   => $grupo['descricao'] ?? '',
            'avatar_path' => $grupo['avatar_path'] ?? '',
            'pode_gerir'  => $podeGerir,
        ],
        'membros'     => $membros,
        'disponiveis' => $disponiveis,
    ]);
    exit;
}

// ============================================================================
// EXPORTAÇÃO CSV DO HISTÓRICO DE MENSAGENS (Isolado ao Tenant e Permissões)
// ============================================================================
if (isset($_GET['export_historico_csv'])) {
    $filtroAlvo  = trim((string)($_GET['alvo'] ?? 'todos'));
    $filtroBusca = trim((string)($_GET['q'] ?? ''));
    $filtroDe    = sgti_get_date('de', '');
    $filtroAte   = sgti_get_date('ate', '');
    $filtroTipo  = trim((string)($_GET['tipo_msg'] ?? 'todas'));

    // Grupos que o usuário pode consultar
    if ($user_nivel === 'admin') {
        $stmtGIds = $pdo->prepare("SELECT id FROM chat_grupos WHERE tenant_id = ?");
        $stmtGIds->execute([$tenant_id]);
    } else {
        $stmtGIds = $pdo->prepare("SELECT grupo_id FROM chat_grupo_membros WHERE tenant_id = ? AND usuario_id = ?");
        $stmtGIds->execute([$tenant_id, $user_id]);
    }
    $meusGrupoIds = array_map('intval', $stmtGIds->fetchAll(PDO::FETCH_COLUMN));

    $where = ["c.tenant_id = ?"];
    $params = [$tenant_id];

    // Escopo de visibilidade do usuário
    if (str_starts_with($filtroAlvo, 'dm:')) {
        $peerId = (int)substr($filtroAlvo, 3);
        if ($peerId > 0 && cfg_user_in_tenant($pdo, $peerId, $tenant_id)) {
            $where[] = "c.grupo_id IS NULL AND ((c.usuario_id = ? AND c.destinatario_id = ?) OR (c.usuario_id = ? AND c.destinatario_id = ?))";
            array_push($params, $user_id, $peerId, $peerId, $user_id);
        } else {
            $where[] = "1 = 0";
        }
    } elseif (str_starts_with($filtroAlvo, 'grupo:')) {
        $gId = (int)substr($filtroAlvo, 6);
        if ($gId > 0 && in_array($gId, $meusGrupoIds, true)) {
            $where[] = "c.grupo_id = ?";
            $params[] = $gId;
        } else {
            $where[] = "1 = 0";
        }
    } else {
        if (!empty($meusGrupoIds)) {
            $ph = implode(',', array_fill(0, count($meusGrupoIds), '?'));
            $where[] = "((c.grupo_id IS NULL AND (c.usuario_id = ? OR c.destinatario_id = ?)) OR c.grupo_id IN ({$ph}))";
            $params[] = $user_id;
            $params[] = $user_id;
            foreach ($meusGrupoIds as $gid) {
                $params[] = $gid;
            }
        } else {
            $where[] = "(c.grupo_id IS NULL AND (c.usuario_id = ? OR c.destinatario_id = ?))";
            $params[] = $user_id;
            $params[] = $user_id;
        }
    }

    if ($filtroBusca !== '') {
        $where[] = "(c.mensagem LIKE ? OR c.usuario_nome LIKE ? OR c.anexo_nome LIKE ?)";
        $like = '%' . $filtroBusca . '%';
        array_push($params, $like, $like, $like);
    }
    if ($filtroDe !== '') {
        $where[] = "DATE(c.data_envio) >= ?";
        $params[] = $filtroDe;
    }
    if ($filtroAte !== '') {
        $where[] = "DATE(c.data_envio) <= ?";
        $params[] = $filtroAte;
    }
    if ($filtroTipo === 'imagens') {
        $where[] = "c.anexo_path IS NOT NULL";
    } elseif ($filtroTipo === 'alertas') {
        $where[] = "c.tipo = 'alerta'";
    }

    $sqlExp = "
        SELECT c.data_envio,
               CASE WHEN c.grupo_id IS NOT NULL THEN CONCAT('Grupo: ', COALESCE(g.nome, '#')) ELSE CONCAT('DM: ', COALESCE(du.username, '-')) END AS conversa,
               c.usuario_nome, c.tipo, c.mensagem, c.anexo_nome
        FROM chat_geral c
        LEFT JOIN chat_grupos g ON g.id = c.grupo_id AND g.tenant_id = c.tenant_id
        LEFT JOIN users du ON du.id = c.destinatario_id AND du.tenant_id = c.tenant_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY c.id DESC
        LIMIT 2000
    ";
    $stmtExp = $pdo->prepare($sqlExp);
    $stmtExp->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="historico_chat_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Data/Hora', 'Conversa', 'Remetente', 'Tipo', 'Mensagem', 'Anexo'], ';');
    while ($row = $stmtExp->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [
            $row['data_envio'],
            $row['conversa'],
            $row['usuario_nome'],
            $row['tipo'],
            $row['mensagem'],
            $row['anexo_nome'] ?? '',
        ], ';');
    }
    fclose($out);
    exit;
}

// ============================================================================
// AÇÕES POST (Criar Grupo, Gerenciar Grupo, Excluir, Avatar, Reativar Som)
// ============================================================================
$aba = trim((string)($_GET['aba'] ?? $_POST['aba'] ?? 'grupos'));
if (!in_array($aba, ['grupos', 'historico', 'perfil'], true)) {
    $aba = 'grupos';
}

$mensagem = '';
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    $isAjaxPost = isset($_POST['ajax']) && $_POST['ajax'] === '1';

    if (!sgti_verify_csrf($isAjaxPost)) {
        $erro = 'Sessão expirada ou token CSRF inválido.';
    } else {
        $acao = sgti_post_str('acao');

        try {
            // 1. CRIAR NOVO GRUPO DE CHAT
            if ($acao === 'criar_grupo') {
                if (!$podeCriarGrupo) {
                    $erro = 'Você não tem permissão para criar grupos de chat.';
                } else {
                    $nome = sgti_post_str('nome');
                    $desc = sgti_post_str('descricao');
                    $membrosRaw = isset($_POST['membros']) && is_array($_POST['membros']) ? $_POST['membros'] : [];

                    if (mb_strlen($nome) < 2) {
                        $erro = 'Informe um nome para o grupo com pelo menos 2 caracteres.';
                    } else {
                        $avatarPath = null;
                        if (isset($_FILES['avatar']) && ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                            $up = sgti_save_image_upload($_FILES['avatar'], 'avatars', $tenant_id);
                            if (isset($up['error'])) {
                                $erro = $up['error'];
                            } else {
                                $avatarPath = $up['path'];
                            }
                        }

                        if ($erro === '') {
                            $pdo->beginTransaction();
                            $pdo->prepare("INSERT INTO chat_grupos (tenant_id, nome, descricao, avatar_path, criado_por) VALUES (?, ?, ?, ?, ?)")
                                ->execute([$tenant_id, $nome, $desc, $avatarPath, $user_id]);
                            $grupoId = (int)$pdo->lastInsertId();

                            $stmtAdd = $pdo->prepare("INSERT IGNORE INTO chat_grupo_membros (tenant_id, grupo_id, usuario_id, papel) VALUES (?, ?, ?, ?)");
                            $stmtAdd->execute([$tenant_id, $grupoId, $user_id, 'admin']);

                            foreach ($membrosRaw as $mRaw) {
                                $mId = (int)$mRaw;
                                if ($mId > 0 && $mId !== $user_id && cfg_user_in_tenant($pdo, $mId, $tenant_id)) {
                                    $stmtAdd->execute([$tenant_id, $grupoId, $mId, 'membro']);
                                }
                            }

                            $pdo->prepare("INSERT INTO chat_geral (tenant_id, usuario_id, usuario_nome, grupo_id, mensagem, tipo, lido) VALUES (?, ?, ?, ?, ?, 'sistema', 1)")
                                ->execute([$tenant_id, $user_id, $user_name, $grupoId, "criou o grupo \"{$nome}\"."]);
                            $pdo->commit();

                            $mensagem = "Grupo \"{$nome}\" criado com sucesso!";
                        }
                    }
                }
            }

            // 2. GERENCIAR GRUPO VIA AJAX (Atualizar Info, Adicionar/Remover Membro, Papel)
            if ($acao === 'gerenciar_grupo' && $isAjaxPost) {
                header('Content-Type: application/json; charset=utf-8');
                $grupoId = sgti_post_int('grupo_id') ?? 0;
                $subAcao = sgti_post_str('subacao');

                if (!cfg_user_can_manage_group($pdo, $grupoId, $user_id, $tenant_id, $user_nivel)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'erro', 'msg' => 'Sem permissão para gerenciar este grupo.']);
                    exit;
                }

                $grupo = cfg_group_in_tenant($pdo, $grupoId, $tenant_id);

                if ($subAcao === 'atualizar_info') {
                    $nome = sgti_post_str('nome');
                    $desc = sgti_post_str('descricao');
                    if (mb_strlen($nome) < 2) {
                        echo json_encode(['status' => 'erro', 'msg' => 'Nome inválido.']);
                        exit;
                    }
                    $newAvatar = $grupo['avatar_path'];
                    if (isset($_FILES['avatar']) && ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        $up = sgti_save_image_upload($_FILES['avatar'], 'avatars', $tenant_id);
                        if (isset($up['error'])) {
                            echo json_encode(['status' => 'erro', 'msg' => $up['error']]);
                            exit;
                        }
                        if (!empty($grupo['avatar_path'])) {
                            cfg_safe_unlink((string)$grupo['avatar_path'], $tenant_id, 'avatars');
                        }
                        $newAvatar = $up['path'];
                    }
                    $pdo->prepare("UPDATE chat_grupos SET nome = ?, descricao = ?, avatar_path = ? WHERE id = ? AND tenant_id = ?")
                        ->execute([$nome, $desc, $newAvatar, $grupoId, $tenant_id]);
                    echo json_encode(['status' => 'sucesso', 'nome' => $nome]);
                    exit;
                }

                if ($subAcao === 'adicionar_membro') {
                    $novoUid = sgti_post_int('usuario_id') ?? 0;
                    if ($novoUid > 0 && cfg_user_in_tenant($pdo, $novoUid, $tenant_id)) {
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

            // 3. EXCLUIR GRUPO
            if ($acao === 'excluir_grupo') {
                $grupoId = sgti_post_int('grupo_id') ?? 0;
                if (!cfg_user_can_manage_group($pdo, $grupoId, $user_id, $tenant_id, $user_nivel)) {
                    $erro = 'Você não tem permissão para excluir este grupo.';
                } else {
                    $grupo = cfg_group_in_tenant($pdo, $grupoId, $tenant_id);
                    $pdo->beginTransaction();
                    if (!empty($grupo['avatar_path'])) {
                        cfg_safe_unlink((string)$grupo['avatar_path'], $tenant_id, 'avatars');
                    }
                    $stmtImgs = $pdo->prepare("SELECT anexo_path FROM chat_geral WHERE tenant_id = ? AND grupo_id = ? AND anexo_path IS NOT NULL");
                    $stmtImgs->execute([$tenant_id, $grupoId]);
                    foreach ($stmtImgs->fetchAll(PDO::FETCH_COLUMN) as $p) {
                        cfg_safe_unlink((string)$p, $tenant_id, 'chat');
                    }
                    $pdo->prepare("DELETE r FROM chat_reacoes r INNER JOIN chat_geral c ON c.id = r.mensagem_id AND r.tenant_id = c.tenant_id WHERE c.tenant_id = ? AND c.grupo_id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->prepare("DELETE FROM chat_geral WHERE tenant_id = ? AND grupo_id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->prepare("DELETE FROM chat_grupo_membros WHERE tenant_id = ? AND grupo_id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->prepare("DELETE FROM chat_preferencias WHERE tenant_id = ? AND tipo_alvo = 'grupo' AND alvo_id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->prepare("DELETE FROM chat_grupos WHERE tenant_id = ? AND id = ?")->execute([$tenant_id, $grupoId]);
                    $pdo->commit();
                    $mensagem = 'Grupo e histórico vinculados foram removidos com sucesso.';
                }
            }

            // 4. ATUALIZAR / REMOVER FOTO DE PERFIL
            if ($acao === 'atualizar_avatar') {
                $aba = 'perfil';
                if (sgti_post_str('remover') === '1') {
                    if ($user_avatar !== '') {
                        cfg_safe_unlink($user_avatar, $tenant_id, 'avatars');
                    }
                    $pdo->prepare("UPDATE users SET avatar_path = NULL WHERE id = ? AND tenant_id = ?")->execute([$user_id, $tenant_id]);
                    $user_avatar = '';
                    $user['avatar_path'] = '';
                    $mensagem = 'Foto de perfil removida com sucesso.';
                } elseif (isset($_FILES['avatar']) && ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $up = sgti_save_image_upload($_FILES['avatar'], 'avatars', $tenant_id);
                    if (isset($up['error'])) {
                        $erro = $up['error'];
                    } else {
                        if ($user_avatar !== '') {
                            cfg_safe_unlink($user_avatar, $tenant_id, 'avatars');
                        }
                        $pdo->prepare("UPDATE users SET avatar_path = ? WHERE id = ? AND tenant_id = ?")->execute([$up['path'], $user_id, $tenant_id]);
                        $user_avatar = $up['path'];
                        $user['avatar_path'] = $up['path'];
                        $mensagem = 'Foto de perfil atualizada com sucesso!';
                    }
                } else {
                    $erro = 'Selecione uma imagem válida para atualizar seu perfil.';
                }
            }

            // 5. REATIVAR NOTIFICAÇÃO DE CONVERSA SILENCIADA
            if ($acao === 'reativar_notificacao') {
                $aba = 'perfil';
                $prefId = sgti_post_int('pref_id') ?? 0;
                if ($prefId > 0) {
                    $pdo->prepare("UPDATE chat_preferencias SET silenciado = 0 WHERE id = ? AND tenant_id = ? AND usuario_id = ?")
                        ->execute([$prefId, $tenant_id, $user_id]);
                    $mensagem = 'Notificações reativadas para esta conversa.';
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('SGTI configuracoes error: ' . $e->getMessage());
            if ($isAjaxPost) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'erro', 'msg' => 'Erro interno ao processar operação.']);
                exit;
            }
            $erro = 'Erro interno ao processar a solicitação.';
        }
    }
}

// ============================================================================
// CARREGAMENTO DE DADOS PARA AS ABAS
// ============================================================================
$stmtUsers = $pdo->prepare("SELECT id, username, setor_origem, avatar_path FROM users WHERE tenant_id = ? AND id != ? ORDER BY username ASC");
$stmtUsers->execute([$tenant_id, $user_id]);
$usuariosTenant = $stmtUsers->fetchAll();

// Grupos visíveis em Configurações (Admin do tenant vê todos os grupos da organização; demais veem seus grupos)
if ($user_nivel === 'admin') {
    $stmtGrupos = $pdo->prepare("
        SELECT g.id, g.nome, g.descricao, g.avatar_path, g.created_at,
               COALESCE(u.username, '-') AS criador_nome,
               COALESCE(m.papel, 'admin') AS meu_papel,
               (SELECT COUNT(*) FROM chat_grupo_membros m2 WHERE m2.tenant_id = g.tenant_id AND m2.grupo_id = g.id) AS total_membros,
               (SELECT COUNT(*) FROM chat_geral c WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id) AS total_msgs,
               (SELECT MAX(c.data_envio) FROM chat_geral c WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id) AS ultima_atividade
        FROM chat_grupos g
        LEFT JOIN users u ON u.id = g.criado_por AND u.tenant_id = g.tenant_id
        LEFT JOIN chat_grupo_membros m ON m.grupo_id = g.id AND m.tenant_id = g.tenant_id AND m.usuario_id = ?
        WHERE g.tenant_id = ?
        ORDER BY g.id DESC
    ");
    $stmtGrupos->execute([$user_id, $tenant_id]);
} else {
    $stmtGrupos = $pdo->prepare("
        SELECT g.id, g.nome, g.descricao, g.avatar_path, g.created_at,
               COALESCE(u.username, '-') AS criador_nome,
               m.papel AS meu_papel,
               (SELECT COUNT(*) FROM chat_grupo_membros m2 WHERE m2.tenant_id = g.tenant_id AND m2.grupo_id = g.id) AS total_membros,
               (SELECT COUNT(*) FROM chat_geral c WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id) AS total_msgs,
               (SELECT MAX(c.data_envio) FROM chat_geral c WHERE c.tenant_id = g.tenant_id AND c.grupo_id = g.id) AS ultima_atividade
        FROM chat_grupo_membros m
        INNER JOIN chat_grupos g ON g.id = m.grupo_id AND g.tenant_id = m.tenant_id
        LEFT JOIN users u ON u.id = g.criado_por AND u.tenant_id = g.tenant_id
        WHERE m.tenant_id = ? AND m.usuario_id = ?
        ORDER BY g.id DESC
    ");
    $stmtGrupos->execute([$tenant_id, $user_id]);
}
$listaGrupos = $stmtGrupos->fetchAll();

// Dados da aba Histórico de Mensagens
$filtroAlvo  = trim((string)($_GET['alvo'] ?? 'todos'));
$filtroBusca = trim((string)($_GET['q'] ?? ''));
$filtroDe    = sgti_get_date('de', '');
$filtroAte   = sgti_get_date('ate', '');
$filtroTipo  = trim((string)($_GET['tipo_msg'] ?? 'todas'));
$historicoMsgs = [];

if ($aba === 'historico') {
    $meusGrupoIds = array_map(static fn (array $g): int => (int)$g['id'], $listaGrupos);
    $where = ["c.tenant_id = ?"];
    $params = [$tenant_id];

    if (str_starts_with($filtroAlvo, 'dm:')) {
        $peerId = (int)substr($filtroAlvo, 3);
        if ($peerId > 0 && cfg_user_in_tenant($pdo, $peerId, $tenant_id)) {
            $where[] = "c.grupo_id IS NULL AND ((c.usuario_id = ? AND c.destinatario_id = ?) OR (c.usuario_id = ? AND c.destinatario_id = ?))";
            array_push($params, $user_id, $peerId, $peerId, $user_id);
        } else {
            $where[] = "1 = 0";
        }
    } elseif (str_starts_with($filtroAlvo, 'grupo:')) {
        $gId = (int)substr($filtroAlvo, 6);
        if ($gId > 0 && in_array($gId, $meusGrupoIds, true)) {
            $where[] = "c.grupo_id = ?";
            $params[] = $gId;
        } else {
            $where[] = "1 = 0";
        }
    } else {
        if (!empty($meusGrupoIds)) {
            $ph = implode(',', array_fill(0, count($meusGrupoIds), '?'));
            $where[] = "((c.grupo_id IS NULL AND (c.usuario_id = ? OR c.destinatario_id = ?)) OR c.grupo_id IN ({$ph}))";
            $params[] = $user_id;
            $params[] = $user_id;
            foreach ($meusGrupoIds as $gid) {
                $params[] = $gid;
            }
        } else {
            $where[] = "(c.grupo_id IS NULL AND (c.usuario_id = ? OR c.destinatario_id = ?))";
            $params[] = $user_id;
            $params[] = $user_id;
        }
    }

    if ($filtroBusca !== '') {
        $where[] = "(c.mensagem LIKE ? OR c.usuario_nome LIKE ? OR c.anexo_nome LIKE ?)";
        $like = '%' . $filtroBusca . '%';
        array_push($params, $like, $like, $like);
    }
    if ($filtroDe !== '') {
        $where[] = "DATE(c.data_envio) >= ?";
        $params[] = $filtroDe;
    }
    if ($filtroAte !== '') {
        $where[] = "DATE(c.data_envio) <= ?";
        $params[] = $filtroAte;
    }
    if ($filtroTipo === 'imagens') {
        $where[] = "c.anexo_path IS NOT NULL";
    } elseif ($filtroTipo === 'alertas') {
        $where[] = "c.tipo = 'alerta'";
    }

    $stmtH = $pdo->prepare("
        SELECT c.id, c.usuario_id, c.usuario_nome, c.destinatario_id, c.grupo_id,
               c.mensagem, c.anexo_path, c.anexo_nome, c.tipo, c.editado, c.data_envio,
               g.nome AS grupo_nome,
               du.username AS destinatario_nome
        FROM chat_geral c
        LEFT JOIN chat_grupos g ON g.id = c.grupo_id AND g.tenant_id = c.tenant_id
        LEFT JOIN users du ON du.id = c.destinatario_id AND du.tenant_id = c.tenant_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY c.id DESC
        LIMIT 300
    ");
    $stmtH->execute($params);
    $historicoMsgs = $stmtH->fetchAll();
}

// Conversas silenciadas do usuário logado (Aba Perfil)
$stmtSil = $pdo->prepare("
    SELECT p.id, p.tipo_alvo, p.alvo_id,
           CASE WHEN p.tipo_alvo = 'grupo' THEN COALESCE(g.nome, 'Grupo removido') ELSE COALESCE(u.username, 'Usuário') END AS nome_alvo
    FROM chat_preferencias p
    LEFT JOIN chat_grupos g ON p.tipo_alvo = 'grupo' AND g.id = p.alvo_id AND g.tenant_id = p.tenant_id
    LEFT JOIN users u ON p.tipo_alvo = 'dm' AND u.id = p.alvo_id AND u.tenant_id = p.tenant_id
    WHERE p.tenant_id = ? AND p.usuario_id = ? AND p.silenciado = 1
    ORDER BY p.tipo_alvo ASC, nome_alvo ASC
");
$stmtSil->execute([$tenant_id, $user_id]);
$conversasSilenciadas = $stmtSil->fetchAll();

$gerirAutoId = filter_input(INPUT_GET, 'gerir', FILTER_VALIDATE_INT) ?: 0;

$extraCss = '
.cfg-tabs .nav-link { font-size: 0.84rem; font-weight: 600; color: var(--sgti-text-muted); border-radius: 3px 3px 0 0; }
.cfg-tabs .nav-link.active { color: var(--sgti-primary); background: var(--sgti-surface); border-color: var(--sgti-border) var(--sgti-border) var(--sgti-surface); }
.cfg-group-av { width: 34px; height: 34px; border-radius: 6px; object-fit: cover; display: inline-flex; align-items: center; justify-content: center; background: rgba(80, 130, 125, 0.16); color: var(--sgti-teal); border: 1px solid var(--sgti-border); flex-shrink: 0; }
.cfg-hist-thumb { max-width: 72px; max-height: 48px; border-radius: 3px; object-fit: cover; cursor: zoom-in; border: 1px solid var(--sgti-border); }
';

sgti_render_head('Configurações', ['datatables' => true, 'extra_css' => $extraCss]);
sgti_render_sidebar('configuracoes.php', $permissoesUsuarioLogado, $user_nivel);
sgti_render_topbar('Configurações do Sistema e Chat', $user, 'Administração');
?>

<div class="sgti-page-header">
    <div>
        <h1 class="sgti-page-title">Configurações do Sistema</h1>
        <p class="sgti-page-subtitle">Gestão de grupos do chat corporativo, histórico de mensagens e preferências de perfil — <strong><?= sgti_e($user['tenant_nome']) ?></strong></p>
    </div>
    <a href="chat.php" class="btn btn-outline-primary btn-sm">
        <i class="bi bi-chat-square-text me-1"></i> Abrir Chat Interno
    </a>
</div>

<?php if ($mensagem !== ''): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 mb-3"><i class="bi bi-check-circle-fill"></i> <?= sgti_e($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= sgti_e($erro) ?></div>
<?php endif; ?>

<ul class="nav nav-tabs cfg-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link<?= $aba === 'grupos' ? ' active' : '' ?>" href="configuracoes.php?aba=grupos">
            <i class="bi bi-people-fill me-1"></i> Grupos de Chat (<?= count($listaGrupos) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link<?= $aba === 'historico' ? ' active' : '' ?>" href="configuracoes.php?aba=historico">
            <i class="bi bi-clock-history me-1"></i> Histórico de Mensagens
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link<?= $aba === 'perfil' ? ' active' : '' ?>" href="configuracoes.php?aba=perfil">
            <i class="bi bi-person-gear me-1"></i> Meu Perfil &amp; Silenciados
        </a>
    </li>
</ul>

<?php if ($aba === 'grupos'): ?>
<!-- ====================================================================== -->
<!-- ABA 1: CRIAÇÃO E GERENCIAMENTO DE GRUPOS DE CHAT                       -->
<!-- ====================================================================== -->
<div class="row g-3">
    <?php if ($podeCriarGrupo): ?>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">
                <span><i class="bi bi-plus-circle me-1"></i> Criar Novo Grupo de Chat</span>
            </div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data">
                    <?= sgti_csrf_field() ?>
                    <input type="hidden" name="acao" value="criar_grupo">
                    <input type="hidden" name="aba" value="grupos">

                    <div class="mb-3">
                        <label class="form-label">Nome do Grupo</label>
                        <input type="text" name="nome" class="form-control form-control-sm" required minlength="2" maxlength="100" placeholder="Ex.: Equipe Suporte N1, Infraestrutura...">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Descrição (Opcional)</label>
                        <input type="text" name="descricao" class="form-control form-control-sm" maxlength="255" placeholder="Finalidade ou escopo do grupo">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Foto do Grupo (Opcional)</label>
                        <input type="file" name="avatar" class="form-control form-control-sm" accept="image/png,image/jpeg,image/webp,image/gif">
                        <small class="text-muted">PNG, JPG ou WEBP (máx. 5 MB)</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Participantes (<?= sgti_e($user['tenant_nome']) ?>)</label>
                        <div class="p-2 rounded-1" style="max-height: 190px; overflow-y: auto; border: 1px solid var(--sgti-border); background: var(--sgti-surface-alt);">
                            <?php if (empty($usuariosTenant)): ?>
                                <div class="text-muted small text-center py-2">Nenhum outro usuário cadastrado nesta organização ainda.</div>
                            <?php else: ?>
                                <?php foreach ($usuariosTenant as $ut): ?>
                                    <div class="form-check mb-1">
                                        <input class="form-check-input" type="checkbox" name="membros[]" value="<?= (int)$ut['id'] ?>" id="cfg_gm_<?= (int)$ut['id'] ?>">
                                        <label class="form-check-label small" for="cfg_gm_<?= (int)$ut['id'] ?>">
                                            <strong><?= sgti_e($ut['username']) ?></strong>
                                            <span class="text-muted">(<?= sgti_e($ut['setor_origem'] ?: 'Geral') ?>)</span>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100">
                        <i class="bi bi-people-fill me-1"></i> Criar Grupo
                    </button>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="<?= $podeCriarGrupo ? 'col-lg-8' : 'col-12' ?>">
        <div class="card">
            <div class="card-header">
                <span><i class="bi bi-diagram-3 me-1"></i> Grupos Privados da Organização (<?= count($listaGrupos) ?>)</span>
            </div>
            <div class="card-body p-3">
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="10">
                        <thead>
                            <tr>
                                <th>Grupo</th>
                                <th class="text-center">Membros</th>
                                <th class="text-center">Mensagens</th>
                                <th>Última Atividade</th>
                                <th class="text-end">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($listaGrupos)): ?>
                                <tr><td colspan="5" class="text-center py-4 text-muted">Nenhum grupo de chat criado nesta organização.</td></tr>
                            <?php else: ?>
                                <?php foreach ($listaGrupos as $g):
                                    $podeGerir = ($g['meu_papel'] === 'admin' || $user_nivel === 'admin');
                                ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <?php if (!empty($g['avatar_path'])): ?>
                                                <img src="<?= sgti_e($g['avatar_path']) ?>" alt="" class="cfg-group-av">
                                            <?php else: ?>
                                                <span class="cfg-group-av"><i class="bi bi-people-fill"></i></span>
                                            <?php endif; ?>
                                            <div>
                                                <div class="fw-semibold"><?= sgti_e($g['nome']) ?></div>
                                                <small class="text-muted"><?= sgti_e($g['descricao'] ?: 'Criado por ' . $g['criador_nome']) ?></small>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="text-center"><span class="badge badge-soft-primary"><?= (int)$g['total_membros'] ?></span></td>
                                    <td class="text-center font-mono-erp"><?= (int)$g['total_msgs'] ?></td>
                                    <td class="text-muted small font-mono-erp">
                                        <?= $g['ultima_atividade'] ? date('d/m/Y H:i', strtotime((string)$g['ultima_atividade'])) : '-' ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="chat.php?grupo=<?= (int)$g['id'] ?>" class="btn btn-sm btn-outline-success" title="Abrir no Chat">
                                            <i class="bi bi-chat-dots"></i>
                                        </a>
                                        <a href="configuracoes.php?aba=historico&alvo=grupo:<?= (int)$g['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Ver Histórico">
                                            <i class="bi bi-clock-history"></i>
                                        </a>
                                        <?php if ($podeGerir): ?>
                                            <button type="button" class="btn btn-sm btn-outline-primary btn-gerir-grupo" data-grupo-id="<?= (int)$g['id'] ?>" title="Gerenciar Membros e Informações">
                                                <i class="bi bi-gear"></i>
                                            </button>
                                            <form method="POST" class="d-inline" data-confirm="Excluir este grupo e todo o histórico de mensagens permanentemente?">
                                                <?= sgti_csrf_field() ?>
                                                <input type="hidden" name="acao" value="excluir_grupo">
                                                <input type="hidden" name="aba" value="grupos">
                                                <input type="hidden" name="grupo_id" value="<?= (int)$g['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Excluir Grupo"><i class="bi bi-trash3"></i></button>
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

<?php elseif ($aba === 'historico'): ?>
<!-- ====================================================================== -->
<!-- ABA 2: HISTÓRICO E AUDITORIA DE MENSAGENS                              -->
<!-- ====================================================================== -->
<div class="card mb-3">
    <div class="card-header">
        <span><i class="bi bi-funnel me-1"></i> Consultar Histórico de Mensagens</span>
        <a href="configuracoes.php?export_historico_csv=1&alvo=<?= urlencode($filtroAlvo) ?>&q=<?= urlencode($filtroBusca) ?>&de=<?= urlencode($filtroDe) ?>&ate=<?= urlencode($filtroAte) ?>&tipo_msg=<?= urlencode($filtroTipo) ?>" class="btn btn-sm btn-outline-success">
            <i class="bi bi-file-earmark-spreadsheet me-1"></i> Exportar CSV
        </a>
    </div>
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="aba" value="historico">
            <div class="col-md-3">
                <label class="form-label">Conversa / Grupo</label>
                <select name="alvo" class="form-select form-select-sm">
                    <option value="todos" <?= $filtroAlvo === 'todos' ? 'selected' : '' ?>>Todas as minhas conversas</option>
                    <?php if (!empty($listaGrupos)): ?>
                        <optgroup label="Grupos">
                            <?php foreach ($listaGrupos as $g): ?>
                                <option value="grupo:<?= (int)$g['id'] ?>" <?= $filtroAlvo === ('grupo:' . $g['id']) ? 'selected' : '' ?>>
                                    Grupo: <?= sgti_e($g['nome']) ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                    <?php if (!empty($usuariosTenant)): ?>
                        <optgroup label="Contatos (DM)">
                            <?php foreach ($usuariosTenant as $ut): ?>
                                <option value="dm:<?= (int)$ut['id'] ?>" <?= $filtroAlvo === ('dm:' . $ut['id']) ? 'selected' : '' ?>>
                                    DM: <?= sgti_e($ut['username']) ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Palavra-chave / Remetente</label>
                <input type="text" name="q" value="<?= sgti_e($filtroBusca) ?>" class="form-control form-control-sm" placeholder="Buscar no conteúdo ou arquivo...">
            </div>
            <div class="col-md-2">
                <label class="form-label">De</label>
                <input type="date" name="de" value="<?= sgti_e($filtroDe) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
                <label class="form-label">Até</label>
                <input type="date" name="ate" value="<?= sgti_e($filtroAte) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
                <label class="form-label">Tipo</label>
                <select name="tipo_msg" class="form-select form-select-sm">
                    <option value="todas" <?= $filtroTipo === 'todas' ? 'selected' : '' ?>>Todas</option>
                    <option value="imagens" <?= $filtroTipo === 'imagens' ? 'selected' : '' ?>>Somente Imagens/Prints</option>
                    <option value="alertas" <?= $filtroTipo === 'alertas' ? 'selected' : '' ?>>Somente Alertas</option>
                </select>
            </div>
            <div class="col-12 d-flex gap-2 justify-content-end mt-2">
                <a href="configuracoes.php?aba=historico" class="btn btn-sm btn-outline-secondary">Limpar</a>
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search me-1"></i> Pesquisar Histórico</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span><i class="bi bi-journal-text me-1"></i> Registros Encontrados (<?= count($historicoMsgs) ?>)</span>
        <small class="text-muted">Exibindo até 300 registros mais recentes (exporte CSV para até 2.000)</small>
    </div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sgti-datatable" data-page-length="20">
                <thead>
                    <tr>
                        <th>Data / Hora</th>
                        <th>Conversa</th>
                        <th>Remetente</th>
                        <th>Mensagem / Anexo</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($historicoMsgs)): ?>
                        <tr><td colspan="4" class="text-center py-4 text-muted">Nenhuma mensagem encontrada para os filtros selecionados.</td></tr>
                    <?php else: ?>
                        <?php foreach ($historicoMsgs as $hm): ?>
                            <tr>
                                <td class="font-mono-erp small text-nowrap"><?= date('d/m/Y H:i', strtotime((string)$hm['data_envio'])) ?></td>
                                <td class="text-nowrap">
                                    <?php if (!empty($hm['grupo_id'])): ?>
                                        <span class="badge badge-soft-primary"><i class="bi bi-people me-1"></i> <?= sgti_e($hm['grupo_nome'] ?: 'Grupo') ?></span>
                                    <?php else: ?>
                                        <?php
                                        $outroNome = ((int)$hm['usuario_id'] === $user_id)
                                            ? ($hm['destinatario_nome'] ?: 'Contato')
                                            : $hm['usuario_nome'];
                                        ?>
                                        <span class="badge badge-soft-neutral"><i class="bi bi-person me-1"></i> <?= sgti_e($outroNome) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="fw-semibold text-nowrap"><?= sgti_e($hm['usuario_nome']) ?></td>
                                <td>
                                    <?php if ($hm['tipo'] === 'alerta'): ?>
                                        <span class="badge badge-soft-warning me-1"><i class="bi bi-bell-fill"></i> Alerta</span>
                                    <?php elseif ($hm['tipo'] === 'sistema'): ?>
                                        <span class="badge badge-soft-neutral me-1">Sistema</span>
                                    <?php endif; ?>
                                    <?php if (!empty($hm['anexo_path'])): ?>
                                        <div class="mb-1">
                                            <img src="<?= sgti_e($hm['anexo_path']) ?>" alt="<?= sgti_e($hm['anexo_nome'] ?: 'Anexo') ?>" class="cfg-hist-thumb btn-cfg-lightbox" data-src="<?= sgti_e($hm['anexo_path']) ?>" data-title="<?= sgti_e($hm['anexo_nome'] ?: 'Imagem') ?>">
                                        </div>
                                    <?php endif; ?>
                                    <span><?= nl2br(sgti_e((string)$hm['mensagem'])) ?></span>
                                    <?php if ((int)$hm['editado'] === 1): ?>
                                        <small class="text-muted fst-italic ms-1">(editado)</small>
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

<?php else: ?>
<!-- ====================================================================== -->
<!-- ABA 3: PERFIL, FOTO E CONVERSAS SILENCIADAS                            -->
<!-- ====================================================================== -->
<div class="row g-3">
    <div class="col-md-5">
        <div class="card">
            <div class="card-header"><span><i class="bi bi-person-circle me-1"></i> Minha Foto de Perfil</span></div>
            <div class="card-body text-center">
                <div class="mb-3 d-flex justify-content-center">
                    <?php if ($user_avatar !== ''): ?>
                        <img src="<?= sgti_e($user_avatar) ?>" alt="Minha Foto" style="width:96px;height:96px;border-radius:50%;object-fit:cover;border:2px solid var(--sgti-border);">
                    <?php else: ?>
                        <div class="d-inline-flex align-items-center justify-content-center fw-bold" style="width:96px;height:96px;border-radius:50%;background:var(--sgti-primary-soft);color:var(--sgti-primary);font-size:1.8rem;border:2px solid var(--sgti-border);">
                            <?= sgti_e(strtoupper(mb_substr($user_name, 0, 2))) ?>
                        </div>
                    <?php endif; ?>
                </div>
                <form method="POST" enctype="multipart/form-data" class="mb-2">
                    <?= sgti_csrf_field() ?>
                    <input type="hidden" name="acao" value="atualizar_avatar">
                    <input type="hidden" name="aba" value="perfil">
                    <input type="file" name="avatar" class="form-control form-control-sm mb-2" accept="image/png,image/jpeg,image/webp,image/gif" required>
                    <small class="text-muted d-block mb-3">PNG, JPG, WEBP ou GIF (máx. 5 MB)</small>
                    <button type="submit" class="btn btn-primary btn-sm w-100"><i class="bi bi-upload me-1"></i> Salvar Nova Foto</button>
                </form>
                <?php if ($user_avatar !== ''): ?>
                    <form method="POST" data-confirm="Remover sua foto de perfil atual?">
                        <?= sgti_csrf_field() ?>
                        <input type="hidden" name="acao" value="atualizar_avatar">
                        <input type="hidden" name="aba" value="perfil">
                        <input type="hidden" name="remover" value="1">
                        <button type="submit" class="btn btn-outline-danger btn-sm w-100"><i class="bi bi-trash3 me-1"></i> Remover Foto</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card">
            <div class="card-header"><span><i class="bi bi-bell-slash me-1"></i> Conversas Silenciadas (<?= count($conversasSilenciadas) ?>)</span></div>
            <div class="card-body p-3">
                <?php if (empty($conversasSilenciadas)): ?>
                    <div class="text-center text-muted py-4 small">
                        <i class="bi bi-bell fs-3 d-block mb-2 opacity-50"></i>
                        Nenhuma conversa ou grupo está silenciado no momento.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead><tr><th>Tipo</th><th>Conversa</th><th class="text-end">Ação</th></tr></thead>
                            <tbody>
                                <?php foreach ($conversasSilenciadas as $sil): ?>
                                    <tr>
                                        <td><span class="badge <?= $sil['tipo_alvo'] === 'grupo' ? 'badge-soft-primary' : 'badge-soft-neutral' ?>"><?= $sil['tipo_alvo'] === 'grupo' ? 'Grupo' : 'Contato' ?></span></td>
                                        <td class="fw-semibold"><?= sgti_e($sil['nome_alvo']) ?></td>
                                        <td class="text-end">
                                            <form method="POST" class="d-inline">
                                                <?= sgti_csrf_field() ?>
                                                <input type="hidden" name="acao" value="reativar_notificacao">
                                                <input type="hidden" name="aba" value="perfil">
                                                <input type="hidden" name="pref_id" value="<?= (int)$sil['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-bell me-1"></i> Reativar</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- MODAL: GERENCIAR GRUPO (Editar Info + Membros) -->
<div class="modal fade" id="modalCfgGerirGrupo" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="cfgGerirGrupoTitle">Gerenciar Grupo</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="formCfgEditarGrupo" enctype="multipart/form-data" data-ajax="1" class="mb-3 pb-3 border-bottom">
                    <input type="hidden" name="grupo_id" id="cfg_gg_id">
                    <div class="row g-2">
                        <div class="col-md-5">
                            <label class="form-label">Nome do Grupo</label>
                            <input type="text" name="nome" id="cfg_gg_nome" class="form-control form-control-sm" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label">Descrição</label>
                            <input type="text" name="descricao" id="cfg_gg_desc" class="form-control form-control-sm">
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

                <div class="mb-3">
                    <label class="form-label">Adicionar Participante</label>
                    <div class="input-group input-group-sm">
                        <select id="cfgSelectNovoMembro" class="form-select"></select>
                        <button type="button" class="btn btn-outline-primary" id="btnCfgAddMembro"><i class="bi bi-person-plus me-1"></i> Adicionar</button>
                    </div>
                </div>

                <label class="form-label">Membros do Grupo</label>
                <div class="table-responsive" style="max-height: 240px; overflow-y: auto;">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>Usuário</th><th>Setor</th><th>Papel</th><th class="text-end">Ações</th></tr></thead>
                        <tbody id="cfgMembrosBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: LIGHTBOX DE IMAGEM NO HISTÓRICO -->
<div class="modal fade" id="modalCfgLightbox" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title text-truncate" id="cfgLightboxTitle">Imagem</h6>
                <div class="d-flex gap-2">
                    <a id="cfgLightboxDownload" href="#" download class="btn btn-sm btn-outline-primary"><i class="bi bi-download me-1"></i> Baixar</a>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
            </div>
            <div class="modal-body text-center p-2" style="background: var(--sgti-bg);">
                <img id="cfgLightboxImg" src="" alt="Anexo" style="max-width: 100%; max-height: 78vh; object-fit: contain;">
            </div>
        </div>
    </div>
</div>

<?php sgti_render_footer(['datatables' => true]); ?>
<script>
const cfgMeuId = <?= (int)$user_id ?>;
let cfgGrupoAtivoId = 0;

function abrirModalGerirGrupo(grupoId) {
    cfgGrupoAtivoId = Number(grupoId);
    if (!cfgGrupoAtivoId) return;

    SGTI.fetch('configuracoes.php?api_grupo_detalhes=1&grupo_id=' + encodeURIComponent(cfgGrupoAtivoId))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.grupo) {
                SGTI.toast({ message: data.erro || 'Não foi possível carregar o grupo.', type: 'danger' });
                return;
            }
            const g = data.grupo;
            document.getElementById('cfgGerirGrupoTitle').textContent = 'Gerenciar Grupo: ' + g.nome;
            document.getElementById('cfg_gg_id').value = g.id;
            document.getElementById('cfg_gg_nome').value = g.nome;
            document.getElementById('cfg_gg_desc').value = g.descricao || '';

            const sel = document.getElementById('cfgSelectNovoMembro');
            sel.innerHTML = '<option value="">Selecione um usuário da organização...</option>';
            (data.disponiveis || []).forEach(function (u) {
                const opt = document.createElement('option');
                opt.value = u.id;
                opt.textContent = u.username + ' (' + (u.setor_origem || 'Geral') + ')';
                sel.appendChild(opt);
            });

            const tbody = document.getElementById('cfgMembrosBody');
            tbody.innerHTML = '';
            (data.membros || []).forEach(function (m) {
                const tr = document.createElement('tr');
                const badge = m.papel === 'admin'
                    ? '<span class="badge badge-soft-primary">Admin</span>'
                    : '<span class="badge badge-soft-neutral">Membro</span>';
                let acoesHtml = '';
                if (g.pode_gerir && Number(m.id) !== cfgMeuId) {
                    acoesHtml =
                        '<button type="button" class="btn btn-sm btn-outline-secondary me-1 btn-cfg-role" data-uid="' + Number(m.id) + '" title="Alternar Admin/Membro"><i class="bi bi-shield"></i></button>' +
                        '<button type="button" class="btn btn-sm btn-outline-danger btn-cfg-rem" data-uid="' + Number(m.id) + '" title="Remover"><i class="bi bi-person-dash"></i></button>';
                }
                tr.innerHTML =
                    '<td class="fw-semibold">' + SGTI.escapeHtml(m.username) + (Number(m.id) === cfgMeuId ? ' <small class="text-muted">(você)</small>' : '') + '</td>' +
                    '<td class="text-muted">' + SGTI.escapeHtml(m.setor_origem || 'Geral') + '</td>' +
                    '<td>' + badge + '</td>' +
                    '<td class="text-end">' + acoesHtml + '</td>';
                tbody.appendChild(tr);
            });

            const modalEl = document.getElementById('modalCfgGerirGrupo');
            const modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
            modal.show();
        });
}

document.addEventListener('click', function (ev) {
    const btnGerir = ev.target.closest('.btn-gerir-grupo');
    if (btnGerir) {
        abrirModalGerirGrupo(btnGerir.dataset.grupoId);
        return;
    }

    const btnImg = ev.target.closest('.btn-cfg-lightbox');
    if (btnImg) {
        document.getElementById('cfgLightboxImg').src = btnImg.dataset.src;
        document.getElementById('cfgLightboxTitle').textContent = btnImg.dataset.title || 'Imagem';
        document.getElementById('cfgLightboxDownload').href = btnImg.dataset.src;
        new bootstrap.Modal(document.getElementById('modalCfgLightbox')).show();
        return;
    }

    const btnRole = ev.target.closest('.btn-cfg-role');
    if (btnRole && cfgGrupoAtivoId) {
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('ajax', '1');
        fd.append('acao', 'gerenciar_grupo');
        fd.append('subacao', 'alternar_papel');
        fd.append('grupo_id', cfgGrupoAtivoId);
        fd.append('usuario_id', btnRole.dataset.uid);
        SGTI.fetch('configuracoes.php', { method: 'POST', body: fd })
            .then(function () { abrirModalGerirGrupo(cfgGrupoAtivoId); });
        return;
    }

    const btnRem = ev.target.closest('.btn-cfg-rem');
    if (btnRem && cfgGrupoAtivoId) {
        const fd = new FormData();
        fd.append('csrf_token', SGTI.getCsrfToken());
        fd.append('ajax', '1');
        fd.append('acao', 'gerenciar_grupo');
        fd.append('subacao', 'remover_membro');
        fd.append('grupo_id', cfgGrupoAtivoId);
        fd.append('usuario_id', btnRem.dataset.uid);
        SGTI.fetch('configuracoes.php', { method: 'POST', body: fd })
            .then(function () { abrirModalGerirGrupo(cfgGrupoAtivoId); });
    }
});

document.getElementById('btnCfgAddMembro').addEventListener('click', function () {
    const uid = document.getElementById('cfgSelectNovoMembro').value;
    if (!uid || !cfgGrupoAtivoId) return;
    const fd = new FormData();
    fd.append('csrf_token', SGTI.getCsrfToken());
    fd.append('ajax', '1');
    fd.append('acao', 'gerenciar_grupo');
    fd.append('subacao', 'adicionar_membro');
    fd.append('grupo_id', cfgGrupoAtivoId);
    fd.append('usuario_id', uid);
    SGTI.fetch('configuracoes.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (res.status === 'sucesso') {
                SGTI.toast({ message: 'Participante adicionado ao grupo.', type: 'success' });
                abrirModalGerirGrupo(cfgGrupoAtivoId);
            } else {
                SGTI.toast({ message: res.msg || 'Erro ao adicionar participante.', type: 'danger' });
            }
        });
});

document.getElementById('formCfgEditarGrupo').addEventListener('submit', function (e) {
    e.preventDefault();
    const fd = new FormData(this);
    fd.append('csrf_token', SGTI.getCsrfToken());
    fd.append('ajax', '1');
    fd.append('acao', 'gerenciar_grupo');
    fd.append('subacao', 'atualizar_info');
    SGTI.fetch('configuracoes.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (res.status === 'sucesso') {
                SGTI.toast({ message: 'Grupo atualizado! Recarregando...', type: 'success' });
                setTimeout(function () { window.location.reload(); }, 600);
            } else {
                SGTI.toast({ message: res.msg || 'Erro ao atualizar grupo.', type: 'danger' });
            }
        });
});

<?php if ($gerirAutoId > 0 && $aba === 'grupos'): ?>
document.addEventListener('DOMContentLoaded', function () {
    abrirModalGerirGrupo(<?= (int)$gerirAutoId ?>);
});
<?php endif; ?>
</script>
</body>
</html>
