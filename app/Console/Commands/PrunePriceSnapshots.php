<?php

namespace App\Console\Commands;

use App\Models\ProductPriceSnapshot;
use Illuminate\Console\Command;

/**
 * Keeps product_price_snapshots (Market Research history) from growing forever.
 * Only rows captured before the cutoff are removed; nothing else is touched.
 */
class PrunePriceSnapshots extends Command
{
    protected $signature = 'price-snapshots:prune
                            {--days= : Delete snapshots older than this many days (default: config market_research.snapshot_retention_days, 400)}
                            {--dry-run : Only report what would be removed}';

    protected $description = 'Delete old Market Research price snapshots';

    private const MIN_DAYS = 30;
    private const CHUNK = 5000;

    public function handle(): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : (int) config('market_research.snapshot_retention_days', 400);

        if ($days < self::MIN_DAYS) {
            $this->error('The retention period must be at least ' . self::MIN_DAYS . ' days.');
            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $query = fn () => ProductPriceSnapshot::query()->where('captured_at', '<', $cutoff);

        $count = $query()->count();

        if (!$this->option('dry-run')) {
            // Delete in batches so a large backlog does not hold one long lock.
            do {
                $deleted = $query()->limit(self::CHUNK)->delete();
            } while ($deleted === self::CHUNK);
        }

        $this->info('[' . now()->toDateTimeString() . '] ' . ($this->option('dry-run') ? 'Would delete' : 'Deleted')
            . " {$count} price snapshot(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
