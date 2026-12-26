<?php
/**
 * Drade Consulting - admin entry: login and one-time setup.
 *
 * Two mutually exclusive states:
 *   - An admin exists  -> show the login form (email + password + CSRF).
 *   - No admin exists  -> show the one-time setup form (guarded by the config
 *     admin_setup_token); self-disables once an admin exists.
 *
 * On success the user is redirected to dashboard.php (login) or shown the
 * setup confirmation and switched to the login form.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

drade_secure_session_start();

// Already signed in? Go straight to the dashboard.
if (drade_admin_user() !== null) {
    if (!headers_sent()) {
        header('Location: ' . rtrim(drade_base_url(), '/') . '/admin/dashboard.php');
    }
    exit;
}

$adminExists = drade_admin_exists();

$loginError  = '';
$setupError  = '';
$setupNotice = '';
$oldEmail    = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!drade_csrf_check()) {
        if ($adminExists) {
            $loginError = 'Your session expired. Please try again.';
        } else {
            $setupError = 'Your session expired. Please try again.';
        }
    } elseif ($adminExists) {
        // ---- Login ----------------------------------------------------------
        $email    = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
        $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
        $oldEmail = $email;

        if (drade_admin_login($email, $password)) {
            // System audit trail: record the successful staff login (fail-safe).
            drade_audit('login_success', 'staff', (int) ($_SESSION['admin_id'] ?? 0), '');
            if (!headers_sent()) {
                header('Location: ' . rtrim(drade_base_url(), '/') . '/admin/dashboard.php');
            }
            exit;
        }

        // System audit trail: failed attempt; never log the password or raw email.
        drade_audit('login_failure', 'staff', null, 'unknown email');

        // Generic error: never reveal whether email or password was wrong.
        $loginError = 'Invalid credentials.';
    } else {
        // ---- One-time setup -------------------------------------------------
        $email   = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
        $pass    = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
        $confirm = isset($_POST['password_confirm']) && is_string($_POST['password_confirm']) ? $_POST['password_confirm'] : '';
        $token   = isset($_POST['setup_token']) && is_string($_POST['setup_token']) ? trim($_POST['setup_token']) : '';
        $oldEmail = $email;

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $setupError = 'Please enter a valid email address.';
        } elseif (strlen($pass) < 8) {
            $setupError = 'Password must be at least 8 characters.';
        } elseif ($pass !== $confirm) {
            $setupError = 'Passwords do not match.';
        } elseif (drade_admin_setup($email, $pass, $token)) {
            $setupNotice = 'Admin created. Please log in.';
            $adminExists = drade_admin_exists();
            $oldEmail    = '';
        } else {
            $setupError = 'Setup failed. Check the setup token, or an admin may already exist.';
        }
    }
}

$csrfField = drade_csrf_field();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $adminExists ? 'Admin login' : 'Admin setup' ?> &middot; Drade Consulting</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<!-- Login card uses the same Sora headings + Manrope body as the admin shell -->
<link href="https://fonts.googleapis.com/css2?family=Sora:wght@500;600;700;800&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../assets/admin.css?v=13">
</head>
<body>
<header class="admin-header">
  <img src="../assets/images/drade-logo-neon-gold.png?v=2" alt="Drade Consulting">
  <span>ADMIN CONSOLE</span>
</header>

<main class="auth-main">
  <section class="auth-card">
    <div class="eyebrow"><?= $adminExists ? 'Staff access' : 'First-time setup' ?></div>
    <h1>Drade <em>Admin</em></h1>

    <?php if ($adminExists): ?>
      <p>Sign in to manage booking requests, availability and settings.</p>

      <?php if ($loginError !== ''): ?>
        <div class="notice error" role="alert"><?= drade_h($loginError) ?></div>
      <?php elseif ($setupNotice !== ''): ?>
        <div class="notice success" role="status"><?= drade_h($setupNotice) ?></div>
      <?php endif; ?>

      <form method="post" action="<?= drade_h(rtrim(drade_base_url(), '/') . '/admin/index.php') ?>" autocomplete="on">
        <?= $csrfField ?>
        <label>Email
          <input type="email" name="email" value="<?= drade_h($oldEmail) ?>" required autocomplete="username">
        </label>
        <label>Password
          <input type="password" name="password" required autocomplete="current-password">
        </label>
        <button class="btn" type="submit">Sign in</button>
      </form>
    <?php else: ?>
      <p>No administrator exists yet. Create the first admin account. This page disables itself as soon as an admin exists.</p>

      <?php if ($setupError !== ''): ?>
        <div class="notice error" role="alert"><?= drade_h($setupError) ?></div>
      <?php endif; ?>

      <form method="post" action="<?= drade_h(rtrim(drade_base_url(), '/') . '/admin/index.php') ?>" autocomplete="off">
        <?= $csrfField ?>
        <label>Email
          <input type="email" name="email" value="<?= drade_h($oldEmail) ?>" required autocomplete="username">
        </label>
        <label>Password (min 8 characters)
          <input type="password" name="password" required minlength="8" autocomplete="new-password">
        </label>
        <label>Confirm password
          <input type="password" name="password_confirm" required minlength="8" autocomplete="new-password">
        </label>
        <label>Setup token
          <input type="password" name="setup_token" required autocomplete="off">
        </label>
        <button class="btn" type="submit">Create admin</button>
      </form>
    <?php endif; ?>

    <div class="auth-note smallprint">
      <a href="../index.html">Return to the website</a>
    </div>
  </section>
</main>

<footer class="admin-foot">
  Drade Consulting &middot; Abuja, Nigeria
</footer>
</body>
</html>
