<?php

namespace Tests\Unit\MarketResearch;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Blade can compile a template that still produces invalid PHP (for example an unbalanced @if), which only
 * fails when the page is opened. This compiles each Market Research view and parses the PHP it generates.
 */
class ViewsCompileTest extends TestCase
{
    #[DataProvider('views')]
    public function test_the_compiled_view_is_valid_php(string $view): void
    {
        $php = Blade::compileString(file_get_contents(resource_path("views/{$view}.blade.php")));

        try {
            token_get_all($php, TOKEN_PARSE);
            $this->addToAssertionCount(1);
        } catch (\ParseError $e) {
            $this->fail("{$view} compiles to invalid PHP: {$e->getMessage()} (line {$e->getLine()})");
        }
    }

    public static function views(): array
    {
        return [
            'market research list' => ['market-research/index'],
            'market research detail' => ['market-research/show'],
            'market research settings' => ['settings/market-research'],
        ];
    }
}
