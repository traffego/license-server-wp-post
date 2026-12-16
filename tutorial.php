<?php
/**
 * Página de Tutorial de Instalação e Uso — WP AI Publisher (Post Fácil I.A.).
 * Pode receber ?key=WPAIP-... após o pagamento para exibir a chave e o botão de download.
 *
 * @package WPAIPublisher
 */

$license_key = trim( (string) ( $_GET['key'] ?? '' ) );
$has_key     = ( $license_key !== '' );
$dl_url      = $has_key ? ( 'download-plugin.php?key=' . rawurlencode( $license_key ) ) : 'checkout.php';

function wpaip_tut_h( string $s ): string {
    return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tutorial de Instalação e Uso — Post Fácil I.A.</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Syne:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #08070d;
            --surface: #12101c;
            --surface-2: #191627;
            --border: rgba(167, 139, 250, 0.18);
            --accent: #7c3aed;
            --accent-2: #ec4899;
            --mint: #10b981;
            --text: #f8fafc;
            --muted: #94a3b8;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            background:
                radial-gradient(circle at 15% 10%, rgba(124, 58, 237, 0.16), transparent 40%),
                radial-gradient(circle at 85% 20%, rgba(236, 72, 153, 0.10), transparent 35%),
                var(--bg);
            color: var(--text);
            font-family: 'Inter', sans-serif;
            line-height: 1.6;
            padding: 32px 18px 64px;
        }
        .container { max-width: 960px; margin: 0 auto; }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 28px;
        }
        .brand {
            font-family: 'Syne', sans-serif;
            font-weight: 800;
            font-size: 20px;
            letter-spacing: -0.02em;
            color: #fff;
            text-decoration: none;
        }
        .brand span { color: #a78bfa; }
        .nav-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 18px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
            transition: transform .15s ease, opacity .15s ease;
        }
        .btn:hover { transform: translateY(-1px); opacity: .95; }
        .btn-primary {
            background: linear-gradient(135deg, var(--accent), #9333ea);
            color: #fff;
            box-shadow: 0 8px 24px rgba(124, 58, 237, 0.35);
        }
        .btn-outline {
            background: rgba(255,255,255,0.03);
            border-color: var(--border);
            color: #e2e8f0;
        }
        .hero {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 32px;
            margin-bottom: 26px;
        }
        .pill {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .08em;
            color: #c4b5fd;
            background: rgba(124, 58, 237, 0.16);
            border: 1px solid rgba(124, 58, 237, 0.35);
            padding: 4px 12px;
            border-radius: 999px;
            margin-bottom: 12px;
        }
        h1 {
            font-family: 'Syne', sans-serif;
            font-size: clamp(26px, 4vw, 36px);
            line-height: 1.15;
            margin-bottom: 10px;
        }
        .hero p { color: var(--muted); font-size: 15px; max-width: 680px; }

        .license-banner {
            margin-top: 22px;
            padding: 18px 20px;
            background: rgba(16, 185, 129, 0.08);
            border: 1px solid rgba(16, 185, 129, 0.35);
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .license-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 16px;
            font-weight: 700;
            color: #6ee7b7;
            word-break: break-all;
        }

        .steps { display: grid; gap: 18px; margin-bottom: 28px; }
        .step-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 26px;
            display: grid;
            grid-template-columns: 48px 1fr;
            gap: 18px;
        }
        @media (max-width: 600px) {
            .step-card { grid-template-columns: 1fr; padding: 20px; }
        }
        .step-num {
            width: 48px;
            height: 48px;
            border-radius: 14px;
            background: linear-gradient(135deg, rgba(124, 58, 237, 0.3), rgba(236, 72, 153, 0.25));
            border: 1px solid rgba(167, 139, 250, 0.4);
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Syne', sans-serif;
            font-weight: 800;
            font-size: 20px;
            color: #fff;
        }
        .step-card h2 {
            font-family: 'Syne', sans-serif;
            font-size: 20px;
            margin-bottom: 8px;
        }
        .step-card p, .step-card li { color: #cbd5e1; font-size: 14px; }
        .step-card ul, .step-card ol { padding-left: 18px; margin-top: 10px; display: grid; gap: 6px; }
        code.inline {
            background: var(--surface-2);
            border: 1px solid rgba(255,255,255,0.08);
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 12.5px;
            color: #c4b5fd;
        }

        .providers-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 12px;
            margin-top: 14px;
        }
        .provider-box {
            background: var(--surface-2);
            border: 1px solid rgba(255,255,255,0.08);
            border-radius: 12px;
            padding: 14px 16px;
        }
        .provider-box h3 { font-size: 14px; color: #fff; margin-bottom: 4px; }
        .provider-box .models { font-size: 12px; color: #a78bfa; margin-bottom: 6px; font-weight: 600; }
        .provider-box p { font-size: 12.5px; color: var(--muted); }
        .provider-box a { color: #c4b5fd; }

        .tip-box {
            margin-top: 14px;
            padding: 12px 14px;
            border-radius: 10px;
            background: rgba(124, 58, 237, 0.1);
            border: 1px solid rgba(124, 58, 237, 0.25);
            font-size: 13px;
            color: #ddd6fe;
        }
    </style>
</head>
<body>
<div class="container">
    <div class="topbar">
        <a href="checkout.php" class="brand">Post Fácil <span>I.A.</span></a>
        <div class="nav-actions">
            <?php if ( $has_key ) : ?>
                <a href="<?php echo wpaip_tut_h( $dl_url ); ?>" class="btn btn-primary">⬇ Baixar Plugin (.zip)</a>
            <?php else : ?>
                <a href="checkout.php" class="btn btn-primary">Adquirir Licença</a>
            <?php endif; ?>
            <a href="checkout.php" class="btn btn-outline">Ir para Checkout / Renovação</a>
        </div>
    </div>

    <section class="hero">
        <span class="pill">Guia Oficial · WordPress 6.0+ &amp; PHP 8.1+</span>
        <h1>Instalação e Primeiros Passos</h1>
        <p>Siga os 4 passos abaixo para instalar o plugin <strong>Post Fácil I.A.</strong> no seu WordPress, ativar sua licença e publicar seu primeiro artigo completo com texto e imagem.</p>

        <?php if ( $has_key ) : ?>
            <div class="license-banner">
                <div>
                    <div style="font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:#6ee7b7; font-weight:700;">Sua Chave de Licença</div>
                    <div class="license-code" id="tut-key"><?php echo wpaip_tut_h( $license_key ); ?></div>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-outline" onclick="copyTutKey(this)">Copiar Chave</button>
                    <a href="<?php echo wpaip_tut_h( $dl_url ); ?>" class="btn btn-primary">⬇ Baixar postfacil-ia.zip</a>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <div class="steps">
        <article class="step-card">
            <div class="step-num">1</div>
            <div>
                <h2>Instalar o arquivo ZIP no WordPress</h2>
                <p>Depois de baixar o pacote <code class="inline">postfacil-ia.zip</code>, faça o envio pelo próprio painel do seu site:</p>
                <ol>
                    <li>Acesse o painel administrativo do seu WordPress (<code class="inline">/wp-admin</code>).</li>
                    <li>No menu lateral, clique em <strong>Plugins &gt; Adicionar novo</strong> e depois em <strong>Enviar plugin</strong> no topo.</li>
                    <li>Selecione o arquivo <code class="inline">postfacil-ia.zip</code> e clique em <strong>Instalar agora</strong>.</li>
                    <li>Ao concluir, clique em <strong>Ativar plugin</strong>.</li>
                </ol>
                <div class="tip-box">
                    <strong>Requisitos mínimos:</strong> WordPress 6.0+ e PHP 8.1+. Não descompacte o arquivo antes de enviar no WordPress.
                </div>
            </div>
        </article>

        <article class="step-card">
            <div class="step-num">2</div>
            <div>
                <h2>Ativar sua chave de licença</h2>
                <p>Cada licença autoriza 1 domínio por padrão (para trocar de domínio depois, basta liberar o antigo no painel de licenças):</p>
                <ol>
                    <li>No menu lateral do WordPress, clique em <strong>POST FÁCIL</strong>.</li>
                    <li>Na tela de ativação, clique em <strong>"Já tem uma chave? Clique aqui para ativar"</strong>.</li>
                    <li>Cole sua chave <code class="inline">WPAIP-...</code> e clique em <strong>Ativar e Liberar Acesso</strong>.</li>
                </ol>
            </div>
        </article>

        <article class="step-card">
            <div class="step-num">3</div>
            <div>
                <h2>Conectar sua chave de I.A. (BYOK — sem markup)</h2>
                <p>O plugin se conecta direto à sua conta de I.A. (criptografada no seu WordPress). Em <strong>POST FÁCIL &gt; Chaves de API</strong>, configure ao menos um provedor de texto. Para imagens, o <strong>Pollinations AI</strong> já funciona de graça sem exigir chave.</p>

                <div class="providers-grid">
                    <div class="provider-box">
                        <h3>Google Gemini</h3>
                        <div class="models">gemini-3.8-flash · 3.6-flash · 3.5-flash-lite · 3.1-pro</div>
                        <p>Crie a chave em <a href="https://aistudio.google.com/" target="_blank" rel="noopener">aistudio.google.com</a> (tem cota grátis para texto). Suporta pesquisa no Google em tempo real.</p>
                    </div>
                    <div class="provider-box">
                        <h3>OpenAI (GPT)</h3>
                        <div class="models">gpt-6.3-astra · gpt-6.2-sol · gpt-5.6-sol · gpt-4.1 · o3</div>
                        <p>Crie a chave em <a href="https://platform.openai.com/" target="_blank" rel="noopener">platform.openai.com</a>. Também gera imagens com <strong>GPT Image 2 / DALL-E 3</strong>.</p>
                    </div>
                    <div class="provider-box">
                        <h3>Anthropic Claude</h3>
                        <div class="models">claude-sonnet-5-5 · opus-5-5 · haiku-5-5 · sonnet-4-5</div>
                        <p>Crie em <a href="https://console.anthropic.com/" target="_blank" rel="noopener">console.anthropic.com</a>. Excelente para redação editorial longa e natural.</p>
                    </div>
                    <div class="provider-box">
                        <h3>DeepSeek</h3>
                        <div class="models">deepseek-flash · deepseek-v4-pro · deepseek-chat</div>
                        <p>Crie em <a href="https://platform.deepseek.com/" target="_blank" rel="noopener">platform.deepseek.com</a>. Custo muito baixo por artigo gerado.</p>
                    </div>
                    <div class="provider-box">
                        <h3>Cloudflare Workers AI</h3>
                        <div class="models">Llama 3.3 70B · DeepSeek R1 Distill · FLUX.1 schnell</div>
                        <p>Use Account ID + API Token Workers AI do painel Cloudflare para texto e imagens.</p>
                    </div>
                    <div class="provider-box">
                        <h3>Imagens Extras</h3>
                        <div class="models">Pollinations (Grátis) · Gemini Image · HF · Poe · APIFrame</div>
                        <p>Escolha em <strong>Modelo de Imagem</strong>: Pollinations (sem chave), Hugging Face (grátis com token Read), Gemini Image, Poe ou APIFrame (Midjourney/FLUX 2).</p>
                    </div>
                </div>

                <div class="tip-box">
                    Use o botão <strong>Testar</strong> ao lado da chave dentro de <strong>POST FÁCIL &gt; Chaves de API</strong> e depois clique em <strong>Salvar Todas as Configurações</strong>.
                </div>
            </div>
        </article>

        <article class="step-card">
            <div class="step-num">4</div>
            <div>
                <h2>Gerar seu primeiro artigo e capa no Editor</h2>
                <p>Funciona tanto no Editor de Blocos (Gutenberg) quanto no Editor Clássico:</p>
                <ol>
                    <li>Vá em <strong>Posts &gt; Adicionar novo</strong>.</li>
                    <li>Abra o painel <strong>POST FÁCIL I.A.</strong> na barra lateral (ou clique no botão roxo flutuante no canto inferior da tela).</li>
                    <li>Escolha quantos parágrafos deseja (<code class="inline">1</code> a <code class="inline">5</code> ou <code class="inline">+</code>), opcionalmente adicione links de referência e estilo jornalístico, e digite o tema em <strong>Instruções</strong>.</li>
                    <li>Clique em <strong>✦ Gerar Artigo</strong> — título e corpo do texto vão direto para o post.</li>
                    <li>Gere a capa pelo provedor configurado ou pelos botões rápidos e publique.</li>
                </ol>
            </div>
        </article>
    </div>
</div>

<script>
    function copyTutKey(btn) {
        var el = document.getElementById('tut-key');
        if (!el) return;
        navigator.clipboard.writeText(el.innerText).then(function () {
            var old = btn.innerText;
            btn.innerText = 'Chave copiada!';
            setTimeout(function () { btn.innerText = old; }, 1600);
        });
    }
</script>
</body>
</html>
