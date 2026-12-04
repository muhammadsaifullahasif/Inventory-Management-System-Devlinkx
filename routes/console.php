<?php

use App\Jobs\ArchiveAuditLogsJob;
use App\Jobs\UpdateEbayOrderStatusJob;
use App\Models\AuditSetting;
use App\Models\BackupSetting;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
*/

// Logs + reports to Sentry on a non-zero exit code (a thrown exception inside
// the command is already reported separately via bootstrap/app.php).
$onScheduleFailure = function (string $task) {
    return function () use ($task) {
        Log::error("Scheduled task failed: {$task}");

        if (config('sentry.dsn')) {
            \Sentry\captureMessage("Scheduled task failed: {$task}");
        }
    };
};

// Check delivery status for shipped orders every 2 hours
Schedule::command('orders:check-delivery-status --limit=100')
    ->everyTwoHours()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/delivery-status.log'))
    ->onFailure($onScheduleFailure('orders:check-delivery-status'));

// Check product stock against reorder thresholds daily (avoids notification
// spam from checking on every unit sold)
Schedule::command('stock:check-low-levels')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/low-stock-check.log'))
    ->onFailure($onScheduleFailure('stock:check-low-levels'));

// Update eBay order statuses (cancel/refund/return) every 12 hours
Schedule::job(new UpdateEbayOrderStatusJob(90))
    ->twiceDaily(6, 18) // Run at 6 AM and 6 PM
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ebay-order-status.log'))
    ->onFailure($onScheduleFailure('UpdateEbayOrderStatusJob'));

// Refresh eBay tokens every 30 minutes (tokens expire after ~2 hours)
Schedule::command('tokens:refresh-ebay')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/token-refresh.log'))
    ->onFailure($onScheduleFailure('tokens:refresh-ebay'));

// Refresh shipping carrier tokens every 30 minutes
Schedule::command('tokens:refresh-shipping')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/token-refresh.log'))
    ->onFailure($onScheduleFailure('tokens:refresh-shipping'));

// Sync eBay orders every 15 minutes (backup for missed notifications)
// Fetches today's orders by default
Schedule::command('ebay:sync-orders')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ebay-order-sync.log'))
    ->onFailure($onScheduleFailure('ebay:sync-orders'));

// Sync eBay finance data (fees, shipping labels, ad charges) hourly, 7-day lookback
Schedule::command('ebay:sync-finances')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ebay-finance-sync.log'))
    ->onFailure($onScheduleFailure('ebay:sync-finances'));

// Messages inbox: pull new buyer messages from every connected store every 2 minutes.
// Each run only asks eBay for conversations changed since the last good run (see MessageSyncService).
Schedule::command('messages:sync')
    ->everyTwoMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/messages-sync.log'))
    ->onFailure($onScheduleFailure('messages:sync'));

// Messages retention: delete old resolved conversations (if a period is set in Settings > Messages)
// and clear stale raw platform payloads. Runs at night, after the audit archive.
Schedule::command('messages:prune')
    ->dailyAt('03:45')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/messages-prune.log'))
    ->onFailure($onScheduleFailure('messages:prune'));

// Market Research: refresh eBay competitor price comparisons hourly (rotates through catalog, oldest-compared first).
// Every matching listing gets a sold-count lookup, so config/market_research.php (sold_lookup.calls_per_hour)
// decides how many of these 8 are ranked each hour; the rest are deferred to a later run.
Schedule::command('price-comparison:run --limit=8')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/price-comparison.log'))
    ->onFailure($onScheduleFailure('price-comparison:run'));

// Market Research: drop price snapshots past the retention window (default 400 days)
Schedule::command('price-snapshots:prune')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/price-snapshots-prune.log'))
    ->onFailure($onScheduleFailure('price-snapshots:prune'));

// Market Research: compute and cache demand velocity / trend / score from the price snapshots
Schedule::command('market-metrics:compute')
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/market-metrics.log'))
    ->onFailure($onScheduleFailure('market-metrics:compute'));

// Market Research: raise alerts from stored data. Hourly, so a price drop is seen before the next
// comparison replaces it; does nothing until a rule is enabled in Settings > Market Research.
Schedule::command('market-alerts:check')
    ->hourlyAt(45)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/market-alerts.log'))
    ->onFailure($onScheduleFailure('market-alerts:check'));

// Backup Settings page (backup_settings table) toggles all three below.
$backupScheduleEnabled = fn () => BackupSetting::current()->schedule_enabled;

// Full DB + storage/app + storage/logs backup, daily at 2 AM (low-traffic hour)
Schedule::command('backup:run')
    ->dailyAt('02:00')
    ->when($backupScheduleEnabled)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/backup-run.log'))
    ->onFailure($onScheduleFailure('backup:run'))
    // Only prune once the zip actually has yesterday's logs safely in it.
    ->onSuccess(fn () => Artisan::call('logs:prune-backed-up'));

// Enforce retention (default 7 daily / 4 weekly / 3 monthly — configurable
// on the Backup Settings page, config/backup.php cleanup.default_strategy)
Schedule::command('backup:clean')
    ->weeklyOn(1, '03:00') // Monday 3 AM, after the backup:run cycle
    ->when($backupScheduleEnabled)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/backup-clean.log'))
    ->onFailure($onScheduleFailure('backup:clean'));

// Health check: fires BackupHasFailed / UnhealthyBackupWasFound events on
// stale or missing backups, handled at critical level in AppServiceProvider.
Schedule::command('backup:monitor')
    ->dailyAt('02:30')
    ->when($backupScheduleEnabled)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/backup-monitor.log'))
    ->onFailure($onScheduleFailure('backup:monitor'));

// Check uptime/SSL for monitored URLs (each monitor has its own interval;
// this ticks every minute and only checks the ones that are due)
Schedule::command('monitor:check-uptime')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/uptime-monitor.log'))
    ->onFailure($onScheduleFailure('monitor:check-uptime'));

// Broken link crawl — heavy (up to ~450 HTTP requests), so weekly off-hours only
Schedule::command('crawler:check-broken-links --limit=150')
    ->weeklyOn(0, '04:00')
    ->withoutOverlapping(1440)
    ->appendOutputTo(storage_path('logs/broken-link-crawl.log'))
    ->onFailure($onScheduleFailure('crawler:check-broken-links'));

// Prune Telescope entries older than 24h daily (unbounded growth otherwise)
Schedule::command('telescope:prune --hours=24')
    ->dailyAt('01:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/telescope-prune.log'))
    ->onFailure($onScheduleFailure('telescope:prune'));

Schedule::command('queue:release-stale')->everyFiveMinutes();

// Audit Log Settings page (audit_settings table) controls retention + toggle.
// Moves rows older than retention_days from audit_logs into
// audit_log_archives so the hot table stays small; archived rows remain
// fully queryable (see AuditLogController).
Schedule::job(new ArchiveAuditLogsJob())
    ->dailyAt('03:30')
    ->when(fn () => AuditSetting::current()->archive_enabled)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/audit-log-archive.log'))
    ->onFailure($onScheduleFailure('ArchiveAuditLogsJob'));

// Automatically runs the queue worker every minute cleanly via internal code routing
Schedule::command('queue:work database --queue=ebay-imports,inventory-sync,messages,default --stop-when-empty --max-time=50 --timeout=1800')
    ->everyFiveMinutes();
