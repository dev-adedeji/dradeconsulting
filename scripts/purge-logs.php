<?php
/**
 * Drade Consulting - purge-logs.php (CLI / cron).  Plan Step 5; findings Q5.
 *
 * Enforces the data-retention policy on operational tables. Dry run by
 * default: pass --apply to actually delete/archive. Counts only in the audit
 * row and output - never secrets, never raw PII.
 *
 * Policy (see C:\Temp\drade-admin-logic-findings.md Q5):
 *   admin_login_attempts  90 days  -> DELETE (by attempted_at)
 *   notifications         90 days  -> DELETE (by created_at)
 *   webhook_events        13 months -> DELETE (by received_at)
 *   admin_audit           24 months online -> archive to monthly CSV first,
 *                         then DELETE only rows that were archived. If the
 *                         private dir is unset/unwritable, SKIP (never lose
 *                         the audit trail).
 *   bookings              6 years from booking_date -> ANONYMISE only.
 *                         Never hard-delete (the money trail must survive;
 *                         booking_activity FK is ON DELETE RESTRICT anyway).
 *
 * Every run (dry or apply) writes a `retention_purge` admin_audit row with
 * the counts, so we can prove a dry-run happened too.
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

$apply  = in_array('--apply', $argv ?? [], true);
$dryRun = !$apply;

$pdo = drade_db();

// Batch size bounds each DELETE so we never hold a long table lock.
const DRADE_PURGE_BATCH = 500;
// Hard cap on batches per table so a runaway loop can never spin forever.
const DRADE_PURGE_MAX_BATCHES = 1000;

/**
 * Count rows older than a cutoff column, then (if applying) delete them in
 * batches. Returns [wouldDelete, deleted]. Wrapped by the caller in try/catch.
 *
 * @return array{would:int, done:int}
 */
$purgeTable = static function (
    PDO $db,
    string $table,
    string $timeCol,
    string $interval,
    bool $dryRun
): array {
    $countSql = 'SELECT COUNT(*) FROM `' . $table . '`'
        . ' WHERE `' . $timeCol . '` < DATE_SUB(NOW(), INTERVAL ' . $interval . ')';
    $would = (int) $db->query($countSql)->fetchColumn();

    if ($dryRun) {
        return ['would' => $would, 'done' => 0];
    }

    $deleted  = 0;
    $batches  = 0;
    $delSql   = 'DELETE FROM `' . $table . '`'
        . ' WHERE `' . $timeCol . '` < DATE_SUB(NOW(), INTERVAL ' . $interval . ')'
        . ' ORDER BY `' . $timeCol . '` ASC LIMIT ' . DRADE_PURGE_BATCH;

    while ($batches < DRADE_PURGE_MAX_BATCHES) {
        $n = $db->exec($delSql);
        $n = $n === false ? 0 : (int) $n;
        $deleted += $n;
        $batches++;
        if ($n < DRADE_PURGE_BATCH) {
            break;
        }
    }

    return ['would' => $would, 'done' => $deleted];
};

/**
 * Archive every admin_audit row older than the cutoff to monthly CSVs under
 * private_dir/audit-archive/audit-YYYY-MM.csv (append, UTF-8 BOM), then
 * delete ONLY the rows we successfully appended. Returns an int count deleted,
 * or null when the archive is unavailable (caller must skip deletion).
 */
$archiveAndPruneAudit = static function (PDO $db, ?string $privateDir, bool $dryRun): ?int {
    $countSql = 'SELECT COUNT(*) FROM `admin_audit`'
        . ' WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 24 MONTH)';

    if ($privateDir === null) {
        $files = false;
    } else {
        $files = rtrim($privateDir, '/\\') . '/audit-archive';
        if (!is_dir($files)) {
            $files = @mkdir($files, 0700, true) || is_dir($files) ? $files : false;
        }
    }

    if ($files === false || !is_writable($files)) {
        $pending = (int) $db->query($countSql)->fetchColumn();
        echo 'admin_audit: SKIPPED - private dir unset/unwritable; '
            . $pending . ' old row(s) kept (audit trail never deleted without archive)'
            . PHP_EOL;
        return null;
    }

    $rows = $db->query(
        'SELECT `id`, `staff_id`, `staff_email_snapshot`, `action`, `entity`,'
        . ' `entity_id`, `detail`, `ip`, `created_at` FROM `admin_audit`'
        . ' WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 24 MONTH)'
        . ' ORDER BY `created_at` ASC, `id` ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    $rows = is_array($rows) ? $rows : [];

    if ($dryRun) {
        return 0;
    }

    // Group by month of created_at, append each month atomically-ish.
    $byMonth = [];
    foreach ($rows as $row) {
        $month = substr((string) $row['created_at'], 0, 7); // YYYY-MM
        $byMonth[$month][] = $row;
    }

    $fmt = static function ($v): string {
        if ($v === null) {
            return '';
        }
        $s = (string) $v;
        // Neutralise spreadsheet formula injection in imported CSV.
        if ($s !== '' && strpbrk($s[0], '=+-@') !== false) {
            $s = "'" . $s;
        }
        return $s;
    };

    $archivedIds = [];
    foreach ($byMonth as $month => $monthRows) {
        if (!preg_match('/^\d{4}-\d{2}$/', (string) $month) || $month === '0000-00') {
            throw new RuntimeException('unexpected audit month: ' . $month);
        }
        $path    = $files . '/audit-' . $month . '.csv';
        $isNew   = !is_file($path) || filesize($path) === 0;
        $fh      = fopen($path, 'ab');
        if ($fh === false) {
            throw new RuntimeException('cannot open archive for append');
        }
        $monthIds = [];
        try {
            if ($isNew) {
                fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
                fwrite($fh, "id,created_at,staff_id,staff_email_snapshot,action,entity,entity_id,detail,ip\r\n");
            }
            foreach ($monthRows as $row) {
                $line = implode(',', [
                    (int) $row['id'],
                    $fmt($row['created_at']),
                    $fmt($row['staff_id']),
                    $fmt($row['staff_email_snapshot']),
                    $fmt($row['action']),
                    $fmt($row['entity']),
                    $fmt($row['entity_id']),
                    $fmt($row['detail']),
                    $fmt($row['ip']),
                ]);
                if (fwrite($fh, $line . "\r\n") === false) {
                    throw new RuntimeException('archive write failed');
                }
                $monthIds[] = (int) $row['id'];
            }
            fflush($fh);
        } catch (Throwable $e) {
            // Leave the rows in the DB; only rows fully written get deleted.
            fclose($fh);
            throw $e;
        }
        fclose($fh);
        $archivedIds = array_merge($archivedIds, $monthIds);
    }

    // Delete only ids we have safely archived, batched.
    $deleted = 0;
    foreach (array_chunk($archivedIds, DRADE_PURGE_BATCH) as $chunk) {
        $in   = implode(',', array_map('intval', $chunk));
        $stmt = $db->prepare('DELETE FROM `admin_audit` WHERE `id` IN (' . $in . ')');
        $stmt->execute();
        $deleted += $stmt->rowCount();
    }

    return $deleted;
};

// ---- Run each table independently; one failure never aborts the rest ------
$results = [
    'attempts'     => ['would' => 0, 'done' => 0],
    'notifications' => ['would' => 0, 'done' => 0],
    'webhooks'     => ['would' => 0, 'done' => 0],
    'audit'        => ['would' => 0, 'done' => 0],
    'bookings'     => ['would' => 0, 'done' => 0],
];
$auditSkipped = false;

try {
    $results['attempts'] = $purgeTable($pdo, 'admin_login_attempts', 'attempted_at', '90 DAY', $dryRun);
} catch (Throwable $e) {
    drade_log_error('purge-logs admin_login_attempts failed: ' . $e->getMessage());
}

try {
    $results['notifications'] = $purgeTable($pdo, 'notifications', 'created_at', '90 DAY', $dryRun);
} catch (Throwable $e) {
    drade_log_error('purge-logs notifications failed: ' . $e->getMessage());
}

try {
    $results['webhooks'] = $purgeTable($pdo, 'webhook_events', 'received_at', '13 MONTH', $dryRun);
} catch (Throwable $e) {
    drade_log_error('purge-logs webhook_events failed: ' . $e->getMessage());
}

try {
    // drade_private_dir() lives in auth.php; resolve the same way inline so
    // this CLI script does not need the session-aware admin auth module.
    $privDir = null;
    $config  = function_exists('drade_config') ? drade_config() : [];
    $rawDir  = is_array($config) ? (string) ($config['private_dir'] ?? '') : '';
    if ($rawDir === '' || strpos($rawDir, 'CHANGE_ME') !== false) {
        $privDir = null;
    } else {
        $rawDir = rtrim($rawDir, '/\\');
        $privDir = (is_dir($rawDir) && is_writable($rawDir)) ? $rawDir : null;
    }

    $oldAudit = (int) $pdo->query(
        'SELECT COUNT(*) FROM `admin_audit` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 24 MONTH)'
    )->fetchColumn();
    $deleted = $archiveAndPruneAudit($pdo, $privDir, $dryRun);
    if ($deleted === null) {
        $auditSkipped = true;
        // Counted as skipped, not a would-delete.
        $results['audit'] = ['would' => 0, 'done' => 0];
    } else {
        $results['audit'] = ['would' => $oldAudit, 'done' => $deleted];
    }
} catch (Throwable $e) {
    $auditSkipped = true;
    $results['audit'] = ['would' => 0, 'done' => 0];
    drade_log_error('purge-logs admin_audit archive/prune failed: ' . $e->getMessage());
}

// Bookings: anonymise PII on rows older than 6 years. NEVER delete.
try {
    $anonSql = 'UPDATE `bookings` SET'
        . " `customer_name` = '[anonymised]',"
        . " `customer_email` = 'anon@redacted.invalid',"
        . ' `customer_phone` = NULL,'
        . ' `notes` = NULL'
        . ' WHERE `booking_date` < DATE_SUB(CURDATE(), INTERVAL 6 YEAR)'
        . "   AND (`customer_name` <> '[anonymised]'"
        . '        OR `customer_email` <> \'anon@redacted.invalid\''
        . '        OR `customer_phone` IS NOT NULL'
        . '        OR `notes` IS NOT NULL)';

    $would = (int) $pdo->query(
        'SELECT COUNT(*) FROM `bookings`'
        . ' WHERE `booking_date` < DATE_SUB(CURDATE(), INTERVAL 6 YEAR)'
        . "   AND (`customer_name` <> '[anonymised]'"
        . '        OR `customer_email` <> \'anon@redacted.invalid\''
        . '        OR `customer_phone` IS NOT NULL'
        . '        OR `notes` IS NOT NULL)'
    )->fetchColumn();

    $done = 0;
    if (!$dryRun) {
        // Batched UPDATE ... LIMIT keeps locks short; repeat until stable.
        $batchSql = $anonSql . ' LIMIT ' . DRADE_PURGE_BATCH;
        for ($i = 0; $i < DRADE_PURGE_MAX_BATCHES; $i++) {
            $n = $pdo->exec($batchSql);
            $n = $n === false ? 0 : (int) $n;
            $done += $n;
            if ($n < DRADE_PURGE_BATCH) {
                break;
            }
        }
        // booking_activity has an ON DELETE RESTRICT FK, so rows cannot
        // cascade; we leave them intact (they are the audit timeline, not
        // customer PII). Nothing to anonymise there by default.
    }
    $results['bookings'] = ['would' => $would, 'done' => $done];
} catch (Throwable $e) {
    drade_log_error('purge-logs bookings anonymise failed: ' . $e->getMessage());
}

// ---- Audit every run (dry-run too), counts only ---------------------------
$detail = 'dry-run';
if ($apply) {
    $detail = 'applied: attempts=' . $results['attempts']['done']
        . ' notifications=' . $results['notifications']['done']
        . ' webhooks=' . $results['webhooks']['done']
        . ' audit=' . $results['audit']['done']
        . ' bookings_anonymised=' . $results['bookings']['done'];
}
try {
    drade_audit('retention_purge', 'system', null, $detail);
} catch (Throwable $e) {
    drade_log_error('purge-logs audit write failed: ' . $e->getMessage());
}

// ---- Summary table --------------------------------------------------------
$mode = $dryRun ? 'DRY RUN (no changes)' : 'APPLIED';
echo 'purge-logs: ' . $mode . PHP_EOL;
printf("%-24s %12s %12s\n", 'table', 'would/delete', 'deleted');
printf("%-24s %12d %12d\n", 'admin_login_attempts', $results['attempts']['would'], $results['attempts']['done']);
printf("%-24s %12d %12d\n", 'notifications', $results['notifications']['would'], $results['notifications']['done']);
printf("%-24s %12d %12d\n", 'webhook_events', $results['webhooks']['would'], $results['webhooks']['done']);
printf("%-24s %12d %12d\n", 'admin_audit', $results['audit']['would'], $results['audit']['done']);
printf("%-24s %12d %12d\n", 'bookings(anonymised)', $results['bookings']['would'], $results['bookings']['done']);
if ($auditSkipped) {
    echo 'NOTE: admin_audit left untouched (archive unavailable or failed).' . PHP_EOL;
}
echo 'bookings hard-deleted: 0 (never)' . PHP_EOL;
