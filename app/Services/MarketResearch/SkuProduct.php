<?php

namespace App\Services\MarketResearch;

/** What a SKU decodes to. See SkuTitleBuilder. */
final class SkuProduct
{
    public function __construct(
        public readonly string $brand,
        public readonly string $model,
        public readonly array $modelVariants,
        public readonly array $longerModels,
        public readonly int $yearFrom,
        public readonly int $yearTo,
        public readonly string $part,
        public readonly string $partCode,
        public readonly ?string $side,
        public readonly bool $pair,
    ) {
    }

    public function title(): string
    {
        return $this->join([$this->brand, $this->model, "{$this->yearFrom}-{$this->yearTo}", $this->side, $this->part]);
    }

    /**
     * eBay requires every word of a query to match, so these go from exact to broad.
     * ListingRelevanceFilter rejects whatever the broader ones bring in that is not this product.
     */
    public function searchQueries(): array
    {
        return array_values(array_unique([
            $this->title(),
            $this->join([$this->brand, $this->model, $this->side, $this->part]),
            $this->join([$this->brand, $this->model, $this->part]),
        ]));
    }

    private function join(array $words): string
    {
        return implode(' ', array_filter($words));
    }
}
