<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SEO/AEO invariants: one robots group binding every named bot to the
 * same disallows (RFC 9309 most-specific-group rule), noindex on auth
 * and app/admin surfaces, single JSON-LD graph, one h1 on key pages,
 * honest sitemap lastmod sources, llms files without retired providers.
 */
final class SeoAeoTest extends TestCase
{
    private static function read(string $rel): string
    {
        return (string)file_get_contents(__DIR__ . '/../..' . $rel);
    }

    public function testRobotsSingleGroupBindsAllBots(): void
    {
        $robots = self::read('/robots.txt');
        $groups = preg_match_all('/^User-agent:/mi', $robots);
        // Every named bot appears before the single Allow block (one group).
        $this->assertStringContainsString('User-agent: Googlebot', $robots);
        $this->assertStringContainsString('User-agent: GPTBot', $robots);
        $this->assertStringContainsString('User-agent: ClaudeBot', $robots);
        $this->assertStringContainsString('Disallow: /installsql-now.php', $robots);
        $this->assertStringContainsString('Disallow: /oauth-callback', $robots);
        $this->assertStringNotContainsString('Sitemap: https://adsbooster.net/llms.txt', $robots);
        $this->assertGreaterThanOrEqual(10, $groups);
        $allowPos = strpos($robots, "\nAllow: /");
        $gptPos = strpos($robots, 'User-agent: GPTBot');
        $this->assertNotFalse($allowPos);
        $this->assertNotFalse($gptPos);
        $this->assertLessThan($allowPos, $gptPos, 'named bots must share the single group above Allow');
    }

    public function testNoindexOnAppAdminAndAuth(): void
    {
        $this->assertStringContainsString('content="noindex, follow"', self::read('/includes/app_header.php'));
        $this->assertStringContainsString('content="noindex, follow"', self::read('/admin/sidebar.php'));
        $this->assertStringContainsString("'login', 'register'", self::read('/includes/seo_meta.php'));
    }

    public function testSingleJsonLdGraphAndOneH1(): void
    {
        $header = self::read('/includes/header.php');
        $this->assertStringNotContainsString('AggregateOffer', $header);
        $this->assertSame(1, substr_count(self::read('/index.php'), '<h1'));
        $this->assertSame(1, substr_count(self::read('/register.php'), '<h1'));
        $this->assertSame(1, substr_count(self::read('/about.php'), '<h1'));
    }

    public function testSitemapHonestLastmodAndLlmsTruth(): void
    {
        $sitemap = self::read('/sitemap.php');
        $this->assertStringContainsString('filemtime', $sitemap);
        $this->assertStringNotContainsString('Bundle.social team', self::read('/llms.txt'));
        $this->assertStringContainsString('naira-denominated', self::read('/llms.txt'));
        $llmsFull = self::read('/llms-full.md');
        $this->assertStringNotContainsString('| POST | `/api/v1/campaigns.php?action=pause`', $llmsFull);
        $this->assertStringContainsString('openapi.json', $llmsFull);
    }
}
