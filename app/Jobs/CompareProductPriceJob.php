<?php

namespace App\Jobs;

use App\Exceptions\EbayApplicationAuthException;
use App\Exceptions\EbayRateLimitException;
use App\Models\Product;
use App\Services\Ebay\PriceComparisonService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CompareProductPriceJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 600; // up to 5 searches and 120 item lookups per product
    public $backoff = 60;
    public $uniqueFor = 3600; // one queued comparison per product; a backlog cannot record the same product twice

    private const API_COOLDOWN_MICROSECONDS = 250000; // 250ms — throttle eBay API calls

    public const RATE_LIMIT_PAUSE_KEY = 'ebay-browse-rate-limited';
    private const RATE_LIMIT_PAUSE_MINUTES = 15;

    public function __construct(private int $productId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->productId;
    }

    public function handle(PriceComparisonService $service): void
    {
        // Not marked as compared, so the product is picked up again by a later run.
        if (Cache::has(self::RATE_LIMIT_PAUSE_KEY)) {
            return;
        }

        $product = Product::find($this->productId);
        if (!$product) {
            return;
        }

        try {
            $count = $service->compareProduct($product);
            Log::channel('ebay-price-comparison')->info('Compared', [
                'product_id' => $this->productId,
                'sellers_found' => $count,
            ]);
        } catch (EbayApplicationAuthException $e) {
            // Credentials problem: retrying (or filling failed_jobs) can't help. Log once and drop the job.
            Log::channel('ebay-price-comparison')->warning('Skipped, eBay application auth unavailable', [
                'product_id' => $this->productId,
                'error' => $e->getMessage(),
            ]);
        } catch (EbayRateLimitException $e) {
            Cache::put(self::RATE_LIMIT_PAUSE_KEY, true, now()->addMinutes(self::RATE_LIMIT_PAUSE_MINUTES));
            Log::channel('ebay-price-comparison')->warning('eBay rate limit, comparisons paused', [
                'product_id' => $this->productId,
                'minutes' => self::RATE_LIMIT_PAUSE_MINUTES,
            ]);
        } finally {
            usleep(self::API_COOLDOWN_MICROSECONDS);
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::channel('ebay-price-comparison')->error('Job failed', [
            'product_id' => $this->productId,
            'error' => $e->getMessage(),
        ]);
    }
}
