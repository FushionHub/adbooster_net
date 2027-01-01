# Features — every feature explained, step by step

This guide explains what every feature does and how to use it, in plain language.
Screenshots are captured from the running platform. For installation, see
[installation.md](installation.md).

**Contents**

1. [Getting started & the welcome wizard](#1-getting-started--the-welcome-wizard)
2. [Connecting your accounts](#2-connecting-your-accounts)
3. [Attaching your creative (upload & AI copywriting)](#3-attaching-your-creative-upload--ai-copywriting)
4. [Ad-to-social cross-posting](#4-ad-to-social-cross-posting)
5. [Post Creator & publishing](#5-post-creator--publishing)
6. [Content Calendar & reminders](#6-content-calendar--reminders)
7. [Comments & post results](#7-comments--post-results)
8. [Ad Launcher (paid campaigns)](#8-ad-launcher-paid-campaigns)
9. [Campaign Manager (pause / resume / scale)](#9-campaign-manager)
10. [Competitor Ad Spy](#10-competitor-ad-spy)
11. [Audience Builder](#11-audience-builder)
12. [A/B Test Studio](#12-ab-test-studio)
13. [Anti-burn Auto-Pilot](#13-anti-burn-auto-pilot)
14. [Store Import (Shopify / WooCommerce)](#14-store-import)
15. [Business Directory](#15-business-directory)
16. [Talent Marketplace & P2P Chat](#16-talent-marketplace--p2p-chat)
17. [Referral Programme](#17-referral-programme)
18. [Plans, payments & billing](#18-plans-payments--billing)
19. [Two-factor login & account safety](#19-two-factor-login--account-safety)
20. [Developer API & webhooks](#20-developer-api--webhooks)
21. [Admin control suite](#21-admin-control-suite)

---

## 1. Getting started & the welcome wizard

The first time you sign in, a four-step onboarding wizard appears
(`onboarding.php`, plus a dismissible quick-guide popup):

1. **Connect your accounts** — starts the real Zernio OAuth flows (organic + ads).
2. **Take a look around** — quick links to the three main studios.
3. **Magic onboarding (optional)** — paste your website URL (or upload a PDF
   brief): the platform drafts a campaign plan (headline, primary text, CTA),
   a 30-day organic calendar (saved as editable drafts), and a WhatsApp /
   comment-to-DM opener script for your review, then deep-links into the Ad
   Launcher prefilled — nothing launches without you.
4. **Finish setup** — or use **Skip for later** to continue using the site and get
   the popup again next session, or tick **Don't show again** to make it disappear
   permanently. A small floating "Finish setup" chip stays in the corner either way.


## 2. Connecting your accounts

This single page links every social network (for posting) and every ad network
(for paid ads).

1. Click **Connect** on a network.
2. A window from that network's own website opens — sign in and approve there.
   **Your password never touches this platform.**
3. You are returned to the page and the platform **checks with the gateway** that
   the connection really exists before it is stored. If the sign-in was not
   completed, you get an honest error instead of a fake "connected".
4. Disconnect any account at any time from the same page.

> Google Ads and the other ad networks connect the same way and power the Ad
> Launcher. LinkedIn/Pinterest ads also connect here.


## 3. Attaching your creative (upload & AI copywriting)

Media is attached by **direct upload** — no generation studio is involved.

1. In the **Post Creator** or the **Ad Launcher**, click the upload area (or drag a
   file onto it) and pick an image or video from your device — JPG, PNG, WebP, GIF,
   MP4 or MOV, up to 50 MB.
2. The moment a file is chosen it renders **live inside the phone mockup preview** —
   images and videos both, with the correct type badge.
3. Need copy? The **AI Ad Copywriter** drafts a headline and primary text from a
   one-line brief; edit freely before launching.
4. Creatives can be prefilled through `post-creator.php?media_url=…&caption=…`
   links (and `?duplicate={postId}` clones an existing post into the composer).

## 4. Ad-to-social cross-posting

When a paid campaign is confirmed live by the ad gateway, the background worker
**also publishes it organically**:

1. The campaign's creative and copy are dispatched through the owner's own
   **Zernio profile** (each user owns a dedicated profile holding all the social
   accounts he/she connected).
2. Only channels the campaign actually targets and the user actually connected are
   used — Meta maps to Facebook + Instagram, TikTok to TikTok, Snapchat to Snapchat,
   Pinterest to Pinterest, Google to YouTube.
3. A sandbox answer is **held, never recorded**; the promotion markers are written
   only after the gateway confirms the post.

## 4b. What’s new — changelog, voting & feedback

The **/updates** page is the product’s public changelog:

- **In progress** \u2014 live progress bars per work item.
- **Planned** \u2014 vote (one per user) for what ships next.
- **Shipped** \u2014 dated entries describing every fix and feature.
- **Request / report** \u2014 file a feature request or bug report with up to
  8 screenshots (5 MB each) and 2 screen recordings (25 MB each).
- Your submissions carry a status (open \u2192 planned \u2192 shipped) and the
  team’s reply.

Managed by the **superadmin** role from Admin \u2192 Product Updates; regular
admins cannot publish or edit catalog entries.

## 5. Post Creator & publishing

Publish to every connected network from one screen.

1. Write your text once.
2. Attach your own photos/videos — click or drag, with an instant live preview.
3. Tick the networks to publish to — each shows a live preview.
4. Choose **Send now** or **Schedule** (pick date & time), optionally add a first
   comment.
5. Done — you are returned to the calendar where the post appears.

Posts always go out **on time** because the background worker handles the waiting
(see [installation.md — Part 4](installation.md#part-4--the-cron-jobs-what-makes-posting--ads-actually-run)).
If a network rejects a post, the exact reason is shown on the post — nothing is
hidden.


## 6. Content Calendar & reminders

Your whole publishing month on one screen.

- See every planned and published post by day.
- **Move a post** to another day/time, edit or cancel it.
- Add **private notes** to any day.
- Set how many **email reminders** you want before a post goes out (0–5): up to
  7 days before, then 1 day, 3 hours, 1 hour and 15 minutes before — automatically
  and only once each.


## 7. Comments & post results

After a post goes live:

- **Unified Inbox** (`inbox.php`): DMs and comment events arrive via Zernio
  webhooks; reply to DMs from inside the platform, and set **comment-to-DM
  keyword rules** (e.g. PRICE/LINK/INFO) that auto-reply publicly and DM a
  checkout/WhatsApp link. There is no per-thread comment-moderation UI —
  comments surface through the inbox + keyword automation.
- See the numbers for every post in Post History: likes, comments, shares,
  views, reach (live from Zernio metrics, never simulated).
- **Organic Winner badge**: posts in the top 10% of your engagement are
  badged, with Best-time-to-post windows derived from real engagement —
  boost a winner into a paid ad from Post History or the dashboard.

## 8. Ad Launcher (paid campaigns)

Turn any creative into a paid ad on Meta, TikTok, Google, LinkedIn, Pinterest or
Reddit.

1. Pick your connected **ad account**.
2. Choose the **goal** (traffic, engagement, awareness, video views — the valid
   options for each network are handled for you).
3. Set the **daily budget**.
4. Write the **headline** and **ad text**; attach an image or video.
5. Choose the **audience**: age range, countries, interests (the platform resolves
   your words into the exact audience codes each network understands).
6. Click **Launch**. The campaign goes live on the network and appears in your
   Campaign Manager.


## 9. Campaign Manager

Every campaign on one screen.

- **Pause / Resume** with one click — the change is applied on the network and
  confirmed before your screen updates.
- **Scale the budget** up or down at any time (daily or lifetime).
- Real spend and result numbers are pulled in automatically every hour by the
  background worker.

## 10. Competitor Ad Spy

Point it at **one competitor URL** (a landing page / profile you supply — the
scraper fetches that page with Firecrawl or a cURL fallback) and study the
hooks and offers it actually found there; when nothing concrete is observed
it says so and offers clearly-labelled template drafts instead of invented
competitor data. Reuse the brief as inspiration for your studios and campaigns.


## 11. Audience Builder

1. Choose the network and the demographic rules (age, countries, languages…).
2. Add interests and behaviours — the platform searches each network's audience
   library for you.
3. Save the audience and reuse it in the Ad Launcher with one click.
4. **Lookalike suggestion**: pick a successful campaign — the builder derives
   a "people like them" audience from that campaign's targeting (slightly
   wider age band, related interests). There is no customer-list upload.


## 12. A/B Test Studio

1. Create a test with two (or more) creative variants.
2. The platform splits the traffic, measures both fairly, and when the sample is
   big enough **declares a winner**.
3. The winner's budget share is moved to 100% automatically — declared hourly
   by the queue worker (and on demand from the studio), with the decision
   recorded in the audit log so you can audit it. A variant needs ≥100
   impressions before it can win.


## 13. Anti-burn Auto-Pilot

Safety rules that guard your ad spend. Define rules like "pause if spend exceeds X
with zero results" — the background worker evaluates them continuously and pauses
burning campaigns on the network before they drain the budget. Every action is
logged with the reason.


## 14. Store Import

1. Paste your **Shopify or WooCommerce** store address.
2. The platform imports your products (names, prices, photos, descriptions).
3. It builds ready-to-run **campaign packs** — headline, ad text and creative per
   product — which you can launch from the Ad Launcher in one click.


## 15. Business Directory

A verified directory of businesses and products. Sellers get verified badges;
buyers reach them instantly via **WhatsApp** or a **phone call** button. Filter by
category and location. The best listings are showcased on the homepage.


## 16. Talent Marketplace & P2P Chat

- Post or browse **jobs, contracts and bounties** for media buyers, creators,
  copywriters and performance marketers — filter by type, workplace and budget.
- **Chat directly** with any member; propose structured **deals** (agreed amount,
  milestones, deliverables) that both sides can track.
- Safety tools: report, block, and admin moderation.


## 17. Referral Programme

1. On the Referrals page, copy your **personal invite link** and share it.
2. Your friend registers through it and gets a welcome bonus.
3. When your friend **pays** for a plan or credit pack, your reward is credited
   **automatically** — no admin approval needed, and it can never be paid twice for
   the same person.
4. Track everything (partners, earnings, pending) on the page.

Full details: [referrals.md](referrals.md).


## 18. Plans, payments & billing

- Choose a **plan** or buy **credit packs** on the pricing page.
- Pay with **Paystack** or **Flutterwave** (card, bank, mobile money).
- Every payment is **verified with the payment company before anything is
  credited** — by callback, by webhook, or by an admin clicking Verify. Nothing is
  credited on trust.
- Members see wallet balance, history and **PDF invoices**.

Full details: [payments-webhooks.md](payments-webhooks.md).


## 19. Two-factor login & account safety

- Enable 2FA with any authenticator app (Google Authenticator, Authy, 1Password…).
- **Email codes** are the fallback if you lose the app.
- Generate **10 single-use recovery codes** (`TwoFactorAuth::BACKUP_CODE_COUNT`) and store them safely.
- Admins must pass the second step every time, before the admin area opens.


## 20. Developer API & webhooks

For teams that want other tools to talk to the platform:

- One **master key** controls everything; create it in the developer console.
- Ready-made **JavaScript SDK** (`adsbooster-js-sdk` on npm; identical build
  served at `/api/v1/sdk/adsbooster.js`), plus full interactive documentation
  with copy-paste examples (Python/PHP shown as snippets, no packages).
- Fair-use **rate limiting** with clear headers, and real-time **webhooks**
  (campaign status, post published, payment completed) signed so receivers can
  verify them, with a built-in one-click tester.


## 21. Admin control suite

Everything is managed from one sidebar: platform overview and health, users
(including "view as user" and credit adjustments), pricing plans, marketplace &
jobs & reviews moderation, campaign inspection, transactions with the payment
webhook URLs, referral programme controls, fraud watch, support tickets, SEO,
translations, policies and translations.


## 22. AI Autopilot, Proof of Savings & Revenue Attribution

- **Autopilot** (opt-in per workspace, `ai_autopilot_configs`): every ~20
  minutes inside `queue_worker.php` each live campaign is classified
  SCALE / HOLD / REWORK / KILL against your guardrails (target CPA/ROAS,
  kill-spend floor, max daily budget, scale step). Kills pause and scales
  re-budget through the queue only, every action written to `audit_logs`
  in plain English with the dollar shift. Optional top-decile auto-boost
  and weekly AI auto-post run under the same fail-closed guards.
- **Proof of Savings** (dashboard card): estimated avoided spend from
  gateway-confirmed autopilot kills only — previous daily budget × days
  held paused (cap 30 days per kill, stops on resume), with a one-click
  share text. Labelled an estimate wherever it appears.
- **Revenue & Profit** (Analytics): gateway-reported purchase value vs ad
  spend → net profit, real ROAS (revenue ÷ spend), cost per collected
  lead and cost per conversion. Missing revenue reads "not reported",
  never $0 profit. The ad-fatigue detector flags declining CTR + rising
  frequency over 7 days.

## 23. Campaign lifecycle completeness

- **Duplicate** (dashboard): clones a campaign as a fresh launch — new
  committed-budget debit and queued launch, exactly like a new campaign.
- **Delete**: queued `DELETE /v2/campaigns/{id}`; local status flips only
  on gateway confirmation (never-launched campaigns retire locally with
  their queued launch cancelled). No silent refunds.
- **Live patch**: name, bid strategy/cap, ROAS floor and structured
  targeting patch the live campaign through the worker; creative copy has
  no campaign-level V2 patch, so copy edits are labelled record-only.
- **Create-ad fields**: CTA button picker, UTM tags (applied at dispatch),
  bid strategy/cap/ROAS floor, start/end dates, Meta placements
  (publisher platforms), custom lead-form questions.
- **Search/filter**: dashboard campaign list filters by name/status within
  your (or your agency workspace's) campaigns.

## 24. WhatsApp Business, Google Business & AI Growth Copilot

- **WhatsApp**: templates can be created from Channel Connections (queued
  to your Zernio channel) and existing templates/business profile viewed
  read-only. Click-to-WhatsApp ad attribution (`ctwa_clid`) flows into
  server-side conversion tracking. (The campaign form's template-id field
  is record-only: messaging-ads sends the welcome message instead.)
- **Google Business**: multi-location posts (STANDARD/EVENT/OFFER),
  reviews with queued replies, **AI-drafted reply text** you edit before
  queuing, and per-location insights when the gateway returns them.
- **AI Growth Copilot**: ask about your real data ("which campaign wasted
  the most this week?"); mutating actions are **proposed, not executed**,
  until you click Confirm — every proposal and execution lands in
  `audit_logs`. The agent can read, queue posts, pause and only ever
  *lower* budgets; launching campaigns or raising spend is impossible.
- **Agency portal**: per-client isolated Zernio profiles (provisioned per
  brand), workspace switching that really scopes the dashboard, and live
  30-day read-only reports behind client token links (linked accounts).

---

*© 2026 Adsbooster.net Engineering Team. All rights reserved.*
