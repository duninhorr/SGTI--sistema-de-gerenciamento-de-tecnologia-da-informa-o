# Guia de Contribuição — SGTI Tech Level

Este guia estabelece os padrões técnicos, de versionamento e de segurança para qualquer evolução do repositório.

---

## 1. Padrão de Branches

| Prefixo | Uso | Exemplo |
| :--- | :--- | :--- |
| `main` | Código estável pronto para produção | `main` |
| `feat/` | Nova funcionalidade | `feat/chat-export-csv` |
| `fix/` | Correção de bug | `fix/sidebar-scroll-jump` |
| `docs/` | Documentação e guias | `docs/arquitetura-multitenant` |
| `refactor/` | Refatoração sem mudança de comportamento | `refactor/chat-queries` |
| `security/` | Endurecimento de segurança / RBAC | `security/upload-mime-check` |

---

## 2. Padrão de Commits (Conventional Commits)

Escreva mensagens claras, objetivas e no imperativo em português ou inglês consistente:

```text
feat(chat): adicionar histórico pesquisável e exportação CSV
fix(configuracoes): corrigir coluna created_at na listagem de grupos
docs(repo): criar documentação técnica completa em docs/
security(uploads): bloquear execução PHP via .htaccess
```

---

## 3. Regras Obrigatórias de Engenharia

Antes de abrir um Pull Request ou realizar merge em `main`, verifique obrigatoriamente:

1. **Multi-Tenant estrito**: toda consulta `SELECT`, `UPDATE` ou `DELETE` em tabelas de negócio **deve** filtrar por `tenant_id = ?` (ou validar pertencimento ao tenant do usuário logado).
2. **PDO Native Prepares (`EMULATE_PREPARES = false`)**:
   - Nunca interpole variáveis diretamente em SQL.
   - Nunca reutilize o mesmo placeholder nomeado (ex.: `:me`) duas vezes na mesma query — use `:me1`, `:me2` ou placeholders posicionais `?`.
3. **Proteção CSRF**: toda rota `POST` (formulário ou AJAX) deve chamar `sgti_verify_csrf()`.
4. **Saída HTML segura (XSS)**: toda string dinâmica impressa no HTML deve passar por `sgti_e()` (no PHP) ou `SGTI.escapeHtml()` / `textContent` (no JS).
5. **Uploads seguros**: utilize exclusivamente `sgti_save_image_upload()` para imagens, sempre particionadas por `t{tenant_id}`.
6. **Validação de sintaxe**: rode `php -l` em todos os arquivos PHP alterados antes do commit.
7. **Sem segredos no Git**: nunca versione senhas de produção, arquivos `.env`, dumps com dados reais de clientes ou arquivos da pasta `uploads/chat/t*/` e `uploads/avatars/t*/`.
