<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';

$siteName     = get_setting('site_name', 'Adsbooster.net');
$supportEmail = get_setting('site_email', 'support@adsbooster.net');

$pageTitle = 'Terms of Service — ' . $siteName;
require_once __DIR__ . '/includes/header.php';
?>

<section class="section-padding py-5" style="min-height: 80vh;">
    <div class="container max-w-1000-px">
        <div class="tw-mb-10 text-center">
            <span class="badge bg-main-600 bg-opacity-15 text-main-600 border border-main-600 border-opacity-25 rounded-pill tw-px-4 tw-py-2 tw-text-xs fw-bold text-uppercase tw-mb-3">
                Legal &amp; Governance
            </span>
            <h1 class="h2 text-white fw-bold">Terms of Service</h1>
            <p class="text-white-50 tw-mt-2">Last updated: December 2026</p>
            <p class="text-white-50 tw-mt-1">The agreement between you and <?= e($siteName) ?> when you use the platform.</p>
        </div>

        <div class="legal-prose">
            <nav class="legal-toc" aria-label="Terms of Service contents">
                <p>On this page</p>
                <ol>
                    <li><a href="#scope">1. Who we are &amp; scope</a></li>
                    <li><a href="#accounts">2. Accounts &amp; eligibility</a></li>
                    <li><a href="#acceptable-use">3. Acceptable use</a></li>
                    <li><a href="#credits">4. Credits, wallets &amp; billing</a></li>
                    <li><a href="#campaigns">5. Campaign launches &amp; ad spend</a></li>
                    <li><a href="#content">6. Your content</a></li>
                    <li><a href="#ai">7. AI features</a></li>
                    <li><a href="#gateways">8. Gateways &amp; platform policies</a></li>
                    <li><a href="#marketplace">9. Marketplace &amp; escrow</a></li>
                    <li><a href="#termination">10. Suspension &amp; termination</a></li>
                    <li><a href="#disclaimers">11. Disclaimers</a></li>
                    <li><a href="#liability">12. Limitation of liability</a></li>
                    <li><a href="#indemnity">13. Indemnity</a></li>
                    <li><a href="#law">14. Governing law</a></li>
                    <li><a href="#changes">15. Changes to these terms</a></li>
                    <li><a href="#contact">16. Contact</a></li>
                </ol>
            </nav>

            <h2 id="scope">1. Who we are and what these terms cover</h2>
            <p>
                These Terms of Service ("Terms") govern your access to and use of <?= e($siteName) ?> ("Adsbooster", "we", "us" or "our") — including this website, the dashboard, ad campaign tools, social publishing and scheduling tools, AI text tools, the marketplace and community features, and the REST API.
            </p>
            <p>
                By creating an account, accessing, or using the service, you agree to these Terms and to our <a href="<?= url('privacy') ?>">Privacy Policy</a>, <a href="<?= url('cookie-policy') ?>">Cookie Policy</a>, <a href="<?= url('acceptable-use-policy') ?>">Acceptable Use Policy</a> and <a href="<?= url('refund-policy') ?>">Billing &amp; Refunds policy</a>, which are incorporated by reference. If you do not agree, do not use the service.
            </p>
            <p>
                Adsbooster is an <strong>independent software platform</strong>. We are not affiliated with, associated with, authorized by, endorsed by, or connected in any official capacity with Meta Platforms, ByteDance/TikTok, Alphabet/Google, Snap, Pinterest, LinkedIn, X, YouTube or any other advertising or social platform. Their names are used only to describe compatibility.
            </p>

            <h2 id="accounts">2. Accounts and eligibility</h2>
            <ul>
                <li><strong>Eligibility.</strong> You must be at least the age of majority in your place of residence, and capable of entering a binding contract, to use the service. The platform is a business tool and is not directed at children.</li>
                <li><strong>Accurate information.</strong> You agree to provide true, current and complete information when you register, and to keep it up to date — especially your email address, which we use for security alerts, receipts and service notices.</li>
                <li><strong>Credentials.</strong> You are responsible for everything that happens under your account. Keep your password confidential, enable two-factor authentication (recommended for every account, and required for elevated privileges), and <strong>contact us immediately</strong> at <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> if you suspect unauthorized access.</li>
                <li><strong>Teams and agencies.</strong> If you invite team members or let an agency operate on your account, you are responsible for the people you let in and for the actions they take in your workspace.</li>
            </ul>

            <h2 id="acceptable-use">3. Acceptable use</h2>
            <p>
                You may not use Adsbooster to do anything unlawful, deceptive, abusive or harmful — including fraud, impersonation, illegal advertising, malware distribution, or content that violates the policies of the networks you publish or advertise on. The full list lives in our <a href="<?= url('acceptable-use-policy') ?>">Acceptable Use Policy</a>, and it forms part of these Terms.
            </p>
            <p>
                We may investigate suspected violations and take action under <a href="#termination">section 10</a>.
            </p>

            <h2 id="credits">4. Credits, wallets and billing</h2>
            <ul>
                <li><strong>Currency.</strong> All prices, wallets, credits and payments are in <strong>Nigerian Naira (₦)</strong> and are processed through Paystack or Flutterwave.</li>
                <li><strong>Two things you can buy:</strong> a <em>subscription plan</em> (recurring monthly or annual access to a plan tier, which includes a credit allowance each billing period) and <em>credit top-ups</em> for your <strong>ad credits wallet</strong> (ad campaign budgets) and <strong>AI credits</strong> (text-generation tools).</li>
                <li><strong>When credits are taken.</strong> Each action shows its cost before you confirm it. A credit is deducted only when the action actually completes; if a generation fails or is cancelled before a result is produced, the credit is not taken (or is automatically restored).</li>
                <li><strong>Cancelling.</strong> You can cancel a subscription any time before the next renewal in the <a href="<?= url('billing') ?>">Billing Center</a>. Cancelling stops the next renewal; it does not refund the current period.</li>
                <li><strong>Refunds</strong> are governed by our <a href="<?= url('refund-policy') ?>">Billing &amp; Refunds policy</a>.</li>
            </ul>

            <h2 id="campaigns">5. Campaign launches and ad spend</h2>
            <p>
                When you create a paid campaign, the <strong>committed campaign amount</strong> — the launch fee: for a lifetime budget, the budget itself; for a daily budget, the daily amount multiplied by the number of campaign days — is debited from your ad credits wallet and held while the campaign is launched.
            </p>
            <ul>
                <li><strong>If the ad network permanently rejects the launch,</strong> the exact launch fee is automatically refunded to your ad credits wallet, once, and you are notified. A refunded campaign is closed; you re-create it to try again.</li>
                <li><strong>If the launch is only delayed</strong> (a temporary gateway or network problem), the campaign stays queued and retryable — your commitment stays reserved until it launches or is rejected.</li>
                <li><strong>Once a campaign is live,</strong> budget is spent with the ad network under that network's rules. Money spent on Meta, Google, TikTok, Snapchat or any other network is not refundable by us.</li>
            </ul>
            <div class="legal-note">
                <p><strong>No performance guarantees.</strong> Advertising outcomes depend on your product, pricing, budget, targeting, competition and the algorithms of third-party networks. We make no guarantee of return on ad spend, cost per acquisition, conversion rate or profitability. See <a href="<?= url('ai-disclaimer') ?>">the AI &amp; Advertising Disclaimer</a>.</p>
            </div>

            <h2 id="content">6. Your content</h2>
            <p>
                You keep ownership of everything you create or upload on the platform — campaigns, creatives, copy, captions, listings, job posts, messages and other material ("your content").
            </p>
            <ul>
                <li>You grant us a <strong>limited licence</strong> to host, store, process, format and transmit your content solely to operate the service you asked for — for example, sending a scheduled post or campaign creative through our gateway to the platform you selected, or showing it to other users where you have made it public on the marketplace.</li>
                <li>You confirm that you own your content or have the rights, licences and permissions needed to use it (including music, images, brand assets, logos and testimonials), and that our use of it as described here will not infringe anyone's rights.</li>
                <li>You are responsible for what you publish: advertising law, disclosure obligations (such as <code>#ad</code> or <code>#sponsored</code>), platform policies and the law of the places where your content is seen.</li>
            </ul>

            <h2 id="ai">7. AI features</h2>
            <p>
                Adsbooster offers <strong>text-only</strong> AI tools — ad and post copywriting, growth advice, audits and similar text generation. The platform does <strong>not</strong> generate images or video; media is attached by direct upload.
            </p>
            <ul>
                <li>Your prompts and instructions are sent to third-party AI providers (currently <strong>Groq</strong> and <strong>NVIDIA NIM</strong>) to produce the text you requested. See our <a href="<?= url('privacy') ?>">Privacy Policy</a> for how they handle that data.</li>
                <li>AI output is a draft. It may be inaccurate, out of date or unsuitable — you must review it before you publish or act on it, and you are responsible for the final result.</li>
                <li>You may not use the AI tools to create prohibited content as described in our <a href="<?= url('acceptable-use-policy') ?>">Acceptable Use Policy</a>. Full detail lives in the <a href="<?= url('ai-disclaimer') ?>">AI &amp; Advertising Disclaimer</a>.</li>
            </ul>

            <h2 id="gateways">8. Third-party gateways and platform policies</h2>
            <p>
                All external platform traffic on Adsbooster — organic publishing, scheduled posts, paid ad campaigns, calendar events and conversion-event delivery — flows through a single gateway provider, <strong>Zernio</strong>, which in turn connects to the platforms. We do not connect to Meta, TikTok, Google or any other platform directly, and we hold no platform access tokens on your behalf.
            </p>
            <ul>
                <li><strong>Their rules apply too.</strong> When you connect an account or run a campaign, the platform's own terms, community standards and advertising policies apply to you in addition to ours. We do not control whether a network accepts, rejects, restricts or pauses your content or account.</li>
                <li><strong>Conversion data.</strong> Where you enable conversion tracking, event data you configure (such as page or purchase events) is forwarded through the gateway to the ad platforms you chose, for measurement and ad delivery.</li>
                <li><strong>Availability.</strong> The gateway and the platforms are third-party services. Outages, rate limits, rejections and policy changes on their side may delay or block publishing and campaigns. Where the failure is ours to fix, we will work on it; where it is theirs, we are not the responsible party.</li>
                <li><strong>No affiliation.</strong> Connecting an account does not create any partnership, employment or endorsement between you and those platforms, or between us and them.</li>
            </ul>

            <h2 id="marketplace">9. Marketplace, bounties and escrow</h2>
            <p>
                The marketplace (listings, jobs, bounties, agencies, reviews and chat) lets users find and transact with each other. <strong>Users deal with each other, not with us</strong>: we provide the tools and, where stated, the escrow mechanism — we are not a party to your deals, contracts or negotiations.
            </p>
            <ul>
                <li><strong>Bounty escrow.</strong> When a brand funds a bounty, the amount is locked in escrow from the brand's ad credits wallet. It is released to the creator when the brand approves the submitted draft, and returned to the brand if the bounty is cancelled or resolved in the brand's favour under the escrow rules.</li>
                <li><strong>Do your own diligence</strong> on the people you transact with, keep communications on the platform, and report suspected fraud to <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>.</li>
                <li><strong>Reviews must be genuine.</strong> Fake, incentivised-without-disclosure or self-serving reviews are prohibited.</li>
                <li><strong>Disputes.</strong> Contact support first. Where a dispute involves our escrow mechanics or a violation of these Terms, we will review the information available to us and act reasonably; where it is purely between two users, we may provide tools or guidance but do not guarantee an outcome.</li>
            </ul>

            <h2 id="termination">10. Suspension and termination</h2>
            <ul>
                <li><strong>You can leave anytime.</strong> Close your account from the <a href="<?= url('privacy-center') ?>">Privacy Center</a> or by contacting support.</li>
                <li><strong>We may suspend or terminate</strong> accounts that violate these Terms or the <a href="<?= url('acceptable-use-policy') ?>">Acceptable Use Policy</a>, that put other users, the platform or the connected platforms at risk, that are used for fraud or illegal activity, that fail to pay, or that we are required to restrict by law.</li>
                <li><strong>Where practical</strong> we will notify you and give you a chance to respond; we may act without notice where necessary to prevent harm, fraud, or a legal breach.</li>
                <li><strong>Effect.</strong> Your access ends, and any rights you have to use the platform stop. Outstanding payment obligations remain due. Refunds, if any, are handled under the <a href="<?= url('refund-policy') ?>">Billing &amp; Refunds policy</a>; your personal data is handled under the <a href="<?= url('privacy') ?>">Privacy Policy</a>.</li>
            </ul>

            <h2 id="disclaimers">11. Disclaimers</h2>
            <p>
                The service is provided <strong>"as is" and "as available"</strong>, without warranties of any kind, express or implied, including merchantability, fitness for a particular purpose and non-infringement. We do not warrant that the service will be uninterrupted, secure or error-free, that results will be accurate or profitable, or that third-party services (the gateway, ad networks, payment processors, AI providers) will be available or correct.
            </p>

            <h2 id="liability">12. Limitation of liability</h2>
            <p>
                To the fullest extent permitted by applicable law, in no event shall <?= e($siteName) ?>, its directors, employees, partners, agents, suppliers or affiliates be liable for any indirect, incidental, special, consequential or punitive damages, including without limitation, loss of profits, ad spend incurred on external ad platforms, account suspensions by third-party networks, data loss, use, goodwill or other intangible losses, resulting from: (i) your access to or use of or inability to access or use the platform; (ii) any conduct or content of any third party on the platform; (iii) any content obtained from the platform; and (iv) unauthorized access, use or alteration of your transmissions or content. In no event shall our total aggregate liability exceed the total amount paid by you to Adsbooster in the three (3) months preceding the incident.
            </p>

            <h2 id="indemnity">13. Indemnity</h2>
            <p>
                You agree to defend, indemnify, and hold harmless Adsbooster and its licensees and licensors, and their employees, contractors, agents, officers and directors, from and against any and all claims, damages, obligations, losses, liabilities, costs or debt, and expenses (including but not limited to attorney's fees), resulting from or arising out of: (a) your use and access of the service; (b) your violation of any term of these Terms; (c) your violation of any third-party right, including without limitation any copyright, property or privacy right; or (d) any claim that your content or ad campaigns caused damage to a third party or violated ad network policies.
            </p>

            <h2 id="law">14. Governing law and disputes</h2>
            <p>
                These Terms are governed by the laws of the <strong>Federal Republic of Nigeria</strong>. The platform operates on West Africa Time (Africa/Lagos) — every schedule, billing cycle and campaign window is interpreted in Lagos time.
            </p>
            <p>
                If you have a dispute with us, contact <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> first — most issues are resolved through support without anything more formal. If we cannot resolve it within a reasonable time, the courts of <strong>Lagos State, Nigeria</strong> have exclusive jurisdiction, and you and Adsbooster each submit to them.
            </p>

            <h2 id="changes">15. Changes to these terms</h2>
            <p>
                We may revise these Terms at any time. For material changes we will notify you by email to your registered address and/or in your dashboard before they take effect. The "Last updated" date at the top of this page always shows the current version. Continued use of the platform after a change takes effect constitutes acceptance of the revised Terms.
            </p>

            <h2 id="contact">16. Contact</h2>
            <p>
                Questions about these Terms? Email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> and we will route it to the right team.
            </p>

            <div class="tw-mt-8 pt-4 border-top border-neutral-800">
                <p class="tw-text-xs text-white-50 mb-2">Related legal pages</p>
                <div class="d-flex gap-3 flex-wrap">
                    <a href="<?= url('privacy') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Policy &rarr;</a>
                    <a href="<?= url('cookie-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Cookie Policy &rarr;</a>
                    <a href="<?= url('acceptable-use-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Acceptable Use &rarr;</a>
                    <a href="<?= url('refund-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Billing &amp; Refunds &rarr;</a>
                    <a href="<?= url('data-processing-agreement') ?>" class="text-main-600 fw-semibold tw-text-sm">Data Processing Agreement &rarr;</a>
                    <a href="<?= url('ai-disclaimer') ?>" class="text-main-600 fw-semibold tw-text-sm">AI &amp; Advertising Disclaimer &rarr;</a>
                    <a href="<?= url('dmca') ?>" class="text-main-600 fw-semibold tw-text-sm">Copyright &amp; DMCA &rarr;</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
