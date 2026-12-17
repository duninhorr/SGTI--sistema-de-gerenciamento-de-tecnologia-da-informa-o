# 03 — Guia Funcional dos Módulos

## 1. Painel & Atendimento

### Visão Geral (`index.php`)
- Consolida indicadores executivos do tenant logado: chamados abertos/concluídos, custos de manutenção, estoque crítico, solicitações de CapEx e gráficos interativos em **Chart.js**.

### Chamados (`chamados.php`, `update_status.php`)
- Abertura de tickets com setor, local, categoria, prioridade e descrição.
- Fluxo de atendimento técnico com atribuição, atualização de status, registro de solução e filtros operacionais.

### Chat Interno (`chat.php`)
- **Somente canais privados**: não existe canal global; todas as trocas ocorrem entre contatos diretos (**DM**) ou **grupos privados** da mesma organização.
- **Identificação clara**: selo permanente **Setor · Função** exibido ao lado do nome do contato na lista lateral, no cabeçalho da conversa ativa e acima das mensagens em grupos.
- **Interações completas**:
  - Envio de texto, fotos e prints por seletor, **colagem direta (`Ctrl+V`)** ou **arrastar e soltar**, com prévia e visualização em **Lightbox** (zoom + download).
  - Seletor categorizado com 5 abas e +180 emojis, reações rápidas, resposta/citação de mensagens, edição e exclusão com limpeza de anexo.
  - Sinalização visual de presença online/offline, contagem de não lidos, confirmação de leitura (`✓` / `✓✓`), alerta *Chamar atenção* (com cooldown de 40s) e botão **Silenciar**.
- **Histórico da Conversa**:
  - Botão **Histórico** no cabeçalho da conversa com busca por palavra-chave, período (De/Até), filtro por tipo (*Todas*, *Imagens/Prints*, *Alertas*), paginação e **Exportar CSV**.
  - Botão **Carregar mensagens anteriores** para expandir progressivamente a janela da conversa.

---

## 2. Administração & Configurações

### Configurações (`configuracoes.php`)
Centraliza a governança do chat e preferências pessoais em 3 abas:
1. **Grupos de Chat (`?aba=grupos`)**:
   - Criar novos grupos (nome, descrição, avatar e seleção de participantes do mesmo tenant).
   - Listar grupos da organização com contagem de membros, mensagens e última atividade.
   - Gerenciar membros (adicionar/remover, promover/rebaixar `Admin`/`Membro`), editar dados/foto, abrir direto no chat (`chat.php?grupo={id}`) ou excluir grupo.
2. **Histórico de Mensagens (`?aba=historico`)**:
   - Pesquisa consolidada em todas as DMs e grupos autorizados (administradores do tenant também podem auditar os grupos da organização), com filtro por conversa, palavra-chave, datas, imagens/alertas e **Exportar CSV** (até 2.000 registros).
3. **Meu Perfil & Silenciados (`?aba=perfil`)**:
   - Upload/remoção da foto de perfil (refletida na topbar, chat e tabela de usuários) e gestão das conversas silenciadas.

### Usuários e Acessos (`usuarios.php`)
- Cadastro e edição de usuários isolados ao tenant atual, exibição de avatar, atribuição de perfil (`admin`, `tecnico`, `gerente`, `usuario`) e permissões granulares por módulo.
- **Painel Multi-Tenant (exclusivo Admin Master — Tenant #1)**: criação de novas organizações isoladas e suspensão/reativação de tenants.

### Setores (`setores.php`) e Categorias (`categorias.php`)
- Manutenção das tabelas auxiliares utilizadas em chamados, usuários, patrimônio e relatórios.

---

## 3. Suprimentos, Custos & Patrimônio

- **CapEx & Materiais (`investimentos.php`)**: registro e aprovação de investimentos/compras com rastreamento financeiro.
- **Estoque (`estoque.php`)**: controle de saldo, entrada de materiais e registro de baixas vinculadas a setores/destinos.
- **Análise ABC (`abc.php`)**: classificação de itens/manutenções por impacto financeiro acumulado (Curva ABC).
- **Base de Manutenções (`lista.php`, `item.php`, `detalhes.php`, `historico.php`)**: histórico detalhado de intervenções técnicas e custos por ativo.
- **Ativos Físicos (`ativos_fisicos.php`, `imprimir_termo.php`) e Mapeamento Patrimonial (`mapeamento_patrimonial.php`)**: inventário físico, alocação por setor/unidade e geração de termo de responsabilidade pronto para impressão.
