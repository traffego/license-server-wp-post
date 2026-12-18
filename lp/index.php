<?php
/**
 * Landing Page oficial do Post Fácil I.A. — integrada ao banco de dados do servidor de licenças.
 * Carrega os planos reais da tabela `plans` e envia dados coerentes para ../checkout.php.
 *
 * @package WPAIPublisher
 */

header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );

$root_dir    = dirname( __DIR__ );
$config_file = $root_dir . '/config.php';
$db_file     = $root_dir . '/db.php';

$plans         = [];
$plans_warning = '';

if ( ! file_exists( $config_file ) || ! file_exists( $db_file ) ) {
    $plans_warning = 'Servidor de licenças ainda não configurado. Conclua a instalação para exibir os planos.';
} else {
    try {
        require_once $config_file;
        require_once $db_file;
        $db    = get_db_connection();
        $plans = $db->query( 'SELECT id, name, price, duration_days FROM plans ORDER BY price ASC' )->fetchAll();
        if ( empty( $plans ) ) {
            $plans_warning = 'Nenhum plano ativo cadastrado no painel.';
        }
    } catch ( Throwable $e ) {
        $plans_warning = 'Não foi possível carregar os planos no momento.';
    }
}

$first_plan     = $plans[0] ?? null;
$first_plan_id  = $first_plan ? (int) $first_plan['id'] : 0;
$first_name     = $first_plan ? (string) $first_plan['name'] : 'Post Fácil I.A.';
$first_days     = $first_plan ? max( 1, (int) ( $first_plan['duration_days'] ?? 30 ) ) : 30;
$first_price_br = $first_plan ? number_format( (float) $first_plan['price'], 2, ',', '.' ) : '0,00';

$base_daily_rate = null;
if ( $first_plan && (int) ( $first_plan['duration_days'] ?? 0 ) > 0 ) {
    $base_daily_rate = (float) $first_plan['price'] / (int) $first_plan['duration_days'];
}

function wpaip_lp_h( string $value ): string {
    return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}

$css_ver = file_exists( __DIR__ . '/style.css' ) ? (string) filemtime( __DIR__ . '/style.css' ) : '1';
$js_ver  = file_exists( __DIR__ . '/app.js' ) ? (string) filemtime( __DIR__ . '/app.js' ) : '1';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Post Fácil I.A. — Geração de posts com IA direto no WordPress</title>
  <meta name="description" content="Plugin WordPress que gera artigos completos com SEO e imagens usando OpenAI, Gemini, Claude, DeepSeek ou Cloudflare AI — direto do painel." />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Syne:wght@600;700;800&family=Inter:wght@400;500;600&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="style.css?v=<?php echo wpaip_lp_h( $css_ver ); ?>" />
</head>
<body>

  <!-- NAVBAR -->
  <nav class="navbar" id="navbar">
    <div class="container nav-inner">
      <div class="brand-wrap">
        <a href="#inicio" class="nav-logo" id="nav-logo-link">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 0C12 6.627 6.627 12 0 12C6.627 12 12 17.373 12 24C12 17.373 17.373 12 24 12C17.373 12 12 6.627 12 0Z"/></svg>
          Post Fácil <span>I.A.</span>
        </a>
        <a href="https://usetecnologias.com.br/" class="brand-sublink" target="_blank" rel="noopener">by Use Tecnologia</a>
      </div>
      <div class="nav-links">
        <a href="#como-funciona" class="nav-link">Como funciona</a>
        <a href="#faq" class="nav-link">FAQ</a>
        <a href="../checkout.php" class="btn-outline-sm" id="nav-cta-btn" target="_blank" rel="noopener">Comprar →</a>
      </div>
    </div>
  </nav>

  <!-- HERO — 2 colunas, texto à esquerda -->
  <section class="hero" id="inicio">
    <div class="hero-bg" aria-hidden="true">
      <div class="hero-bg-slide hero-bg-slide--1 active"></div>
      <div class="hero-bg-slide hero-bg-slide--2"></div>
    </div>
    <div class="container hero-container-flex">
      <div class="hero-inner">
        <h1 class="hero-headline">
          Matéria pronta em 2 minutos com I.A.
        </h1>
        <p class="hero-label">Plugin para WordPress · PHP 8.1+</p>
        <p class="hero-body">
          Escreva artigos completos, gere a imagem de capa e otimize o SEO sem sair do editor do WordPress. Usando sua própria chave de API — sem markup.
        </p>
        <div class="hero-actions">
          <a href="#cta-final" class="btn-primary" id="hero-cta-btn">Comprar Plugin</a>
          <a href="#como-funciona" class="hero-link">Como funciona ↓</a>
        </div>
        <p class="hero-note">OpenAI · Google Gemini · Claude · DeepSeek · Cloudflare AI</p>
      </div>
      <a href="https://usetecnologias.com.br/" target="_blank" rel="noopener" class="hero-use-badge" title="Use Tecnologias & Comunicação">
        <img src="assets/use-logo.png" alt="Use Tecnologias & Comunicação" />
      </a>
    </div>
  </section>

  <!-- MARQUEE / PROVEDORES -->
  <div class="marquee-wrap" aria-hidden="true">
    <div class="marquee-track">
      <span class="marquee-item">OpenAI (GPT)</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item">Google Gemini</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item">Anthropic Claude</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item">DeepSeek</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item">Cloudflare AI</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item">Gutenberg</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item">Editor Clássico</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item">Pollinations</span>
      <span class="marquee-sep">·</span>
      <span class="marquee-item" aria-hidden="true">OpenAI (GPT)</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
      <span class="marquee-item" aria-hidden="true">Google Gemini</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
      <span class="marquee-item" aria-hidden="true">Anthropic Claude</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
      <span class="marquee-item" aria-hidden="true">DeepSeek</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
      <span class="marquee-item" aria-hidden="true">Cloudflare AI</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
      <span class="marquee-item" aria-hidden="true">Gutenberg</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
      <span class="marquee-item" aria-hidden="true">Editor Clássico</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
      <span class="marquee-item" aria-hidden="true">Pollinations</span>
      <span class="marquee-sep" aria-hidden="true">·</span>
    </div>
  </div>

  <!-- PROBLEMA → SOLUÇÃO -->
  <section class="compare-section" id="problema">
    <div class="container">
      <div class="section-header">
        <p class="eyebrow">O problema que resolve</p>
        <h2>Publicar um post não deveria exigir cinco abas abertas</h2>
      </div>

      <div class="compare-grid">
        <div class="compare-card compare-card--bad" id="card-without">
          <p class="compare-label">Sem o plugin</p>
          <ul class="compare-list">
            <li class="compare-item">
              <span class="compare-icon compare-icon--x">×</span>
              <span>Escreve manualmente ou abre o ChatGPT numa aba separada</span>
            </li>
            <li class="compare-item">
              <span class="compare-icon compare-icon--x">×</span>
              <span>Copia e cola texto perdendo formatação e subtítulos H2</span>
            </li>
            <li class="compare-item">
              <span class="compare-icon compare-icon--x">×</span>
              <span>Busca imagem em banco gratuito, baixa, sobe na biblioteca</span>
            </li>
            <li class="compare-item">
              <span class="compare-icon compare-icon--x">×</span>
              <span>30 a 45 minutos por artigo publicado</span>
            </li>
          </ul>
        </div>

        <div class="compare-card compare-card--good" id="card-with">
          <p class="compare-label compare-label--good">Com Post Fácil I.A.</p>
          <ul class="compare-list">
            <li class="compare-item">
              <span class="compare-icon compare-icon--ok">✓</span>
              <span>Você digita o tema direto no painel lateral do WordPress</span>
            </li>
            <li class="compare-item">
              <span class="compare-icon compare-icon--ok">✓</span>
              <span>Título, subtítulos H2/H3 e parágrafos inseridos com um clique</span>
            </li>
            <li class="compare-item">
              <span class="compare-icon compare-icon--ok">✓</span>
              <span>Imagem de capa gerada e salva direto como imagem destacada</span>
            </li>
            <li class="compare-item">
              <span class="compare-icon compare-icon--ok">✓</span>
              <span>Artigo pronto para publicar em menos de 2 minutos</span>
            </li>
          </ul>
        </div>
      </div>
    </div>
  </section>

  <!-- COMO FUNCIONA — Simulação real do editor + metabox -->
  <section class="how-section" id="como-funciona">
    <div class="container">
      <div class="section-header">
        <p class="eyebrow">Como funciona</p>
        <h2>Direto dentro do seu editor do WordPress</h2>
        <p class="section-sub">Veja o plugin gerando título, texto e capa em tempo real.</p>
      </div>

      <div class="wp-sim">
        <div class="wp-topbar">
          <div class="wp-dots"><span></span><span></span><span></span></div>
          <span class="wp-topbar-title">seublog.com.br/wp-admin/post-new.php</span>
          <span class="wp-topbar-badge">Gutenberg · WP 6.7</span>
        </div>

        <div class="wp-workspace">
          <div class="wp-editor">
            <div class="wp-editor-inner">
              <div class="ed-featured" id="ed-featured" style="display:none">
                <div class="ed-featured-inner" id="ed-featured-inner"></div>
                <span class="ed-featured-badge">Imagem destacada ✓</span>
              </div>

              <div class="ed-title-wrap">
                <span class="ed-title-placeholder" id="ed-title-ph">Adicionar título</span>
                <span class="ed-title" id="ed-title"></span>
              </div>

              <div class="ed-content" id="ed-content">
                <div class="ed-block" id="ed-block-intro" style="display:none">
                  <div class="ed-h2" id="ed-h2-intro"></div>
                  <div class="ed-p"  id="ed-p-intro"></div>
                </div>
                <div class="ed-block" id="ed-block-sec1" style="display:none">
                  <div class="ed-h2" id="ed-h2-sec1"></div>
                  <div class="ed-p"  id="ed-p-sec1"></div>
                </div>
                <div class="ed-block" id="ed-block-sec2" style="display:none">
                  <div class="ed-h2" id="ed-h2-sec2"></div>
                  <div class="ed-p"  id="ed-p-sec2"></div>
                </div>
              </div>

              <div class="ed-status" id="ed-status"></div>
            </div>
          </div>

          <div class="wp-sidebar">
            <div class="mb-header">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 0C12 6.627 6.627 12 0 12C6.627 12 12 17.373 12 24C12 17.373 17.373 12 24 12C17.373 12 12 6.627 12 0Z"/></svg>
              <span>Post Fácil I.A.</span>
            </div>

            <div class="mb-body">
              <div class="mb-field">
                <div class="mb-label">Tema do artigo</div>
                <div class="mb-input">
                  <span class="mb-input-text" id="mb-topic"></span><span class="mb-cursor">|</span>
                </div>
              </div>

              <div class="mb-row">
                <div class="mb-pill">
                  <span class="mb-pill-k">Provedor</span>
                  <span id="mb-provider">OpenAI</span>
                </div>
                <div class="mb-pill">
                  <span class="mb-pill-k">Estilo</span>
                  <span>Informativo</span>
                </div>
              </div>

              <button class="mb-btn" id="mb-btn-text">Gerar Texto</button>
              <div class="mb-output" id="mb-output">
                <div class="mb-output-lines" id="mb-lines"></div>
              </div>

              <button class="mb-btn mb-btn--img" id="mb-btn-img" style="display:none">Gerar Capa</button>
              <div class="mb-img-preview" id="mb-img-preview" style="display:none">
                <div class="mb-img-inner" id="mb-img-inner"></div>
                <span class="mb-img-caption">Salva na Biblioteca de Mídia</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- FUNCIONALIDADES — bento grid assimétrico -->
  <section class="features-section" id="funcionalidades">
    <div class="container">
      <div class="section-header">
        <p class="eyebrow">O que inclui</p>
        <h2>Tudo que você precisa para publicar com velocidade</h2>
      </div>

      <div class="bento">
        <div class="bento-card bento-card--wide">
          <div class="bento-num">01</div>
          <h3>Cinco provedores de texto no mesmo lugar</h3>
          <p>OpenAI, Gemini, Claude, DeepSeek ou Cloudflare Workers AI. Troque o modelo a qualquer hora nas configurações. Suas chaves ficam criptografadas com AES-256 no banco de dados.</p>
          <div class="bento-tags">
            <span>GPT-6 / 5 / 4.1</span><span>Gemini 3.8</span><span>Claude 5.5</span><span>DeepSeek V4</span><span>Llama 3.3</span>
          </div>
        </div>

        <div class="bento-card">
          <div class="bento-num">02</div>
          <h3>Estilos jornalísticos</h3>
          <p>Informativo, Investigativo, Editorial, Entrevista, Crônica ou Tabloide. Escolha o tom com um clique antes de gerar.</p>
        </div>

        <div class="bento-card">
          <div class="bento-num">03</div>
          <h3>Leitura de referências</h3>
          <p>Cole links de notícias ou fontes e o plugin extrai o conteúdo antes de escrever — sem precisar copiar texto manualmente.</p>
        </div>

        <div class="bento-card bento-card--wide">
          <div class="bento-num">04</div>
          <h3>Imagens geradas e salvas automaticamente</h3>
          <p>Gere imagem destacada ou imagens no meio do texto com Pollinations (grátis, sem chave), GPT Image 2 / DALL-E 3, Gemini Image, Hugging Face FLUX, Poe ou APIFrame.</p>
          <div class="bento-img-strip">
            <span>Imagem destacada com 1 clique</span>
            <span>·</span>
            <span>Otimizada para web</span>
            <span>·</span>
            <span>Alt text automático</span>
          </div>
        </div>

        <div class="bento-card">
          <div class="bento-num">05</div>
          <h3>Gutenberg + Clássico</h3>
          <p>Funciona em ambos os editores sem configuração. Botão flutuante opcional para quem prefere focar no texto.</p>
        </div>

        <div class="bento-card">
          <div class="bento-num">06</div>
          <h3>Gemini Search ativo</h3>
          <p>Ative a pesquisa em tempo real do Gemini para que o artigo gerado considere fatos e datas recentes.</p>
        </div>
      </div>

      <div class="proof-bar">
        <span>Custo 100% seu via API</span>
        <span class="proof-dot">·</span>
        <span>Zero markup por palavra</span>
        <span class="proof-dot">·</span>
        <span>Baixo custo por artigo com sua própria API</span>
        <span class="proof-dot">·</span>
        <span>PHP 8.1+ · WordPress 6.0+</span>
      </div>
    </div>
  </section>

  <!-- FAQ -->
  <section class="faq-section" id="faq">
    <div class="container faq-inner">
      <div class="faq-left">
        <p class="eyebrow">Dúvidas frequentes</p>
        <h2>Perguntas diretas, respostas honestas</h2>
        <p>Outras dúvidas? Escreva para <a href="mailto:contato@postfacilia.com.br">contato@postfacilia.com.br</a></p>
      </div>

      <div class="faq-list">
        <div class="faq-item" id="faq-1">
          <button class="faq-question" aria-expanded="false" aria-controls="fa1">
            Preciso pagar algo além da licença do plugin?
            <span class="faq-icon" aria-hidden="true">+</span>
          </button>
          <div class="faq-answer" id="fa1" hidden>
            <p>Sim. Você usa sua própria chave de API — paga direto ao provedor, sem markup. Também há opções gratuitas para testes e imagens, como cota gratuita no Gemini e geração de imagens via Pollinations AI sem chave.</p>
          </div>
        </div>

        <div class="faq-item" id="faq-2">
          <button class="faq-question" aria-expanded="false" aria-controls="fa2">
            Funciona com o Editor Clássico ou só Gutenberg?
            <span class="faq-icon" aria-hidden="true">+</span>
          </button>
          <div class="faq-answer" id="fa2" hidden>
            <p>Funciona nos dois sem nenhuma configuração adicional. O plugin detecta automaticamente qual editor está ativo naquela publicação.</p>
          </div>
        </div>

        <div class="faq-item" id="faq-3">
          <button class="faq-question" aria-expanded="false" aria-controls="fa3">
            Posso trocar o site em que a licença está ativa?
            <span class="faq-icon" aria-hidden="true">+</span>
          </button>
          <div class="faq-answer" id="fa3" hidden>
            <p>Sim. Cada licença é válida para um domínio por vez. Você pode liberar o domínio no painel de licenças a qualquer momento e ativar em outro site.</p>
          </div>
        </div>

        <div class="faq-item" id="faq-4">
          <button class="faq-question" aria-expanded="false" aria-controls="fa4">
            Como funciona após a compra?
            <span class="faq-icon" aria-hidden="true">+</span>
          </button>
          <div class="faq-answer" id="fa4" hidden>
            <p>Assim que o pagamento for confirmado, sua chave de licença, o download do plugin (.zip) e o tutorial de instalação aparecem imediatamente na tela. Basta subir o .zip no WordPress e colar a chave.</p>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- CTA FINAL — planos reais do banco e dados coerentes com ../checkout.php -->
  <section class="cta-section" id="cta-final">
    <div class="container cta-inner">

      <div class="cta-text">
        <h2 id="cta-plan-title"><?php echo wpaip_lp_h( $first_name ); ?>.<br><?php echo $first_days; ?> dias de acesso.</h2>
        <ul class="cta-includes" id="cta-plan-includes">
          <li>✓ Acesso a todos os provedores de texto e imagem</li>
          <li>✓ Uso em 1 site WordPress (trocável no painel)</li>
          <li>✓ Atualizações incluídas por <?php echo $first_days; ?> dias</li>
          <li>✓ Garantia incondicional de 7 dias</li>
        </ul>
      </div>

      <div class="cta-box">
        <?php if ( $plans_warning !== '' ) : ?>
          <div class="cta-form-error" role="alert"><?php echo wpaip_lp_h( $plans_warning ); ?></div>
        <?php else : ?>
          <!-- Planos carregados em tempo real do banco -->
          <p class="plan-label">1. Selecione o plano</p>

          <div class="plan-cards" role="group" aria-label="Planos disponíveis">
            <?php foreach ( $plans as $idx => $p ) :
                $pid         = (int) $p['id'];
                $pname       = (string) $p['name'];
                $pdays       = max( 1, (int) ( $p['duration_days'] ?? 30 ) );
                $pprice      = (float) $p['price'];
                $pprice_raw  = number_format( $pprice, 2, '.', '' );
                $pprice_br   = number_format( $pprice, 2, ',', '.' );
                $is_selected = ( $idx === 0 );

                $savings_pct = 0;
                if ( $idx > 0 && $base_daily_rate !== null && $base_daily_rate > 0 ) {
                    $plan_daily  = $pprice / $pdays;
                    $savings_pct = (int) round( ( 1 - ( $plan_daily / $base_daily_rate ) ) * 100 );
                }
            ?>
              <button type="button"
                class="plan-card <?php echo $is_selected ? 'plan-card--selected' : ''; ?>"
                id="plan-<?php echo $pid; ?>"
                data-plan-id="<?php echo $pid; ?>"
                data-plan-name="<?php echo wpaip_lp_h( $pname ); ?>"
                data-duration="<?php echo $pdays; ?>"
                data-price="<?php echo wpaip_lp_h( $pprice_raw ); ?>"
                data-price-br="<?php echo wpaip_lp_h( $pprice_br ); ?>"
                data-savings-pct="<?php echo $savings_pct; ?>"
                aria-pressed="<?php echo $is_selected ? 'true' : 'false'; ?>">
                <span class="plan-duration"><?php echo $pdays; ?> dias</span>
                <span class="plan-name"><strong><?php echo wpaip_lp_h( $pname ); ?></strong></span>
                <span class="plan-price">R$&nbsp;<strong><?php echo wpaip_lp_h( $pprice_br ); ?></strong></span>
              </button>
            <?php endforeach; ?>
          </div>

          <input type="hidden" id="selected-plan-id" value="<?php echo $first_plan_id; ?>" />

          <!-- Forma de pagamento escolhida já na landing -->
          <div class="lp-pay-box" id="lp-pay-box">
            <p class="plan-label" style="margin-bottom: 8px;">2. Forma de pagamento</p>
            <div class="lp-pay-options" role="group" aria-label="Forma de pagamento">
              <button type="button" class="lp-pay-btn" data-method="PIX" aria-pressed="false">
                ⚡ PIX <span>(por ciclo)</span>
              </button>
              <button type="button" class="lp-pay-btn" data-method="CREDIT_CARD" aria-pressed="false">
                💳 Cartão <span>(recorrente)</span>
              </button>
            </div>
            <p class="lp-pay-prompt" id="lp-pay-prompt" hidden>Escolha PIX ou Cartão acima para continuar.</p>
          </div>
          <input type="hidden" id="selected-payment-method" value="" />

          <form class="cta-form" id="cta-form" novalidate>
            <p class="plan-label" style="margin-bottom: 2px;">3. Seus dados</p>

            <div class="cta-field">
              <label for="f-name">Nome completo</label>
              <input type="text" id="f-name" name="name" placeholder="Seu nome completo" autocomplete="name" required />
            </div>

            <div class="cta-field">
              <label for="f-email">E-mail de recebimento da licença</label>
              <input type="email" id="f-email" name="email" placeholder="seu@email.com" autocomplete="email" required />
            </div>

            <div class="cta-field-row">
              <div class="cta-field">
                <label for="f-cpf">CPF ou CNPJ</label>
                <input type="text" id="f-cpf" name="cpfCnpj" placeholder="000.000.000-00" autocomplete="off" required />
              </div>
              <div class="cta-field">
                <label for="f-phone">Telefone / WhatsApp</label>
                <input type="tel" id="f-phone" name="phone" placeholder="(00) 90000-0000" autocomplete="tel" />
              </div>
            </div>

            <div id="cta-form-error" class="cta-form-error" hidden></div>

            <button type="submit" class="btn-primary btn-primary--large" id="cta-submit-btn">
              Continuar para pagamento · R$ <?php echo wpaip_lp_h( $first_price_br ); ?>
            </button>
          </form>
          <p class="cta-guarantee">Garantia de 7 dias · PIX ou Cartão · Pagamento seguro via Mercado Pago</p>
        <?php endif; ?>
      </div>

    </div>
  </section>

  <!-- FOOTER -->
  <footer class="footer">
    <div class="container footer-inner">
      <div class="brand-wrap">
        <span class="footer-logo">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 0C12 6.627 6.627 12 0 12C6.627 12 12 17.373 12 24C12 17.373 17.373 12 24 12C17.373 12 12 6.627 12 0Z"/></svg>
          Post Fácil I.A.
        </span>
        <a href="https://usetecnologias.com.br/" class="brand-sublink" target="_blank" rel="noopener">by Use Tecnologia</a>
      </div>
      <a href="https://usetecnologias.com.br/" target="_blank" rel="noopener" class="footer-use-badge" title="Use Tecnologias & Comunicação">
        <img src="assets/use-logo.png" alt="Use Tecnologias" />
      </a>
      <p>© 2026 · Plugin WordPress · Todos os direitos reservados</p>
      <nav class="footer-nav" aria-label="Links do rodapé">
        <a href="#faq">FAQ</a>
        <a href="#como-funciona">Como funciona</a>
        <a href="mailto:contato@postfacilia.com.br">Contato</a>
      </nav>
    </div>
  </footer>

  <script src="app.js?v=<?php echo wpaip_lp_h( $js_ver ); ?>"></script>
</body>
</html>
