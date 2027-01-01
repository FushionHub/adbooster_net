# AI Agent Architecture

Last updated: 2027-01-01 (confirmation gate + unified audit) · Hub: [`docs/PROJECT_TRANSFORMATION.md`](PROJECT_TRANSFORMATION.md)

## 1. Providers

| Provider | Role | Transport | Models (priority order) |
|---|---|---|---|
| Groq | Primary (fast tool-calling) | OpenAI-compatible `chat/completions` with `tools` | `llama-3.3-70b-versatile` → … |
| Google Gemini | Primary | `POST /v1beta/models/{model}:generateContent` (`x-goog-api-key`) with `functionDeclarations` | `gemini-2.5-flash` → `gemini-2.5-flash-lite` → `gemini-2.0-flash` → `gemini-2.5-pro` |
| NVIDIA NIM | Text fallback | OpenAI-compatible `chat/completions` (no tools) | chat-verified list in `AIEngine` |

- Keys resolve through the project credential chain (constant → env → `config/keys.local.php` → `site_settings`); never in browser JS.
- **Model selection is configuration, not code**: `site_settings` keys `ai_model_groq` / `ai_model_gemini` / `ai_model_nvidia` prepend to the priority list (`AIEngine::modelList()`); `getProviderStatus()` exposes the override.
- Token accounting: `prompt_tokens` / `completion_tokens` are captured from every provider answer and written into `ai_creatives.metadata` (cost-tracking groundwork).

## 2. Honesty contract

1. **No fabricated output.** When every provider fails (or no key is configured), `generateText()` refunds the credit and reports failure. The old heuristic template that imitated AI copy was deleted. The chat consultant's canned fallbacks contain no invented statistics, and the consultant prompt forbids inventing them.
2. **No simulated truth.** Tool reads come from local, cron-synced rows; a missing metric row means "not synced yet", never zero.
3. **Queued ≠ done.** Mutating tools report "queued — the worker applies it"; the model is instructed to describe them that way.
4. **Confirm before mutating (chat runs).** Interactive runs set `AgentTools::$requireConfirmation`: mutating tool calls return `pending_confirmation` proposals (reads always execute). `ai-agent.php` stores proposals in-session and executes one only on the user's explicit 1-click Confirm (Discard drops them). Executed mutations and proposals are written to the unified `audit_logs` (`agent_tool_*` / `agent_action_proposed`) in addition to `agent_tool_runs`.

## 3. Tool layer (`modules/agent_tools.php`)

The model never touches the database directly. `AgentTools::execute()` is the single chokepoint:

- **Validation** — typed params, refusal with a human-readable error the model can relay.
- **Tenant scoping** — every read/write filters `user_id`; cross-tenant ids answer "not found (or it is not yours)".
- **Policy enforcement** — `users.agent_policy` JSON (`allow_posting`, `allow_campaign_pause`, `allow_budget_decrease`, `allow_resume`; conservative defaults: resume off). Refusals are executor-enforced — unchecking a box removes the capability, not just the button.
- **Async boundary** — mutating tools only enqueue (`SocialPostEngine::createPost`, `AsyncQueue::push`); reads hit local tables. No gateway HTTP in the request loop.
- **Logging** — every call lands in `agent_tool_runs` (input, output, status ok/refused/error, duration).

### The money rules (structural, not prompt-based)

- There is **no launch tool** — the agent cannot create ad spend.
- `decrease_campaign_budget` refuses any amount ≥ current; the row is changed only by the worker after gateway confirmation.
- Pause (spend-stopping) is allowed by default; resume (spend-restarting) is opt-in.

### Tool list

`get_connected_accounts` · `get_posts` · `get_publishing_status` · `create_post` · `cancel_post` · `get_campaigns` · `get_campaign_analytics` · `pause_campaign` · `resume_campaign` · `decrease_campaign_budget` · `get_account_usage`

## 4. Orchestrator (`modules/ai_agent.php`)

- Tool-calling loops for Groq (OpenAI `tool_calls`) and Gemini (`functionCall`/`functionResponse` parts), 6 model↔tool rounds and 10 executed tools per run (hard caps).
- One AI credit per run; refunded when every provider fails.
- Each run records `agent_runs` (message, final answer, provider/model, tool-call count, status) — full explainability: what it did, why (tool inputs), and what happened (structured outputs).
- No heuristic fallback: a provider failure is an honest error shown to the user.

## 5. UI (`ai-agent.php`)

Chat history rendered from `agent_runs` (provider/model, tool-call counts, statuses), widget-tag answers (metrics cards, bar charts from real numbers, steps, deep links), an autonomy-policy panel writing `users.agent_policy`, and the capability list. Sidebar entry: **AI agent**.

## 6. Verification

- `tests/Integration/AgentToolsTest.php` — 13 tests / 42 assertions: unknown tool, missing/mistyped params, tenant scoping both directions, budget-increase refusal + decrease queued-not-applied, pause queued, resume refused under default policy, posting policy opt-out, per-call logging.
- `tests/Unit/AIEngineProvidersTest.php` — provider registration, Gemini model list, provider status, empty-prompt and zero-credit refusals.
- Live verification of Gemini/Groq tool-calling awaits real credentials (sandbox cannot exercise a model round-trip honestly); the loops are wired and the executor is fully covered.

## 7. Deliberate exclusions

- Comment-thread moderation UI — comments arrive via the Unified Inbox + comment-to-DM automation (shipped); there is no per-thread moderation screen.
- Human confirmation bypass — mutating chat actions always require the 1-click confirm; there is no setting that skips it.
- Autonomous campaign launch / budget increases — impossible by design; the model can propose, the human launches.
- Destructive operations (deletes of accounts/campaigns) — no tool exists.
