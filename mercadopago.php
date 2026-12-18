<?php
/**
 * Integração com a API do Mercado Pago (PIX via /v1/payments e Assinaturas via /preapproval).
 *
 * @package WPAIPublisher
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'DB_NAME' ) ) {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/db.php';
}

class MercadoPagoClient {

    const API_BASE = 'https://api.mercadopago.com';

    /**
     * Retorna a URL padrão para o Webhook do Mercado Pago neste servidor.
     */
    public static function get_default_webhook_url(): string {
        $is_https = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' )
            || ( ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https' );
        $scheme   = $is_https ? 'https' : 'http';
        $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir      = rtrim( dirname( $_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? '' ), '/\\' );

        if ( str_ends_with( $dir, '/api' ) ) {
            $dir = substr( $dir, 0, -4 );
        }

        return $scheme . '://' . $host . $dir . '/api/webhook-mercadopago.php';
    }

    /**
     * Gera um UUID v4 para uso no cabeçalho X-Idempotency-Key.
     */
    public static function generate_idempotency_key(): string {
        $data    = random_bytes( 16 );
        $data[6] = chr( ( ord( $data[6] ) & 0x0f ) | 0x40 );
        $data[8] = chr( ( ord( $data[8] ) & 0x3f ) | 0x80 );
        return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
    }

    /**
     * Faz requisição HTTP autenticada à API do Mercado Pago.
     */
    public static function api_request( string $endpoint, string $method = 'GET', array $payload = [], array $extra_headers = [] ): array {
        $access_token = trim( get_setting( 'mercadopago_access_token', '' ) );
        if ( empty( $access_token ) ) {
            return [
                'code' => 401,
                'data' => [ 'message' => 'Mercado Pago não configurado. Informe o Access Token no painel.' ],
            ];
        }

        $url     = self::API_BASE . $endpoint;
        $ch      = curl_init( $url );
        $headers = array_merge( [
            'Authorization: Bearer ' . $access_token,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: WPAIPublisher/1.0',
        ], $extra_headers );

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_HTTPHEADER     => $headers,
        ];

        $upper = strtoupper( $method );
        if ( $upper === 'POST' ) {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode( $payload );
        } elseif ( $upper !== 'GET' ) {
            $opts[CURLOPT_CUSTOMREQUEST] = $upper;
            if ( ! empty( $payload ) ) {
                $opts[CURLOPT_POSTFIELDS] = json_encode( $payload );
            }
        }

        curl_setopt_array( $ch, $opts );
        $response  = curl_exec( $ch );
        $http_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $curl_err  = curl_error( $ch );
        curl_close( $ch );

        if ( $curl_err ) {
            return [
                'code' => 0,
                'data' => [ 'message' => 'Erro cURL: ' . $curl_err ],
            ];
        }

        $data = json_decode( (string) $response, true );
        return [
            'code' => $http_code,
            'data' => is_array( $data ) ? $data : [ 'raw' => $response ],
        ];
    }

    /**
     * Testa se o Access Token configurado é válido consultando /users/me.
     */
    public static function test_connection(): array {
        $res = self::api_request( '/users/me' );
        if ( $res['code'] === 200 && ! empty( $res['data']['id'] ) ) {
            return [
                'success' => true,
                'user'    => $res['data'],
            ];
        }

        return [
            'success' => false,
            'message' => self::extract_error_message( $res, 'Falha ao autenticar no Mercado Pago.' ),
        ];
    }

    /**
     * Cria uma cobrança PIX avulsa via POST /v1/payments.
     *
     * @param array $params amount, name, cpf, email, description, external_reference, device_id.
     */
    public static function create_pix_payment( array $params ): array {
        $amount      = round( (float) ( $params['amount'] ?? 0 ), 2 );
        $name        = trim( (string) ( $params['name'] ?? 'Cliente' ) );
        $cpf         = preg_replace( '/\D/', '', (string) ( $params['cpf'] ?? '' ) );
        $email       = trim( (string) ( $params['email'] ?? '' ) );
        $description = trim( (string) ( $params['description'] ?? 'Licença WP AI Publisher' ) );
        $ext_ref     = trim( (string) ( $params['external_reference'] ?? '' ) );
        $device_id   = trim( (string) ( $params['device_id'] ?? '' ) );

        $name_parts = preg_split( '/\s+/', $name, 2 );
        $first_name = $name_parts[0] ?: 'Cliente';
        $last_name  = $name_parts[1] ?? $first_name;

        $payer = [
            'email'      => $email,
            'first_name' => substr( $first_name, 0, 100 ),
            'last_name'  => substr( $last_name, 0, 100 ),
        ];

        if ( ! empty( $cpf ) ) {
            $payer['identification'] = [
                'type'   => strlen( $cpf ) > 11 ? 'CNPJ' : 'CPF',
                'number' => $cpf,
            ];
        }

        // Margem de 35 min para respeitar com folga o mínimo de 30 min da API do MP contra desvios de relógio
        $expires_at = ( new DateTimeImmutable( '+35 minutes', new DateTimeZone( 'America/Sao_Paulo' ) ) )->format( 'Y-m-d\TH:i:s.000P' );

        $payload = [
            'transaction_amount' => $amount,
            'description'        => substr( $description, 0, 255 ),
            'payment_method_id'  => 'pix',
            'date_of_expiration' => $expires_at,
            'payer'              => $payer,
        ];

        if ( ! empty( $ext_ref ) ) {
            $payload['external_reference'] = $ext_ref;
        }

        $webhook_url = self::get_default_webhook_url();
        if ( str_starts_with( $webhook_url, 'https://' ) && ! str_contains( $webhook_url, 'localhost' ) && ! str_contains( $webhook_url, '127.0.0.1' ) ) {
            $payload['notification_url'] = $webhook_url;
        }

        $headers = [ 'X-Idempotency-Key: ' . self::generate_idempotency_key() ];
        if ( ! empty( $device_id ) ) {
            $headers[] = 'X-Meli-Session-Id: ' . $device_id;
        }

        $res = self::api_request( '/v1/payments', 'POST', $payload, $headers );

        $payment_id = (string) ( $res['data']['id'] ?? '' );
        $tx_data    = $res['data']['point_of_interaction']['transaction_data'] ?? [];
        $qr_code    = (string) ( $tx_data['qr_code'] ?? '' );
        $qr_base64  = (string) ( $tx_data['qr_code_base64'] ?? '' );

        if ( in_array( $res['code'], [ 200, 201 ], true ) && ! empty( $payment_id ) && ! empty( $qr_code ) ) {
            return [
                'success'    => true,
                'payment_id' => $payment_id,
                'status'     => (string) ( $res['data']['status'] ?? 'pending' ),
                'qr_code'    => $qr_code,
                'qr_base64'  => $qr_base64,
                'ticket_url' => (string) ( $tx_data['ticket_url'] ?? '' ),
                'raw'        => $res['data'],
            ];
        }

        return [
            'success' => false,
            'message' => self::extract_error_message( $res, 'Erro ao gerar PIX no Mercado Pago.' ),
        ];
    }

    /**
     * Converte duration_days em (frequency, frequency_type) compatíveis com /preapproval.
     */
    public static function map_duration_to_recurrence( int $duration_days ): array {
        $days = max( 1, $duration_days );
        if ( $days === 365 ) {
            return [ 'frequency' => 12, 'frequency_type' => 'months' ];
        }
        if ( $days >= 30 && ( $days % 30 ) === 0 ) {
            return [ 'frequency' => (int) ( $days / 30 ), 'frequency_type' => 'months' ];
        }
        return [ 'frequency' => $days, 'frequency_type' => 'days' ];
    }

    /**
     * Cria uma assinatura recorrente autorizada com cartão tokenizado (POST /preapproval).
     *
     * @param array $params amount, duration_days, email, card_token, description, external_reference, back_url, device_id.
     */
    public static function create_subscription( array $params ): array {
        $amount        = round( (float) ( $params['amount'] ?? 0 ), 2 );
        $duration_days = max( 1, (int) ( $params['duration_days'] ?? 30 ) );
        $email         = trim( (string) ( $params['email'] ?? '' ) );
        $card_token    = trim( (string) ( $params['card_token'] ?? '' ) );
        $description   = trim( (string) ( $params['description'] ?? 'Licença WP AI Publisher' ) );
        $ext_ref       = trim( (string) ( $params['external_reference'] ?? '' ) );
        $back_url      = trim( (string) ( $params['back_url'] ?? '' ) );
        $device_id     = trim( (string) ( $params['device_id'] ?? '' ) );

        if ( empty( $card_token ) ) {
            return [ 'success' => false, 'message' => 'Token do cartão não fornecido.' ];
        }

        if ( empty( $back_url ) || ! str_starts_with( $back_url, 'https://' ) || str_contains( $back_url, 'localhost' ) || str_contains( $back_url, '127.0.0.1' ) ) {
            $back_url = 'https://www.mercadopago.com.br';
        }

        $recurrence = self::map_duration_to_recurrence( $duration_days );

        $payload = [
            'reason'         => substr( $description, 0, 255 ),
            'payer_email'    => $email,
            'card_token_id'  => $card_token,
            'auto_recurring' => [
                'frequency'          => $recurrence['frequency'],
                'frequency_type'     => $recurrence['frequency_type'],
                'transaction_amount' => $amount,
                'currency_id'        => 'BRL',
            ],
            'back_url' => $back_url,
            'status'   => 'authorized',
        ];

        if ( ! empty( $ext_ref ) ) {
            $payload['external_reference'] = $ext_ref;
        }

        $headers = [ 'X-Idempotency-Key: ' . self::generate_idempotency_key() ];
        if ( ! empty( $device_id ) ) {
            $headers[] = 'X-Meli-Session-Id: ' . $device_id;
        }

        $res    = self::api_request( '/preapproval', 'POST', $payload, $headers );
        $sub_id = (string) ( $res['data']['id'] ?? '' );
        $status = strtolower( (string) ( $res['data']['status'] ?? '' ) );

        if ( in_array( $res['code'], [ 200, 201 ], true ) && ! empty( $sub_id ) && $status === 'authorized' ) {
            return [
                'success'           => true,
                'subscription_id'   => $sub_id,
                'status'            => $status,
                'next_payment_date' => (string) ( $res['data']['next_payment_date'] ?? '' ),
                'raw'               => $res['data'],
            ];
        }

        return [
            'success' => false,
            'message' => self::extract_error_message( $res, 'Não foi possível autorizar a assinatura no cartão.' ),
        ];
    }

    /**
     * Consulta um pagamento avulso pelo ID (GET /v1/payments/{id}).
     */
    public static function get_payment( string $payment_id ): array {
        if ( empty( $payment_id ) ) {
            return [ 'success' => false ];
        }

        $res = self::api_request( '/v1/payments/' . rawurlencode( $payment_id ) );
        if ( $res['code'] === 200 && ! empty( $res['data']['id'] ) ) {
            return [
                'success'            => true,
                'id'                 => (string) $res['data']['id'],
                'status'             => strtolower( (string) ( $res['data']['status'] ?? '' ) ),
                'status_detail'      => (string) ( $res['data']['status_detail'] ?? '' ),
                'external_reference' => (string) ( $res['data']['external_reference'] ?? '' ),
                'date_approved'      => (string) ( $res['data']['date_approved'] ?? '' ),
                'raw'                => $res['data'],
            ];
        }

        return [ 'success' => false ];
    }

    /**
     * Normaliza o status de um pagamento avulso: PAID, FAILED, CANCELLED, PENDING ou UNKNOWN.
     */
    public static function check_payment_status( string $payment_id ): string {
        $info = self::get_payment( $payment_id );
        if ( ! $info['success'] ) {
            return 'UNKNOWN';
        }

        return self::normalize_payment_status( $info['status'] );
    }

    /**
     * Normaliza status de pagamento do Mercado Pago para o padrão interno.
     */
    public static function normalize_payment_status( string $mp_status ): string {
        return match ( strtolower( $mp_status ) ) {
            'approved'                           => 'PAID',
            'cancelled', 'refunded', 'charged_back' => 'CANCELLED',
            'rejected'                           => 'FAILED',
            'pending', 'in_process', 'authorized', 'in_mediation' => 'PENDING',
            default                              => 'UNKNOWN',
        };
    }

    /**
     * Consulta uma assinatura recorrente pelo ID (GET /preapproval/{id}).
     */
    public static function get_preapproval( string $preapproval_id ): array {
        if ( empty( $preapproval_id ) ) {
            return [ 'success' => false ];
        }

        $res = self::api_request( '/preapproval/' . rawurlencode( $preapproval_id ) );
        if ( $res['code'] === 200 && ! empty( $res['data']['id'] ) ) {
            return [
                'success'            => true,
                'id'                 => (string) $res['data']['id'],
                'status'             => strtolower( (string) ( $res['data']['status'] ?? '' ) ),
                'next_payment_date'  => (string) ( $res['data']['next_payment_date'] ?? '' ),
                'date_created'       => (string) ( $res['data']['date_created'] ?? '' ),
                'external_reference' => (string) ( $res['data']['external_reference'] ?? '' ),
                'raw'                => $res['data'],
            ];
        }

        return [ 'success' => false ];
    }

    /**
     * Consulta uma fatura/pagamento autorizado da assinatura (GET /authorized_payments/{id}).
     */
    public static function get_authorized_payment( string $authorized_payment_id ): array {
        if ( empty( $authorized_payment_id ) ) {
            return [ 'success' => false ];
        }

        $res = self::api_request( '/authorized_payments/' . rawurlencode( $authorized_payment_id ) );
        if ( $res['code'] === 200 && ! empty( $res['data']['id'] ) ) {
            $payment = $res['data']['payment'] ?? [];
            return [
                'success'            => true,
                'id'                 => (string) $res['data']['id'],
                'preapproval_id'     => (string) ( $res['data']['preapproval_id'] ?? '' ),
                'external_reference' => (string) ( $res['data']['external_reference'] ?? '' ),
                'debit_date'         => (string) ( $res['data']['debit_date'] ?? $res['data']['date_created'] ?? '' ),
                'invoice_status'     => strtolower( (string) ( $res['data']['status'] ?? '' ) ),
                'payment_id'         => (string) ( $payment['id'] ?? '' ),
                'payment_status'     => strtolower( (string) ( $payment['status'] ?? '' ) ),
                'status_detail'      => (string) ( $payment['status_detail'] ?? '' ),
                'raw'                => $res['data'],
            ];
        }

        return [ 'success' => false ];
    }

    /**
     * Lê um cabeçalho HTTP da requisição de forma insensível a maiúsculas/minúsculas.
     */
    public static function get_http_header( string $name ): string {
        $server_key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
        if ( ! empty( $_SERVER[ $server_key ] ) ) {
            return trim( (string) $_SERVER[ $server_key ] );
        }

        if ( function_exists( 'getallheaders' ) ) {
            $target = strtolower( $name );
            foreach ( getallheaders() as $header => $value ) {
                if ( strtolower( (string) $header ) === $target ) {
                    return trim( (string) $value );
                }
            }
        }

        return '';
    }

    /**
     * Valida a assinatura HMAC-SHA256 enviada pelo Mercado Pago no header x-signature.
     */
    public static function validate_webhook_signature( string $x_signature, string $x_request_id, string $data_id, string $secret ): bool {
        if ( empty( $x_signature ) || empty( $secret ) ) {
            return false;
        }

        $ts   = '';
        $hash = '';
        foreach ( explode( ',', $x_signature ) as $part ) {
            $pair = explode( '=', trim( $part ), 2 );
            if ( count( $pair ) === 2 ) {
                $key = strtolower( trim( $pair[0] ) );
                if ( $key === 'ts' ) {
                    $ts = trim( $pair[1] );
                } elseif ( $key === 'v1' ) {
                    $hash = strtolower( trim( $pair[1] ) );
                }
            }
        }

        if ( empty( $hash ) ) {
            return false;
        }

        $manifest = '';
        if ( ! empty( $data_id ) ) {
            $normalized_id = ctype_alnum( $data_id ) ? strtolower( $data_id ) : $data_id;
            $manifest     .= 'id:' . $normalized_id . ';';
        }
        if ( ! empty( $x_request_id ) ) {
            $manifest .= 'request-id:' . $x_request_id . ';';
        }
        if ( ! empty( $ts ) ) {
            $manifest .= 'ts:' . $ts . ';';
        }

        $calculated = hash_hmac( 'sha256', $manifest, $secret );
        return hash_equals( $calculated, $hash );
    }

    /**
     * Extrai mensagem de erro legível das respostas da API do Mercado Pago.
     */
    public static function extract_error_message( array $res, string $default = 'Erro na API do Mercado Pago.' ): string {
        $data = $res['data'] ?? [];
        if ( ! empty( $data['cause'][0]['description'] ) ) {
            $desc = (string) $data['cause'][0]['description'];
            $code = $data['cause'][0]['code'] ?? '';
            return $code ? "{$desc} (cód. {$code})" : $desc;
        }
        if ( ! empty( $data['message'] ) && is_string( $data['message'] ) ) {
            return $data['message'];
        }
        if ( ! empty( $data['error'] ) && is_string( $data['error'] ) ) {
            return $data['error'];
        }
        $code = $res['code'] ?? 0;
        return $default . ( $code ? " (HTTP {$code})" : '' );
    }
}
