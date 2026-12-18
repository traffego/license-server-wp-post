<?php
/**
 * Checkout Público Integrado ao Mercado Pago com Suporte a Renovação de Licença.
 * Permite compra de nova licença ou renovação de licença existente via PIX ou Cartão.
 */

if ( ! file_exists( __DIR__ . '/config.php' ) ) {
    http_response_code( 503 );
    exit( 'Servidor de licenças ainda não instalado. Acesse /install/index.php para concluir a instalação.' );
}

if ( session_status() === PHP_SESSION_NONE && ! headers_sent() ) {
    $wpaip_is_https = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' ) || ( ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https' );
    session_set_cookie_params( [
        'httponly' => true,
        'secure'   => $wpaip_is_https,
        'samesite' => 'Lax',
    ] );
    session_start();
}

header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
header( 'Pragma: no-cache' );

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mercadopago.php';
require_once __DIR__ . '/mailer.php';

// Definir esc_html caso não exista (função do WordPress não disponível em contexto standalone)
if ( ! function_exists( 'esc_html' ) ) {
    function esc_html( $str ) {
        return htmlspecialchars( (string) $str, ENT_QUOTES, 'UTF-8' );
    }
}

/**
 * Cria ou atualiza a licença gerada no checkout preservando renovações e validade.
 */
function save_checkout_license(
    PDO $db,
    string $renewal_key,
    string $pregenerated_key,
    string $email,
    string $initial_status,
    string $gateway,
    string $gateway_ref,
    string $customer_id,
    string $sub_ref,
    int $duration_days,
    ?string $credit_ref = null
): string {
    $existing_lic = ! empty( $renewal_key ) ? find_license_by_key( $db, $renewal_key ) : null;

    if ( $existing_lic ) {
        $final_key     = $existing_lic['license_key'];
        $keep_active   = ( $existing_lic['status'] === 'ACTIVE' && ! is_license_expired( $existing_lic ) && $initial_status !== 'ACTIVE' );
        $target_status = $keep_active ? 'ACTIVE' : $initial_status;

        $stmt = $db->prepare( "UPDATE licenses SET status = ?, duration_days = ?, gateway = ?, gateway_reference_id = ?, asaas_customer_id = ?, asaas_subscription_id = ? WHERE id = ?" );
        $stmt->execute( [ $target_status, $duration_days, $gateway, $gateway_ref, $customer_id ?: null, $sub_ref, $existing_lic['id'] ] );

        if ( $initial_status === 'ACTIVE' ) {
            $existing_lic['duration_days'] = $duration_days;
            activate_license_record( $db, $existing_lic, (string) ( $credit_ref ?: $sub_ref ), $duration_days );
        }
        return $final_key;
    }

    $final_key  = $pregenerated_key ?: ( 'WPAIP-' . strtoupper( bin2hex( random_bytes( 4 ) ) ) . '-' . strtoupper( bin2hex( random_bytes( 4 ) ) ) . '-' . strtoupper( bin2hex( random_bytes( 4 ) ) ) );
    $expires_at = ( $initial_status === 'ACTIVE' && $duration_days > 0 ) ? compute_next_expires_at( null, $duration_days ) : null;
    $credited   = ( $initial_status === 'ACTIVE' ) ? ( $credit_ref ?: $sub_ref ) : null;

    $stmt = $db->prepare( "INSERT INTO licenses (license_key, client_email, status, duration_days, expires_at, gateway, gateway_reference_id, asaas_customer_id, asaas_subscription_id, last_credited_ref) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)" );
    $stmt->execute( [ $final_key, $email, $initial_status, $duration_days, $expires_at, $gateway, $gateway_ref, $customer_id ?: null, $sub_ref, $credited ] );
    return $final_key;
}

/**
 * Marca um pedido como verificado na sessão atual do navegador.
 */
function wpaip_mark_order_verified( string $order_ref ): void {
    if ( $order_ref === '' ) {
        return;
    }
    if ( ! isset( $_SESSION['wpaip_verified_orders'] ) || ! is_array( $_SESSION['wpaip_verified_orders'] ) ) {
        $_SESSION['wpaip_verified_orders'] = [];
    }
    $_SESSION['wpaip_verified_orders'][ $order_ref ] = true;
}

/**
 * Verifica se a sessão atual pode visualizar dados sensíveis do pedido.
 */
function wpaip_is_order_verified( string $order_ref ): bool {
    if ( ! empty( $_SESSION['logged_in'] ) ) {
        return true;
    }
    return $order_ref !== '' && ! empty( $_SESSION['wpaip_verified_orders'][ $order_ref ] );
}

/**
 * Verifica se a licença já possui alguma ativação registrada em um site WordPress.
 */
function wpaip_license_has_activation( PDO $db, int $license_id ): bool {
    if ( $license_id <= 0 ) {
        return false;
    }
    $stmt = $db->prepare( 'SELECT COUNT(*) FROM activations WHERE license_id = ?' );
    $stmt->execute( [ $license_id ] );
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Localiza uma licença no banco a partir da referência do token (?order=...).
 */
function wpaip_find_order_license( PDO $db, string $order_ref ): ?array {
    if ( preg_match( '/^LIC-(\d+)$/', $order_ref, $lic_match ) ) {
        $stmt = $db->prepare( 'SELECT * FROM licenses WHERE id = ? LIMIT 1' );
        $stmt->execute( [ (int) $lic_match[1] ] );
        $row = $stmt->fetch();
        return $row ?: null;
    }

    $mp_id = preg_replace( '/^MP-(PAY|SUB)-/', '', $order_ref );
    $stmt  = $db->prepare( 'SELECT * FROM licenses WHERE gateway_reference_id = ? OR asaas_subscription_id = ? LIMIT 1' );
    $stmt->execute( [ $mp_id, $order_ref ] );
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Valida o order_token enviado via POST e retorna [order_ref, order_token, license] ou encerra com JSON.
 */
function wpaip_require_valid_order_request( PDO $db ): array {
    $order_token = trim( (string) ( $_POST['order_token'] ?? '' ) );
    $order_ref   = $order_token !== '' ? wpaip_verify_order_token( $order_token ) : null;
    if ( $order_ref === null ) {
        echo json_encode( [ 'success' => false, 'message' => 'Link do pedido inválido ou expirado.' ] );
        exit;
    }

    $order_lic = wpaip_find_order_license( $db, $order_ref );
    if ( ! $order_lic ) {
        echo json_encode( [ 'success' => false, 'message' => 'Pedido não localizado no servidor.' ] );
        exit;
    }

    return [ $order_ref, $order_token, $order_lic ];
}

/**
 * Constrói o payload de estado atual de um pedido (usado após verificação ou em sessão autorizada).
 */
function wpaip_build_order_state( PDO $db, string $order_ref, string $param_order, array $order_lic ): array {
    if ( str_starts_with( $order_ref, 'MP-PAY-' ) ) {
        $mp_id   = substr( $order_ref, 7 );
        $mp_info = MercadoPagoClient::get_payment( $mp_id );
        $mp_norm = $mp_info['success'] ? MercadoPagoClient::normalize_payment_status( $mp_info['status'] ) : 'UNKNOWN';

        if ( $mp_norm === 'PAID' ) {
            $is_renewal = ! empty( $order_lic['last_credited_ref'] ) && $order_lic['last_credited_ref'] !== $order_ref;
            activate_license_record( $db, $order_lic, $order_ref );
            $fresh_lic = find_license_by_key( $db, $order_lic['license_key'] ) ?: $order_lic;
            wpaip_deliver_license_email_once( $db, $fresh_lic, $order_ref, wpaip_server_base_url(), $is_renewal );

            return [
                'state'       => 'CONFIRMED',
                'license_key' => $order_lic['license_key'],
                'order_token' => $param_order,
            ];
        } elseif ( $mp_norm === 'FAILED' || $mp_norm === 'CANCELLED' ) {
            return [
                'state'       => 'FAILED',
                'message'     => 'Este pagamento PIX foi cancelado ou recusado (' . ( $mp_info['status'] ?? $mp_norm ) . ').',
                'order_token' => $param_order,
            ];
        } elseif ( $mp_info['success'] ) {
            $tx        = $mp_info['raw']['point_of_interaction']['transaction_data'] ?? [];
            $qr_code   = (string) ( $tx['qr_code'] ?? '' );
            $qr_base64 = (string) ( $tx['qr_code_base64'] ?? '' );
            $qr_url    = ( $qr_base64 === '' && $qr_code !== '' )
                ? ( 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode( $qr_code ) )
                : '';

            return [
                'state'       => 'PIX_PENDING',
                'payment_id'  => $order_ref,
                'order_token' => $param_order,
                'pix'         => [
                    'payload'      => $qr_code,
                    'encodedImage' => $qr_base64,
                    'qrCodeUrl'    => $qr_url,
                ],
            ];
        }

        return [
            'warning' => 'Não foi possível consultar este PIX no momento. Recarregue em alguns segundos ou tente novamente.',
        ];
    }

    sync_and_validate_license( $db, $order_lic );
    if ( ( $order_lic['status'] ?? '' ) === 'ACTIVE' ) {
        return [
            'state'       => 'CONFIRMED',
            'license_key' => $order_lic['license_key'],
            'order_token' => $param_order,
        ];
    }

    return [
        'state'       => 'FAILED',
        'message'     => 'Esta assinatura não está ativa no momento (status: ' . ( $order_lic['status'] ?? 'UNKNOWN' ) . ').',
        'order_token' => $param_order,
    ];
}

$mp_public_key   = trim( get_setting( 'mercadopago_public_key', '' ) );
$mp_access_token = trim( get_setting( 'mercadopago_access_token', '' ) );

// Processar Requisição AJAX / POST
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['action'] ) && $_POST['action'] === 'process_checkout' ) {
    header( 'Content-Type: application/json; charset=utf-8' );

    $name           = trim( $_POST['name'] ?? '' );
    $email          = filter_var( trim( $_POST['email'] ?? '' ), FILTER_VALIDATE_EMAIL );
    $cpfCnpj        = preg_replace( '/\D/', '', $_POST['cpfCnpj'] ?? '' );
    $phone          = preg_replace( '/\D/', '', $_POST['phone'] ?? '' );
    $payment_method = strtoupper( trim( $_POST['payment_method'] ?? 'PIX' ) );
    $plan_id        = (int) ( $_POST['plan_id'] ?? 0 );
    $renewal_key    = trim( $_POST['renewal_key'] ?? '' );

    if ( empty( $name ) || ! $email || ! in_array( strlen( $cpfCnpj ), [ 11, 14 ], true ) ) {
        echo json_encode( [ 'success' => false, 'message' => 'Por favor, preencha Nome Completo, E-mail e CPF (11 dígitos) ou CNPJ (14 dígitos) válidos.' ] );
        exit;
    }

    $db            = get_db_connection();
    $amount        = 49.90;
    $duration_days = 30;
    $plan_desc     = 'Licença WP AI Publisher';

    if ( $plan_id > 0 ) {
        $stmt = $db->prepare( "SELECT * FROM plans WHERE id = ? LIMIT 1" );
        $stmt->execute( [ $plan_id ] );
        $selected_plan = $stmt->fetch();
        if ( $selected_plan ) {
            $amount        = (float) $selected_plan['price'];
            $duration_days = max( 1, (int) ( $selected_plan['duration_days'] ?? 30 ) );
            $plan_desc     = 'Licença WP AI Publisher - ' . $selected_plan['name'];
        }
    }

    $generated_key = ! empty( $renewal_key )
        ? $renewal_key
        : ( 'WPAIP-' . strtoupper( bin2hex( random_bytes( 4 ) ) ) . '-' . strtoupper( bin2hex( random_bytes( 4 ) ) ) . '-' . strtoupper( bin2hex( random_bytes( 4 ) ) ) );

    // ── Fluxo Gateway: Mercado Pago ───────────────────────────────────────────
    if ( empty( $mp_access_token ) ) {
        echo json_encode( [ 'success' => false, 'message' => 'Mercado Pago não configurado. Verifique as credenciais no painel.' ] );
        exit;
    }

    $device_id = trim( $_POST['mp_device_id'] ?? '' );

    if ( $payment_method === 'PIX' ) {
        $mp_pix = MercadoPagoClient::create_pix_payment( [
            'amount'             => $amount,
            'name'               => $name,
            'cpf'                => $cpfCnpj,
            'email'              => $email,
            'description'        => $plan_desc,
            'external_reference' => $generated_key,
            'device_id'          => $device_id,
        ] );

        if ( ! $mp_pix['success'] ) {
            echo json_encode( [ 'success' => false, 'message' => $mp_pix['message'] ] );
            exit;
        }

        $charge_id         = (string) $mp_pix['payment_id'];
        $payment_id        = 'MP-PAY-' . $charge_id;
        $final_license_key = save_checkout_license( $db, $renewal_key, $generated_key, $email, 'PENDING', 'mercadopago', $charge_id, '', $payment_id, $duration_days );
        $order_token       = wpaip_make_order_token( $payment_id );
        wpaip_mark_order_verified( $payment_id );

        $qr_url = empty( $mp_pix['qr_base64'] )
            ? ( 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode( $mp_pix['qr_code'] ) )
            : '';

        echo json_encode( [
            'success'        => true,
            'gateway'        => 'mercadopago',
            'license_key'    => null,
            'status'         => 'PENDING',
            'payment_method' => 'PIX',
            'payment_id'     => $payment_id,
            'order_token'    => $order_token,
            'is_renewal'     => ! empty( $renewal_key ),
            'pix'            => [
                'payload'      => $mp_pix['qr_code'],
                'encodedImage' => $mp_pix['qr_base64'],
                'qrCodeUrl'    => $qr_url,
            ],
            'message'        => 'Cobrança PIX Mercado Pago gerada. Aguardando confirmação do pagamento...',
        ] );
        exit;

    } elseif ( $payment_method === 'CREDIT_CARD' ) {
        $card_token = trim( $_POST['mp_card_token'] ?? '' );
        if ( empty( $card_token ) ) {
            echo json_encode( [ 'success' => false, 'message' => 'Não foi possível tokenizar os dados do cartão no navegador. Verifique os campos e tente novamente.' ] );
            exit;
        }

        $is_https         = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' ) || ( ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https' );
        $current_page_url = ( $is_https ? 'https' : 'http' ) . '://' . ( $_SERVER['HTTP_HOST'] ?? 'localhost' ) . ( $_SERVER['REQUEST_URI'] ?? '/checkout.php' );

        $sub_res = MercadoPagoClient::create_subscription( [
            'amount'             => $amount,
            'duration_days'      => $duration_days,
            'email'              => $email,
            'card_token'         => $card_token,
            'description'        => $plan_desc,
            'external_reference' => $generated_key,
            'back_url'           => $current_page_url,
            'device_id'          => $device_id,
        ] );

        if ( ! $sub_res['success'] ) {
            echo json_encode( [ 'success' => false, 'message' => $sub_res['message'] ] );
            exit;
        }

        $sub_id            = (string) $sub_res['subscription_id'];
        $payment_id        = 'MP-SUB-' . $sub_id;
        $is_renewal_order  = ! empty( $renewal_key );
        $final_license_key = save_checkout_license( $db, $renewal_key, $generated_key, $email, 'ACTIVE', 'mercadopago', $sub_id, '', $payment_id, $duration_days, $payment_id );
        $order_token       = wpaip_make_order_token( $payment_id );
        wpaip_mark_order_verified( $payment_id );

        $fresh_lic = find_license_by_key( $db, $final_license_key );
        if ( $fresh_lic ) {
            wpaip_deliver_license_email_once( $db, $fresh_lic, $payment_id, wpaip_server_base_url(), $is_renewal_order );
        }

        echo json_encode( [
            'success'        => true,
            'gateway'        => 'mercadopago',
            'license_key'    => $final_license_key,
            'status'         => 'ACTIVE',
            'payment_method' => 'CREDIT_CARD',
            'payment_id'     => $payment_id,
            'order_token'    => $order_token,
            'is_renewal'     => ! empty( $renewal_key ),
            'message'        => 'Assinatura autorizada! Sua licença foi liberada.',
        ] );
        exit;
    } else {
        echo json_encode( [ 'success' => false, 'message' => 'Método de pagamento inválido.' ] );
        exit;
    }
}

// ── AJAX: Verificar Status do Pagamento ──────────────────────────────────────
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['action'] ) && $_POST['action'] === 'check_payment_status' ) {
    header( 'Content-Type: application/json; charset=utf-8' );

    $payment_id_check = trim( $_POST['payment_id'] ?? '' );

    if ( empty( $payment_id_check ) ) {
        echo json_encode( [ 'success' => false, 'status' => 'UNKNOWN' ] );
        exit;
    }

    // Se for pagamento gerado pelo Mercado Pago (identificador MP-PAY-...)
    if ( str_starts_with( $payment_id_check, 'MP-PAY-' ) ) {
        $mp_pay_id             = substr( $payment_id_check, 7 );
        $mp_status             = MercadoPagoClient::check_payment_status( $mp_pay_id );
        $confirmed             = ( $mp_status === 'PAID' );
        $license_key_output    = null;
        $requires_verification = false;

        if ( $confirmed ) {
            $db   = get_db_connection();
            $stmt = $db->prepare( "SELECT * FROM licenses WHERE gateway_reference_id = ? OR asaas_subscription_id = ? LIMIT 1" );
            $stmt->execute( [ $mp_pay_id, $payment_id_check ] );
            $lic = $stmt->fetch();
            if ( $lic ) {
                $is_renewal_order = ! empty( $lic['last_credited_ref'] ) && $lic['last_credited_ref'] !== $payment_id_check;
                activate_license_record( $db, $lic, $payment_id_check );
                $fresh_lic = find_license_by_key( $db, $lic['license_key'] ) ?: $lic;
                wpaip_deliver_license_email_once( $db, $fresh_lic, $payment_id_check, wpaip_server_base_url(), $is_renewal_order );

                if ( wpaip_is_order_verified( $payment_id_check ) ) {
                    $license_key_output = $lic['license_key'];
                } else {
                    $requires_verification = true;
                }
            }
        }

        echo json_encode( [
            'success'               => true,
            'confirmed'             => $confirmed,
            'status'                => $mp_status,
            'license_key'           => $license_key_output,
            'requires_verification' => $requires_verification,
        ] );
        exit;
    }

    echo json_encode( [ 'success' => false, 'status' => 'UNKNOWN' ] );
    exit;
}

// ── AJAX: Enviar Código OTP por E-mail para Desbloquear Pedido ───────────────
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['action'] ) && $_POST['action'] === 'request_order_code' ) {
    header( 'Content-Type: application/json; charset=utf-8' );
    $db = get_db_connection();
    list( $order_ref, $order_token, $order_lic ) = wpaip_require_valid_order_request( $db );

    if ( ! WpaipMailer::is_configured() ) {
        echo json_encode( [ 'success' => false, 'message' => 'Envio de e-mail não configurado no servidor. Recarregue a página.' ] );
        exit;
    }

    $email_input    = strtolower( trim( (string) ( $_POST['email'] ?? '' ) ) );
    $expected_email = strtolower( trim( (string) ( $order_lic['client_email'] ?? '' ) ) );
    if ( $email_input === '' || $expected_email === '' || ! hash_equals( $expected_email, $email_input ) ) {
        echo json_encode( [ 'success' => false, 'message' => 'O e-mail informado não corresponde ao titular deste pedido.' ] );
        exit;
    }

    $prev = $_SESSION['wpaip_order_otp'][ $order_ref ] ?? null;
    if ( is_array( $prev ) && ! empty( $prev['sent_at'] ) ) {
        $elapsed = time() - (int) $prev['sent_at'];
        if ( $elapsed < 60 ) {
            $wait = 60 - $elapsed;
            echo json_encode( [ 'success' => false, 'message' => "Aguarde {$wait}s antes de solicitar um novo código." ] );
            exit;
        }
    }

    $code     = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
    $mail_res = WpaipMailer::send_order_verification_code_email( (string) $order_lic['client_email'], $code );
    if ( empty( $mail_res['success'] ) ) {
        error_log( 'WpaipMailer OTP falhou para ' . $order_ref . ': ' . ( $mail_res['message'] ?? 'erro' ) );
        echo json_encode( [ 'success' => false, 'message' => 'Não foi possível enviar o código no momento. Tente novamente em instantes.' ] );
        exit;
    }

    $_SESSION['wpaip_order_otp'][ $order_ref ] = [
        'hash'       => password_hash( $code, PASSWORD_DEFAULT ),
        'expires_at' => time() + 900,
        'sent_at'    => time(),
        'attempts'   => 0,
    ];

    echo json_encode( [
        'success' => true,
        'message' => 'Código de 6 dígitos enviado para ' . wpaip_mask_email( (string) $order_lic['client_email'] ) . '. Confira sua caixa de entrada e o spam.',
    ] );
    exit;
}

// ── AJAX: Validar Código OTP do Pedido ───────────────────────────────────────
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['action'] ) && $_POST['action'] === 'verify_order_code' ) {
    header( 'Content-Type: application/json; charset=utf-8' );
    $db = get_db_connection();
    list( $order_ref, $order_token, $order_lic ) = wpaip_require_valid_order_request( $db );

    $code_input = preg_replace( '/\D/', '', (string) ( $_POST['code'] ?? '' ) );
    $otp        = $_SESSION['wpaip_order_otp'][ $order_ref ] ?? null;

    if ( ! is_array( $otp ) || empty( $otp['hash'] ) || time() > (int) ( $otp['expires_at'] ?? 0 ) ) {
        unset( $_SESSION['wpaip_order_otp'][ $order_ref ] );
        echo json_encode( [ 'success' => false, 'expired' => true, 'message' => 'O código expirou ou ainda não foi solicitado. Envie um novo código.' ] );
        exit;
    }

    if ( strlen( $code_input ) !== 6 || ! password_verify( $code_input, (string) $otp['hash'] ) ) {
        $attempts = (int) ( $otp['attempts'] ?? 0 ) + 1;
        if ( $attempts >= 5 ) {
            unset( $_SESSION['wpaip_order_otp'][ $order_ref ] );
            echo json_encode( [
                'success' => false,
                'locked'  => true,
                'message' => 'Limite de 5 tentativas excedido. Solicite um novo código.',
            ] );
            exit;
        }
        $_SESSION['wpaip_order_otp'][ $order_ref ]['attempts'] = $attempts;
        $left = 5 - $attempts;
        echo json_encode( [
            'success' => false,
            'message' => "Código incorreto. Restam {$left} tentativa(s).",
        ] );
        exit;
    }

    unset( $_SESSION['wpaip_order_otp'][ $order_ref ] );
    wpaip_mark_order_verified( $order_ref );
    $state = wpaip_build_order_state( $db, $order_ref, $order_token, $order_lic );

    if ( isset( $state['warning'] ) ) {
        echo json_encode( [ 'success' => false, 'message' => $state['warning'] ] );
        exit;
    }

    echo json_encode( [ 'success' => true, 'order_state' => $state ] );
    exit;
}

// ── AJAX: Confirmação Simples de E-mail (Fallback sem SMTP) ──────────────────
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['action'] ) && $_POST['action'] === 'verify_order_email' ) {
    header( 'Content-Type: application/json; charset=utf-8' );
    $db = get_db_connection();
    list( $order_ref, $order_token, $order_lic ) = wpaip_require_valid_order_request( $db );

    if ( WpaipMailer::is_configured() ) {
        echo json_encode( [ 'success' => false, 'message' => 'Verificação por código de e-mail obrigatória. Recarregue a página.' ] );
        exit;
    }

    $attempt_state = $_SESSION['wpaip_email_attempts'][ $order_ref ] ?? [ 'count' => 0, 'until' => 0 ];
    if ( ! empty( $attempt_state['until'] ) && time() < (int) $attempt_state['until'] ) {
        echo json_encode( [ 'success' => false, 'message' => 'Muitas tentativas incorretas. Aguarde alguns minutos.' ] );
        exit;
    }

    $email_input    = strtolower( trim( (string) ( $_POST['email'] ?? '' ) ) );
    $expected_email = strtolower( trim( (string) ( $order_lic['client_email'] ?? '' ) ) );
    if ( $email_input === '' || $expected_email === '' || ! hash_equals( $expected_email, $email_input ) ) {
        $count = (int) ( $attempt_state['count'] ?? 0 ) + 1;
        $_SESSION['wpaip_email_attempts'][ $order_ref ] = [
            'count' => $count >= 5 ? 0 : $count,
            'until' => $count >= 5 ? ( time() + 600 ) : 0,
        ];
        echo json_encode( [ 'success' => false, 'message' => 'O e-mail informado não corresponde ao titular deste pedido.' ] );
        exit;
    }

    unset( $_SESSION['wpaip_email_attempts'][ $order_ref ] );

    if ( wpaip_license_has_activation( $db, (int) $order_lic['id'] ) ) {
        $raw_key    = (string) ( $order_lic['license_key'] ?? '' );
        $masked_key = strlen( $raw_key ) > 14
            ? ( substr( $raw_key, 0, 10 ) . '-****-****-' . substr( $raw_key, -4 ) )
            : '****';
        echo json_encode( [
            'success'        => true,
            'activated_lock' => true,
            'masked_key'     => $masked_key,
            'message'        => 'Esta licença já está ativada em um site WordPress. Sem envio de código SMTP configurado, a chave completa e o download ficam ocultos após a primeira ativação.',
        ] );
        exit;
    }

    wpaip_mark_order_verified( $order_ref );
    $state = wpaip_build_order_state( $db, $order_ref, $order_token, $order_lic );
    if ( isset( $state['warning'] ) ) {
        echo json_encode( [ 'success' => false, 'message' => $state['warning'] ] );
        exit;
    }

    echo json_encode( [ 'success' => true, 'order_state' => $state ] );
    exit;
}

// ── GET: Carregar Dados e Planos ──────────────────────────────────────────────
$db    = get_db_connection();
$plans = $db->query( "SELECT * FROM plans ORDER BY price ASC" )->fetchAll();

// ── GET: Retomada de pedido existente (?order=...) ───────────────────────────
$initial_order_state = null;
$order_warning       = '';
$param_order         = trim( (string) ( $_GET['order'] ?? '' ) );

if ( $param_order !== '' ) {
    $order_ref = wpaip_verify_order_token( $param_order );
    if ( $order_ref === null ) {
        $order_warning = 'Link do pedido inválido ou expirado. Você pode iniciar um novo pedido abaixo.';
    } else {
        $order_lic = wpaip_find_order_license( $db, $order_ref );
        if ( ! $order_lic ) {
            $order_warning = 'Pedido não localizado no servidor. Você pode iniciar um novo pedido abaixo.';
        } elseif ( ! wpaip_is_order_verified( $order_ref ) ) {
            $initial_order_state = [
                'state'          => WpaipMailer::is_configured() ? 'VERIFY_EMAIL_CODE' : 'VERIFY_EMAIL_SIMPLE',
                'order_token'    => $param_order,
                'email_hint'     => wpaip_mask_email( (string) ( $order_lic['client_email'] ?? '' ) ),
                'has_activation' => wpaip_license_has_activation( $db, (int) $order_lic['id'] ),
            ];
        } else {
            $resolved = wpaip_build_order_state( $db, $order_ref, $param_order, $order_lic );
            if ( isset( $resolved['warning'] ) ) {
                $order_warning = $resolved['warning'];
            } else {
                $initial_order_state = $resolved;
            }
        }
    }
}

// Verificar se veio com chave de licença para renovação
$param_key       = trim( $_GET['key'] ?? $_GET['license_key'] ?? '' );
$renewal_license = null;

if ( ! empty( $param_key ) ) {
    $stmt = $db->prepare( "SELECT * FROM licenses WHERE license_key = ? LIMIT 1" );
    $stmt->execute( [ $param_key ] );
    $renewal_license = $stmt->fetch();
}

// ── Parâmetros pré-preenchidos vindos da Landing Page ────────────────────────
$prefill_name           = htmlspecialchars( trim( $_GET['name']    ?? '' ), ENT_QUOTES, 'UTF-8' );
$prefill_email          = filter_var( trim( $_GET['email']   ?? '' ), FILTER_SANITIZE_EMAIL );
$prefill_cpf            = preg_replace( '/\D/', '', $_GET['cpfCnpj'] ?? '' );
$prefill_phone          = preg_replace( '/\D/', '', $_GET['phone']   ?? '' );
$prefill_plan_id        = (int) ( $_GET['plan_id'] ?? 0 );
$raw_prefill_method     = strtoupper( trim( (string) ( $_GET['payment_method'] ?? '' ) ) );
$prefill_payment_method = in_array( $raw_prefill_method, [ 'PIX', 'CREDIT_CARD' ], true ) ? $raw_prefill_method : '';


$first_price      = ! empty( $plans[0]['price'] ) ? number_format( (float) $plans[0]['price'], 2, ',', '.' ) : '49,90';
$first_days       = ! empty( $plans[0]['duration_days'] ) ? (int) $plans[0]['duration_days'] : 30;
$selected_plan_id = (int) ( $plans[0]['id'] ?? 0 );
if ( $prefill_plan_id > 0 && ! empty( $plans ) ) {
    foreach ( $plans as $pl ) {
        if ( (int) $pl['id'] === $prefill_plan_id ) {
            $selected_plan_id = (int) $pl['id'];
            $first_price      = number_format( (float) $pl['price'], 2, ',', '.' );
            $first_days       = (int) ( $pl['duration_days'] ?? 30 );
            break;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $renewal_license ? 'Renovação de Licença' : 'Checkout'; ?> — Post Fácil I.A.</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Syne:wght@700;800&display=swap" rel="stylesheet">
    <script src="https://sdk.mercadopago.com/js/v2"></script>
    <script src="https://www.mercadopago.com/v2/security.js" view="checkout"></script>
    <style>
        :root {
            --bg-color: #07060c;
            --card-bg: #110e1b;
            --card-elevated: #171326;
            --input-bg: #0c0a14;
            --accent: #7c3aed;
            --accent-2: #ec4899;
            --accent-hover: #6d28d9;
            --text-main: #f8fafc;
            --text-sub: #94a3b8;
            --border-color: rgba(167, 139, 250, 0.2);
            --success: #10b981;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', sans-serif; }
        body {
            background:
                radial-gradient(circle at 12% 14%, rgba(124, 58, 237, 0.18), transparent 42%),
                radial-gradient(circle at 88% 85%, rgba(236, 72, 153, 0.12), transparent 40%),
                var(--bg-color);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 28px 16px;
        }

        .container {
            width: 100%;
            max-width: 1020px;
            display: grid;
            grid-template-columns: 1.02fr 1.12fr;
            gap: 26px;
            align-items: start;
        }
        @media (max-width: 860px) { .container { grid-template-columns: 1fr; } }

        .card {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 20px;
            padding: 30px;
            box-shadow: 0 24px 60px rgba(0,0,0,0.5);
        }

        .product-summary { display: flex; flex-direction: column; gap: 20px; }
        .brand-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #c4b5fd;
            background: rgba(124, 58, 237, 0.14);
            border: 1px solid rgba(124, 58, 237, 0.35);
            padding: 5px 12px;
            border-radius: 999px;
            width: fit-content;
        }
        .product-title {
            font-family: 'Syne', sans-serif;
            font-size: 28px;
            font-weight: 800;
            line-height: 1.15;
            color: #fff;
            margin-top: 12px;
            margin-bottom: 8px;
        }
        .product-title span {
            background: linear-gradient(135deg, #a78bfa, #f472b6);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .price-box {
            padding: 18px 20px;
            background: linear-gradient(135deg, rgba(124, 58, 237, 0.14), rgba(236, 72, 153, 0.07));
            border: 1px solid rgba(167, 139, 250, 0.3);
            border-radius: 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .price { font-family: 'Syne', sans-serif; font-size: 34px; font-weight: 800; color: #fff; line-height: 1; }
        .price-cycle { font-size: 12px; color: #c4b5fd; font-weight: 600; margin-top: 4px; }
        .price-badge {
            font-size: 11px;
            font-weight: 700;
            color: #6ee7b7;
            background: rgba(16, 185, 129, 0.12);
            border: 1px solid rgba(16, 185, 129, 0.35);
            padding: 5px 10px;
            border-radius: 999px;
        }

        .llm-section-title {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.07em;
            color: #c4b5fd;
            margin-bottom: 10px;
        }
        .llm-grid {
            display: grid;
            gap: 8px;
        }
        .llm-item {
            background: var(--card-elevated);
            border: 1px solid rgba(255,255,255,0.07);
            border-radius: 11px;
            padding: 10px 13px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }
        .llm-name { font-size: 13px; font-weight: 700; color: #f8fafc; }
        .llm-models { font-size: 11.5px; color: var(--text-sub); text-align: right; }
        @media (max-width: 500px) {
            .llm-item { flex-direction: column; align-items: flex-start; }
            .llm-models { text-align: left; }
        }

        .features-list { list-style: none; display: grid; gap: 9px; }
        .features-list li { font-size: 13.5px; color: #cbd5e1; display: flex; align-items: flex-start; gap: 9px; line-height: 1.4; }
        .features-list li::before { content: "✓"; color: var(--success); font-weight: 800; flex-shrink: 0; }

        .summary-footer {
            border-top: 1px solid rgba(255,255,255,0.08);
            padding-top: 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            font-size: 12px;
            color: var(--text-sub);
        }
        .summary-footer a { color: #c4b5fd; text-decoration: none; font-weight: 600; }
        .summary-footer a:hover { text-decoration: underline; }

        /* Banner de Renovação */
        .renewal-banner {
            background: rgba(124, 58, 237, 0.14);
            border: 1px solid rgba(124, 58, 237, 0.4);
            border-radius: 14px;
            padding: 14px 16px;
            margin-bottom: 20px;
            text-align: center;
        }
        .renewal-title { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #c4b5fd; margin-bottom: 4px; }
        .renewal-key { font-size: 15px; font-family: monospace; font-weight: 800; color: #fff; }

        /* Seletor Visual de Planos */
        .plans-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 20px; }
        @media (max-width: 520px) { .plans-grid { grid-template-columns: 1fr; } }
        .plan-card {
            background: var(--card-elevated);
            border: 2px solid rgba(167, 139, 250, 0.15);
            border-radius: 12px;
            padding: 13px 10px;
            text-align: center;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            min-height: 104px;
            transition: border-color .2s, transform .15s, background .2s;
        }
        .plan-card:hover { border-color: rgba(167, 139, 250, 0.55); transform: translateY(-2px); }
        .plan-card.selected {
            border-color: var(--accent);
            background: rgba(124, 58, 237, 0.22);
            box-shadow: 0 0 20px rgba(124, 58, 237, 0.32);
        }
        .plan-badge {
            font-size: 10px; font-weight: 700; text-transform: uppercase; color: #c4b5fd;
            background: rgba(124, 58, 237, 0.3); padding: 3px 8px; border-radius: 999px; margin-bottom: 6px;
        }
        .plan-name { font-size: 12px; font-weight: 700; color: #fff; margin-bottom: 6px; line-height: 1.25; }
        .plan-price { display: flex; align-items: baseline; gap: 3px; justify-content: center; }
        .plan-price .currency { font-size: 11px; color: #a78bfa; font-weight: 600; }
        .plan-price .amount { font-size: 16px; font-weight: 800; color: #34d399; }

        .form-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        @media (max-width: 520px) { .form-row-2 { grid-template-columns: 1fr; } }

        .form-group { margin-bottom: 15px; }
        label { display: block; font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-sub); margin-bottom: 7px; }
        input, select {
            width: 100%;
            padding: 13px 14px;
            background: var(--input-bg);
            border: 1px solid rgba(148, 163, 184, 0.2);
            border-radius: 10px;
            color: #fff;
            font-size: 14px;
            outline: none;
            transition: border-color .2s, box-shadow .2s;
        }
        input:focus, select:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.2); }

        .payment-section {
            margin-bottom: 16px;
            padding: 12px;
            border-radius: 12px;
            border: 1px solid transparent;
            background: rgba(255, 255, 255, 0.02);
            transition: border-color .2s, background .2s;
        }
        .payment-section.needs-choice {
            border-color: rgba(245, 158, 11, 0.55);
            background: rgba(245, 158, 11, 0.06);
        }
        .payment-tabs { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .tab-btn {
            padding: 9px 12px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(148, 163, 184, 0.22);
            border-radius: 9px;
            color: var(--text-sub);
            font-weight: 600;
            font-size: 12.5px;
            cursor: pointer;
            text-align: center;
            transition: .2s;
        }
        .tab-btn:hover { border-color: rgba(167, 139, 250, 0.45); color: #e2e8f0; }
        .tab-btn.active {
            background: rgba(124, 58, 237, 0.22);
            color: #fff;
            border-color: rgba(167, 139, 250, 0.8);
            box-shadow: 0 0 0 2px rgba(124, 58, 237, 0.2);
        }
        .payment-prompt {
            display: none;
            margin-top: 8px;
            font-size: 12px;
            color: #fcd34d;
            font-weight: 600;
        }
        .payment-section.needs-choice .payment-prompt { display: block; }

        .method-hint {
            font-size: 12px;
            color: var(--text-sub);
            background: rgba(255,255,255,0.03);
            border: 1px solid rgba(255,255,255,0.07);
            border-radius: 10px;
            padding: 9px 12px;
            margin-top: 10px;
            line-height: 1.45;
        }

        .btn-submit {
            width: 100%;
            padding: 16px;
            background: linear-gradient(135deg, var(--accent), var(--accent-2));
            border: none;
            border-radius: 12px;
            color: #fff;
            font-size: 15.5px;
            font-weight: 800;
            cursor: pointer;
            transition: transform .15s, opacity .2s;
            box-shadow: 0 10px 26px rgba(124, 58, 237, 0.35);
        }
        .btn-submit:hover { opacity: 0.94; transform: translateY(-1px); }
        .btn-submit:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }

        .alert-error {
            background: rgba(239, 68, 68, 0.12);
            border: 1px solid rgba(239, 68, 68, 0.5);
            color: #fca5a5;
            padding: 13px 14px;
            border-radius: 10px;
            font-size: 13px;
            margin-bottom: 18px;
            display: none;
            line-height: 1.45;
        }

        .result-box { display: none; text-align: center; }
        .key-display {
            background: var(--input-bg);
            border: 2px dashed rgba(167, 139, 250, 0.55);
            padding: 16px;
            border-radius: 12px;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 17px;
            font-weight: 800;
            color: #c4b5fd;
            margin: 14px 0;
            word-break: break-all;
        }
        .btn-copy, .btn-action-sec, .btn-action-pri {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            width: 100%;
            padding: 13px 16px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: .15s;
        }
        .btn-copy, .btn-action-sec {
            background: var(--card-elevated);
            border: 1px solid var(--border-color);
            color: #f8fafc;
        }
        .btn-copy:hover, .btn-action-sec:hover { border-color: #a78bfa; }
        .btn-action-pri {
            background: linear-gradient(135deg, #10b981, #059669);
            border: none;
            color: #fff;
            box-shadow: 0 8px 22px rgba(16, 185, 129, 0.3);
        }
        .btn-action-pri:hover { opacity: 0.94; transform: translateY(-1px); }

        .post-actions { display: grid; gap: 10px; margin-top: 14px; }
        .quick-steps {
            margin-top: 18px;
            text-align: left;
            background: var(--card-elevated);
            border: 1px solid rgba(255,255,255,0.08);
            border-radius: 12px;
            padding: 14px 16px;
            font-size: 12.5px;
            color: #cbd5e1;
            line-height: 1.55;
        }
        .quick-steps strong { color: #fff; }
        .pix-qr { width: 200px; height: 200px; margin: 14px auto; border-radius: 12px; background: #fff; padding: 10px; }
        .mp-field-box { width: 100%; height: 46px; padding: 0 14px; background: var(--input-bg); border: 1px solid rgba(148, 163, 184, 0.2); border-radius: 10px; display: flex; align-items: center; }
        .mp-field-box iframe { width: 100% !important; height: 100% !important; }
    </style>
</head>
<body>

<div class="container">
    <!-- Produto / Resumo Real -->
    <div class="card product-summary">
        <div>
            <div class="brand-pill">✦ Post Fácil I.A. · Plugin WordPress</div>
            <h1 class="product-title">Publicação com I.A. <span>sem limites</span></h1>
            <p style="color: var(--text-sub); font-size: 14px; line-height: 1.55;">
                Gere matérias completas com pesquisa, estilo editorial e imagem de capa direto no editor do WordPress usando sua própria chave de API (BYOK — sem custo intermediário nosso).
            </p>
        </div>

        <div class="price-box">
            <div>
                <div class="price" id="display-price">R$ <?php echo $first_price; ?></div>
                <div class="price-cycle" id="display-cycle">Acesso de <?php echo (int) $first_days; ?> dias · 1 domínio</div>
            </div>
            <span class="price-badge">Ativação imediata</span>
        </div>

        <div>
            <div class="llm-section-title">LLMs e Modelos Reais Aceitos no Plugin</div>
            <div class="llm-grid">
                <div class="llm-item">
                    <span class="llm-name">OpenAI (Texto &amp; Imagem)</span>
                    <span class="llm-models">GPT-6.3 Astra · GPT-6.2 Sol · GPT-5.6 · GPT-4.1 · o3 · GPT Image 2</span>
                </div>
                <div class="llm-item">
                    <span class="llm-name">Google Gemini</span>
                    <span class="llm-models">Gemini 3.8 / 3.6 Flash · 3.5 Lite · 3.1 Pro · Google Search · Image</span>
                </div>
                <div class="llm-item">
                    <span class="llm-name">Anthropic Claude</span>
                    <span class="llm-models">Claude Sonnet 5.5 · Opus 5.5 · Haiku 5.5 · Sonnet 4.5</span>
                </div>
                <div class="llm-item">
                    <span class="llm-name">DeepSeek &amp; Cloudflare AI</span>
                    <span class="llm-models">DeepSeek Flash (V4.1) · V4 Pro · Llama 3.3 70B · DeepSeek R1</span>
                </div>
                <div class="llm-item">
                    <span class="llm-name">Imagens Extra &amp; Grátis</span>
                    <span class="llm-models">Pollinations (Grátis) · Hugging Face FLUX · Poe · APIFrame Midjourney</span>
                </div>
            </div>
        </div>

        <ul class="features-list">
            <li>Download imediato do arquivo <strong>postfacil-ia.zip</strong> e guia passo a passo após pagar</li>
            <li>Editor Clássico e Gutenberg + leitura automática de links de referência</li>
            <li>Criptografia local das suas chaves de API dentro do seu WordPress</li>
        </ul>

        <div class="summary-footer">
            <span>Pagamento processado via <strong>Mercado Pago</strong></span>
            <a href="tutorial.php" target="_blank" rel="noopener">Ver tutorial de instalação →</a>
        </div>
    </div>

    <!-- Formulário de Checkout -->
    <div class="card">
        <div id="checkout-form-container">

            <?php if ( $renewal_license ): ?>
                <div class="renewal-banner">
                    <div class="renewal-title">Renovação de Licença Existente</div>
                    <div class="renewal-key"><?php echo esc_html( $renewal_license['license_key'] ); ?></div>
                </div>
            <?php endif; ?>

            <h2 style="font-family:'Syne',sans-serif; font-size: 21px; margin-bottom: 16px;">
                <?php echo $renewal_license ? 'Selecione o Plano de Renovação' : 'Finalize sua Assinatura'; ?>
            </h2>

            <div id="alert-error" class="alert-error"<?php echo $order_warning !== '' ? ' style="display:block;"' : ''; ?>><?php echo $order_warning !== '' ? esc_html( $order_warning ) : ''; ?></div>

            <form id="checkout-form">
                <input type="hidden" name="action" value="process_checkout">
                <?php if ( $renewal_license ): ?>
                    <input type="hidden" name="renewal_key" value="<?php echo esc_html( $renewal_license['license_key'] ); ?>">
                <?php endif; ?>

                <?php if ( ! empty( $plans ) ): ?>
                    <label>1. Escolha o Ciclo</label>
                    <div class="plans-grid">
                        <?php foreach ( $plans as $p ): ?>
                            <div class="plan-card <?php echo (int) $p['id'] === (int) $selected_plan_id ? 'selected' : ''; ?>"
                                 onclick="selectPlanCard(this, <?php echo (int) $p['id']; ?>, '<?php echo number_format( (float) $p['price'], 2, '.', '' ); ?>', <?php echo (int) $p['duration_days']; ?>)">
                                <div class="plan-badge"><?php echo (int) $p['duration_days']; ?> dias</div>
                                <div class="plan-name"><?php echo esc_html( $p['name'] ); ?></div>
                                <div class="plan-price">
                                    <span class="currency">R$</span>
                                    <span class="amount"><?php echo number_format( (float) $p['price'], 2, ',', '.' ); ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" id="plan_id" name="plan_id" value="<?php echo (int) $selected_plan_id; ?>">
                <?php endif; ?>

                <div id="payment-method-box" class="payment-section">
                    <label style="margin-bottom: 8px;">2. Forma de Pagamento</label>
                    <div class="payment-tabs">
                        <button type="button" class="tab-btn" data-method="PIX" onclick="setPaymentMethod('PIX')">⚡ PIX (por ciclo)</button>
                        <button type="button" class="tab-btn" data-method="CREDIT_CARD" onclick="setPaymentMethod('CREDIT_CARD')">💳 Cartão (recorrente)</button>
                    </div>
                    <input type="hidden" id="payment_method" name="payment_method" value="">
                    <div id="payment-prompt" class="payment-prompt">Escolha PIX ou Cartão acima para continuar.</div>
                    <div id="pix-hint" class="method-hint" style="display: none;">
                        <strong>PIX por ciclo:</strong> pagamento único do período escolhido, com liberação imediata e sem débito automático.
                    </div>
                    <div id="card-hint" class="method-hint" style="display: none;">
                        <strong>Assinatura recorrente no cartão:</strong> cobrança automática pelo Mercado Pago a cada ciclo do plano selecionado.
                    </div>
                </div>

                <label>3. Seus Dados</label>
                <div class="form-group">
                    <label for="name">Nome Completo</label>
                    <input type="text" id="name" name="name" required placeholder="Seu nome completo" value="<?php echo $prefill_name; ?>">
                </div>

                <div class="form-group">
                    <label for="email">E-mail de Recebimento da Licença</label>
                    <input type="email" id="email" name="email" required value="<?php echo $renewal_license ? esc_html( $renewal_license['client_email'] ) : $prefill_email; ?>" placeholder="seu@email.com" <?php echo $renewal_license ? 'readonly style="background: rgba(124, 58, 237, 0.12); color: #c4b5fd;"' : ''; ?>>
                </div>

                <div class="form-row-2">
                    <div class="form-group">
                        <label for="cpfCnpj">CPF ou CNPJ</label>
                        <input type="text" id="cpfCnpj" name="cpfCnpj" required placeholder="000.000.000-00" value="<?php echo $prefill_cpf; ?>">
                    </div>
                    <div class="form-group">
                        <label for="phone">WhatsApp / Telefone</label>
                        <input type="text" id="phone" name="phone" placeholder="(00) 90000-0000" value="<?php echo $prefill_phone; ?>">
                    </div>
                </div>

                <div id="card-fields" style="display: none;">
                    <input type="hidden" id="mp_card_token" name="mp_card_token" value="">
                    <input type="hidden" id="mp_device_id" name="mp_device_id" value="">
                    <div class="form-group">
                        <label>Número do Cartão</label>
                        <div id="mp-cardNumber" class="mp-field-box"></div>
                    </div>
                    <div class="form-group">
                        <label for="card_holder">Nome Impresso no Cartão</label>
                        <input type="text" id="card_holder" name="card_holder" placeholder="Como aparece no cartão" autocomplete="cc-name">
                    </div>
                    <div class="form-row-2">
                        <div class="form-group">
                            <label>Validade (MM/AA)</label>
                            <div id="mp-expirationDate" class="mp-field-box"></div>
                        </div>
                        <div class="form-group">
                            <label>CVV</label>
                            <div id="mp-securityCode" class="mp-field-box"></div>
                        </div>
                    </div>
                </div>

                <button type="submit" id="btn-pay" class="btn-submit">
                    <?php echo $renewal_license ? 'Renovar Licença por R$ ' . $first_price : 'Pagar R$ ' . $first_price; ?>
                </button>
            </form>
        </div>

        <!-- Resultado pós-submit -->
        <div id="result-box" class="result-box">

            <!-- Estado: PIX pendente (QR Code) -->
            <div id="pix-pending-area" style="display:none;">
                <h2 style="font-family:'Syne',sans-serif; font-size: 21px; color: #c4b5fd; margin-bottom: 6px;">Escaneie o PIX para liberar</h2>
                <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 14px;">Assim que o pagamento for compensado, sua chave, o botão para baixar o plugin e o tutorial aparecerão automaticamente aqui.</p>

                <img id="pix-image" class="pix-qr" src="" alt="QR Code PIX">

                <div style="margin-top: 10px;">
                    <input type="text" id="pix-payload" readonly style="font-size: 11px; text-align: center; cursor: pointer;" onclick="this.select()">
                    <button type="button" class="btn-copy" style="margin-top: 8px;" onclick="copyPixPayload(this)">Copiar Código PIX Copia e Cola</button>
                </div>

                <div id="pix-status-msg" style="margin-top: 18px; font-size: 13px; color: var(--text-sub); display:flex; align-items:center; justify-content:center; gap:8px;">
                    <span id="pix-spinner" style="display:inline-block; width:14px; height:14px; border:2px solid #7c3aed; border-top-color:transparent; border-radius:50%; animation: spin 0.8s linear infinite;"></span>
                    Aguardando confirmação automática do pagamento...
                </div>

                <p style="margin-top: 10px; font-size: 12px; color: var(--text-sub); line-height: 1.45;">
                    Este PIX expira em cerca de 35 minutos. Após o pagamento, se o Mercado Pago enviar algum lembrete atrasado por e-mail, pode ignorar.
                </p>

                <div style="margin-top: 16px; display:flex; gap:10px; justify-content:center; flex-wrap:wrap;">
                    <button type="button" class="btn-action-sec" style="width:auto; padding:9px 14px; font-size:12.5px;" onclick="copyOrderLink(this)">🔗 Copiar link deste pedido</button>
                    <a href="checkout.php" onclick="clearCheckoutDraft()" class="btn-action-sec" style="width:auto; padding:9px 14px; font-size:12.5px;">Nova compra</a>
                </div>
            </div>

            <!-- Estado: Pagamento Confirmado -->
            <div id="payment-confirmed-area" style="display:none;">
                <div style="display:inline-block; padding:5px 12px; border-radius:999px; background:rgba(16,185,129,0.14); border:1px solid rgba(16,185,129,0.4); color:#6ee7b7; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; margin-bottom:10px;">
                    ✓ Pagamento Confirmado
                </div>
                <h2 style="font-family:'Syne',sans-serif; font-size: 23px; color: #fff; margin-bottom: 6px;">
                    <?php echo $renewal_license ? 'Licença Renovada!' : 'Tudo pronto para começar!'; ?>
                </h2>
                <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 12px;">
                    <?php echo $renewal_license ? 'Sua licença já foi renovada no servidor.' : 'Copie sua chave abaixo, baixe o plugin e siga o tutorial de instalação:'; ?>
                </p>

                <div class="key-display" id="generated-key"></div>

                <div class="post-actions">
                    <button type="button" class="btn-copy" onclick="copyKey(this)">🔑 Copiar Chave de Licença</button>
                    <a id="download-plugin-link" href="#" class="btn-action-pri">⬇ Baixar Plugin WordPress (postfacil-ia.zip)</a>
                    <a id="tutorial-link" href="tutorial.php" target="_blank" rel="noopener" class="btn-action-sec">📖 Abrir Tutorial de Instalação e Uso</a>
                </div>

                <div class="quick-steps">
                    <strong>Resumo rápido:</strong><br>
                    1. Baixe o arquivo <code style="color:#c4b5fd;">postfacil-ia.zip</code> no botão verde acima.<br>
                    2. No WordPress, acesse <strong>Plugins &gt; Adicionar novo &gt; Enviar plugin</strong> e ative.<br>
                    3. Abra <strong>POST FÁCIL</strong> no menu, cole sua chave e conecte uma API (Gemini, OpenAI, Claude, DeepSeek ou Cloudflare).
                </div>

                <p style="margin-top: 12px; font-size: 11.5px; color: var(--text-sub); line-height: 1.45;">
                    Obs.: caso receba algum e-mail atrasado do Mercado Pago pedindo pagamento após esta confirmação, pode desconsiderar.
                </p>

                <div style="margin-top: 14px;">
                    <a href="checkout.php" onclick="clearCheckoutDraft()" style="font-size:12.5px; color:var(--text-sub); text-decoration:underline;">Fazer uma nova compra</a>
                </div>
            </div>

            <!-- Estado: Confirmação de titularidade por e-mail / código OTP -->
            <div id="order-verify-area" style="display:none; text-align:left;">
                <div style="text-align:center; margin-bottom:18px;">
                    <div style="display:inline-block; padding:5px 12px; border-radius:999px; background:rgba(124,58,237,0.16); border:1px solid rgba(167,139,250,0.45); color:#c4b5fd; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; margin-bottom:10px;">
                        🔐 Acesso Protegido
                    </div>
                    <h2 style="font-family:'Syne',sans-serif; font-size:21px; color:#fff; margin-bottom:6px;">Confirme que este pedido é seu</h2>
                    <p id="verify-subtitle" style="font-size:13px; color:var(--text-sub); line-height:1.5;"></p>
                </div>

                <div id="verify-alert" class="alert-error" style="margin-bottom:14px;"></div>

                <div id="verify-activated-lock" style="display:none; background:rgba(245,158,11,0.1); border:1px solid rgba(245,158,11,0.35); border-radius:12px; padding:16px; text-align:center; margin-bottom:14px;">
                    <div style="font-size:12px; font-weight:700; color:#fcd34d; margin-bottom:6px;">Licença já vinculada a um site</div>
                    <div class="key-display" id="verify-masked-key" style="font-size:14px; padding:10px; margin:8px 0;"></div>
                    <p id="verify-activated-msg" style="font-size:12.5px; color:var(--text-sub); line-height:1.45;"></p>
                </div>

                <form id="verify-email-form" style="margin-bottom:8px;">
                    <div class="form-group">
                        <label for="verify-email-input">E-mail da Compra</label>
                        <input type="email" id="verify-email-input" required placeholder="Digite o e-mail completo usado no pedido" autocomplete="email">
                    </div>
                    <button type="submit" id="btn-verify-email" class="btn-submit">Enviar Código de Verificação</button>
                </form>

                <form id="verify-code-form" style="display:none;">
                    <div class="form-group">
                        <label for="verify-code-input">Código de 6 Dígitos</label>
                        <input type="text" id="verify-code-input" inputmode="numeric" maxlength="6" placeholder="000000" autocomplete="one-time-code" style="text-align:center; font-size:22px; font-weight:800; letter-spacing:8px;">
                    </div>
                    <button type="submit" id="btn-verify-code" class="btn-submit">Validar Código e Acessar</button>
                    <button type="button" class="btn-action-sec" style="margin-top:10px;" onclick="resetVerifyCodeStep()">Reenviar código ou alterar e-mail</button>
                </form>

                <div style="margin-top:16px; text-align:center;">
                    <a href="checkout.php" onclick="clearCheckoutDraft()" style="font-size:12.5px; color:var(--text-sub); text-decoration:underline;">Fazer uma nova compra</a>
                </div>
            </div>

            <!-- Estado: Pedido expirado/cancelado ao reabrir link -->
            <div id="order-failed-area" style="display:none;">
                <h2 style="font-family:'Syne',sans-serif; font-size: 21px; color: #fca5a5; margin-bottom: 8px;">Pedido indisponível</h2>
                <p id="order-failed-msg" style="font-size: 13.5px; color: var(--text-sub); margin-bottom: 18px;"></p>
                <a href="checkout.php" onclick="clearCheckoutDraft()" class="btn-submit" style="display:inline-block; text-decoration:none;">Fazer novo pedido</a>
            </div>

        </div>
    </div>
</div>

<style>
    @keyframes spin { to { transform: rotate(360deg); } }
</style>

<script>
    const isRenewal         = <?php echo $renewal_license ? 'true' : 'false'; ?>;
    const mpPublicKey       = <?php echo json_encode( $mp_public_key ); ?>;
    const initialOrderState    = <?php echo json_encode( $initial_order_state ); ?>;
    const prefillPaymentMethod = <?php echo json_encode( $prefill_payment_method ); ?>;
    const hasUrlPrefill        = <?php echo ( $prefill_plan_id > 0 || $prefill_name !== '' || $prefill_email !== '' || $prefill_cpf !== '' || $prefill_payment_method !== '' ) ? 'true' : 'false'; ?>;
    const DRAFT_STORAGE_KEY = 'wpaip_checkout_draft_' + (isRenewal ? 'renewal' : 'new');
    let currentPriceFmt     = <?php echo json_encode( $first_price ); ?>;
    let mpInstance          = null;
    let mpFieldsMounted     = false;
    let pollingInterval     = null;
    let pollingAttempts     = 0;
    const MAX_ATTEMPTS      = 72; // 72 x 5s = 6 minutos

    function saveCheckoutDraft() {
        try {
            const payload = {
                plan_id: document.getElementById('plan_id')?.value || '',
                payment_method: document.getElementById('payment_method')?.value || '',
                name: document.getElementById('name')?.value || '',
                email: isRenewal ? '' : (document.getElementById('email')?.value || ''),
                cpfCnpj: document.getElementById('cpfCnpj')?.value || '',
                phone: document.getElementById('phone')?.value || '',
            };
            sessionStorage.setItem(DRAFT_STORAGE_KEY, JSON.stringify(payload));
        } catch (e) {}
    }

    function clearCheckoutDraft() {
        try {
            sessionStorage.removeItem(DRAFT_STORAGE_KEY);
        } catch (e) {}
    }

    function restoreCheckoutDraft() {
        if (initialOrderState || hasUrlPrefill) return;
        try {
            const raw = sessionStorage.getItem(DRAFT_STORAGE_KEY);
            if (!raw) return;
            const draft = JSON.parse(raw);
            if (!draft || typeof draft !== 'object') return;

            if (draft.plan_id) {
                const targetCard = document.querySelector(`.plan-card[onclick*="selectPlanCard(this, ${parseInt(draft.plan_id, 10)},"]`);
                if (targetCard) targetCard.click();
            }
            if (draft.payment_method === 'PIX' || draft.payment_method === 'CREDIT_CARD') {
                setPaymentMethod(draft.payment_method);
            }
            ['name', 'email', 'cpfCnpj', 'phone'].forEach(function (id) {
                const el = document.getElementById(id);
                if (el && !el.readOnly && !el.value && draft[id]) {
                    el.value = draft[id];
                }
            });
        } catch (e) {}
    }

    function attachOrderTokenToUrl(orderToken) {
        if (!orderToken || !window.history || !window.history.replaceState) return;
        try {
            const url = new URL(window.location.href);
            url.search = '';
            url.searchParams.set('order', orderToken);
            window.history.replaceState({}, '', url.toString());
        } catch (e) {}
    }

    function getPayButtonLabel() {
        return (isRenewal ? 'Renovar Licença por R$ ' : 'Pagar R$ ') + currentPriceFmt;
    }

    function mountMpFieldsOnce() {
        if (mpFieldsMounted) return;
        if (typeof MercadoPago === 'undefined' || !mpPublicKey) return;

        mpInstance = new MercadoPago(mpPublicKey, { locale: 'pt-BR' });
        const fieldStyle = {
            fontFamily: 'Inter, sans-serif',
            fontSize: '14px',
            color: '#f8fafc',
        };

        mpInstance.fields.create('cardNumber', {
            placeholder: '0000 0000 0000 0000',
            style: fieldStyle,
        }).mount('mp-cardNumber');

        mpInstance.fields.create('expirationDate', {
            placeholder: 'MM/AA',
            style: fieldStyle,
        }).mount('mp-expirationDate');

        mpInstance.fields.create('securityCode', {
            placeholder: 'CVV',
            style: fieldStyle,
        }).mount('mp-securityCode');

        mpFieldsMounted = true;
    }

    function selectPlanCard(card, planId, rawPrice, durationDays) {
        document.querySelectorAll('.plan-card').forEach(c => c.classList.remove('selected'));
        card.classList.add('selected');
        document.getElementById('plan_id').value = planId;

        currentPriceFmt = parseFloat(rawPrice).toLocaleString('pt-BR', { minimumFractionDigits: 2 });
        document.getElementById('btn-pay').innerText = getPayButtonLabel();
        document.getElementById('display-price').innerText = 'R$ ' + currentPriceFmt;
        if (durationDays) {
            document.getElementById('display-cycle').innerText = 'Acesso de ' + durationDays + ' dias · 1 domínio';
        }
        saveCheckoutDraft();
    }

    function promptPaymentChoice() {
        const box = document.getElementById('payment-method-box');
        if (box) box.classList.add('needs-choice');
    }

    function setPaymentMethod(method) {
        document.getElementById('payment_method').value = method;
        const box = document.getElementById('payment-method-box');
        if (box) box.classList.remove('needs-choice');

        document.querySelectorAll('.tab-btn').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.method === method);
        });

        if (method === 'PIX') {
            document.getElementById('card-fields').style.display = 'none';
            document.getElementById('card-hint').style.display = 'none';
            document.getElementById('pix-hint').style.display = 'block';
        } else if (method === 'CREDIT_CARD') {
            document.getElementById('pix-hint').style.display = 'none';
            document.getElementById('card-hint').style.display = 'block';
            document.getElementById('card-fields').style.display = 'block';
            mountMpFieldsOnce();
        }
        saveCheckoutDraft();
    }

    ['name', 'email', 'cpfCnpj', 'phone'].forEach(function (fieldId) {
        const el = document.getElementById(fieldId);
        if (!el) return;
        const warnIfMissing = function () {
            if (!document.getElementById('payment_method').value) {
                promptPaymentChoice();
            }
        };
        el.addEventListener('focus', warnIfMissing);
        el.addEventListener('input', function () {
            warnIfMissing();
            saveCheckoutDraft();
        });
    });

    function revealKey(licenseKey) {
        if (pollingInterval) { clearInterval(pollingInterval); pollingInterval = null; }
        document.getElementById('pix-pending-area').style.display = 'none';
        document.getElementById('payment-confirmed-area').style.display = 'block';
        document.getElementById('generated-key').innerText = licenseKey;

        const encodedKey = encodeURIComponent(licenseKey);
        const dlLink = document.getElementById('download-plugin-link');
        const tutLink = document.getElementById('tutorial-link');
        if (dlLink) dlLink.href = 'download-plugin.php?key=' + encodedKey;
        if (tutLink) tutLink.href = 'tutorial.php?key=' + encodedKey;
    }

    function startPolling(paymentId) {
        pollingInterval = setInterval(function() {
            pollingAttempts++;

            if (pollingAttempts > MAX_ATTEMPTS) {
                clearInterval(pollingInterval);
                document.getElementById('pix-status-msg').innerHTML = 'Tempo esgotado na tela. Caso já tenha pago, sua chave será liberada no painel/e-mail.';
                return;
            }

            const fd = new FormData();
            fd.append('action', 'check_payment_status');
            fd.append('payment_id', paymentId);

            fetch('', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (d.requires_verification) {
                        clearInterval(pollingInterval);
                        pollingInterval = null;
                        window.location.reload();
                        return;
                    }
                    if (d.confirmed && d.license_key) {
                        revealKey(d.license_key);
                    }
                })
                .catch(() => {});
        }, 5000);
    }

    document.getElementById('checkout-form').addEventListener('submit', async function(e) {
        e.preventDefault();
        const btn        = document.getElementById('btn-pay');
        const alertError = document.getElementById('alert-error');
        const method     = document.getElementById('payment_method').value;
        alertError.style.display = 'none';

        if (method !== 'PIX' && method !== 'CREDIT_CARD') {
            promptPaymentChoice();
            alertError.innerText = 'Escolha uma forma de pagamento (PIX ou Cartão) antes de continuar.';
            alertError.style.display = 'block';
            document.getElementById('payment-method-box')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }

        btn.disabled = true;
        btn.innerText = 'Processando...';

        const devEl = document.getElementById('mp_device_id');
        if (devEl && typeof MP_DEVICE_SESSION_ID !== 'undefined') {
            devEl.value = MP_DEVICE_SESSION_ID;
        }

        if (method === 'CREDIT_CARD') {
            if (!mpInstance || !mpFieldsMounted) {
                btn.disabled = false;
                btn.innerText = getPayButtonLabel();
                alertError.innerText = 'Public Key do Mercado Pago não configurada ou SDK não carregado.';
                alertError.style.display = 'block';
                return;
            }

            const holderName = (document.getElementById('card_holder')?.value || '').trim();
            const docNum     = (document.getElementById('cpfCnpj')?.value || '').replace(/\D/g, '');
            if (!holderName || !docNum) {
                btn.disabled = false;
                btn.innerText = getPayButtonLabel();
                alertError.innerText = 'Preencha o Nome no Cartão e o CPF/CNPJ.';
                alertError.style.display = 'block';
                return;
            }

            try {
                const tokenRes = await mpInstance.fields.createCardToken({
                    cardholderName: holderName,
                    identificationType: docNum.length > 11 ? 'CNPJ' : 'CPF',
                    identificationNumber: docNum,
                });
                if (!tokenRes || !tokenRes.id) {
                    throw new Error('Token do cartão não retornado.');
                }
                document.getElementById('mp_card_token').value = tokenRes.id;
            } catch (mpErr) {
                btn.disabled = false;
                btn.innerText = getPayButtonLabel();
                let mpMsg = 'Verifique os dados do cartão informados.';
                if (Array.isArray(mpErr) && mpErr[0]?.message) {
                    mpMsg = mpErr[0].message;
                } else if (mpErr && mpErr.message) {
                    mpMsg = mpErr.message;
                }
                alertError.innerText = 'Erro no cartão: ' + mpMsg;
                alertError.style.display = 'block';
                return;
            }
        }

        const formData = new FormData(this);

        fetch('', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerText = getPayButtonLabel();

            if (!data.success) {
                const errMsg = typeof data.message === 'object' ? JSON.stringify(data.message) : (data.message || 'Erro ao processar requisição.');
                alertError.innerText = errMsg;
                alertError.style.display = 'block';
                return;
            }

            if (data.order_token) {
                attachOrderTokenToUrl(data.order_token);
            }
            clearCheckoutDraft();

            showOrderResult(data);
        })
        .catch(() => {
            btn.disabled = false;
            btn.innerText = getPayButtonLabel();
            alertError.innerText = 'Erro de comunicação com o servidor.';
            alertError.style.display = 'block';
        });
    });

    let currentVerifyState = null;

    function setVerifyAlert(msg, isInfo) {
        const box = document.getElementById('verify-alert');
        if (!box) return;
        if (!msg) {
            box.style.display = 'none';
            box.innerText = '';
            return;
        }
        box.style.display = 'block';
        box.innerText = msg;
        if (isInfo) {
            box.style.background = 'rgba(16, 185, 129, 0.12)';
            box.style.borderColor = 'rgba(16, 185, 129, 0.45)';
            box.style.color = '#6ee7b7';
        } else {
            box.style.background = '';
            box.style.borderColor = '';
            box.style.color = '';
        }
    }

    function resetVerifyCodeStep() {
        document.getElementById('verify-code-form').style.display = 'none';
        document.getElementById('verify-email-form').style.display = 'block';
        document.getElementById('verify-code-input').value = '';
        setVerifyAlert('', false);
    }

    function showOrderVerifyArea(data) {
        currentVerifyState = data;
        document.getElementById('order-verify-area').style.display = 'block';
        document.getElementById('verify-activated-lock').style.display = 'none';
        document.getElementById('verify-email-form').style.display = 'block';
        document.getElementById('verify-code-form').style.display = 'none';
        document.getElementById('verify-code-input').value = '';
        setVerifyAlert('', false);

        const hint = data.email_hint ? ` (${data.email_hint})` : '';
        const btnEmail = document.getElementById('btn-verify-email');
        if (data.state === 'VERIFY_EMAIL_CODE') {
            document.getElementById('verify-subtitle').innerText =
                `Para proteger sua chave e download, digite o e-mail completo usado na compra${hint} para receber um código de 6 dígitos.`;
            btnEmail.innerText = 'Enviar Código de Verificação';
        } else {
            document.getElementById('verify-subtitle').innerText =
                `Confirme o e-mail completo usado na compra${hint} para visualizar os dados deste pedido.`;
            btnEmail.innerText = 'Confirmar E-mail e Abrir Pedido';
        }
    }

    document.getElementById('verify-email-form').addEventListener('submit', function(e) {
        e.preventDefault();
        if (!currentVerifyState || !currentVerifyState.order_token) return;

        const btn   = document.getElementById('btn-verify-email');
        const email = (document.getElementById('verify-email-input').value || '').trim();
        const isOtp = currentVerifyState.state === 'VERIFY_EMAIL_CODE';
        const oldLabel = btn.innerText;

        setVerifyAlert('', false);
        btn.disabled = true;
        btn.innerText = isOtp ? 'Enviando código...' : 'Verificando...';

        const fd = new FormData();
        fd.append('action', isOtp ? 'request_order_code' : 'verify_order_email');
        fd.append('order_token', currentVerifyState.order_token);
        fd.append('email', email);

        fetch('', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                btn.disabled = false;
                btn.innerText = oldLabel;

                if (!d.success) {
                    setVerifyAlert(d.message || 'Não foi possível validar o e-mail.', false);
                    return;
                }

                if (d.activated_lock) {
                    document.getElementById('verify-email-form').style.display = 'none';
                    document.getElementById('verify-activated-lock').style.display = 'block';
                    document.getElementById('verify-masked-key').innerText = d.masked_key || '****';
                    document.getElementById('verify-activated-msg').innerText = d.message || '';
                    return;
                }

                if (isOtp) {
                    document.getElementById('verify-email-form').style.display = 'none';
                    document.getElementById('verify-code-form').style.display = 'block';
                    setVerifyAlert(d.message || 'Código enviado!', true);
                    document.getElementById('verify-code-input').focus();
                } else if (d.order_state) {
                    showOrderResult(d.order_state);
                }
            })
            .catch(() => {
                btn.disabled = false;
                btn.innerText = oldLabel;
                setVerifyAlert('Erro de comunicação com o servidor.', false);
            });
    });

    document.getElementById('verify-code-form').addEventListener('submit', function(e) {
        e.preventDefault();
        if (!currentVerifyState || !currentVerifyState.order_token) return;

        const btn  = document.getElementById('btn-verify-code');
        const code = (document.getElementById('verify-code-input').value || '').replace(/\D/g, '');
        if (code.length !== 6) {
            setVerifyAlert('Digite os 6 dígitos enviados para o seu e-mail.', false);
            return;
        }

        const oldLabel = btn.innerText;
        setVerifyAlert('', false);
        btn.disabled = true;
        btn.innerText = 'Validando...';

        const fd = new FormData();
        fd.append('action', 'verify_order_code');
        fd.append('order_token', currentVerifyState.order_token);
        fd.append('code', code);

        fetch('', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                btn.disabled = false;
                btn.innerText = oldLabel;

                if (!d.success) {
                    setVerifyAlert(d.message || 'Código inválido.', false);
                    if (d.locked || d.expired) {
                        document.getElementById('verify-code-form').style.display = 'none';
                        document.getElementById('verify-email-form').style.display = 'block';
                    }
                    return;
                }

                if (d.order_state) {
                    showOrderResult(d.order_state);
                }
            })
            .catch(() => {
                btn.disabled = false;
                btn.innerText = oldLabel;
                setVerifyAlert('Erro de comunicação com o servidor.', false);
            });
    });

    function showOrderResult(data) {
        document.getElementById('checkout-form-container').style.display = 'none';
        document.getElementById('result-box').style.display = 'block';
        document.getElementById('pix-pending-area').style.display = 'none';
        document.getElementById('payment-confirmed-area').style.display = 'none';
        document.getElementById('order-verify-area').style.display = 'none';
        document.getElementById('order-failed-area').style.display = 'none';

        if (data.state === 'VERIFY_EMAIL_CODE' || data.state === 'VERIFY_EMAIL_SIMPLE') {
            showOrderVerifyArea(data);
            return;
        }

        if (data.state === 'FAILED') {
            document.getElementById('order-failed-area').style.display = 'block';
            document.getElementById('order-failed-msg').innerText = data.message || 'Este pedido não está mais disponível.';
            return;
        }

        if (data.license_key) {
            revealKey(data.license_key);
            return;
        }

        if (data.pix) {
            document.getElementById('pix-pending-area').style.display = 'block';
            if (data.pix.encodedImage) {
                document.getElementById('pix-image').src = data.pix.encodedImage.startsWith('data:')
                    ? data.pix.encodedImage
                    : ('data:image/png;base64,' + data.pix.encodedImage);
            } else if (data.pix.qrCodeUrl) {
                document.getElementById('pix-image').src = data.pix.qrCodeUrl;
            }
            document.getElementById('pix-payload').value = data.pix.payload || '';
            startPolling(data.payment_id);
        } else if (data.payment_link) {
            document.getElementById('pix-pending-area').style.display = 'block';
            document.getElementById('pix-image').style.display = 'none';
            document.getElementById('pix-payload').style.display = 'none';
            document.getElementById('pix-pending-area').innerHTML = `
                <h2 style="font-family:'Syne',sans-serif; font-size: 20px; color: #c4b5fd; margin-bottom: 6px;">Cobrança gerada com sucesso!</h2>
                <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 16px;">Clique no botão abaixo para concluir o seu pagamento. Esta tela atualizará automaticamente após a compensação.</p>
                <a href="${data.payment_link}" target="_blank" class="btn-submit" style="display:inline-block; text-align:center; text-decoration:none; margin-bottom:12px; padding:12px 20px;">🔗 Acessar Link de Pagamento</a>
                <div id="pix-status-msg" style="margin-top: 18px; font-size: 13px; color: var(--text-sub); display:flex; align-items:center; justify-content:center; gap:8px;">
                    <span id="pix-spinner" style="display:inline-block; width:14px; height:14px; border:2px solid #7c3aed; border-top-color:transparent; border-radius:50%; animation: spin 0.8s linear infinite;"></span>
                    Aguardando confirmação do pagamento...
                </div>
            `;
            startPolling(data.payment_id);
        } else if (data.payment_id) {
            document.getElementById('pix-pending-area').style.display = 'block';
            document.getElementById('pix-image').style.display = 'none';
            document.getElementById('pix-payload').style.display = 'none';
            document.getElementById('pix-pending-area').innerHTML = `
                <h2 style="font-family:'Syne',sans-serif; font-size: 20px; color: #c4b5fd; margin-bottom: 6px;">Processando Pagamento...</h2>
                <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 16px;">Sua transação com cartão foi submetida e está sendo confirmada pela operadora.</p>
                <div id="pix-status-msg" style="margin-top: 18px; font-size: 13px; color: var(--text-sub); display:flex; align-items:center; justify-content:center; gap:8px;">
                    <span id="pix-spinner" style="display:inline-block; width:14px; height:14px; border:2px solid #7c3aed; border-top-color:transparent; border-radius:50%; animation: spin 0.8s linear infinite;"></span>
                    Aguardando confirmação do pagamento...
                </div>
            `;
            startPolling(data.payment_id);
        }
    }

    function copyOrderLink(btn) {
        navigator.clipboard.writeText(window.location.href).then(() => {
            if (!btn) return;
            const old = btn.innerText;
            btn.innerText = '✓ Link copiado!';
            setTimeout(() => { btn.innerText = old; }, 1600);
        });
    }

    if (initialOrderState) {
        clearCheckoutDraft();
        showOrderResult(initialOrderState);
    } else if (prefillPaymentMethod === 'PIX' || prefillPaymentMethod === 'CREDIT_CARD') {
        setPaymentMethod(prefillPaymentMethod);
    } else {
        restoreCheckoutDraft();
    }

    function copyKey(btn) {
        const key = document.getElementById('generated-key').innerText;
        navigator.clipboard.writeText(key).then(() => {
            if (!btn) return;
            const old = btn.innerText;
            btn.innerText = '✓ Chave copiada!';
            setTimeout(() => { btn.innerText = old; }, 1600);
        });
    }

    function copyPixPayload(btn) {
        const payload = document.getElementById('pix-payload').value;
        navigator.clipboard.writeText(payload).then(() => {
            if (!btn) return;
            const old = btn.innerText;
            btn.innerText = '✓ Código PIX copiado!';
            setTimeout(() => { btn.innerText = old; }, 1600);
        });
    }
</script>
</body>
</html>

