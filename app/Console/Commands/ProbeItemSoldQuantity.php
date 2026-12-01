<?php

namespace App\Console\Commands;

use App\Services\Ebay\EbayBrowseClient;
use Illuminate\Console\Command;

/**
 * Read-only check: does eBay's single-item call return a sold count? Uses one Browse API call.
 * Take an item id from a competitor listing (for example the channel_item_id in product_price_snapshots).
 */
class ProbeItemSoldQuantity extends Command
{
    protected $signature = 'price-comparison:probe-item {item_id : eBay item id as stored, e.g. v1|1234567890|0}';

    protected $description = 'Fetch one eBay item and show whether it reports estimatedSoldQuantity (uses one API call)';

    public function handle(EbayBrowseClient $browse): int
    {
        $item = $browse->getItem($this->argument('item_id'));

        if ($item === null) {
            $this->error('eBay did not return the item (see the ebay-price-comparison log for the reason).');
            return self::FAILURE;
        }

        $availability = $item['estimatedAvailabilities'] ?? null;

        $this->line('Title: ' . ($item['title'] ?? '-'));
        $this->line('Seller: ' . ($item['seller']['username'] ?? '-'));
        $this->line('estimatedAvailabilities: ' . json_encode($availability));

        $sold = $availability[0]['estimatedSoldQuantity'] ?? null;
        if ($sold === null) {
            $this->warn('No estimatedSoldQuantity in the single-item response either.');
            return self::FAILURE;
        }

        $this->info("estimatedSoldQuantity = {$sold}");

        return self::SUCCESS;
    }
}
