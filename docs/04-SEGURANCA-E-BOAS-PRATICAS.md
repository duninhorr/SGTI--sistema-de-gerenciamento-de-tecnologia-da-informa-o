# 04 — Segurança e Boas Práticas de Engenharia

Este documento consolida os controles de segurança implementados no **SGTI — Tech Level** e as diretrizes obrigatórias para manutenção contínua.

---

## 1. Autenticação e Sessão

- **Senhas com hash forte**: `password_hash(..., PASSWORD_DEFAULT)` (bcrypt/argon2) e verificação via `password_verify()`.
- **Proteção contra força bruta (`login.php` + `includes/bootstrap.php`)**: contagem de falhas consecutivas com bloqueio temporário progressivo antes de novas tentativas.
- **Prevenção contra Session Fixation**: `session_regenerate_id(true)` executado imediatamente após login bem-sucedido.
- **Cookies endurecidos**: `cookie_httponly = 1`, `cookie_samesite = Lax`, `use_strict_mode = 1` e `cookie_secure = 1` automaticamente sob HTTPS.
- **Revalidação ao vivo (`sgti_require_auth`)**: toda requisição consulta o estado atual do usuário e do seu `tenant` no banco, impedindo uso de sessões de usuários removidos ou organizações desativadas.

---

## 2. Proteção contra SQL Injection e IDOR

- **Native Prepared Statements**: `PDO::ATTR_EMULATE_PREPARES => false` configurado em `db.php`.
- **Placeholders únicos**: nenhuma consulta reutiliza placeholders nomeados repetidos.
- **Escopo Multi-Tenant e Anti-IDOR**:
  - Toda operação de leitura, edição ou exclusão valida `tenant_id = ?`.
  - No chat (`chat.php`) e em configurações (`configuracoes.php`), operações em DMs exigem `chat_user_in_tenant()` e operações em grupos exigem `chat_group_membership()` / `cfg_user_can_manage_group()`.
  - Técnicos não podem criar, promover, alterar ou excluir contas com nível `admin`.
  - Nenhum usuário pode excluir a própria conta.

---

## 3. Proteção contra CSRF e XSS

- **CSRF por sessão**:
  - Formulários HTML incluem `sgti_csrf_field()` (`csrf_token`).
  - Requisições AJAX utilizam `SGTI.fetch()`, que injeta `X-CSRF-Token` automaticamente, e `FormData` com `csrf_token`.
  - Comparação em tempo constante via `hash_equals()` em `sgti_verify_csrf()`.
- **Prevenção contra XSS**:
  - Saída PHP sempre escapada com `sgti_e()` (`htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`).
  - Saída JS usando `textContent` ou `SGTI.escapeHtml()`.
  - Serialização segura de JSON embutido em HTML via `sgti_json()`.

---

## 4. Segurança de Uploads (Fotos de Perfil e Prints do Chat)

Implementada em `sgti_save_image_upload()` (`includes/bootstrap.php`) e [`uploads/.htaccess`](../uploads/.htaccess):

1. Validação de erro de upload (`UPLOAD_ERR_OK`) e tamanho máximo de **5 MB**.
2. Verificação dupla de imagem real via `getimagesize()` e MIME real via `finfo_file(FILEINFO_MIME_TYPE)` — aceitando apenas `image/png`, `image/jpeg`, `image/webp` e `image/gif`.
3. Rejeição de scripts PHP ou arquivos maliciosos disfarçados de imagem (retorna HTTP `400`).
4. Renomeação aleatória (`YYYYMMDD_HHMMSS_<16 hex>.<ext>`) e gravação isolada em `uploads/{avatars,chat}/t{tenant_id}/`.
5. Diretório `uploads/` endurecido com `uploads/.htaccess` desabilitando `php_flag engine off`, `Options -Indexes -ExecCGI` e bloqueando acesso a extensões executáveis (`.php`, `.phtml`, `.phar`, `.sh`, etc.), além de `index.html` vazios.
6. Exclusão segura (`chat_safe_unlink` / `cfg_safe_unlink`) validando prefixo do tenant e ausência de *path traversal* (`..`).

---

## 5. Checklist de Produção

Antes de publicar o sistema em ambiente de produção externo:
- [ ] Habilitar **HTTPS (TLS)** no servidor web.
- [ ] Alterar a senha do administrador inicial e remover/bloquear `criar_admin.php` em produção.
- [ ] Configurar variáveis de ambiente `SGTI_DB_HOST`, `SGTI_DB_NAME`, `SGTI_DB_USER` e `SGTI_DB_PASS` com um usuário MySQL dedicado (nunca `root` sem senha).
- [ ] Desabilitar `display_errors = Off` no `php.ini` mantendo `log_errors = On`.
- [ ] Agendar backup automático diário do banco `sistema_manutencao` e do diretório `uploads/`.
