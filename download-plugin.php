<?php
/**
 * Download protegido do pacote do plugin WP AI Publisher (postfacil-ia.zip).
 * Exige uma chave de licença ACTIVE válida na query string (?key=WPAIP-...).
 *
 * @package WPAIPublisher
 */

if ( ! file_exists( __DIR__ . '/config.php' ) ) {
    http_response_code( 503 );
    exit( 'Servidor de licenças ainda não configurado.' );
}

$license_key = trim( (string) ( $_GET['key'] ?? '' ) );
$zip_path    = __DIR__ . '/downloads/postfacil-ia.zip';

if ( $license_key === '' ) {
    http_response_code( 403 );
    exit( 'Chave de licença obrigatória para baixar o plugin.' );
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

try {
    $db      = get_db_connection();
    $license = find_license_by_key( $db, $license_key );

    if ( ! $license ) {
        http_response_code( 403 );
        exit( 'Chave de licença não encontrada.' );
    }

    sync_and_validate_license( $db, $license );

    if ( ( $license['status'] ?? '' ) !== 'ACTIVE' ) {
        http_response_code( 403 );
        exit( 'Sua licença não está ativa no momento (status: ' . htmlspecialchars( (string) $license['status'], ENT_QUOTES, 'UTF-8' ) . ').' );
    }
} catch ( Throwable $e ) {
    http_response_code( 500 );
    exit( 'Erro ao validar licença para download.' );
}

if ( ! file_exists( $zip_path ) ) {
    http_response_code( 404 );
    exit( 'Pacote do plugin não encontrado no servidor.' );
}

if ( ob_get_level() ) {
    ob_end_clean();
}

header( 'Content-Description: File Transfer' );
header( 'Content-Type: application/zip' );
header( 'Content-Disposition: attachment; filename="postfacil-ia.zip"' );
header( 'Content-Length: ' . filesize( $zip_path ) );
header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
header( 'Pragma: no-cache' );

readfile( $zip_path );
exit;
