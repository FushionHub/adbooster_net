# MASTER ENGINEERING & PRODUCT TRANSFORMATION PROMPT — ADBOOSTER

## ROLE AND EXECUTION STANDARD

Act as a senior principal software engineer, full-stack architect, product engineer, UI/UX designer, security engineer, DevOps engineer, and technical auditor.

You are working on **AdBooster**, an existing advertising automation SaaS platform.

Repository: https://github.com/FushionHub/adbooster_net

Your responsibility is to deeply understand, repair, extend, redesign, test, and finish the existing application to production quality.

This is an implementation task, not a brainstorming exercise. Do not merely produce recommendations, code snippets, mockups, or a development plan. Inspect the actual codebase, implement the requested features, test them, resolve discovered problems, and verify the complete application before declaring the work finished.

### IMPORTANT: SKILLS ARE ALREADY INSTALLED

All required AI coding skills and tools have already been installed on this machine.

- Do NOT install skills again.
- Do NOT create another skill installer.
- Do NOT waste time reinstalling OpenCode, Claude Code, Codex, or other AI tools.
- Discover and use the skills already available in the environment.
- Use the installed frontend design, backend engineering, security, testing, browser automation, autonomous agent, video, and UI quality skills wherever relevant.
- Use multiple specialized agents where useful, but coordinate their work and review their changes before merging them.

Work autonomously. Do not stop after producing an implementation plan. Continue until the requested work is implemented and verified, unless an external permission, missing credential, unavailable service, or genuinely blocking decision prevents progress.

---

# 1. NON-NEGOTIABLE PROJECT RULES

1. Preserve the existing project architecture where it is sound. Do not rewrite working components just for the sake of rewriting them.
2. Understand the existing database, migrations, authentication, authorization, billing, subscriptions, user roles, and integrations before modifying them.
3. Do not destroy existing user data, production records, API integrations, or working functionality.
4. Do not introduce fake API responses, mock production integrations, fabricated analytics, simulated successful campaigns, or hardcoded success messages.
5. Do not create features that only look functional in the UI.
6. Every visible button, form, action, filter, settings control, and navigation item must work.
7. Use Zernio as the sole social-media and advertising infrastructure provider. Do not introduce Bundle.social or another competing social/advertising API provider.
8. Use the official Zernio PHP SDK where compatible and the Zernio V2 API as the primary integration.
9. Never silently fall back to an outdated endpoint when a V2 equivalent exists.
10. Follow secure coding practices, validate all input, handle errors correctly, and protect existing application functionality.
11. Do not invent testimonials, customer reviews, user counts, campaign statistics, revenue figures, company partnerships, or product achievements.
12. Do not claim a feature is complete until it has been tested.
13. Preserve the existing Groq/Gemini-based AI automation architecture where applicable. Do not replace it with unnecessary providers.
14. Preserve the existing Google Tag Manager integration and configured ID: `GTM-NZDVJ9PK`.
15. Push completed, verified changes to the existing GitHub repository in logical feature-based commits, subject to available GitHub permissions.

If an implementation could break existing functionality, investigate the impact first, create an appropriate backup or rollback point, and implement the change safely.

---

# 2. FIRST: FULL PROJECT AUDIT

Before making changes, inspect the complete repository.

Examine:

- Application structure and architecture.
- Frontend framework and every major page.
- Backend framework, routes, controllers, services, middleware, and jobs.
- Database schema, relationships, migrations, and seeders.
- Authentication and authorization.
- Admin and super-admin functionality.
- Existing Zernio integration.
- Existing V1 and V2 API integrations.
- Advertising campaign creation and management.
- Social account connections.
- Billing, subscription, and credit systems.
- AI features and AI provider integrations.
- Webhooks and background jobs.
- Analytics and reporting.
- Legal pages and policies.
- Configuration, environment variables, and deployment requirements.
- Existing tests and CI/CD workflows.

Identify:

- Broken endpoints.
- Incorrect API routes.
- Missing V2 endpoints.
- Invalid request and response mappings.
- Incorrect database relationships.
- Incomplete UI functionality.
- Duplicated code.
- Security vulnerabilities.
- Missing authorization checks.
- Incorrect error handling.
- Poor loading and empty states.
- Broken responsive layouts.
- Fake or hardcoded information.
- Deprecated integrations.
- Unused components and dependencies.

Create a feature and dependency map before implementing major changes.

Do not assume the existing implementation is correct simply because it currently works in a limited scenario.

---

# 3. ZERNIO: PRIMARY API INFRASTRUCTURE

Official documentation:

- V2 API: https://docs.zernio.com/v2
- Official Zernio API repository: https://github.com/zernio-dev/zernio-api
- PHP SDK: https://github.com/zernio-dev/zernio-php
- PHP SDK documentation: https://docs.zernio.com/sdks/php
- Google Business Profile: https://zernio.com/google-business
- Conversions API: https://zernio.com/conversions-api
- Server-side tracking: https://zernio.com/server-side-tracking
- Conversions and tracking announcement: https://zernio.com/blog/conversions-api-and-server-side-tracking

## 3.1 Install and use the official PHP SDK

Install the official package through Composer:

`composer require zernio-dev/zernio-php`

Requirements:

- Inspect the existing Composer configuration before installation.
- Verify the package version, dependencies, PHP compatibility, and SDK capabilities.
- Do not overwrite or unnecessarily downgrade existing dependencies.
- Configure authentication securely through environment variables.
- Never expose the Zernio API key in frontend code.
- Use dependency injection and a reusable service layer.
- Implement structured logging and error handling.
- Add tests for the integration.

### Critical V2 compatibility requirement

The published PHP SDK quick-start currently demonstrates V1 endpoints. Do not assume that installing the PHP SDK automatically gives the application complete V2 support.

Inspect the actual SDK version, generated OpenAPI specification, supported namespaces, methods, request models, and endpoint coverage.

Use the official PHP SDK for operations it genuinely supports.

For V2 operations that the PHP SDK does not yet expose, implement a reusable, strongly validated PHP HTTP adapter against the documented V2 API. Do not route those operations through V1 just because the SDK has an older method.

The application must have one consistent Zernio integration architecture, not multiple scattered API implementations.

## 3.2 V2 API is the primary standard

Primary base URL:

`https://api.zernio.com/v2`

Use the V2 API for all available operations.

V1 is deprecated. Only use a V1 endpoint if the official documentation explicitly confirms that no V2 equivalent exists. Maintain a documented list of any such exceptions, why they are necessary, and how they will be migrated.

Do not invent endpoint paths, request properties, response structures, or enum values.

Read the official V2 OpenAPI specification and operation documentation before implementation.

Use the V2 operation search where necessary:

`GET /v2/operations?q=YOUR_SEARCH_TERM`

### V2 implementation requirements

Account for the following V2 conventions:

- Resource identifiers use `id`, not `_id`.
- Lists use cursor pagination.
- Use `nextCursor` and `hasMore`; do not assume page or offset pagination.
- Single resources may be returned directly rather than inside legacy V1 wrappers.
- Follow the documented V2 error envelope.
- Branch on documented error codes.
- Retry only errors identified as retryable.
- Use `Idempotency-Key` for operations that require it.
- Reuse the same idempotency key when retrying the same write.
- Generate a new key for a new operation.
- Handle asynchronous operations returning HTTP 202.
- Poll the relevant V2 job endpoint until completion.
- Handle failed jobs and surface meaningful errors to users.
- Implement request validation and dry-run/validation operations wherever available.
- Respect rate limits and implement safe backoff.

Build a reusable integration layer for:

- Authentication.
- Connections.
- Account management.
- Posts and scheduling.
- Media uploads.
- Advertising.
- Audiences.
- Analytics.
- Conversions.
- Tracking.
- Webhooks.
- WhatsApp.
- Google Business Profile.
- Automations.
- Team and account management.

Do not duplicate API logic across controllers.

---

# 4. META ADS: COMPLETE CAMPAIGN DESTINATION SUPPORT

This is one of the most important requirements.

Meta advertising must work more like the traditional Meta Ads Manager experience.

Users should be able to create and manage Facebook and Instagram advertisements while selecting the appropriate advertising destination.

Do not limit Meta campaigns to website traffic.

## 4.1 Advertising destinations

Implement the documented Meta advertising destinations, including:

### A. Website

- Send visitors to an external website.
- Accept and validate the destination URL.
- Support the appropriate website traffic and conversion objectives.
- Support available CTA buttons.
- Allow tracking parameters and conversion tracking.
- Validate the destination before submission.

### B. WhatsApp

Implement Click-to-WhatsApp advertising.

Users must be able to create Meta advertisements that open a WhatsApp conversation with their business instead of redirecting visitors to a website.

Use the current documented messaging-ad operation, not the deprecated CTWA endpoint for new implementations.

Implement:

- WhatsApp destination selection.
- Connected Facebook Page selection.
- Connected Meta advertising account selection.
- WhatsApp Business number selection where supported.
- Ad headline and body.
- Image/video creative where supported.
- Budget and schedule.
- Targeting.
- Campaign creation.
- Ad creation.
- Campaign status and analytics.
- Validation and useful error messages.

Respect Meta's requirements, including the Facebook Page being paired with a verified WhatsApp Business number.

Do not show a WhatsApp destination as available when the required account connection or permissions are missing.

### C. Messenger

Allow users to create Meta messaging advertisements that open a Messenger conversation.

### D. Instagram Direct

Allow users to create advertisements that open Instagram Direct conversations.

### E. Instant Lead Forms

Implement Meta Lead Generation Forms.

Users should be able to:

- Create instant forms.
- Configure questions.
- Add name, email, phone, and custom questions.
- Configure form types where supported.
- Attach the form to an advertisement.
- Receive leads through webhooks.
- Retrieve leads through the documented API.
- Display submitted leads in the appropriate dashboard.
- Associate leads with their originating campaign and advertisement.
- Export leads where the application supports exports.

Respect Facebook's Lead Generation terms and Page requirements.

### F. Other supported objectives and destinations

Inspect the latest Zernio V2 documentation for supported Meta objectives, CTA types, campaign formats, and destination options.

Implement every documented feature that is relevant to AdBooster and supported by the connected account.

Do not fabricate unsupported campaign options.

## 4.2 Unified Meta campaign creation experience

Redesign the campaign creation process into a professional multi-step workflow.

Suggested flow:

1. Select advertising platform.
2. Select connected advertising account.
3. Select campaign objective.
4. Select destination.
5. Configure campaign.
6. Configure audience and targeting.
7. Configure budget and schedule.
8. Create or select creative.
9. Preview advertisement.
10. Validate campaign.
11. Review and confirm.
12. Submit campaign.
13. Track campaign creation and delivery status.

The destination selector should clearly distinguish:

- Website.
- WhatsApp.
- Messenger.
- Instagram Direct.
- Instant Lead Form.
- Other documented destinations.

Adapt the form fields dynamically to the selected objective and destination.

Do not show irrelevant fields.

Use clear validation, useful tooltips, responsive layouts, and real API-backed data.

## 4.3 Meta advertising management

Where supported by V2, implement:

- Campaign listing.
- Campaign creation.
- Campaign updates.
- Campaign activation and pausing.
- Ad set management.
- Advertisement management.
- Audience management.
- Creative management.
- Campaign duplication.
- Campaign analytics.
- Budget and spend visibility.
- Ad previews.
- Targeting search.
- Reach estimates.
- Lead forms.
- Conversion tracking.

All displayed campaign information must come from real API responses or clearly identified local application data.

---

# 5. WHATSAPP: BUSINESS MESSAGING AND AD ATTRIBUTION

Do not confuse WhatsApp Business messaging with a separate advertising network.

Use Zernio's documented WhatsApp integration for supported messaging functionality.

Implement the available features relevant to the existing AdBooster product, including:

- WhatsApp account connection.
- Business profile.
- Phone number management.
- Templates.
- Text and media messaging.
- Contacts.
- Conversations, where already within the approved product scope.
- Broadcasts.
- WhatsApp Flows.
- Webhooks.
- Business messaging automation.

For advertising, connect WhatsApp to Meta's Click-to-WhatsApp campaign workflow.

## 5.1 Click-to-WhatsApp attribution

Implement the documented CTWA attribution workflow.

Where supported:

- Capture Meta's `ctwa_clid` from the incoming WhatsApp referral.
- Preserve the originating advertisement information.
- Associate the WhatsApp conversation with its campaign and ad set.
- Store the attribution metadata securely.
- Track the lead or purchase that occurs after the conversation.
- Send eligible conversion events to Meta using the documented business-messaging conversion flow.

Do not lose attribution when a conversation is updated or a webhook is retried.

Implement deduplication and idempotency.

Do not send fabricated conversion events.

---

# 6. GOOGLE BUSINESS PROFILE

Implement Zernio's Google Business Profile integration using V2.

Official documentation:

https://zernio.com/google-business

Support the documented capabilities, including:

### Account connection

- Connect Google Business Profile.
- Handle OAuth.
- Handle location selection.
- Support multiple eligible locations.
- Show account and location status.
- Identify unverified or unavailable locations.

### Publishing

- Create Google Business Profile updates.
- Schedule posts.
- Publish text and image posts.
- Publish offers.
- Publish events.
- Publish posts with supported CTA buttons.
- Display publishing status and errors.

### Business profile management

Where supported by Zernio:

- View listing details.
- Update business information.
- Manage opening hours.
- Manage photos.
- Manage services.
- Manage menus.
- Manage business attributes.
- Manage action links.
- Check verification status.

### Reviews and analytics

- Retrieve real business reviews.
- Display review information.
- Support the documented review management actions.
- Display available location-level performance metrics.
- Respect Google's API limitations.

Do not invent per-post analytics when the API only provides location-level analytics.

Do not claim that Google Business Profile supports DMs or comments through this integration.

---

# 7. CONVERSIONS API AND SERVER-SIDE TRACKING

This is a major product requirement.

Implement Zernio's new Conversions API and server-side tracking infrastructure.

Official references:

- https://zernio.com/conversions-api
- https://zernio.com/server-side-tracking
- https://zernio.com/blog/conversions-api-and-server-side-tracking
- https://docs.zernio.com/v2

Do not treat conversion tracking as a simple frontend pixel installation.

Build a complete server-side conversion tracking experience.

## 7.1 Tracking configuration

Allow users to:

- Add a website.
- Configure a tracking site.
- Create and manage tracking tags.
- Install the Zernio tracking tag.
- Configure supported first-party or custom-domain delivery.
- Configure Google Tag Manager where supported.
- Verify installation.
- Test tracking events.
- View tracking health.

Use the existing Google Tag Manager configuration where appropriate:

`GTM-NZDVJ9PK`

Do not overwrite existing GTM functionality.

## 7.2 Conversion event tracking

Implement available conversion events such as:

- Page views.
- View content.
- Lead.
- Sign-up.
- Add to cart.
- Initiate checkout.
- Purchase.
- Custom events.

Support event properties where documented:

- Event ID.
- Event name.
- Event timestamp.
- Currency.
- Value.
- Order ID.
- Product information.
- Customer matching information.
- Attribution and click identifiers.

Validate all event payloads.

## 7.3 Server-side event delivery

Use the documented Zernio V2 Conversions API.

Implement:

- Event creation.
- Destination configuration.
- Conversion forwarding.
- Delivery status.
- Event history.
- Failed event visibility.
- Retry handling.
- Deduplication.
- Consent handling.
- Event match quality where available.
- Attribution information.
- Delivery accuracy reporting.

Support the destinations actually documented by Zernio.

Do not claim all networks accept the same events or support the same attribution fields.

## 7.4 Conversion dashboard

Create a professional conversion analytics interface showing:

- Total events.
- Successful deliveries.
- Failed deliveries.
- Pending deliveries.
- Conversion destinations.
- Event names.
- Campaign attribution.
- Source information.
- Conversion value.
- Currency.
- Delivery status.
- Event match quality where available.
- Browser versus server-side tracking performance where available.

Make the interface clear and actionable.

## 7.5 E-commerce and backend integrations

Inspect available Zernio integrations for supported platforms such as:

- Shopify.
- WooCommerce.
- Stripe.
- HubSpot.
- Google Tag Manager.

Implement relevant integrations only where they fit AdBooster's architecture and are documented.

Do not create fake integrations.

Protect customer information and apply appropriate consent and privacy requirements.

---

# 8. ADVERTISING NETWORK EXPANSION

Expand the advertising section using the official Zernio V2 API.

The documented V2 advertising network list includes:

1. Meta Ads — Facebook and Instagram.
2. Google Ads.
3. TikTok Ads.
4. LinkedIn Ads.
5. Pinterest Ads.
6. X Ads.
7. Reddit Ads.
8. OpenAI Ads.
9. Microsoft Ads.

Implement the supported V2 functionality for each platform.

For each network, investigate:

- OAuth or connection requirements.
- Account discovery.
- Campaign creation.
- Campaign management.
- Targeting.
- Creative requirements.
- Budget and scheduling.
- Analytics.
- Conversion capabilities.
- Platform-specific restrictions.

Do not assume every platform supports every campaign objective or feature.

## 8.1 Microsoft Ads

Microsoft Ads must be included because it is listed in the official Zernio V2 advertising platform documentation.

Implement its documented capabilities using V2.

Do not build a separate Microsoft Ads API integration when Zernio provides the functionality.

## 8.2 Snapchat

Investigate Snapchat carefully.

Distinguish between:

- Snapchat organic publishing.
- Snapchat advertising.
- Snapchat conversion destinations.

The current documentation does not list Snapchat as one of Zernio's nine advertising networks. Snapchat publishing is subject to Zernio's access and approval status, while Snapchat is listed as a conversion destination.

Implement supported functionality where access is available.

Do not display Snapchat Ads campaign creation as operational unless the actual Zernio API documentation and account permissions confirm that it is supported.

If unavailable:

- Display a clear unavailable or coming-soon state.
- Do not create fake campaigns.
- Do not return simulated success.
- Keep the integration architecture ready for future support.
- Document the exact limitation.

---

# 9. COMPLETE ZERNIO V2 FEATURE COVERAGE

Do not limit the implementation to the features explicitly mentioned in this prompt.

Audit the official V2 API specification and identify all relevant operations that can improve AdBooster.

Review these functional areas:

- Profiles.
- Connections.
- Accounts.
- Account health.
- Account groups.
- Social publishing.
- Scheduling.
- Queues.
- Media uploads.
- Media preparation.
- Platform-specific publishing.
- Advertising.
- Campaigns.
- Ad sets.
- Advertisements.
- Audiences.
- Targeting.
- Analytics.
- Conversions.
- Tracking sites.
- Tracking tags.
- Conversion destinations.
- WhatsApp.
- Inbox functionality only where already part of the approved product scope.
- Automations.
- Webhooks.
- Google Business Profile.
- Reviews.
- Business profile management.
- Team and user administration.
- API key management, where relevant and safe.

For every relevant feature:

1. Verify that the V2 operation exists.
2. Read its complete request schema.
3. Read its response schema.
4. Identify permissions and prerequisites.
5. Identify platform limitations.
6. Implement the backend service.
7. Implement the frontend interface.
8. Add validation and error handling.
9. Add tests.
10. Verify against the real API where credentials and permissions allow.

Do not implement unrelated features merely to increase the feature count.

---

# 10. TEAM MANAGEMENT AND PROJECT ADMINISTRATION

Add proper team management to AdBooster.

The Super Admin and authorized normal Admin users should be able to add and manage people who work on, operate, or administer the project.

Build a secure team-management interface.

## 10.1 Team member management

Support:

- Invite team members.
- Add team members where the existing authentication system permits.
- Assign roles.
- Update roles.
- Suspend or deactivate access.
- Reactivate members.
- Remove members safely.
- Resend invitations.
- View invitation status.
- View member activity where supported.
- Assign appropriate permissions.

## 10.2 Roles and permissions

Respect the existing role system.

At minimum, review and implement appropriate permissions for:

- Super Admin.
- Admin.
- Team Manager or other existing managerial roles.
- Normal users.

Super Admin should retain platform-wide administrative authority.

Normal Admin must only be able to manage the resources and team members permitted by their assigned scope.

Do not allow normal admins to promote themselves to Super Admin.

Do not expose sensitive administrative functionality to ordinary users.

Implement server-side authorization, not just hidden frontend buttons.

## 10.3 Audit trail

Record important administrative actions:

- Invitations.
- Role changes.
- Account deactivation.
- Member removal.
- Permission changes.
- Sensitive settings updates.

Use the existing audit system if one exists; otherwise implement a suitable secure audit trail.

---

# 11. REMOVE FAKE REVIEWS, FAKE COUNTS AND FABRICATED SOCIAL PROOF

Perform a complete project-wide audit for fabricated information.

Remove unverified:

- Testimonials.
- Customer reviews.
- Star ratings.
- User counts.
- Customer counts.
- Campaign counts.
- Revenue figures.
- Advertising spend statistics.
- Performance percentages.
- Partner logos.
- Customer logos.
- Success stories.
- Fake activity notifications.
- Fake dashboard analytics.

Do not replace one fake number with another.

Only show metrics that can be verified from actual application records or documented external data.

If a section has no real data:

- Display a genuine empty state.
- Remove the section if it adds no value.
- Use an honest product explanation instead of fabricated proof.

Never use demo information in production without an unmistakable demo label.

---

# 12. COMPLETE FRONTEND REDESIGN — REMOVE AI SLOP

Redesign the majority of AdBooster's frontend pages to achieve a professional, intentional, high-quality SaaS product.

The existing UI must be audited page by page.

Do not simply change colors, round corners, add gradients, or replace one generic AI-generated layout with another.

Create a coherent design system.

## 12.1 Design direction

Aim for the quality and usability of a mature advertising and marketing SaaS platform.

Use:

- Clear visual hierarchy.
- Consistent spacing.
- Strong typography.
- Purposeful color usage.
- Carefully designed tables.
- Useful dashboard cards.
- Consistent navigation.
- Professional campaign creation flows.
- Thoughtful empty states.
- Clear error states.
- Responsive layouts.
- Accessible contrast.
- Meaningful interactions.
- Subtle and purposeful motion.

Avoid:

- Excessive gradients.
- Excessive glassmorphism.
- Unnecessary glowing effects.
- Repetitive rounded cards.
- Random decorative icons.
- Generic AI-generated illustrations.
- Oversized headings everywhere.
- Excessive whitespace.
- Repetitive section structures.
- Fake dashboard charts.
- Unnecessary animation.
- Repeated marketing phrases.
- Decorative elements that reduce usability.

## 12.2 Pages to audit and redesign

Review all frontend pages, including:

- Homepage.
- Landing pages.
- Authentication.
- Registration.
- Onboarding.
- Main dashboard.
- Campaign management.
- Campaign creation.
- Ad accounts.
- Social accounts.
- Publishing and scheduling.
- Analytics.
- Conversion tracking.
- Server-side tracking.
- Google Business Profile.
- WhatsApp.
- Billing.
- Subscription management.
- User settings.
- Profile settings.
- Admin dashboard.
- Super Admin dashboard.
- Team management.
- Help and support.
- Legal pages.

Do not ignore pages because they are less frequently visited.

## 12.3 Licensed stock imagery

Use only properly licensed images.

Before adding stock images:

- Verify the source and licensing terms.
- Respect attribution requirements.
- Store source and license information where appropriate.
- Avoid hotlinking unreliable images.
- Optimize images for performance.
- Do not use copyrighted assets without permission.
- Do not use generic images simply to fill empty space.

Prefer original product screenshots, real interface demonstrations, custom illustrations, and genuine product visuals where possible.

---

# 13. LEGAL PAGES REDESIGN

The legal pages currently need a more professional presentation.

Redesign:

- Privacy Policy.
- Terms of Service.
- Cookie Policy.
- Refund Policy.
- Acceptable Use Policy.
- Data Processing Agreement, if applicable.
- Other existing legal pages.

Make them look like carefully designed legal documents belonging to a real SaaS company.

Requirements:

- Readable typography.
- Professional document hierarchy.
- Clear section numbering.
- Consistent spacing.
- Proper navigation.
- Table of contents where useful.
- Effective mobile layout.
- Clear dates and version information.
- Print-friendly presentation.

Do not rewrite legal obligations casually or invent legal claims.

Preserve existing policy substance unless a genuine product or compliance change requires an update.

Flag any legal language that requires professional review.

---

# 14. BACKEND, SECURITY AND RELIABILITY

Review and strengthen the backend.

Requirements:

- Validate all incoming data.
- Enforce authentication and authorization.
- Protect API keys and secrets.
- Use secure database queries.
- Prevent SQL injection.
- Prevent XSS and CSRF where applicable.
- Protect against IDOR.
- Validate webhook signatures.
- Prevent duplicate webhook processing.
- Implement rate limiting.
- Handle external API failures.
- Avoid exposing internal exception traces.
- Protect sensitive user and customer data.
- Implement safe background jobs.
- Implement transaction handling.
- Ensure failed jobs can be retried safely.
- Avoid duplicate campaign creation.
- Protect billing and credit calculations.
- Maintain reliable logs and monitoring.

Do not store sensitive credentials in plain text.

Never expose the Zernio API key to browser JavaScript.

Do not log full API keys, access tokens, passwords, or sensitive customer information.

---

# 15. AI AUTOMATION

Preserve and improve the existing Groq/Gemini AI automation architecture.

Inspect existing AI features before modifying them.

Improve:

- AI content generation.
- Campaign copy generation.
- Creative assistance.
- Marketing suggestions.
- Campaign analysis.
- Automation workflows.
- Error handling.
- Token and usage tracking.
- Provider fallback where already supported.

AI must not claim that an advertisement was created, published, approved, or optimized unless the actual operation succeeded.

AI-generated recommendations must be distinguishable from real platform metrics.

Keep the AI architecture modular so providers can be managed without rewriting application features.

---

# 16. TESTING AND QUALITY ASSURANCE

Testing is mandatory.

Do not finish after implementation without a complete verification pass.

## 16.1 Backend tests

Test:

- Authentication.
- Authorization.
- Admin permissions.
- Team management.
- Zernio authentication.
- V2 API services.
- Campaign creation.
- Meta destination selection.
- WhatsApp advertising.
- Messenger advertising.
- Instagram Direct advertising.
- Lead forms.
- Google Business Profile.
- Microsoft Ads.
- Conversion events.
- Server-side tracking.
- Webhooks.
- Idempotency.
- Pagination.
- Error handling.
- Billing and credits.
- Database transactions.

Use mocks only for isolated automated tests. Do not mistake mocked tests for proof of live integration.

## 16.2 Frontend tests

Test:

- Navigation.
- Forms.
- Campaign workflows.
- Destination selectors.
- Responsive layouts.
- Tables.
- Filters.
- Pagination.
- Dialogs.
- Loading states.
- Empty states.
- Error messages.
- Admin screens.
- Team management.
- Legal pages.

Use browser automation to test real user journeys.

## 16.3 Live integration verification

Where valid credentials and account permissions exist:

- Verify Zernio authentication.
- Verify account discovery.
- Verify connected account health.
- Verify available operations.
- Verify validation endpoints.
- Test safe read operations.
- Test test-mode operations where available.
- Verify webhook delivery.
- Verify tracking events.
- Confirm successful API responses.

Do not launch paid advertisements or spend customer money as part of testing without explicit authorization.

Never use real customer accounts to perform destructive tests.

## 16.4 Final regression testing

After all changes:

- Run the complete backend test suite.
- Run frontend tests.
- Run linting.
- Run static analysis.
- Run type checks.
- Run production builds.
- Check database migrations.
- Check route registration.
- Check frontend console errors.
- Check failed network requests.
- Check broken links.
- Check responsive layouts.
- Check for missing environment variables.
- Check deployment configuration.

Fix all discovered regressions.

---

# 17. IMPLEMENTATION WORKFLOW

Work in controlled phases.

### Phase 1 — Audit

Understand the complete application and establish the current working state.

### Phase 2 — Integration architecture

Install and configure the official Zernio PHP SDK, verify V2 compatibility, and build the unified Zernio service layer.

### Phase 3 — V2 migration and repair

Identify broken V2 routes, incorrect endpoints, invalid response handling, and outdated V1 usage. Fix the V2 integration properly.

### Phase 4 — Advertising features

Implement Meta destination support, WhatsApp messaging advertisements, lead forms, Microsoft Ads, and other documented Zernio advertising capabilities.

### Phase 5 — Tracking and conversions

Implement server-side tracking, conversion destinations, attribution, event delivery, and reporting.

### Phase 6 — Google Business Profile

Implement publishing, location management, business profile management, reviews, and analytics where supported.

### Phase 7 — Team administration

Implement secure team management and permissions for Super Admin and authorized Admin users.

### Phase 8 — Frontend redesign

Redesign the application page by page. Remove fake metrics and improve the entire user experience.

### Phase 9 — Security and regression testing

Run all relevant tests and verify that existing functionality has not been broken.

### Phase 10 — Final review and delivery

Review the full application, resolve remaining issues, document limitations, and push verified changes to GitHub.

Do not skip phases or declare the project finished simply because the primary feature works.

---

# 18. GITHUB AND CHANGE MANAGEMENT

Use the existing Git repository.

Before modifying files:

- Check the current branch.
- Check Git status.
- Inspect uncommitted changes.
- Preserve user work.
- Create an appropriate recovery point.

After completing each major feature:

1. Run the relevant tests.
2. Inspect the diff.
3. Review security implications.
4. Confirm existing functionality remains intact.
5. Commit the verified changes.
6. Push to the existing repository if authorized.

Use meaningful commit messages.

Never force-push, overwrite user work, or commit secrets.

Do not commit generated files, caches, dependencies, or temporary files unless the project requires them.

---

# 19. FINAL COMPLETION REQUIREMENTS

Do not report completion until the implementation and verification work is finished.

Provide a final engineering report containing:

1. Initial problems discovered.
2. Architecture changes.
3. Zernio SDK installation and version.
4. V2 API coverage implemented.
5. Any V1 exceptions and why they remain.
6. Meta advertising destinations implemented.
7. WhatsApp advertising functionality implemented.
8. Lead form functionality.
9. Microsoft Ads functionality.
10. Snapchat functionality and any access restrictions.
11. Google Business Profile features.
12. Conversions API implementation.
13. Server-side tracking implementation.
14. Team management and permissions.
15. Frontend pages redesigned.
16. Fake reviews and fabricated metrics removed.
17. Security improvements.
18. Database changes and migrations.
19. Tests executed and their actual results.
20. Known remaining limitations.
21. Git commits and push status.

For every feature, classify it honestly as:

- **Implemented and tested**
- **Implemented but awaiting live credentials or permissions**
- **Blocked by Zernio or platform limitations**
- **Not implemented**, with a specific reason

Never claim that all tests passed if they were not executed.

Never claim that a live API integration works if it was only tested using mocks.

---

# FINAL DIRECTIVE

Treat AdBooster as a real commercial SaaS product, not a demonstration project.

The objective is to make the existing application more reliable, more capable, more professional, and production-ready.

Use the installed skills and available tools intelligently. Study the code before modifying it. Follow official Zernio V2 documentation. Preserve working functionality. Implement real integrations. Remove fabricated product information. Redesign the frontend with professional design judgment.

Do not stop at planning. Do not leave half-connected features. Do not hide failures behind attractive UI.

**Finish the implementation, cross-check the entire project, fix the problems you discover, run the tests, and provide an honest final engineering report.**