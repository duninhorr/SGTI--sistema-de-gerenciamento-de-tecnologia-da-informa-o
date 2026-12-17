-- ============================================================================
-- SGTI Tech Level - Schema Completo Multi-Tenant (sistema_manutencao)
-- Charset: utf8mb4 / Engine: InnoDB
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `sistema_manutencao`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `sistema_manutencao`;

-- 0. Organizações / Tenants (Isolamento Multi-Tenant)
CREATE TABLE IF NOT EXISTS `tenants` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `nome` VARCHAR(120) NOT NULL,
    `slug` VARCHAR(80) NOT NULL UNIQUE,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `tenants` (`id`, `nome`, `slug`, `ativo`)
VALUES (1, 'Tech Level', 'tech-level', 1);

-- 1. Usuários e Permissões
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `username` VARCHAR(100) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` VARCHAR(30) NOT NULL DEFAULT 'usuario',
    `setor_origem` VARCHAR(100) DEFAULT 'Geral',
    `local_origem` VARCHAR(100) DEFAULT 'Matriz',
    `permissoes` TEXT DEFAULT NULL,
    `avatar_path` VARCHAR(255) DEFAULT NULL,
    `last_seen` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_users_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Setores Organizacionais (únicos por tenant)
CREATE TABLE IF NOT EXISTS `setores` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `nome` VARCHAR(100) NOT NULL,
    UNIQUE KEY `uk_setores_tenant_nome` (`tenant_id`, `nome`),
    INDEX `idx_setores_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Categorias e Subcategorias de Chamados
CREATE TABLE IF NOT EXISTS `categorias_chamados` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `nome` VARCHAR(100) NOT NULL,
    `pai_id` INT DEFAULT NULL,
    INDEX `idx_categorias_tenant` (`tenant_id`),
    INDEX `idx_categorias_pai` (`pai_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Repositório de Manutenções
CREATE TABLE IF NOT EXISTS `manutencoes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `setor` VARCHAR(100) NOT NULL DEFAULT '',
    `local_nome` VARCHAR(120) DEFAULT '',
    `tipo_manutencao` VARCHAR(100) DEFAULT '',
    `data_manutencao` DATE DEFAULT NULL,
    `quantidade` INT NOT NULL DEFAULT 1,
    `tipo_maquina` VARCHAR(100) DEFAULT '',
    `estado_maquina` VARCHAR(100) DEFAULT '',
    `material_trocado` VARCHAR(150) DEFAULT '',
    `velocidade_aparelho` VARCHAR(100) DEFAULT '',
    `valor_material` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `material_reposicao` VARCHAR(150) DEFAULT '',
    `total_valor` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `tecnico_responsavel` VARCHAR(100) DEFAULT '',
    `proxima_manutencao` DATE DEFAULT NULL,
    INDEX `idx_manut_tenant_data` (`tenant_id`, `data_manutencao`),
    INDEX `idx_manut_tenant_setor` (`tenant_id`, `setor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Central de Chamados
CREATE TABLE IF NOT EXISTS `chamados` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `usuario_id` INT NOT NULL,
    `usuario_nome` VARCHAR(100) NOT NULL,
    `setor` VARCHAR(100) DEFAULT 'Geral',
    `local_nome` VARCHAR(100) DEFAULT 'Matriz',
    `categoria` VARCHAR(100) NOT NULL,
    `subcategoria` VARCHAR(100) DEFAULT 'Geral',
    `descricao` TEXT NOT NULL,
    `prioridade` VARCHAR(30) NOT NULL DEFAULT 'Média',
    `status` VARCHAR(60) NOT NULL DEFAULT 'Não Iniciado',
    `tecnico_atribuido` VARCHAR(100) DEFAULT NULL,
    `data_abertura` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_chamados_tenant` (`tenant_id`),
    INDEX `idx_chamados_tenant_user` (`tenant_id`, `usuario_id`),
    INDEX `idx_chamados_tenant_setor` (`tenant_id`, `setor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Interações / Chat dos Chamados
CREATE TABLE IF NOT EXISTS `chamados_interacoes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `chamado_id` INT NOT NULL,
    `usuario_nome` VARCHAR(100) NOT NULL,
    `tipo` VARCHAR(20) NOT NULL DEFAULT 'mensagem',
    `texto` TEXT NOT NULL,
    `data_registro` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_interacoes_tenant_chamado` (`tenant_id`, `chamado_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Comunicador Interno (Mensagens Diretas e Grupos por Tenant)
CREATE TABLE IF NOT EXISTS `chat_geral` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `usuario_id` INT NOT NULL,
    `usuario_nome` VARCHAR(100) NOT NULL,
    `destinatario_id` INT DEFAULT NULL,
    `grupo_id` INT DEFAULT NULL,
    `mensagem` TEXT NOT NULL,
    `anexo_path` VARCHAR(255) DEFAULT NULL,
    `anexo_nome` VARCHAR(180) DEFAULT NULL,
    `anexo_mime` VARCHAR(80) DEFAULT NULL,
    `reply_to_id` INT DEFAULT NULL,
    `tipo` VARCHAR(20) NOT NULL DEFAULT 'texto',
    `lido` TINYINT(1) NOT NULL DEFAULT 0,
    `editado` TINYINT(1) NOT NULL DEFAULT 0,
    `data_envio` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_chat_tenant_users` (`tenant_id`, `usuario_id`, `destinatario_id`),
    INDEX `idx_chat_tenant_grupo` (`tenant_id`, `grupo_id`, `id`),
    INDEX `idx_chat_tenant_data` (`tenant_id`, `data_envio`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.1 Grupos de Chat Multi-Tenant
CREATE TABLE IF NOT EXISTS `chat_grupos` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `nome` VARCHAR(100) NOT NULL,
    `descricao` VARCHAR(255) DEFAULT NULL,
    `avatar_path` VARCHAR(255) DEFAULT NULL,
    `criado_por` INT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_chat_grupos_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.2 Membros de Grupos de Chat
CREATE TABLE IF NOT EXISTS `chat_grupo_membros` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `grupo_id` INT NOT NULL,
    `usuario_id` INT NOT NULL,
    `papel` ENUM('admin', 'membro') NOT NULL DEFAULT 'membro',
    `ultimo_lido_id` INT NOT NULL DEFAULT 0,
    `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_grupo_membro` (`tenant_id`, `grupo_id`, `usuario_id`),
    INDEX `idx_membros_user` (`tenant_id`, `usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.3 Preferências de Silenciamento por Conversa / Grupo
CREATE TABLE IF NOT EXISTS `chat_preferencias` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `usuario_id` INT NOT NULL,
    `tipo_alvo` ENUM('dm', 'grupo') NOT NULL,
    `alvo_id` INT NOT NULL,
    `silenciado` TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY `uk_chat_pref` (`tenant_id`, `usuario_id`, `tipo_alvo`, `alvo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7.4 Reações Emoji nas Mensagens
CREATE TABLE IF NOT EXISTS `chat_reacoes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `mensagem_id` INT NOT NULL,
    `usuario_id` INT NOT NULL,
    `usuario_nome` VARCHAR(100) NOT NULL,
    `emoji` VARCHAR(16) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_chat_reacao` (`tenant_id`, `mensagem_id`, `usuario_id`, `emoji`),
    INDEX `idx_reacoes_msg` (`tenant_id`, `mensagem_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Estoque Ativo
CREATE TABLE IF NOT EXISTS `estoque` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `nome` VARCHAR(150) NOT NULL,
    `quantidade` INT NOT NULL DEFAULT 0,
    `valor_unitario` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `tipo` VARCHAR(60) NOT NULL DEFAULT 'Consumo',
    `data_entrada` DATE DEFAULT NULL,
    INDEX `idx_estoque_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Histórico de Baixas de Estoque
CREATE TABLE IF NOT EXISTS `historico_baixas` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `estoque_id` INT NOT NULL,
    `material_nome` VARCHAR(150) NOT NULL,
    `quantidade` INT NOT NULL,
    `destino` VARCHAR(150) NOT NULL,
    `usuario_name` VARCHAR(100) NOT NULL,
    `data_baixa` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_baixas_tenant_estoque` (`tenant_id`, `estoque_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. CapEx & Solicitações de Investimentos / Materiais
CREATE TABLE IF NOT EXISTS `investimentos` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `usuario_id` INT NOT NULL,
    `usuario_nome` VARCHAR(100) NOT NULL,
    `setor` VARCHAR(100) NOT NULL,
    `local_nome` VARCHAR(120) NOT NULL,
    `material` VARCHAR(180) NOT NULL,
    `quantidade` INT NOT NULL DEFAULT 1,
    `motivo` TEXT NOT NULL,
    `status` VARCHAR(40) NOT NULL DEFAULT 'Pendente',
    `valor_investido` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `nota_observacao` TEXT DEFAULT NULL,
    `data_solicitacao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `data_conclusao` DATETIME DEFAULT NULL,
    INDEX `idx_inv_tenant_setor` (`tenant_id`, `setor`),
    INDEX `idx_inv_tenant_status` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Catálogo de Equipamentos (por tenant)
CREATE TABLE IF NOT EXISTS `equipamentos_catalogo` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `nome` VARCHAR(100) NOT NULL,
    UNIQUE KEY `uk_equip_tenant_nome` (`tenant_id`, `nome`),
    INDEX `idx_equip_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Movimentações / Empréstimos de Ativos Físicos
CREATE TABLE IF NOT EXISTS `ativos_movimentacoes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `liberado_por` VARCHAR(100) NOT NULL,
    `disponibilizado_para` VARCHAR(100) NOT NULL,
    `equipamentos` JSON NOT NULL,
    `observacoes` TEXT DEFAULT NULL,
    `data_saida` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `data_devolucao` DATETIME DEFAULT NULL,
    `devolvido_por` VARCHAR(100) DEFAULT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'Ativo',
    INDEX `idx_ativos_tenant_status` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. Mapeamento Patrimonial (TAG única por tenant)
CREATE TABLE IF NOT EXISTS `patrimonio_itens` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT NOT NULL DEFAULT 1,
    `nome` VARCHAR(150) NOT NULL,
    `categoria` ENUM('Computador', 'Monitor', 'Impressora', 'Rede', 'Software', 'Licença', 'Telefone', 'Rack', 'Outro') NOT NULL DEFAULT 'Computador',
    `patrimonio_tag` VARCHAR(100) NOT NULL,
    `numero_serie` VARCHAR(100) DEFAULT NULL,
    `fabricante` VARCHAR(100) DEFAULT 'Genérico',
    `modelo` VARCHAR(100) DEFAULT NULL,
    `setor` VARCHAR(100) DEFAULT 'TI',
    `status` ENUM('Em Uso', 'Disponivel', 'Manutencao', 'Descartado') NOT NULL DEFAULT 'Em Uso',
    `valor_estimado` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `data_aquisicao` DATE DEFAULT NULL,
    `data_cadastro` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_pat_tenant_tag` (`tenant_id`, `patrimonio_tag`),
    INDEX `idx_pat_tenant_cat` (`tenant_id`, `categoria`),
    INDEX `idx_pat_tenant_setor` (`tenant_id`, `setor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dados iniciais padrão (Tenant 1: Tech Level)
INSERT IGNORE INTO `setores` (`tenant_id`, `nome`) VALUES
    (1, 'TI'),
    (1, 'Administrativo'),
    (1, 'Financeiro'),
    (1, 'Recursos Humanos'),
    (1, 'Operacional'),
    (1, 'Recepção');

INSERT IGNORE INTO `equipamentos_catalogo` (`tenant_id`, `nome`) VALUES
    (1, 'Notebook'),
    (1, 'Carregador do Notebook'),
    (1, 'Mouse'),
    (1, 'Mouse Pad'),
    (1, 'Roteador'),
    (1, 'Fonte'),
    (1, 'Cabo de Internet'),
    (1, 'Zebra'),
    (1, 'Estabilizador'),
    (1, 'Extensão'),
    (1, 'Outros Cabos');
