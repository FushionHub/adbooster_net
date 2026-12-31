<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/ai_autopilot.php';

/**
 * Master prompt §5 classifier contract:
 *  - KILL only at/above the configured spend floor with CPA over target
 *    or zero conversions (the spec's exact kill rule).
 *  - SCALE only inside BOTH configured targets (null metric -> no action).
 *  - REWORK when underperforming below the kill floor.
 *  - HOLD for no data / unavailable (null) metrics — never act on them.
 */
final class AiAutopilotClassifyTest extends TestCase
{
    private function metrics(array $over): array
    {
        return array_merge([
            'has_data' => true, 'impressions' => 1000, 'clicks' => 50,
            'spend' => 100.0, 'conversions' => 2, 'revenue' => 300.0,
            'ctr' => 5.0, 'cpa' => 50.0, 'roas' => 3.0, 'frequency' => null,
        ], $over);
    }

    private function config(array $over): array
    {
        return array_merge([
            'target_cpa_usd' => 40.0, 'target_roas' => 2.0,
            'min_spend_before_kill_usd' => 80.0, 'max_daily_budget_usd' => 500.0,
            'max_scale_step_pct' => 25.0,
        ], $over);
    }

    public function testKillWhenSpendMeetsFloorAndCpaOverTarget(): void
    {
        $this->assertSame('KILL', AiAutopilot::classify($this->metrics([]), $this->config([])));
    }

    public function testKillWhenZeroConversionsAtFloorEvenWithNullCpa(): void
    {
        $m = $this->metrics(['conversions' => 0, 'cpa' => 100.0, 'roas' => null]);
        $this->assertSame('KILL', AiAutopilot::classify($m, $this->config([])));
    }

    public function testNoKillBelowSpendFloorBecomesRework(): void
    {
        $m = $this->metrics(['spend' => 79.0]);
        $this->assertSame('REWORK', AiAutopilot::classify($m, $this->config([])));
    }

    public function testScaleInsideBothTargets(): void
    {
        $m = $this->metrics(['cpa' => 10.0, 'roas' => 5.0, 'spend' => 20.0]);
        $this->assertSame('SCALE', AiAutopilot::classify($m, $this->config([])));
    }

    public function testScaleRequiresBothTargetsConfigured(): void
    {
        $m = $this->metrics(['cpa' => 10.0, 'roas' => 5.0, 'spend' => 20.0]);
        $this->assertSame('HOLD', AiAutopilot::classify($m, $this->config(['target_roas' => null])));
    }

    public function testNullRoasNeverScales(): void
    {
        $m = $this->metrics(['cpa' => 10.0, 'roas' => null, 'spend' => 20.0]);
        $this->assertNotSame('SCALE', AiAutopilot::classify($m, $this->config([])));
    }

    public function testNoDataIsAlwaysHold(): void
    {
        $m = $this->metrics(['has_data' => false]);
        $this->assertSame('HOLD', AiAutopilot::classify($m, $this->config([])));
    }

    public function testUnconfiguredKillFloorNeverKills(): void
    {
        $m = $this->metrics(['conversions' => 0, 'cpa' => 999.0]);
        $this->assertSame('REWORK', AiAutopilot::classify($m, $this->config(['min_spend_before_kill_usd' => null])));
    }
}
