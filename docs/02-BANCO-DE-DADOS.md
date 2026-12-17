# 02 — Banco de Dados e Dicionário de Tabelas

O banco de dados **`sistema_manutencao`** utiliza engine **InnoDB** com collation **`utf8mb4_unicode_ci`** (suporte completo a acentuação e emojis nativos). O script completo de criação encontra-se em [`database/sistema_manutencao.sql`](../database/sistema_manutencao.sql).

---

## 1. Diagrama Entidade-Relacionamento (Visão Multi-Tenant)

```mermaid
erDiagram
    tenants ||--o{ users : "possui"
    tenants ||--o{ setores : "possui"
    tenants ||--o{ chamados : "possui"
    tenants ||--o{ chat_grupos : "possui"
    tenants ||--o{ chat_geral : "possui"
    tenants ||--o{ estoque : "possui"
    tenants ||--o{ ativos_fisicos : "possui"
    tenants ||--o{ investimentos : "possui"
    tenants ||--o{ manutencoes : "possui"

    users ||--o{ chat_grupo_membros : "participa"
    chat_grupos ||--o{ chat_grupo_membros : "contem"
    chat_grupos ||--o{ chat_geral : "agrupa"
    chat_geral ||--o{ chat_reacoes : "recebe"
    users ||--o{ chat_preferencias : "configura"
    estoque ||--o{ historico_baixas : "registra"
```

---

## 2. Catálogo das 17 Tabelas

### Núcleo & Autenticação
| Tabela | Finalidade | Chaves & Índices Principais |
| :--- | :--- | :--- |
| `tenants` | Cadastro das organizações isoladas (`nome`, `slug`, `ativo`) | `PK(id)`, `UNIQUE(slug)` |
| `users` | Contas de acesso, `password_hash`, `role`, `setor_origem`, `local_origem`, `permissoes` (JSON), `avatar_path`, `last_seen` | `PK(id)`, `UNIQUE(username)`, `IDX(tenant_id, username)` |
| `setores` | Setores corporativos por organização | `PK(id)`, `UNIQUE(tenant_id, nome)` |
| `categorias_servicos` | Categorias de atendimento e serviços | `PK(id)`, `UNIQUE(tenant_id, nome)` |

### Atendimento & Operação de TI
| Tabela | Finalidade | Chaves & Índices Principais |
| :--- | :--- | :--- |
| `chamados` | Tickets de suporte com solicitante, técnico, prioridade, status, setor e histórico de resolução | `PK(id)`, `IDX(tenant_id, status)`, `IDX(tenant_id, usuario_id)` |
| `manutencoes` | Base histórica de manutenções, equipamentos, custos, fornecedores e observações | `PK(id)`, `IDX(tenant_id, data_manutencao)` |
| `equipamentos_catalogo` | Catálogo padronizado de tipos/modelos de equipamentos | `PK(id)`, `UNIQUE(tenant_id, nome)` |

### Comunicação Interna (Chat Privado v3)
| Tabela | Finalidade | Chaves & Índices Principais |
| :--- | :--- | :--- |
| `chat_geral` | Mensagens privadas (DM quando `grupo_id IS NULL`) e de grupo (`grupo_id > 0`), suportando anexos (`anexo_path`, `anexo_nome`, `anexo_mime`), citações (`reply_to_id`), tipos (`texto`, `alerta`, `sistema`), edição e leitura | `PK(id)`, `IDX(tenant_id, destinatario_id, lido)`, `IDX(tenant_id, grupo_id, id)` |
| `chat_grupos` | Definição dos grupos privados (`nome`, `descricao`, `avatar_path`, `criado_por`, `created_at`) | `PK(id)`, `IDX(tenant_id)` |
| `chat_grupo_membros` | Participação em grupos, papel (`admin` / `membro`) e ponteiro de leitura (`ultimo_lido_id`) | `PK(id)`, `UNIQUE(tenant_id, grupo_id, usuario_id)` |
| `chat_preferencias` | Preferência de silenciamento (`silenciado`) por usuário e alvo (`dm` ou `grupo`) | `PK(id)`, `UNIQUE(tenant_id, usuario_id, tipo_alvo, alvo_id)` |
| `chat_reacoes` | Reações com emoji vinculadas a mensagens | `PK(id)`, `UNIQUE(tenant_id, mensagem_id, usuario_id, emoji)` |

### Suprimentos, Custos & Patrimônio
| Tabela | Finalidade | Chaves & Índices Principais |
| :--- | :--- | :--- |
| `estoque` | Itens de estoque, quantidade atual, valor unitário e tipo | `PK(id)`, `IDX(tenant_id)` |
| `historico_baixas` | Auditoria de saídas/baixas de materiais do estoque com destino e responsável | `PK(id)`, `IDX(tenant_id, estoque_id)` |
| `investimentos` | Solicitações de CapEx/materiais, justificativa, status de aprovação e valor investido | `PK(id)`, `IDX(tenant_id, status)` |
| `ativos_fisicos` | Inventário de equipamentos, número de série/patrimônio, status e usuário alocado | `PK(id)`, `IDX(tenant_id, status)` |
| `mapeamento_patrimonial` | Distribuição patrimonial por setor, unidade e centro de custo | `PK(id)`, `IDX(tenant_id)` |

---

## 3. Boas Práticas de Migração

- Sempre mantenha [`database/sistema_manutencao.sql`](../database/sistema_manutencao.sql) sincronizado com alterações estruturais aplicadas em banco.
- Toda nova tabela de negócio deve incluir `tenant_id INT NOT NULL DEFAULT 1` e índice composto iniciando por `tenant_id`.
- Utilize `CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` para preservar emojis no chat e caracteres especiais.
