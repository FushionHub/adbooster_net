<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';

$siteName     = get_setting('site_name', 'Adsbooster.net');
$supportEmail = get_setting('site_email', 'support@adsbooster.net');

$pageTitle = 'Billing, Credits & Refunds — ' . $siteName;
require_once __DIR__ . '/includes/header.php';
?>

<section class="section-padding py-5" style="min-height:80vh;">
    <div class="container max-w-1000-px">
        <div class="tw-mb-10 text-center">
            <span class="badge bg-main-600 bg-opacity-15 text-main-600 border border-main-600 border-opacity-25 rounded-pill tw-px-4 tw-py-2 tw-text-xs fw-bold text-uppercase tw-mb-3">
                Legal &amp; Governance
            </span>
            <h1 class="h2 text-white fw-bold">Billing, Credits &amp; Refunds</h1>
            <p class="text-white-50 tw-mt-2">Last updated: December 2026</p>
            <p class="text-white-50 tw-mt-1">How subscriptions and credits work, when a refund is issued, and how to ask for one</p>
        </div>

        <div class="legal-prose">
            <nav class="legal-toc" aria-label="Billing and refunds contents">
                <p>On this page</p>
                <ol>
                    <li><a href="#buy">1. What you can buy</a></li>
                    <li><a href="#charged">2. When credits are charged</a></li>
                    <li><a href="#launch">3. Campaign launch refunds</a></li>
                    <li><a href="#refundable">4. What is / isn't refundable</a></li>
                    <li><a href="#subscription">5. Subscriptions &amp; cancellation</a></li>
                    <li><a href="#request">6. How to request a refund</a></li>
                    <li><a href="#prices">7. Prices, taxes &amp; currency</a></li>
                    <li><a href="#contact">8. Contact</a></li>
                </ol>
            </nav>

            <h2 id="buy">1. What you can buy</h2>
            <ul>
                <li><strong>A subscription</strong> — monthly or annual access to a plan tier. This unlocks features and includes a credit allowance each billing period. Plans are listed in the <a href="<?= url('pricing-plan') ?>">pricing page</a> and managed in the <a href="<?= url('billing') ?>">Billing Center</a>.</li>
                <li><strong>Ad credits</strong> — your naira wallet for launching paid campaigns and funding bounty escrow. ₦1 of ad credits = ₦1 of committed ad budget.</li>
                <li><strong>AI credits</strong> — consumed by the text-based AI tools (copywriting, growth advice, audits). Each action shows its credit cost before you confirm it.</li>
            </ul>
            <p>
                Payments are taken in <strong>Nigerian Naira (₦)</strong> through <strong>Paystack</strong> or <strong>Flutterwave</strong>. Your card or bank details go to them, not to us — we only receive the outcome of the payment.
            </p>

            <h2 id="charged">2. When credits are used</h2>
            <p>
                A credit is deducted only when an action <strong>actually completes</strong>. If a generation fails or is cancelled before a result is produced, <strong>no credit is taken</strong>; if a charge was taken and then the action failed, the credit is <strong>restored automatically</strong>. If you believe a charge was taken in error, contact support and we will verify and restore it.
            </p>

            <h2 id="launch">3. Campaign launch refunds (automatic)</h2>
            <div class="legal-note">
                <p><strong>If the ad network permanently rejects your campaign launch, the launch fee is refunded to you automatically.</strong> The exact amount debited from your ad credits wallet — the committed campaign cost (lifetime budget, or daily budget × campaign days) — is credited back once, and you are notified. No email needed.</p>
            </div>
            <ul>
                <li>The refund goes back to your <strong>ad credits wallet</strong> (the same wallet the debit came from), not to your bank card.</li>
                <li>The rejected campaign is closed and marked as refunded. It cannot be relaunched for free — <strong>re-create the campaign</strong> to try again.</li>
                <li>A temporary gateway or network failure is <em>not</em> a rejection: the campaign stays queued and retryable, and the commitment stays reserved until it launches or is rejected.</li>
                <li>Once a campaign is live and spending, budget spent with the ad network is governed by that network's rules and is not refundable by us.</li>
            </ul>

            <h2 id="refundable">4. What is and isn't refundable</h2>
            <h3>Refundable</h3>
            <ul>
                <li>A <strong>campaign launch fee</strong> when the ad network permanently rejects the launch (automatic, see above).</li>
                <li>A <strong>first subscription</strong> charge, cancelled within <strong>14 days</strong> of that first charge, with less than <strong>10%</strong> of the included credits used.</li>
                <li>A <strong>duplicate or accidental charge</strong> (double-click, wrong amount, charged twice for one payment).</li>
                <li>A charge taken for an action that <strong>demonstrably failed</strong> and was not automatically restored.</li>
                <li><strong>Escrowed bounty funds</strong> where the bounty is cancelled or resolved in the brand's favour — the escrowed amount returns to the brand's wallet under the escrow rules.</li>
                <li>Where consumer law in your country gives you a statutory right of withdrawal.</li>
            </ul>
            <h3>Not refundable</h3>
            <ul>
                <li><strong>AI credits already consumed</strong> by a completed generation.</li>
                <li><strong>Subscription time already used</strong>, after the 14-day first-charge window.</li>
                <li><strong>Ad budget spent</strong> by a live campaign on Meta, Google, TikTok, Snapchat or any other network — that money is spent with them, under their refund rules.</li>
                <li><strong>Credits left unused</strong> at the end of a paid period (they expire with the period — export anything you need first).</li>
                <li><strong>Accounts closed for violating</strong> our <a href="<?= url('terms') ?>">Terms</a> or <a href="<?= url('acceptable-use-policy') ?>">Acceptable Use Policy</a>.</li>
            </ul>

            <h2 id="subscription">5. Subscriptions and cancellation</h2>
            <p>
                You can cancel at any time from the <a href="<?= url('billing') ?>">Billing Center</a>. Cancelling stops the next renewal; it does not refund the current period. Unused credits stay on your account until the end of the paid period, then expire.
            </p>
            <p>
                <strong>Price changes:</strong> if we change a plan price, we give at least <strong>30 days' notice</strong> by email. The new price applies from your next renewal after that notice, and you can cancel before it takes effect and keep the old price for the period you already paid for.
            </p>

            <h2 id="request">6. How to request a refund</h2>
            <p>
                Launch-fee refunds after a rejected launch are automatic — you do not need to ask. For everything else, email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> with:
            </p>
            <ol>
                <li>The email address on your account.</li>
                <li>The date, amount and reference of the charge (your Paystack or Flutterwave reference helps).</li>
                <li>A short description of the problem, and any error message you saw.</li>
            </ol>
            <p>
                We acknowledge requests within <strong>2 business days</strong> and aim to decide within <strong>10 business days</strong>. Approved refunds are returned to the <strong>original payment method</strong>; your bank or payment provider may take a further 5–10 business days to post it. Wallet-credit refunds are applied to your ad credits wallet immediately on approval.
            </p>

            <h2 id="prices">7. Prices, taxes and currency</h2>
            <p>
                All prices, wallets and refunds are in <strong>Nigerian Naira (₦)</strong>. Where we are required to collect a tax or similar charge, it is added at checkout. You are responsible for any tax your own jurisdiction levies on your purchase.
            </p>

            <h2 id="contact">8. Contact</h2>
            <p>
                Billing questions? Email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> — or open a ticket from your dashboard.
            </p>

            <div class="tw-mt-8 pt-4 border-top border-neutral-800">
                <p class="tw-text-xs text-white-50 mb-2">Related legal pages</p>
                <div class="d-flex gap-3 flex-wrap">
                    <a href="<?= url('terms') ?>" class="text-main-600 fw-semibold tw-text-sm">Terms of Service &rarr;</a>
                    <a href="<?= url('privacy') ?>" class="text-main-600 fw-semibold tw-text-sm">Privacy Policy &rarr;</a>
                    <a href="<?= url('cookie-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Cookie Policy &rarr;</a>
                    <a href="<?= url('acceptable-use-policy') ?>" class="text-main-600 fw-semibold tw-text-sm">Acceptable Use &rarr;</a>
                    <a href="<?= url('data-processing-agreement') ?>" class="text-main-600 fw-semibold tw-text-sm">Data Processing Agreement &rarr;</a>
                    <a href="<?= url('billing') ?>" class="text-main-600 fw-semibold tw-text-sm">Billing Center &rarr;</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
