<?php
/**
 * API: Informações de atualização do plugin WP AI Publisher para o WordPress.
 * Lê os metadados diretamente de downloads/postfacil-ia.zip (ou downloads/plugin-meta.json)
 * e retorna o link protegido de download somente quando a licença e o domínio estão ativos.
 *
 * @package WPAIPublisher
 */

header( 'Content-Type: application/json; charset=utf-8' );
header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
header( 'Pragma: no-cache' );

/**
 * Retorna a URL base pública do servidor de licenças (raiz pai de /api).
 */
function wpaip_update_base_url(): string {
    $is_https = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' )
        || ( ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https' );
    $scheme   = $is_https ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir      = rtrim( dirname( $_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? '' ), '/\\' );

    if ( str_ends_with( $dir, '/api' ) ) {
        $dir = substr( $dir, 0, -4 );
    }

    return $scheme . '://' . $host . rtrim( $dir, '/' );
}

/**
 * Extrai cabeçalho padrão de plugin WordPress ou readme.txt.
 */
function wpaip_parse_header_value( string $content, string $label ): string {
    if ( preg_match( '/^[ \t\/*#@]*' . preg_quote( $label, '/' ) . ':\s*(.+)$/mi', $content, $m ) ) {
        return trim( (string) $m[1] );
    }
    return '';
}

/**
 * Converte a seção == Changelog == de um readme.txt em HTML simples e seguro.
 */
function wpaip_format_changelog_html( string $readme ): string {
    if ( ! preg_match( '/==\s*Changelog\s*==\s*(.*?)(?:==[^=]|$)/is', $readme, $m ) ) {
        return '';
    }
    $lines = preg_split( '/\r?\n/', trim( (string) $m[1] ) );
    $html  = '';
    $in_ul = false;

    foreach ( $lines as $line ) {
        $trim = trim( $line );
        if ( $trim === '' ) {
            continue;
        }
        if ( preg_match( '/^=\s*(.+?)\s*=$/', $trim, $vh ) ) {
            if ( $in_ul ) {
                $html .= '</ul>';
                $in_ul = false;
            }
            $html .= '<h4>Versão ' . htmlspecialchars( $vh[1], ENT_QUOTES, 'UTF-8' ) . '</h4>';
            continue;
        }
        $item = ltrim( $trim, "*- \t" );
        if ( ! $in_ul ) {
            $html .= '<ul>';
            $in_ul = true;
        }
        $html .= '<li>' . htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) . '</li>';
    }

    if ( $in_ul ) {
        $html .= '</ul>';
    }

    return $html;
}

/**
 * Lê metadados do pacote diretamente de downloads/postfacil-ia.zip ou fallback plugin-meta.json.
 */
function wpaip_read_plugin_package_meta( string $zip_path, string $meta_json_path ): ?array {
    $meta = [
        'slug'           => 'postfacil-ia',
        'name'           => 'WP AI Publisher',
        'version'        => '',
        'requires'       => '6.0',
        'tested'         => '6.8',
        'requires_php'   => '8.1',
        'author'         => 'Jônathas Quintanilha (Garré)',
        'description'    => 'Automação inteligente de criação de posts com texto e imagens gerados por IA direto no WordPress.',
        'changelog_html' => '',
        'last_updated'   => file_exists( $zip_path ) ? gmdate( 'Y-m-d H:i:s', (int) filemtime( $zip_path ) ) : gmdate( 'Y-m-d H:i:s' ),
    ];

    if ( class_exists( 'ZipArchive' ) && file_exists( $zip_path ) ) {
        $zip = new ZipArchive();
        if ( $zip->open( $zip_path ) === true ) {
            $main_php = $zip->getFromName( 'postfacil-ia/wp-ai-publisher.php' );
            $readme   = $zip->getFromName( 'postfacil-ia/readme.txt' );
            $zip->close();

            if ( is_string( $main_php ) && $main_php !== '' ) {
                $meta['version']      = wpaip_parse_header_value( $main_php, 'Version' ) ?: $meta['version'];
                $meta['name']         = wpaip_parse_header_value( $main_php, 'Plugin Name' ) ?: $meta['name'];
                $meta['requires']     = wpaip_parse_header_value( $main_php, 'Requires at least' ) ?: $meta['requires'];
                $meta['requires_php'] = wpaip_parse_header_value( $main_php, 'Requires PHP' ) ?: $meta['requires_php'];
                $meta['author']       = wpaip_parse_header_value( $main_php, 'Author' ) ?: $meta['author'];
                $meta['description']  = wpaip_parse_header_value( $main_php, 'Description' ) ?: $meta['description'];
            }
            if ( is_string( $readme ) && $readme !== '' ) {
                $meta['tested']         = wpaip_parse_header_value( $readme, 'Tested up to' ) ?: $meta['tested'];
                $meta['changelog_html'] = wpaip_format_changelog_html( $readme );
            }
        }
    }

    if ( file_exists( $meta_json_path ) ) {
        $json = json_decode( (string) file_get_contents( $meta_json_path ), true );
        if ( is_array( $json ) ) {
            foreach ( [ 'name', 'version', 'requires', 'tested', 'requires_php', 'author', 'description', 'changelog_html', 'last_updated' ] as $k ) {
                if ( ( $meta[ $k ] === '' || $k === 'changelog_html' ) && ! empty( $json[ $k ] ) ) {
                    $meta[ $k ] = (string) $json[ $k ];
                }
            }
        }
    }

    if ( $meta['version'] === '' || ! file_exists( $zip_path ) ) {
        return null;
    }

    return $meta;
}

$zip_path       = __DIR__ . '/../downloads/postfacil-ia.zip';
$meta_json_path = __DIR__ . '/../downloads/plugin-meta.json';
$package_meta   = wpaip_read_plugin_package_meta( $zip_path, $meta_json_path );

if ( $package_meta === null ) {
    http_response_code( 404 );
    echo json_encode( [ 'success' => false, 'message' => 'Pacote de atualização não disponível.' ] );
    exit;
}

$license_key    = trim( (string) ( $_POST['license_key'] ?? $_GET['license_key'] ?? '' ) );
$raw_domain     = trim( (string) ( $_POST['domain'] ?? $_GET['domain'] ?? '' ) );
$license_active = false;

$config_path = __DIR__ . '/../config.php';
$db_path     = __DIR__ . '/../db.php';

if ( $license_key !== '' && file_exists( $config_path ) && file_exists( $db_path ) ) {
    require_once $config_path;
    require_once $db_path;

    try {
        $db      = get_db_connection();
        $license = find_license_by_key( $db, $license_key );
        if ( $license ) {
            sync_and_validate_license( $db, $license );
            if ( ( $license['status'] ?? '' ) === 'ACTIVE' ) {
                if ( $raw_domain === '' ) {
                    $license_active = true;
                } else {
                    $clean_domain = wpaip_normalize_domain( $raw_domain );
                    $stmt         = $db->prepare( 'SELECT 1 FROM activations WHERE license_id = ? AND LOWER(TRIM(domain)) = LOWER(TRIM(?)) LIMIT 1' );
                    $stmt->execute( [ (int) $license['id'], $clean_domain ] );
                    $license_active = (bool) $stmt->fetchColumn();
                }
            }
        }
    } catch ( Throwable $e ) {
        $license_active = false;
    }
}

$base_url     = wpaip_update_base_url();
$download_url = $license_active
    ? ( $base_url . '/download-plugin.php?key=' . rawurlencode( $license_key ) )
    : '';

echo json_encode( [
    'success'        => true,
    'slug'           => $package_meta['slug'],
    'name'           => $package_meta['name'],
    'version'        => $package_meta['version'],
    'requires'       => $package_meta['requires'],
    'tested'         => $package_meta['tested'],
    'requires_php'   => $package_meta['requires_php'],
    'author'         => $package_meta['author'],
    'homepage'       => $base_url . '/lp/',
    'last_updated'   => $package_meta['last_updated'],
    'license_active' => $license_active,
    'download_url'   => $download_url,
    'sections'       => [
        'description' => '<p>' . htmlspecialchars( $package_meta['description'], ENT_QUOTES, 'UTF-8' ) . '</p>',
        'changelog'   => $package_meta['changelog_html'] ?: '<p>Versão ' . htmlspecialchars( $package_meta['version'], ENT_QUOTES, 'UTF-8' ) . '</p>',
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
