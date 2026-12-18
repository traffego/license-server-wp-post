<?php
/**
 * Cliente SMTP nativo em PHP (sem dependências externas) e helpers de e-mail transacional.
 * Compatível com SSL (porta 465) e STARTTLS (porta 587).
 *
 * @package WPAIPublisher
 */

if ( count( get_included_files() ) === 1 ) {
    http_response_code( 403 );
    exit( 'Acesso direto negado.' );
}

class WpaipMailer {

    /**
     * Retorna a configuração SMTP atual da tabela settings.
     */
    public static function get_config(): array {
        $host       = trim( get_setting( 'smtp_host', '' ) );
        $port       = (int) trim( get_setting( 'smtp_port', '465' ) );
        $encryption = strtolower( trim( get_setting( 'smtp_encryption', '' ) ) );
        $user       = trim( get_setting( 'smtp_user', '' ) );
        $pass       = (string) get_setting( 'smtp_pass', '' );
        $from_name  = trim( get_setting( 'smtp_from_name', 'Post Fácil I.A.' ) );

        if ( $port <= 0 ) {
            $port = 465;
        }
        if ( ! in_array( $encryption, [ 'ssl', 'tls', 'none' ], true ) ) {
            $encryption = ( $port === 465 ) ? 'ssl' : 'tls';
        }
        if ( $from_name === '' ) {
            $from_name = 'Post Fácil I.A.';
        }

        return [
            'host'       => $host,
            'port'       => $port,
            'encryption' => $encryption,
            'user'       => $user,
            'pass'       => $pass,
            'from_name'  => $from_name,
        ];
    }

    /**
     * Verifica se o SMTP possui os campos mínimos configurados.
     */
    public static function is_configured(): bool {
        $cfg = self::get_config();
        return $cfg['host'] !== '' && $cfg['port'] > 0 && $cfg['user'] !== '' && $cfg['pass'] !== '';
    }

    /**
     * Remove quebras de linha e bytes nulos para evitar injeção de cabeçalhos.
     */
    public static function clean_header_value( string $value ): string {
        return trim( (string) preg_replace( '/[\r\n\0]+/', ' ', $value ) );
    }

    /**
     * Lê resposta SMTP (incluindo múltiplas linhas) e valida os códigos aceitos.
     *
     * @param resource $stream
     * @param int[]    $expected_codes
     * @throws RuntimeException Se a leitura falhar ou o código retornado for inesperado.
     */
    private static function read_response( $stream, array $expected_codes ): string {
        $lines = '';
        $code  = 0;

        while ( ( $line = fgets( $stream, 4096 ) ) !== false ) {
            $lines .= $line;
            if ( preg_match( '/^(\d{3})([ -])/', $line, $m ) ) {
                $code = (int) $m[1];
                if ( $m[2] === ' ' ) {
                    break;
                }
            }
        }

        if ( $code === 0 || ! in_array( $code, $expected_codes, true ) ) {
            throw new RuntimeException( 'Resposta SMTP inesperada: ' . trim( $lines ?: 'sem resposta do servidor' ) );
        }

        return $lines;
    }

    /**
     * Envia um comando SMTP e valida os códigos de resposta esperados.
     *
     * @param resource $stream
     * @param int[]    $expected_codes
     */
    private static function command( $stream, string $cmd, array $expected_codes ): string {
        fwrite( $stream, $cmd . "\r\n" );
        return self::read_response( $stream, $expected_codes );
    }

    /**
     * Executa o protocolo SMTP em um stream já aberto (permite testes com mock socket).
     *
     * @param resource $stream
     */
    public static function send_over_stream(
        $stream,
        array $cfg,
        string $to_email,
        string $subject,
        string $html_body,
        string $text_body = '',
        bool $allow_starttls = true
    ): void {
        self::read_response( $stream, [ 220 ] );

        $ehlo_host = preg_replace( '/[^a-zA-Z0-9.-]/', '', (string) ( $_SERVER['HTTP_HOST'] ?? 'localhost' ) ) ?: 'localhost';
        $caps      = self::command( $stream, 'EHLO ' . $ehlo_host, [ 250 ] );

        if ( $allow_starttls && $cfg['encryption'] === 'tls' ) {
            self::command( $stream, 'STARTTLS', [ 220 ] );
            $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if ( defined( 'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT' ) ) {
                $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if ( defined( 'STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT' ) ) {
                $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            if ( ! @stream_socket_enable_crypto( $stream, true, $crypto ) ) {
                throw new RuntimeException( 'Não foi possível iniciar STARTTLS com o servidor SMTP.' );
            }
            $caps = self::command( $stream, 'EHLO ' . $ehlo_host, [ 250 ] );
        }

        // Autenticação obrigatória (From igual ao usuário autenticado)
        if ( stripos( $caps, 'PLAIN' ) !== false && stripos( $caps, 'LOGIN' ) === false ) {
            $token = base64_encode( "\0" . $cfg['user'] . "\0" . $cfg['pass'] );
            self::command( $stream, 'AUTH PLAIN ' . $token, [ 235 ] );
        } else {
            self::command( $stream, 'AUTH LOGIN', [ 334 ] );
            self::command( $stream, base64_encode( $cfg['user'] ), [ 334 ] );
            self::command( $stream, base64_encode( $cfg['pass'] ), [ 235 ] );
        }

        $from_email = self::clean_header_value( $cfg['user'] );
        $from_name  = self::clean_header_value( $cfg['from_name'] );
        $clean_to   = self::clean_header_value( $to_email );
        $clean_subj = self::clean_header_value( $subject );

        self::command( $stream, 'MAIL FROM:<' . $from_email . '>', [ 250 ] );
        self::command( $stream, 'RCPT TO:<' . $clean_to . '>', [ 250, 251 ] );
        self::command( $stream, 'DATA', [ 354 ] );

        $boundary = 'wpaip_' . bin2hex( random_bytes( 12 ) );
        $plain    = $text_body !== '' ? $text_body : trim( strip_tags( str_replace( [ '<br>', '<br/>', '<br />', '</p>', '</li>' ], "\n", $html_body ) ) );

        $encoded_from_name = '=?UTF-8?B?' . base64_encode( $from_name ) . '?=';
        $encoded_subject   = '=?UTF-8?B?' . base64_encode( $clean_subj ) . '?=';
        $message_id        = '<' . bin2hex( random_bytes( 12 ) ) . '@' . $ehlo_host . '>';

        $raw  = 'Date: ' . gmdate( 'r' ) . "\r\n";
        $raw .= "Message-ID: {$message_id}\r\n";
        $raw .= "From: {$encoded_from_name} <{$from_email}>\r\n";
        $raw .= "To: <{$clean_to}>\r\n";
        $raw .= "Subject: {$encoded_subject}\r\n";
        $raw .= "MIME-Version: 1.0\r\n";
        $raw .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n\r\n";
        $raw .= "--{$boundary}\r\n";
        $raw .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= chunk_split( base64_encode( $plain ) ) . "\r\n";
        $raw .= "--{$boundary}\r\n";
        $raw .= "Content-Type: text/html; charset=UTF-8\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= chunk_split( base64_encode( $html_body ) ) . "\r\n";
        $raw .= "--{$boundary}--\r\n";

        // Dot-stuffing conforme RFC 5321
        $raw = preg_replace( '/^\./m', '..', $raw );

        fwrite( $stream, $raw . "\r\n.\r\n" );
        self::read_response( $stream, [ 250 ] );
        fwrite( $stream, "QUIT\r\n" );
    }

    /**
     * Envia um e-mail via SMTP configurado no painel admin.
     */
    public static function send( string $to_email, string $subject, string $html_body, string $text_body = '', ?array $override_cfg = null ): array {
        $cfg   = $override_cfg ?: self::get_config();
        $clean = trim( $to_email );

        if ( ! filter_var( $clean, FILTER_VALIDATE_EMAIL ) ) {
            return [ 'success' => false, 'message' => 'E-mail de destino inválido.' ];
        }
        if ( empty( $cfg['host'] ) || empty( $cfg['port'] ) || empty( $cfg['user'] ) || empty( $cfg['pass'] ) ) {
            return [ 'success' => false, 'message' => 'SMTP não configurado no painel.' ];
        }

        $prefix = ( $cfg['encryption'] === 'ssl' ) ? 'ssl://' : 'tcp://';
        $target = $prefix . $cfg['host'] . ':' . (int) $cfg['port'];
        $ctx    = stream_context_create( [
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ] );

        $errno  = 0;
        $errstr = '';
        $stream = @stream_socket_client( $target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx );
        if ( ! $stream ) {
            return [ 'success' => false, 'message' => "Falha ao conectar no SMTP ({$errno}): {$errstr}" ];
        }

        stream_set_timeout( $stream, 15 );

        try {
            self::send_over_stream( $stream, $cfg, $clean, $subject, $html_body, $text_body, true );
            fclose( $stream );
            return [ 'success' => true, 'message' => 'E-mail enviado com sucesso.' ];
        } catch ( Throwable $e ) {
            @fclose( $stream );
            return [ 'success' => false, 'message' => $e->getMessage() ];
        }
    }

    /**
     * Envia ao cliente o e-mail de confirmação com chave, download do plugin e tutorial.
     */
    public static function send_license_email( array $license, string $base_url, bool $is_renewal = false ): array {
        $to_email = trim( (string) ( $license['client_email'] ?? '' ) );
        $key      = trim( (string) ( $license['license_key'] ?? '' ) );
        if ( $to_email === '' || $key === '' ) {
            return [ 'success' => false, 'message' => 'Dados da licença insuficientes para enviar e-mail.' ];
        }

        $base         = rtrim( $base_url, '/' );
        $order_ref    = wpaip_license_order_ref( $license );
        $order_url    = $order_ref !== '' ? ( $base . '/checkout.php?order=' . rawurlencode( wpaip_make_order_token( $order_ref ) ) ) : ( $base . '/checkout.php' );
        $download_url = $base . '/download-plugin.php?key=' . rawurlencode( $key );
        $tutorial_url = $base . '/tutorial.php?key=' . rawurlencode( $key );
        $expires_txt  = ! empty( $license['expires_at'] ) ? date( 'd/m/Y', strtotime( (string) $license['expires_at'] ) ) : 'Sem vencimento definido';

        $title   = $is_renewal ? 'Sua licença do Post Fácil I.A. foi renovada' : 'Sua licença do Post Fácil I.A. está ativa!';
        $subject = $is_renewal ? 'Licença Renovada — Post Fácil I.A.' : 'Acesso Liberado: Chave e Download — Post Fácil I.A.';

        $key_h      = htmlspecialchars( $key, ENT_QUOTES, 'UTF-8' );
        $expires_h  = htmlspecialchars( $expires_txt, ENT_QUOTES, 'UTF-8' );
        $order_h    = htmlspecialchars( $order_url, ENT_QUOTES, 'UTF-8' );
        $dl_h       = htmlspecialchars( $download_url, ENT_QUOTES, 'UTF-8' );
        $tut_h      = htmlspecialchars( $tutorial_url, ENT_QUOTES, 'UTF-8' );

        $html = <<<HTML
<div style="background:#0b0813;padding:32px 16px;font-family:Arial,Helvetica,sans-serif;color:#f8fafc;">
  <div style="max-width:580px;margin:0 auto;background:#141122;border:1px solid #2e264d;border-radius:16px;padding:28px;">
    <h1 style="margin:0 0 10px;font-size:22px;color:#ffffff;">{$title}</h1>
    <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#cbd5e1;">
      Pagamento confirmado. Abaixo estão sua chave de ativação, o pacote do plugin e o tutorial passo a passo:
    </p>
    <div style="background:#0c0a14;border:1px dashed #7c3aed;border-radius:12px;padding:16px;text-align:center;margin-bottom:18px;">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:1px;color:#c4b5fd;margin-bottom:6px;">Chave de Licença</div>
      <div style="font-family:monospace;font-size:18px;font-weight:bold;color:#ffffff;word-break:break-all;">{$key_h}</div>
      <div style="font-size:12px;color:#94a3b8;margin-top:8px;">Validade atual: {$expires_h}</div>
    </div>
    <p style="margin:0 0 12px;">
      <a href="{$dl_h}" style="display:inline-block;background:#10b981;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 20px;border-radius:10px;font-size:14px;">Baixar Plugin (postfacil-ia.zip)</a>
    </p>
    <p style="margin:0 0 18px;font-size:13px;line-height:1.6;color:#cbd5e1;">
      Tutorial de instalação e configuração das chaves de I.A.:<br>
      <a href="{$tut_h}" style="color:#a78bfa;">{$tut_h}</a>
    </p>
    <p style="margin:0 0 14px;font-size:12px;color:#94a3b8;line-height:1.5;">
      Observação: se receber algum e-mail atrasado do Mercado Pago pedindo o pagamento deste pedido, pode desconsiderar — sua licença já está liberada.
    </p>
    <p style="margin:0;font-size:12px;color:#94a3b8;border-top:1px solid #2e264d;padding-top:14px;">
      Link do seu pedido: <a href="{$order_h}" style="color:#a78bfa;">Abrir pedido</a>
    </p>
  </div>
</div>
HTML;

        $text = "{$title}\n\n"
              . "Chave de Licença: {$key}\n"
              . "Validade atual: {$expires_txt}\n\n"
              . "Baixar Plugin (.zip): {$download_url}\n"
              . "Tutorial de Instalação: {$tutorial_url}\n"
              . "Link do pedido: {$order_url}\n\n"
              . "Observação: se receber algum e-mail atrasado do Mercado Pago pedindo pagamento deste pedido, pode desconsiderar.\n";

        return self::send( $to_email, $subject, $html, $text );
    }

    /**
     * Envia código numérico de 6 dígitos para confirmar acesso ao link de um pedido.
     */
    public static function send_order_verification_code_email( string $to_email, string $code ): array {
        $code_h  = htmlspecialchars( $code, ENT_QUOTES, 'UTF-8' );
        $subject = "Código de acesso ao pedido: {$code} — Post Fácil I.A.";
        $html    = <<<HTML
<div style="background:#0b0813;padding:32px 16px;font-family:Arial,Helvetica,sans-serif;color:#f8fafc;">
  <div style="max-width:520px;margin:0 auto;background:#141122;border:1px solid #2e264d;border-radius:16px;padding:28px;text-align:center;">
    <h1 style="margin:0 0 10px;font-size:20px;color:#ffffff;">Confirmação de Acesso ao Pedido</h1>
    <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#cbd5e1;">
      Use o código abaixo para visualizar a chave e o download do seu pedido. Ele expira em 15 minutos.
    </p>
    <div style="background:#0c0a14;border:1px solid #7c3aed;border-radius:12px;padding:16px;font-family:monospace;font-size:30px;letter-spacing:6px;font-weight:bold;color:#c4b5fd;margin-bottom:18px;">
      {$code_h}
    </div>
    <p style="margin:0;font-size:12px;color:#94a3b8;">
      Se você não solicitou este acesso, ignore este e-mail com segurança.
    </p>
  </div>
</div>
HTML;
        $text = "Código de verificação para acessar seu pedido no Post Fácil I.A.: {$code}\nVálido por 15 minutos.";

        return self::send( $to_email, $subject, $html, $text );
    }
}

/**
 * Entrega o e-mail de licença ativada/renovada apenas uma vez por referência (idempotente).
 */
function wpaip_deliver_license_email_once( PDO $db, array $license, string $credit_ref, string $base_url, bool $is_renewal = false ): bool {
    if ( ! WpaipMailer::is_configured() ) {
        return false;
    }

    $lic_id = (int) ( $license['id'] ?? 0 );
    if ( $lic_id <= 0 ) {
        return false;
    }

    $claim_ref = trim( $credit_ref ) !== '' ? trim( $credit_ref ) : ( 'LIC-ACT-' . $lic_id );
    $stmt      = $db->prepare( 'UPDATE licenses SET last_emailed_ref = ? WHERE id = ? AND (last_emailed_ref IS NULL OR last_emailed_ref <> ?)' );
    $stmt->execute( [ $claim_ref, $lic_id, $claim_ref ] );

    if ( $stmt->rowCount() === 0 ) {
        return false;
    }

    $res = WpaipMailer::send_license_email( $license, $base_url, $is_renewal );
    if ( empty( $res['success'] ) ) {
        $db->prepare( 'UPDATE licenses SET last_emailed_ref = NULL WHERE id = ? AND last_emailed_ref = ?' )->execute( [ $lic_id, $claim_ref ] );
        error_log( 'WpaipMailer erro ao enviar licença #' . $lic_id . ': ' . ( $res['message'] ?? 'desconhecido' ) );
        return false;
    }

    return true;
}
