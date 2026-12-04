<?php
/**
 * Drade Consulting - GET api/csrf.php
 *
 * Issues the per-session CSRF token to same-origin page script so static
 * pages (e.g. index.html) can attach it to state-changing fetch() POSTs.
 * Read-only: this endpoint never mutates state.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/helpers.php';

drade_require_method('GET');

drade_json([
    'ok'    => true,
    'token' => drade_csrf_token(),
]);
