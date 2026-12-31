<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/ai_autopilot.php';

/**
 * Pure boost-pass maths: engagement sums only present keys (null when
 * unavailable — never zero), top-decile threshold needs >= 3 samples.
 */
final class AiAutopilotBoostMathTest extends TestCase
{
    public function testEngagementSumsPresentKeys(): void
    {
        $this->assertSame(150.0, AiAutopilot::engagementOf(['likes' => 100, 'comments' => 30, 'shares' => 20, 'views' => 9999]));
        $this->assertSame(5.0, AiAutopilot::engagementOf(['likes' => 5]));
    }

    public function testEngagementNullWhenNoKeysPresent(): void
    {
        $this->assertNull(AiAutopilot::engagementOf(['views' => 1000, 'impressions' => 50]));
        $this->assertNull(AiAutopilot::engagementOf([]));
        $this->assertNull(AiAutopilot::engagementOf(['likes' => 'n/a']));
    }

    public function testTopDecileThreshold(): void
    {
        $this->assertNull(AiAutopilot::topDecileThreshold([10, 20]));
        $this->assertSame(30.0, AiAutopilot::topDecileThreshold([10, 20, 30]));
        $vals = [1, 2, 3, 4, 5, 6, 7, 8, 9, 100];
        // Nearest-rank 90th percentile: index ceil(0.9*10)-1 = 8 -> value 9.
        // The best-post selection then takes the max (>= threshold), i.e. 100.
        $this->assertSame(9.0, AiAutopilot::topDecileThreshold($vals));
        $this->assertSame(10.0, AiAutopilot::topDecileThreshold([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 9]));
    }
}
