-- ============================================================================
-- Schema inicial do Servidor de Licenças — WP AI Publisher (Post Fácil I.A.)
-- Importe este arquivo em um banco de dados MySQL vazio (ou deixe o
-- instalador web em /install/index.php executá-lo automaticamente).
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `licenses` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `license_key` VARCHAR(255) UNIQUE NOT NULL,
    `client_email` VARCHAR(255) NOT NULL,
    `status` VARCHAR(50) NOT NULL DEFAULT 'ACTIVE',
    `duration_days` INT NULL DEFAULT NULL,
    `expires_at` DATETIME NULL DEFAULT NULL,
    `gateway` VARCHAR(50) NOT NULL DEFAULT 'mercadopago',
    `gateway_reference_id` VARCHAR(150) DEFAULT NULL,
    `asaas_customer_id` VARCHAR(100) DEFAULT NULL,
    `asaas_subscription_id` VARCHAR(100) DEFAULT NULL,
    `last_credited_ref` VARCHAR(150) DEFAULT NULL,
    `last_emailed_ref` VARCHAR(150) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `activations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `license_id` INT NOT NULL,
    `domain` VARCHAR(255) NOT NULL,
    `activated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_license_domain` (`license_id`, `domain`),
    FOREIGN KEY (`license_id`) REFERENCES `licenses`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
    `key_name` VARCHAR(255) PRIMARY KEY,
    `key_value` TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `plans` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL,
    `price` DECIMAL(10,2) NOT NULL,
    `duration_days` INT NOT NULL DEFAULT 30,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Planos padrão (inseridos apenas se a tabela plans estiver vazia)
INSERT INTO `plans` (`name`, `price`, `duration_days`)
SELECT `d`.`name`, `d`.`price`, `d`.`duration_days`
FROM (
    SELECT 'Plano Mensal - Starter' AS `name`, 49.90 AS `price`, 30 AS `duration_days`
    UNION ALL
    SELECT 'Plano Trimestral - Pro', 129.90, 90
    UNION ALL
    SELECT 'Plano Anual - Agência', 399.00, 365
) AS `d`
WHERE NOT EXISTS (SELECT 1 FROM `plans` LIMIT 1);

-- Configurações iniciais padrão
INSERT IGNORE INTO `settings` (`key_name`, `key_value`) VALUES
('active_gateway', 'mercadopago'),
('mercadopago_public_key', ''),
('mercadopago_access_token', ''),
('mercadopago_webhook_secret', ''),
('smtp_host', ''),
('smtp_port', '465'),
('smtp_encryption', 'ssl'),
('smtp_user', ''),
('smtp_pass', ''),
('smtp_from_name', 'Post Fácil I.A.');
