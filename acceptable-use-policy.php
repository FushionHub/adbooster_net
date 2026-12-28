<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';

$siteName     = get_setting('site_name', 'Adsbooster.net');
$supportEmail = get_setting('site_email', 'support@adsbooster.net');

$pageTitle = 'Acceptable Use Policy — ' . $siteName;
require_once __DIR__ . '/includes/header.php';
?>

<section class="section-padding py-5" style="min-height:80vh;">
    <div class="container max-w-1000-px">
        <div class="tw-mb-10 text-center">
            <span class="badge bg-main-600 bg-opacity-15 text-main-600 border border-main-600 border-opacity-25 rounded-pill tw-px-4 tw-py-2 tw-text-xs fw-bold text-uppercase tw-mb-3">
                Legal &amp; Governance
            </span>
            <h1 class="h2 text-white fw-bold">Acceptable Use Policy</h1>
            <p class="text-white-50 tw-mt-2">Last updated: December 2026</p>
            <p class="text-white-50 tw-mt-1">What you may not do with <?= e($siteName) ?> — and what happens if you do</p>
        </div>

        <div class="legal-prose">
            <nav class="legal-toc" aria-label="Acceptable Use Policy contents">
                <p>On this page</p>
                <ol>
                    <li><a href="#scope">1. Scope</a></li>
                    <li><a href="#content">2. Prohibited content</a></li>
                    <li><a href="#uses">3. Prohibited uses</a></li>
                    <li><a href="#ads">4. Ads &amp; platform policies</a></li>
                    <li><a href="#ai">5. Misuse of AI tools</a></li>
                    <li><a href="#marketplace">6. Marketplace abuse</a></li>
                    <li><a href="#enforcement">7. Enforcement</a></li>
                    <li><a href="#reporting">8. Reporting &amp; appeals</a></li>
                    <li><a href="#changes">9. Changes</a></li>
                </ol>
            </nav>

            <h2 id="scope">1. Scope</h2>
            <p>
                This Acceptable Use Policy ("AUP") is part of our <a href="<?= url('terms') ?>">Terms of Service</a> and applies to everyone who uses <?= e($siteName) ?> — the website, dashboard, API, publishing and scheduling tools, ad campaign tools, AI text tools, and the marketplace and community features. It exists to keep the platform safe and usable, and to keep our users on the right side of the law and of the networks they publish and advertise on.
            </p>

            <h2 id="content">2. Prohibited content</h2>
            <p>You may not create, upload, publish, schedule, advertise or distribute content that is:</p>
            <ul>
                <li><strong>Fraudulent or deceptive</strong> — scams, get-rich-quick schemes, fake giveaways, phishingsites, doctored "proof" of results, or content designed to steal money, credentials or personal data.</li>
                <li><strong>Impersonating</strong> a real person, brand, organisation or platform — including clone accounts, fake support agents, and unauthorised use of anyone's name, logo or identity.</li>
                <li><strong>Illegal</strong>, or that promotes illegal goods, services or activity — including contraband, unlicensed pharmaceuticals, stolen data, weapons trafficking, or any product that is prohibited by law where you or your audience are located.</li>
                <li><strong>Intellectual-property infringing</strong> — unlicensed use of music, images, video, software, trademarks or other people's creative work.</li>
                <li><strong>Hateful or violent</strong> — hate speech, harassment, bullying, threats, glorification of violence, or content that targets people on the basis of protected characteristics.</li>
                <li><strong>Sexually explicit</strong> — including any sexualised content involving minors, and non-consensual intimate or deepfake material.</li>
                <li><strong>Harmful to devices</strong> — malware, ransomware, trojans, viruses, phishing kits, or links engineered to compromise visitors.</li>
                <li><strong>Politically or socially sensitive in a deceptive way</strong> — undisclosed political or issue advertising, or content that interferes with elections or civic processes in breach of applicable transparency rules.</li>
            </ul>

            <h2 id="uses">3. Prohibited uses of the platform</h2>
            <ul>
                <li><strong>Breaking the law</strong> — using the platform for any unlawful purpose, or to violate the Nigeria Data Protection Act 2023, the NDPR, or any other law that applies to you.</li>
                <li><strong>Circumventing security</strong> — probing, scanning or testing the vulnerability of the platform without our written permission; bypassing authentication, rate limits, usage caps or credit metering; accessing other users' accounts or data.</li>
                <li><strong>Interfering with the service</strong> — overloading, disrupting or degrading the platform, or interfering with other users' use of it.</li>
                <li><strong>Scraping and harvesting</strong> — extracting user data, listings, profiles or content from the platform by automated means, except through our published <a href="<?= url('developer-docs') ?>">REST API</a> within its limits.</li>
                <li><strong>Spam</strong> — unsolicited bulk messaging, serial unwanted connection requests, or using community features (chat, reviews, jobs) primarily to spam.</li>
                <li><strong>Evasion</strong> — creating new accounts to get around a suspension, limit or ban.</li>
                <li><strong>Reselling the service</strong> — reselling, sublicensing or white-labelling your access without a written agreement with us (agencies should use the <a href="<?= url('agency-portal') ?>">agency portal</a>).</li>
                <li><strong>Reverse engineering</strong> — decompiling or reverse engineering the platform or its APIs except to the extent allowed by law.</li>
                <li><strong>Putting others at risk</strong> — anything that exposes Adsbooster, its users or its gateway and platform partners to legal or security risk.</li>
            </ul>

            <h2 id="ads">4. Ads and platform policy violations</h2>
            <p>
                Everything you publish or advertise through the platform goes to third-party networks (Meta, Google, TikTok, Snapchat, Pinterest and others) through our gateway. You must comply with:
            </p>
            <ul>
                <li>the advertising policies and community standards of each network you use — including their rules on prohibited and restricted categories, targeting, misleading claims and AI-generated material;</li>
                <li>advertising and consumer-protection law in the places where your ads are shown, including required disclosures such as <code>#ad</code> or <code>#sponsored</code>;</li>
                <li>the terms of the accounts you connect.</li>
            </ul>
            <p>
                Prohibited or restricted categories typically include (but are not limited to): illegal or dangerous products, counterfeit goods, adult content, gambling where unlicensed, miracle health and financial claims, and deceptive "before/after" or earnings claims. The networks' own lists are authoritative — read them before you spend.
            </p>
            <p>
                We may reject or refuse to run campaigns that we reasonably believe breach this section, and networks may reject, restrict or pause your campaigns on their side. See also the <a href="<?= url('ai-disclaimer') ?>">AI &amp; Advertising Disclaimer</a>.
            </p>

            <h2 id="ai">5. Misuse of the AI tools</h2>
            <p>
                Our AI tools generate text only. You may not use them to:
            </p>
            <ul>
                <li>produce content that is prohibited under <a href="#content">section 2</a> — fraud, impersonation, hate, harassment, illegal offers and so on;</li>
                <li>fabricate reviews, testimonials or endorsements, or present AI-written text as a real person's genuine experience;</li>
                <li>impersonate real individuals or organisations in messages sent through the platform;</li>
                <li>generate content that infringes third-party rights.</li>
            </ul>

            <h2 id="marketplace">6. Marketplace and community abuse</h2>
            <ul>
                <li><strong>Fraud</strong> — taking payment or escrow without delivering, or manipulating the escrow or dispute process.</li>
                <li><strong>Fake engagement</strong> — self-dealing reviews, shilling, undisclosed paid endorsements, or inflating ratings.</li>
                <li><strong>Off-platform fee avoidance</strong> — using the marketplace to find and complete deals while deliberately avoiding the platform's processes where they are required.</li>
                <li><strong>Misrepresented services</strong> — listings that lie about what is offered, delivery times, pricing or qualifications.</li>
                <li><strong>Abusing escrow</strong> — claiming escrow releases you have not earned, or disputing in bad faith.</li>
            </ul>

            <h2 id="enforcement">7. Enforcement</h2>
            <p>
                We may review content and activity where we have reason to believe this policy has been breached. Depending on what we find, we may:
            </p>
            <ul>
                <li>remove, edit or refuse to publish content;</li>
                <li>limit or block features, campaigns or API access;</li>
                <li>hold or return escrowed funds according to the escrow rules;</li>
                <li>suspend or terminate the account (see <a href="<?= url('terms') ?>#termination">section 10 of the Terms</a>);</li>
                <li>report activity to the relevant platforms, payment providers or authorities where we reasonably believe it is unlawful or where we are required to.</li>
            </ul>
            <p>
                We aim to be proportionate: minor or first-time issues are usually met with a warning or a content takedown rather than immediate termination, unless the risk is serious, repeated or unlawful.
            </p>

            <h2 id="reporting">8. Reporting a violation and appeals</h2>
            <ul>
                <li><strong>To report</strong> content or an account that breaches this policy — including fraud, impersonation or illegal advertising — email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> with the account or content link and why you believe it violates this policy.</li>
                <li><strong>To appeal</strong> an enforcement action on your account — email the same address from the email registered to the account, explain what happened, and we will review it and respond.</li>
            </ul>

            <h2 id="changes">9. Changes to this policy</h2>
            <p>
                We may update this policy from time to time. The "Last updated" date at the top always shows the current version, and material changes will be announced on the platform or by email.
            </p>

            <div class="tw-mt-8 pt-4 border-top border-neutral-800">
                <p class="tw-text-xs text-white-50 mb-2">Related legal pages</p>
                <div class="d-flex gap-3 flex-wrap">
                    <a href="<?= url('terms') ?>" class="text-main-600 fw-semibold tw-text-sm">Terms of Service &rarr;</a>
                    <a href="<?= url('privacy') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Policy &rarr;</a>
                    <a href="<?= url('cookie-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Cookie Policy &rarr;</a>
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
