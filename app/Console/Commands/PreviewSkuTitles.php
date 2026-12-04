<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\MarketResearch\SkuTitleBuilder;
use Illuminate\Console\Command;

class PreviewSkuTitles extends Command
{
    protected $signature = 'market-research:sku-preview {sku?* : SKUs to decode} {--unmapped : List the SKUs that cannot be decoded}';

    protected $description = 'Show the eBay search title each SKU decodes to (reads only, no eBay calls)';

    public function handle(SkuTitleBuilder $builder): int
    {
        if ($skus = $this->argument('sku')) {
            foreach ($skus as $sku) {
                $this->line($sku . ' => ' . $this->describe($builder, $sku));
            }

            return self::SUCCESS;
        }

        $decoded = $unmapped = [];
        foreach (Product::where('delete_status', '0')->orderBy('sku')->pluck('sku') as $sku) {
            if ($builder->parse($sku)) {
                $decoded[] = $sku;
            } else {
                $unmapped[] = (string) $sku;
            }
        }

        $this->info(count($decoded) . ' SKUs decoded, ' . count($unmapped) . ' fall back to the name and tag search.');

        if ($this->option('unmapped')) {
            array_map(fn ($sku) => $this->line($sku), $unmapped);
        } else {
            foreach (collect($decoded)->shuffle()->take(15) as $sku) {
                $this->line($sku . ' => ' . $this->describe($builder, $sku));
            }
        }

        return self::SUCCESS;
    }

    private function describe(SkuTitleBuilder $builder, string $sku): string
    {
        $product = $builder->parse($sku);

        return $product ? $product->title() . ($product->pair ? ' (pair)' : '') : 'cannot be decoded';
    }
}
