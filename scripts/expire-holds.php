<?php
/**
 * Drade Consulting - expire-holds.php (CLI / cron).
 *
 * Closes lapsed, unpaid bookings so the day is released and the pending queue
 * does not pile up (Q6 step 10). Two sweeps, both paid-safe:
 *   1. confirmed bookings whose hold_expires_at is in the past (never paid)
 *      -> declined, hold cleared, audit `hold_expired`.
 *   2. new/reviewing requests older than booking_rules_stale_request_days
 *      (default 30) -> declined, audit `hold_expired`.
 *
 * Dry run by default: pass --apply to make changes. Print counts only; never
 * deletes. Guarded so a stray web hit does nothing.
 */

declare(strict_types=1);

// CLI only, unless a caller explicitly defines DRADE_CRON (cron includes it).
if (PHP_SAPI !== 'cli' && !defined('DRADE_CRON')) {
    if (!headers_sent()) {
        http_response_code(403);
    }
    exit;
}

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

$apply = in_array('--apply', $argv ?? [], true);
$dryRun = !$apply;

$pdo = drade_db();

// ---- Sweep 1: lapsed confirmed holds ---------------------------------------
$lapsedIds = [];
try {
    $lv = $pdo->query(
        "SELECT `id` FROM `bookings`
         WHERE `status` = 'confirmed'
           AND `hold_expires_at` IS NOT NULL
           AND `hold_expires_at` < NOW()
         ORDER BY `id` ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $lapsedIds = array_map('intval', $lv ?: []);
} catch (Throwable $e) {
    drade_log_error('expire-holds lapsed select failed: ' . $e->getMessage());
}

// ---- Sweep 2: stale unpaid requests ---------------------------------------
$staleDays = max(1, (int) drade_setting('booking_rules_stale_request_days', '30'));
$staleIds  = [];
try {
    $sv = $pdo->prepare(
        "SELECT `id` FROM `bookings`
         WHERE `status` IN ('new','reviewing')
           AND `created_at` < DATE_SUB(NOW(), INTERVAL :days DAY)
         ORDER BY `id` ASC"
    );
    // Bind :days as a real int so it is never interpolated into SQL.
    $sv->bindValue(':days', $staleDays, PDO::PARAM_INT);
    $sv->execute();
    $staleIds = array_map('intval', $sv->fetchAll(PDO::FETCH_COLUMN) ?: []);
} catch (Throwable $e) {
    drade_log_error('expire-holds stale select failed: ' . $e->getMessage());
}

$closeOut = static function (array $ids, string $detail, bool $clearHold) use ($pdo, $dryRun): int {
    $done = 0;
    $sql = $clearHold
        ? "UPDATE `bookings` SET `status` = 'declined', `hold_expires_at` = NULL WHERE `id` = :id"
        : "UPDATE `bookings` SET `status` = 'declined' WHERE `id` = :id";
    foreach ($ids as $id) {
        if ($dryRun) {
            $done++;
            continue;
        }
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            drade_audit('hold_expired', 'booking', $id, $detail);
            drade_log_activity($id, null, 'status_declined', $detail);
            $done++;
        } catch (Throwable $e) {
            drade_log_error('expire-holds update failed for #' . $id . ': ' . $e->getMessage());
        }
    }
    return $done;
};

$lapsedClosed = $closeOut($lapsedIds, 'auto-expired lapsed hold', true);
$staleClosed  = $closeOut($staleIds, 'auto-expired stale request (' . $staleDays . 'd)', false);

$mode = $dryRun ? 'DRY RUN (no changes)' : 'APPLIED';
echo 'expire-holds: ' . $mode . PHP_EOL;
echo 'lapsed confirmed holds: ' . $lapsedClosed . PHP_EOL;
echo 'stale requests (> ' . $staleDays . 'd): ' . $staleClosed . PHP_EOL;
echo 'total: ' . ($lapsedClosed + $staleClosed) . PHP_EOL;
