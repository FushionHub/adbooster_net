<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';

$siteName     = get_setting('site_name', 'Adsbooster.net');
$supportEmail = get_setting('site_email', 'support@adsbooster.net');

$pageTitle = 'Data Processing Agreement — ' . $siteName;
require_once __DIR__ . '/includes/header.php';
?>

<section class="section-padding py-5" style="min-height: 80vh;">
    <div class="container max-w-1000-px">
        <div class="tw-mb-10 text-center">
            <span class="badge bg-main-600 bg-opacity-15 text-main-600 border border-main-600 border-opacity-25 rounded-pill tw-px-4 tw-py-2 tw-text-xs fw-bold text-uppercase tw-mb-3">
                Legal &amp; Governance
            </span>
            <h1 class="h2 text-white fw-bold">Data Processing Agreement</h1>
            <p class="text-white-50 tw-mt-2">Version 1.0 &middot; December 2026</p>
            <p class="text-white-50 tw-mt-1">The terms on which we process personal data on your behalf when you use Adsbooster to publish content, run campaigns and deliver conversion events — aligned with the Nigeria Data Protection Act 2023 (NDPA) and GDPR Article 28 where the GDPR applies.</p>
        </div>

        <div class="legal-prose">
            <nav class="legal-toc" aria-label="Data Processing Agreement contents">
                <p>On this page</p>
                <ol>
                    <li><a href="#roles">1. Roles of the parties</a></li>
                    <li><a href="#scope">2. Scope and subject matter</a></li>
                    <li><a href="#data">3. Data and data subjects</a></li>
                    <li><a href="#instructions">4. Your instructions and responsibilities</a></li>
                    <li><a href="#obligations">5. Our obligations as processor</a></li>
                    <li><a href="#subprocessors">6. Sub-processors</a></li>
                    <li><a href="#transfers">7. International transfers</a></li>
                    <li><a href="#security">8. Security measures</a></li>
                    <li><a href="#breach">9. Personal-data breaches</a></li>
                    <li><a href="#rights">10. Data-subject rights</a></li>
                    <li><a href="#retention">11. Return and deletion</a></li>
                    <li><a href="#audit">12. Audits and evidence</a></li>
                    <li><a href="#liability">13. Liability</a></li>
                    <li><a href="#general">14. General terms</a></li>
                    <li><a href="#contact">15. Contact</a></li>
                </ol>
            </nav>

            <h2 id="roles">1. Roles of the parties</h2>
            <p>
                When you use <?= e($siteName) ?> ("Adsbooster", "we", "us") to process personal data that belongs to <strong>you or your business</strong> — publishing your content, launching and managing your advertising campaigns, and delivering the conversion events you configure — you are the <strong>controller</strong> and Adsbooster acts as your <strong>processor</strong>. This agreement sets out the terms of that processing.
            </p>
            <p>
                For our own account data (your login, billing relationship, support correspondence and product usage), Adsbooster is the <strong>controller</strong>; that processing is described in the <a href="<?= url('privacy') ?>">Privacy Policy</a>, not here.
            </p>

            <h2 id="scope">2. Scope and subject matter</h2>
            <p>
                <strong>Duration:</strong> for as long as your account is active and your data is retained afterwards under section 11.
            </p>
            <p>
                <strong>Nature and purpose of the processing:</strong> operating the platform features you use — scheduling and publishing posts and creatives through our gateway, creating and managing advertising campaigns, delivering server-side conversion events to the ad platforms you select, retrieving and storing lead-form submissions, and providing support, reporting and notifications for those features.
            </p>

            <h2 id="data">3. Data and data subjects</h2>
            <ul>
                <li><strong>Data subjects</strong> — your customers, leads and audience: people who see, click, message or convert on your campaigns; people who submit your lead forms; and (where you publish) the audience of your connected accounts.</li>
                <li><strong>Categories of personal data</strong> — the content and settings you submit (posts, captions, creatives, campaign copy, targeting selections); identifiers of the accounts you connect; the conversion events you configure (which may include hashed customer-matching information such as email, phone or IP where you enable it, event values, order identifiers and attribution identifiers); lead-form submissions (name, email, phone and any questions you configure); and technical delivery data (event ids, timestamps, delivery status).</li>
            </ul>
            <div class="legal-note">
                <p><strong>You decide what is in your campaigns and events.</strong> Do not send us special-category data (health, religion, politics, biometrics and similar) unless you have separately ensured a lawful basis — the platform is not designed for it and we do not request it.</p>
            </div>

            <h2 id="instructions">4. Your instructions and responsibilities</h2>
            <p>
                By configuring a campaign, connection, tracking destination or lead form, you instruct us to process the related data for that feature. As controller you are responsible for:
            </p>
            <ul>
                <li>having a lawful basis for the processing you configure, and for any consent (for example consent to forward conversion events or to message leads);</li>
                <li>the accuracy and lawfulness of the content, audiences and event data you submit;</li>
                <li>complying with the terms of the connected platforms (Meta, Google, TikTok, Snapchat, Pinterest, X, LinkedIn, Reddit and the other networks available through our gateway) — including their lead-generation and advertising terms and any Page/WhatsApp Business pairing requirements;</li>
                <li>your own privacy disclosures to the people in your audiences and lead lists;</li>
                <li>responding to data-subject requests that concern data you control — we will assist under section 10.</li>
            </ul>
            <p>
                We will process only on your documented instructions (including these settings) unless required to do otherwise by law, in which case we will tell you before processing unless the law forbids it.
            </p>

            <h2 id="obligations">5. Our obligations as processor</h2>
            <ul>
                <li>Process personal data only for the purposes in section 2 and on your instructions.</li>
                <li>Keep personnel who access personal data under confidentiality obligations and give access only to those who need it to run the service.</li>
                <li>Implement and maintain the security measures in section 8.</li>
                <li>Not sell or share personal data processed on your behalf, and not retain, use or disclose it outside the agreement — including for our own advertising or for training AI models.</li>
                <li>Assist you with data-protection impact assessments and with consultations with a supervisory authority where your use of the platform triggers them.</li>
                <li>Notify you if an instruction infringes data-protection law (to the extent we can identify that).</li>
                <li>Make available the information needed to demonstrate compliance with this agreement.</li>
            </ul>

            <h2 id="subprocessors">6. Sub-processors</h2>
            <p>
                You agree that we may engage the following sub-processors to deliver the service. Each is bound by written obligations at least as protective as this agreement.
            </p>
            <div class="table-responsive">
                <table class="legal-table">
                    <thead>
                        <tr><th>Sub-processor</th><th>Role in your processing</th></tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>Zernio</strong></td>
                            <td>Our single infrastructure gateway: it delivers posts, creatives and campaign settings to the connected platforms, provisions account connections, and relays conversion events to the ad networks you select.</td>
                        </tr>
                        <tr>
                            <td><strong>Hosting provider</strong></td>
                            <td>Stores and serves the application and its databases.</td>
                        </tr>
                        <tr>
                            <td><strong>Email delivery provider</strong></td>
                            <td>Sends transactional notifications you expect (campaign and post status, receipts, security alerts).</td>
                        </tr>
                        <tr>
                            <td><strong>AI providers (Groq, NVIDIA NIM)</strong></td>
                            <td>Process the text prompts needed to generate copy, advice or audits you request. Text-only: no media is sent. See the <a href="<?= url('privacy') ?>">Privacy Policy</a>, section 6.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p>
                <strong>Payment processors — Paystack and Flutterwave</strong> — handle your payments under their own terms and act as independent controllers for the payment data you enter on their hosted checkout; they are not processing on your behalf as part of this agreement.
            </p>
            <p>
                <strong>Changes:</strong> we will announce additions to this list through your dashboard (and by email for subscription holders) before the new sub-processor processes your data, so you can raise objections. If you object on reasonable data-protection grounds and we cannot resolve them, you may cancel the affected feature or your subscription.
            </p>

            <h2 id="transfers">7. International transfers</h2>
            <p>
                Some sub-processors and the connected platforms operate outside Nigeria. Where personal data processed on your behalf is transferred out of Nigeria, we apply the transfer requirements of the NDPA 2023 and, where the GDPR applies, appropriate safeguards such as the European Commission's standard contractual clauses. You can request the current detail of which providers handle your data and from where by writing to <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>.
            </p>

            <h2 id="security">8. Security measures</h2>
            <ul>
                <li>TLS encryption in transit for the application and for gateway calls; passwords stored only as one-way hashes.</li>
                <li>Two-factor authentication support for accounts, and required two-factor for elevated staff privileges.</li>
                <li>Role-based access control and tenant isolation: platform-side access to customer data is limited to what the task requires, and record-level ownership checks prevent one customer reading another's data.</li>
                <li>Gateway credentials held in server-side configuration outside the codebase and never exposed to browser JavaScript.</li>
                <li>CSRF protection on state-changing requests; prepared statements for database access; output escaping by default.</li>
                <li>Security logging of administrative and authentication events, reviewed and retained per the <a href="<?= url('privacy') ?>">Privacy Policy</a>.</li>
            </ul>

            <h2 id="breach">9. Personal-data breaches</h2>
            <p>
                If we become aware of a personal-data breach affecting data processed on your behalf, we will notify you without undue delay after becoming aware, with the information available to us: the nature of the breach, the categories and approximate number of data subjects and records concerned, the likely consequences, and the measures we have taken or propose. Where a breach is likely to result in a risk, notifying the regulator (the Nigeria Data Protection Commission, or your local authority where the GDPR applies) and the affected people is the controller's duty — we will provide the information and assistance you need to do that.
            </p>

            <h2 id="rights">10. Data-subject rights</h2>
            <p>
                We assist you in responding to requests from the people in your data — access, correction, deletion, objection and the rest of the rights in the <a href="<?= url('privacy') ?>">Privacy Policy</a>. Leads you collect through the platform are visible to you in the leads inbox, where you can view and export them; for anything that needs our involvement, email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>.
            </p>

            <h2 id="retention">11. Return and deletion</h2>
            <ul>
                <li>Data processed on your behalf is retained while your account is active and as described in the <a href="<?= url('privacy') ?>">Privacy Policy</a>.</li>
                <li>When you delete a campaign, connection, lead list or your account, the corresponding data is deleted from the active systems; financial records we must keep by law are retained for the legal period.</li>
                <li>On account deletion you can first export your data (JSON archive and CSV ledger) from the <a href="<?= url('privacy-center') ?>">Privacy Center</a> — that is the "return" of your data in a portable format.</li>
                <li>Copies in encrypted backups are deleted as the backups rotate.</li>
            </ul>

            <h2 id="audit">12. Audits and evidence</h2>
            <p>
                Because the platform runs on shared infrastructure, we do not offer on-site customer audits. We make available instead: this agreement and the <a href="<?= url('privacy') ?>">Privacy Policy</a> as the documented record of our processing, the security summary in section 8, and answers to reasonable written security questionnaires. Where we obtain third-party security attestations, we will summarize them on request.
            </p>

            <h2 id="liability">13. Liability</h2>
            <p>
                Each party's liability under this agreement is as set out in the <a href="<?= url('terms') ?>">Terms of Service</a>; this agreement does not extend or reduce those limits. Nothing here limits liability that cannot be limited by law.
            </p>

            <h2 id="general">14. General terms</h2>
            <ul>
                <li>This agreement is incorporated into the Terms of Service and applies from your first use of the platform features that process data on your behalf (version 1.0 above).</li>
                <li>It is governed by the same law and dispute rules as the Terms of Service.</li>
                <li>If a court finds any part unenforceable, the rest stays in force.</li>
                <li>We may update it to reflect changes in the service or the law; material changes are announced in advance per section 6.</li>
            </ul>

            <h2 id="contact">15. Contact</h2>
            <p>
                Data-protection and DPA enquiries: <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> (put "DPA" in the subject line).
            </p>

            <div class="tw-mt-8 pt-4 border-top border-neutral-800">
                <p class="tw-text-xs text-white-50 mb-2">Related legal pages</p>
                <div class="d-flex gap-3 flex-wrap">
                    <a href="<?= url('privacy') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Policy &rarr;</a>
                    <a href="<?= url('terms') ?>" class="text-main-600 fw-semibold tw-text-sm">Terms of Service &rarr;</a>
                    <a href="<?= url('cookie-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Cookie Policy &rarr;</a>
                    <a href="<?= url('acceptable-use-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Acceptable Use &rarr;</a>
                    <a href="<?= url('refund-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Billing &amp; Refunds &rarr;</a>
                    <a href="<?= url('privacy-center') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Center &rarr;</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
