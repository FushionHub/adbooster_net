<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/ai_autopilot.php';

/** Pure auto-post helpers: prompt shape + platform caption caps. */
final class AiAutopilotAutoPostPromptTest extends TestCase
{
    public function testPromptNamesPlatformAndHookWithoutVerbatimInstruction(): void
    {
        $p = AiAutopilot::buildAutoPostPrompt('Our shoes sold out in a day!', 'instagram');
        $this->assertStringContainsString('instagram', $p);
        $this->assertStringContainsString('not copying it verbatim', $p);
        $this->assertStringContainsString('Our shoes sold out in a day!', $p);
    }

    public function testPromptTruncatesLongHook(): void
    {
        $p = AiAutopilot::buildAutoPostPrompt(str_repeat('x', 2000), 'facebook');
        $this->assertLessThanOrEqual(900, mb_strlen($p));
    }

    public function testCaptionCaps(): void
    {
        $this->assertSame(280, mb_strlen(AiAutopilot::capAutoPostCaption(str_repeat('a', 500), 'twitter')));
        $this->assertSame(280, mb_strlen(AiAutopilot::capAutoPostCaption(str_repeat('a', 500), 'x')));
        $this->assertSame('short', AiAutopilot::capAutoPostCaption('  short  ', 'instagram'));
        $this->assertSame(2200, mb_strlen(AiAutopilot::capAutoPostCaption(str_repeat('b', 3000), 'instagram')));
    }
}
