<?php declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use AIEngine;

/**
 * AI provider abstraction (modules/ai_engine.php) — the honest-generation
 * contract: Groq + Gemini primaries, NVIDIA fallback, admin-configurable
 * model overrides, and NO heuristic output ever returned as AI text.
 */
final class AIEngineProvidersTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/ai_engine.php';
    }

    public function testGeminiIsARegisteredProvider(): void
    {
        // resolveKey must accept the provider and fail closed without config.
        $key = AIEngine::resolveKey('gemini');
        self::assertIsString($key);
    }

    public function testGeminiModelListIsDocumentedAndOrdered(): void
    {
        $models = AIEngine::modelList('gemini');
        self::assertNotEmpty($models);
        self::assertSame('gemini-2.5-flash', $models[0]);
        self::assertContains('gemini-2.0-flash', $models);
    }

    public function testProviderStatusCoversAllThreeProviders(): void
    {
        $status = AIEngine::getProviderStatus();
        foreach (['groq', 'gemini', 'nvidia'] as $provider) {
            self::assertArrayHasKey($provider, $status);
            self::assertArrayHasKey('configured', $status[$provider]);
            self::assertArrayHasKey('text_models', $status[$provider]);
        }
        // Every model list must be non-empty so a failure loop can advance.
        foreach ($status as $provider => $meta) {
            self::assertNotSame('', $meta['text_models'], "{$provider} exposes no models");
        }
    }

    public function testGenerationRefusesEmptyPrompt(): void
    {
        $res = AIEngine::generateText('', 999999999);
        self::assertFalse($res['success']);
    }

    public function testUnknownUserWithoutCreditsIsRefusedHonestly(): void
    {
        // A nonexistent user has zero credits — the atomic debit must refuse.
        $res = AIEngine::generateText('Write an ad', 999999999);
        self::assertFalse($res['success']);
        self::assertSame('Not enough AI credits.', $res['message']);
    }
}
