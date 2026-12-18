<p align="center">
  <img src="assets/img/teclevel-full.png" alt="Tech Level — Treinamentos e Consultoria Empresarial" width="320">
</p>

<h1 align="center">SGTI — Tech Level</h1>

<p align="center">
  <strong>Sistema Empresarial de Gestão de TI, Patrimônio, Chamados e Comunicação Interna Multi-Tenant</strong>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.x%20Strict%20Types-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8">
  <img src="https://img.shields.io/badge/MySQL-InnoDB%20UTF8MB4-4479A1?style=flat-square&logo=mysql&logoColor=white" alt="MySQL">
  <img src="https://img.shields.io/badge/TypeScript-Core%20Runtime-3178C6?style=flat-square&logo=typescript&logoColor=white" alt="TypeScript">
  <img src="https://img.shields.io/badge/Bootstrap-5.3.3-7952B3?style=flat-square&logo=bootstrap&logoColor=white" alt="Bootstrap 5">
  <img src="https://img.shields.io/badge/Arquitetura-Multi--Tenant-0F2F4B?style=flat-square" alt="Multi-Tenant">
  <a href="LICENSE"><img src="https://img.shields.io/badge/Licen%C3%A7a-Uso%20Gratuito%20(N%C3%A3o%20Comercial)-B45309?style=flat-square" alt="Licença Uso Gratuito Não Comercial"></a>
</p>

---

## Visão Geral

O **SGTI — Tech Level** é uma plataforma corporativa ERP voltada para equipes de Tecnologia da Informação e Administração. Projetado com estética empresarial clássica e paleta suavizada (`#0F2F4B` azul-marinho, `#41779B` azul aço e `#ECEBEB` cinza papel), o sistema centraliza o ciclo completo de **atendimento (Help Desk)**, **gestão patrimonial**, **controle de estoque e CapEx**, **análise ABC de custos** e **comunicação corporativa privada com grupos e histórico auditável**.

Toda a engenharia segue isolamento rigoroso **Multi-Tenant** (`tenant_id` em todas as 17 tabelas), autenticação revalidada em tempo real por requisição e controle de acesso baseado em perfis e permissões granulares por módulo (RBAC).

---

## Principais Módulos

| Área | Módulo | Descrição |
| :--- | :--- | :--- |
| **Painel & Atendimento** | [Visão Geral](index.php) | Dashboard executivo com KPIs, gráficos Chart.js e indicadores operacionais |
| **Painel & Atendimento** | [Chamados](chamados.php) | Abertura, triagem, atendimento técnico, SLA e encerramento de tickets |
| **Painel & Atendimento** | [Chat Interno](chat.php) | Mensagens privadas (DM) e grupos privados, anexos/prints (`Ctrl+V`), reações, respostas, emojis, silenciar e histórico pesquisável/CSV |
| **Suprimentos & Custos** | [CapEx & Materiais](investimentos.php) | Solicitações de investimento, aprovação gerencial e controle de valores |
| **Suprimentos & Custos** | [Estoque](estoque.php) | Controle de entradas, saídas/baixas com rastreabilidade (`historico_baixas`) |
| **Suprimentos & Custos** | [Análise ABC](abc.php) | Curva ABC de custos de manutenção e consumo por equipamento/categoria |
| **Suprimentos & Custos** | [Base de Manutenções](lista.php) | Registro histórico completo de manutenções, peças e laudos |
| **Patrimônio & Ativos** | [Ativos Físicos](ativos_fisicos.php) | Inventário de equipamentos, tombamento, status e termos de responsabilidade ([imprimir_termo.php](imprimir_termo.php)) |
| **Patrimônio & Ativos** | [Mapeamento Patrimonial](mapeamento_patrimonial.php) | Alocação de ativos por setor, unidade e responsável |
| **Administração** | [Configurações](configuracoes.php) | Criação/gestão de grupos de chat, consulta/exportação do histórico de mensagens e perfil/silenciados |
| **Administração** | [Usuários e Acessos](usuarios.php) | Perfis (`admin`, `tecnico`, `gerente`, `usuario`), permissões por módulo e provisionamento Multi-Tenant (Admin Master) |
| **Administração** | [Setores](setores.php) & [Categorias](categorias.php) | Tabelas auxiliares isoladas por organização |

---

## Estrutura do Projeto

```text
manutenção/
├── assets/
│   ├── css/enterprise.css          # Tema corporativo clássico suavizado (claro/escuro + sidebar retrátil)
│   ├── img/                        # Identidade visual Tech Level (logo, header, favicon)
│   └── js/sgti-core.js             # Runtime front-end compilado (CSRF, toasts, DataTables, tema, sidebar)
├── database/
│   └── sistema_manutencao.sql      # Schema completo MySQL (17 tabelas multi-tenant + seed inicial)
├── docs/                           # Documentação técnica e operacional completa
│   ├── 01-ARQUITETURA-E-MULTITENANT.md
│   ├── 02-BANCO-DE-DADOS.md
│   ├── 03-MODULOS-DO-SISTEMA.md
│   ├── 04-SEGURANCA-E-BOAS-PRATICAS.md
│   ├── 05-INSTALACAO-E-DEPLOY-GIT.md
│   └── 06-DIVULGACAO-LINKEDIN.md
├── includes/
│   ├── bootstrap.php               # Sessão segura, CSRF, uploads validados, auth ao vivo e RBAC
│   └── layout.php                  # Head, Sidebar fixa/retrátil, Topbar com tenant/avatar e Footer
├── src/ts/                         # Fontes TypeScript tipadas do núcleo front-end
├── uploads/
│   ├── .htaccess                   # Bloqueio de execução PHP/CGI e listagem de diretório
│   ├── avatars/                    # Fotos de perfil e avatares de grupos (isolados por t{tenant_id}/)
│   └── chat/                       # Imagens e prints anexados no chat (isolados por t{tenant_id}/)
├── chat.php                        # Comunicador corporativo privado (DM + Grupos + Histórico)
├── configuracoes.php               # Central de Configurações (Grupos, Histórico Global, Perfil)
├── db.php                          # Conexão PDO com native prepares e variáveis de ambiente
├── index.php                       # Dashboard executivo
├── login.php / logout.php          # Autenticação com proteção anti-força bruta
├── usuarios.php                    # Gestão de usuários, permissões e organizações (tenants)
├── CHANGELOG.md                    # Histórico de versões
├── CONTRIBUTING.md                 # Padrões de contribuição e commits
└── README.md                       # Este documento
```

---

## Documentação Técnica (`docs/`)

Toda a engenharia do sistema está documentada em detalhes na pasta [`docs/`](docs/):

1. **[Arquitetura e Engenharia Multi-Tenant](docs/01-ARQUITETURA-E-MULTITENANT.md)** — Pilha tecnológica, isolamento de organizações e fluxo de autenticação ao vivo.
2. **[Banco de Dados e Dicionário de Tabelas](docs/02-BANCO-DE-DADOS.md)** — Diagrama ER, descrição das 17 tabelas e índices recomendados.
3. **[Guia dos Módulos do Sistema](docs/03-MODULOS-DO-SISTEMA.md)** — Fluxos operacionais de cada módulo, incluindo Chat v3, Configurações e Histórico CSV.
4. **[Segurança e Boas Práticas](docs/04-SEGURANCA-E-BOAS-PRATICAS.md)** — CSRF, PDO Native Prepares, hardening de uploads, RBAC e prevenção contra IDOR/XSS.
5. **[Instalação, Ambiente e Publicação no Git](docs/05-INSTALACAO-E-DEPLOY-GIT.md)** — Passo a passo para subir o ambiente (XAMPP/Produção) e versionar no GitHub/GitLab.
6. **[Kit de Divulgação Profissional (LinkedIn)](docs/06-DIVULGACAO-LINKEDIN.md)** — Textos prontos e [banner executivo 16:9](assets/img/linkedin-banner-sgti.jpg) para divulgação do projeto.

---

## Instalação Rápida (XAMPP / Local)

1. Copie o projeto para o diretório do servidor web (ex.: `C:\xampp\htdocs\manutenção`).
2. Importe o schema [`database/sistema_manutencao.sql`](database/sistema_manutencao.sql) no MySQL (banco `sistema_manutencao`).
3. Opcionalmente, configure as variáveis de ambiente descritas em [`.env.example`](.env.example) (o padrão local usa `localhost`, banco `sistema_manutencao`, usuário `root` e senha vazia).
4. Acesse no navegador: `http://localhost/manuten%C3%A7%C3%A3o/login.php`.
5. Altere a senha do administrador inicial logo após o primeiro acesso em **Usuários e Acessos**.

---

## Autor

**Luis Carlos Pereira dos Santos Junior**
*Systems Analyst & Full-Stack Programmer | Data Science* — Candeias, Bahia - Brasil

[![GitHub](https://img.shields.io/badge/GitHub-duninhorr-0F2F4B?style=flat-square&logo=github)](https://github.com/duninhorr)

---

## Licença e Direitos Autorais

**Copyright © 2026 Luis Carlos Pereira dos Santos Junior — Tech Level. Todos os direitos reservados.**

Este projeto é disponibilizado sob **Licença de Uso Gratuito Não Comercial** ([LICENSE](LICENSE)):
- **Permitido**: baixar e utilizar gratuitamente para uso pessoal, educacional ou avaliação técnica sem fins lucrativos.
- **Proibido** (sem autorização escrita do titular): **vender, revender, comercializar, oferecer como serviço pago (SaaS), copiar/redistribuir para terceiros** ou remover os créditos e a marca **Tech Level**.
