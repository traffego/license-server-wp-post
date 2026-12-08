<?php
/**
 * Configurações globais do Servidor de Licenças (Modelo).
 * Copie este arquivo como config.php e configure suas credenciais.
 */

if ( count( get_included_files() ) === 1 ) {
    http_response_code( 403 );
    exit( 'Acesso negado.' );
}

// ── Banco de Dados MySQL ──────────────────────────────────────────────────────
define( 'DB_HOST', 'localhost' );
define( 'DB_NAME', 'wpaip_licensing' );
define( 'DB_USER', 'root' );
define( 'DB_PASS', '' );

// ── Segurança ────────────────────────────────────────────────────────────────
define( 'JWT_SECRET', 'substitua_por_uma_chave_secreta_e_segura_123456!' );

// Configuração do Painel Admin
define( 'ADMIN_USER', 'admin' );
define( 'ADMIN_PASS', 'admin123' );
