<?php

namespace Tests\Unit\MarketResearch;

use App\Services\MarketResearch\ListingRelevanceFilter;
use App\Services\MarketResearch\SkuProduct;
use App\Services\MarketResearch\SkuTitleBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SkuSearchTest extends TestCase
{
    private function parse(string $sku): ?SkuProduct
    {
        return (new SkuTitleBuilder(require __DIR__ . '/../../../database/data/sku_mappings.php'))->parse($sku);
    }

    #[DataProvider('titles')]
    public function test_a_sku_becomes_a_search_title(string $sku, ?string $title): void
    {
        $this->assertSame($title, $this->parse($sku)?->title());
    }

    public static function titles(): array
    {
        return [
            'the PDF example' => ['AD-Q3-1923-L-FL', 'Audi Q3 2019-2023 Front Left Liner'],
            'hyphenated model' => ['FO-F-150-2123-HL-FL-14thG', 'Ford F-150 2021-2023 Front Left Head Lights'],
            'shared code, Chevrolet' => ['CH-CM-1624-F-FL', 'Chevrolet Camaro 2016-2024 Front Left Fender'],
            'shared code, Toyota' => ['TO-CM-1820-L-F', 'Toyota Camry 2018-2020 Front Liner'],
            'pair prefix' => ['PNI-RG-1420-DMT-F', 'Nissan Rogue 2014-2020 Front Door Molding Trim'],
            'pair Ford' => ['PF-EC-2023-FL-R', 'Ford Escape 2020-2023 Rear Flare'],
            'Porsche is not a pair' => ['PR-CY-1924-FL-FR-NP', 'Porsche Cayenne 2019-2024 Front Right Flare'],
            'brake kit' => ['FO-FS-1320-RBP-FR-KIT', 'Ford Fusion 2013-2020 Front Rear Brake Rotors and Pads'],
            'OEM stock code' => ['OEM-S-10', null],
            'part number' => ['NS-35-8166', null],
            'unknown part' => ['TE-M3-1725-B-UH', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('listings')]
    public function test_listings_for_another_product_are_rejected(string $sku, string $listing, bool $expected): void
    {
        $this->assertSame($expected, (new ListingRelevanceFilter())->matches($this->parse($sku), $listing));
    }

    public static function listings(): array
    {
        $liner = 'AD-Q3-1923-L-FL';

        return [
            'exact' => [$liner, 'Front Left Fender Liner For Audi Q3 2019-2023', true],
            'short years and driver side' => [$liner, 'Audi Q3 19-23 Driver Side Splash Shield', true],
            'wrong model' => [$liner, 'Front Left Fender Liner For Audi Q5 2019-2023', false],
            'wrong part' => [$liner, 'Audi Q3 2019-2023 Front Left Fender Flare', false],
            'wrong years' => [$liner, 'Audi Q3 2012-2017 Front Left Fender Liner', false],
            'wrong side' => [$liner, 'Audi Q3 2019-2023 Front Right Fender Liner', false],
            'wrong end' => [$liner, 'Audi Q3 2019-2023 Rear Left Liner', false],
            'a pair is not a single' => [$liner, 'Audi Q3 2019-2023 Front Liner Left & Right', false],
            'pair wanted' => ['PF-EC-2023-FL-R', 'Ford Escape 2020-2023 Rear Fender Flares Left & Right', true],
            'single when a pair is wanted' => ['PF-EC-2023-FL-R', 'Ford Escape 2020-2023 Rear Left Fender Flare', false],
            'fender is not a liner' => ['CH-CM-1624-F-FL', 'Camaro 2016-2024 Left Fender Liner', false],
            'CX-5 is not CX-50' => ['MD-CX5-2224-BP-F', 'Mazda CX-50 2022-2024 Front Brake Pads', false],
            'longer model name' => ['MB-OL-1420-G-F', 'Mitsubishi Outlander Sport 2014-2020 Front Grille', false],
        ];
    }
}
