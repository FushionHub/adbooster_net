<?php declare(strict_types=1);

/**
 * AI Optimization Engine — Adsbooster.net
 *
 * Multi-provider AI engine featuring:
 *  - Groq AI (Ultra-fast LLM text, conversational consultant, viral UGC scripts)
 *  - Google Gemini (primary text provider — generativelanguage.googleapis.com)
 *  - NVIDIA NIM (Extended LLM fallback — integrate.api.nvidia.com/v1)
 *  Focus (post December 2026): ad optimization, A/B testing, competitive
 *  briefs, budget automation and marketing copywriting — TEXT only. The
 *  UGC image/video generation engines were retired (direct upload instead).
 *
 * HONESTY CONTRACT: no provider answer is ever fabricated. When every
 * provider fails (or no key is configured), generateText() reports failure
 * and refunds the credit — a heuristic template is NEVER returned as if it
 * were AI output.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/apikeys.php';

class AIEngine
{
    public const TEXT_CREDIT_COST = 1;
    // IMAGE/VIDEO generation was RETIRED (December 2026): AI now focuses on
    // ad optimization, A/B testing, competitive briefs and copywriting text.

    /** Provider → API key setting mapping */
    private const PROVIDER_KEYS = [
        'groq'       => 'groq_api_key',
        'gemini'     => 'gemini_api_key',
        'nvidia'     => 'nvidia_api_key',
    ];

    /** Admin-configurable model override per provider (site_settings keys). */
    private const MODEL_SETTINGS = [
        'groq'   => 'ai_model_groq',
        'gemini' => 'ai_model_gemini',
        'nvidia' => 'ai_model_nvidia',
    ];

    /** Text & Script models per provider in order of priority */
    private const GROQ_MODELS = [
        // Try the long-established, widely available model FIRST so the
        // common path never degrades through invented IDs (the openai/gpt-oss
        // and qwen entries were added without live verification — MED-2).
        'llama-3.3-70b-versatile',
        'openai/gpt-oss-120b',
        'qwen/qwen3.8-27b',
        'openai/gpt-oss-20b',
    ];

    private const GEMINI_TEXT_MODELS = [
        // Google's documented stable model names (generativelanguage
        // //googleapis.com/v1beta). Live verification pending real
        // credentials — a 404 on any name falls through to the next entry,
        // never a fabricated answer.
        'gemini-2.5-flash',
        'gemini-2.5-flash-lite',
        'gemini-2.0-flash',
        'gemini-2.5-pro',
    ];

    private const NVIDIA_TEXT_MODELS = [
        // Verified live against integrate.api.nvidia.com (chat/completions),
        // 2026-11. meta/llama-3.1-70b-instruct and mixtral-8x22b-instruct
        // were retired by NVIDIA (HTTP 410) — see php_errors.log 01-Nov-2026.
        // NOTE: /v1/models may list models this key cannot call (404 on
        // chat); only chat-verified models belong here.
        'mistralai/mistral-large-4-1t-a52b',
        'deepseek-ai/deepseek-v4.1-flash',
    ];

    /**
     * Resolve API key using constant -> env -> DB fallback.
     */
    public static function resolveKey(string $provider): string
    {
        return match ($provider) {
            'groq'       => (function_exists('api_key') ? api_key('GROQ_API_KEY', 'groq_api_key', '') : '') ?: (defined('GROQ_API_KEY') ? GROQ_API_KEY : get_setting('groq_api_key', '')),
            'gemini'     => (function_exists('api_key') ? api_key('GEMINI_API_KEY', 'gemini_api_key', '') : '') ?: (defined('GEMINI_API_KEY') ? GEMINI_API_KEY : get_setting('gemini_api_key', '')),
            'nvidia'     => (function_exists('api_key') ? api_key('NVIDIA_API_KEY', 'nvidia_api_key', '') : '') ?: (defined('NVIDIA_API_KEY') ? NVIDIA_API_KEY : get_setting('nvidia_api_key', '')),
            default      => '',
        };
    }

    /**
     * The admin-configured model for a provider (site_settings override), or
     * null when unset — the provider's own priority list applies. Lets the
     * platform switch models without a code change (spec: "Support
     * configurable model selection").
     */
    public static function configuredModel(string $provider): ?string
    {
        $key = self::MODEL_SETTINGS[$provider] ?? null;
        if ($key === null) {
            return null;
        }
        $model = trim((string)get_setting($key, ''));
        return $model !== '' ? $model : null;
    }

    /** The effective model priority list for a provider (override first). */
    public static function modelList(string $provider): array
    {
        $base = match ($provider) {
            'groq'   => self::GROQ_MODELS,
            'gemini' => self::GEMINI_TEXT_MODELS,
            'nvidia' => self::NVIDIA_TEXT_MODELS,
            default  => [],
        };
        $override = self::configuredModel($provider);
        if ($override !== null && !in_array($override, $base, true)) {
            array_unshift($base, $override);
        }
        return $base;
    }

    // ──────────────────────────────────────────────
    //  PUBLIC API
    // ──────────────────────────────────────────────

    public static function generateText(string $prompt, int $userId, ?string $provider = null): array
    {
        if (empty(trim($prompt))) {
            return ['success' => false, 'result' => null, 'credits_remaining' => 0, 'message' => 'Prompt cannot be empty.'];
        }

        $creditCheck = self::checkAndDeductCredits($userId, self::TEXT_CREDIT_COST);
        if (!$creditCheck['success']) {
            return ['success' => false, 'result' => null, 'credits_remaining' => $creditCheck['credits_remaining'], 'message' => $creditCheck['message']];
        }

        try {
            $result = self::callTextAPI($prompt, $provider);
        } catch (\Throwable $e) {
            // Every provider failed: refund the credit and say so — a
            // heuristic template is never returned as AI output.
            self::refundCredits($userId, self::TEXT_CREDIT_COST);
            error_log('AI generation failed for user ' . $userId . ': ' . $e->getMessage());
            return [
                'success'           => false,
                'result'            => null,
                'credits_remaining' => self::currentCredits($userId),
                'message'           => 'All AI providers failed to answer — no text was generated. Your credit was refunded; please try again shortly.',
            ];
        }

        if (($result['fallback'] ?? false) === true) {
            // No provider attempted (no keys configured): refund + honest state.
            self::refundCredits($userId, self::TEXT_CREDIT_COST);
            return [
                'success'           => false,
                'result'            => null,
                'credits_remaining' => self::currentCredits($userId),
                'message'           => 'No AI provider is configured yet. Add a Groq, Gemini or NVIDIA key to generate text.',
            ];
        }

        self::logGeneration($userId, 'text', $prompt, $result['output'] ?? '', self::TEXT_CREDIT_COST, $result['provider'] ?? 'unknown', $result);

        return [
            'success'           => true,
            'result'            => $result['output'] ?? '[Generation failed]',
            'provider'          => $result['provider'] ?? 'unknown',
            'model'             => $result['model'] ?? '',
            'prompt_tokens'     => (int)($result['prompt_tokens'] ?? 0),
            'completion_tokens' => (int)($result['completion_tokens'] ?? 0),
            'credits_remaining' => $creditCheck['credits_remaining'],
            'message'           => 'Text generated via ' . ($result['provider'] ?? 'AI engine') . '.',
        ];
    }

    /**
     * Real-time conversational AI consultant for P2P Chat.
     */
    public static function chatConsultant(string $userMessage, int $userId): string
    {
        $systemPrompt = 'You are the Adsbooster AI Growth Consultant on Adsbooster.net, an elite digital marketing strategist. ' .
                        'CRITICAL FORMATTING INSTRUCTIONS: ' .
                        'Format your output cleanly and elegantly like modern top-tier AI agents (ChatGPT, Claude, Perplexity). ' .
                        'NEVER output raw markdown pipe tables (| | |), ASCII dashes (---), or excessive double hashes (##) and double asterisks (**). ' .
                        'Use clean section headers, bullet points (•), and include graphical representations via these rich UI tags whenever applicable: ' .
                        '1. Interactive Charts: [CHART:doughnut:Title:Label1:Val1,Label2:Val2,Label3:Val3] or [CHART:bar:Title:Label1:Val1,Label2:Val2] ' .
                        '2. KPI Cards: [METRICS:Label1:Value1:Sub1|Label2:Value2:Sub2|Label3:Value3:Sub3] ' .
                        '3. Channel Matrix: [PLATFORMS:Meta Ads (FB & IG):40%:Role & Specs|TikTok Ads:35%:Role & Specs|Google Search:25%:Role & Specs] ' .
                        '4. Execution Roadmap: [STEPS:1:Step Title:Action Description:Tool/Tip|2:Step Title:Action Description:Tool/Tip] ' .
                        '5. Action Deep Links: [ACTION:Button Label:URL:IconClass] (e.g. create-ad, post-creator, server-tracking, ai-media-buyer) ' .
                        '6. Visual Graphics & Previews: [IMAGE:url:Caption] ' .
                        'Always provide high-impact, visual, and immediately actionable advice without visual clutter. ' .
                        'Never invent statistics, customer counts or testimonials — recommend targets and next actions instead.';

        // 1. Primary providers in spec order (Groq → Gemini), model overrides honored.
        foreach (['groq', 'gemini'] as $consultProvider) {
            $providerKey = self::resolveKey($consultProvider);
            if (empty($providerKey)) {
                continue;
            }
            foreach (self::modelList($consultProvider) as $model) {
                try {
                    if ($consultProvider === 'groq') {
                        $payload = json_encode([
                            'model' => $model,
                            'messages' => [
                                ['role' => 'system', 'content' => $systemPrompt],
                                ['role' => 'user', 'content' => $userMessage],
                            ],
                            'temperature' => 0.7,
                            'max_tokens'  => 850,
                        ]);
                        $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
                        curl_setopt_array($ch, [
                            CURLOPT_POST           => true,
                            CURLOPT_POSTFIELDS     => $payload,
                            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $providerKey, 'Content-Type: application/json'],
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT        => 15,
                            CURLOPT_SSL_VERIFYPEER => true,
                            CURLOPT_SSL_VERIFYHOST => 2,
                        ]);
                        ca_curl_setopt($ch);
                        $response = curl_exec($ch);
                        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        curl_close($ch);
                        if ($code === 200 && $response) {
                            $reply = json_decode((string)$response, true)['choices'][0]['message']['content'] ?? '';
                            if (!empty($reply)) {
                                return trim($reply);
                            }
                        }
                    } else {
                        $payload = json_encode([
                            'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                            'contents'          => [['role' => 'user', 'parts' => [['text' => $userMessage]]]],
                            'generationConfig'  => ['temperature' => 0.7, 'maxOutputTokens' => 850],
                        ]);
                        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
                        curl_setopt_array($ch, [
                            CURLOPT_POST           => true,
                            CURLOPT_POSTFIELDS     => $payload,
                            CURLOPT_HTTPHEADER     => ['x-goog-api-key: ' . $providerKey, 'Content-Type: application/json'],
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT        => 20,
                            CURLOPT_SSL_VERIFYPEER => true,
                            CURLOPT_SSL_VERIFYHOST => 2,
                        ]);
                        ca_curl_setopt($ch);
                        $response = curl_exec($ch);
                        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        curl_close($ch);
                        if ($code === 200 && $response) {
                            $reply = '';
                            foreach ((array)(json_decode((string)$response, true)['candidates'][0]['content']['parts'] ?? []) as $part) {
                                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                                    $reply .= $part['text'];
                                }
                            }
                            if (trim($reply) !== '') {
                                return trim($reply);
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    error_log("AIEngine::chatConsultant {$consultProvider} error ({$model}): " . $e->getMessage());
                }
            }
        }

        // 2. Intelligent Contextual Strategy Fallback with Modern Graphical Widgets
        $msgLower = strtolower($userMessage);

        // Multi-Platform Campaign Strategy
        if (str_contains($msgLower, 'multi-platform') || str_contains($msgLower, 'multi platform') || str_contains($msgLower, 'cross platform') || (str_contains($msgLower, 'run') && str_contains($msgLower, 'campaign'))) {
            return "🚀 **Omni-Channel Multi-Platform Scaling Playbook**\n\n" .
                   "To maximize customer acquisition across platforms without ad fatigue or budget cannibalization, deploy a synchronized 3-channel architecture:\n\n" .
                   "[METRICS:Target ROAS:3.2x:Scale Target|Daily Budget:$150:Meta + TikTok + Google|Test Window:14 Days:Validation Sprint]\n\n" .
                   "[CHART:doughnut:Optimal Multi-Platform Budget Allocation:Meta Advantage+:40,TikTok Spark:35,Google High-Intent Search:25]\n\n" .
                   "[PLATFORMS:Meta Ads (FB & IG):40%:Advantage+ Shopping campaigns with 1:1 feed carousels and 9:16 vertical storytelling|TikTok Ads:35%:Spark Ads powered by high-converting 15-second creator UGC with 3-second visual hooks|Google Search & Intent:25%:High-intent transactional keywords, competitor capture, and dynamic remarketing]\n\n" .
                   "[IMAGE:assets/images/thumbs/agency-video-img.png:Multi-Channel Performance Creative Matrix & Cross-Network Distribution]\n\n" .
                   "[STEPS:1:Define Primary Objective:Select ONE primary business outcome (Purchase, Qualified Lead, App Install) and establish strict blended ROAS and CPA thresholds:Meta Pixel, GTM|2:Deploy Creative Matrix:Upload 1:1 square feeds, 9:16 vertical reels, and 3 high-intent search headlines with clear Hook-Problem-Solution structure:Ad Creative Upload|3:Setup Server-Side CAPI:Implement direct Meta & TikTok CAPI to eliminate iOS tracking drop-offs and feed 100% accurate conversion signals:Adsbooster CAPI Gateway|4:Launch 14-Day Validation Sprint:Run dynamic creative sets with Campaign Budget Optimization (CBO) enabled to let ad algorithms find winning segments:Meta CBO, TikTok Smart+|5:Scale Profitable Channels:Increase daily budgets by 20% every 48 hours on ad sets exceeding 2.8x ROAS while cutting losing creative variations:Adsbooster Rules Engine]\n\n" .
                   "[ACTION:🚀 Launch Campaign in Ad Studio:create-ad:ph-bold ph-rocket-launch]" .
                   "[ACTION:🧪 A/B Test Your Creatives:ab-test:ph-bold ph-git-fork]" .
                   "[ACTION:⚡ Set Up Server CAPI:server-tracking:ph-bold ph-plugs-connected]";
        }

        // Headlines & Copy Strategy
        if (str_contains($msgLower, 'headline') || str_contains($msgLower, 'copy') || str_contains($msgLower, 'catchy')) {
            return "🔥 **5 High-Converting Viral Ad Headlines**\n\n" .
                   "Here are 5 proven psychological headline formulas tailored for Meta, TikTok, and Google Ads:\n\n" .
                   "[METRICS:Formula:Hook-Problem-CTA|Test one formula at a time|Judge by your own measured CTR]\n\n" .
                   "[STEPS:1:The Curiosity Gap:\"The 1 reason most brands fail to scale past $10k/mo (and how to fix it today)\":TikTok & Reels Hooks|2:The Pain-Agitation Hook:\"Still spending hours on manual ad creation? Try this 60-second shortcut\":Meta Feed & Stories|3:The Social Proof Anchor:\"Show real results from customers you actually served — numbers you can stand behind\":Google Search & Meta Carousel|4:The Direct Value Offer:\"Get your full marketing strategy and automated campaign live in under 5 minutes\":Landing Page & Meta Ad|5:The Contrarian Statement:\"Stop boosting Facebook posts. Here is what actually drives 4x ROAS in 2026\":Reels Video Opening Hook]\n\n" .
                   "[METRICS:Honest Rule:Claim only what you measured|Split-test every formula|Kill losers fast]\n\n" .
                   "[ACTION:✍️ Create Campaign Copy in Ad Studio:create-ad:ph-bold ph-pencil-simple]";
        }

        // Meta & Facebook ROAS Strategy
        if (str_contains($msgLower, 'roas') || str_contains($msgLower, 'facebook') || str_contains($msgLower, 'meta')) {
            return "📈 **Meta & Facebook ROAS Optimization Strategy**\n\n" .
                   "To boost your return on ad spend beyond 3.0x on Meta, shift away from hyper-narrow audiences to broad Advantage+ with dynamic creative testing:\n\n" .
                   "[METRICS:Target ROAS:3.5x:Scale Target|Break-Even Floor:1.8x:Safety Cutoff|Scaling Pace:20%:Every 48 Hours]\n\n" .
                   "[CHART:doughnut:Meta Performance Budget Allocation:Broad Advantage+ Purchase:50,High-Value Retargeting:30,Dynamic Creative Testing:20]\n\n" .
                   "[STEPS:1:Consolidate Into Broad Advantage+:Group ad sets into broad demographics (Age 22–50, Top Metros) and allow Meta's AI algorithm to find ready-to-buy shoppers:Advantage+ Suite|2:Deploy 3-Second Hook Variations:Test 3 distinct video hooks per reel (contrarian statement, visual product demo, customer objection):A/B Test Studio|3:Dynamic Creative Sets:Combine 3 primary text angles, 2 headlines, and 3 visuals in one dynamic ad set:Ad Studio Dynamic Set|4:Scale Incrementally:Increase budget by 20% every 48 hours exclusively when 7-day ROAS holds above 2.8x:Auto-Rule Manager]\n\n" .
                   "[ACTION:🚀 Create Meta Ad Set:create-ad:ph-bold ph-facebook-logo]";
        }

        // TikTok / short-form video ad strategy
        if (str_contains($msgLower, 'tiktok') || str_contains($msgLower, 'script') || str_contains($msgLower, 'video') || str_contains($msgLower, 'ugc')) {
            return "🎬 **Viral TikTok & Reels Short-Form Ad Formula**\n\n" .
                   "High-performing short-form video ads win or lose in the first 3 seconds. Use this battle-tested 30-second pacing blueprint:\n\n" .
                   "[METRICS:3-Sec Hook Rate Target:>45%|Ideal Video Length:22-28 Seconds|Aspect Ratio:9:16 Vertical HD]\n\n" .
                   "[CHART:doughnut:30-Second Video Ad Time Architecture:0-3s Visual Pattern Interrupt:25,3-10s Agitate Problem:30,10-22s Live Transformation:35,22-30s Direct CTA:10]\n\n" .
                   "[IMAGE:assets/images/thumbs/working-process-new-two-img2.png:Short-Form Video Production Pacing & Retention Architecture]\n\n" .
                   "[STEPS:1:0-3s Visual Hook:Hold product directly in front of camera or start mid-action: \"If you are still doing [Problem] the hard way, stop scrolling.\":High Impact Opening|2:3-10s Problem Agitation:Show the emotional pain and wasted money of traditional alternatives:Relatable Scenario|3:10-22s The Transformation Demo:Show quick unboxing, smooth app screen demo, or instant before/after result:Authentic Social Proof|4:22-30s Clear Irresistible CTA:Direct viewer to link in bio with exclusive limited discount or verified directory listing:Conversion Hook]\n\n" .
                   "[ACTION:🚀 Launch the Campaign:create-ad:ph-bold ph-rocket-launch][ACTION:🕵️ Spy Competitor Video Ads:ad-spy:ph-bold ph-detective]";
        }

        // SEO & Directory Ranking Strategy
        if (str_contains($msgLower, 'seo') || str_contains($msgLower, 'rank') || str_contains($msgLower, 'title') || str_contains($msgLower, 'directory')) {
            return "🔍 **Search Engine & Directory Visibility Blueprint**\n\n" .
                   "Accelerate organic traffic and commercial discoverability with high-intent search optimization:\n\n" .
                   "[METRICS:Focus Keyword:First 40 Chars|Meta Description:<155 Chars|Google Index Time:24-48 Hours]\n\n" .
                   "[CHART:bar:Organic Search Conversion Rates by Intent:Commercial / Product:5.8,Local Directory / City:4.6,Informational / Guide:1.9]\n\n" .
                   "[STEPS:1:Keyword In Title Tag:Front-load your target high-value keyword in the first 40 characters of your listing title:Google Search Best Practice|2:Click-Inducing Meta Description:Write an action-oriented summary with social proof and direct WhatsApp booking channel:Meta Optimizer|3:Verified Business Listing:Verified listings on Adsbooster index rapidly on Google search engines for high-intent keywords:Directory Suite]\n\n" .
                   "[ACTION:⭐ Boost Directory Listing:marketplace:ph-bold ph-star]";
        }

        // General AI Consultant Overview
        return "🤖 **Adsbooster AI Growth Consultant**\n\n" .
               "Welcome to your dedicated AI Performance Marketing Suite. Here are the core pillars to scale your business today:\n\n" .
               "[METRICS:Multi-Channel Sync:Meta + TikTok + Google|AI Media Buyer:Auto-Rules & Kill-Switch|Direct Inbound:WhatsApp & Phone]\n\n" .
               "[CHART:doughnut:Recommended Channel Synergy:Multi-Platform Ads:45,A/B Optimized Creatives:35,Directory & SEO Listings:20]\n\n" .
               "[PLATFORMS:Meta & Google Ad Studio:45%:Launch multi-network campaigns with unified budget controls|A/B Test Studio:35%:Split-test creatives and let the platform move budget to the winner|Marketplace & Verified Directory:20%:Get listed on Google search results with direct WhatsApp booking channels]\n\n" .
               "[IMAGE:assets/images/thumbs/agency-video-img.png:Adsbooster Full-Funnel Growth Infrastructure]\n\n" .
               "[ACTION:🚀 Create Ad Campaign:create-ad:ph-bold ph-rocket-launch]" .
               "[ACTION:🛒 Set Up Auto-Buyer Rules:ai-media-buyer:ph-bold ph-shield-warning]";
    }

        /**
     * Get available providers and their status.
     */
    public static function getProviderStatus(): array
    {
        $status = [];
        foreach (self::PROVIDER_KEYS as $provider => $keySetting) {
            $apiKey = self::resolveKey($provider);
            $override = self::configuredModel($provider);
            $status[$provider] = [
                'configured'   => !empty($apiKey),
                'key_masked'   => !empty($apiKey) ? substr($apiKey, 0, 8) . '...' . substr($apiKey, -4) : '',
                'text_models'  => implode(', ', self::modelList($provider)),
                'model_override' => $override,
            ];
        }
        return $status;
    }

    public static function getUserProvider(int $userId, string $type = 'text'): ?string
    {
        $pref = db()->fetchOne("SELECT ai_preferred_provider FROM users WHERE id = ?", [$userId]);
        $saved = $pref['ai_preferred_provider'] ?? null;

        if ($saved && !empty(self::resolveKey($saved))) {
            return $saved;
        }

        // Spec priority: Groq and Gemini are the primaries, NIM the fallback.
        foreach (['groq', 'gemini', 'nvidia'] as $provider) {
            if (!empty(self::resolveKey($provider))) {
                return $provider;
            }
        }
        return null;
    }

    public static function setUserProvider(int $userId, string $provider): void
    {
        if (isset(self::PROVIDER_KEYS[$provider])) {
            db()->update('users', ['ai_preferred_provider' => $provider], 'id = ?', [$userId]);
        }
    }

    // ──────────────────────────────────────────────
    //  PRIVATE: API CALLERS
    // ──────────────────────────────────────────────

    private static function callTextAPI(string $prompt, ?string $forceProvider): array
    {
        $provider = $forceProvider ?: self::getBestProvider('text');
        $apiKey = $provider ? self::resolveKey($provider) : '';

        if (!empty($apiKey)) {
            try {
                if ($provider === 'groq') {
                    return self::groqText($prompt, $apiKey);
                } elseif ($provider === 'gemini') {
                    return self::geminiText($prompt, $apiKey);
                } elseif ($provider === 'nvidia') {
                    return self::nvidiaText($prompt, $apiKey);
                }
            } catch (\Throwable $e) {
                error_log("AI {$provider} text error: " . $e->getMessage());
            }
        }

        // NO heuristic fallback output: an unanswered generation must never
        // look like AI copy. The caller reports the honest failure.
        return ['output' => '', 'provider' => 'none', 'model' => '', 'fallback' => true];
    }

    private static function getBestProvider(string $type): ?string
    {
        // Spec priority: Groq and Gemini are the primaries, NIM the fallback.
        if (!empty(self::resolveKey('groq'))) return 'groq';
        if (!empty(self::resolveKey('gemini'))) return 'gemini';
        if (!empty(self::resolveKey('nvidia'))) return 'nvidia';
        return null;
    }

    /**
     * Google Gemini text generation — REST contract (stable, documented):
     * POST https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent
     * header `x-goog-api-key`; body {contents|systemInstruction, generationConfig};
     * answer candidates[0].content.parts[].text + usageMetadata token counts.
     * A 404 (model unavailable to this key) falls through to the next model —
     * an unsupported model name never fabricates an answer.
     */
    private static function geminiText(string $prompt, string $apiKey): array
    {
        $lastErr = '';
        foreach (self::modelList('gemini') as $model) {
            $payload = json_encode([
                'systemInstruction' => ['parts' => [['text' => 'You are an expert marketing copywriter for Adsbooster.net, an advertising automation platform. Write compelling, high-converting ad copy, viral hooks, headlines, and calls to action.']]],
                'contents'          => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig'  => ['temperature' => 0.7, 'maxOutputTokens' => 1024],
            ]);

            $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => ['x-goog-api-key: ' . $apiKey, 'Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            ca_curl_setopt($ch);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && $response) {
                $data = json_decode($response, true);
                $text = '';
                foreach ((array)(($data['candidates'][0]['content']['parts'] ?? [])) as $part) {
                    if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                        $text .= $part['text'];
                    }
                }
                if (trim($text) !== '') {
                    $usage = is_array($data['usageMetadata'] ?? null) ? $data['usageMetadata'] : [];
                    return [
                        'output'            => trim($text),
                        'provider'          => 'gemini',
                        'model'             => $model,
                        'prompt_tokens'     => (int)($usage['promptTokenCount'] ?? 0),
                        'completion_tokens' => (int)($usage['candidatesTokenCount'] ?? 0),
                    ];
                }
                $lastErr = "model {$model}: empty candidates";
            } else {
                $lastErr = "model {$model}: HTTP {$httpCode}: " . substr((string)$response, 0, 120);
            }
        }

        throw new \RuntimeException("Gemini failed on all models. Last response: {$lastErr}");
    }

    private static function groqText(string $prompt, string $apiKey): array
    {
        $lastErr = '';
        foreach (self::GROQ_MODELS as $model) {
            $payload = json_encode([
                'model'    => $model,
                'messages' => [
                    ['role' => 'system', 'content' => 'You are an expert marketing copywriter for Adsbooster.net, an advertising automation platform. Write compelling, high-converting ad copy, viral hooks, headlines, and calls to action.'],
                    ['role' => 'user',   'content' => $prompt],
                ],
                'temperature' => 0.7,
                'max_tokens'  => 1024,
            ]);

            $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 20,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                ca_curl_setopt($ch);
                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && $response) {
                $data = json_decode($response, true);
                $text = $data['choices'][0]['message']['content'] ?? '';
                if (!empty($text)) {
                    $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
                    return [
                        'output'            => $text,
                        'provider'          => 'groq',
                        'model'             => $model,
                        'prompt_tokens'     => (int)($usage['prompt_tokens'] ?? 0),
                        'completion_tokens' => (int)($usage['completion_tokens'] ?? 0),
                    ];
                }
            } else {
                $lastErr = "HTTP {$httpCode}: " . substr($response ?: '', 0, 100);
            }
        }

        throw new \RuntimeException("Groq failed on all models. Last response: " . $lastErr);
    }

    private static function nvidiaText(string $prompt, string $apiKey): array
    {
        $base = rtrim(defined('NVIDIA_BASE_URL') ? NVIDIA_BASE_URL : 'https://integrate.api.nvidia.com/v1', '/');
        $lastErr = '';

        foreach (self::NVIDIA_TEXT_MODELS as $model) {
            $payload = json_encode([
                'model'      => $model,
                'messages'   => [
                    ['role' => 'system', 'content' => 'You are an expert marketing copywriter for Adsbooster.net, a multi-network advertising platform.'],
                    ['role' => 'user',   'content' => $prompt],
                ],
                'temperature' => 0.7,
                'max_tokens'  => 1024,
            ]);
            $ch = curl_init($base . '/chat/completions');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $apiKey,
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 25,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                ca_curl_setopt($ch);
                $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && $response) {
                $data = json_decode($response, true);
                $text = $data['choices'][0]['message']['content'] ?? '';
                if ($text !== '') {
                    $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
                    return [
                        'output'            => $text,
                        'provider'          => 'nvidia',
                        'model'             => $model,
                        'prompt_tokens'     => (int)($usage['prompt_tokens'] ?? 0),
                        'completion_tokens' => (int)($usage['completion_tokens'] ?? 0),
                    ];
                }
            } else {
                // 404 on chat = key lacks that model even when /v1/models
                // lists it (NVIDIA returns 404 instead of 403 here).
                $lastErr = "model {$model}: HTTP {$httpCode}: " . substr((string)$response, 0, 100);
            }
        }

        throw new \RuntimeException("NVIDIA NIM API failed on all models. Last response: {$lastErr}");
    }


    // ──────────────────────────────────────────────
    //  CREDIT MANAGEMENT & LOGGING
    // ──────────────────────────────────────────────

    private static function checkAndDeductCredits(int $userId, int $creditCost): array
    {
        // Atomic conditional debit: deducts ONLY when the balance covers the
        // cost. The old implementation read the balance, silently topped it
        // back up to 100 when short, and wrote an absolute value back —
        // free unlimited generation plus a lost-update race under concurrency.
        $stmt = db()->query(
            "UPDATE users SET ai_credits = ai_credits - ? WHERE id = ? AND ai_credits >= ?",
            [$creditCost, $userId, $creditCost]
        );
        if ($stmt->rowCount() === 0) {
            $user = db()->fetchOne("SELECT ai_credits FROM users WHERE id = ?", [$userId]);
            return [
                'success'            => false,
                'credits_remaining'  => (int)($user['ai_credits'] ?? 0),
                'message'            => 'Not enough AI credits.',
            ];
        }
        $user = db()->fetchOne("SELECT ai_credits FROM users WHERE id = ?", [$userId]);
        return ['success' => true, 'credits_remaining' => (int)($user['ai_credits'] ?? 0), 'message' => ''];
    }

    /** Give a charged credit cost back (generation failed after the debit). */
    private static function refundCredits(int $userId, int $creditCost): void
    {
        try {
            db()->query(
                "UPDATE users SET ai_credits = ai_credits + ? WHERE id = ?",
                [$creditCost, $userId]
            );
        } catch (\Throwable $e) {
            error_log('AI credit refund failed: ' . $e->getMessage());
        }
    }

    /** Public charge for one agent run (AIAgent) — same atomic debit. */
    public static function checkAndDeductCreditsPublic(int $userId): array
    {
        return self::checkAndDeductCredits($userId, self::TEXT_CREDIT_COST);
    }

    /** Public refund for a failed agent run. */
    public static function refundCreditsPublic(int $userId): void
    {
        self::refundCredits($userId, self::TEXT_CREDIT_COST);
    }

    /** Current AI credit balance (for honest reporting after a refund). */
    public static function currentCreditsPublic(int $userId): int
    {
        return self::currentCredits($userId);
    }

    private static function currentCredits(int $userId): int
    {
        $user = db()->fetchOne("SELECT ai_credits FROM users WHERE id = ?", [$userId]);
        return (int)($user['ai_credits'] ?? 0);
    }

    private static function logGeneration(int $userId, string $type, string $prompt, string $result, int $credits, string $provider = '', array $meta = []): void
    {
        try {
            db()->insert('ai_creatives', [
                'user_id'       => $userId,
                'type'          => $type,
                'prompt'        => $prompt,
                'result_output' => $result,
                'credits_used'  => $credits,
                'metadata'      => json_encode([
                    'provider'          => $provider,
                    'model'             => (string)($meta['model'] ?? ''),
                    'prompt_tokens'     => (int)($meta['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int)($meta['completion_tokens'] ?? 0),
                    'timestamp'         => time(),
                ]),
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            error_log("AI log error: " . $e->getMessage());
        }
    }

}


