# Changelog — SGTI Tech Level

Todas as alterações relevantes do projeto são documentadas neste arquivo seguindo o padrão [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/).

---

## [3.1.0] — 2026-12-17

### Adicionado
- **Aba Configurações (`configuracoes.php`)** registrada no menu *Administração* e no controle de permissões (`usuarios.php`):
  - **Grupos de Chat**: criação, edição, foto/avatar, adição/remoção de membros da organização, promoção/rebaixamento (`Admin`/`Membro`) e exclusão com limpeza de arquivos.
  - **Histórico de Mensagens**: pesquisa global nas conversas/grupos autorizados por palavra-chave, data e tipo (imagens/alertas) com exportação CSV.
  - **Meu Perfil & Silenciados**: gerenciamento de foto de perfil e reativação rápida de conversas silenciadas.
- **Histórico de Mensagens no Chat (`chat.php`)**:
  - Modal de histórico por conversa ativa (`api_historico`) com busca, filtros, paginação, Lightbox e exportação CSV.
  - Carregamento progressivo de mensagens anteriores (`limit` até 600 mensagens).
- **Identificação permanente de Setor · Função** ao lado do nome do contato na lista de DMs, no cabeçalho da conversa ativa e nos balões de mensagens em grupos.
- **Documentação profissional** completa em `README.md`, `CHANGELOG.md`, `CONTRIBUTING.md`, `.gitignore`, `.env.example` e pasta `docs/`.

### Alterado
- Movida a criação de grupos do modal interno do `chat.php` para a aba **Configurações → Grupos de Chat**, com atalhos diretos e deep-link (`chat.php?grupo={id}`).

---

## [3.0.0] — 2026-12-17

### Adicionado
- **Chat Interno Privado** (remoção completa do *Chat Geral* / canal global):
  - Tabelas multi-tenant `chat_grupos`, `chat_grupo_membros`, `chat_preferencias` e `chat_reacoes`, além de `users.avatar_path` e anexos/respostas em `chat_geral`.
  - Envio de fotos e prints via seletor, colagem direta (`Ctrl+V`) e arrastar/soltar (*drag-and-drop*) com Lightbox e download.
  - Seletor categorizado com 5 abas e +180 emojis, reações rápidas, responder/citar mensagens, editar/apagar e silenciar notificações.
  - Helper seguro `sgti_save_image_upload()` com validação de MIME (`getimagesize` + `finfo_file`), limite de 5 MB e diretório protegido por `uploads/.htaccess`.
  - Exibição de avatar de usuário na barra superior (`layout.php`) e na listagem de `usuarios.php`.

---

## [2.4.0] — 2026-12-17

### Adicionado
- **Identidade visual Tech Level** com paleta suavizada (`#0F2F4B`, `#41779B`, `#ECEBEB`), logos compactos e responsivos no login e no sistema.
- **Arquitetura Multi-Tenant** completa (`tenants` + `tenant_id` em todas as tabelas, revalidação ao vivo em `sgti_require_auth()` e painel de provisionamento de organizações em `usuarios.php` para Admin Master).
- **Menu lateral retrátil** (desktop recolhível com estado persistido em `localStorage` e drawer responsivo no mobile).

### Corrigido
- Estabilização vertical absoluta da sidebar (`position: fixed`, `height: 100dvh`, `contain: layout style` e persistência de scroll via `sessionStorage`) eliminando saltos durante atualizações de tela.

---

## [2.0.0] — 2026-12-16

### Adicionado
- Modernização empresarial com fontes **TypeScript** (`src/ts/*.ts`), bundle `assets/js/sgti-core.js`, tema clássico `assets/css/enterprise.css` e bibliotecas Bootstrap 5.3.3, DataTables 2.1.8, SweetAlert2 11 e Chart.js 4.4.6.
- Infraestrutura unificada (`includes/bootstrap.php`, `includes/layout.php`) com proteção CSRF, PDO `EMULATE_PREPARES = false`, escape XSS e revisão integral de parametrização em todos os módulos.
- Recriação estruturada do banco de dados `database/sistema_manutencao.sql`.
