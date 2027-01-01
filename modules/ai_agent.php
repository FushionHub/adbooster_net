<?php declare(strict_types=1);

/**
 * AI Agent orchestrator — tool-calling loops over the platform's providers.
 *
 * Spec contract (writing-block.md §4):
 *  - The agent acts through AgentTools ONLY (validated, tenant-scoped,
 *    policy-checked, logged) — never raw database access.
 *  - Every run leaves an execution record (`agent_runs`) and every tool call
 *    a structured log (`agent_tool_runs`): the agent can always explain what
 *    it did, why, and what happened.
 *  - Money rules are executor-enforced (no launch tool; decreases only) —
 *    the model cannot bypass them.
 *  - Provider loops: Groq (OpenAI-compatible tool_calls) and Gemini
 *    (functionDeclarations / functionCall parts). If the chosen model
 *    answers without tool calls, the run is a plain consultation.
 *
 * NO heuristic fallback: a provider failure is reported honestly.
 */

require_once __DIR__ . '/ai_engine.php';
require_once __DIR__ . '/agent_tools.php';

final class AIAgent
{
    private const MAX_TOOL_ROUNDS  = 6;   // model↔tool round trips per run
    private const MAX_TOOL_CALLS   = 10;  // hard cap on executed tools per run
    private const MAX_OUTPUT_TOKENS = 1200;

    public static function systemPrompt(): string
    {
        return 'You are the Adsbooster AI Agent — an autonomous advertising assistant inside Adsbooster.net. '
            . 'You act on the user\'s behalf through tools ONLY; you never invent account facts, metrics or results. '
            . 'Rules: '
            . '(1) Read state with tools before answering questions about campaigns, posts or accounts. '
            . '(2) Mutations are queued, not instant: describe them as "queued" until get_publishing_status / get_campaigns confirm. '
            . '(3) You cannot launch campaigns or raise budgets — those are deliberately impossible; say so when asked. '
            . '(4) Never invent statistics, testimonials or results; recommend targets instead. '
            . '(5) If a tool refuses (policy or validation), explain the refusal plainly. '
            . '(6) Answer in the platform\'s clean widget style: short sections, bullet points (•), '
            . '[METRICS:Label:Value:Sub|…], [CHART:bar:Title:A:1,B:2], [STEPS:1:Title:Desc:Tip|…] and '
            . '[ACTION:Label:page:ph-icon] deep links. Be concise and immediately actionable.';
    }

    /**
     * Run one agent turn.
     *
     * @return array{success:bool, answer:string, provider:string, model:string,
     *               tool_runs:int, run_id:string, error?:string}
     */
    public static function run(int $userId, string $message): array
    {
        $message = trim($message);
        if ($message === '') {
            return ['success' => false, 'answer' => '', 'provider' => '', 'model' => '', 'tool_runs' => 0, 'run_id' => '', 'error' => 'Say what you would like the agent to do.'];
        }

        // One credit per run, refunded when every provider fails (same
        // honesty contract as AIEngine::generateText).
        $creditCheck = AIEngine::checkAndDeductCreditsPublic($userId);
        if (!$creditCheck['success']) {
            return ['success' => false, 'answer' => '', 'provider' => '', 'model' => '', 'tool_runs' => 0, 'run_id' => '', 'error' => $creditCheck['message']];
        }

        $runId  = bin2hex(random_bytes(8));
        // Confirmation gate: mutating tool calls become proposals; the
        // chat UI stores them and executes only on the user's 1 click.
        AgentTools::$requireConfirmation = true;
        AgentTools::$pendingActions = [];
        try {
            $result = self::runWithProviders($userId, $message, $runId);
        } finally {
            AgentTools::$requireConfirmation = false;
            $result['pending_actions'] = AgentTools::$pendingActions;
        }

        if (($result['success'] ?? false) !== true) {
            AIEngine::refundCreditsPublic($userId);
            self::recordRun($userId, $message, '', '', '', 0, 'failed', (string)($result['error'] ?? 'provider failure'), $runId);
            return $result;
        }

        self::recordRun(
            $userId,
            $message,
            (string)($result['answer'] ?? ''),
            (string)($result['provider'] ?? ''),
            (string)($result['model'] ?? ''),
            (int)($result['tool_runs'] ?? 0),
            'completed',
            null,
            $runId
        );
        return $result;
    }

    // ── Provider loops ───────────────────────────────────────────────────

    private static function runWithProviders(int $userId, string $message, string $runId): array
    {
        $providers = [];
        foreach (['groq', 'gemini'] as $p) {
            $key = AIEngine::resolveKey($p);
            if ($key !== '') {
                $providers[] = [$p, $key];
            }
        }
        if ($providers === []) {
            return ['success' => false, 'answer' => '', 'provider' => '', 'model' => '', 'tool_runs' => 0, 'run_id' => $runId, 'error' => 'No AI provider is configured. Add a Groq or Gemini key to use the agent.'];
        }

        $lastError = '';
        foreach ($providers as [$provider, $apiKey]) {
            try {
                $res = $provider === 'groq'
                    ? self::runGroq($userId, $message, $apiKey, $runId)
                    : self::runGemini($userId, $message, $apiKey, $runId);
                if (($res['success'] ?? false) === true) {
                    return $res;
                }
                $lastError = (string)($res['error'] ?? 'provider loop failed');
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                error_log("AIAgent {$provider} run failed: " . $lastError);
            }
        }
        return ['success' => false, 'answer' => '', 'provider' => '', 'model' => '', 'tool_runs' => 0, 'run_id' => $runId, 'error' => $lastError];
    }

    /** Groq / OpenAI-compatible tool-calling loop. */
    private static function runGroq(int $userId, string $message, string $apiKey, string $runId): array
    {
        $toolsUsed = 0;
        $messages = [
            ['role' => 'system', 'content' => self::systemPrompt()],
            ['role' => 'user', 'content' => $message],
        ];

        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            $payload = json_encode([
                'model'       => AIEngine::modelList('groq')[0],
                'messages'    => $messages,
                'tools'       => AgentTools::toolSchema(),
                'tool_choice' => 'auto',
                'temperature' => 0.4,
                'max_tokens'  => self::MAX_OUTPUT_TOKENS,
            ]);

            $response = self::httpPost('https://api.groq.com/openai/v1/chat/completions', [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ], $payload, 30);
            if ($response === null) {
                return self::loopFailure('Groq did not answer.');
            }
            $data = json_decode((string)$response, true);
            $choice = $data['choices'][0] ?? [];
            $msg = is_array($choice['message'] ?? null) ? $choice['message'] : [];
            $toolCalls = is_array($msg['tool_calls'] ?? null) ? $msg['tool_calls'] : [];
            $content = trim((string)($msg['content'] ?? ''));

            if ($toolCalls === []) {
                if ($content === '') {
                    return self::loopFailure('Groq returned an empty answer.');
                }
                return ['success' => true, 'answer' => $content, 'provider' => 'groq', 'model' => (string)($data['model'] ?? ''), 'tool_runs' => $toolsUsed, 'run_id' => $runId];
            }

            // Feed the assistant's tool_calls back before the results.
            $messages[] = ['role' => 'assistant', 'content' => $content !== '' ? $content : null, 'tool_calls' => $toolCalls];
            foreach ($toolCalls as $call) {
                $name = (string)($call['function']['name'] ?? '');
                $args = json_decode((string)($call['function']['arguments'] ?? '{}'), true);
                $args = is_array($args) ? $args : [];
                if ($toolsUsed >= self::MAX_TOOL_CALLS) {
                    $result = ['success' => false, 'refused' => true, 'error' => 'Tool budget for this run is exhausted.', 'data' => null];
                } else {
                    $toolsUsed++;
                    $result = AgentTools::execute($userId, $name, $args, $runId);
                }
                $messages[] = [
                    'role'         => 'tool',
                    'tool_call_id' => (string)($call['id'] ?? ''),
                    'content'      => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        return self::loopFailure('The agent ran out of tool rounds before producing a final answer.');
    }

    /** Gemini function-calling loop. */
    private static function runGemini(int $userId, string $message, string $apiKey, string $runId): array
    {
        $toolsUsed = 0;
        $model = AIEngine::modelList('gemini')[0];
        $systemText = self::systemPrompt();

        $declarations = [];
        foreach (AgentTools::TOOLS as $name => $meta) {
            $properties = [];
            $required = [];
            foreach ($meta['params'] as $pname => $p) {
                $properties[$pname] = ['type' => 'string', 'description' => $p['description']];
                if (!empty($p['required'])) {
                    $required[] = $pname;
                }
            }
            $declarations[] = [
                'name'        => $name,
                'description' => $meta['description'],
                'parameters'  => ['type' => 'object', 'properties' => $properties, 'required' => $required],
            ];
        }

        $contents = [['role' => 'user', 'parts' => [['text' => $message]]]];

        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            $payload = json_encode([
                'systemInstruction'    => ['parts' => [['text' => $systemText]]],
                'contents'             => $contents,
                'tools'                => [['functionDeclarations' => $declarations]],
                'generationConfig'     => ['temperature' => 0.4, 'maxOutputTokens' => self::MAX_OUTPUT_TOKENS],
            ]);

            $response = self::httpPost(
                'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
                ['x-goog-api-key: ' . $apiKey, 'Content-Type: application/json'],
                $payload,
                30
            );
            if ($response === null) {
                return self::loopFailure('Gemini did not answer.');
            }
            $data = json_decode((string)$response, true);
            $parts = (array)(($data['candidates'][0]['content']['parts'] ?? []));
            $functionCalls = [];
            $text = '';
            foreach ($parts as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                    $functionCalls[] = $part['functionCall'];
                } elseif (isset($part['text']) && is_string($part['text'])) {
                    $text .= $part['text'];
                }
            }

            if ($functionCalls === []) {
                if (trim($text) === '') {
                    return self::loopFailure('Gemini returned an empty answer.');
                }
                return ['success' => true, 'answer' => trim($text), 'provider' => 'gemini', 'model' => $model, 'tool_runs' => $toolsUsed, 'run_id' => $runId];
            }

            // Echo the model's functionCall parts, then the responses.
            $contents[] = ['role' => 'model', 'parts' => $parts];
            $responseParts = [];
            foreach ($functionCalls as $call) {
                $name = (string)($call['name'] ?? '');
                $args = is_array($call['args'] ?? null) ? $call['args'] : [];
                if ($toolsUsed >= self::MAX_TOOL_CALLS) {
                    $result = ['success' => false, 'refused' => true, 'error' => 'Tool budget for this run is exhausted.', 'data' => null];
                } else {
                    $toolsUsed++;
                    $result = AgentTools::execute($userId, $name, $args, $runId);
                }
                $responseParts[] = ['functionResponse' => [
                    'name'     => $name,
                    'response' => ['result' => $result],
                ]];
            }
            $contents[] = ['role' => 'user', 'parts' => $responseParts];
        }

        return self::loopFailure('The agent ran out of tool rounds before producing a final answer.');
    }

    private static function httpPost(string $url, array $headers, string $payload, int $timeout): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        ca_curl_setopt($ch);
        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($code >= 200 && $code < 300 && $response !== false) ? (string)$response : null;
    }

    private static function loopFailure(string $error): array
    {
        return ['success' => false, 'answer' => '', 'provider' => '', 'model' => '', 'tool_runs' => 0, 'run_id' => '', 'error' => $error];
    }

    private static function recordRun(int $userId, string $message, string $answer, string $provider, string $model, int $toolCalls, string $status, ?string $error, string $runId): void
    {
        try {
            db()->insert('agent_runs', [
                'user_id'      => $userId,
                'message'      => mb_substr($message, 0, 2000),
                'final_answer' => $answer,
                'provider'     => $provider,
                'model'        => $model,
                'tool_calls'   => $toolCalls,
                'status'       => $status,
                'error'        => $error !== null ? mb_substr($error, 0, 255) : null,
            ]);
        } catch (\Throwable $e) {
            error_log('agent run log failed: ' . $e->getMessage());
        }
    }
}
