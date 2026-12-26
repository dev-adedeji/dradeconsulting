<?php
/**
 * Drade Consulting - Paystack gateway adapter (server-side only).
 *
 * TEST MODE: until real keys are provisioned by the owner, paystack_*_key
 * values in drade-config.php are Paystack TEST keys (sk_test_.../pk_test_...).
 * Test and live share this exact code path; only the key value differs, so no
 * code change is required to go live. Secrets are read from drade_config()
 * (outside the webroot) and are NEVER echoed, logged, or returned to a client.
 *
 * Upstream API reference: https://paystack.com/docs/api/transaction/
 */

declare(strict_types=1);

/**
 * Resolve a Paystack secret from the config array. drade_config() returns the
 * whole config array (no keyed accessor), so we index into it here.
 */
function drade_paystack_config(string $key, string $default = ''): string
{
    $config = drade_config();
    $value  = (is_array($config) && array_key_exists($key, $config)) ? $config[$key] : $default;
    return is_string($value) ? $value : $default;
}

/**
 * Resolve the Paystack secret key (test or live, decided purely by the value).
 */
function drade_paystack_secret_key(): string
{
    return drade_paystack_config('paystack_secret_key', '');
}

/**
 * Resolve the webhook signing secret, falling back to the secret key.
 * Paystack signs webhooks with the account secret key by default.
 */
function drade_paystack_webhook_secret(): string
{
    $secret = drade_paystack_config('paystack_webhook_secret', '');
    if ($secret === '' || $secret === 'CHANGE_ME') {
        $secret = drade_paystack_secret_key();
    }
    return $secret;
}

/**
 * Initialize a Paystack transaction for a booking.
 *
 * @param array<string,mixed> $booking A booking row (or at least reference,
 *                                      amount_kobo, currency, customer_email).
 * @return array<string,mixed> Decoded API response, or ['ok'=>false,'error'=>...] on failure.
 */
function drade_paystack_init(array $booking): array
{
    $pdo = drade_db();
    if ($pdo->inTransaction()) {
        return ['ok' => false, 'error' => 'Payment initialization is already in progress.'];
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT * FROM bookings WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => (int) ($booking['id'] ?? 0)]);
        $current = $stmt->fetch();
        if (!$current || $current['reference'] !== ($booking['reference'] ?? '')
            || $current['status'] !== 'confirmed') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This booking is not ready for payment.'];
        }
        if (!array_key_exists('gateway_checkout_url', $current)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Payment storage needs database migration 006.'];
        }
        $url = (string) ($current['gateway_checkout_url'] ?? '');
        if ($url !== '') {
            if ((int) $current['gateway_checkout_amount_kobo'] !== (int) $current['amount_kobo']) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'The checkout amount changed. Please contact the team.'];
            }
            $pdo->commit();
            return ['ok' => true, 'data' => ['authorization_url' => $url, 'reference' => $current['reference']]];
        }
        $result = drade_paystack_initialize_transaction($current);
        if (empty($result['ok']) || empty($result['data']['authorization_url'])) {
            $pdo->rollBack();
            return $result;
        }
        $url = (string) $result['data']['authorization_url'];
        if (parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== 'checkout.paystack.com') {
            throw new RuntimeException('Unexpected checkout URL.');
        }
        $save = $pdo->prepare('UPDATE bookings SET gateway_checkout_url = :url, gateway_checkout_amount_kobo = :amount WHERE id = :id');
        $save->execute([':url' => $url, ':amount' => (int) $current['amount_kobo'], ':id' => (int) $current['id']]);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        drade_log_error('Checkout initialization failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not prepare checkout. Please try again.'];
    }
}

function drade_paystack_initialize_transaction(array $booking): array
{
    $secret = drade_paystack_secret_key();
    if ($secret === '' || $secret === 'CHANGE_ME') {
        return ['ok' => false, 'error' => 'Payment gateway is not configured.'];
    }

    $email = (string) ($booking['customer_email'] ?? '');
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'A valid customer email is required to start payment.'];
    }

    $amount = (int) ($booking['amount_kobo'] ?? 0);
    if ($amount <= 0) {
        return ['ok' => false, 'error' => 'Booking amount is not set.'];
    }

    $reference = (string) ($booking['reference'] ?? '');
    if ($reference === '') {
        return ['ok' => false, 'error' => 'Booking reference is missing.'];
    }

    $currency  = (string) ($booking['currency'] ?? 'NGN');
    $callback  = rtrim(drade_base_url(), '/') . '/pay-return.php';

    // Amount is in the smallest currency unit (kobo for NGN), integer only.
    $payload = [
        'email'        => $email,
        'amount'       => $amount,
        'reference'    => $reference,
        'currency'     => $currency,
        'callback_url' => $callback,
    ];

    return drade_paystack_request(
        'POST',
        'https://api.paystack.co/transaction/initialize',
        $secret,
        $payload
    );
}

/**
 * Verify a transaction server-side by reference. Never trust the client redirect.
 *
 * @return array<string,mixed> Decoded API response, or ['ok'=>false,'error'=>...].
 */
function drade_paystack_verify(string $reference): array
{
    $secret = drade_paystack_secret_key();
    if ($secret === '' || $secret === 'CHANGE_ME') {
        return ['ok' => false, 'error' => 'Payment gateway is not configured.'];
    }

    $reference = trim($reference);
    if ($reference === '' || !preg_match('/^[A-Za-z0-9._-]{4,80}$/', $reference)) {
        return ['ok' => false, 'error' => 'Invalid reference.'];
    }

    $url = 'https://api.paystack.co/transaction/verify/' . rawurlencode($reference);
    return drade_paystack_request('GET', $url, $secret, null);
}

/**
 * Validate the x-paystack-signature header against an HMAC-SHA512 of the RAW body.
 *
 * Must be computed over the exact bytes received, before any JSON decoding.
 */
function drade_paystack_webhook_valid(string $rawBody, ?string $signature): bool
{
    if ($rawBody === '' || $signature === null || $signature === '') {
        return false;
    }

    $secret = drade_paystack_webhook_secret();
    if ($secret === '' || $secret === 'CHANGE_ME') {
        return false;
    }

    $expected = hash_hmac('sha512', $rawBody, $secret);
    return hash_equals($expected, strtolower(trim($signature)));
}

/**
 * Execute a Paystack API call via cURL and decode the JSON response.
 *
 * @param array<string,mixed>|null $payload Body for POST; null for GET.
 * @return array<string,mixed>
 */
function drade_paystack_request(string $method, string $url, string $secret, ?array $payload): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'Payment gateway is unavailable.'];
    }

    $ch = curl_init();
    if ($ch === false) {
        return ['ok' => false, 'error' => 'Payment gateway is unavailable.'];
    }

    $headers = [
        'Authorization: Bearer ' . $secret,
        'Accept: application/json',
        'Cache-Control: no-cache',
    ];

    $options = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => $headers,
    ];

    if (strtoupper($method) === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload ?? [], JSON_UNESCAPED_SLASHES);
        $headers[]                   = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
    }

    curl_setopt_array($ch, $options);

    $raw    = curl_exec($ch);
    $errno  = curl_errno($ch);
    $err    = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || !is_string($raw)) {
        // Log the transport failure privately; never surface it to the caller.
        drade_log_error('Paystack transport error (' . $errno . '): ' . $err);
        return ['ok' => false, 'error' => 'Payment gateway request failed.'];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        drade_log_error('Paystack returned non-JSON response (HTTP ' . $status . ').');
        return ['ok' => false, 'error' => 'Payment gateway returned an unexpected response.'];
    }

    // Paystack wraps everything in {status: bool, message: string, data: ...}.
    if ($status < 200 || $status >= 300 || empty($decoded['status'])) {
        $message = (string) ($decoded['message'] ?? 'Payment gateway rejected the request.');
        drade_log_error('Paystack error (HTTP ' . $status . '): ' . $message);
        return ['ok' => false, 'error' => $message, 'http_status' => $status];
    }

    $decoded['ok'] = true;
    return $decoded;
}
