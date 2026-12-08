<?php
/**
 * Checkout Público Integrado ao Asaas com Suporte a Renovação de Licença.
 * Permite compra de nova licença ou renovação de licença existente via PIX ou Cartão.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/syncpay.php';
require_once __DIR__ . '/mercadopago.php';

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

$active_gateway  = get_setting( 'active_gateway', 'asaas' );
$api_key         = get_setting( 'asaas_api_key', '' );
$env             = get_setting( 'asaas_environment', 'sandbox' );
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

    if ( empty( $name ) || ! $email || empty( $cpfCnpj ) ) {
        echo json_encode( [ 'success' => false, 'message' => 'Por favor, preencha Nome, E-mail e CPF/CNPJ válidos.' ] );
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
    if ( $active_gateway === 'mercadopago' ) {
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
            $final_license_key = save_checkout_license( $db, $renewal_key, $generated_key, $email, 'ACTIVE', 'mercadopago', $sub_id, '', $payment_id, $duration_days, $payment_id );

            echo json_encode( [
                'success'        => true,
                'gateway'        => 'mercadopago',
                'license_key'    => $final_license_key,
                'status'         => 'ACTIVE',
                'payment_method' => 'CREDIT_CARD',
                'payment_id'     => $payment_id,
                'is_renewal'     => ! empty( $renewal_key ),
                'message'        => 'Assinatura autorizada! Sua licença foi liberada.',
            ] );
            exit;
        }
    }

    // ── Fluxo Gateway: SyncPay ────────────────────────────────────────────────
    if ( $active_gateway === 'syncpay' ) {
        $token = SyncPayClient::get_valid_access_token();
        if ( empty( $token ) ) {
            echo json_encode( [ 'success' => false, 'message' => 'SyncPay não configurado ou credenciais inválidas. Verifique no painel.' ] );
            exit;
        }

        if ( $payment_method === 'PIX' ) {
            $pix_res = SyncPayClient::create_pix_charge( [
                'amount'      => $amount,
                'name'        => $name,
                'cpf'         => $cpfCnpj,
                'email'       => $email,
                'phone'       => $phone,
                'description' => $plan_desc,
            ] );

            if ( ! $pix_res['success'] ) {
                echo json_encode( [ 'success' => false, 'message' => $pix_res['message'] ] );
                exit;
            }

            $charge_id         = (string) $pix_res['identifier'];
            $payment_id        = 'SP-' . $charge_id;
            $final_license_key = save_checkout_license( $db, $renewal_key, $generated_key, $email, 'PENDING', 'syncpay', $charge_id, '', $payment_id, $duration_days );

            echo json_encode( [
                'success'        => true,
                'gateway'        => 'syncpay',
                'license_key'    => null,
                'status'         => 'PENDING',
                'payment_method' => 'PIX',
                'payment_id'     => $payment_id,
                'is_renewal'     => ! empty( $renewal_key ),
                'pix'            => [
                    'payload'   => $pix_res['pix_code'],
                    'qrCodeUrl' => 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode( $pix_res['pix_code'] ),
                ],
                'message'        => 'Cobrança PIX SyncPay gerada com sucesso. Aguardando confirmação do pagamento...',
            ] );
            exit;

        } elseif ( $payment_method === 'CREDIT_CARD' ) {
            $card_number = preg_replace( '/\D/', '', $_POST['card_number'] ?? '' );
            $card_holder = trim( $_POST['card_holder'] ?? '' );
            $card_cvv    = preg_replace( '/\D/', '', $_POST['card_cvv'] ?? ( $_POST['card_ccv'] ?? '' ) );

            // Extrair mês e ano (suporta tanto campos separados card_month/card_year quanto card_expiry 'MM/AA')
            $card_month = trim( $_POST['card_month'] ?? '' );
            $card_year  = trim( $_POST['card_year'] ?? '' );

            if ( empty( $card_month ) || empty( $card_year ) ) {
                $card_exp = trim( $_POST['card_expiry'] ?? '' );
                if ( ! empty( $card_exp ) && strpos( $card_exp, '/' ) !== false ) {
                    $card_exp_parts = explode( '/', $card_exp );
                    $card_month     = trim( $card_exp_parts[0] ?? '' );
                    $card_year      = trim( $card_exp_parts[1] ?? '' );
                }
            }

            $exp_month = sprintf( '%02d', (int) $card_month );
            $exp_year  = $card_year;
            if ( strlen( $exp_year ) === 2 ) {
                $exp_year = '20' . $exp_year;
            }

            // Validações preventivas de cartão
            if ( empty( $card_number ) || empty( $card_holder ) || empty( $card_month ) || empty( $card_year ) || empty( $card_cvv ) ) {
                echo json_encode( [ 'success' => false, 'message' => 'Por favor, preencha todos os dados do cartão de crédito.' ] );
                exit;
            }

            if ( strlen( $card_number ) < 13 || strlen( $card_number ) > 19 ) {
                echo json_encode( [ 'success' => false, 'message' => 'Número do cartão inválido (deve conter entre 13 e 19 dígitos).' ] );
                exit;
            }

            $month_int = (int) $exp_month;
            if ( $month_int < 1 || $month_int > 12 ) {
                echo json_encode( [ 'success' => false, 'message' => 'Mês de vencimento inválido. Informe um mês entre 01 e 12.' ] );
                exit;
            }

            $year_int      = (int) $exp_year;
            $current_year  = (int) date( 'Y' );
            $current_month = (int) date( 'n' );
            if ( strlen( $exp_year ) !== 4 || $year_int < $current_year || ( $year_int === $current_year && $month_int < $current_month ) ) {
                echo json_encode( [ 'success' => false, 'message' => 'Cartão de crédito expirado ou data de vencimento inválida.' ] );
                exit;
            }

            if ( strlen( $card_cvv ) < 3 || strlen( $card_cvv ) > 4 ) {
                echo json_encode( [ 'success' => false, 'message' => 'Código de segurança (CVV) inválido (deve ter 3 ou 4 dígitos).' ] );
                exit;
            }

            $seal_res = SyncPayClient::seal_card( [
                'number'       => $card_number,
                'holder_name'  => $card_holder,
                'expiry_month' => $exp_month,
                'expiry_year'  => $exp_year,
                'cvv'          => $card_cvv,
            ] );

            if ( ! $seal_res['success'] ) {
                echo json_encode( [ 'success' => false, 'message' => $seal_res['message'] ] );
                exit;
            }

            $card_token = $seal_res['token'];

            $current_page_url = ( ( isset( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] === 'on' ) ? 'https' : 'http' ) . '://' . ( $_SERVER['HTTP_HOST'] ?? 'localhost' ) . ( $_SERVER['REQUEST_URI'] ?? '/checkout.php' );

            $charge_res = SyncPayClient::create_card_charge( [
                'amount'       => $amount,
                'description'  => $plan_desc,
                'installments' => 1,
                'card_token'   => $card_token,
                'name'         => $name,
                'email'        => $email,
                'phone'        => $phone,
                'cpf'          => $cpfCnpj,
                'page_url'     => $current_page_url,
            ] );

            if ( ! $charge_res['success'] ) {
                echo json_encode( [ 'success' => false, 'message' => $charge_res['message'] ] );
                exit;
            }

            $charge_id         = (string) $charge_res['transaction_id'];
            $payment_id        = 'SP-' . $charge_id;
            $status_imm        = SyncPayClient::check_transaction_status( $charge_id );
            $initial_status    = ( $status_imm === 'PAID' ) ? 'ACTIVE' : 'PENDING';
            $final_license_key = save_checkout_license( $db, $renewal_key, $generated_key, $email, $initial_status, 'syncpay', $charge_id, '', $payment_id, $duration_days, $payment_id );

            $show_key = ( $initial_status === 'ACTIVE' );

            echo json_encode( [
                'success'        => true,
                'gateway'        => 'syncpay',
                'license_key'    => $show_key ? $final_license_key : null,
                'status'         => $initial_status,
                'payment_method' => 'CREDIT_CARD',
                'payment_id'     => $payment_id,
                'is_renewal'     => ! empty( $renewal_key ),
                'message'        => $show_key ? 'Pagamento com cartão aprovado!' : 'Pagamento em análise pela operadora do cartão...',
            ] );
            exit;
        }
    }

    // ── Fluxo Gateway: Asaas ──────────────────────────────────────────────────
    if ( empty( $api_key ) ) {
        echo json_encode( [ 'success' => false, 'message' => 'Chave de API do Asaas não configurada no servidor.' ] );
        exit;
    }

    // Helper cURL para API Asaas
    function call_asaas_api( string $endpoint, string $method = 'GET', array $payload = [] ): array {
        $api_key  = get_setting( 'asaas_api_key', '' );
        $base_url = get_asaas_base_url();

        $ch = curl_init( $base_url . $endpoint );
        $headers = [
            'access_token: ' . $api_key,
            'Content-Type: application/json',
            'User-Agent: WPAIPublisher/1.0',
        ];

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => $headers,
        ];

        if ( $method === 'POST' ) {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode( $payload );
        }

        curl_setopt_array( $ch, $opts );
        $res  = curl_exec( $ch );
        $code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        curl_close( $ch );

        $data = json_decode( $res, true ) ?: [];
        return [ 'code' => $code, 'data' => $data ];
    }

    // 1. Buscar ou Criar Cliente no Asaas
    $cust_res = call_asaas_api( '/v3/customers?cpfCnpj=' . $cpfCnpj );
    $customer_id = '';

    if ( ! empty( $cust_res['data']['data'][0]['id'] ) ) {
        $customer_id = $cust_res['data']['data'][0]['id'];
    } else {
        $create_cust = call_asaas_api( '/v3/customers', 'POST', [
            'name'        => $name,
            'email'       => $email,
            'cpfCnpj'     => $cpfCnpj,
            'mobilePhone' => $phone,
        ] );

        if ( empty( $create_cust['data']['id'] ) ) {
            $msg = $create_cust['data']['errors'][0]['description'] ?? 'Erro ao cadastrar cliente no Asaas.';
            echo json_encode( [ 'success' => false, 'message' => $msg ] );
            exit;
        }
        $customer_id = $create_cust['data']['id'];
    }

    // 2. Criar Cobrança no Asaas
    $payment_payload = [
        'customer'    => $customer_id,
        'billingType' => $payment_method,
        'value'       => $amount,
        'dueDate'     => date( 'Y-m-d' ),
        'description' => $plan_desc . ' - ' . $email,
    ];

    if ( $payment_method === 'CREDIT_CARD' ) {
        $payment_payload['creditCard'] = [
            'holderName'  => trim( $_POST['card_holder'] ?? '' ),
            'number'      => preg_replace( '/\D/', '', $_POST['card_number'] ?? '' ),
            'expiryMonth' => trim( $_POST['card_month'] ?? '' ),
            'expiryYear'  => trim( $_POST['card_year'] ?? '' ),
            'ccv'         => trim( $_POST['card_cvv'] ?? ( $_POST['card_ccv'] ?? '' ) ),
        ];
        $payment_payload['creditCardHolderInfo'] = [
            'name'          => $name,
            'email'         => $email,
            'cpfCnpj'       => $cpfCnpj,
            'postalCode'    => preg_replace( '/\D/', '', $_POST['postal_code'] ?? '00000000' ),
            'addressNumber' => '1',
            'mobilePhone'   => $phone,
        ];
    }

    $pay_res = call_asaas_api( '/v3/payments', 'POST', $payment_payload );

    if ( empty( $pay_res['data']['id'] ) ) {
        $msg = $pay_res['data']['errors'][0]['description'] ?? 'Erro ao gerar cobrança no Asaas.';
        echo json_encode( [ 'success' => false, 'message' => $msg ] );
        exit;
    }

    $payment_id     = $pay_res['data']['id'];
    $initial_status = ( $payment_method === 'CREDIT_CARD' && ( $pay_res['data']['status'] ?? '' ) === 'RECEIVED' ) ? 'ACTIVE' : 'SUSPENDED';

    // 3. Processar Chave de Licença (Renovação vs Nova Licença)
    try {
        $final_license_key = save_checkout_license( $db, $renewal_key, $generated_key, $email, $initial_status, 'asaas', $payment_id, $customer_id, $payment_id, $duration_days, $payment_id );
    } catch ( Exception $e ) {
        echo json_encode( [ 'success' => false, 'message' => 'Erro ao salvar licença: ' . $e->getMessage() ] );
        exit;
    }

    // 4. Se PIX, buscar dados do QR Code
    $pix_data = null;
    if ( $payment_method === 'PIX' ) {
        $pix_res = call_asaas_api( "/v3/payments/{$payment_id}/pixQrCode" );
        if ( ! empty( $pix_res['data']['payload'] ) ) {
            $pix_data = [
                'payload'        => $pix_res['data']['payload'],
                'encodedImage'   => $pix_res['data']['encodedImage'] ?? '',
                'expirationDate' => $pix_res['data']['expirationDate'] ?? '',
            ];
        }
    }

    // Resposta: só enviar chave se pagamento já confirmado (cartão aprovado)
    $show_key = ( $initial_status === 'ACTIVE' );

    echo json_encode( [
        'success'        => true,
        'license_key'    => $show_key ? $final_license_key : null,
        'status'         => $initial_status,
        'payment_method' => $payment_method,
        'payment_id'     => $payment_id,
        'is_renewal'     => ! empty( $renewal_key ),
        'pix'            => $pix_data,
        'message'        => $show_key ? 'Pagamento confirmado!' : 'Aguardando confirmação do pagamento...',
    ] );
    exit;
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
        $mp_pay_id = substr( $payment_id_check, 7 );
        $mp_status = MercadoPagoClient::check_payment_status( $mp_pay_id );
        $confirmed = ( $mp_status === 'PAID' );
        $license_key_output = null;

        if ( $confirmed ) {
            $db   = get_db_connection();
            $stmt = $db->prepare( "SELECT * FROM licenses WHERE gateway_reference_id = ? OR asaas_subscription_id = ? LIMIT 1" );
            $stmt->execute( [ $mp_pay_id, $payment_id_check ] );
            $lic = $stmt->fetch();
            if ( $lic ) {
                activate_license_record( $db, $lic, $payment_id_check );
                $license_key_output = $lic['license_key'];
            }
        }

        echo json_encode( [
            'success'     => true,
            'confirmed'   => $confirmed,
            'status'      => $mp_status,
            'license_key' => $license_key_output,
        ] );
        exit;
    }

    // Se for pagamento gerado pela SyncPay (identificador SP-...)
    if ( str_starts_with( $payment_id_check, 'SP-' ) ) {
        $sp_id     = substr( $payment_id_check, 3 );
        $sp_status = SyncPayClient::check_transaction_status( $sp_id );
        $confirmed = ( $sp_status === 'PAID' );
        $license_key_output = null;

        if ( $confirmed ) {
            $db   = get_db_connection();
            $stmt = $db->prepare( "SELECT * FROM licenses WHERE gateway_reference_id = ? OR asaas_subscription_id = ? LIMIT 1" );
            $stmt->execute( [ $sp_id, $payment_id_check ] );
            $lic = $stmt->fetch();
            if ( $lic ) {
                activate_license_record( $db, $lic, $payment_id_check );
                $license_key_output = $lic['license_key'];
            }
        }

        echo json_encode( [
            'success'     => true,
            'confirmed'   => $confirmed,
            'status'      => $sp_status,
            'license_key' => $license_key_output,
        ] );
        exit;
    }

    if ( empty( $api_key ) ) {
        echo json_encode( [ 'success' => false, 'status' => 'UNKNOWN' ] );
        exit;
    }

    // Helper cURL (redeclarar caso não exista no escopo)
    if ( ! function_exists( 'call_asaas_api' ) ) {
        function call_asaas_api( string $endpoint, string $method = 'GET', array $payload = [] ): array {
            $api_key  = get_setting( 'asaas_api_key', '' );
            $base_url = get_asaas_base_url();
            $ch = curl_init( $base_url . $endpoint );
            $headers = [
                'access_token: ' . $api_key,
                'Content-Type: application/json',
                'User-Agent: WPAIPublisher/1.0',
            ];
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_HTTPHEADER     => $headers,
            ];
            if ( $method === 'POST' ) {
                $opts[CURLOPT_POST]       = true;
                $opts[CURLOPT_POSTFIELDS] = json_encode( $payload );
            }
            curl_setopt_array( $ch, $opts );
            $res  = curl_exec( $ch );
            $code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
            curl_close( $ch );
            $data = json_decode( $res, true ) ?: [];
            return [ 'code' => $code, 'data' => $data ];
        }
    }

    $status_res = call_asaas_api( "/v3/payments/{$payment_id_check}" );
    $asaas_status = $status_res['data']['status'] ?? 'PENDING';

    // Status confirmados do Asaas: RECEIVED, CONFIRMED, RECEIVED_IN_CASH
    $confirmed = in_array( $asaas_status, [ 'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH' ] );

    $license_key_output = null;

    if ( $confirmed ) {
        // Ativar licença no banco
        $db   = get_db_connection();
        $stmt = $db->prepare( "SELECT * FROM licenses WHERE asaas_subscription_id = ? LIMIT 1" );
        $stmt->execute( [ $payment_id_check ] );
        $lic = $stmt->fetch();
        if ( $lic ) {
            activate_license_record( $db, $lic, $payment_id_check );
            $license_key_output = $lic['license_key'];
        }
    }

    echo json_encode( [
        'success'     => true,
        'confirmed'   => $confirmed,
        'status'      => $asaas_status,
        'license_key' => $license_key_output,
    ] );
    exit;
}

// ── GET: Carregar Dados e Planos ──────────────────────────────────────────────
$db    = get_db_connection();
$plans = $db->query( "SELECT * FROM plans ORDER BY price ASC" )->fetchAll();

// Verificar se veio com chave de licença para renovação
$param_key       = trim( $_GET['key'] ?? $_GET['license_key'] ?? '' );
$renewal_license = null;

if ( ! empty( $param_key ) ) {
    $stmt = $db->prepare( "SELECT * FROM licenses WHERE license_key = ? LIMIT 1" );
    $stmt->execute( [ $param_key ] );
    $renewal_license = $stmt->fetch();
}

// ── Parâmetros pré-preenchidos vindos da Landing Page ────────────────────────
$prefill_name    = htmlspecialchars( trim( $_GET['name']    ?? '' ), ENT_QUOTES, 'UTF-8' );
$prefill_email   = filter_var( trim( $_GET['email']   ?? '' ), FILTER_SANITIZE_EMAIL );
$prefill_cpf     = preg_replace( '/\D/', '', $_GET['cpfCnpj'] ?? '' );
$prefill_phone   = preg_replace( '/\D/', '', $_GET['phone']   ?? '' );
$prefill_plan_id = (int) ( $_GET['plan_id'] ?? 0 );


$first_price = ! empty( $plans[0]['price'] ) ? number_format( $plans[0]['price'], 2, ',', '.' ) : '49,90';

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $renewal_license ? 'Renovação de Licença' : 'Checkout'; ?> — WP AI Publisher</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php if ( $active_gateway === 'mercadopago' ): ?>
        <script src="https://sdk.mercadopago.com/js/v2"></script>
        <script src="https://www.mercadopago.com/v2/security.js" view="checkout"></script>
    <?php endif; ?>
    <style>
        :root {
            --bg-color: #0d0b14;
            --card-bg: #161224;
            --input-bg: #1f1a33;
            --accent: #7c3aed;
            --accent-hover: #6d28d9;
            --text-main: #f8fafc;
            --text-sub: #94a3b8;
            --border-color: #2e264d;
            --success: #10b981;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', sans-serif; }
        body { background-color: var(--bg-color); color: var(--text-main); min-height: 100vh; display: flex; justify-content: center; align-items: center; padding: 20px; }

        .container { width: 100%; max-width: 920px; display: grid; grid-template-columns: 1fr 1fr; gap: 30px; }
        @media (max-width: 768px) { .container { grid-template-columns: 1fr; } }

        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 16px; padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.4); }

        .product-summary { display: flex; flex-direction: column; justify-content: space-between; }
        .product-title { font-size: 24px; font-weight: 800; background: linear-gradient(135deg, #a78bfa, #f472b6); -webkit-background-clip: text; -webkit-text-fill-color: transparent; margin-bottom: 10px; }
        .price-box { margin: 20px 0; padding: 20px; background: rgba(124, 58, 237, 0.1); border: 1px solid rgba(124, 58, 237, 0.3); border-radius: 12px; }
        .price { font-size: 36px; font-weight: 800; color: #fff; }
        .price span { font-size: 14px; color: var(--text-sub); font-weight: 400; }

        .features-list { list-style: none; margin-top: 15px; }
        .features-list li { margin-bottom: 12px; font-size: 14px; color: var(--text-sub); display: flex; align-items: center; gap: 10px; }
        .features-list li::before { content: "✓"; color: var(--success); font-weight: bold; }

        /* Banner de Renovação */
        .renewal-banner {
            background: rgba(124, 58, 237, 0.15);
            border: 1px solid rgba(124, 58, 237, 0.4);
            border-radius: 14px;
            padding: 16px;
            margin-bottom: 24px;
            text-align: center;
        }
        .renewal-title {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #c4b5fd;
            margin-bottom: 4px;
        }
        .renewal-key {
            font-size: 15px;
            font-family: monospace;
            font-weight: 800;
            color: #fff;
        }

        /* Seletor Visual de Planos (Cards Grid) */
        .plans-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            margin-bottom: 20px;
        }
        @media (max-width: 500px) {
            .plans-grid { grid-template-columns: 1fr; }
        }
        .plan-card {
            background: #191429;
            border: 2px solid var(--border-color);
            border-radius: 12px;
            padding: 14px 8px;
            text-align: center;
            cursor: pointer;
            transition: all 0.2s ease;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            min-height: 105px;
        }
        .plan-card:hover {
            border-color: rgba(124, 58, 237, 0.6);
            transform: translateY(-2px);
        }
        .plan-card.selected {
            border-color: #7c3aed;
            background: rgba(124, 58, 237, 0.25);
            box-shadow: 0 0 15px rgba(124, 58, 237, 0.4);
        }
        .plan-badge {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            color: #c4b5fd;
            background: rgba(124, 58, 237, 0.35);
            padding: 3px 8px;
            border-radius: 8px;
            display: inline-block;
            margin-bottom: 6px;
        }
        .plan-name {
            font-size: 12px;
            font-weight: 700;
            color: #ffffff;
            margin-bottom: 6px;
            line-height: 1.2;
        }
        .plan-price {
            display: flex;
            align-items: baseline;
            gap: 2px;
            justify-content: center;
        }
        .plan-price .currency {
            font-size: 11px;
            color: #a78bfa;
            font-weight: 600;
        }
        .plan-price .amount {
            font-size: 16px;
            font-weight: 800;
            color: #34d399;
        }

        .form-group { margin-bottom: 18px; }
        label { display: block; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-sub); margin-bottom: 8px; }
        input, select { width: 100%; padding: 14px; background: var(--input-bg); border: 1px solid var(--border-color); border-radius: 8px; color: #fff; font-size: 14px; outline: none; transition: 0.2s; }
        input:focus, select:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.2); }

        .payment-tabs { display: flex; gap: 10px; margin-bottom: 20px; }
        .tab-btn { flex: 1; padding: 12px; background: var(--input-bg); border: 1px solid var(--border-color); border-radius: 8px; color: var(--text-sub); font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; }
        .tab-btn.active { background: var(--accent); color: #fff; border-color: var(--accent); }

        .btn-submit { width: 100%; padding: 16px; background: linear-gradient(135deg, var(--accent), #9333ea); border: none; border-radius: 8px; color: #fff; font-size: 16px; font-weight: 700; cursor: pointer; transition: 0.3s; margin-top: 10px; }
        .btn-submit:hover { opacity: 0.9; transform: translateY(-1px); }

        .alert-error { background: rgba(239, 68, 68, 0.1); border: 1px solid #ef4444; color: #f87171; padding: 14px; border-radius: 8px; font-size: 13px; margin-bottom: 20px; display: none; }

        .result-box { display: none; text-align: center; }
        .key-display { background: #110d21; border: 2px dashed var(--accent); padding: 18px; border-radius: 10px; font-family: monospace; font-size: 18px; font-weight: bold; color: #a78bfa; margin: 20px 0; word-break: break-all; }
        .btn-copy { background: #2e264d; border: 1px solid var(--border-color); color: #fff; padding: 10px 20px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; }
        .pix-qr { width: 200px; height: 200px; margin: 15px auto; border-radius: 10px; background: #fff; padding: 10px; }
        .mp-field-box { width: 100%; height: 46px; padding: 0 14px; background: var(--input-bg); border: 1px solid var(--border-color); border-radius: 8px; display: flex; align-items: center; }
        .mp-field-box iframe { width: 100% !important; height: 100% !important; }
    </style>
</head>
<body>

<div class="container">
    <!-- Produto / Resumo -->
    <div class="card product-summary">
        <div>
            <div class="product-title">WP AI Publisher</div>
            <p style="color: var(--text-sub); font-size: 14px;">Plugin de Automação e Geração de Conteúdo com Inteligência Artificial para WordPress.</p>
            
            <div class="price-box">
                <div class="price" id="display-price">R$ <?php echo $first_price; ?> <span>/ plano</span></div>
                <div style="font-size: 12px; color: var(--text-sub); margin-top: 4px;">Acesso aos modelos OpenAI, Gemini, Claude, DeepSeek e imagens.</div>
            </div>

            <ul class="features-list">
                <li>Geração Ilimitada via Gateway Seguro</li>
                <li>Suporte a DALL-E 3, Gemini Imagen e Poe</li>
                <li>Ativação Instantânea no WordPress</li>
                <li>Atualizações e Suporte Incluídos</li>
            </ul>
        </div>
        <div style="font-size: 11px; color: var(--text-sub); margin-top: 30px;">
            <?php $gw_checkout_label = [ 'mercadopago' => 'Mercado Pago', 'syncpay' => 'SyncPay', 'asaas' => 'Asaas' ][ $active_gateway ] ?? 'Asaas'; ?>
            Pagamento 100% seguro via <?php echo $gw_checkout_label; ?>.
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

            <h2 style="font-size: 20px; margin-bottom: 20px;">
                <?php echo $renewal_license ? 'Selecione o Plano de Renovação' : 'Dados de Pagamento'; ?>
            </h2>

            <div id="alert-error" class="alert-error"></div>

            <form id="checkout-form">
                <input type="hidden" name="action" value="process_checkout">
                <?php if ( $renewal_license ): ?>
                    <input type="hidden" name="renewal_key" value="<?php echo esc_html( $renewal_license['license_key'] ); ?>">
                <?php endif; ?>
                
                <?php if ( ! empty( $plans ) ): ?>
                    <label>Selecione o Plano</label>
                    <div class="plans-grid">
                        <?php
                        // Se veio plan_id da LP, valida que existe entre os planos
                        $valid_plan_ids = array_column( $plans, 'id' );
                        $default_plan_id = in_array( $prefill_plan_id, $valid_plan_ids )
                            ? $prefill_plan_id
                            : ( $plans[0]['id'] ?? 0 );
                        ?>
                        <?php foreach ( $plans as $p ): ?>
                            <div class="plan-card <?php echo (int) $p['id'] === (int) $default_plan_id ? 'selected' : ''; ?>"
                                 onclick="selectPlanCard(this, <?php echo (int) $p['id']; ?>, '<?php echo number_format( (float) $p['price'], 2, '.', '' ); ?>')">
                                <div class="plan-badge"><?php echo (int) $p['duration_days']; ?> dias</div>
                                <div class="plan-name"><?php echo esc_html( $p['name'] ); ?></div>
                                <div class="plan-price">
                                    <span class="currency">R$</span>
                                    <span class="amount"><?php echo number_format( (float) $p['price'], 2, ',', '.' ); ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" id="plan_id" name="plan_id" value="<?php echo $default_plan_id; ?>">
                <?php endif; ?>


                <div class="form-group">
                    <label for="name">Nome Completo</label>
                    <input type="text" id="name" name="name" required placeholder="Seu nome completo" value="<?php echo $prefill_name; ?>">
                </div>

                <div class="form-group">
                    <label for="email">E-mail de Recebimento da Licença</label>
                    <input type="email" id="email" name="email" required value="<?php echo $renewal_license ? esc_html( $renewal_license['client_email'] ) : $prefill_email; ?>" placeholder="seu@email.com" <?php echo $renewal_license ? 'readonly style="background: rgba(124, 58, 237, 0.1); color: #c4b5fd;"' : ''; ?>>
                </div>

                <div class="form-group">
                    <label for="cpfCnpj">CPF ou CNPJ</label>
                    <input type="text" id="cpfCnpj" name="cpfCnpj" required placeholder="000.000.000-00" value="<?php echo $prefill_cpf; ?>">
                </div>

                <div class="form-group">
                    <label for="phone">Telefone / WhatsApp</label>
                    <input type="text" id="phone" name="phone" placeholder="(00) 90000-0000" value="<?php echo $prefill_phone; ?>">
                </div>

                <label>Forma de Pagamento</label>
                <div class="payment-tabs">
                    <div class="tab-btn active" onclick="setPaymentMethod('PIX')">⚡ PIX</div>
                    <div class="tab-btn" onclick="setPaymentMethod('CREDIT_CARD')">💳 Cartão</div>
                </div>
                <input type="hidden" id="payment_method" name="payment_method" value="PIX">

                <div id="card-fields" style="display: none;">
                    <?php if ( $active_gateway === 'mercadopago' ): ?>
                        <input type="hidden" id="mp_card_token" name="mp_card_token" value="">
                        <input type="hidden" id="mp_device_id" name="mp_device_id" value="">
                        <div class="form-group">
                            <label>Número do Cartão</label>
                            <div id="mp-cardNumber" class="mp-field-box"></div>
                        </div>
                        <div class="form-group">
                            <label for="card_holder">Nome no Cartão</label>
                            <input type="text" id="card_holder" name="card_holder" placeholder="Como impresso no cartão" autocomplete="cc-name">
                        </div>
                        <div style="display: flex; gap: 10px;">
                            <div class="form-group" style="flex:1;">
                                <label>Validade (MM/AA)</label>
                                <div id="mp-expirationDate" class="mp-field-box"></div>
                            </div>
                            <div class="form-group" style="flex:1;">
                                <label>CVV</label>
                                <div id="mp-securityCode" class="mp-field-box"></div>
                            </div>
                        </div>
                        <p style="font-size: 12px; color: var(--text-sub); margin: -6px 0 16px 0;">
                            Assinatura recorrente automática pelo Mercado Pago conforme o ciclo do plano escolhido.
                        </p>
                    <?php else: ?>
                        <div class="form-group">
                            <label for="card_number">Número do Cartão</label>
                            <input type="text" id="card_number" name="card_number" placeholder="0000 0000 0000 0000" inputmode="numeric" autocomplete="cc-number" maxlength="19">
                        </div>
                        <div class="form-group">
                            <label for="card_holder">Nome no Cartão</label>
                            <input type="text" id="card_holder" name="card_holder" placeholder="Como impresso no cartão" autocomplete="cc-name">
                        </div>
                        <div style="display: flex; gap: 10px;">
                            <div class="form-group" style="flex:1;">
                                <label for="card_month">Mês (MM)</label>
                                <input type="text" id="card_month" name="card_month" placeholder="12" inputmode="numeric" autocomplete="cc-exp-month" maxlength="2">
                            </div>
                            <div class="form-group" style="flex:1;">
                                <label for="card_year">Ano (AAAA)</label>
                                <input type="text" id="card_year" name="card_year" placeholder="2028" inputmode="numeric" autocomplete="cc-exp-year" maxlength="4">
                            </div>
                            <div class="form-group" style="flex:1;">
                                <label for="card_cvv">CVV</label>
                                <input type="text" id="card_cvv" name="card_cvv" placeholder="123" inputmode="numeric" autocomplete="cc-csc" maxlength="4">
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <button type="submit" id="btn-pay" class="btn-submit">
                    <?php echo $renewal_license ? 'Renovar Licença por R$ ' . $first_price : 'Pagar R$ ' . $first_price; ?>
                </button>
            </form>
        </div>

        <!-- Sucesso: Aguardando PIX -->
        <div id="result-box" class="result-box">

            <!-- Estado: PIX pendente (QR Code) -->
            <div id="pix-pending-area" style="display:none;">
                <h2 style="font-size: 20px; color: #a78bfa; margin-bottom: 6px;">Quase lá! Realize o pagamento PIX</h2>
                <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 16px;">Escaneie o QR Code ou copie o código. Sua chave de licença será revelada automaticamente após a confirmação.</p>

                <img id="pix-image" class="pix-qr" src="" alt="QR Code PIX">

                <div style="margin-top: 12px;">
                    <input type="text" id="pix-payload" readonly style="font-size: 11px; text-align: center; cursor: pointer;" onclick="this.select()">
                    <button class="btn-copy" style="margin-top: 8px; width:100%;" onclick="copyPixPayload()">Copiar Código PIX Copia e Cola</button>
                </div>

                <div id="pix-status-msg" style="margin-top: 18px; font-size: 13px; color: var(--text-sub); display:flex; align-items:center; justify-content:center; gap:8px;">
                    <span id="pix-spinner" style="display:inline-block; width:14px; height:14px; border:2px solid #7c3aed; border-top-color:transparent; border-radius:50%; animation: spin 0.8s linear infinite;"></span>
                    Verificando pagamento automaticamente...
                </div>
            </div>

            <!-- Estado: Pagamento Confirmado -->
            <div id="payment-confirmed-area" style="display:none;">
                <h2 style="font-size: 22px; color: var(--success); margin-bottom: 10px;">Pagamento Confirmado!</h2>
                <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 16px;">
                    <?php echo $renewal_license ? 'Sua licença foi renovada com sucesso.' : 'Copie sua chave e cole no plugin WordPress:'; ?>
                </p>
                <div class="key-display" id="generated-key"></div>
                <button class="btn-copy" style="width:100%; margin-top: 8px;" onclick="copyKey()">Copiar Chave de Licença</button>
            </div>

        </div>
    </div>
</div>

<style>
    @keyframes spin { to { transform: rotate(360deg); } }
</style>

<script>
    const isRenewal     = <?php echo $renewal_license ? 'true' : 'false'; ?>;
    const activeGateway = <?php echo json_encode( $active_gateway ); ?>;
    const mpPublicKey   = <?php echo json_encode( $mp_public_key ); ?>;
    let mpInstance      = null;
    let mpFieldsMounted = false;
    let pollingInterval = null;
    let pollingAttempts = 0;
    const MAX_ATTEMPTS  = 72; // 72 x 5s = 6 minutos

    function mountMpFieldsOnce() {
        if (activeGateway !== 'mercadopago' || mpFieldsMounted) return;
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

    function selectPlanCard(card, planId, rawPrice) {
        document.querySelectorAll('.plan-card').forEach(c => c.classList.remove('selected'));
        card.classList.add('selected');
        document.getElementById('plan_id').value = planId;

        const formatted = parseFloat(rawPrice).toLocaleString('pt-BR', { minimumFractionDigits: 2 });
        const prefix = isRenewal ? 'Renovar Licença por R$ ' : 'Pagar R$ ';
        document.getElementById('btn-pay').innerText = prefix + formatted;
        document.getElementById('display-price').innerText = 'R$ ' + formatted;
    }

    function setPaymentMethod(method) {
        document.getElementById('payment_method').value = method;
        document.querySelectorAll('.tab-btn').forEach(btn => btn.classList.remove('active'));
        if (method === 'PIX') {
            document.querySelectorAll('.tab-btn')[0].classList.add('active');
            document.getElementById('card-fields').style.display = 'none';
        } else {
            document.querySelectorAll('.tab-btn')[1].classList.add('active');
            document.getElementById('card-fields').style.display = 'block';
            mountMpFieldsOnce();
        }
    }

    function revealKey(licenseKey) {
        if (pollingInterval) { clearInterval(pollingInterval); pollingInterval = null; }
        document.getElementById('pix-pending-area').style.display   = 'none';
        document.getElementById('payment-confirmed-area').style.display = 'block';
        document.getElementById('generated-key').innerText = licenseKey;
    }

    function startPolling(paymentId) {
        pollingInterval = setInterval(function() {
            pollingAttempts++;

            if (pollingAttempts > MAX_ATTEMPTS) {
                clearInterval(pollingInterval);
                document.getElementById('pix-status-msg').innerHTML = 'Tempo esgotado. Verifique seu e-mail para receber a chave após confirmação manual.';
                return;
            }

            const fd = new FormData();
            fd.append('action', 'check_payment_status');
            fd.append('payment_id', paymentId);

            fetch('', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (d.confirmed && d.license_key) {
                        revealKey(d.license_key);
                    }
                })
                .catch(() => {}); // Ignorar erros de rede e continuar tentando
        }, 5000);
    }

    document.getElementById('checkout-form').addEventListener('submit', async function(e) {
        e.preventDefault();
        const btn        = document.getElementById('btn-pay');
        const alertError = document.getElementById('alert-error');
        alertError.style.display = 'none';
        btn.disabled = true;
        btn.innerText = 'Processando...';

        if (activeGateway === 'mercadopago') {
            const devEl = document.getElementById('mp_device_id');
            if (devEl && typeof MP_DEVICE_SESSION_ID !== 'undefined') {
                devEl.value = MP_DEVICE_SESSION_ID;
            }

            if (document.getElementById('payment_method').value === 'CREDIT_CARD') {
                if (!mpInstance || !mpFieldsMounted) {
                    btn.disabled = false;
                    btn.innerText = isRenewal ? 'Renovar Licença' : 'Pagar';
                    alertError.innerText = 'Public Key do Mercado Pago não configurada ou SDK não carregado.';
                    alertError.style.display = 'block';
                    return;
                }

                const holderName = (document.getElementById('card_holder')?.value || '').trim();
                const docNum     = (document.getElementById('cpfCnpj')?.value || '').replace(/\D/g, '');
                if (!holderName || !docNum) {
                    btn.disabled = false;
                    btn.innerText = isRenewal ? 'Renovar Licença' : 'Pagar';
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
                    btn.innerText = isRenewal ? 'Renovar Licença' : 'Pagar';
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
        }

        const formData = new FormData(this);

        fetch('', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerText = isRenewal ? 'Renovar Licença' : 'Pagar';

            if (!data.success) {
                const errMsg = typeof data.message === 'object' ? JSON.stringify(data.message) : (data.message || 'Erro ao processar requisição.');
                alertError.innerText = errMsg;
                alertError.style.display = 'block';
                return;
            }

            document.getElementById('checkout-form-container').style.display = 'none';
            document.getElementById('result-box').style.display = 'block';

            // Cartão aprovado imediatamente
            if (data.license_key) {
                document.getElementById('payment-confirmed-area').style.display = 'block';
                document.getElementById('generated-key').innerText = data.license_key;
                return;
            }

            // PIX: mostrar QR Code e iniciar polling
            if (data.pix) {
                document.getElementById('pix-pending-area').style.display = 'block';
                if (data.pix.encodedImage) {
                    document.getElementById('pix-image').src = data.pix.encodedImage.startsWith('data:')
                        ? data.pix.encodedImage
                        : ('data:image/png;base64,' + data.pix.encodedImage);
                } else if (data.pix.qrCodeUrl) {
                    document.getElementById('pix-image').src = data.pix.qrCodeUrl;
                }
                document.getElementById('pix-payload').value = data.pix.payload;
                startPolling(data.payment_id);
            } else if (data.payment_link) {
                // Link de Pagamento externo
                document.getElementById('pix-pending-area').style.display = 'block';
                document.getElementById('pix-image').style.display = 'none';
                document.getElementById('pix-payload').style.display = 'none';
                document.getElementById('pix-pending-area').innerHTML = `
                    <h2 style="font-size: 20px; color: #a78bfa; margin-bottom: 6px;">Cobrança gerada com sucesso!</h2>
                    <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 16px;">Clique no botão abaixo para concluir o seu pagamento. Esta tela atualizará automaticamente após a compensação.</p>
                    <a href="${data.payment_link}" target="_blank" class="btn-submit" style="display:inline-block; text-align:center; text-decoration:none; margin-bottom:12px; padding:12px 20px;">🔗 Acessar Link de Pagamento</a>
                    <div id="pix-status-msg" style="margin-top: 18px; font-size: 13px; color: var(--text-sub); display:flex; align-items:center; justify-content:center; gap:8px;">
                        <span id="pix-spinner" style="display:inline-block; width:14px; height:14px; border:2px solid #7c3aed; border-top-color:transparent; border-radius:50%; animation: spin 0.8s linear infinite;"></span>
                        Aguardando confirmação do pagamento...
                    </div>
                `;
                startPolling(data.payment_id);
            } else if (data.payment_id) {
                // Pagamento em análise (ex: Cartão de Crédito)
                document.getElementById('pix-pending-area').style.display = 'block';
                document.getElementById('pix-image').style.display = 'none';
                document.getElementById('pix-payload').style.display = 'none';
                document.getElementById('pix-pending-area').innerHTML = `
                    <h2 style="font-size: 20px; color: #a78bfa; margin-bottom: 6px;">Processando Pagamento...</h2>
                    <p style="font-size: 13px; color: var(--text-sub); margin-bottom: 16px;">Sua transação com cartão foi submetida e está sendo confirmada pela operadora.</p>
                    <div id="pix-status-msg" style="margin-top: 18px; font-size: 13px; color: var(--text-sub); display:flex; align-items:center; justify-content:center; gap:8px;">
                        <span id="pix-spinner" style="display:inline-block; width:14px; height:14px; border:2px solid #7c3aed; border-top-color:transparent; border-radius:50%; animation: spin 0.8s linear infinite;"></span>
                        Aguardando confirmação do pagamento...
                    </div>
                `;
                startPolling(data.payment_id);
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerText = isRenewal ? 'Renovar Licença' : 'Pagar';
            alertError.innerText = 'Erro de comunicação com o servidor.';
            alertError.style.display = 'block';
        });
    });

    function copyKey() {
        const key = document.getElementById('generated-key').innerText;
        navigator.clipboard.writeText(key).then(() => alert('Chave de licença copiada!'));
    }

    function copyPixPayload() {
        const payload = document.getElementById('pix-payload').value;
        navigator.clipboard.writeText(payload).then(() => alert('Código PIX copiado!'));
    }
</script>
</body>
</html>

