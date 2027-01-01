<?php declare(strict_types=1);

$pageTitle = 'Developer API Documentation (A–Z) — Adsbooster.net';
$pageDescription = 'Comprehensive reference manual for integrating Adsbooster REST API v1, multi-network social posting, ad campaigns, and webhooks.';
require_once __DIR__ . '/includes/app_header.php';
?>

<style>
.dev-doc-nav {
    position: sticky;
    top: 90px;
}
.dev-doc-nav a {
    color: #94a3b8;
    text-decoration: none;
    display: block;
    padding: 6px 12px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 500;
    transition: all 0.2s ease;
}
.dev-doc-nav a:hover, .dev-doc-nav a.active {
    color: #c4f000;
    background: rgba(196, 240, 0, 0.08);
}
.method-pill {
    font-size: 11px;
    font-weight: 800;
    padding: 4px 8px;
    border-radius: 6px;
    letter-spacing: 0.5px;
}
.method-get { background: rgba(56, 189, 248, 0.15); color: #38bdf8; }
.method-post { background: rgba(34, 197, 94, 0.15); color: #22c55e; }
.method-delete { background: rgba(239, 68, 68, 0.15); color: #ef4444; }
.code-block {
    background: #060910 !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    border-radius: 10px;
    padding: 16px;
    font-family: 'Fira Code', 'Courier New', monospace;
    font-size: 12.5px;
    color: #e2e8f0;
    position: relative;
    overflow-x: auto;
}
.copy-btn {
    position: absolute;
    top: 8px;
    right: 8px;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.15);
    color: #94a3b8;
    border-radius: 6px;
    font-size: 11px;
    padding: 3px 8px;
    cursor: pointer;
    transition: all 0.2s ease;
}
.copy-btn:hover {
    color: #fff;
    background: rgba(255, 255, 255, 0.15);
}
</style>

<div class="w-100">
    <div class="page-header d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
        <div>
            <h1 class="page-title mb-1">
                <i class="ph-bold ph-code text-accent me-2"></i> Developer Documentation &amp; REST API (A–Z)
            </h1>
            <p class="page-subtitle mb-0">Build automated workflows, publish posts live to connected social networks, manage ad budgets, and receive signed webhooks.</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('api-settings') ?>" class="btn btn-accent btn-sm rounded-pill px-3">
                <i class="ph ph-key me-1"></i> Developer Console
            </a>
            <a href="<?= url('status') ?>" class="btn btn-outline-light btn-sm rounded-pill px-3">
                <i class="ph ph-activity me-1"></i> System Status
            </a>
        </div>
    </div>

    <div class="row g-4">
        <!-- Sidebar Navigation (Sticky) -->
        <div class="col-lg-3 d-none d-lg-block">
            <div class="card-dark p-3 rounded-4 dev-doc-nav" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="text-white-50 font-size-11 fw-bold text-uppercase px-2 mb-2">Getting Started</div>
                <a href="#quickstart">Overview &amp; Base URL</a>
                <a href="#authentication">Unified API Key Auth</a>
                <a href="#ratelimits">Rate Limits (60 req/min)</a>
                <a href="#credits">Credits &amp; Billing</a>
                <a href="#webhooks">Webhooks &amp; Signatures</a>
                <a href="#gateway-connections">Gateway Connections</a>
                
                <div class="text-white-50 font-size-11 fw-bold text-uppercase px-2 mt-3 mb-2">Endpoint Reference</div>

                <a href="#ep-credits">1. Balances &amp; Wallet</a>
                <a href="#ep-campaigns">2. Ad Campaigns</a>
                <a href="#ep-posts">3. Multi-Network Social Posts</a>
                <a href="#ep-directory">4. Verified Directory &amp; Leads</a>
                <a href="#ep-reviews">5. Platform Reviews &amp; Ratings</a>
                                <a href="#ep-webhooks">6. Webhooks Management</a><a href="#ep-public-analytics">7. Public Analytics Feed</a>

                <div class="text-white-50 font-size-11 fw-bold text-uppercase px-2 mt-3 mb-2">Client SDKs</div>
                <a href="#guides">Step-by-Step Guides (5)</a>
                <a href="#errors">Errors &amp; Troubleshooting</a>
                <a href="#js-sdk">JavaScript SDK (Node & Browser)</a>
                <a href="#sdks">cURL, JavaScript, Python, PHP</a>
            </div>
        </div>

        <!-- Main Documentation Body -->
        <div class="col-lg-9">

            <!-- Section: Overview & Base URL -->
            <div id="quickstart" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-2">Getting Started with Adsbooster API v1</h3>
                <p class="text-white-50 font-size-14 mb-3" style="color:#cbd5e1 !important;">
                    The Adsbooster API provides programmatic access to our autonomous ad scaling engine, multi-channel social posting suite, and local verified business directory. All requests require HTTPS and return standard JSON payloads.
                </p>

                <div class="d-flex align-items-center justify-content-between p-3 rounded-3 flex-wrap gap-2 mb-2" style="background:#060910;border:1px solid rgba(255,255,255,0.08);">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-main-600 bg-opacity-20 text-main-600 border border-main-600 border-opacity-30 rounded-pill px-2 font-size-11">Production Base URL</span>
                        <code class="text-accent fw-bold font-size-14"><?= BASE_URL ?>/api/v1</code>
                    </div>
                    <span class="text-white-50 font-size-12">Format: JSON / UTF-8</span>
                </div>
            </div>

            <!-- Section: Authentication -->
            <div id="authentication" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-2">
                    <i class="ph-bold ph-shield-check text-accent me-1"></i> Single Master API Key Protection
                </h3>
                <p class="text-white-50 font-size-14 mb-3" style="color:#cbd5e1 !important;">
                    Adsbooster uses a single unified Master API Key for ad campaigns, social publishing, text-based AI features, and directory APIs. You can pass your key using either of these three secure formats:
                </p>

                <div class="code-block mb-3">
                    <button class="copy-btn" onclick="navigator.clipboard.writeText('X-API-Key: adsb_live_your_api_key_here')">Copy</button>
# Option 1: Custom Header (Recommended)
X-API-Key: adsb_live_your_api_key_here

# Option 2: Standard Bearer Token
Authorization: Bearer adsb_live_your_api_key_here

# Option 3 (legacy, HTTPS only — rejected over HTTP 400): Query Parameter
GET <?= BASE_URL ?>/api/v1/credits.php?api_key=adsb_live_your_api_key_here
                </div>
                <div class="p-3 rounded-3" style="background:rgba(200,255,0,0.05);border:1px solid rgba(200,255,0,0.2);">
                    <span class="text-accent fw-bold font-size-13">Security Note:</span>
                    <span class="text-white-50 font-size-13">Your API key is hashed with SHA-256 in our database. If an API key is compromised, you can revoke and regenerate it instantly from your <a href="<?= url('api-settings') ?>" class="text-accent text-decoration-none hover-underline">API Settings</a> console.</span>
                </div>
            </div>

            <!-- Section: Rate Limits -->
            <div id="ratelimits" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-2">
                    <i class="ph-bold ph-gauge text-accent me-1"></i> Rate Limiting &amp; HTTP Headers
                </h3>
                <p class="text-white-50 font-size-14 mb-3" style="color:#cbd5e1 !important;">
                    To guarantee platform stability and prevent abuse, API requests are governed by a <strong>60 requests per minute</strong> sliding window. Standard rate-limit headers are returned on every single API response:
                </p>

                <div class="table-responsive mb-3">
                    <table class="table table-dark table-bordered border-secondary border-opacity-15 font-size-13 mb-0">
                        <thead>
                            <tr>
                                <th>Header</th>
                                <th>Description</th>
                                <th>Example</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><code>X-RateLimit-Limit</code></td>
                                <td>Maximum permitted requests per minute</td>
                                <td class="text-accent">60</td>
                            </tr>
                            <tr>
                                <td><code>X-RateLimit-Remaining</code></td>
                                <td>Remaining quota in the current 60-second window</td>
                                <td class="text-accent">58</td>
                            </tr>
                            <tr>
                                <td><code>X-RateLimit-Reset</code></td>
                                <td>Unix timestamp when the quota resets</td>
                                <td class="text-accent"><?= time() + 45 ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p class="text-white-50 font-size-13 mb-0" style="color:#cbd5e1 !important;">
                    When your quota is exceeded, the server returns <code>HTTP 429 Too Many Requests</code> with a <code>Retry-After</code> header indicating seconds to wait.
                </p>
            </div>

            <!-- Section: Credits & Billing Economics -->
            <div id="credits" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-2">
                    <i class="ph-bold ph-coins text-accent me-1"></i> Credits &amp; Billing Economics
                </h3>
                <p class="text-white-50 font-size-14 mb-3" style="color:#cbd5e1 !important;">
                    Two independent credit wallets power the platform. They never mix and both are visible live on <code>GET /api/v1/credits.php</code>.
                </p>
                <div class="table-responsive mb-3">
                    <table class="table table-dark table-bordered border-secondary border-opacity-15 font-size-13 mb-0">
                        <thead>
                            <tr><th>Wallet</th><th>Unit</th><th>Exchange rate</th><th>Consumed by</th></tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><code>ad_credits</code></td>
                                <td class="text-accent">USD ad spend</td>
                                <td><code>1 ad credit = $1.00 USD</code> of delivered media budget</td>
                                <td>Paid campaigns via the Zernio Ads Engine; campaign launch fees</td>
                            </tr>
                            <tr>
                                <td><code>ai_credits</code></td>
                                <td class="text-accent">AI operations</td>
                                <td><code>100 AI credits = $1.00 USD</code></td>
                                <td>AI script: <code>1 AI credit</code> per generation</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-white-50 font-size-13 mb-0" style="color:#cbd5e1 !important;">
                    Top-ups and plans are billed through the configured payment gateways (Flutterwave live on this deployment; Paystack activates automatically once its keys are added). Prices in the pricing table are USD-canonical and converted for display in NGN using the live rate.
                </p>
            </div>

            <!-- Section: Webhooks -->
            <div id="webhooks" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-2">
                    <i class="ph-bold ph-webhooks-logo text-accent me-1"></i> Webhooks &amp; HMAC Signature Verification
                </h3>
                <p class="text-white-50 font-size-14 mb-3" style="color:#cbd5e1 !important;">
                    Adsbooster dispatches real-time webhook events to your server when campaigns are updated, posts are published live, or ad spend milestones are reached. Every webhook contains an <code>X-Adsbooster-Signature</code> header generated using HMAC-SHA256.
                </p>

                <p class="text-white-50 font-size-13 mb-2">Events currently dispatched: <code>campaign.status_changed</code>, <code>post.published</code>, <code>payment.completed</code>.</p>

                <div class="code-block mb-3">
// PHP Example: Verifying Webhook Signatures (header format: sha256=<hex>)
$rawBody      = file_get_contents('php://input');           // RAW body — never $_POST
$signature    = $_SERVER['HTTP_X_ADSBOOSTER_SIGNATURE'] ?? '';
$secret       = 'whsec_your_webhook_signing_secret';

// Header value is "sha256=<hex>" — strip the prefix before comparing
$signature = preg_replace('/^sha256=/', '', $signature);
$expected  = hash_hmac('sha256', $rawBody, $secret);

if (!hash_equals($expected, $signature)) {
    http_response_code(401);
    exit('Invalid Webhook Signature');
}
$event = json_decode($rawBody, true);
// switch ($event['event_type']) { case 'post.published': ... }
                </div>

                <p class="text-white-50 font-size-13 mb-2">Node.js / Express receiver — mount the <code>express.raw()</code> middleware <em>before</em> any JSON body parser so the HMAC is computed over the exact bytes:</p>
                <div class="code-block mb-0">
// Express Example: raw-body capture + sha256= HMAC verification
const express = require('express');
const crypto  = require('crypto');
const app     = express();

app.post('/adsbooster/webhook',
  express.raw({ type: '*/*' }),                       // raw Buffer, NOT json
  (req, res) => {
    const header = req.get('X-Adsbooster-Signature') || '';
    if (!header.startsWith('sha256=')) {
      return res.status(401).send('Missing signature scheme');
    }

    const expected = crypto
      .createHmac('sha256', process.env.ADSBOOSTER_WEBHOOK_SECRET)
      .update(req.body)                               // Buffer — raw bytes
      .digest('hex');

    const received = header.slice('sha256='.length);
    const ok = expected.length === received.length &&
               crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(received));
    if (!ok) return res.status(401).send('Invalid signature');

    const event = JSON.parse(req.body.toString('utf8'));
    switch (event.event_type) {
      case 'campaign.status_changed': /* ... */ break;
      case 'post.published':          /* ... */ break;
      case 'payment.completed':       /* ... */ break;
    }
    res.json({ received: true });
  }
);

app.listen(3000);
                </div>
            </div>

            <!-- Section: Gateway Account Connections & Platform Routing -->
            <div id="gateway-connections" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                    <h3 class="text-white fw-bold h5 mb-0">
                        <i class="ph-bold ph-link text-accent me-1"></i> Gateway Account Connections &amp; Platform Routing
                    </h3>
                    <span class="badge bg-main-600 bg-opacity-15 text-main-600 border border-main-600 border-opacity-30 rounded-pill px-2 py-0 font-size-11 fw-bold">Dual Gateway · Live</span>
                </div>
                <p class="text-white-50 font-size-14 mb-3" style="color:#cbd5e1 !important;">
                    Adsbooster routes <strong class="text-white">100% of external platform traffic through a single unified gateway</strong>. No direct platform authorization codes are exchanged and <strong class="text-white">no direct platform access tokens are stored</strong>. Organic channels (Facebook, Instagram, TikTok, X, LinkedIn, Pinterest, YouTube, Google Calendar/Business) and paid ad accounts (Meta Ads, TikTok Ads, Google Ads &amp; PMax, Snapchat) both connect through the <code class="text-accent">Zernio</code> API (V2). Connection journeys start from <code class="text-accent"><?= BASE_URL ?>/social-connect.php</code> (or <code><?= BASE_URL ?>/oauth-callback.php?platform=X</code>, which transparently redirects to the correct gateway).
                </p>

                <!-- Gateway Callback Landing URIs -->
                <div class="d-flex align-items-center justify-content-between p-3 rounded-3 flex-wrap gap-2 mb-4" style="background:#060910;border:1px solid rgba(255,255,255,0.08);">
                    <div>
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase">Gateway Callback Landing URIs</div>
                        <code class="text-accent fw-bold font-size-14"><?= BASE_URL ?>/dashboard.php?action=social_connected</code>
                        <span class="text-white-50 font-size-11 mx-2">·</span>
                        <code class="text-accent fw-bold font-size-14"><?= BASE_URL ?>/dashboard.php?action=zernio_connected</code>
                    </div>
                    <button class="btn btn-outline-light btn-sm rounded-pill font-size-12 px-3" onclick="navigator.clipboard.writeText('<?= BASE_URL ?>/dashboard.php?action=social_connected')">
                        <i class="ph ph-copy me-1"></i> Copy Organic Callback
                    </button>
                </div>

                <!-- Platform Details Cards/Table -->
                <div class="table-responsive">
                    <table class="table table-dark align-middle mb-0" style="background:transparent; border-color: rgba(255,255,255,0.08);">
                        <thead>
                            <tr style="border-bottom: 1px solid rgba(255,255,255,0.12); font-size:11px; text-transform:uppercase; color:#94a3b8;">
                                <th style="width:180px;">Platform</th>
                                <th>Gateway &amp; Connect Endpoint</th>
                                <th>Configuration</th>
                                <th style="width:170px;">Provisioned By</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- Organic Engine (Zernio): Meta / Facebook / Instagram -->
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div style="width:28px;height:28px;border-radius:6px;background:rgba(24,119,242,0.15);display:flex;align-items:center;justify-content:center;color:#1877F2;">
                                            <i class="ph-bold ph-facebook-logo font-size-16"></i>
                                        </div>
                                        <div>
                                            <div class="text-white fw-bold font-size-13">Meta (Facebook &amp; Instagram) — Organic</div>
                                            <div class="text-white-50 font-size-11">via Zernio Gateway</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <code class="text-accent font-size-12" style="background:#060910;padding:4px 8px;border-radius:6px;border:1px solid rgba(255,255,255,0.08);">ThirdPartyGateway::getOrganicConnectUrl($userId, 'facebook')</code>
                                        <button class="btn btn-outline-light btn-sm p-1 px-2 font-size-11" onclick="navigator.clipboard.writeText('<?= BASE_URL ?>/social-connect.php')" title="Copy URI"><i class="ph ph-copy"></i></button>
                                    </div>
                                    <div class="text-white-50 font-size-11 mt-1">Callback landing: <code><?= BASE_URL ?>/dashboard.php?action=social_connected</code></div>
                                    <div class="text-white-50 font-size-11 mt-1">Instagram key: <code>instagram</code> · Legacy URI <code><?= BASE_URL ?>/oauth-callback.php?platform=instagram</code> auto-redirects here.</div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/social-connect.php" class="text-white font-size-12 text-decoration-none hover-underline d-inline-flex align-items-center gap-1">
                                        Channel Connections <i class="ph ph-arrow-square-out font-size-10"></i>
                                    </a>
                                    <div class="text-white-50 font-size-11">No per-platform developer app required — Zernio provisions profiles, tokens &amp; token refresh.</div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary font-size-10" style="white-space:normal;line-height:1.4;">zernio · organic_profile — no direct platform tokens stored</span>
                                </td>
                            </tr>

                            <!-- TikTok: organic via Zernio (ads via Zernio) -->
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div style="width:28px;height:28px;border-radius:6px;background:rgba(0,242,254,0.15);display:flex;align-items:center;justify-content:center;color:#00f2fe;">
                                            <i class="ph-bold ph-tiktok-logo font-size-16"></i>
                                        </div>
                                        <div>
                                            <div class="text-white fw-bold font-size-13">TikTok for Business</div>
                                            <div class="text-white-50 font-size-11">Organic publishing · via Zernio</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <code class="text-accent font-size-12" style="background:#060910;padding:4px 8px;border-radius:6px;border:1px solid rgba(255,255,255,0.08);">ThirdPartyGateway::getOrganicConnectUrl($userId, 'tiktok')</code>
                                        <button class="btn btn-outline-light btn-sm p-1 px-2 font-size-11" onclick="navigator.clipboard.writeText('<?= BASE_URL ?>/social-connect.php')" title="Copy URI"><i class="ph ph-copy"></i></button>
                                    </div>
                                    <div class="text-white-50 font-size-11 mt-1">Callback landing: <code><?= BASE_URL ?>/dashboard.php?action=social_connected</code></div>
                                    <div class="text-white-50 font-size-11 mt-1">TikTok <em>Ads</em> accounts route through the Zernio gateway instead — see Zernio rows below.</div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/social-connect.php" target="_blank" class="text-white font-size-12 text-decoration-none hover-underline d-inline-flex align-items-center gap-1">
                                        Channel Connections <i class="ph ph-arrow-square-out font-size-10"></i>
                                    </a>
                                    <div class="text-white-50 font-size-11">Scheduled organic posts dispatch via <code>createOrganicPost()</code>.</div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary font-size-10" style="white-space:normal;line-height:1.4;">zernio · organic_profile</span>
                                </td>
                            </tr>

                            <!-- Twitter / X: organic via Zernio -->
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div style="width:28px;height:28px;border-radius:6px;background:rgba(255,255,255,0.1);display:flex;align-items:center;justify-content:center;color:#fff;">
                                            <i class="ph-bold ph-x-logo font-size-16"></i>
                                        </div>
                                        <div>
                                            <div class="text-white fw-bold font-size-13">Twitter / X</div>
                                            <div class="text-white-50 font-size-11">Organic publishing · via Zernio</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <code class="text-accent font-size-12" style="background:#060910;padding:4px 8px;border-radius:6px;border:1px solid rgba(255,255,255,0.08);">ThirdPartyGateway::getOrganicConnectUrl($userId, 'twitter')</code>
                                        <button class="btn btn-outline-light btn-sm p-1 px-2 font-size-11" onclick="navigator.clipboard.writeText('<?= BASE_URL ?>/social-connect.php')" title="Copy URI"><i class="ph ph-copy"></i></button>
                                    </div>
                                    <div class="text-white-50 font-size-11 mt-1">Callback landing: <code><?= BASE_URL ?>/dashboard.php?action=social_connected</code></div>
                                    <div class="text-white-50 font-size-11 mt-1">Legacy key <code>?platform=x</code> is accepted by the <code>oauth-callback.php</code> shim.</div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/social-connect.php" target="_blank" class="text-white font-size-12 text-decoration-none hover-underline d-inline-flex align-items-center gap-1">
                                        Channel Connections <i class="ph ph-arrow-square-out font-size-10"></i>
                                    </a>
                                    <div class="text-white-50 font-size-11">Posts schedule through <code>SocialPostEngine</code> &rarr; Zernio.</div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary font-size-10" style="white-space:normal;line-height:1.4;">zernio · organic_profile</span>
                                </td>
                            </tr>

                            <!-- LinkedIn: organic via Zernio -->
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div style="width:28px;height:28px;border-radius:6px;background:rgba(10,102,194,0.15);display:flex;align-items:center;justify-content:center;color:#0A66C2;">
                                            <i class="ph-bold ph-linkedin-logo font-size-16"></i>
                                        </div>
                                        <div>
                                            <div class="text-white fw-bold font-size-13">LinkedIn</div>
                                            <div class="text-white-50 font-size-11">Organic publishing · via Zernio</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <code class="text-accent font-size-12" style="background:#060910;padding:4px 8px;border-radius:6px;border:1px solid rgba(255,255,255,0.08);">ThirdPartyGateway::getOrganicConnectUrl($userId, 'linkedin')</code>
                                        <button class="btn btn-outline-light btn-sm p-1 px-2 font-size-11" onclick="navigator.clipboard.writeText('<?= BASE_URL ?>/social-connect.php')" title="Copy URI"><i class="ph ph-copy"></i></button>
                                    </div>
                                    <div class="text-white-50 font-size-11 mt-1">Callback landing: <code><?= BASE_URL ?>/dashboard.php?action=social_connected</code></div>
                                    <div class="text-white-50 font-size-11 mt-1">Pinterest &amp; YouTube follow the same pattern (<code>'pinterest'</code>, <code>'youtube'</code> platform keys).</div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/social-connect.php" target="_blank" class="text-white font-size-12 text-decoration-none hover-underline d-inline-flex align-items-center gap-1">
                                        Channel Connections <i class="ph ph-arrow-square-out font-size-10"></i>
                                    </a>
                                    <div class="text-white-50 font-size-11">Unlimited connected profiles — managed entirely by the gateway.</div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary font-size-10" style="white-space:normal;line-height:1.4;">zernio · organic_profile</span>
                                </td>
                            </tr>

                            <!-- Google: Calendar/Business via Zernio · Ads via Zernio · Sign-in identity direct -->
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div style="width:28px;height:28px;border-radius:6px;background:rgba(66,133,244,0.15);display:flex;align-items:center;justify-content:center;color:#4285F4;">
                                            <i class="ph-bold ph-google-logo font-size-16"></i>
                                        </div>
                                        <div>
                                            <div class="text-white fw-bold font-size-13">Google Cloud &amp; Ads</div>
                                            <div class="text-white-50 font-size-11">Calendar/Business + Ads · Zernio</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <code class="text-accent font-size-12" style="background:#060910;padding:4px 8px;border-radius:6px;border:1px solid rgba(255,255,255,0.08);">getOrganicConnectUrl($userId, 'google_calendar') / getZernioAdConnectUrl($userId, 'google')</code>
                                        <button class="btn btn-outline-light btn-sm p-1 px-2 font-size-11" onclick="navigator.clipboard.writeText('<?= BASE_URL ?>/social-connect.php')" title="Copy URI"><i class="ph ph-copy"></i></button>
                                    </div>
                                    <div class="text-white-50 font-size-11 mt-1">Calendar events sync via <code>createCalendarEvent()</code> / <code>deleteCalendarEvent()</code> (Zernio).</div>
                                    <div class="text-white-50 font-size-11 mt-1">Google Ads campaign launch &amp; PMax config flow through <code>launchPaidCampaign()</code> (Zernio).</div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/social-connect.php" target="_blank" class="text-white font-size-12 text-decoration-none hover-underline d-inline-flex align-items-center gap-1">
                                        Channel Connections <i class="ph ph-arrow-square-out font-size-10"></i>
                                    </a>
                                    <div class="text-white-50 font-size-11">Direct Google OAuth is retained only for "Sign in with Google" identity (<code>users.google_id</code>) via <code>modules/google_auth.php</code>.</div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary font-size-10" style="white-space:normal;line-height:1.4;">zernio (calendar/business + google_ads)</span>
                                </td>
                            </tr>

                            <!-- Zernio Ads Engine: all paid networks -->
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div style="width:28px;height:28px;border-radius:6px;background:rgba(103,232,102,0.15);display:flex;align-items:center;justify-content:center;color:#67e866;">
                                            <i class="ph-bold ph-megaphone font-size-16"></i>
                                        </div>
                                        <div>
                                            <div class="text-white fw-bold font-size-13">Zernio Ads Engine (13 networks)</div>
                                            <div class="text-white-50 font-size-11">All paid advertising · single Zernio API (api.zernio.com/v2)</div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <code class="text-accent font-size-12" style="background:#060910;padding:4px 8px;border-radius:6px;border:1px solid rgba(255,255,255,0.08);">ThirdPartyGateway::getZernioAdConnectUrl($userId, $network)</code>
                                        <button class="btn btn-outline-light btn-sm p-1 px-2 font-size-11" onclick="navigator.clipboard.writeText('<?= BASE_URL ?>/social-connect.php')" title="Copy URI"><i class="ph ph-copy"></i></button>
                                    </div>
                                    <div class="text-white-50 font-size-11 mt-1">Callback landing: <code><?= BASE_URL ?>/dashboard.php?action=zernio_connected</code></div>
                                    <div class="text-white-50 font-size-11 mt-1">Campaign lifecycle: <code>launchPaidCampaign()</code> &rarr; <code>setAdCampaignStatus()</code> pause/resume &rarr; <code>getCampaignMetrics()</code> (ROAS feeds the metrics cron). Launch and pause/resume run <strong>asynchronously</strong>: API/UI producers enqueue a <code>zernio_launch_ad</code> / <code>zernio_toggle_status</code> job (<code>AsyncQueue::push()</code>) and reply instantly; <code>cron/queue_worker.php</code> executes them out-of-band with exponential-backoff retries. Server-side conversions ship through <code>sendTrackingEvent()</code> (<code>POST /v2/tracking/events</code>, profileId + Idempotency-Key) and reach every ad account the profile routes website events to via forwarding rules created by <code>enableAdAccountRouting()</code>.</div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/social-connect.php" target="_blank" class="text-white font-size-12 text-decoration-none hover-underline d-inline-flex align-items-center gap-1">
                                        Channel Connections <i class="ph ph-arrow-square-out font-size-10"></i>
                                    </a>
                                    <div class="text-white-50 font-size-11">Ad accounts persist as <code>gateway_provider='zernio'</code>, <code>account_type='ad_account'</code>; campaigns store <code>zernio_campaign_id</code>.</div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary font-size-10" style="white-space:normal;line-height:1.4;">zernio · ad_account — no direct platform tokens stored</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="p-3 rounded-3 mt-3" style="background:rgba(56,189,248,0.05);border:1px solid rgba(56,189,248,0.2);">
                    <span class="text-info fw-bold font-size-13"><i class="ph-bold ph-info me-1"></i> Developer Tip:</span>
                    <span class="text-white-50 font-size-13">All account connections are initiated from <code><?= BASE_URL ?>/social-connect.php</code> (organic and ad accounts alike via Zernio) — no developer-portal app registration is needed on any social platform. The legacy <code><?= BASE_URL ?>/oauth-callback.php?platform=X</code> URI still works as a compatibility shim: it transparently redirects to the correct gateway connect URL. Direct developer-app keys (Meta/TikTok/Snapchat/Twitter/LinkedIn) are deprecated in <code>config/apikeys.php</code>; only <code>ZERNIO_API_KEY</code> is consumed. Organic channels come from Zernio's <code>POST /v2/connections</code> platform enum, ad networks from Zernio's <code>/v1/connect/{platform}/ads</code> (facebook, instagram, linkedin, tiktok, twitter, pinterest, googleads, redditads).</span>
                </div>
            </div>

            <!-- Endpoint 1: Balances & Wallet -->
            <div id="ep-credits" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">

                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="method-pill method-get">GET</span>
                    <code class="text-white fw-bold font-size-15">/api/v1/credits.php</code>
                </div>
                <p class="text-white-50 font-size-13 mb-3">Retrieve your real-time wallet balances, ad credits, AI credits, and active subscription plan.</p>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">cURL Request</div>
                        <div class="code-block">
curl -X GET "<?= BASE_URL ?>/api/v1/credits.php" \
  -H "X-API-Key: YOUR_API_KEY"
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Response (200 OK)</div>
                        <div class="code-block">
{
  "success": true,
  "user": {
    "id": 1,
    "name": "Admin User",
    "email": "admin@example.com",
    "plan_id": 2,
    "plan_expiry": "2027-02-01 00:00:00"
  },
  "balances": {
    "ad_credits_ngn": 250000.00,
    "ad_credits_usd": 161.29,
    "ai_credits": 480
  },
  "auto_refill": { "enabled": false, "threshold_ngn": 15500.00, "amount_ngn": 77500.00 },
  "recent_transactions": []
}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Endpoint 2: Ad Campaigns -->
            <div id="ep-campaigns" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                    <span class="method-pill method-post">POST</span>
                    <span class="method-pill method-get">GET</span>
                    <span class="method-pill method-post" style="background:rgba(234,179,8,0.15);color:#eab308;">PUT / PATCH</span>
                    <code class="text-white fw-bold font-size-15">/api/v1/campaigns.php</code>
                    <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25 rounded-pill px-2 py-0 font-size-11 ms-auto">Zernio Ads Engine</span>
                </div>
                <p class="text-white-50 font-size-13 mb-3">Launch paid advertising campaigns across Meta, TikTok, Google Ads, LinkedIn, Pinterest, X and Reddit Ads or trigger status updates (active / paused) synced with Zernio. Launches and toggles are queued — background workers apply them out-of-band on gateway confirmation.</p>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Create Campaign Payload (POST)</div>
                        <div class="code-block">
{
  "campaign_name": "Summer D2C Scale",
  "campaign_type": "meta",
  "budget_amount": 100.00,
  "objective": "traffic",
  "headline": "Upgrade Your Summer Wardrobe",
  "primary_text": "Shop premium organic cotton essentials today with 20% off.",
  "destination_url": "https://example.com/shop",
  "creative_media_url": "https://example.com/creative.jpg"
}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Response (202 Accepted — queued)</div>
                        <div class="code-block">
{
  "success": true,
  "message": "Campaign queued. Background workers are provisioning the launch via the Zernio Ads Gateway; the campaign becomes active when Zernio confirms it.",
  "job_id": 1234,
  "campaign_id": 42,
  "campaign": {
    "id": 42,
    "name": "Summer D2C Scale",
    "type": "meta",
    "budget_amount": 150000.00,
    "committed_ngn": 4500000.00,
    "status": "pending",
    "zernio_ad_account_id": "act_1"
  }
}
                        </div>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Pause / Resume Status (PUT /api/v1/campaigns.php?id=42)</div>
                        <div class="code-block">
{
  "status": "paused" // or "active"
}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Status Sync Response (200 OK)</div>
                        <div class="code-block">
{
  "success": true,
  "message": "Campaign status updated to 'paused' and synchronized with Zernio.",
  "campaign_id": 42,
  "status": "paused"
}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Endpoint 3: Social Posts -->
            <div id="ep-posts" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                    <span class="method-pill method-post">POST</span>
                    <span class="method-pill method-get">GET</span>
                    <span class="method-pill method-delete">DELETE</span>
                    <code class="text-white fw-bold font-size-15">/api/v1/posts.php</code>
                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 rounded-pill px-2 py-0 font-size-11 ms-auto">Zernio Gateway</span>
                </div>
                <p class="text-white-50 font-size-13 mb-3">Publish content live across connected channels (Meta, TikTok, Twitter/X, LinkedIn) or queue into the scheduling pipeline via Zernio.</p>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Schedule Post Payload (POST)</div>
                        <div class="code-block">
{
  "platform": "instagram",
  "caption": "Scaling brand revenue with @Adsbooster AI! 🚀 #Growth",
  "media_url": "https://example.com/asset.png",
  "media_type": "image",
  "scheduled_time": "<?= date('Y-m-d H:i:s', strtotime('+2 hours')) ?>"
}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Response (201 Created)</div>
                        <div class="code-block">
{
  "success": true,
  "message": "Post scheduled successfully via Zernio.",
  "post_id": 85,
  "gateway_post_id": null,
  "scheduled_time": "<?= date('Y-m-d H:i:s', strtotime('+2 hours')) ?>",
  "platform": "instagram"
}
                        </div>
                    </div>
                </div>
            </div>

            <div id="ep-directory" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="method-pill method-get">GET</span>
                    <span class="method-pill method-post">POST</span>
                    <code class="text-white fw-bold font-size-15">/api/v1/directory.php</code>
                </div>
                <p class="text-white-50 font-size-13 mb-3">Query verified local business listings, search by category or keyword, and publish new profiles.</p>

                <div class="code-block">
curl -X GET "<?= BASE_URL ?>/api/v1/directory.php?category=Retail&limit=5" \
  -H "X-API-Key: YOUR_API_KEY"
                </div>
            </div>

            <!-- Endpoint 6: Platform Reviews -->
            <div id="ep-reviews" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="method-pill method-get">GET</span>
                    <span class="method-pill method-post">POST</span>
                    <code class="text-white fw-bold font-size-15">/api/v1/reviews.php</code>
                </div>
                <p class="text-white-50 font-size-13 mb-3">Fetch verified reviews and ratings displayed across the platform homepage, or submit reviews (Pro members anytime; Free users after 5 days).</p>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Submit Review Payload</div>
                        <div class="code-block">
{
  "rating": 5,
  "title": "Unmatched ROAS Acceleration",
  "review_text": "One-click multi-network publishing through the Zernio gateway has eliminated creative fatigue for our agency.",
  "user_role": "Performance Agency Owner"
}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Response (201 Created)</div>
                        <div class="code-block">
{
  "success": true,
  "review_id": 14,
  "message": "Thank you! Your review has been published to the community."
}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Endpoint 7b: Public Aggregate Analytics (no auth) -->
            <div id="ep-public-analytics" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="method-pill method-get">GET</span>
                    <code class="text-white fw-bold font-size-15">/api/v1/public-analytics.php</code>
                    <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 rounded-pill px-2 py-0 font-size-11">No authentication</span>
                </div>
                <p class="text-white-50 font-size-13 mb-3">Authentication-free, read-only JSON feed of the <strong class="text-white">same live aggregate analytics</strong> the homepage achievements modal renders. Serves totals, performance ratios, a 14-day traffic trend, the campaign status mix and the platform mix. <strong class="text-white">Zero user-level data</strong> leaves the server through this endpoint.</p>

                <div class="row g-3 mb-1">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Limits &amp; CORS</div>
                        <div class="code-block">GET /api/v1/public-analytics.php?view=all

· GET / OPTIONS only (405 on other verbs)
· 30 requests / minute / IP  →  HTTP 429 + Retry-After
· X-RateLimit-Limit / X-RateLimit-Remaining headers
· Access-Control-Allow-Origin: *   (read-only, no credentials)
· Cache-Control: public, max-age=30</div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Response (200 OK) — illustrative values; every figure is computed live from the platform's own tables</div>
                        <div class="code-block">{
  "success": true,
  "generated": "2026-11-01T16:05:13+00:00",
  "homepage": {
    "campaigns": "1.2K", "users": "2.4K",
    "platforms": 6, "success_rate": "87%",
    "monitoring": "24/7"
  },
  "analytics": {
    "totals": { "campaigns": 1200, "impressions": 8400000,
                "clicks": 210000, "conversions": 12400 },
    "performance": { "ctr_pct": 2.5, "cvr_pct": 5.9 },
    "trend_14d": [ { "date": "2026-11-01", "impressions": 61200 } ],
    "campaign_status_mix": { "active": 320, "paused": 88 },
    "platform_mix": [ { "platform_name": "facebook", "accounts": 24 } ],
    "note": "Aggregate analytics only. No user-level data is exposed."
  }
}</div>
                    </div>
                </div>
                <div class="text-white-50 font-size-11">The <code>view</code> query parameter (<code>all</code> | <code>campaigns</code> | <code>users</code> | <code>platforms</code> | <code>success</code>) selects which sections the homepage modal focuses on; the payload itself is always the full safe aggregate set.</div>
            </div>

            <div id="ep-post-creator" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="method-pill method-post">POST</span>
                    <code class="text-white fw-bold font-size-15">/post-creator.php</code>
                    <span class="badge bg-warning bg-opacity-25 text-warning font-size-10">Session + CSRF</span>
                </div>
                <p class="text-white-50 font-size-13 mb-3">
                    AI content pipeline: Groq writes the caption and <code>publish_now</code> dispatches it live to every connected organic account (Facebook, Instagram, TikTok, Twitter/X, LinkedIn, Pinterest, YouTube) in a single request — all via the Zernio gateway. Snapchat and Google Ads are paid-only channels routed through the Zernio Ads engine.
                </p>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Generate an AI caption (text only, credits apply)</div>
                        <div class="code-block">action=generate_ai
csrf_token=…
ai_prompt=Write a launch caption for our
                     skincare drop
ai_platform=meta

→ { "success": true,
    "result": "Glass skin, zero filter…",
    "provider": "groq" }</div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Publish live to every connected channel</div>
                        <div class="code-block">action=publish_now
csrf_token=…
caption=New drop 🚀 link in bio #ad
platforms[]=meta&platforms[]=tiktok
existing_media_url=/uploads/posts/2026/12/abc123.mp4
media_type=video

→ "Live Post Published! Channels: Meta, TikTok"</div>
                    </div>
                </div>

                <div class="table-responsive mb-3">
                    <table class="table table-dark table-sm font-size-12 mb-0" style="border-color:rgba(255,255,255,.08);">
                        <thead><tr><th class="text-white-50">action</th><th class="text-white-50">Params</th><th class="text-white-50">What it does</th></tr></thead>
                        <tbody>
                            <tr><td><code>generate_ai</code></td><td><code>ai_prompt</code>, <code>ai_platform</code></td><td>Groq writes a platform-tuned caption (1 credit).</td></tr>
                            
                            <tr><td><code>publish_now</code></td><td><code>caption</code>, <code>platforms[]</code> (organic channels only), optional <code>existing_media_url</code> + <code>media_type</code> or a <code>media_upload</code> file</td><td><strong>Asynchronous</strong> multi-network dispatch through the Zernio Gateway: the request creates scheduled rows + <code>organic_publish_post</code> queue jobs (<code>AsyncQueue::push()</code>) and returns instantly; <code>cron/queue_worker.php</code> performs the actual dispatch (<code>ThirdPartyGateway::createOrganicPost</code>) with retries. Paid channels (all ad networks) are rejected here — they belong to the Zernio Ads API.</td></tr>
                            <tr><td><code>schedule</code></td><td><code>scheduled_at</code> + same media fields</td><td>Queues into <code>scheduled_posts</code> for the automation worker.</td></tr>
                        </tbody>
                    </table>
                </div>

                <p class="text-white-50 font-size-12 mb-2">Connect accounts first under <a href="<?= url('social-connect') ?>" class="text-accent">Social Connect</a> — publishing uses real OAuth tokens, never passwords.</p>
            </div>

            <!-- Section: Step-by-Step Guides -->
            <div id="guides" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-3">
                    <i class="ph-bold ph-map-trifold text-accent me-1"></i> Step-by-Step Guides
                </h3>

                <!-- Guide 1 -->
                <div class="mb-4 pb-3" style="border-bottom:1px solid rgba(255,255,255,.08);">
                    <h4 class="text-white fw-bold h6 mb-2">Guide 1 — Get an API key and make your first call</h4>
                    <ol class="text-white-50 font-size-13 ps-3" style="color:#cbd5e1 !important; line-height:1.9;">
                        <li>Create an account and open <a href="<?= url('api-settings') ?>" class="text-accent">API Settings</a>.</li>
                        <li>Click <strong>Generate Key</strong>. The plain key <code>adsb_live_…</code> is shown once; only its SHA-256 hash is stored.</li>
                        <li>Test your key immediately (the discovery endpoint is the cheapest round-trip):<br>
                        <code>curl -H "X-API-Key: adsb_live_your_key" <?= BASE_URL ?>/api/v1/credits.php</code></li>
                        <li>Check the response headers — <code>X-RateLimit-Remaining</code> tells you how much of your 60 req/min window is left.</li>
                        <li>If you ever lose the key, revoke and regenerate it from the same page. Old keys stop working instantly.</li>
                    </ol>
                </div>

                <!-- Guide 2 -->
                <div class="mb-4 pb-3" style="border-bottom:1px solid rgba(255,255,255,.08);">
                    <h4 class="text-white fw-bold h6 mb-2">Guide 2 — Publish a post with your own creative</h4>
                    <ol class="text-white-50 font-size-13 ps-3" style="color:#cbd5e1 !important; line-height:1.9;">
                        <li><strong>Host your image or video</strong> on any public URL (or upload it through the Post Composer).</li>
                        <li><strong>Publish:</strong> <code>POST /api/v1/posts.php</code> with <code>platform</code>, <code>caption</code> and <code>media_url</code>. The job is queued to Zernio asynchronously — the post dispatches from the owning user's own Zernio profile.</li>
                        <li><strong>Listen for the result:</strong> register a webhook via <code>GET /webhooks.php?ping=&lt;your https url&gt;</code> and handle <code>post.published</code> — fire-and-remain-informed, no polling loop needed.</li>
                    </ol>
                </div>

                <!-- Guide 3 -->
                <div class="mb-4 pb-3" style="border-bottom:1px solid rgba(255,255,255,.08);">
                    <h4 class="text-white fw-bold h6 mb-2">Guide 3 — Launch a paid campaign and pause it safely</h4>
                    <ol class="text-white-50 font-size-13 ps-3" style="color:#cbd5e1 !important; line-height:1.9;">
                        <li><strong>Fund ad credits</strong> first (billing page or <code>POST /api/v1/capi-bridge.php</code> is for tracking only — top-ups happen in the app).</li>
                        <li><strong>Launch:</strong> <code>POST /api/v1/campaigns.php</code> with <code>campaign_type: "meta"</code>, <code>objective</code>, <code>budget_amount</code>, <code>headline</code>, <code>destination_url</code>. Adsbooster enqueues <code>zernio_launch_ad</code> and replies instantly.</li>
                        <li><strong>Wait for the gateway:</strong> the campaign row gains <code>zernio_campaign_id</code> once Zernio confirms the launch (seconds).</li>
                        <li><strong>Pause:</strong> <code>PUT /api/v1/campaigns.php?id=42</code> with <code>{"status": "paused"}</code>. Pausing is accepted server-side and synced to Zernio out-of-band — budget burn stops at the gateway.</li>
                        <li><strong>Track conversions server-side</strong> with <code>POST /api/v1/capi-bridge.php</code> events; ROAS then appears in the dashboard and metrics cron.</li>
                    </ol>
                </div>

                <!-- Guide 4 -->
                <div class="mb-4 pb-3" style="border-bottom:1px solid rgba(255,255,255,.08);">
                    <h4 class="text-white fw-bold h6 mb-2">Guide 4 — Receive verified webhooks in production</h4>
                    <ol class="text-white-50 font-size-13 ps-3" style="color:#cbd5e1 !important; line-height:1.9;">
                        <li>Expose an HTTPS endpoint with a URL you control (ngrok for local dev).</li>
                        <li>Register it: <code>GET <?= BASE_URL ?>/api/v1/webhooks.php</code> lists registered hooks; add one from the in-app integrations screen.</li>
                        <li>Send a test ping: <code>GET <?= BASE_URL ?>/api/v1/webhooks.php?ping=https://your.app/hook</code> — you receive a signed <code>ping.</code> event.</li>
                        <li>Verify every delivery with <code>X-Adsbooster-Signature: sha256=&lt;hex&gt;</code> over the RAW body (PHP above, Express receiver below in this page).</li>
                        <li>Respond <code>200</code> within 5 seconds; non-2xx responses are logged and retried by the platform.</li>
                    </ol>
                </div>

                <!-- Guide 5 -->
                <div class="mb-0">
                    <h4 class="text-white fw-bold h6 mb-2">Guide 5 — Track server-side conversions with the CAPI bridge</h4>
                    <ol class="text-white-50 font-size-13 ps-3" style="color:#cbd5e1 !important; line-height:1.9;">
                        <li>Copy your pixel token from the integrations screen and add the drop-in script: <code>&lt;script src="<?= BASE_URL ?>/api/v1/capi-bridge.php?js=1"&gt;&lt;/script&gt;</code>.</li>
                        <li>Initialise it: <code>AdsboosterTrack('init-token-here')</code> sets the token (or call <code>window._adsbooster_token = '…'</code>).</li>
                        <li>Fire events: <code>AdsboosterTrack('Purchase', { value: 59.00, currency: 'USD' }, { email: 'hash-if-you-have-it' })</code>.</li>
                        <li>The bridge enqueues the event and delivers it to Meta CAPI + TikTok Events through the ads gateway — no platform tokens ever touch your code.</li>
                        <li>Confirm delivery in the conversion tracking dashboard; every event is logged with its gateway response.</li>
                    </ol>
                </div>
            </div>

            <!-- Endpoint inventory generated from api/v1/openapi.json (single source) -->
            <?php
            $apiSpecPath = __DIR__ . '/api/v1/openapi.json';
            $apiSpec = is_file($apiSpecPath) ? json_decode((string)file_get_contents($apiSpecPath), true) : null;
            if (is_array($apiSpec) && isset($apiSpec['paths']) && is_array($apiSpec['paths'])):
            ?>
            <div class="card-dark p-4 rounded-4 mb-4" id="openapi" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-2">
                    <i class="ph-bold ph-brackets-curly text-accent me-1"></i> Endpoint inventory (OpenAPI)
                </h3>
                <p class="text-white-50 font-size-13">Generated from <code>api/v1/openapi.json</code> (OpenAPI <?= e((string)($apiSpec['openapi'] ?? '')) ?>, spec v<?= e((string)($apiSpec['info']['version'] ?? '')) ?>) — the same file SDKs and tooling should consume. <a href="<?= BASE_URL ?>/api/v1/openapi.json">openapi.json</a></p>
                <div class="table-responsive">
                    <table class="table table-dark table-bordered border-secondary border-opacity-15 font-size-13 mb-0">
                        <thead><tr><th>Method</th><th>Path</th><th>Summary</th></tr></thead>
                        <tbody>
                        <?php foreach ($apiSpec['paths'] as $specPath => $specOps): if (!is_array($specOps)) continue; foreach ($specOps as $specMethod => $specOp): if (!is_array($specOp)) continue; ?>
                            <tr>
                                <td><span class="method-pill method-<?= e(strtolower((string)$specMethod)) ?>"><?= e(strtoupper((string)$specMethod)) ?></span></td>
                                <td><code><?= e((string)$specPath) ?></code></td>
                                <td><?= e((string)($specOp['summary'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>

            <!-- Section: Errors & Troubleshooting -->
            <div id="errors" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-2">
                    <i class="ph-bold ph-warning-circle text-accent me-1"></i> Error Codes &amp; Troubleshooting
                </h3>
                <p class="text-white-50 font-size-14 mb-3" style="color:#cbd5e1 !important;">
                    Every endpoint returns <code>{"success": false, "error": "…"}</code> on failure with a matching HTTP status.
                </p>
                <div class="table-responsive mb-3">
                    <table class="table table-dark table-bordered border-secondary border-opacity-15 font-size-13 mb-0">
                        <thead><tr><th>HTTP</th><th>Meaning</th><th>Typical causes &amp; fixes</th></tr></thead>
                        <tbody>
                            <tr><td><code class="text-danger">401</code></td><td>Missing / invalid API key</td><td>Key revoked, typo, or missing header. Regenerate in API Settings; send <code>X-API-Key</code> or <code>Authorization: Bearer</code>.</td></tr>
                            <tr><td><code class="text-danger">402</code></td><td>Insufficient credits</td><td><code>ai_credits</code> or <code>ad_credits</code> below the operation cost. Top up or subscribe to a plan.</td></tr>
                            <tr><td><code class="text-danger">403</code></td><td>Forbidden</td><td>Trying to mutate another user's resource, or directory posting blocked by policy rules. Check ownership and the content policy.</td></tr>
                            <tr><td><code class="text-danger">404</code></td><td>Resource not found</td><td>Wrong campaign/post/listing id. Re-list with <code>GET ?page=1</code> to confirm ids.</td></tr>
                            <tr><td><code class="text-danger">400</code></td><td>Validation error</td><td>Missing/invalid fields, policy-preflight refusal, or a query-string API key over HTTP. The <code>error</code> message names the problem.</td></tr>
                            <tr><td><code class="text-warning">409</code></td><td>Conflict</td><td>An <code>Idempotency-Key</code> request is still in flight, or a budget change is already processing. Retry with the same key shortly.</td></tr>
                            <tr><td><code class="text-warning">429</code></td><td>Rate limit exceeded</td><td>Over 60 req/min. Honour <code>Retry-After</code>; the official SDK auto-retries with backoff.</td></tr>
                            <tr><td><code class="text-warning">503</code></td><td>Queue / upstream unavailable</td><td>The job could not be queued — NOTHING was created or changed. Retry; on <code>POST /campaigns.php</code> and <code>POST /posts.php</code> send an <code>Idempotency-Key</code> so a retry replays instead of duplicating.</td></tr>
                            <tr><td><code class="text-danger">500</code></td><td>Server error</td><td>Unexpected failure. Retry with the same payload; if it persists, email <span class="text-accent">jmauricennadi@gmail.com</span> with the request id.</td></tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-white-50 font-size-13 mb-0" style="color:#cbd5e1 !important;">
                    <strong>Troubleshooting checklist:</strong> 1) confirm <code>success</code> flag before reading result objects · 2) treat every launch/PAUSE as <em>queued</em>, not instant — poll <code>GET /campaigns.php?id=N</code> for the gateway id · 3) for scheduled posts, expect delivery a few seconds after <code>scheduled_time</code>, and check the notifications feed when it fires early.
                </p>
            </div>

            <!-- JavaScript SDK -->
            <div id="js-sdk" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                    <span class="badge bg-accent bg-opacity-25 text-accent font-size-10 fw-bold">OFFICIAL SDK</span>
                    <code class="text-white fw-bold font-size-15">adsbooster-js-sdk</code>
                    <a href="https://www.npmjs.com/package/adsbooster-js-sdk" target="_blank" class="badge bg-danger bg-opacity-25 text-white font-size-10 fw-bold text-decoration-none">
                        <i class="ph ph-package me-1"></i> ON NPM
                    </a>
                    <a href="<?= BASE_URL ?>/api/v1/sdk/adsbooster.js" download class="btn btn-outline-light btn-sm rounded-pill px-3 font-size-11 ms-auto">
                        <i class="ph ph-download-simple me-1"></i> Download (self-hosted)
                    </a>
                </div>
                <p class="text-white-50 font-size-13 mb-3">
                    Zero-dependency JavaScript / TypeScript client for the full REST API — campaigns, multi-network publishing, server-side CAPI tracking, credits and signed webhooks. Works in Node ≥18 and modern browsers, with automatic retries on rate limits and full typings. Optional SDK integrations are standalone helpers and do not add platform AI or image/video generation features.
                    <a href="https://www.npmjs.com/package/adsbooster-js-sdk" target="_blank" class="text-accent">npmjs.com/package/adsbooster-js-sdk <i class="ph ph-arrow-square-out"></i></a> ·
                    <a href="https://github.com/FushionHub/adsbooster-js-sdk" target="_blank" class="text-accent">SDK repository <i class="ph ph-arrow-square-out"></i></a>
                </p>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Install from npm (package manager · ESM · UMD · typings included)</div>
                        <div class="code-block"># npm — installs the SDK + optional integrations
npm install adsbooster-js-sdk

# core client only (skip the optional integration packages)
npm install adsbooster-js-sdk --omit=optional

# or self-hosted, straight from this deployment:
# <script src="<?= BASE_URL ?>/api/v1/sdk/adsbooster.js"></script></div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-white-50 font-size-11 fw-bold text-uppercase mb-1">Quick start</div>
                        <div class="code-block">import { Adsbooster } from 'adsbooster-js-sdk';

const client = new Adsbooster({ apiKey: 'adsb_live_…' });

const bal   = await client.credits.balance();
const camp  = await client.campaigns.create({ name: 'Q4 Drop', platform: 'meta', objective: 'conversions', budget_amount: 25 });
await client.posts.create({ platform: 'tiktok', caption: 'New drop 🚀 #ad', media_url: 'https://cdn.example.com/drop.mp4' });</div>
                    </div>
                </div>

                <div class="table-responsive mb-3">
                    <table class="table table-dark table-sm font-size-12 mb-0" style="border-color:rgba(255,255,255,.08);">
                        <thead><tr><th class="text-white-50">Namespace</th><th class="text-white-50">Methods</th></tr></thead>
                        <tbody>
                            <tr><td><code>client.campaigns</code></td><td><code>list({page,limit,status})</code> · <code>get(id)</code> · <code>create(payload)</code> · <code>update(id,payload)</code> · <code>pause(id)</code> · <code>resume(id)</code></td></tr>
                            <tr><td><code>client.posts</code></td><td><code>list()</code> · <code>get(id)</code> · <code>create({platform,caption,media_url,media_type})</code> · <code>remove(id)</code></td></tr>
                                                        <tr><td><code>client.credits</code></td><td><code>balance()</code></td></tr>
                            <tr><td><code>client.directory</code></td><td><code>list({category,q,limit})</code> · <code>createListing(payload)</code></td></tr>
                            <tr><td><code>client.reviews</code></td><td><code>list()</code> · <code>submit({rating,review_text})</code></td></tr>
                            <tr><td><code>client.capi</code></td><td><code>scriptUrl()</code> · <code>track({pixel_token,event_name,custom_data})</code></td></tr>
                            <tr><td><code>client.webhooks</code></td><td><code>list()</code> · <code>test(url)</code> — signed ping to YOUR registered https:// endpoint · <code>Adsbooster.webhooks.verify(rawBody, signature, secret)</code> (Node)</td></tr>
                            <tr><td><code>client.publicAnalytics</code></td><td><code>feed(view?)</code> · <code>totals()</code> — public aggregate analytics, no auth</td></tr>
                            <tr><td><code>client.integrations</code></td><td><code>detect()</code> · <code>groqChat({messages,apiKey,model?})</code> · <code>flutterwaveClient({publicKey?,secretKey})</code> — optional Node.js helpers, separate from Adsbooster platform features</td></tr>
                        </tbody>
                    </table>
                </div>

                <p class="text-white-50 font-size-12 mb-0">
                    <i class="ph ph-shield-check text-success me-1"></i>
                    The SDK auto-retries <code>429</code>/<code>5xx</code>, honors <code>Retry-After</code>, exposes the live quota on <code>client.lastRateLimit</code>, and throws typed <code>AdsboosterError</code> objects (<code>err.status</code>, <code>err.code</code>). Verify inbound webhooks with <code>Adsbooster.webhooks.verify()</code> using the RAW request body.
                </p>
                <p class="text-white-50 font-size-12 mt-2 mb-0">
                    <i class="ph ph-plugs-connected text-accent me-1"></i>
                    <strong>Optional integrations (Node.js):</strong> <code>flutterwave</code> and <code>groq-sdk</code> are standalone SDK helpers, separate from Adsbooster API authentication and platform features. Adsbooster's own AI features are text-only; image and video generation are retired.
                    Checkout payments are still verified <strong>on the platform</strong> — <code>flutterwaveClient()</code> is for building your own Flutterwave tooling next to the SDK.
                </p>
            </div>

            <!-- Client SDKs -->
            <div id="sdks" class="card-dark p-4 rounded-4 mb-4" style="background:#0d1524 !important; border:1px solid rgba(255,255,255,0.08) !important;">
                <h3 class="text-white fw-bold h5 mb-3">
                    <i class="ph-bold ph-terminal-window text-accent me-1"></i> Multi-Language Code Snippets
                </h3>

                <!-- Tabs for SDKs -->
                <ul class="nav nav-pills mb-3" id="sdkTab" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active rounded-pill px-3 py-1 font-size-12" id="js-tab" data-bs-toggle="pill" data-bs-target="#sdk-js" type="button">JavaScript (Fetch)</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link rounded-pill px-3 py-1 font-size-12" id="py-tab" data-bs-toggle="pill" data-bs-target="#sdk-py" type="button">Python (Requests)</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link rounded-pill px-3 py-1 font-size-12" id="php-tab" data-bs-toggle="pill" data-bs-target="#sdk-php" type="button">PHP (cURL)</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link rounded-pill px-3 py-1 font-size-12" id="curl-tab" data-bs-toggle="pill" data-bs-target="#sdk-curl" type="button">cURL</button>
                    </li>
                </ul>

                <div class="tab-content" id="sdkTabContent">
                    <div class="tab-pane fade show active" id="sdk-js">
                        <div class="code-block">
// 1. Using the official JavaScript SDK (Node.js & Modern Browsers)
import { Adsbooster } from 'adsbooster-js-sdk';

const client = new Adsbooster({ apiKey: 'adsb_live_your_api_key' });

// Launch a paid ad campaign (routed via Zernio Ads Gateway)
const campaign = await client.campaigns.create({
  campaign_name: 'Summer Scale',
  campaign_type: 'meta',
  budget_amount: 50.00,
  objective: 'traffic',
  headline: '20% Off Sustainable Fashion',
  primary_text: 'Handcrafted luxury apparel delivered to your door.',
  destination_url: 'https://example.com/shop'
});
console.log('Zernio Campaign Ref:', campaign.campaign.zernio_campaign_id);

// 1-Click Pause / Resume synced with Zernio
await client.campaigns.pause(campaign.campaign_id);

// Schedule organic post across Instagram & TikTok (routed via Zernio)
const post = await client.posts.create({
  platform: 'instagram',
  caption: 'Catch our latest collection live on the feed! #SustainableFashion',
  media_url: 'https://example.com/asset.png',
  media_type: 'image'
});
console.log('Zernio Post Ref:', post.gateway_post_id);
                        </div>
                    </div>
                    <div class="tab-pane fade" id="sdk-py">
                        <div class="code-block">
import requests

class AdsboosterClient:
    def __init__(self, api_key: str, base_url: str = "<?= BASE_URL ?>/api/v1"):
        self.base_url = base_url.rstrip("/")
        self.headers = {
            "X-API-Key": api_key,
            "Content-Type": "application/json"
        }

    def create_campaign(self, payload: dict) -> dict:
        """Launch paid ad campaign via Zernio Gateway."""
        r = requests.post(f"{self.base_url}/campaigns.php", json=payload, headers=self.headers)
        return r.json()

    def set_campaign_status(self, campaign_id: int, status: str) -> dict:
        """Pause or resume campaign with instant Zernio status sync."""
        r = requests.put(f"{self.base_url}/campaigns.php?id={campaign_id}", json={"status": status}, headers=self.headers)
        return r.json()

    def schedule_post(self, payload: dict) -> dict:
        """Schedule or publish organic post via Zernio."""
        r = requests.post(f"{self.base_url}/posts.php", json=payload, headers=self.headers)
        return r.json()

# Example usage
client = AdsboosterClient("adsb_live_your_api_key")
camp = client.create_campaign({
    "campaign_name": "Autumn Boost",
    "campaign_type": "meta",
    "budget_amount": 75.00,
    "headline": "Fall In Love With Our New Range"
})
print("Campaign Created:", camp.get("campaign", {}).get("zernio_campaign_id"))
client.set_campaign_status(camp["campaign_id"], "paused")
                        </div>
                    </div>
                    <div class="tab-pane fade" id="sdk-php">
                        <div class="code-block">
&lt;?php
declare(strict_types=1);

class AdsboosterSDK {
    private string $apiKey;
    private string $baseUrl;

    public function __construct(string $apiKey, string $baseUrl = '<?= BASE_URL ?>/api/v1') {
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    private function request(string $endpoint, string $method = 'GET', array $data = []): array {
        $ch = curl_init($this->baseUrl . '/' . ltrim($endpoint, '/'));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-API-Key: ' . $this->apiKey,
            'Content-Type: application/json'
        ]);
        if (!empty($data)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
        $resp = curl_exec($ch);
        curl_close($ch);
        return json_decode((string)$resp, true) ?: [];
    }

    public function launchCampaign(array $payload): array {
        return $this->request('campaigns.php', 'POST', $payload);
    }

    public function setCampaignStatus(int $id, string $status): array {
        return $this->request("campaigns.php?id={$id}", 'PUT', ['status' => $status]);
    }

    public function schedulePost(array $payload): array {
        return $this->request('posts.php', 'POST', $payload);
    }
}

// Example usage
$client = new AdsboosterSDK('adsb_live_your_api_key');
$post = $client->schedulePost([
    'platform' => 'tiktok',
    'caption'  => 'Viral creator hook #fyp',
    'media_url'=> 'https://example.com/reel.mp4'
]);
echo "Gateway Post ID: " . ($post['gateway_post_id'] ?? 'N/A');
                        </div>
                    </div>
                    <div class="tab-pane fade" id="sdk-curl">
                        <div class="code-block">
# 1. Launch a Paid Campaign via Zernio Ad Engine
curl -X POST "<?= BASE_URL ?>/api/v1/campaigns.php" \
  -H "X-API-Key: adsb_live_your_api_key" \
  -H "Content-Type: application/json" \
  -d '{
    "campaign_name": "Global Scale Q4",
    "campaign_type": "meta",
    "budget_amount": 100.00,
    "headline": "Special Offer Inside",
    "destination_url": "https://example.com"
  }'

# 2. 1-Click Pause Campaign Status (Synced to Zernio)
curl -X PUT "<?= BASE_URL ?>/api/v1/campaigns.php?id=42" \
  -H "X-API-Key: adsb_live_your_api_key" \
  -H "Content-Type: application/json" \
  -d '{"status": "paused"}'

# 3. Schedule Organic Post via Zernio
curl -X POST "<?= BASE_URL ?>/api/v1/posts.php" \
  -H "X-API-Key: adsb_live_your_api_key" \
  -H "Content-Type: application/json" \
  -d '{
    "platform": "instagram",
    "caption": "Brand announcement! #Growth",
    "media_url": "https://example.com/asset.png"
  }'
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

    <!-- Capability matrix (single source: modules/capability_matrix.php) -->
    <?php require_once __DIR__ . '/modules/capability_matrix.php'; ?>
    <div class="card-dark p-4 rounded-4 mt-4" id="capabilities">
        <h2 class="h5 fw-bold text-white mb-3">Network capability matrix</h2>
        <p class="text-white-50" style="font-size:13px">Verified against the Zernio V2 OpenAPI spec. <strong>Permission-dependent</strong> = your connected account must hold that network's ads permission; a permanent network rejection refunds the committed launch fee to the wallet automatically. <strong>Coming soon</strong> = announced by Zernio, not yet open (managed Meta accounts).</p>
        <div style="overflow-x:auto">
        <table class="table" style="font-size:13px">
            <thead><tr><th>Network</th><th>Organic</th><th>Ads (own account)</th><th>Managed by Zernio</th><th>Note</th></tr></thead>
            <tbody>
            <?php foreach (CapabilityMatrix::networks() as $row): ?>
                <tr>
                    <td><?= e($row['network']) ?></td>
                    <td><?= e(CapabilityMatrix::label((string)$row['organic'])) ?></td>
                    <td><?= e(CapabilityMatrix::label((string)$row['own_ads'])) ?></td>
                    <td><?= e(CapabilityMatrix::label((string)$row['managed_ads'])) ?></td>
                    <td style="color:var(--fg3)"><?= e((string)$row['note']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
