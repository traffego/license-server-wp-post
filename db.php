<?php
/**
 * Conexão com o Banco de Dados MySQL e inicialização das tabelas.
 */

require_once __DIR__ . '/config.php';

try {
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    // Conectar diretamente ao banco para evitar erro de privilégios de "CREATE DATABASE" em hospedagem compartilhada
    try {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $pdo = new PDO( $dsn, DB_USER, DB_PASS, $options );
    } catch ( PDOException $e ) {
        // Código de erro 1049 indica banco inexistente. Tenta criar se for ambiente local
        if ( $e->getCode() === 1049 || strpos( $e->getMessage(), 'Unknown database' ) !== false ) {
            $dsn_temp = "mysql:host=" . DB_HOST . ";charset=utf8mb4";
            $pdo_temp = new PDO( $dsn_temp, DB_USER, DB_PASS, $options );
            $db_name_safe = preg_replace( '/[^a-zA-Z0-9_]/', '', DB_NAME );
            $pdo_temp->exec( "CREATE DATABASE IF NOT EXISTS `{$db_name_safe}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" );
            
            // Tenta conectar novamente ao banco recém-criado
            $pdo = new PDO( "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS, $options );
        } else {
            throw $e;
        }
    }
    
    // 2. Criar tabela 'licenses' se não existir
    $pdo->exec( "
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
        ) ENGINE=InnoDB;
    " );

    // Migração segura para tabelas já existentes
    try {
        $pdo->exec( "ALTER TABLE `licenses` ADD COLUMN `duration_days` INT NULL DEFAULT NULL;" );
    } catch ( Exception $e ) {}
    try {
        $pdo->exec( "ALTER TABLE `licenses` ADD COLUMN `expires_at` DATETIME NULL DEFAULT NULL;" );
    } catch ( Exception $e ) {}
    try {
        $pdo->exec( "ALTER TABLE `licenses` ADD COLUMN `gateway` VARCHAR(50) NOT NULL DEFAULT 'mercadopago' AFTER `status`;" );
    } catch ( Exception $e ) {}
    try {
        $pdo->exec( "ALTER TABLE `licenses` ADD COLUMN `gateway_reference_id` VARCHAR(150) DEFAULT NULL AFTER `gateway`;" );
    } catch ( Exception $e ) {}
    try {
        $pdo->exec( "ALTER TABLE `licenses` ADD COLUMN `last_credited_ref` VARCHAR(150) DEFAULT NULL;" );
    } catch ( Exception $e ) {}
    try {
        $pdo->exec( "ALTER TABLE `licenses` ADD COLUMN `last_emailed_ref` VARCHAR(150) DEFAULT NULL;" );
    } catch ( Exception $e ) {}
    
    // 3. Criar tabela 'activations' se não existir
    $pdo->exec( "
        CREATE TABLE IF NOT EXISTS `activations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `license_id` INT NOT NULL,
            `domain` VARCHAR(255) NOT NULL,
            `activated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `unique_license_domain` (`license_id`, `domain`),
            FOREIGN KEY (`license_id`) REFERENCES `licenses`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB;
    " );

    // 4. Criar tabela 'settings' se não existir
    $pdo->exec( "
        CREATE TABLE IF NOT EXISTS `settings` (
            `key_name` VARCHAR(255) PRIMARY KEY,
            `key_value` TEXT
        ) ENGINE=InnoDB;
    " );

    // 5. Criar tabela 'plans' se não existir
    $pdo->exec( "
        CREATE TABLE IF NOT EXISTS `plans` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(255) NOT NULL,
            `price` DECIMAL(10,2) NOT NULL,
            `duration_days` INT NOT NULL DEFAULT 30,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB;
    " );

    // Inicializar os 3 planos oficiais se tabela vazia
    $check_plans = $pdo->query( "SELECT COUNT(*) FROM plans" )->fetchColumn();
    if ( (int) $check_plans === 0 ) {
        $pdo->exec( "
            INSERT INTO plans (name, price, duration_days) VALUES 
            ('Plano Mensal - Starter', 49.90, 30),
            ('Plano Trimestral - Pro', 129.90, 90),
            ('Plano Anual - Agência', 399.00, 365);
        " );
    }

    // Inicializar configurações padrões se vazias
    $defaults = [
        'active_gateway'             => 'mercadopago',
        'mercadopago_public_key'     => '',
        'mercadopago_access_token'   => '',
        'mercadopago_webhook_secret' => '',
        'smtp_host'                  => '',
        'smtp_port'                  => '465',
        'smtp_encryption'            => 'ssl',
        'smtp_user'                  => '',
        'smtp_pass'                  => '',
        'smtp_from_name'             => 'Post Fácil I.A.',
    ];
    foreach ( $defaults as $key => $val ) {
        $stmt = $pdo->prepare( "INSERT IGNORE INTO settings (key_name, key_value) VALUES (?, ?)" );
        $stmt->execute( [ $key, $val ] );
    }
    $pdo->exec( "UPDATE settings SET key_value = 'mercadopago' WHERE key_name = 'active_gateway' AND key_value != 'mercadopago'" );

} catch ( PDOException $e ) {
    http_response_code( 500 );
    exit( 'Falha de conexão com o banco de dados MySQL: ' . htmlspecialchars( $e->getMessage() ) );
}

/**
 * Retorna a instância ativa do PDO.
 */
function get_db_connection(): PDO {
    global $pdo;
    return $pdo;
}

/**
 * Retorna uma configuração do banco MySQL.
 */
function get_setting( string $key, string $default = '' ): string {
    try {
        $db = get_db_connection();
        $stmt = $db->prepare( "SELECT key_value FROM settings WHERE key_name = ? LIMIT 1" );
        $stmt->execute( [ $key ] );
        $row = $stmt->fetch();
        return $row ? (string) $row['key_value'] : $default;
    } catch ( Exception $e ) {
        return $default;
    }
}

/**
 * Atualiza ou insere uma configuração no banco.
 */
function set_setting( string $key, string $value ): void {
    try {
        $db = get_db_connection();
        $stmt = $db->prepare( "INSERT INTO settings (key_name, key_value) VALUES (?, ?) 
                               ON DUPLICATE KEY UPDATE key_value = ?" );
        $stmt->execute( [ $key, $value, $value ] );
    } catch ( Exception $e ) {
        // Ignorar ou logar
    }
}

/**
 * Localiza uma licença no banco de forma insensível a traços, espaços e maiúsculas/minúsculas.
 */
function find_license_by_key( PDO $db, string $license_key ): ?array {
    $clean_key = preg_replace( '/[^A-Za-z0-9]/', '', $license_key );
    $stmt = $db->prepare( "SELECT * FROM licenses WHERE UPPER(REPLACE(REPLACE(TRIM(license_key), '-', ''), ' ', '')) = UPPER(?) LIMIT 1" );
    $stmt->execute( [ $clean_key ] );
    $license = $stmt->fetch();

    if ( ! $license ) {
        $stmt = $db->prepare( "SELECT * FROM licenses WHERE UPPER(TRIM(license_key)) = UPPER(TRIM(?)) LIMIT 1" );
        $stmt->execute( [ $license_key ] );
        $license = $stmt->fetch();
    }

    return $license ?: null;
}

/**
 * Verifica se a licença possui data de expiração definida e vencida.
 */
function is_license_expired( array $license ): bool {
    if ( empty( $license['expires_at'] ) ) {
        return false;
    }
    $ts = strtotime( (string) $license['expires_at'] );
    return $ts !== false && $ts < time();
}

/**
 * Calcula a nova data de expiração para uma licença com base na duração em dias.
 */
function compute_next_expires_at( ?string $current_expires_at, int $duration_days, ?string $base_datetime = null ): string {
    $days = max( 1, $duration_days );
    if ( ! empty( $base_datetime ) ) {
        $base_ts = strtotime( $base_datetime );
        if ( $base_ts === false ) {
            $base_ts = time();
        }
        $candidate = strtotime( "+{$days} days", $base_ts );
        $cur_ts    = ! empty( $current_expires_at ) ? strtotime( $current_expires_at ) : false;
        if ( $cur_ts !== false && $cur_ts > $candidate ) {
            return date( 'Y-m-d H:i:s', $cur_ts );
        }
        return date( 'Y-m-d H:i:s', $candidate );
    }

    $now    = time();
    $cur_ts = ! empty( $current_expires_at ) ? strtotime( $current_expires_at ) : false;
    $anchor = ( $cur_ts !== false && $cur_ts > $now ) ? $cur_ts : $now;
    return date( 'Y-m-d H:i:s', strtotime( "+{$days} days", $anchor ) );
}

/**
 * Ativa a licença no banco e atualiza expires_at de forma idempotente pelo credit_ref.
 */
function activate_license_record( PDO $db, array &$license, string $credit_ref = '', ?int $override_days = null, ?string $base_datetime = null ): void {
    $days          = $override_days ?? (int) ( $license['duration_days'] ?? 0 );
    $new_expires   = $license['expires_at'] ?? null;
    $last_credited = $license['last_credited_ref'] ?? '';

    if ( $days > 0 ) {
        if ( empty( $credit_ref ) || $last_credited !== $credit_ref ) {
            $new_expires   = compute_next_expires_at( $license['expires_at'] ?? null, $days, $base_datetime );
            $last_credited = $credit_ref ?: $last_credited;
        }
    }

    $stmt = $db->prepare( "UPDATE licenses SET status = 'ACTIVE', expires_at = ?, last_credited_ref = ? WHERE id = ?" );
    $stmt->execute( [ $new_expires, $last_credited ?: null, $license['id'] ] );

    $license['status']            = 'ACTIVE';
    $license['expires_at']        = $new_expires;
    $license['last_credited_ref'] = $last_credited ?: null;
}

/**
 * Sincroniza status pendente com o gateway quando aplicável e valida expiração.
 */
function sync_and_validate_license( PDO $db, array &$license ): void {
    $gw  = $license['gateway'] ?? '';
    $ref = $license['gateway_reference_id'] ?? '';
    $sub = $license['asaas_subscription_id'] ?? '';

    // 1. Se pendente/suspensa, tentar confirmar em tempo real no Mercado Pago
    if ( $license['status'] !== 'ACTIVE' ) {
        if ( $gw === 'mercadopago' || str_starts_with( (string) $sub, 'MP-' ) ) {
            if ( file_exists( __DIR__ . '/mercadopago.php' ) ) {
                require_once __DIR__ . '/mercadopago.php';
                $is_sub = str_starts_with( (string) $sub, 'MP-SUB-' );
                $mp_id  = preg_replace( '/^MP-(PAY|SUB)-/', '', (string) ( $ref ?: $sub ) );
                if ( ! empty( $mp_id ) ) {
                    if ( $is_sub ) {
                        $mp_sub = MercadoPagoClient::get_preapproval( $mp_id );
                        if ( $mp_sub['success'] && ( $mp_sub['status'] ?? '' ) === 'authorized' ) {
                            $base_dt = $mp_sub['date_created'] ?? null;
                            activate_license_record( $db, $license, 'MP-SUB-' . $mp_id, null, $base_dt );
                        }
                    } else {
                        if ( MercadoPagoClient::check_payment_status( $mp_id ) === 'PAID' ) {
                            activate_license_record( $db, $license, 'MP-PAY-' . $mp_id );
                        }
                    }
                }
            }
        }
    }

    // 2. Se ativa, verificar se venceu (para planos com expires_at)
    if ( $license['status'] === 'ACTIVE' && is_license_expired( $license ) ) {
        // Se for assinatura recorrente do Mercado Pago, consultar se já houve próximo ciclo ativo
        if ( ( $gw === 'mercadopago' || str_starts_with( (string) $sub, 'MP-SUB-' ) ) && str_starts_with( (string) $sub, 'MP-SUB-' ) ) {
            if ( file_exists( __DIR__ . '/mercadopago.php' ) ) {
                require_once __DIR__ . '/mercadopago.php';
                $mp_id  = preg_replace( '/^MP-SUB-/', '', (string) ( $ref ?: $sub ) );
                $mp_sub = MercadoPagoClient::get_preapproval( $mp_id );
                if ( $mp_sub['success'] ) {
                    $st = $mp_sub['status'] ?? '';
                    if ( $st === 'authorized' && ! empty( $mp_sub['next_payment_date'] ) ) {
                        $next_ts = strtotime( (string) $mp_sub['next_payment_date'] );
                        if ( $next_ts !== false && $next_ts > time() ) {
                            $grace_expires = date( 'Y-m-d H:i:s', $next_ts + 86400 );
                            $db->prepare( "UPDATE licenses SET expires_at = ? WHERE id = ?" )->execute( [ $grace_expires, $license['id'] ] );
                            $license['expires_at'] = $grace_expires;
                            return;
                        }
                    } elseif ( $st === 'paused' ) {
                        $db->prepare( "UPDATE licenses SET status = 'SUSPENDED' WHERE id = ?" )->execute( [ $license['id'] ] );
                        $license['status'] = 'SUSPENDED';
                        return;
                    }
                }
            }
        }

        $db->prepare( "UPDATE licenses SET status = 'EXPIRED' WHERE id = ?" )->execute( [ $license['id'] ] );
        $license['status'] = 'EXPIRED';
    }
}

/**
 * Retorna a chave secreta usada para assinar links de pedido (?order=...).
 */
function wpaip_order_secret(): string {
    if ( defined( 'JWT_SECRET' ) && JWT_SECRET !== '' ) {
        return (string) JWT_SECRET;
    }
    return hash( 'sha256', ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . ( defined( 'DB_PASS' ) ? DB_PASS : '' ) );
}

/**
 * Retorna o identificador canônico de pedido de um registro em licenses.
 */
function wpaip_license_order_ref( array $license ): string {
    $sub = trim( (string) ( $license['asaas_subscription_id'] ?? '' ) );
    if ( str_starts_with( $sub, 'MP-PAY-' ) || str_starts_with( $sub, 'MP-SUB-' ) ) {
        return $sub;
    }
    $gw_ref = trim( (string) ( $license['gateway_reference_id'] ?? '' ) );
    if ( $gw_ref !== '' ) {
        return 'MP-PAY-' . $gw_ref;
    }
    $id = (int) ( $license['id'] ?? 0 );
    return $id > 0 ? ( 'LIC-' . $id ) : '';
}

/**
 * Gera um token HMAC não sequencial para o link do pedido (?order=...).
 */
function wpaip_make_order_token( string $order_ref ): string {
    $payload = rtrim( strtr( base64_encode( $order_ref ), '+/', '-_' ), '=' );
    $sig     = hash_hmac( 'sha256', $payload, wpaip_order_secret() );
    return $payload . '.' . $sig;
}

/**
 * Valida e decodifica o token HMAC do parâmetro ?order=... retornando a referência original.
 */
function wpaip_verify_order_token( string $token ): ?string {
    $parts = explode( '.', $token, 2 );
    if ( count( $parts ) !== 2 ) {
        return null;
    }
    [ $payload, $sig ] = $parts;
    if ( $payload === '' || $sig === '' ) {
        return null;
    }
    $expected = hash_hmac( 'sha256', $payload, wpaip_order_secret() );
    if ( ! hash_equals( $expected, $sig ) ) {
        return null;
    }
    $pad = ( 4 - ( strlen( $payload ) % 4 ) ) % 4;
    $raw = base64_decode( strtr( $payload, '-_', '+/' ) . str_repeat( '=', $pad ), true );
    if ( $raw === false || $raw === '' ) {
        return null;
    }
    return $raw;
}

/**
 * Mascara um e-mail para exibição parcial (ex.: li***@empresa.com.br).
 */
function wpaip_mask_email( string $email ): string {
    $parts = explode( '@', trim( $email ), 2 );
    if ( count( $parts ) !== 2 ) {
        return '***';
    }
    [ $local, $domain ] = $parts;
    $visible = mb_substr( $local, 0, min( 2, mb_strlen( $local ) ) );
    return $visible . '***@' . $domain;
}

/**
 * Retorna a URL base pública da raiz do servidor de licenças (removendo /api ou /install).
 */
function wpaip_server_base_url(): string {
    $is_https = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' )
        || ( ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https' );
    $scheme   = $is_https ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir      = rtrim( dirname( $_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? '' ), '/\\' );

    foreach ( [ '/api', '/install', '/lp' ] as $sub ) {
        if ( str_ends_with( $dir, $sub ) ) {
            $dir = substr( $dir, 0, -strlen( $sub ) );
            break;
        }
    }

    return $scheme . '://' . $host . rtrim( $dir, '/' );
}

/**
 * Normaliza um domínio (host lowercase, sem protocolo, caminho ou porta).
 */
function wpaip_normalize_domain( string $domain ): string {
    $clean = strtolower( trim( $domain ) );
    $clean = preg_replace( '/^https?:\/\//i', '', $clean );
    $clean = explode( '/', (string) $clean )[0];
    $clean = explode( ':', (string) $clean )[0];
    return trim( $clean );
}

/**
 * Normaliza uma string de data/hora para formato MySQL (Y-m-d H:i:s) ou null.
 */
function wpaip_normalize_datetime( mixed $value ): ?string {
    $raw = trim( (string) ( $value ?? '' ) );
    if ( $raw === '' || $raw === '0000-00-00 00:00:00' ) {
        return null;
    }
    $ts = strtotime( $raw );
    return $ts !== false ? date( 'Y-m-d H:i:s', $ts ) : null;
}

/**
 * Valida e normaliza um item de assinatura para importação.
 *
 * @throws InvalidArgumentException Se campos obrigatórios estiverem ausentes ou inválidos.
 */
function wpaip_normalize_import_item( mixed $row, int $index ): array {
    if ( ! is_array( $row ) ) {
        throw new InvalidArgumentException( "Registro #{$index} inválido no JSON." );
    }

    $license_key  = trim( (string) ( $row['license_key'] ?? '' ) );
    $client_email = trim( (string) ( $row['client_email'] ?? '' ) );
    if ( $license_key === '' || $client_email === '' ) {
        throw new InvalidArgumentException( "Registro #{$index} deve informar license_key e client_email." );
    }

    $status = strtoupper( trim( (string) ( $row['status'] ?? 'ACTIVE' ) ) );
    if ( ! in_array( $status, [ 'ACTIVE', 'PENDING', 'SUSPENDED', 'EXPIRED' ], true ) ) {
        throw new InvalidArgumentException( "Registro #{$index} possui status inválido: {$status}." );
    }

    $duration_raw  = $row['duration_days'] ?? null;
    $duration_days = ( $duration_raw !== null && $duration_raw !== '' && (int) $duration_raw > 0 )
        ? (int) $duration_raw
        : null;

    $gateway = trim( (string) ( $row['gateway'] ?? 'mercadopago' ) );
    if ( $gateway === '' ) {
        $gateway = 'mercadopago';
    }

    $nullable_str = static function ( string $key ) use ( $row ): ?string {
        $val = trim( (string) ( $row[ $key ] ?? '' ) );
        return $val !== '' ? $val : null;
    };

    $activations = [];
    $seen_doms   = [];
    foreach ( (array) ( $row['activations'] ?? [] ) as $act ) {
        $dom_raw      = is_array( $act ) ? (string) ( $act['domain'] ?? '' ) : (string) $act;
        $dom          = wpaip_normalize_domain( $dom_raw );
        if ( $dom === '' || isset( $seen_doms[ $dom ] ) ) {
            continue;
        }
        $seen_doms[ $dom ] = true;
        $activations[]     = [
            'domain'       => $dom,
            'activated_at' => is_array( $act ) ? wpaip_normalize_datetime( $act['activated_at'] ?? null ) : null,
        ];
    }

    return [
        'license_key'           => $license_key,
        'client_email'          => $client_email,
        'status'                => $status,
        'duration_days'         => $duration_days,
        'expires_at'            => wpaip_normalize_datetime( $row['expires_at'] ?? null ),
        'gateway'               => $gateway,
        'gateway_reference_id'  => $nullable_str( 'gateway_reference_id' ),
        'asaas_customer_id'     => $nullable_str( 'asaas_customer_id' ),
        'asaas_subscription_id' => $nullable_str( 'asaas_subscription_id' ),
        'last_credited_ref'     => $nullable_str( 'last_credited_ref' ),
        'created_at'            => wpaip_normalize_datetime( $row['created_at'] ?? null ),
        'activations'           => $activations,
    ];
}

/**
 * Exporta todas as assinaturas/licenças com seus respectivos domínios ativos.
 */
function export_licenses_payload( PDO $db ): array {
    $rows = $db->query(
        "SELECT id, license_key, client_email, status, duration_days, expires_at,
                gateway, gateway_reference_id, asaas_customer_id, asaas_subscription_id,
                last_credited_ref, created_at, updated_at
         FROM licenses
         ORDER BY id ASC"
    )->fetchAll();

    $act_rows = $db->query( "SELECT license_id, domain, activated_at FROM activations ORDER BY id ASC" )->fetchAll();
    $by_lic   = [];
    foreach ( $act_rows as $act ) {
        $lid              = (int) $act['license_id'];
        $by_lic[ $lid ][] = [
            'domain'       => (string) $act['domain'],
            'activated_at' => $act['activated_at'] !== null ? (string) $act['activated_at'] : null,
        ];
    }

    $items = [];
    foreach ( $rows as $row ) {
        $lid     = (int) $row['id'];
        $items[] = [
            'license_key'           => (string) $row['license_key'],
            'client_email'          => (string) $row['client_email'],
            'status'                => (string) $row['status'],
            'duration_days'         => $row['duration_days'] !== null ? (int) $row['duration_days'] : null,
            'expires_at'            => $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
            'gateway'               => (string) $row['gateway'],
            'gateway_reference_id'  => $row['gateway_reference_id'] !== null ? (string) $row['gateway_reference_id'] : null,
            'asaas_customer_id'     => $row['asaas_customer_id'] !== null ? (string) $row['asaas_customer_id'] : null,
            'asaas_subscription_id' => $row['asaas_subscription_id'] !== null ? (string) $row['asaas_subscription_id'] : null,
            'last_credited_ref'     => $row['last_credited_ref'] !== null ? (string) $row['last_credited_ref'] : null,
            'created_at'            => $row['created_at'] !== null ? (string) $row['created_at'] : null,
            'updated_at'            => $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            'activations'           => $by_lic[ $lid ] ?? [],
        ];
    }

    return [
        'format'      => 'wpaip-licenses-v1',
        'exported_at' => gmdate( 'c' ),
        'count'       => count( $items ),
        'licenses'    => $items,
    ];
}

/**
 * Insere ativações de domínio para uma licença evitando duplicidade.
 */
function wpaip_restore_activations( PDO $db, int $license_id, array $activations ): int {
    if ( empty( $activations ) ) {
        return 0;
    }

    $stmt_chk = $db->prepare( "SELECT 1 FROM activations WHERE license_id = ? AND domain = ? LIMIT 1" );
    $stmt_dt  = $db->prepare( "INSERT INTO activations (license_id, domain, activated_at) VALUES (?, ?, ?)" );
    $stmt_now = $db->prepare( "INSERT INTO activations (license_id, domain) VALUES (?, ?)" );
    $restored = 0;

    foreach ( $activations as $act ) {
        $stmt_chk->execute( [ $license_id, $act['domain'] ] );
        if ( $stmt_chk->fetchColumn() ) {
            continue;
        }
        if ( $act['activated_at'] !== null ) {
            $stmt_dt->execute( [ $license_id, $act['domain'], $act['activated_at'] ] );
        } else {
            $stmt_now->execute( [ $license_id, $act['domain'] ] );
        }
        $restored++;
    }

    return $restored;
}

/**
 * Importa assinaturas/licenças e seus domínios de forma transacional.
 *
 * @throws InvalidArgumentException|Throwable Se o formato for inválido ou ocorrer erro no banco.
 */
function import_licenses_payload( PDO $db, array $payload, string $mode = 'upsert' ): array {
    $raw_list = isset( $payload['licenses'] ) && is_array( $payload['licenses'] )
        ? $payload['licenses']
        : ( array_is_list( $payload ) ? $payload : null );

    if ( $raw_list === null ) {
        throw new InvalidArgumentException( 'Arquivo JSON inválido: campo "licenses" não encontrado.' );
    }
    if ( empty( $raw_list ) ) {
        throw new InvalidArgumentException( 'O arquivo enviado não contém nenhuma assinatura.' );
    }

    $normalized = [];
    foreach ( array_values( $raw_list ) as $idx => $row ) {
        $normalized[] = wpaip_normalize_import_item( $row, $idx + 1 );
    }

    $mode        = ( $mode === 'skip' ) ? 'skip' : 'upsert';
    $started_tx  = ! $db->inTransaction();
    $stats       = [ 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'activations' => 0 ];

    $stmt_update = $db->prepare(
        "UPDATE licenses
         SET client_email = ?, status = ?, duration_days = ?, expires_at = ?,
             gateway = ?, gateway_reference_id = ?, asaas_customer_id = ?,
             asaas_subscription_id = ?, last_credited_ref = ?
         WHERE id = ?"
    );
    $stmt_insert_dt = $db->prepare(
        "INSERT INTO licenses (license_key, client_email, status, duration_days, expires_at,
                               gateway, gateway_reference_id, asaas_customer_id,
                               asaas_subscription_id, last_credited_ref, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt_insert_now = $db->prepare(
        "INSERT INTO licenses (license_key, client_email, status, duration_days, expires_at,
                               gateway, gateway_reference_id, asaas_customer_id,
                               asaas_subscription_id, last_credited_ref)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );

    if ( $started_tx ) {
        $db->beginTransaction();
    }

    try {
        foreach ( $normalized as $item ) {
            $existing = find_license_by_key( $db, $item['license_key'] );

            if ( $existing ) {
                if ( $mode === 'skip' ) {
                    $stats['skipped']++;
                    continue;
                }
                $stmt_update->execute( [
                    $item['client_email'],
                    $item['status'],
                    $item['duration_days'],
                    $item['expires_at'],
                    $item['gateway'],
                    $item['gateway_reference_id'],
                    $item['asaas_customer_id'],
                    $item['asaas_subscription_id'],
                    $item['last_credited_ref'],
                    (int) $existing['id'],
                ] );
                $stats['updated']++;
                $stats['activations'] += wpaip_restore_activations( $db, (int) $existing['id'], $item['activations'] );
                continue;
            }

            $common = [
                $item['license_key'],
                $item['client_email'],
                $item['status'],
                $item['duration_days'],
                $item['expires_at'],
                $item['gateway'],
                $item['gateway_reference_id'],
                $item['asaas_customer_id'],
                $item['asaas_subscription_id'],
                $item['last_credited_ref'],
            ];

            if ( $item['created_at'] !== null ) {
                $stmt_insert_dt->execute( array_merge( $common, [ $item['created_at'] ] ) );
            } else {
                $stmt_insert_now->execute( $common );
            }

            $new_id = (int) $db->lastInsertId();
            $stats['inserted']++;
            $stats['activations'] += wpaip_restore_activations( $db, $new_id, $item['activations'] );
        }

        if ( $started_tx ) {
            $db->commit();
        }
    } catch ( Throwable $e ) {
        if ( $started_tx && $db->inTransaction() ) {
            $db->rollBack();
        }
        throw $e;
    }

    return $stats;
}
