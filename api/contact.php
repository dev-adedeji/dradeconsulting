<?php
/**
 * Drade Consulting - POST api/contact.php
 *
 * Public contact form handler. CSRF-protected, honeypot-guarded, rate-limited.
 * Emails the message to booking_email with Reply-To set to the sender.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/mailer.php';
require_once __DIR__ . '/../inc/db.php';

require_once __DIR__ . '/../inc/rate-limit.php';

drade_require_method('POST');

// ---- CSRF -------------------------------------------------------------------
// Accept JSON body or classic form POST. drade_read_json_input() returns [] for
// non-JSON bodies (including form-encoded), so fall back to $_POST.
$input = drade_read_json_input();
if ($input === []) {
    $input = $_POST;
}

$csrf = '';
if (isset($input['csrf']) && is_string($input['csrf'])) {
    $csrf = $input['csrf'];
} elseif (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $csrf = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
}
if (!drade_csrf_check($csrf)) {
    drade_json(['ok' => false, 'error' => 'Your session expired. Please reload and try again.'], 419);
}

// ---- Honeypot ---------------------------------------------------------------
$honeypot = isset($input['website']) ? trim((string) $input['website']) : '';
if ($honeypot !== '') {
    drade_json(['ok' => true, 'message' => 'Thank you.']);
}

// ---- Rate limit -------------------------------------------------------------
drade_require_rate_limit('rate-contact', 5, 600);

// ---- Validation -------------------------------------------------------------
$name = drade_sanitize_text((string) ($input['name'] ?? ''), 100);
if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
    drade_json(['ok' => false, 'error' => 'Please enter your name.'], 422);
}

$email = trim((string) ($input['email'] ?? ''));
if ($email === '' || strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    drade_json(['ok' => false, 'error' => 'Please enter a valid email address.'], 422);
}

$topic = drade_sanitize_text((string) ($input['topic'] ?? ''), 120);
if ($topic === '') {
    $topic = 'General enquiry';
}

$message = drade_sanitize_text((string) ($input['message'] ?? ''), 3000);
$len = mb_strlen($message);
if ($len < 10 || $len > 3000) {
    drade_json(['ok' => false, 'error' => 'Please enter a message between 10 and 3000 characters.'], 422);
}

// ---- Send -------------------------------------------------------------------
$to = (string) drade_setting('booking_email', drade_setting('notify_email', ''));
if ($to === '') {
    drade_log_error('contact: no booking_email configured.');
    drade_json(['ok' => false, 'error' => 'We could not send your message right now. Please try again later.'], 503);
}

try {
    $rows  = [
        'Name'    => $name,
        'Email'   => $email,
        'Topic'   => $topic,
        'Message' => $message,
    ];
    $intro = 'New contact form submission from the website.';
    $html  = drade_email_template('Website contact message', $rows, $intro);
    $text  = drade_email_text('Website contact message', $rows, $intro);
    $sent  = drade_send_mail($to, 'Contact: ' . $topic . ' (' . $name . ')', $text, $email, $html);
} catch (Throwable $e) {
    drade_log_error('contact email failed: ' . $e->getMessage());
    drade_json(['ok' => false, 'error' => 'We could not send your message right now. Please try again later.'], 503);
}

if (empty($sent)) {
    drade_log_error('contact email returned falsy result.');
    drade_json(['ok' => false, 'error' => 'We could not send your message right now. Please try again later.'], 503);
}

drade_json(['ok' => true, 'message' => 'Thank you. We will get back to you shortly.']);
