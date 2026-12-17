<?php
declare(strict_types=1);

// Cabeçalhos de segurança HTTP (aplicados em todas as páginas antes de qualquer saída)
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
}

// Sessão endurecida contra sequestro e CSRF
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../db.php';

/**
 * Escapa valores de forma segura para HTML (null-safe para PHP 8.1+).
 */
function sgti_e(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Serialização JSON segura para atributos HTML e scripts inline.
 */
function sgti_json(mixed $data): string {
    return json_encode(
        $data,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    ) ?: 'null';
}

/**
 * Converte string para maiúsculas respeitando UTF-8.
 */
function sgti_upper(?string $value): string {
    $str = (string)($value ?? '');
    return function_exists('mb_strtoupper') ? mb_strtoupper($str, 'UTF-8') : strtoupper($str);
}

/**
 * Converte string para minúsculas respeitando UTF-8.
 */
function sgti_lower(?string $value): string {
    $str = (string)($value ?? '');
    return function_exists('mb_strtolower') ? mb_strtolower($str, 'UTF-8') : strtolower($str);
}

/**
 * Converte valores monetários em formato brasileiro ("R$ 1.234,56") ou padrão ("1234.56") para float.
 */
function sgti_parse_brl(mixed $raw): float {
    if (is_int($raw) || is_float($raw)) {
        return (float)$raw;
    }
    $str = trim(str_ireplace('R$', '', (string)($raw ?? '')));
    $str = preg_replace('/\s+/', '', $str) ?? '';
    if ($str === '') {
        return 0.0;
    }
    if (str_contains($str, ',') && str_contains($str, '.')) {
        $str = str_replace('.', '', $str);
        $str = str_replace(',', '.', $str);
    } elseif (str_contains($str, ',')) {
        $str = str_replace(',', '.', $str);
    }
    return is_numeric($str) ? (float)$str : 0.0;
}

/**
 * Formata valor numérico para moeda brasileira sem prefixo.
 */
function sgti_format_brl(mixed $value): string {
    return number_format((float)$value, 2, ',', '.');
}

/**
 * Lê string de $_POST com trim seguro.
 */
function sgti_post_str(string $key, string $default = ''): string {
    if (!isset($_POST[$key]) || is_array($_POST[$key])) {
        return $default;
    }
    return trim((string)$_POST[$key]);
}

/**
 * Lê inteiro validado de $_POST ou retorna null se inválido/ausente.
 */
function sgti_post_int(string $key): ?int {
    if (!isset($_POST[$key]) || is_array($_POST[$key])) {
        return null;
    }
    $val = filter_var($_POST[$key], FILTER_VALIDATE_INT);
    return $val === false ? null : (int)$val;
}

/**
 * Valida data no formato YYYY-MM-DD.
 */
function sgti_get_date(string $key, string $default): string {
    $raw = isset($_GET[$key]) && !is_array($_GET[$key]) ? trim((string)$_GET[$key]) : '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        $parts = explode('-', $raw);
        if (checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
            return $raw;
        }
    }
    return $default;
}

/**
 * Gera slug limpo a partir de nome de empresa/tenant.
 */
function sgti_slugify(string $text): string {
    $slug = sgti_lower(trim($text));
    $slug = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slug) ?: $slug;
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-') ?: ('empresa-' . random_int(1000, 9999));
}

/**
 * Token CSRF único por sessão.
 */
function sgti_csrf_token(): string {
    if (empty($_SESSION['sgti_csrf_token']) || !is_string($_SESSION['sgti_csrf_token'])) {
        $_SESSION['sgti_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['sgti_csrf_token'];
}

/**
 * Campo hidden HTML contendo o token CSRF.
 */
function sgti_csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . sgti_e(sgti_csrf_token()) . '">';
}

/**
 * Valida o token CSRF recebido via POST ou cabeçalho X-CSRF-Token.
 */
function sgti_verify_csrf(bool $jsonResponse = false): bool {
    $expected = $_SESSION['sgti_csrf_token'] ?? '';
    $provided = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $provided = $_POST['csrf_token'];
    } elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $provided = (string)$_SERVER['HTTP_X_CSRF_TOKEN'];
    }

    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        if ($jsonResponse) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['erro' => 'Sessão expirada ou token CSRF inválido. Recarregue a página.']);
            exit;
        }
        return false;
    }
    return true;
}

/**
 * Controle de tentativas de login (proteção anti-força bruta).
 */
function sgti_login_remaining_lock_seconds(): int {
    $until = (int)($_SESSION['sgti_login_lock_until'] ?? 0);
    return max(0, $until - time());
}

function sgti_login_record_failure(): void {
    $window = 300; // 5 minutos
    $now = time();
    $attempts = $_SESSION['sgti_login_failures'] ?? [];
    $attempts = array_values(array_filter($attempts, static fn ($ts) => is_int($ts) && ($now - $ts) <= $window));
    $attempts[] = $now;
    $_SESSION['sgti_login_failures'] = $attempts;
    if (count($attempts) >= 5) {
        $_SESSION['sgti_login_lock_until'] = $now + 300;
        $_SESSION['sgti_login_failures'] = [];
    }
}

function sgti_login_clear_failures(): void {
    unset($_SESSION['sgti_login_failures'], $_SESSION['sgti_login_lock_until']);
}

/**
 * Encerra a sessão de forma completa.
 */
function sgti_destroy_session(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool)$params['secure'],
            (bool)$params['httponly']
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Verifica permissão de visualização de módulo (centralizado).
 */
function podeVisualizar(string $pagina, array $permissoes, string $nivel): bool {
    if ($nivel === 'admin') {
        return true;
    }
    return in_array($pagina, $permissoes, true);
}

/**
 * Salva upload de imagem (foto de perfil, foto de grupo ou print/anexo do chat) com validação estrita.
 * Retorna ['path' => 'uploads/...', 'name' => '...', 'mime' => '...'] ou ['error' => '...'].
 */
function sgti_save_image_upload(array $file, string $subdir, int $tenantId, int $maxBytes = 5242880): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['error' => 'Falha no envio do arquivo de imagem.'];
    }
    if (!is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        return ['error' => 'Upload inválido.'];
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        return ['error' => 'Imagem excede o tamanho máximo permitido (5 MB).'];
    }

    $tmp = (string)$file['tmp_name'];
    $imgInfo = @getimagesize($tmp);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        return ['error' => 'O arquivo enviado não é uma imagem válida.'];
    }

    $mime = strtolower((string)$imgInfo['mime']);
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) {
            $detected = strtolower((string)finfo_file($fi, $tmp));
            finfo_close($fi);
            if ($detected !== '') {
                $mime = $detected;
            }
        }
    }

    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];
    if (!isset($extMap[$mime])) {
        return ['error' => 'Formato não suportado. Envie PNG, JPG, WEBP ou GIF.'];
    }

    $safeSub = preg_replace('/[^a-z0-9_-]/i', '', $subdir) ?: 'chat';
    $relDir = "uploads/{$safeSub}/t{$tenantId}";
    $absDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
    if (!is_dir($absDir) && !@mkdir($absDir, 0755, true)) {
        return ['error' => 'Não foi possível criar diretório de armazenamento.'];
    }

    $fileName = date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $extMap[$mime];
    $absPath  = $absDir . DIRECTORY_SEPARATOR . $fileName;
    if (!move_uploaded_file($tmp, $absPath)) {
        return ['error' => 'Erro ao gravar a imagem no servidor.'];
    }

    $origName = basename((string)($file['name'] ?? ('imagem.' . $extMap[$mime])));
    $origName = mb_substr(preg_replace('/[^\p{L}\p{N}._\-\s]/u', '', $origName) ?: 'imagem', 0, 120);

    return [
        'path' => $relDir . '/' . $fileName,
        'name' => $origName,
        'mime' => $mime,
    ];
}

/**
 * Garante autenticação ativa, validação em tempo real de tenant/usuário e controle de acesso RBAC.
 * Recarrega role, tenant_id, setor, avatar e permissões diretamente do banco.
 *
 * @param string|null $pagina Módulo exigido em `podeVisualizar`, ou null para qualquer usuário logado.
 * @param array<string> $allowedRoles Papéis permitidos (opcional; vazio permite qualquer papel com permissão).
 * @param bool $jsonMode Se true, responde JSON 401/403 em vez de redirecionar.
 * @return array{id:int,tenant_id:int,tenant_nome:string,name:string,nivel:string,setor:string,local:string,avatar_path:string,permissoes:array<string>,is_master_admin:bool}
 */
function sgti_require_auth(?string $pagina = null, array $allowedRoles = [], bool $jsonMode = false): array {
    global $pdo;

    if (!isset($_SESSION['user_id'])) {
        if ($jsonMode) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['erro' => 'Não autenticado.']);
            exit;
        }
        header('Location: login.php');
        exit;
    }

    // Revalidação ao vivo do usuário e do seu Tenant (garante isolamento multi-tenant e revogação instantânea)
    try {
        $stmt = $pdo->prepare("
            SELECT u.id, u.tenant_id, u.username, u.role, u.setor_origem, u.local_origem, u.permissoes, u.avatar_path,
                   COALESCE(t.nome, 'Tech Level') AS tenant_nome,
                   COALESCE(t.ativo, 1) AS tenant_ativo
            FROM users u
            LEFT JOIN tenants t ON t.id = u.tenant_id
            WHERE u.id = ?
            LIMIT 1
        ");
        $stmt->execute([(int)$_SESSION['user_id']]);
        $liveUser = $stmt->fetch();
    } catch (PDOException $e) {
        error_log('SGTI live auth check error: ' . $e->getMessage());
        $liveUser = false;
    }

    if (!$liveUser || (int)$liveUser['tenant_ativo'] !== 1) {
        sgti_destroy_session();
        if ($jsonMode) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['erro' => 'Conta ou organização inativa.']);
            exit;
        }
        header('Location: login.php');
        exit;
    }

    $nivel = strtolower(trim((string)$liveUser['role']));
    $permDecoded = json_decode((string)($liveUser['permissoes'] ?? '[]'), true);
    $permissoes = is_array($permDecoded) ? $permDecoded : [];
    $tenantId = max(1, (int)$liveUser['tenant_id']);

    // Sincroniza sessão com dados ao vivo do banco
    $_SESSION['user_id']         = (int)$liveUser['id'];
    $_SESSION['tenant_id']       = $tenantId;
    $_SESSION['tenant_nome']     = (string)$liveUser['tenant_nome'];
    $_SESSION['user_name']       = (string)$liveUser['username'];
    $_SESSION['user_nivel']      = $nivel;
    $_SESSION['user_setor']      = (string)($liveUser['setor_origem'] ?: 'Geral');
    $_SESSION['user_local']      = (string)($liveUser['local_origem'] ?: 'Matriz');
    $_SESSION['user_permissoes'] = json_encode($permissoes, JSON_UNESCAPED_UNICODE);

    $ctx = [
        'id'              => (int)$liveUser['id'],
        'tenant_id'       => $tenantId,
        'tenant_nome'     => (string)$liveUser['tenant_nome'],
        'name'            => (string)$liveUser['username'],
        'nivel'           => $nivel,
        'setor'           => (string)($liveUser['setor_origem'] ?: 'Geral'),
        'local'           => (string)($liveUser['local_origem'] ?: 'Matriz'),
        'avatar_path'     => (string)($liveUser['avatar_path'] ?? ''),
        'permissoes'      => $permissoes,
        'is_master_admin' => ($nivel === 'admin' && $tenantId === 1),
    ];

    if ($ctx['nivel'] === 'admin') {
        return $ctx;
    }

    $hasRole = empty($allowedRoles) || in_array($ctx['nivel'], $allowedRoles, true);
    $hasPage = $pagina === null || podeVisualizar($pagina, $ctx['permissoes'], $ctx['nivel']);

    // Chamados é o módulo inicial padrão do usuário final se nenhuma permissão específica tiver sido configurada
    if ($pagina === 'chamados.php' && $ctx['nivel'] === 'usuario' && empty($ctx['permissoes'])) {
        $hasPage = true;
    }

    if (!$hasRole || !$hasPage) {
        if ($jsonMode) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['erro' => 'Acesso negado a este recurso.']);
            exit;
        }
        $fallback = ($pagina === 'chamados.php') ? 'logout.php' : 'chamados.php';
        header('Location: ' . $fallback);
        exit;
    }

    return $ctx;
}

/**
 * Executa checagens estruturais idempotentes no máximo uma vez por sessão.
 */
function sgti_ensure_schema(PDO $pdo, string $module): void {
    $flagKey = 'sgti_schema_v21_' . $module;
    if (!empty($_SESSION[$flagKey])) {
        return;
    }

    try {
        if ($module === 'users') {
            $cols = $pdo->query("SHOW COLUMNS FROM users LIKE 'permissoes'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN permissoes TEXT DEFAULT NULL");
            }
            $colsLocal = $pdo->query("SHOW COLUMNS FROM users LIKE 'local_origem'")->fetchAll();
            if (empty($colsLocal)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN local_origem VARCHAR(100) DEFAULT 'Matriz'");
            }
        } elseif ($module === 'chat') {
            $checks = [
                'chat_geral' => [
                    'destinatario_id' => "ALTER TABLE chat_geral ADD COLUMN destinatario_id INT DEFAULT NULL",
                    'tipo'            => "ALTER TABLE chat_geral ADD COLUMN tipo VARCHAR(20) DEFAULT 'texto'",
                    'lido'            => "ALTER TABLE chat_geral ADD COLUMN lido TINYINT(1) DEFAULT 0",
                    'editado'         => "ALTER TABLE chat_geral ADD COLUMN editado TINYINT(1) DEFAULT 0",
                ],
                'users' => [
                    'last_seen'       => "ALTER TABLE users ADD COLUMN last_seen DATETIME DEFAULT NULL",
                ],
            ];
            foreach ($checks as $table => $columns) {
                foreach ($columns as $colName => $ddl) {
                    $exists = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE '{$colName}'")->fetchAll();
                    if (empty($exists)) {
                        $pdo->exec($ddl);
                    }
                }
            }
        }
        $_SESSION[$flagKey] = true;
    } catch (PDOException $e) {
        error_log("SGTI Schema Check ({$module}): " . $e->getMessage());
    }
}
