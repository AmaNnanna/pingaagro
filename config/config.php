<?php

require_once __DIR__ . '/../app/core/Env.php';
Env::load(__DIR__ . '/../.env');

// ── Environment ────────────────────────────────────────────
define('ENVIRONMENT', 'development');

// ── Error Display ──────────────────────────────────────────
if (ENVIRONMENT === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

$logDir = BASEPATH . 'logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}

ini_set('log_errors', 1);
ini_set('error_log', $logDir . '/error_log');

// ── Session Security ─────────────────────────────────────────
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => ENVIRONMENT === 'production',
    'httponly' => true,
    'samesite' => 'Strict',
]);

ini_set('session.use_strict_mode',  1);
ini_set('session.use_only_cookies', 1);

// ── URLs ───────────────────────────────────────────────────
define('URLROOT', 'http://pingaagro.test');
define('SITENAME', 'Pinga Agro Investment Limited');
define('RC_NUMBER',  'RC 1322122');
define('PHONE',    getenv('PHONE'));
define('EMAIL',    getenv('EMAIL'));
define('WHATSAPP', getenv('WHATSAPP'));
define('ADDRESS_1',  'Mile 2 Ahani, Oji River LGA, Enugu State');
define('ADDRESS_2',  'Akpugoeze-Ufuma Road, Ufuma, Anambra State');

// ── Database ───────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'pingaagro');

// ── Video ───────────────────────────────────────────────────
define('YOUTUBE_EMBED_URL', 'https://www.youtube.com/embed/Rufv0ew0u_w');

// ── Email ──────────────────────────────────────────────────
define('ADMIN_EMAIL', getenv('ADMIN_EMAIL') ?: 'info@pingaagro.com');
define('FROM_EMAIL',  getenv('FROM_EMAIL')  ?: 'noreply@pingaagro.com');
define('FROM_NAME',  'Pinga Agro Ltd');

// ── reCAPTCHA / Turnstile ───────────────────────────────────
define('TURNSTILE_SITEKEY', getenv('SITE_KEY') ?: '');
define('TURNSTILE_SECRET',  getenv('SECRET_KEY')  ?: '');

// ── Security Headers ────────────────────────────────────────
// These headers tell the browser how to behave when rendering your pages.
// They are sent with every response.

if (ENVIRONMENT === 'production') {

    // Prevent your site being embedded in iframes — blocks clickjacking
    header('X-Frame-Options: SAMEORIGIN');

    // Prevent browsers guessing content type — blocks MIME sniffing attacks
    header('X-Content-Type-Options: nosniff');

    // Control referrer information sent to other sites
    header('Referrer-Policy: strict-origin-when-cross-origin');

    // Force HTTPS for 1 year — browsers will refuse to load the site over HTTP
    // Only enable this when you are certain HTTPS is working correctly
    // header('Strict-Transport-Security: max-age=31536000; includeSubDomains');

    // Content Security Policy — tells the browser which sources are trusted
    // This is the most powerful XSS defence available
    header(
        "Content-Security-Policy: "
            . "default-src 'self'; "
            . "script-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://challenges.cloudflare.com; "
            . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://fonts.gstatic.com; "
            . "font-src 'self' https://fonts.gstatic.com; "
            . "img-src 'self' data:; "
            . "frame-src https://www.youtube.com https://player.vimeo.com https://challenges.cloudflare.com; "
            . "connect-src 'self';"
    );

    // Remove PHP version from headers
    header_remove('X-Powered-By');
}

// UPDATE posts SET created_at = '2026-10-05 09:00:00'
// WHERE slug = 'agribusiness-community-development-nigeria';