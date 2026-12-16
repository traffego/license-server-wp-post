<?php
/**
 * Funções auxiliares do instalador web (/install/index.php).
 *
 * @package WPAIPublisher
 */

if ( ! defined( 'WPAIP_INSTALLER' ) ) {
    http_response_code( 403 );
    exit( 'Acesso direto negado.' );
}

/**
 * Escapa strings para saída segura em HTML.
 */
function wpaip_h( string $value ): string {
    return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}

/**
 * Retorna a URL base pública do servidor de licenças (pasta pai de /install).
 */
function wpaip_installer_base_url(): string {
    $is_https = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' )
        || ( ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https' );
    $scheme   = $is_https ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir      = rtrim( dirname( $_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? '' ), '/\\' );

    if ( str_ends_with( $dir, '/install' ) ) {
        $dir = substr( $dir, 0, -8 );
    }

    return $scheme . '://' . $host . rtrim( $dir, '/' );
}

/**
 * Verifica requisitos mínimos do servidor PHP e permissão de escrita.
 */
function wpaip_installer_check_environment( string $root_dir ): array {
    $checks = [
        [
            'label' => 'PHP 8.0 ou superior (atual: ' . PHP_VERSION . ')',
            'ok'    => version_compare( PHP_VERSION, '8.0.0', '>=' ),
            'fatal' => true,
        ],
        [
            'label' => 'Extensão PDO MySQL (pdo_mysql)',
            'ok'    => extension_loaded( 'pdo_mysql' ),
            'fatal' => true,
        ],
        [
            'label' => 'Extensão cURL (curl)',
            'ok'    => extension_loaded( 'curl' ),
            'fatal' => true,
        ],
        [
            'label' => 'Extensão OpenSSL (openssl)',
            'ok'    => extension_loaded( 'openssl' ),
            'fatal' => false,
        ],
        [
            'label' => 'Extensão JSON e Mbstring',
            'ok'    => extension_loaded( 'json' ) && extension_loaded( 'mbstring' ),
            'fatal' => true,
        ],
        [
            'label' => 'Permissão de escrita para gerar config.php na pasta raiz',
            'ok'    => is_writable( $root_dir ),
            'fatal' => false,
        ],
    ];

    $has_fatal = false;
    foreach ( $checks as $c ) {
        if ( $c['fatal'] && ! $c['ok'] ) {
            $has_fatal = true;
            break;
        }
    }

    return [
        'checks'    => $checks,
        'has_fatal' => $has_fatal,
        'writable'  => is_writable( $root_dir ),
    ];
}

/**
 * Valida os dados enviados no formulário de instalação.
 *
 * @throws InvalidArgumentException Quando algum campo obrigatório é inválido.
 */
function wpaip_installer_validate_input( array $raw ): array {
    $db_host            = trim( (string) ( $raw['db_host'] ?? '' ) );
    $db_name            = trim( (string) ( $raw['db_name'] ?? '' ) );
    $db_user            = trim( (string) ( $raw['db_user'] ?? '' ) );
    $db_pass            = (string) ( $raw['db_pass'] ?? '' );
    $admin_user         = trim( (string) ( $raw['admin_user'] ?? '' ) );
    $admin_pass         = (string) ( $raw['admin_pass'] ?? '' );
    $admin_pass_confirm = (string) ( $raw['admin_pass_confirm'] ?? '' );
    $mp_public_key      = trim( (string) ( $raw['mp_public_key'] ?? '' ) );
    $mp_access_token    = trim( (string) ( $raw['mp_access_token'] ?? '' ) );
    $mp_webhook_secret  = trim( (string) ( $raw['mp_webhook_secret'] ?? '' ) );

    if ( $db_host === '' || $db_name === '' || $db_user === '' ) {
        throw new InvalidArgumentException( 'Preencha Host, Nome do Banco e Usuário do MySQL.' );
    }

    if ( preg_match( '/[\r\n\0]/', $db_host . $db_name . $db_user . $admin_user ) ) {
        throw new InvalidArgumentException( 'Caracteres inválidos nos campos informados.' );
    }

    if ( strlen( $admin_user ) < 3 ) {
        throw new InvalidArgumentException( 'O usuário administrador precisa ter pelo menos 3 caracteres.' );
    }

    if ( strlen( $admin_pass ) < 8 ) {
        throw new InvalidArgumentException( 'A senha do painel administrador deve ter pelo menos 8 caracteres.' );
    }

    if ( $admin_pass === 'admin123' ) {
        throw new InvalidArgumentException( 'Escolha uma senha mais segura no lugar de "admin123".' );
    }

    if ( $admin_pass !== $admin_pass_confirm ) {
        throw new InvalidArgumentException( 'A confirmação da senha do administrador não confere.' );
    }

    return [
        'db_host'           => $db_host,
        'db_name'           => $db_name,
        'db_user'           => $db_user,
        'db_pass'           => $db_pass,
        'admin_user'        => $admin_user,
        'admin_pass'        => $admin_pass,
        'mp_public_key'     => $mp_public_key,
        'mp_access_token'   => $mp_access_token,
        'mp_webhook_secret' => $mp_webhook_secret,
    ];
}

/**
 * Conecta no banco MySQL informado e garante que ele esteja vazio (0 tabelas).
 *
 * @throws RuntimeException Se a conexão falhar ou se o banco já contiver tabelas.
 */
function wpaip_installer_connect_empty_db( string $host, string $db_name, string $user, string $pass ): PDO {
    $dsn     = 'mysql:host=' . $host . ';dbname=' . $db_name . ';charset=utf8mb4';
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $pdo = new PDO( $dsn, $user, $pass, $options );
    } catch ( PDOException $e ) {
        throw new RuntimeException( 'Não foi possível conectar ao banco informado: ' . $e->getMessage() );
    }

    $tables = $pdo->query( 'SHOW TABLES' )->fetchAll( PDO::FETCH_COLUMN );
    if ( ! empty( $tables ) ) {
        $preview = implode( ', ', array_slice( $tables, 0, 8 ) );
        if ( count( $tables ) > 8 ) {
            $preview .= ' ...';
        }
        throw new RuntimeException(
            'O banco "' . $db_name . '" não está vazio (encontradas ' . count( $tables ) . ' tabela(s): ' . $preview . '). Informe um banco vazio.'
        );
    }

    return $pdo;
}

/**
 * Divide um script SQL em comandos individuais preservando strings e comentários.
 *
 * @return string[]
 */
function wpaip_installer_split_sql( string $sql ): array {
    $statements = [];
    $buffer     = '';
    $len        = strlen( $sql );
    $quote      = null;

    for ( $i = 0; $i < $len; $i++ ) {
        $ch   = $sql[ $i ];
        $next = ( $i + 1 < $len ) ? $sql[ $i + 1 ] : '';

        if ( $quote !== null ) {
            $buffer .= $ch;
            if ( $ch === '\\' && $quote !== '`' ) {
                if ( $i + 1 < $len ) {
                    $buffer .= $next;
                    $i++;
                }
                continue;
            }
            if ( $ch === $quote ) {
                if ( $next === $quote ) {
                    $buffer .= $next;
                    $i++;
                    continue;
                }
                $quote = null;
            }
            continue;
        }

        // Comentário de linha (-- ...)
        if ( $ch === '-' && $next === '-' ) {
            while ( $i < $len && $sql[ $i ] !== "\n" ) {
                $i++;
            }
            continue;
        }

        // Comentário em bloco (/* ... */)
        if ( $ch === '/' && $next === '*' ) {
            $i += 2;
            while ( $i + 1 < $len && ! ( $sql[ $i ] === '*' && $sql[ $i + 1 ] === '/' ) ) {
                $i++;
            }
            $i++;
            continue;
        }

        if ( $ch === "'" || $ch === '"' || $ch === '`' ) {
            $quote   = $ch;
            $buffer .= $ch;
            continue;
        }

        if ( $ch === ';' ) {
            $trimmed = trim( $buffer );
            if ( $trimmed !== '' ) {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim( $buffer );
    if ( $trimmed !== '' ) {
        $statements[] = $trimmed;
    }

    return $statements;
}

/**
 * Executa o arquivo schema.sql no banco conectado.
 *
 * @throws RuntimeException Se o arquivo não existir ou algum comando SQL falhar.
 */
function wpaip_installer_apply_schema( PDO $pdo, string $schema_path ): void {
    if ( ! file_exists( $schema_path ) ) {
        throw new RuntimeException( 'Arquivo schema.sql não encontrado em ' . $schema_path );
    }

    $sql        = file_get_contents( $schema_path );
    $statements = wpaip_installer_split_sql( (string) $sql );

    if ( empty( $statements ) ) {
        throw new RuntimeException( 'O arquivo schema.sql está vazio.' );
    }

    foreach ( $statements as $stmt ) {
        $pdo->exec( $stmt );
    }
}

/**
 * Grava as credenciais opcionais do Mercado Pago na tabela settings.
 */
function wpaip_installer_save_mp_settings( PDO $pdo, string $public_key, string $access_token, string $webhook_secret ): void {
    $pairs = [
        'mercadopago_public_key'     => $public_key,
        'mercadopago_access_token'   => $access_token,
        'mercadopago_webhook_secret' => $webhook_secret,
    ];

    $stmt = $pdo->prepare( 'INSERT INTO settings (key_name, key_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE key_value = ?' );
    foreach ( $pairs as $key => $val ) {
        if ( $val !== '' ) {
            $stmt->execute( [ $key, $val, $val ] );
        }
    }
}

/**
 * Gera o conteúdo PHP do arquivo config.php com escape seguro via var_export.
 */
function wpaip_installer_render_config_php( array $data ): string {
    $jwt_secret = bin2hex( random_bytes( 32 ) );

    return "<?php\n"
        . "/**\n"
        . " * Configurações globais do Servidor de Licenças.\n"
        . " * Gerado pelo instalador em " . date( 'Y-m-d H:i:s' ) . ".\n"
        . " */\n\n"
        . "if ( count( get_included_files() ) === 1 ) {\n"
        . "    http_response_code( 403 );\n"
        . "    exit( 'Acesso negado.' );\n"
        . "}\n\n"
        . "// ── Banco de Dados MySQL ──────────────────────────────────────────────────────\n"
        . "define( 'DB_HOST', " . var_export( $data['db_host'], true ) . " );\n"
        . "define( 'DB_NAME', " . var_export( $data['db_name'], true ) . " );\n"
        . "define( 'DB_USER', " . var_export( $data['db_user'], true ) . " );\n"
        . "define( 'DB_PASS', " . var_export( $data['db_pass'], true ) . " );\n\n"
        . "// ── Segurança ────────────────────────────────────────────────────────────────\n"
        . "define( 'JWT_SECRET', " . var_export( $jwt_secret, true ) . " );\n\n"
        . "// Configuração do Painel Admin\n"
        . "define( 'ADMIN_USER', " . var_export( $data['admin_user'], true ) . " );\n"
        . "define( 'ADMIN_PASS', " . var_export( $data['admin_pass'], true ) . " );\n";
}
