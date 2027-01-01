<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/policy_scanner.php';

/**
 * Text-only preflight contract: clean copy passes, rule-breaking copy
 * refuses with messages, and refusalMessage is null for compliant scans.
 * (DB-backed rules may be absent in the unit env — scanTextOnly fails
 * open by design, so only structural assertions are made here plus the
 * pure refusal formatter.)
 */
final class PolicyPreflightTest extends TestCase
{
    public function testRefusalMessageFormatsIssues(): void
    {
        $scan = ['compliant' => false, 'score' => 40, 'issues' => [
            ['message' => 'First problem.'],
            ['message' => 'Second problem.'],
            ['message' => 'Third problem (trimmed).'],
        ]];
        $msg = PolicyScanner::refusalMessage($scan);
        $this->assertStringContainsString('First problem.', (string)$msg);
        $this->assertStringContainsString('Second problem.', (string)$msg);
        $this->assertStringNotContainsString('Third problem', (string)$msg);
        $this->assertStringContainsString('40/100', (string)$msg);
    }

    public function testCompliantScanHasNoRefusal(): void
    {
        $this->assertNull(PolicyScanner::refusalMessage(['compliant' => true, 'score' => 100, 'issues' => []]));
    }

    public function testTextOnlyScanShape(): void
    {
        $scan = PolicyScanner::scanTextOnly('A perfectly ordinary caption about our spring sale.', 'instagram');
        $this->assertArrayHasKey('compliant', $scan);
        $this->assertArrayHasKey('score', $scan);
        $this->assertIsInt($scan['score']);
    }

    public function testSourcePinsPreflightAtAllEntryPoints(): void
    {
        $engine = (string)file_get_contents(__DIR__ . '/../../modules/social_post_engine.php');
        $this->assertStringContainsString("PolicyScanner::scanTextOnly(\$caption, \$platform)", $engine);

        $createAd = (string)file_get_contents(__DIR__ . '/../../create-ad.php');
        $this->assertStringContainsString('scanTextOnly($scanText', $createAd);
        $this->assertStringContainsString('?post_id=', $createAd) ;
    }
}
