<?php
/**
 * Drade Consulting - configuration template.
 *
 * Copy this file to /home/vcrjuuhd/drade-config.php (OUTSIDE the webroot,
 * one level ABOVE public_html/) and replace every CHANGE_ME value with the
 * real secret. Then chmod 600 the real file.
 *
 *   cp inc/config.sample.php /home/vcrjuuhd/drade-config.php
 *   chmod 600 /home/vcrjuuhd/drade-config.php
 *
 * Never commit real secrets. This template contains placeholders only.
 *
 * @return array<string,mixed>
 */

declare(strict_types=1);

return [
    // --- Database (MySQL on cPanel) ---
    'db_host'    => 'CHANGE_ME',
    'db_name'    => 'CHANGE_ME',
    'db_user'    => 'CHANGE_ME',
    'db_pass'    => 'CHANGE_ME',
    'db_charset' => 'utf8mb4',

    // --- Application ---
    'app_base_url' => 'https://CHANGE_ME',

    // --- Paystack (server-side only) ---
    'paystack_secret_key'       => 'CHANGE_ME',
    'paystack_public_key'       => 'CHANGE_ME',
    'paystack_webhook_secret'   => 'CHANGE_ME',

    // --- SMTP mail ---
    'smtp_host'   => 'CHANGE_ME',
    'smtp_port'   => 'CHANGE_ME',
    'smtp_user'   => 'CHANGE_ME',
    'smtp_pass'   => 'CHANGE_ME',
    'smtp_secure' => 'CHANGE_ME',

    // --- Notification recipients ---
    'booking_email' => 'CHANGE_ME',
    'notify_email'  => 'CHANGE_ME',

    // --- WhatsApp ---
    'whatsapp_number'  => 'CHANGE_ME',
    'whatsapp_enabled' => 'CHANGE_ME',

    // --- Private storage (logs + rate-limit counters; OUTSIDE webroot) ---
    'private_dir' => 'CHANGE_ME',

    // --- Admin one-time setup safeguard ---
    'admin_setup_token' => 'CHANGE_ME',
];