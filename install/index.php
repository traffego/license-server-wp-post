<?php
/**
 * Instalador Web do Servidor de Licenças — WP AI Publisher.
 * Recebe os dados de um banco MySQL vazio, cria as tabelas/planos via schema.sql
 * e gera o arquivo config.php na raiz do projeto.
 *
 * @package WPAIPublisher
 */

session_start();

define( 'WPAIP_INSTALLER', true );
require_once __DIR__ . '/installer-helpers.php';

$root_dir    = dirname( __DIR__ );
$config_path = $root_dir . DIRECTORY_SEPARATOR . 'config.php';
$schema_path = __DIR__ . DIRECTORY_SEPARATOR . 'schema.sql';

// Exibição única do resumo imediatamente após instalação bem-sucedida
$install_summary = null;
if ( isset( $_GET['done'] ) && ! empty( $_SESSION['wpaip_install_summary'] ) ) {
    $install_summary = $_SESSION['wpaip_install_summary'];
    if ( ! empty( $install_summary['config_written'] ) ) {
        unset( $_SESSION['wpaip_install_summary'] );
    }
}

// Trava de segurança: se config.php já existe (e não estamos exibindo o resumo recém-concluído), bloqueia
if ( file_exists( $config_path ) && $install_summary === null ) {
    http_response_code( 403 );
    ?>
    <!DOCTYPE html>
    <html lang="pt-BR">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Instalação Bloqueada — License Server</title>
        <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;700&display=swap" rel="stylesheet">
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; }
            body { background: #0b0813; color: #f8fafc; font-family: 'Outfit', sans-serif; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; }
            .card { max-width: 520px; width: 100%; background: #161124; border: 1px solid rgba(239, 68, 68, 0.35); border-radius: 16px; padding: 32px; text-align: center; }
            h1 { font-size: 22px; margin-bottom: 12px; color: #fca5a5; }
            p { font-size: 14px; color: #94a3b8; line-height: 1.6; margin-bottom: 22px; }
            code { background: rgba(255,255,255,0.08); padding: 2px 6px; border-radius: 4px; color: #e2e8f0; }
            .btn { display: inline-block; padding: 12px 22px; border-radius: 10px; background: #7c3aed; color: #fff; text-decoration: none; font-weight: 600; font-size: 14px; }
        </style>
    </head>
    <body>
        <div class="card">
            <h1>Instalador bloqueado por segurança</h1>
            <p>O arquivo <code>config.php</code> já existe neste servidor. Para evitar sobrescrita por terceiros, o instalador foi bloqueado. Por segurança extra, recomendamos remover a pasta <code>install/</code>.</p>
            <a href="../index.php" class="btn">Ir para o Painel</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

if ( empty( $_SESSION['wpaip_install_csrf'] ) ) {
    $_SESSION['wpaip_install_csrf'] = bin2hex( random_bytes( 32 ) );
}

$env        = wpaip_installer_check_environment( $root_dir );
$error_msg  = '';
$form_state = [
    'db_host'           => 'localhost',
    'db_name'           => '',
    'db_user'           => '',
    'admin_user'        => 'admin',
    'mp_public_key'     => '',
    'mp_access_token'   => '',
    'mp_webhook_secret' => '',
];

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $install_summary === null ) {
    foreach ( $form_state as $k => $_ ) {
        if ( isset( $_POST[ $k ] ) ) {
            $form_state[ $k ] = trim( (string) $_POST[ $k ] );
        }
    }

    $csrf_post = (string) ( $_POST['csrf_token'] ?? '' );
    if ( ! hash_equals( $_SESSION['wpaip_install_csrf'], $csrf_post ) ) {
        $error_msg = 'Sessão expirada. Recarregue a página e tente novamente.';
    } elseif ( $env['has_fatal'] ) {
        $error_msg = 'Corrija os requisitos obrigatórios do PHP antes de continuar.';
    } else {
        try {
            $data = wpaip_installer_validate_input( $_POST );
            $pdo  = wpaip_installer_connect_empty_db(
                $data['db_host'],
                $data['db_name'],
                $data['db_user'],
                $data['db_pass']
            );

            wpaip_installer_apply_schema( $pdo, $schema_path );
            wpaip_installer_save_mp_settings(
                $pdo,
                $data['mp_public_key'],
                $data['mp_access_token'],
                $data['mp_webhook_secret']
            );

            $config_content = wpaip_installer_render_config_php( $data );
            $config_written = ( @file_put_contents( $config_path, $config_content, LOCK_EX ) !== false );

            $base_url = wpaip_installer_base_url();
            $_SESSION['wpaip_install_summary'] = [
                'db_name'        => $data['db_name'],
                'admin_user'     => $data['admin_user'],
                'config_written' => $config_written,
                'config_content' => $config_written ? '' : $config_content,
                'panel_url'      => $base_url . '/index.php',
                'checkout_url'   => $base_url . '/checkout.php',
                'webhook_url'    => $base_url . '/api/webhook-mercadopago.php',
            ];

            header( 'Location: index.php?done=1' );
            exit;
        } catch ( Throwable $e ) {
            $error_msg = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Instalação — Servidor de Licenças WP AI Publisher</title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #0b0813;
            --card: #161124;
            --border: rgba(124, 58, 237, 0.25);
            --accent: #7c3aed;
            --text: #f8fafc;
            --sub: #94a3b8;
            --input: #0f0b1a;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            background: radial-gradient(circle at top center, rgba(124, 58, 237, 0.16), transparent 55%), var(--bg);
            color: var(--text);
            font-family: 'Outfit', sans-serif;
            min-height: 100vh;
            padding: 36px 16px;
        }
        .wrap { max-width: 720px; margin: 0 auto; }
        .header { text-align: center; margin-bottom: 26px; }
        .badge {
            display: inline-block;
            background: rgba(124, 58, 237, 0.18);
            border: 1px solid rgba(124, 58, 237, 0.4);
            color: #c4b5fd;
            font-size: 12px;
            font-weight: 700;
            padding: 4px 12px;
            border-radius: 999px;
            margin-bottom: 10px;
        }
        h1 { font-size: 28px; font-weight: 800; margin-bottom: 8px; }
        .subtitle { color: var(--sub); font-size: 14px; }
        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 26px;
            margin-bottom: 18px;
        }
        .card h2 { font-size: 16px; font-weight: 700; margin-bottom: 14px; color: #e2e8f0; }
        .env-list { list-style: none; display: grid; gap: 8px; font-size: 13px; }
        .env-item { display: flex; justify-content: space-between; align-items: center; padding: 8px 12px; background: var(--input); border-radius: 8px; }
        .ok { color: #34d399; font-weight: 700; }
        .warn { color: #fbbf24; font-weight: 700; }
        .fail { color: #f87171; font-weight: 700; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        @media (max-width: 640px) { .grid-2 { grid-template-columns: 1fr; } }
        .field { margin-bottom: 14px; }
        label { display: block; font-size: 12px; font-weight: 600; color: var(--sub); margin-bottom: 6px; text-transform: uppercase; letter-spacing: .04em; }
        input, textarea {
            width: 100%;
            background: var(--input);
            border: 1px solid rgba(148, 163, 184, 0.22);
            border-radius: 10px;
            padding: 12px 14px;
            color: #fff;
            font-size: 14px;
            font-family: inherit;
            outline: none;
        }
        input:focus, textarea:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.2); }
        textarea { font-family: monospace; font-size: 12px; min-height: 220px; }
        .hint { font-size: 12px; color: var(--sub); margin-top: 4px; }
        .alert {
            padding: 14px 16px;
            border-radius: 12px;
            font-size: 14px;
            margin-bottom: 18px;
            line-height: 1.5;
        }
        .alert-error { background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.45); color: #fca5a5; }
        .alert-success { background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(16, 185, 129, 0.45); color: #6ee7b7; }
        .alert-warn { background: rgba(245, 158, 11, 0.12); border: 1px solid rgba(245, 158, 11, 0.45); color: #fcd34d; }
        .btn {
            display: inline-block;
            width: 100%;
            padding: 15px 20px;
            border: none;
            border-radius: 10px;
            background: linear-gradient(135deg, #7c3aed, #9333ea);
            color: #fff;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            text-align: center;
            text-decoration: none;
        }
        .btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .copy-row { display: flex; gap: 8px; margin-bottom: 12px; }
        .copy-row input { font-family: monospace; font-size: 13px; color: #c4b5fd; }
        .btn-sm {
            width: auto;
            padding: 0 16px;
            border-radius: 10px;
            background: #2e264d;
            border: 1px solid var(--border);
            color: #fff;
            font-weight: 600;
            font-size: 13px;
            cursor: pointer;
            white-space: nowrap;
        }
    </style>
</head>
<body>
<div class="wrap">
    <div class="header">
        <span class="badge">WP AI Publisher · Setup</span>
        <h1>Instalação do Servidor de Licenças</h1>
        <p class="subtitle">Informe um banco MySQL já criado e vazio para configurar tabelas, planos e acesso ao painel.</p>
    </div>

    <?php if ( $install_summary !== null ) : ?>
        <div class="alert alert-success">
            <strong>Instalação concluída no banco <code><?php echo wpaip_h( $install_summary['db_name'] ); ?></code>!</strong><br>
            Tabelas (<code>licenses</code>, <code>activations</code>, <code>settings</code>, <code>plans</code>) e os 3 planos iniciais foram criados.
        </div>

        <?php if ( empty( $install_summary['config_written'] ) ) : ?>
            <div class="card">
                <h2>Passo final obrigatório: salvar o arquivo config.php</h2>
                <div class="alert alert-warn">
                    O servidor não tinha permissão de escrita na pasta raiz. Crie manualmente o arquivo <code>config.php</code> na raiz de <code>license-server-wp-post/</code> com o conteúdo abaixo:
                </div>
                <div class="field">
                    <textarea id="config-output" readonly onclick="this.select()"><?php echo wpaip_h( $install_summary['config_content'] ); ?></textarea>
                </div>
                <button type="button" class="btn-sm" style="padding:10px 16px;" onclick="copyText('config-output', this)">Copiar conteúdo do config.php</button>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2>Links prontos do seu servidor</h2>
            <div class="field">
                <label>Painel Administrativo (usuário: <?php echo wpaip_h( $install_summary['admin_user'] ); ?>)</label>
                <div class="copy-row">
                    <input type="text" id="u-panel" readonly value="<?php echo wpaip_h( $install_summary['panel_url'] ); ?>">
                    <button type="button" class="btn-sm" onclick="copyText('u-panel', this)">Copiar</button>
                </div>
            </div>
            <div class="field">
                <label>URL do Checkout Público</label>
                <div class="copy-row">
                    <input type="text" id="u-checkout" readonly value="<?php echo wpaip_h( $install_summary['checkout_url'] ); ?>">
                    <button type="button" class="btn-sm" onclick="copyText('u-checkout', this)">Copiar</button>
                </div>
            </div>
            <div class="field">
                <label>URL do Webhook Mercado Pago</label>
                <div class="copy-row">
                    <input type="text" id="u-webhook" readonly value="<?php echo wpaip_h( $install_summary['webhook_url'] ); ?>">
                    <button type="button" class="btn-sm" onclick="copyText('u-webhook', this)">Copiar</button>
                </div>
                <p class="hint">No painel do Mercado Pago, marque os eventos: payment, subscription_preapproval e subscription_authorized_payment.</p>
            </div>

            <div class="alert alert-warn" style="margin-top:16px;">
                <strong>Segurança:</strong> por precaução, apague a pasta <code>install/</code> do servidor após acessar o painel.
            </div>

            <a href="../index.php" class="btn">Acessar Painel Administrativo</a>
        </div>

        <script>
            function copyText(id, btn) {
                var el = document.getElementById(id);
                el.select();
                navigator.clipboard.writeText(el.value).then(function () {
                    var old = btn.textContent;
                    btn.textContent = 'Copiado!';
                    setTimeout(function () { btn.textContent = old; }, 1500);
                });
            }
        </script>
    <?php else : ?>

        <div class="card">
            <h2>1. Verificação do Ambiente</h2>
            <ul class="env-list">
                <?php foreach ( $env['checks'] as $check ) : ?>
                    <li class="env-item">
                        <span><?php echo wpaip_h( $check['label'] ); ?></span>
                        <?php if ( $check['ok'] ) : ?>
                            <span class="ok">OK</span>
                        <?php elseif ( $check['fatal'] ) : ?>
                            <span class="fail">Obrigatório</span>
                        <?php else : ?>
                            <span class="warn">Aviso</span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ( ! $env['writable'] ) : ?>
                <p class="hint" style="margin-top:10px; color:#fcd34d;">
                    A pasta raiz não está gravável pelo PHP. Ao final, o instalador vai exibir o conteúdo de <code>config.php</code> para você copiar e salvar manualmente.
                </p>
            <?php endif; ?>
        </div>

        <?php if ( $error_msg !== '' ) : ?>
            <div class="alert alert-error"><?php echo wpaip_h( $error_msg ); ?></div>
        <?php endif; ?>

        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo wpaip_h( $_SESSION['wpaip_install_csrf'] ); ?>">

            <div class="card">
                <h2>2. Banco de Dados MySQL (Vazio)</h2>
                <div class="grid-2">
                    <div class="field">
                        <label for="db_host">Host do Banco</label>
                        <input type="text" id="db_host" name="db_host" required value="<?php echo wpaip_h( $form_state['db_host'] ); ?>" placeholder="localhost">
                    </div>
                    <div class="field">
                        <label for="db_name">Nome do Banco (vazio)</label>
                        <input type="text" id="db_name" name="db_name" required value="<?php echo wpaip_h( $form_state['db_name'] ); ?>" placeholder="u123456_licencas">
                    </div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="db_user">Usuário do Banco</label>
                        <input type="text" id="db_user" name="db_user" required value="<?php echo wpaip_h( $form_state['db_user'] ); ?>">
                    </div>
                    <div class="field">
                        <label for="db_pass">Senha do Banco</label>
                        <input type="password" id="db_pass" name="db_pass" value="">
                    </div>
                </div>
                <p class="hint">O instalador confere se o banco tem 0 tabelas antes de criar a estrutura.</p>
            </div>

            <div class="card">
                <h2>3. Acesso do Painel Administrativo</h2>
                <div class="field">
                    <label for="admin_user">Usuário Administrador</label>
                    <input type="text" id="admin_user" name="admin_user" required value="<?php echo wpaip_h( $form_state['admin_user'] ); ?>">
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="admin_pass">Senha (mín. 8 caracteres)</label>
                        <input type="password" id="admin_pass" name="admin_pass" required minlength="8">
                    </div>
                    <div class="field">
                        <label for="admin_pass_confirm">Confirmar Senha</label>
                        <input type="password" id="admin_pass_confirm" name="admin_pass_confirm" required minlength="8">
                    </div>
                </div>
            </div>

            <div class="card">
                <h2>4. Mercado Pago (Opcional — pode preencher depois)</h2>
                <div class="field">
                    <label for="mp_public_key">Public Key</label>
                    <input type="text" id="mp_public_key" name="mp_public_key" value="<?php echo wpaip_h( $form_state['mp_public_key'] ); ?>" placeholder="APP_USR-...">
                </div>
                <div class="field">
                    <label for="mp_access_token">Access Token</label>
                    <input type="password" id="mp_access_token" name="mp_access_token" value="<?php echo wpaip_h( $form_state['mp_access_token'] ); ?>" placeholder="APP_USR-...">
                </div>
                <div class="field">
                    <label for="mp_webhook_secret">Assinatura Secreta do Webhook</label>
                    <input type="password" id="mp_webhook_secret" name="mp_webhook_secret" value="<?php echo wpaip_h( $form_state['mp_webhook_secret'] ); ?>" placeholder="Opcional">
                </div>
            </div>

            <button type="submit" class="btn" <?php echo $env['has_fatal'] ? 'disabled' : ''; ?>>
                Instalar Estrutura e Gerar Configuração
            </button>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
