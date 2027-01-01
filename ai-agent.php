<?php declare(strict_types=1);

/**
 * AI Agent — chat surface for the tool-calling agent (modules/ai_agent.php).
 *
 * Everything the agent did is real and recorded: every run (agent_runs) and
 * every tool call (agent_tool_runs, visible in the run details) is shown
 * from the database. The autonomy policy is executor-enforced — toggling it
 * here changes what the agent is ALLOWED to do, not just what it offers.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/modules/ai_agent.php';
require_once __DIR__ . '/modules/agent_tools.php';

$pageTitle = 'AI Agent — ' . get_setting('site_name', 'Adsbooster.net');
$userId = current_user_id();

if (!$userId) {
    redirect(url('login'));
}

// ── Autonomy policy (executor-enforced) ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'policy') {
    if (csrf_verify()) {
        db()->update('users', ['agent_policy' => json_encode([
            'allow_posting'         => !empty($_POST['allow_posting']),
            'allow_campaign_pause'  => !empty($_POST['allow_campaign_pause']),
            'allow_budget_decrease' => !empty($_POST['allow_budget_decrease']),
            'allow_resume'          => !empty($_POST['allow_resume']),
        ])], 'id = ?', [$userId]);
        set_flash('success', 'Agent policy saved — the executor enforces it on every tool call.');
    } else {
        set_flash('error', 'Your session expired — try again.');
    }
    redirect(url('ai-agent'));
}

// ── Run the agent ────────────────────────────────────────────────────────
$lastRun = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send') {
    if (!csrf_verify()) {
        set_flash('error', 'Your session expired — send the message again.');
        redirect(url('ai-agent'));
    }
    $lastRun = AIAgent::run($userId, (string)($_POST['message'] ?? ''));
    // Mutating proposals wait for the 1-click confirmation below.
    $_SESSION['agent_pending_actions'] = array_values((array)($lastRun['pending_actions'] ?? []));
    if (($lastRun['success'] ?? false) === true) {
        set_flash('success', 'Agent run completed (' . (int)$lastRun['tool_runs'] . ' tool call' . ((int)$lastRun['tool_runs'] === 1 ? '' : 's') . ').');
    } else {
        set_flash('error', (string)($lastRun['error'] ?? 'The agent run failed.'));
    }
    redirect(url('ai-agent') . '#run-' . ($lastRun['run_id'] ?? ''));
}

// ── 1-click confirmation of a proposed mutating action ───────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_pending') {
    if (!csrf_verify()) {
        set_flash('error', 'Your session expired — the action was NOT executed. Review the proposal and confirm again.');
        redirect(url('ai-agent'));
    }
    $pending = (array)($_SESSION['agent_pending_actions'] ?? []);
    $idx = max(0, (int)($_POST['pending_index'] ?? 0));
    $proposal = $pending[$idx] ?? null;
    unset($pending[$idx]);
    $_SESSION['agent_pending_actions'] = array_values($pending);
    if (!is_array($proposal) || trim((string)($proposal['tool'] ?? '')) === '') {
        set_flash('error', 'No pending agent action to confirm (it may have expired). Ask the agent again.');
        redirect(url('ai-agent'));
    }
    $result = AgentTools::execute($userId, (string)$proposal['tool'], (array)($proposal['input'] ?? []), 'confirmed-' . bin2hex(random_bytes(4)));
    if (($result['success'] ?? false) === true) {
        set_flash('success', 'Confirmed and executed: ' . $proposal['tool'] . ' — ' . (string)($result['data']['note'] ?? 'done (queued where applicable).'));
    } else {
        set_flash('error', 'Confirmed action refused: ' . (string)($result['error'] ?? 'execution failed'));
    }
    redirect(url('ai-agent'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'discard_pending') {
    if (csrf_verify()) {
        $_SESSION['agent_pending_actions'] = [];
        set_flash('success', 'Pending agent action discarded — nothing was executed.');
    }
    redirect(url('ai-agent'));
}

$policy = AgentTools::policyFor($userId);
$history = db()->fetchAll(
    "SELECT * FROM agent_runs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 12",
    [$userId]
);
$history = array_reverse($history); // oldest first for chat flow

/** Render the agent's widget-tag answer with pure CSS/HTML (no fake data). */
$renderAnswer = static function (string $answer): string {
    $escape = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $out = '';
    $lines = preg_split('/\r\n|\r|\n/', $answer);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/^\[METRICS:(.+)\]$/', $line, $m)) {
            $out .= '<div style="display:flex;gap:10px;flex-wrap:wrap;margin:10px 0">';
            foreach (explode('|', $m[1]) as $card) {
                $parts = explode(':', $card, 4);
                if (count($parts) >= 2) {
                    $out .= '<div style="flex:1;min-width:130px;background:var(--ui-surface);border:1px solid var(--ui-border);border-radius:10px;padding:10px 12px">'
                        . '<div style="font-size:11px;color:var(--ui-fg2)">' . $escape($parts[0]) . '</div>'
                        . '<div style="font-size:17px;font-weight:700;color:var(--ui-fg)">' . $escape($parts[1]) . '</div>'
                        . (isset($parts[2]) && $parts[2] !== '' ? '<div style="font-size:11px;color:var(--ui-fg2)">' . $escape($parts[2]) . '</div>' : '')
                        . '</div>';
                }
            }
            $out .= '</div>';
        } elseif (preg_match('/^\[CHART:(bar|doughnut):([^:]+):(.+)\]$/', $line, $m)) {
            $out .= '<div style="background:var(--ui-surface);border:1px solid var(--ui-border);border-radius:10px;padding:12px 14px;margin:10px 0">'
                . '<div style="font-size:12px;font-weight:600;color:var(--ui-fg);margin-bottom:8px">' . $escape($m[2]) . '</div>';
            $max = 0.0;
            $items = [];
            foreach (explode(',', $m[3]) as $slice) {
                $kv = explode(':', $slice, 2);
                if (count($kv) === 2 && is_numeric(trim($kv[1]))) {
                    $items[] = [trim($kv[0]), (float)trim($kv[1])];
                    $max = max($max, (float)trim($kv[1]));
                }
            }
            if ($max > 0 && $m[1] === 'bar') {
                foreach ($items as [$label, $value]) {
                    $pct = round(($value / $max) * 100);
                    $out .= '<div style="display:flex;align-items:center;gap:8px;margin:4px 0">'
                        . '<span style="flex:0 0 40%;font-size:12px;color:var(--ui-fg2);text-align:right">' . $escape($label) . '</span>'
                        . '<span style="flex:1;background:var(--ui-main);border-radius:4px;height:10px;width:' . $pct . '%;min-width:4px"></span>'
                        . '<span style="font-size:12px;color:var(--ui-fg)">' . $escape(rtrim(rtrim((string)$value, '0'), '.')) . '</span></div>';
                }
            } else {
                foreach ($items as [$label, $value]) {
                    $out .= '<div style="display:flex;justify-content:space-between;font-size:12px;color:var(--ui-fg2);margin:2px 0"><span>' . $escape($label) . '</span><span style="color:var(--ui-fg)">' . $escape((string)$value) . '</span></div>';
                }
            }
            $out .= '</div>';
        } elseif (preg_match('/^\[STEPS:(.+)\]$/', $line, $m)) {
            $out .= '<ol style="margin:10px 0;padding-left:20px;font-size:13px;color:var(--ui-fg)">';
            foreach (explode('|', $m[1]) as $step) {
                $parts = explode(':', $step, 3);
                if (count($parts) >= 2) {
                    $out .= '<li style="margin:6px 0"><strong>' . $escape($parts[1]) . '</strong>'
                        . (isset($parts[2]) && $parts[2] !== '' ? '<br><span style="color:var(--ui-fg2);font-size:12px">' . $escape($parts[2]) . '</span>' : '')
                        . '</li>';
                }
            }
            $out .= '</ol>';
        } elseif (preg_match('/^\[ACTION:([^:]+):([^:]+):([^\]]+)\]$/', $line, $m)) {
            $out .= '<a href="' . $escape(url($m[2])) . '" class="btn btn-sm btn-main-600" style="margin:4px 6px 4px 0"><i class="ph ' . $escape($m[3]) . '"></i> ' . $escape($m[1]) . '</a>';
        } else {
            $safe = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $line);
            $safe = preg_replace('/^#{1,4}\s*/', '', $safe);
            $out .= '<p style="margin:8px 0;font-size:13px;color:var(--ui-fg);line-height:1.55">' . $safe . '</p>';
        }
    }
    return $out;
};

require_once __DIR__ . '/includes/app_header.php';
?>

<h1 class="page-title">AI Agent</h1>
<p class="page-subtitle">An assistant that acts on your account through real tools — it can read your campaigns and posts, queue posts, pause campaigns and lower budgets. It can never launch a campaign or raise spend.</p>

<?php if ($flash = get_flash('success')): ?><div class="alert alert-success" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php if ($flash = get_flash('error')): ?><div class="alert alert-danger" role="alert"><?= e($flash) ?></div><?php endif; ?>

<div style="display:grid;grid-template-columns:2fr 1fr;gap:22px;align-items:start">

    <div>
        <div class="card-dark" style="max-height:560px;overflow-y:auto;display:flex;flex-direction:column;gap:14px">
            <?php if ($history === []): ?>
                <div style="text-align:center;padding:36px 16px">
                    <i class="ph ph-robot" style="font-size:40px;opacity:.5"></i>
                    <h5 style="margin:12px 0 6px">No agent runs yet</h5>
                    <p class="text-white-50" style="font-size:13px;margin-bottom:0">Try: “Summarise my campaign performance and pause anything burning budget with no conversions.”</p>
                </div>
            <?php else: ?>
                <?php foreach ($history as $run): ?>
                    <div id="run-<?= e((string)($run['id'] ?? '')) ?>" style="border:1px solid var(--ui-border);border-radius:12px;padding:14px 16px;background:var(--ui-surface)">
                        <div style="font-size:13px;color:var(--ui-fg);margin-bottom:8px">
                            <i class="ph ph-user" style="opacity:.6"></i> <?= e(mb_substr((string)($run['message'] ?? ''), 0, 300)) ?>
                        </div>
                        <div style="border-left:2px solid var(--ui-main);padding-left:12px">
                            <?= $renderAnswer((string)($run['final_answer'] ?? '')) ?>
                        </div>
                        <div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:10px;font-size:11px;color:var(--ui-fg2)">
                            <span><i class="ph ph-cpu"></i> <?= e((string)($run['provider'] ?? '—')) ?>/<?= e((string)($run['model'] ?? '—')) ?></span>
                            <span><i class="ph ph-wrench"></i> <?= (int)($run['tool_calls'] ?? 0) ?> tool call<?= (int)($run['tool_calls'] ?? 0) === 1 ? '' : 's' ?></span>
                            <span><i class="ph ph-clock"></i> <?= e(!empty($run['created_at']) ? date('j M H:i', strtotime((string)$run['created_at'])) : '') ?></span>
                            <?php if (($run['status'] ?? '') !== 'completed'): ?>
                                <span style="color:#f87171"><i class="ph ph-warning"></i> <?= e((string)$run['status']) ?><?= ($run['error'] ?? '') !== '' && $run['error'] !== null ? ': ' . e(mb_substr((string)$run['error'], 0, 80)) : '' ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php $pendingActions = (array)($_SESSION['agent_pending_actions'] ?? []); ?>
        <?php foreach ($pendingActions as $pIdx => $proposal): ?>
        <div class="card-dark" style="margin-top:14px;border:1px solid var(--accent)">
            <div style="font-weight:700;color:var(--fg)"><i class="ph ph-hand-pointing"></i> Confirm agent action</div>
            <div style="font-size:13px;color:var(--fg2);margin:8px 0">
                The agent proposed: <strong style="color:var(--fg)"><?= e((string)($proposal['tool'] ?? '')) ?></strong>
                with <?= e(json_encode($proposal['input'] ?? [])) ?>.
                Nothing has been executed yet. Confirming runs it through the same executor policy checks and logs it to your audit trail.
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
                <form method="POST" action="<?= url('ai-agent') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="confirm_pending">
                    <input type="hidden" name="pending_index" value="<?= (int)$pIdx ?>">
                    <button type="submit" class="btn-accent btn-sm"><i class="ph ph-check"></i> Confirm &amp; execute</button>
                </form>
                <form method="POST" action="<?= url('ai-agent') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="discard_pending">
                    <button type="submit" class="btn-outline-dark btn-sm">Discard all pending</button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>

        <form method="POST" action="<?= url('ai-agent') ?>" class="card-dark" style="margin-top:14px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="send">
            <label class="form-label" for="agent_message">Tell the agent what to do</label>
            <textarea id="agent_message" name="message" rows="3" class="form-control" required
                      placeholder="e.g. Which campaigns spent the most this week? Pause any that have zero conversions."></textarea>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-top:10px">
                <span style="font-size:12px;color:var(--ui-fg2)">1 AI credit per run · actions are queued and logged</span>
                <button type="submit" class="btn-accent"><i class="ph ph-paper-plane-tilt"></i> Run agent</button>
            </div>
        </form>
    </div>

    <div style="display:flex;flex-direction:column;gap:14px">
        <div class="card-dark">
            <h5 style="margin-bottom:6px"><i class="ph ph-shield-check" style="margin-right:6px"></i>Autonomy policy</h5>
            <p style="font-size:12px;color:var(--ui-fg2);margin-bottom:12px">The executor enforces these on every tool call — unchecking removes the ability, not just the button.</p>
            <form method="POST" action="<?= url('ai-agent') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="policy">
                <?php
                $policyFields = [
                    'allow_posting'         => 'Create and schedule posts',
                    'allow_campaign_pause'  => 'Pause campaigns (stops spend)',
                    'allow_budget_decrease' => 'Lower campaign budgets',
                    'allow_resume'          => 'Resume campaigns (restarts spend)',
                ];
                foreach ($policyFields as $key => $label): ?>
                    <label style="display:flex;gap:10px;align-items:flex-start;font-size:13px;color:var(--ui-fg);margin-bottom:10px">
                        <input type="checkbox" name="<?= e($key) ?>" <?= !empty($policy[$key]) ? 'checked' : '' ?> style="margin-top:3px">
                        <span><?= e($label) ?></span>
                    </label>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-sm btn-outline-light" style="width:100%">Save policy</button>
            </form>
        </div>

        <div class="card-dark">
            <h5 style="margin-bottom:10px"><i class="ph ph-list-checks" style="margin-right:6px"></i>What the agent can do</h5>
            <?php foreach ([
                'Read your connected accounts, posts, campaigns and wallet',
                'Queue posts (published by the worker in about a minute)',
                'Pause campaigns and lower budgets (protective moves)',
                'Refuse everything else — launching and raising spend are impossible by design',
            ] as $cap): ?>
                <div style="font-size:12.5px;color:var(--ui-fg2);margin:6px 0"><i class="ph ph-check" style="color:var(--ui-main)"></i> <?= e($cap) ?></div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<style>
@media(max-width:991.98px){div[style*="grid-template-columns:2fr 1fr"]{grid-template-columns:1fr !important}}
</style>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
