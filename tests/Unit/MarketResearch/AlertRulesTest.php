<?php

namespace Tests\Unit\MarketResearch;

use App\Services\MarketResearch\AlertRules;
use PHPUnit\Framework\TestCase;

class AlertRulesTest extends TestCase
{
    private AlertRules $rules;

    protected function setUp(): void
    {
        $this->rules = new AlertRules();
    }

    public function test_competitor_cheaper_fires_only_above_the_threshold(): void
    {
        $this->assertNull($this->rules->competitorCheaper(100.0, 95.0, 5), 'exactly on the threshold');
        $this->assertSame(5.01, $this->rules->competitorCheaper(100.0, 94.99, 5));
        $this->assertNull($this->rules->competitorCheaper(100.0, 120.0, 5), 'dearer competitor');
        $this->assertNull($this->rules->competitorCheaper(null, 10.0, 5));
        $this->assertNull($this->rules->competitorCheaper(100.0, null, 5));
        $this->assertNull($this->rules->competitorCheaper(0.0, 10.0, 5));
    }

    public function test_price_drop_fires_only_above_the_threshold(): void
    {
        $this->assertNull($this->rules->priceDrop(50.0, 45.0, 10));
        $this->assertSame(20.0, $this->rules->priceDrop(50.0, 40.0, 10));
        $this->assertNull($this->rules->priceDrop(40.0, 50.0, 10), 'a rise');
        $this->assertNull($this->rules->priceDrop(50.0, 0.0, 10), 'a zero price is missing data');
    }

    public function test_demand_drop_fires_only_above_the_threshold(): void
    {
        $this->assertNull($this->rules->demandDrop(70, 55, 15));
        $this->assertSame(16, $this->rules->demandDrop(70, 54, 15));
        $this->assertNull($this->rules->demandDrop(null, 10, 15));
        $this->assertNull($this->rules->demandDrop(70, null, 15));
    }

    public function test_low_margin_fires_only_below_the_minimum(): void
    {
        $this->assertFalse($this->rules->lowMargin(10.0, 10));
        $this->assertTrue($this->rules->lowMargin(9.99, 10));
        $this->assertTrue($this->rules->lowMargin(-5.0, 0));
        $this->assertFalse($this->rules->lowMargin(null, 10), 'cost unknown never fires');
    }
}
