<?php

namespace App\Services\MarketResearch;

/**
 * Decides from a listing's title whether it is the same product as a decoded SKU:
 * model, part, years, side and single/pair must not contradict it.
 */
class ListingRelevanceFilter
{
    /** Per part code: every pattern in "all" must match the title, no pattern in "none" may. */
    private const PARTS = [
        'AFB' => ['all' => ['air', 'filter|cleaner|intake'], 'none' => []],
        'DS' => ['all' => ['door', 'shells?|panels?'], 'none' => ['mou?lding', 'trim', 'handle']],
        'F' => ['all' => ['fenders?'], 'none' => ['liners?', 'flares?', 'fender (mou?lding|trim)s?', 'splash', 'brackets?']],
        'L' => ['all' => ['liners?|splash (shield|guard)'], 'none' => []],
        'BP' => ['all' => ['pads?'], 'none' => ['rotors?']],
        'R' => ['all' => ['rotors?'], 'none' => ['pads?']],
        'RB' => ['all' => ['rotors?', 'pads?'], 'none' => []],
        'RBP' => ['all' => ['rotors?', 'pads?'], 'none' => []],
        'BC' => ['all' => ['bumper', 'covers?'], 'none' => ['fog']],
        'CD' => ['all' => ['condensers?'], 'none' => []],
        'DMT' => ['all' => ['door', 'mou?ldings?|trims?'], 'none' => ['handle', 'shell']],
        'FL' => ['all' => ['flares?'], 'none' => []],
        'FC' => ['all' => ['fog', 'covers?|bezels?'], 'none' => []],
        'FGL' => ['all' => ['fog ?(light|lamp)s?'], 'none' => ['covers?', 'bezels?']],
        'FLC' => ['all' => ['fog', 'covers?|bezels?'], 'none' => []],
        'G' => ['all' => ['grill?e?'], 'none' => []],
        'HL' => ['all' => ['head ?(light|lamp)s?'], 'none' => ['bulbs?', 'covers?', 'brackets?']],
        'HDL' => ['all' => ['hood', 'latch(es)?'], 'none' => []],
        'HH' => ['all' => ['hood', 'hinges?'], 'none' => []],
        'K' => ['all' => [], 'none' => []],
        'MC' => ['all' => ['mirror', 'covers?|caps?'], 'none' => []],
        'MT' => ['all' => ['mou?ldings?|trims?'], 'none' => []],
        'PS' => ['all' => ['sensors?'], 'none' => []],
        'RS' => ['all' => ['radiator', 'supports?'], 'none' => []],
        'RF' => ['all' => ['reflectors?'], 'none' => []],
        'RM' => ['all' => ['rims?|wheels?'], 'none' => ['flares?', 'covers?', 'liners?']],
        'TL' => ['all' => ['tail ?(light|lamp)s?'], 'none' => ['bulbs?']],
        'TC' => ['all' => ['tow', 'covers?|caps?'], 'none' => []],
        'TRL' => ['all' => ['trunk', 'latch(es)?|locks?'], 'none' => []],
    ];

    /** Parts sold per axle or as a kit, where left/right and single/pair say nothing. */
    private const NO_PAIR_CHECK = ['BP', 'R', 'RB', 'RBP', 'K'];

    public function matches(SkuProduct $product, string $listingTitle): bool
    {
        // Lowercase words only, so "CR-V", "F150" and "Left&Right" compare predictably.
        $title = ' ' . trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($listingTitle))) . ' ';

        return $this->matchesModel($product, $title)
            && $this->matchesPart($product, $title)
            && $this->matchesYears($product, $listingTitle)
            && $this->matchesSide($product, $title);
    }

    private function matchesModel(SkuProduct $product, string $title): bool
    {
        foreach ($product->longerModels as $longer) {
            if ($this->has($title, $this->modelPattern($longer))) {
                return false;
            }
        }

        foreach ($product->modelVariants as $variant) {
            if ($this->has($title, $this->modelPattern($variant))) {
                return true;
            }
        }

        return false;
    }

    /** "CX-5" => matches "cx 5" and "cx5" but not "cx50". */
    private function modelPattern(string $model): string
    {
        preg_match_all('/[a-z]+|\d+/', strtolower($model), $chunks);

        return implode(' ?', $chunks[0]);
    }

    private function matchesPart(SkuProduct $product, string $title): bool
    {
        $rules = self::PARTS[$product->partCode] ?? ['all' => [], 'none' => []];

        foreach ($rules['all'] as $pattern) {
            if (!$this->has($title, $pattern)) {
                return false;
            }
        }
        foreach ($rules['none'] as $pattern) {
            if ($this->has($title, $pattern)) {
                return false;
            }
        }

        return true;
    }

    /** A title naming years must overlap ours; a title naming none is not rejected. */
    private function matchesYears(SkuProduct $product, string $title): bool
    {
        $ranges = [];
        // 2019-2023, 2019-23, 19-23 (any dash, or "to")
        $title = preg_replace_callback(
            '/(?<![\d.])((?:19|20)?\d{2})\s*(?:-|–|—|~|\bto\b)\s*((?:19|20)?\d{2})(?![\d.])/iu',
            function (array $m) use (&$ranges) {
                $from = $this->year($m[1]);
                $to = $this->year($m[2]);
                if ($from > $to) {
                    return $m[0];
                }
                $ranges[] = [$from, $to];

                return ' ';
            },
            $title
        );

        preg_match_all('/(?<![\d.\-])20[0-3]\d(?![\d.\-])/', (string) $title, $singles);
        foreach ($singles[0] as $year) {
            $ranges[] = [(int) $year, (int) $year];
        }

        foreach ($ranges as [$from, $to]) {
            if ($from <= $product->yearTo && $to >= $product->yearFrom) {
                return true;
            }
        }

        return $ranges === [];
    }

    private function year(string $digits): int
    {
        if (strlen($digits) === 4) {
            return (int) $digits;
        }

        return (int) $digits > 50 ? 1900 + (int) $digits : 2000 + (int) $digits;
    }

    private function matchesSide(SkuProduct $product, string $title): bool
    {
        $left = $this->has($title, 'left|lh|driver');
        $right = $this->has($title, 'right|rh|passenger');
        $front = $this->has($title, 'front');
        $rear = $this->has($title, 'rear|back');
        $side = (string) $product->side;

        $wantsFront = str_contains($side, 'Front');
        $wantsRear = str_contains($side, 'Rear') || str_contains($side, 'Back');

        if ($wantsFront && !$wantsRear && $rear && !$front) {
            return false;
        }
        if ($wantsRear && !$wantsFront && $front && !$rear) {
            return false;
        }

        if (in_array($product->partCode, self::NO_PAIR_CHECK, true)) {
            return true;
        }

        $isPair = ($left && $right) || $this->has($title, 'pair|set of 2|both sides|2 ?pcs?');

        if ($product->pair) {
            return $isPair;
        }

        // A single part: a pair is a different price. Only enforced when the SKU names one side.
        if (str_ends_with($side, 'Left')) {
            return !$isPair && !($right && !$left);
        }
        if (str_ends_with($side, 'Right')) {
            return !$isPair && !($left && !$right);
        }

        return true;
    }

    private function has(string $title, string $pattern): bool
    {
        return preg_match('/ (?:' . $pattern . ') /', $title) === 1;
    }
}
