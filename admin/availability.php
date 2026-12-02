<?php
/**
 * Drade Consulting - admin availability blocks.
 *
 * Lists block-out records and lets staff add or remove them. A block with no
 * start/end times covers the whole day. All writes are POST + CSRF and follow
 * the redirect-after-post pattern with a flash notice.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

$admin = drade_require_admin();
$pdo   = drade_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!drade_csrf_check()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
        header('Location: availability.php');
        exit;
    }

    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';

    try {
        if ($action === 'add') {
            $venueId = isset($_POST['venue_id']) ? (int) $_POST['venue_id'] : 0;
            $date    = isset($_POST['date']) && is_string($_POST['date']) ? trim($_POST['date']) : '';
            $start   = isset($_POST['start']) && is_string($_POST['start']) ? trim($_POST['start']) : '';
            $end     = isset($_POST['end']) && is_string($_POST['end']) ? trim($_POST['end']) : '';
            $reason  = isset($_POST['reason']) && is_string($_POST['reason'])
                ? drade_sanitize_text($_POST['reason'], 160) : '';

            // Validate venue against the real list.
            $validVenue = false;
            foreach (drade_available_venues(false) as $venue) {
                if ((int) $venue['id'] === $venueId) {
                    $validVenue = true;
                    break;
                }
            }

            $errors = [];
            if (!$validVenue) {
                $errors[] = 'Choose a valid space.';
            }
            if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $errors[] = 'Choose a valid date.';
            }

            // Both empty => whole day. Otherwise both must be valid and ordered.
            $hasStart = ($start !== '');
            $hasEnd   = ($end !== '');
            if ($hasStart !== $hasEnd) {
                $errors[] = 'Provide both a start and end time, or leave both blank for a whole day.';
            }
            if ($hasStart && $hasEnd) {
                if (!drade_valid_time($start) || !drade_valid_time($end)) {
                    $errors[] = 'Times must use 24-hour HH:MM format.';
                } elseif (!drade_time_lt($start, $end)) {
                    $errors[] = 'The end time must be after the start time.';
                }
            }

            if ($errors !== []) {
                $_SESSION['flash_error'] = implode(' ', $errors);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO `availability_blocks`'
                    . ' (`venue_id`, `block_date`, `start_time`, `end_time`, `reason`, `created_by`)'
                    . ' VALUES (:venue_id, :block_date, :start_time, :end_time, :reason, :created_by)'
                );
                $stmt->execute([
                    ':venue_id'   => $venueId,
                    ':block_date' => $date,
                    ':start_time' => $hasStart ? $start : null,
                    ':end_time'   => $hasEnd ? $end : null,
                    ':reason'     => $reason !== '' ? $reason : null,
                    ':created_by' => (string) ($admin['email'] ?? ''),
                ]);
                $_SESSION['flash_success'] = 'Availability block added.';
            }
        } elseif ($action === 'delete') {
            $blockId = isset($_POST['block_id']) ? (int) $_POST['block_id'] : 0;
            if ($blockId > 0) {
                $stmt = $pdo->prepare('DELETE FROM `availability_blocks` WHERE `id` = :id');
                $stmt->execute([':id' => $blockId]);
                $_SESSION['flash_success'] = 'Availability block removed.';
            } else {
                $_SESSION['flash_error'] = 'Invalid block.';
            }
        }
    } catch (Throwable $e) {
        drade_log_error('availability action failed: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'That action could not be completed. Please try again.';
    }

    header('Location: availability.php');
    exit;
}

// ---- GET: load blocks + render ---------------------------------------------
$flashSuccess = isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success']) ? $_SESSION['flash_success'] : '';
$flashError   = isset($_SESSION['flash_error']) && is_string($_SESSION['flash_error']) ? $_SESSION['flash_error'] : '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$blocks = [];
try {
    $stmt = $pdo->query(
        'SELECT bl.`id`, bl.`block_date`, bl.`start_time`, bl.`end_time`, bl.`reason`,'
        . ' bl.`created_by`, bl.`created_at`, v.`name` AS venue_name'
        . ' FROM `availability_blocks` bl'
        . ' INNER JOIN `venues` v ON v.`id` = bl.`venue_id`'
        . ' ORDER BY bl.`block_date` ASC, bl.`id` DESC'
    );
    $blocks = $stmt->fetchAll();
} catch (Throwable $e) {
    drade_log_error('availability list failed: ' . $e->getMessage());
}

$venues = [];
try {
    $venues = drade_available_venues(false);
} catch (Throwable $e) {
    drade_log_error('availability venues failed: ' . $e->getMessage());
}

$adminTitle  = 'Availability';
$adminActive = 'availability';
require __DIR__ . '/partials/header.php';
?>

<?php if ($flashSuccess !== ''): ?>
  <div class="notice success" role="status"><?= drade_h($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
<?php endif; ?>

<div class="record-detail">
  <details open>
  <summary style="cursor:default">Block out a slot</summary>
  <!-- Two-column block form -->
  <form method="post" action="availability.php" class="record-block-form">
    <?= drade_csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <label>Space
      <select name="venue_id" required>
        <option value="">Choose a space</option>
        <?php foreach ($venues as $venue): ?>
          <option value="<?= drade_h((string) (int) $venue['id']) ?>"><?= drade_h((string) $venue['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Date
      <input type="date" name="date" required>
    </label>
    <label>Start (optional)
      <input type="time" name="start">
    </label>
    <label>End (optional)
      <input type="time" name="end">
    </label>
    <label class="full">Reason
      <input type="text" name="reason" maxlength="160" placeholder="e.g. Private event">
    </label>
    <button class="btn" type="submit">Add block</button>
  </form>
  <p class="smallprint">Leave both times blank to block the whole day.</p>
  </details>
</div>

<?php if ($blocks === []): ?>
  <!-- Clearer empty state with a hint -->
  <div class="empty">
    <i aria-hidden="true">&#9671;</i>
    <strong>No availability blocks yet.</strong>
    <span>Blocked dates appear here as soon as you add one above.</span>
  </div>
<?php else: ?>
  <div class="records">
    <?php foreach ($blocks as $block): ?>
      <?php
        $start = (string) ($block['start_time'] ?? '');
        $end   = (string) ($block['end_time'] ?? '');
        $label = ($start === '' || $end === '') ? 'Whole day' : (substr($start, 0, 5) . ' – ' . substr($end, 0, 5));
      ?>
      <div class="record">
        <div class="record-heading">
          <div>
            <div class="reference"><?= drade_h((string) ($block['block_date'] ?? '')) ?></div>
            <h2><?= drade_h((string) ($block['venue_name'] ?? '')) ?></h2>
          </div>
          <span class="status-pill status-declined">BLOCKED</span>
        </div>
        <div class="record-info">
          <div><b>Time</b><?= drade_h($label) ?></div>
          <div><b>Reason</b><?= drade_h((string) ($block['reason'] ?? '—')) ?></div>
          <div><b>Created by</b><?= drade_h((string) ($block['created_by'] ?? '—')) ?></div>
        </div>
        <form method="post" action="availability.php" data-confirm="Remove this availability block?" style="margin-top:16px">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="block_id" value="<?= drade_h((string) (int) $block['id']) ?>">
          <button class="btn btn-outline" type="submit">Remove block</button>
        </form>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
