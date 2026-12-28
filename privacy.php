<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';

$siteName     = get_setting('site_name', 'Adsbooster.net');
$supportEmail = get_setting('site_email', 'support@adsbooster.net');

$pageTitle = 'Privacy Policy — ' . $siteName;
require_once __DIR__ . '/includes/header.php';
?>

<section class="section-padding py-5" style="min-height: 80vh;">
    <div class="container max-w-1000-px">
        <div class="tw-mb-10 text-center">
            <span class="badge bg-main-600 bg-opacity-15 text-main-600 border border-main-600 border-opacity-25 rounded-pill tw-px-4 tw-py-2 tw-text-xs fw-bold text-uppercase tw-mb-3">
                Legal &amp; Governance
            </span>
            <h1 class="h2 text-white fw-bold">Privacy Policy</h1>
            <p class="text-white-50 tw-mt-2">Last updated: December 2026</p>
            <p class="text-white-50 tw-mt-1">What we collect, why we collect it, who it goes to, and the rights you have over it — written to line up with the Nigeria Data Protection Act 2023 (NDPA) and, where it applies, the GDPR.</p>
        </div>

        <div class="legal-prose">
            <nav class="legal-toc" aria-label="Privacy Policy contents">
                <p>On this page</p>
                <ol>
                    <li><a href="#controller">1. Who is responsible</a></li>
                    <li><a href="#collect">2. What we collect</a></li>
                    <li><a href="#uses">3. Why we use it</a></li>
                    <li><a href="#sharing">4. Who we share it with</a></li>
                    <li><a href="#advertising">5. Advertising data</a></li>
                    <li><a href="#ai">6. AI text processing</a></li>
                    <li><a href="#transfers">7. International transfers</a></li>
                    <li><a href="#retention">8. How long we keep it</a></li>
                    <li><a href="#security">9. Security</a></li>
                    <li><a href="#rights">10. Your rights</a></li>
                    <li><a href="#cookies">11. Cookies</a></li>
                    <li><a href="#children">12. Children</a></li>
                    <li><a href="#changes">13. Changes</a></li>
                    <li><a href="#contact">14. Contact</a></li>
                </ol>
            </nav>

            <h2 id="controller">1. Who is responsible for your data</h2>
            <p>
                The operator of <?= e($siteName) ?> ("Adsbooster", "we", "us") is the <strong>controller</strong> of the personal data described here — that is, we decide why and how it is used. When you use the platform to process data belonging to your own business or audience (for example conversion events or content you send to the platforms), you are the <strong>controller</strong> for that data and we act as your <strong>processor</strong>; those processing activities are covered by our <a href="<?= url('data-processing-agreement') ?>">Data Processing Agreement</a>.
            </p>
            <p>
                Privacy enquiries: <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> (put "Privacy" in the subject line).
            </p>

            <h2 id="collect">2. What we collect</h2>
            <ul>
                <li><strong>Account data</strong> — name, email address, phone number, password (stored only as a one-way hash), two-factor authentication settings, profile details, team and agency memberships.</li>
                <li><strong>Billing data</strong> — wallet balances (ad credits and AI credits), transaction records, invoices, referral and payout records. Card and bank details are entered on Paystack's or Flutterwave's hosted checkout; we receive the result of the payment, not your full card number.</li>
                <li><strong>Content you create</strong> — campaigns, creatives, copy and captions, scheduled posts, listings, jobs, bounties, reviews, chat messages and support tickets.</li>
                <li><strong>Connected accounts</strong> — identifiers and display details of the social and ad accounts you connect through our gateway, and the status of those connections.</li>
                <li><strong>Prompts you submit to AI tools</strong> — the instructions and context you enter when using copywriting, growth advice or audit features.</li>
                <li><strong>Technical data</strong> — IP address, browser and device information, page views and referring URLs, server and error logs, and cookie data (see the <a href="<?= url('cookie-policy') ?>">Cookie Policy</a>).</li>
                <li><strong>Correspondence</strong> — messages you send to support, including attachments, and your consent history.</li>
            </ul>

            <h2 id="uses">3. Why we use it (and on what legal basis)</h2>
            <div class="table-responsive">
                <table class="legal-table">
                    <thead>
                        <tr><th>What we do</th><th>Data used</th><th>Legal basis</th></tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>Create and run your account</strong>, publish and schedule posts, launch and manage campaigns</td>
                            <td>Account, content, connected accounts</td>
                            <td>Performance of a contract</td>
                        </tr>
                        <tr>
                            <td><strong>Process payments</strong>, maintain your wallet, issue invoices, calculate referrals and payouts, keep financial records</td>
                            <td>Billing data</td>
                            <td>Contract and legal obligation (accounting/tax law)</td>
                        </tr>
                        <tr>
                            <td><strong>Generate text with AI</strong> when you use the AI tools</td>
                            <td>Prompts you submit</td>
                            <td>Contract (your instruction to us)</td>
                        </tr>
                        <tr>
                            <td><strong>Send transactional messages</strong> — receipts, security and login alerts, 2FA codes, campaign and post status, service notices</td>
                            <td>Email, activity data</td>
                            <td>Contract and legitimate interests (keeping the service safe)</td>
                        </tr>
                        <tr>
                            <td><strong>Secure the platform</strong> — prevent fraud, abuse, spam and unauthorized access; debug and improve reliability</td>
                            <td>Technical data, logs</td>
                            <td>Legitimate interests</td>
                        </tr>
                        <tr>
                            <td><strong>Measure site usage and advertising</strong> (Google Analytics / Tag Manager)</td>
                            <td>Cookie and usage data</td>
                            <td>Consent — off until you agree</td>
                        </tr>
                        <tr>
                            <td><strong>Run marketplace and community features</strong> you use — listings, jobs, bounties, escrow, reviews, chat</td>
                            <td>Content, wallet, profile</td>
                            <td>Contract</td>
                        </tr>
                        <tr>
                            <td><strong>Comply with law</strong> and respond to lawful requests</td>
                            <td>Relevant records</td>
                            <td>Legal obligation</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <h2 id="sharing">4. Who we share it with</h2>
            <p>
                <strong>We do not sell, rent or trade your personal data.</strong> We share it only with:
            </p>
            <ul>
                <li><strong>Zernio (our gateway)</strong> — the single gateway through which all publishing, ad launches and conversion-event delivery flow. It processes posts, creatives, campaign settings, connected-account identifiers and conversion events on our behalf to deliver them to the platforms.</li>
                <li><strong>The ad and social platforms themselves</strong> (Meta, Google, TikTok, Snapchat, Pinterest and others) — they receive the content you choose to publish and, if you enable it, the conversion events you forward. They act as independent controllers under their own privacy policies.</li>
                <li><strong>Payment processors — Paystack and Flutterwave</strong> — to take payments and payouts and to detect fraud. They handle your payment details under their own policies.</li>
                <li><strong>AI providers — Groq and NVIDIA NIM</strong> — only the text prompts needed to generate the output you asked for (see section 6).</li>
                <li><strong>Google (Tag Manager / Analytics)</strong> — only if you consent to analytics or marketing cookies; nothing loads before you agree.</li>
                <li><strong>Our email service</strong> — to deliver transactional emails you expect (receipts, alerts, verification codes).</li>
                <li><strong>Other users</strong> — where you make content public on the marketplace or community (listings, reviews, posts).</li>
                <li><strong>Authorities and advisers</strong> — where we are required by law, to respond to a lawful request, or to protect the rights, safety and property of users, the platform or the public.</li>
            </ul>
            <p>
                Every service provider that processes personal data for us is bound to handle it only on our instructions and to protect it — see the subprocessor list in the <a href="<?= url('data-processing-agreement') ?>">Data Processing Agreement</a>.
            </p>

            <h2 id="advertising">5. Advertising and conversion data — what really happens</h2>
            <div class="legal-note">
                <p>When you run a paid campaign or enable conversion tracking, <strong>event data you configure</strong> (such as page views, leads or purchases) is sent through the Zernio gateway to the ad platforms you selected — Meta, Google, TikTok and others — so they can measure results and deliver your ads. We do not have direct platform API access; everything goes through the gateway. Those platforms process the data under their own terms.</p>
            </div>

            <h2 id="ai">6. AI text processing</h2>
            <p>
                Our AI tools are <strong>text-only</strong> (copywriting, growth advice, audits). When you use them, the prompt and relevant context you enter are transmitted to our AI providers — <strong>Groq</strong> and <strong>NVIDIA NIM</strong> — and the generated text comes back to you. We do not generate images or video, and no media is sent to those providers as part of these features. Prompts are not used by us to advertise to you, and we do not sell them.
            </p>

            <h2 id="transfers">7. International transfers</h2>
            <p>
                Some of the providers listed above may process personal data <strong>outside Nigeria</strong>. Where we transfer personal data out of Nigeria, we do so in line with the transfer requirements of the <strong>Nigeria Data Protection Act 2023</strong> and, where the GDPR applies to the transfer, using appropriate safeguards such as standard contractual clauses. You can ask us for more detail about which providers handle your data and where.
            </p>

            <h2 id="retention">8. How long we keep it</h2>
            <ul>
                <li><strong>While your account is open,</strong> we keep what we need to run it — this is the baseline for account, content and connection data.</li>
                <li><strong>After you delete your account</strong> (from the <a href="<?= url('privacy-center') ?>">Privacy Center</a>), your profile is scrubbed — name, email and phone are replaced or cleared — and we log the deletion request.</li>
                <li><strong>Financial records</strong> (transactions, invoices, payouts) are kept for as long as accounting, tax and anti-fraud law requires, even after account deletion.</li>
                <li><strong>Consent records</strong> are kept to be able to prove what you agreed to and when.</li>
                <li><strong>Logs and security records</strong> are kept for a reasonable period for security, abuse investigation and debugging, then removed or anonymised.</li>
                <li><strong>When data is no longer needed,</strong> it is deleted or irreversibly anonymised.</li>
            </ul>

            <h2 id="security">9. Security</h2>
            <ul>
                <li>TLS encryption in transit; passwords stored only as one-way hashes, never in plain text.</li>
                <li>Two-factor authentication available for every account (and required for elevated privileges).</li>
                <li>Server and gateway credentials are held in configuration outside the source code, not embedded in pages.</li>
                <li>Role-based access: only the people and systems that need your data to do their job get it.</li>
                <li>State-changing requests are protected with CSRF tokens, and IDs from requests are always checked against your own account.</li>
            </ul>
            <p>
                No system is perfectly secure. If we become aware of a breach affecting your personal data, we will notify you and the regulator as required by applicable law — see the <a href="<?= url('data-processing-agreement') ?>">Data Processing Agreement</a>.
            </p>

            <h2 id="rights">10. Your rights</h2>
            <p>
                Under the NDPA 2023, and the GDPR where it applies to you, you have the right to:
            </p>
            <ul>
                <li><strong>Access</strong> the personal data we hold about you;</li>
                <li><strong>Correct</strong> data that is inaccurate or incomplete;</li>
                <li><strong>Delete</strong> your data ("erasure"), subject to records we must keep by law;</li>
                <li><strong>Export</strong> your data in a portable format;</li>
                <li><strong>Restrict or object</strong> to certain processing;</li>
                <li><strong>Withdraw consent</strong> at any time — for example turning off analytics or marketing cookies — without affecting processing that already happened;</li>
                <li><strong>Complain</strong> to the Nigeria Data Protection Commission (NDPC), or to your local supervisory authority where the GDPR applies.</li>
            </ul>
            <div class="legal-note">
                <p><strong>Do it yourself in the <a href="<?= url('privacy-center') ?>">Privacy Center</a>:</strong> download a JSON archive of your personal data, export your transaction ledger as CSV, change your cookie consent choices, or delete your account entirely — no email required.</p>
            </div>
            <p>
                For anything else, email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>. We respond without undue delay and within the time limits of applicable law.
            </p>

            <h2 id="cookies">11. Cookies</h2>
            <p>
                We use a small number of cookies — strictly necessary ones to keep you logged in and secure, and optional analytics and marketing ones that stay off until you consent. The full list, lifetimes and controls are in our <a href="<?= url('cookie-policy') ?>">Cookie Policy</a>.
            </p>

            <h2 id="children">12. Children</h2>
            <p>
                Adsbooster is a business tool and is not directed at children. If you believe a child has given us personal data, contact <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> and we will remove it.
            </p>

            <h2 id="changes">13. Changes to this policy</h2>
            <p>
                We may update this policy from time to time. The "Last updated" date at the top always shows the current version, and for material changes we will notify you by email or in your dashboard before they take effect.
            </p>

            <h2 id="contact">14. Contact</h2>
            <p>
                Privacy and data-protection enquiries: <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>. We will route it to the person responsible for data protection.
            </p>

            <div class="tw-mt-8 pt-4 border-top border-neutral-800">
                <p class="tw-text-xs text-white-50 mb-2">Related legal pages</p>
                <div class="d-flex gap-3 flex-wrap">
                    <a href="<?= url('terms') ?>" class="text-main-600 fw-semibold tw-text-sm">Terms of Service &rarr;</a>
                    <a href="<?= url('cookie-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Cookie Policy &rarr;</a>
                    <a href="<?= url('acceptable-use-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Acceptable Use &rarr;</a>
                    <a href="<?= url('refund-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Billing &amp; Refunds &rarr;</a>
                    <a href="<?= url('data-processing-agreement') ?>" class="text-main-600 fw-semibold tw-text-sm">Data Processing Agreement &rarr;</a>
                    <a href="<?= url('privacy-center') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Center &rarr;</a>
                    <a href="<?= url('ai-disclaimer') ?>" class="text-main-600 fw-semibold tw-text-sm">AI &amp; Advertising Disclaimer &rarr;</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
