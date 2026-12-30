<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';

$siteName     = get_setting('site_name', 'Adsbooster.net');
$supportEmail = get_setting('site_email', 'support@adsbooster.net');
$gtmContainer = get_setting('gtm_container_id', 'GTM-NZDVJ9PK');

$pageTitle = 'Cookie Policy — ' . $siteName;
require_once __DIR__ . '/includes/header.php';

$cookies = [
    ['PHPSESSID', 'Strictly necessary', 'Session', 'Keeps you logged in while you browse. Without it the site cannot function.'],
    ['remember_token', 'Strictly necessary', '30 days', 'Set only if you tick "Remember me" at login, so you do not have to sign in again on that device. HttpOnly and Secure.'],
    ['remember_user', 'Strictly necessary', '30 days', 'Pairs with remember_token to identify which account the remember-me token belongs to.'],
    ['adsbooster_consent', 'Strictly necessary', '1 year', 'Records that you have made a choice about cookies.'],
    ['adsbooster_consent_uuid', 'Strictly necessary', '1 year', 'An anonymous identifier for your consent record, so we can honour your choice next visit.'],
    ['adsbooster_consent_prefs', 'Strictly necessary', '1 year', 'Stores which optional cookie categories you accepted or refused.'],
    ['consent_uuid', 'Strictly necessary', '1 year', 'The identifier for your consent record when you change preferences in the Privacy Center.'],
    ['consent_analytics', 'Strictly necessary', '1 year', 'Your analytics consent choice, set when you update it in the Privacy Center.'],
    ['consent_marketing', 'Strictly necessary', '1 year', 'Your marketing consent choice, set when you update it in the Privacy Center.'],
    ['ab_currency', 'Functionality', '90 days', 'Remembers your display-currency choice so prices show the same way on your next visit.'],
    ['ref_code', 'Analytics', '30 days', 'Remembers which referral link brought you to the site.'],
    ['review_prompt_dismissed', 'Functionality', '7 days', 'Stops the review prompt reappearing after you dismiss it.'],
    ['_ga, _ga_*', 'Analytics', '13 months', 'Set by Google Analytics only after you consent to analytics. Counts visits and page views so we can see which pages are useful. An IP address is anonymised. No analytics id is loaded before you agree.'],
    ['Google advertising cookies', 'Marketing', 'Up to 90 days', 'May be set by advertising tags inside our Google Tag Manager container, and only after you consent to marketing. Used to measure ad campaign results.'],
];
?>

<section class="section-padding py-5" style="min-height:80vh;">
    <div class="container max-w-1000-px">
        <div class="tw-mb-10 text-center">
            <span class="badge bg-main-600 bg-opacity-15 text-main-600 border border-main-600 border-opacity-25 rounded-pill tw-px-4 tw-py-2 tw-text-xs fw-bold text-uppercase tw-mb-3">
                Legal &amp; Governance
            </span>
            <h1 class="h2 text-white fw-bold">Cookie Policy</h1>
            <p class="text-white-50 tw-mt-2">Last updated: December 2026</p>
            <p class="text-white-50 tw-mt-1">The short version: we use a small number of cookies, mostly to keep you logged in and to remember your choices. Nothing is sold to advertisers.</p>
        </div>

        <div class="legal-prose">
            <nav class="legal-toc" aria-label="Cookie Policy contents">
                <p>On this page</p>
                <ol>
                    <li><a href="#what">1. What cookies are</a></li>
                    <li><a href="#categories">2. Categories we use</a></li>
                    <li><a href="#list">3. Every cookie we set</a></li>
                    <li><a href="#third-parties">4. Third parties</a></li>
                    <li><a href="#manage">5. Managing your choice</a></li>
                    <li><a href="#gpc">6. Do Not Track &amp; GPC</a></li>
                    <li><a href="#contact">7. Contact</a></li>
                </ol>
            </nav>

            <h2 id="what">1. What cookies are</h2>
            <p>
                Cookies are small text files placed on your device by a website. They let a site remember who you are between page loads, remember your settings, and — where you allow it — measure how the site is used. Local storage works the same way and is used for a couple of the preferences below.
            </p>

            <h2 id="categories">2. Categories we use</h2>
            <ul>
                <li><strong>Strictly necessary</strong> — required for login, security, and remembering your cookie choice. These cannot be switched off and do not require consent.</li>
                <li><strong>Functionality</strong> — remembers small preferences (currency, dismissed prompts) so you are not asked twice.</li>
                <li><strong>Analytics</strong> — helps us understand which pages are useful. Optional; off until you agree.</li>
                <li><strong>Marketing</strong> — used to measure ad campaigns where you have connected an ad account. Optional; off until you agree.</li>
            </ul>
            <div class="legal-note">
                <p><strong>About CSRF tokens:</strong> the token that protects forms from cross-site request forgery lives in your <em>session</em>, not in a separate cookie. Your session itself is identified by the <code>PHPSESSID</code> cookie below.</p>
            </div>

            <h2 id="list">3. Every cookie we set</h2>
            <div class="table-responsive">
                <table class="legal-table">
                    <thead>
                        <tr><th>Cookie</th><th>Category</th><th>How long</th><th>What it does</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cookies as [$name, $cat, $life, $what]): ?>
                            <tr>
                                <td><strong><code><?= e($name) ?></code></strong></td>
                                <td><?= e($cat) ?></td>
                                <td><?= e($life) ?></td>
                                <td><?= e($what) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h3>Local storage items</h3>
            <p>Your browser&rsquo;s local storage stays on your device and is only ever read by this site, on this origin:</p>
            <div class="table-responsive">
                <table class="legal-table">
                    <thead>
                        <tr><th>Item</th><th>Category</th><th>How long</th><th>What it does</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ([
                            ['_azvid', 'Analytics', 'Until you clear browser storage', 'A first-party visitor identifier written by our conversion-tracking tag, so a backend event (e.g. a purchase your server reports) can be matched to the site visit that carried the ad click. It contains no personal data. Set only when the tracking tag runs on a page.'],
                            ['ab-side', 'Functionality', 'Until you clear browser storage', 'Remembers whether you collapsed the dashboard sidebar, so the layout stays as you left it.'],
                            ['ab_quick_guide_seen', 'Functionality', 'Until you clear browser storage', 'Remembers that you dismissed the dashboard quick-start guide, so it is not shown again.'],
                        ] as [$name, $cat, $life, $what]): ?>
                            <tr>
                                <td><strong><code><?= e($name) ?></code></strong></td>
                                <td><?= e($cat) ?></td>
                                <td><?= e($life) ?></td>
                                <td><?= e($what) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p>Clearing site data in your browser (cookies and site data for this domain) removes all of the above; your consent choices are then asked again on your next visit.</p>

            <h2 id="third-parties">4. Third parties</h2>
            <p>
                Our own site does not set advertising cookies. When you connect a third-party account (Meta, Google, TikTok) or embed their content, that platform sets its own cookies under its own policy. We do not control those, and we recommend you read their policies before connecting an account.
            </p>
            <p>
                We use <strong>Google Tag Manager</strong> (container <code><?= e($gtmContainer) ?></code>) to manage measurement and marketing tags from one place, and <strong>Google Analytics</strong> for page-view measurement. Neither is requested at all until you have accepted analytics or marketing in our banner; when it does load, Google Consent Mode defaults are set first so tags inside it cannot read or write storage for a category you refused, and analytics IPs are anonymised. You can change your choice at any time with the cookie button in the bottom-left corner of any page or in the <a href="<?= url('privacy-center') ?>">Privacy Center</a>.
            </p>

            <h2 id="manage">5. Managing your choice</h2>
            <ul>
                <li><strong>Cookie button</strong> (bottom-left of any page) — accept, refuse or adjust categories.</li>
                <li><strong><a href="<?= url('privacy-center') ?>">Privacy Center</a></strong> — see your consent history, change analytics and marketing choices, and manage your data.</li>
                <li><strong>Your browser</strong> — block or delete cookies in its settings. Turning off strictly necessary cookies will sign you out and break login; clearing them also forgets your consent choice, so we will ask again.</li>
            </ul>

            <h2 id="gpc">6. Do Not Track and Global Privacy Control</h2>
            <p>
                Where your browser sends a Global Privacy Control (GPC) signal, we treat it as an opt-out of optional analytics and marketing cookies, without requiring you to interact with our banner.
            </p>

            <h2 id="contact">7. Contact</h2>
            <p>
                Questions about cookies or privacy? Email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>.
            </p>

            <div class="tw-mt-8 pt-4 border-top border-neutral-800">
                <p class="tw-text-xs text-white-50 mb-2">Related legal pages</p>
                <div class="d-flex gap-3 flex-wrap">
                    <a href="<?= url('terms') ?>" class="text-main-600 fw-semibold tw-text-sm">Terms of Service &rarr;</a>
                    <a href="<?= url('privacy') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Policy &rarr;</a>
                    <a href="<?= url('acceptable-use-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Acceptable Use &rarr;</a>
                    <a href="<?= url('refund-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Billing &amp; Refunds &rarr;</a>
                    <a href="<?= url('data-processing-agreement') ?>" class="text-main-600 fw-semibold tw-text-sm">Data Processing Agreement &rarr;</a>
                    <a href="<?= url('privacy-center') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Center &rarr;</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
