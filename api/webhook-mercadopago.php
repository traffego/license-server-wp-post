<?php
/**
 * API: Webhook do Mercado Pago.
 * Recebe notificações de PIX (/v1/payments) e Assinaturas (/preapproval e /authorized_payments)
 * e atualiza o status e a validade da licença no MySQL.
 *
 * @package WPAIPublisher
 */

header( 'Content-Type: application/json; charset=utf-8' );
header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
header( 'Pragma: no-cache' );
header( 'Expires: 0' );

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../mercadopago.php';
require_once __DIR__ . '/../mailer.php';

$payload_raw = file_get_contents( 'php://input' );
$data        = json_decode( (string) $payload_raw, true );
if ( ! is_array( $data ) ) {
    $data = [];
}

$event_type  = strtolower( (string) ( $data['type'] ?? $_GET['topic'] ?? $_GET['type'] ?? '' ) );
$resource_id = (string) ( $data['data']['id'] ?? $_GET['data_id'] ?? $_GET['data']['id'] ?? $_GET['id'] ?? '' );

// Validação opcional (recomendada) da assinatura HMAC enviada pelo Mercado Pago
$webhook_secret = trim( get_setting( 'mercadopago_webhook_secret', '' ) );
if ( ! empty( $webhook_secret ) ) {
    $x_signature  = MercadoPagoClient::get_http_header( 'x-signature' );
    $x_request_id = MercadoPagoClient::get_http_header( 'x-request-id' );
    $query_id     = (string) ( $_GET['data_id'] ?? $_GET['data']['id'] ?? $_GET['id'] ?? '' );

    // Ping simulado do painel Mercado Pago ("Simular notificação" / "Testar URL") sem assinatura
    if ( empty( $x_signature ) && $resource_id === '123456' && empty( $data['live_mode'] ) ) {
        http_response_code( 200 );
        echo json_encode( [
            'success'   => true,
            'simulated' => true,
            'message'   => 'Teste de webhook recebido com sucesso.',
        ] );
        exit;
    }

    $sig_valid = MercadoPagoClient::validate_webhook_signature( $x_signature, $x_request_id, $query_id, $webhook_secret );
    if ( ! $sig_valid && $query_id === '' && $resource_id !== '' ) {
        // Fallback se o painel/simulador assinou usando o ID do corpo JSON sem enviar data.id na URL
        $sig_valid = MercadoPagoClient::validate_webhook_signature( $x_signature, $x_request_id, $resource_id, $webhook_secret );
    }

    if ( ! $sig_valid ) {
        http_response_code( 401 );
        echo json_encode( [ 'success' => false, 'message' => 'Assinatura do webhook inválida.' ] );
        exit;
    }
}

if ( empty( $event_type ) || empty( $resource_id ) ) {
    http_response_code( 200 );
    echo json_encode( [ 'success' => true, 'message' => 'Notificação sem tipo ou identificador ignorada.' ] );
    exit;
}

/**
 * Localiza uma licença por referência do Mercado Pago ou chave externa.
 */
function find_license_for_mp( PDO $db, array $refs, string $external_ref = '' ): ?array {
    foreach ( array_filter( array_unique( $refs ) ) as $ref ) {
        $stmt = $db->prepare( "SELECT * FROM licenses WHERE gateway_reference_id = ? OR asaas_subscription_id = ? LIMIT 1" );
        $stmt->execute( [ $ref, $ref ] );
        $row = $stmt->fetch();
        if ( $row ) {
            return $row;
        }
    }

    if ( ! empty( $external_ref ) ) {
        return find_license_by_key( $db, $external_ref );
    }

    return null;
}

try {
    $db = get_db_connection();

    if ( $event_type === 'payment' ) {
        $info = MercadoPagoClient::get_payment( $resource_id );
        if ( ! $info['success'] ) {
            echo json_encode( [ 'success' => true, 'message' => 'Pagamento não localizado na API do Mercado Pago.' ] );
            exit;
        }

        $license = find_license_for_mp(
            $db,
            [ $resource_id, 'MP-PAY-' . $resource_id ],
            $info['external_reference']
        );

        if ( ! $license ) {
            error_log( "Webhook Mercado Pago (payment): licença não localizada para Payment ID {$resource_id}" );
            echo json_encode( [ 'success' => true, 'message' => 'Nenhuma licença associada.' ] );
            exit;
        }

        $norm = MercadoPagoClient::normalize_payment_status( $info['status'] );
        if ( $norm === 'PAID' ) {
            $is_sub  = str_starts_with( (string) ( $license['asaas_subscription_id'] ?? '' ), 'MP-SUB-' );
            $base_dt = $is_sub ? ( $info['date_approved'] ?: null ) : null;
            activate_license_record( $db, $license, 'MP-PAY-' . $resource_id, null, $base_dt );
            wpaip_deliver_license_email_once( $db, $license, 'MP-PAY-' . $resource_id, wpaip_server_base_url(), $is_sub );
        } elseif ( $norm === 'FAILED' ) {
            $db->prepare( "UPDATE licenses SET status = 'SUSPENDED' WHERE id = ?" )->execute( [ $license['id'] ] );
            $license['status'] = 'SUSPENDED';
        } elseif ( $norm === 'CANCELLED' ) {
            $db->prepare( "UPDATE licenses SET status = 'EXPIRED' WHERE id = ?" )->execute( [ $license['id'] ] );
            $license['status'] = 'EXPIRED';
        }

        echo json_encode( [
            'success'    => true,
            'type'       => 'payment',
            'payment_id' => $resource_id,
            'new_status' => $license['status'],
        ] );
        exit;
    }

    if ( $event_type === 'subscription_authorized_payment' ) {
        $auth = MercadoPagoClient::get_authorized_payment( $resource_id );
        if ( ! $auth['success'] ) {
            echo json_encode( [ 'success' => true, 'message' => 'Fatura de assinatura não localizada na API do Mercado Pago.' ] );
            exit;
        }

        $sub_id  = $auth['preapproval_id'];
        $license = find_license_for_mp(
            $db,
            [ $sub_id, 'MP-SUB-' . $sub_id ],
            $auth['external_reference']
        );

        if ( ! $license ) {
            error_log( "Webhook Mercado Pago (authorized_payment): licença não localizada para Preapproval {$sub_id}" );
            echo json_encode( [ 'success' => true, 'message' => 'Nenhuma licença associada à assinatura.' ] );
            exit;
        }

        $norm = MercadoPagoClient::normalize_payment_status( $auth['payment_status'] );
        if ( $norm === 'PAID' ) {
            activate_license_record( $db, $license, 'MP-AUTH-' . $resource_id, null, $auth['debit_date'] ?: null );
            wpaip_deliver_license_email_once( $db, $license, 'MP-AUTH-' . $resource_id, wpaip_server_base_url(), true );
        } elseif ( $norm === 'FAILED' ) {
            $db->prepare( "UPDATE licenses SET status = 'SUSPENDED' WHERE id = ?" )->execute( [ $license['id'] ] );
            $license['status'] = 'SUSPENDED';
        } elseif ( $norm === 'CANCELLED' ) {
            $db->prepare( "UPDATE licenses SET status = 'EXPIRED' WHERE id = ?" )->execute( [ $license['id'] ] );
            $license['status'] = 'EXPIRED';
        }

        echo json_encode( [
            'success'         => true,
            'type'            => 'subscription_authorized_payment',
            'preapproval_id'  => $sub_id,
            'payment_status'  => $auth['payment_status'],
            'new_status'      => $license['status'],
        ] );
        exit;
    }

    if ( $event_type === 'subscription_preapproval' ) {
        $sub = MercadoPagoClient::get_preapproval( $resource_id );
        if ( ! $sub['success'] ) {
            echo json_encode( [ 'success' => true, 'message' => 'Assinatura não localizada na API do Mercado Pago.' ] );
            exit;
        }

        $license = find_license_for_mp(
            $db,
            [ $resource_id, 'MP-SUB-' . $resource_id ],
            $sub['external_reference']
        );

        if ( ! $license ) {
            error_log( "Webhook Mercado Pago (preapproval): licença não localizada para ID {$resource_id}" );
            echo json_encode( [ 'success' => true, 'message' => 'Nenhuma licença associada.' ] );
            exit;
        }

        $st = $sub['status'];
        if ( $st === 'authorized' && $license['status'] !== 'ACTIVE' ) {
            activate_license_record( $db, $license, 'MP-SUB-' . $resource_id, null, $sub['date_created'] ?: null );
            wpaip_deliver_license_email_once( $db, $license, 'MP-SUB-' . $resource_id, wpaip_server_base_url(), false );
        } elseif ( $st === 'paused' ) {
            $db->prepare( "UPDATE licenses SET status = 'SUSPENDED' WHERE id = ?" )->execute( [ $license['id'] ] );
            $license['status'] = 'SUSPENDED';
        } elseif ( $st === 'cancelled' ) {
            $db->prepare( "UPDATE licenses SET status = 'EXPIRED' WHERE id = ?" )->execute( [ $license['id'] ] );
            $license['status'] = 'EXPIRED';
        }

        echo json_encode( [
            'success'             => true,
            'type'                => 'subscription_preapproval',
            'preapproval_id'      => $resource_id,
            'subscription_status' => $st,
            'new_status'          => $license['status'],
        ] );
        exit;
    }

    echo json_encode( [
        'success' => true,
        'message' => 'Evento recebido sem necessidade de alteração.',
    ] );

} catch ( Exception $e ) {
    http_response_code( 500 );
    echo json_encode( [ 'success' => false, 'error' => $e->getMessage() ] );
}
