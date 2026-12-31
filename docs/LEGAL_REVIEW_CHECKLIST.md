# Legal Pages — Counsel Review Checklist

Purpose: every factual claim on the six legal pages checked against the
codebase on 2026-12-31. Items marked **Verified** match live behaviour.
Items marked **Counsel** need a qualified lawyer — no code change can
settle them, and nothing here invents legal guarantees.

Pages: `privacy.php`, `terms.php`, `cookie-policy.php`,
`refund-policy.php`, `acceptable-use-policy.php`,
`data-processing-agreement.php` (all carry last-updated/version + print layout).

## Verified against code

| Claim | Code evidence |
|-------|---------------|
| GTM loads only after consent; container `GTM-NZDVJ9PK`; Consent Mode default precedes load; choices can be reopened/revoked | `includes/cookie_consent.php` (loader, reopen FAB), `privacy-center.php` (history + re-open), tests `CookieConsentGtmTest` |
| Payments via Paystack/Flutterwave; card details go to them, not Adsbooster | `modules/payment_gateways.php`, `modules/payments.php` (hosted checkout + signed webhook verification) |
| Campaign launch fee auto-refunded to the ad-credits wallet on permanent network rejection (committed cost, once, notified); temporary failures stay queued | `modules/AsyncQueue.php` launch handler (`credits_refunded_at` once-guard around line 840–1026) |
| Failed AI generations restore the credit automatically | `modules/ai_engine.php` `refundCredits()` on provider failure |
| Zernio is the sole social/ads platform processor; Meta/TikTok named as destinations reached through it | `modules/ThirdPartyGateway.php` (single gateway), `privacy.php` processor wording |
| "We do not sell your personal data" | No analytics/data-sale code path exists; outbound calls are payment (Paystack/Flutterwave), AI text providers (Groq/Gemini/NVIDIA, user-initiated features), Zernio (user-connected accounts), email (SMTP/PHPMailer) |
| Webhook targets are public URLs only | `WebhookSender::isAllowedTarget()` SSRF gate (PR #37) |
| AI output must never be presented as a real testimonial/endorsement | Policy enforced in prompts (`modules/ai_engine.php`, `modules/ai_agent.php`) + stated in `ai-disclaimer.php` and AUP |

## Counsel decisions needed (not code-verifiable)

1. **Subscription refund terms** (14-day first-charge window, <10% credit use): currently a support-process promise (email request, 2-day acknowledge / 10-day decision). Confirm this matches the intended commercial policy and any statutory withdrawal rights in target markets (NG/EU/UK/US).
2. **Data-retention periods** stated in Privacy/DPA vs actual purge jobs: confirm each stated period has an operational deletion path or amend the text.
3. **Sub-processor list completeness**: Zernio, Paystack, Flutterwave, Groq, Google (Gemini + sign-in), NVIDIA, SMTP provider, hosting — confirm names/categories and locations (incl. cross-border transfers) are complete and current.
4. **Tax wording** ("added at checkout where required"): confirm VAT/sales-tax duties per jurisdiction of sale; nothing in code computes tax.
5. **Age eligibility, governing law, liability caps, arbitration**: pure legal drafting — untouched by engineering.
6. **Cookie table accuracy**: every row in `cookie-policy.php` should map to a cookie/storage key the code actually writes (consent suite + session/remember-me + framework). Recheck after any frontend change.
7. **DPA execution**: if enterprise customers sign DPAs, confirm SCCs/UK IDTA or local equivalents are attached out-of-band; the page itself grants no certifications.

## Standing rule

Any future change to consent, tracking, payments, refunds, subprocessors
or retention must update the matching legal page in the same PR, and this
checklist re-verified. Legal text is never generated or "improved" by
engineering beyond factual alignment.
