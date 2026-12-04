<?php

namespace App\Services\MarketResearch;

use Illuminate\Support\Facades\DB;

/**
 * Turns a SKU (BRAND-MODEL-YEARS-PART-SIDE) into the product it stands for, using the sku_mappings table.
 * Example: AD-Q3-1923-L-FL => "Audi Q3 2019-2023 Front Left Liner".
 *
 * Returns null for any SKU it cannot decode completely (OEM-..., NS-..., unknown codes): a half-decoded
 * title would search for the wrong product again.
 */
class SkuTitleBuilder
{
    private const BRAKE_PARTS = ['BP', 'R', 'RB', 'RBP'];

    /** Pair-prefix spellings that are not simply "P" + brand code. */
    private const PAIR_ALIASES = ['PF' => 'FO'];

    private ?array $mappings = null;

    /** @param ?array $mappings type => [[code, name, brand code]]; read from the database when omitted */
    public function __construct(?array $mappings = null)
    {
        if ($mappings !== null) {
            $this->mappings = $this->index($mappings);
        }
    }

    public function parse(?string $sku): ?SkuProduct
    {
        $segments = array_map('trim', explode('-', strtoupper(trim((string) $sku))));
        if (count($segments) < 4) {
            return null;
        }

        $mappings = $this->mappings();

        [$brandCode, $pair] = $this->brandCode(array_shift($segments), $mappings);
        if ($brandCode === null) {
            return null;
        }

        // Some model codes contain a hyphen themselves (F-150).
        $modelCode = array_shift($segments);
        if (isset($segments[0], $mappings['model'][$modelCode . '-' . $segments[0]])) {
            $modelCode .= '-' . array_shift($segments);
        }

        $model = $this->model($modelCode, $brandCode, $mappings);
        $years = $this->years((string) array_shift($segments));
        $partCode = (string) array_shift($segments);
        $part = $mappings['part'][$partCode][0]['name'] ?? null;

        if ($model === null || $years === null || $part === null) {
            return null;
        }

        // Anything after the side (KIT, LED, 14thG ...) is an internal variant and is not searched.
        $sideCode = (string) ($segments[0] ?? '');
        $side = $mappings['side'][$sideCode][0]['name'] ?? null;

        // For brake sets "FR" means front and rear, not front right.
        if ($sideCode === 'FR' && in_array($partCode, self::BRAKE_PARTS, true) && ($pair || in_array('KIT', $segments, true))) {
            $side = 'Front Rear';
        }

        $variants = array_map('trim', explode(',', $model));

        return new SkuProduct(
            brand: $mappings['brand'][$brandCode][0]['name'],
            model: $variants[0],
            modelVariants: $variants,
            longerModels: $this->longerModels($variants[0], $mappings),
            yearFrom: $years[0],
            yearTo: $years[1],
            part: $part,
            partCode: $partCode,
            side: $side,
            pair: $pair,
        );
    }

    /** @return array{0:?string, 1:bool} [brand code, is a pair] */
    private function brandCode(string $code, array $mappings): array
    {
        if (isset($mappings['brand'][$code])) {
            return [$code, false];
        }

        if (isset(self::PAIR_ALIASES[$code])) {
            return [self::PAIR_ALIASES[$code], true];
        }

        // A leading "P" marks a left + right pair (PNI = pair of Nissan parts).
        if (str_starts_with($code, 'P') && isset($mappings['brand'][substr($code, 1)])) {
            return [substr($code, 1), true];
        }

        return [null, false];
    }

    private function model(string $code, string $brandCode, array $mappings): ?string
    {
        foreach ($mappings['model'][$code] ?? [] as $row) {
            if ($row['brand_code'] === null || strtoupper($row['brand_code']) === $brandCode) {
                return $row['name'];
            }
        }

        return null;
    }

    /** "1923" => [2019, 2023] */
    private function years(string $code): ?array
    {
        if (!preg_match('/^(\d{2})(\d{2})$/', $code, $m) || $m[1] > $m[2]) {
            return null;
        }

        return [2000 + (int) $m[1], 2000 + (int) $m[2]];
    }

    /** Models whose name extends this one ("Outlander Sport" for "Outlander"): their listings must be rejected. */
    private function longerModels(string $model, array $mappings): array
    {
        $longer = [];
        foreach ($mappings['model'] as $rows) {
            foreach ($rows as $row) {
                if (stripos($row['name'], $model . ' ') === 0) {
                    $longer[] = $row['name'];
                }
            }
        }

        return $longer;
    }

    private function mappings(): array
    {
        if ($this->mappings === null) {
            $grouped = [];
            foreach (DB::table('sku_mappings')->orderBy('id')->get() as $row) {
                $grouped[$row->type][] = [$row->code, $row->name, $row->brand_code];
            }
            $this->mappings = $this->index($grouped);
        }

        return $this->mappings;
    }

    private function index(array $mappings): array
    {
        $indexed = ['brand' => [], 'model' => [], 'part' => [], 'side' => []];
        foreach ($mappings as $type => $rows) {
            foreach ($rows as $row) {
                $indexed[$type][strtoupper($row[0])][] = ['name' => $row[1], 'brand_code' => $row[2] ?? null];
            }
        }

        return $indexed;
    }
}
