# 01 — Arquitetura do Sistema e Engenharia Multi-Tenant

## 1. Visão Geral da Arquitetura

O **SGTI — Tech Level** utiliza uma arquitetura monolítica modular em **PHP 8+ (`declare(strict_types=1)`)** com camada de persistência em **MySQL/InnoDB (`utf8mb4`)** e front-end corporativo padronizado em **TypeScript / JavaScript (`assets/js/sgti-core.js`)**, **Bootstrap 5.3.3**, **DataTables 2.1.8**, **SweetAlert2 11** e **Chart.js 4.4.6**.

```mermaid
flowchart TD
    Browser["Navegador Corporativo (Desktop / Mobile)"] -->|"HTTPS / Sessão + CSRF"| Apache["Apache / PHP 8+"]
    Apache --> Bootstrap["includes/bootstrap.php (Auth ao vivo, RBAC, CSRF, Uploads)"]
    Apache --> Layout["includes/layout.php (Sidebar fixa/retrátil, Topbar, Tema)"]
    Bootstrap --> Modules["Módulos de Negócio (Chamados, Chat, Configurações, Estoque, Ativos...)"]
    Modules --> PDO["db.php (PDO Native Prepares)"]
    PDO --> MySQL["MySQL — sistema_manutencao (17 tabelas com tenant_id)"]
    Modules --> Storage["uploads/{avatars,chat}/t{tenant_id}/ (.htaccess endurecido)"]
```

---

## 2. Componentes Centrais (`includes/` e `src/ts/`)

| Arquivo | Responsabilidade |
| :--- | :--- |
| `db.php` | Inicializa conexão PDO `utf8mb4`, `ATTR_EMULATE_PREPARES => false`, `ATTR_ERRMODE => ERRMODE_EXCEPTION` e leitura de variáveis `SGTI_DB_*`. |
| `includes/bootstrap.php` | Sessão endurecida (`HttpOnly`, `SameSite=Lax`), proteção anti-força bruta no login, geração/validação de CSRF, sanitização, upload seguro de imagens (`sgti_save_image_upload`) e autenticação com revalidação ao vivo (`sgti_require_auth`). |
| `includes/layout.php` | Renderização uniforme de `<head>`, sidebar corporativa fixa/retrátil (`sgti-sidebar-collapsed`), topbar com indicador de organização (`tenant_nome`) e avatar do usuário, e scripts globais. |
| `src/ts/*.ts` → `assets/js/sgti-core.js` | Núcleo front-end: `SGTI.fetch` com injeção automática de `X-CSRF-Token`, `SGTI.escapeHtml`, `SGTI.toast`, `SGTI.confirm`, `SGTI.prompt`, alternância de tema claro/escuro (`techlevel_theme`) e persistência do estado/scroll da sidebar. |
| `assets/css/enterprise.css` | Design system corporativo clássico suavizado da **Tech Level** (`#0F2F4B`, `#41779B`, `#ECEBEB`), modo escuro, layout responsivo e sidebar imune a saltos verticais. |

---

## 3. Engenharia Multi-Tenant

O sistema suporta múltiplas organizações isoladas na mesma instalação (arquitetura *Shared Database, Shared Schema com Discriminador Estrito `tenant_id`*):

### 3.1 Regras de Isolamento
1. **Tabela raiz `tenants`**: armazena `id`, `nome`, `slug` e `ativo`. O Tenant `#1` representa a organização principal (**Tech Level**).
2. **Discriminador obrigatório**: todas as 16 tabelas operacionais possuem `tenant_id INT NOT NULL DEFAULT 1` indexado em conjunto com chaves de busca frequente.
3. **Revalidação ao vivo por requisição**: `sgti_require_auth()` consulta `users JOIN tenants` no banco em **toda** requisição (página ou API JSON), garantindo:
   - Revogação imediata se um usuário for removido ou sua organização for suspensa (`tenants.ativo = 0`).
   - Atualização instantânea de `role`, `permissoes`, `setor_origem`, `avatar_path` e `tenant_id` sem depender de cache obsoleto na sessão.
4. **Provisionamento centralizado**: somente o **Admin Master** (`role = 'admin'` e `tenant_id = 1`) visualiza o painel de organizações em `usuarios.php` para criar novas empresas (provisionando automaticamente administrador inicial e setores padrão) ou suspender/reativar tenants (`id > 1`).
5. **Isolamento de arquivos**: uploads de avatares e prints do chat são armazenados em subdiretórios particionados por tenant (`uploads/avatars/t{tenant_id}/` e `uploads/chat/t{tenant_id}/`), e exclusões de arquivos validam o prefixo do tenant antes de chamar `unlink()`.

---

## 4. Controle de Acesso (RBAC)

| Nível (`role`) | Escopo Padrão |
| :--- | :--- |
| `admin` | Acesso total aos módulos dentro do próprio `tenant_id`. Se `tenant_id = 1`, acumula papel de **Admin Master** para gerenciar organizações. |
| `tecnico` | Acesso aos módulos habilitados no JSON `users.permissoes`; não pode promover, editar ou excluir contas `admin`. |
| `gerente` | Acesso aos módulos habilitados em `users.permissoes` (aprovações, dashboards, grupos). |
| `usuario` | Acesso padrão a **Chamados** (`chamados.php`) e aos módulos adicionais explicitamente concedidos (ex.: `chat.php`, `configuracoes.php`). |
