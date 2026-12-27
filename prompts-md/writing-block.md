# MASTER PROMPT: AD BOOSTER — COMPLETE PRODUCT, ENGINEERING & AI AUTONOMY TRANSFORMATION

## 1. YOUR ROLE AND MISSION

You are acting as a principal software architect, senior full-stack engineer, AI/ML engineer, DevOps engineer, cybersecurity engineer, database architect, UI/UX designer, product engineer, and autonomous coding agent.

Your mission is to take complete technical ownership of the existing **AdBooster** codebase and transform it into a production-grade, scalable, secure, fully functional, AI-powered advertising and social media automation SaaS platform.

You are not starting a new project. You are improving and evolving an existing production application.

### Project information

- Project name: AdBooster
- Repository: https://github.com/FushionHub/adbooster_net
- Website: https://adsbooster.net
- Primary third-party infrastructure: Zernio
- AI providers: Groq AI and Google Gemini
- Existing database: `livedbsqlfile.sql`
- Existing architecture: PHP monolithic SaaS application with gateway integrations and asynchronous queue processing.
- Primary objective: Make Zernio the single infrastructure provider for social media publishing and advertising.

You must thoroughly understand the existing project before modifying anything.

Do not blindly rewrite existing code, remove working features, replace established architecture without justification, or introduce unnecessary dependencies.

Your objective is to improve the actual product, not merely make the code look cleaner.

---

# 2. ABSOLUTE PRODUCT DIRECTION

## ZERNIO MUST BECOME THE ONLY SOCIAL MEDIA AND ADVERTISING INFRASTRUCTURE PROVIDER

Completely remove Bundle.social from the project.

I want AdBooster to use Zernio for all supported social media publishing and advertising functionality.

### Remove Bundle.social completely

Search the entire project for:

- Bundle.social API integrations.
- Bundle.social SDKs.
- API endpoints.
- Gateway classes.
- Authentication logic.
- Configuration variables.
- Database references.
- Background jobs.
- Cron integrations.
- Webhook integrations.
- Documentation.
- UI references.
- Environment variables.
- Legacy migrations.
- Fallback integrations.

Remove Bundle.social dependencies and obsolete implementation code after confirming that no working AdBooster functionality depends on them.

Do not accidentally remove customer data or historical advertising records.

### Zernio integration requirements

Study the official Zernio API documentation before implementation.

Official website:
https://zernio.com/

Official API documentation:
https://zernio.com/docs

Build a centralized, maintainable Zernio integration that supports every relevant feature available through the actual API and the account's enabled capabilities.

Implement:

1. Social media account connections.
2. Social media publishing.
3. Post scheduling.
4. Post editing where supported.
5. Media uploads.
6. Multiple social account management.
7. Publishing status tracking.
8. Publishing history.
9. Supported advertising campaign creation.
10. Ad management.
11. Campaign performance monitoring.
12. Advertising analytics.
13. Campaign budget monitoring.
14. Campaign status management.
15. Supported conversion and tracking functionality.
16. Webhook event processing.
17. Error handling and retries.
18. API usage tracking.
19. Connected account synchronization.
20. Automatic synchronization of supported account metadata.

Important:

Do not invent API capabilities. Verify each feature against the current Zernio documentation.

Where Zernio does not support a particular action, communicate that limitation clearly in the application.

Do not implement comments, direct messages, inbox management, or DM automation.

I do not want these features.

Zernio should handle all supported social media publishing and advertising operations. AdBooster should orchestrate, automate, and present these operations through its own interface.

---

# 3. EXPAND ADVERTISING NETWORK SUPPORT

I want AdBooster to support more advertising networks.

Research the available advertising integrations through Zernio and identify additional networks that can genuinely be supported.

Investigate:

- Meta Ads (Facebook and Instagram).
- Google Ads.
- TikTok Ads.
- LinkedIn Ads.
- Pinterest Ads.
- Snapchat Ads.
- X Ads.
- Other networks available through Zernio.

Do not claim that a network is supported simply because it has a social publishing integration.

Advertising and organic publishing are different capabilities.

For each advertising network:

- Verify API availability.
- Verify campaign creation capabilities.
- Verify supported objectives.
- Verify audience targeting.
- Verify budget management.
- Verify creative upload functionality.
- Verify campaign editing.
- Verify reporting and analytics.
- Verify supported conversion tracking.

Build a unified advertising interface with network-specific capabilities handled through a consistent internal architecture.

Never bypass Zernio for an advertising feature that Zernio already provides.

---

# 4. FULLY AUTONOMOUS AGENTIC AI SYSTEM

This is one of the most important parts of the transformation.

I want AdBooster to become an AI-first advertising automation platform.

The AI agent available inside the web application must be capable of managing the platform's supported operations rather than simply responding to text prompts.

### AI providers

Use:

- Groq AI.
- Google Gemini.

Build a provider abstraction that allows models to be switched, selected, or used in fallback configurations.

Do not hardcode one model throughout the application.

Support configurable model selection and provider-specific settings.

### AI agent capabilities

The AI agent should be able to:

**Content management**
- Generate social media posts.
- Generate advertising copy.
- Create content variations.
- Recommend hashtags.
- Adapt content to different social platforms.
- Recommend publishing schedules.
- Prepare content calendars.
- Edit existing drafts.
- Recommend creative improvements.

**Publishing automation**
- Prepare posts for publishing.
- Schedule posts.
- Publish approved posts.
- Monitor publishing results.
- Detect failed posts.
- Retry eligible failures.
- Report publishing problems.

**Advertising automation**
- Generate campaign strategies.
- Recommend campaign objectives.
- Create campaign drafts.
- Recommend budgets.
- Prepare ad creatives.
- Generate ad copy.
- Monitor campaign performance.
- Identify underperforming campaigns.
- Recommend budget adjustments.
- Generate performance summaries.
- Prepare campaign optimization actions.

**Business intelligence**
- Analyze account performance.
- Compare campaign results.
- Identify trends.
- Generate reports.
- Explain advertising metrics.
- Recommend actionable improvements.

### Agent tool architecture

Build a proper agentic architecture.

The AI must interact with the application through controlled tools rather than unrestricted database access.

Examples of internal tools:

- get_connected_accounts
- get_account_posts
- create_post
- edit_post
- schedule_post
- publish_post
- get_publishing_status
- get_campaigns
- create_campaign
- update_campaign
- pause_campaign
- get_campaign_analytics
- generate_report
- manage_content_calendar
- get_account_usage
- get_platform_health

Every tool must have:

- Input validation.
- Authentication.
- Tenant authorization.
- Permission checks.
- Structured output.
- Error handling.
- Logging.
- Execution tracking.

Use tool calling and structured outputs where supported by the selected models.

### Autonomous execution

The agent should be capable of:

1. Understanding user instructions.
2. Creating an execution plan.
3. Selecting appropriate tools.
4. Executing permitted operations.
5. Verifying the results.
6. Handling failures.
7. Reporting completed operations.
8. Maintaining execution history.

Build a task execution system with:

- Agent task queues.
- Execution states.
- Retry mechanisms.
- Task timeouts.
- Idempotency.
- Tool execution logs.
- Failure recovery.
- Usage limits.
- AI cost tracking.

### Autonomy and security boundaries

Autonomous does not mean uncontrolled.

The AI must not:

- Spend advertising money without explicit authorization or an approved spending policy.
- Increase campaign budgets beyond authorized limits.
- Delete customer accounts or data without authorization.
- Change billing information without authorization.
- Bypass account permissions.
- Access another customer's data.
- Execute destructive administrative operations independently.

Allow users to configure automation policies, spending limits, approval requirements, and permitted actions.

Routine approved operations should run autonomously without unnecessary human intervention.

The AI must be able to explain what it did, why it did it, and what happened.

---

# 5. COMPLETE FRONTEND REDESIGN

Redesign the entire frontend.

I do not want an AI-generated-looking website, generic dashboard templates, repetitive cards, excessive gradients, unnecessary glassmorphism, or the typical AI-generated design aesthetic.

I want a professional, human-designed SaaS product.

### Design direction

Study high-quality SaaS and developer platforms for inspiration.

Focus on:

- Strong visual hierarchy.
- Excellent typography.
- Consistent spacing.
- Purposeful layouts.
- Clean navigation.
- Beautiful data visualization.
- Professional dashboard composition.
- Subtle animations.
- Thoughtful interaction design.
- Consistent component architecture.
- Excellent responsive behavior.

Study design patterns from products such as:

- Linear.
- Stripe.
- Vercel.
- Raycast.
- Framer.
- Notion.
- Modern advertising and analytics platforms.

Use these as design references, not templates to copy.

### Frontend requirements

Redesign every existing relevant page:

- Landing page.
- Authentication pages.
- Registration.
- Password recovery.
- User dashboard.
- Admin dashboard.
- Super Admin dashboard.
- Advertising dashboard.
- Social media dashboard.
- Connected accounts.
- Post creation.
- Post scheduling.
- Publishing history.
- Campaign management.
- Analytics.
- Billing.
- Subscription management.
- AI agent interface.
- Settings.
- Notifications.
- API console.
- API documentation.
- Webhook management.
- Developer dashboard.
- System status.
- Support pages.
- Profile management.

Do not leave legacy pages looking disconnected from the redesigned application.

Maintain consistent navigation, visual language, responsive behavior, and functionality.

Every redesigned page must work with real backend data.

Do not replace functional pages with static mockups.

---

# 6. REDESIGN POST CREATION AND SOCIAL MEDIA MANAGEMENT

This area deserves particular attention.

Completely redesign the post creation experience.

### Post composer

Build a professional composer with:

- Rich text editing.
- Image uploads.
- Video uploads.
- Multiple media attachments where supported.
- Platform-specific formatting.
- Character limits.
- Post previews.
- Hashtag assistance.
- AI content generation.
- AI rewriting.
- Content variations.
- Scheduling.
- Draft saving.
- Publishing options.
- Connected account selection.
- Validation.
- Publishing status.

Show previews for each selected social media platform.

Handle different platform requirements correctly.

### Post editing

Introduce the ability to edit posts.

Users should be able to:

- View previously published posts.
- Edit drafts.
- Edit scheduled posts.
- Update supported published posts.
- Duplicate previous posts.
- Reschedule posts.
- View publishing errors.
- Retry failed posts where appropriate.

Respect platform and Zernio API limitations when editing published content.

### Previous posts

Build a connected-account publishing history.

For every connected account, users should be able to see:

- Previous posts.
- Publishing dates.
- Post content.
- Media previews.
- Publishing status.
- Platform.
- Post URL where available.
- Available engagement metrics.
- Available editing actions.

Do not display fabricated engagement metrics.

Synchronize historical posts using the capabilities available through Zernio.

Clearly distinguish posts created through AdBooster from posts discovered through external synchronization when their origins can be determined.

---

# 7. REDESIGN THE DEVELOPER EXPERIENCE

Completely redesign the developer-facing experience.

## Developer API console

Create a professional API console with:

- API key management.
- API key generation.
- API key revocation.
- API usage.
- Request history.
- Response previews.
- HTTP status codes.
- Error messages.
- Rate-limit information.
- API examples.
- Endpoint documentation.
- Authentication examples.

Never expose secret API keys after their initial creation.

## Developer documentation

Rewrite and redesign developer documentation.

Include:

- Getting started.
- Authentication.
- API overview.
- API endpoints.
- Request examples.
- Response examples.
- Error codes.
- Rate limits.
- Webhook integration.
- Social publishing.
- Advertising.
- Account management.
- SDK examples.
- Security recommendations.

Documentation must describe the actual implementation.

## Webhook management

Build a proper webhook management interface.

Include:

- Webhook creation.
- Endpoint configuration.
- Event subscriptions.
- Signing secrets.
- Delivery history.
- HTTP responses.
- Retry history.
- Failure tracking.
- Event replay.
- Signature verification instructions.

Implement secure webhook verification and idempotent event processing.

## System status

Redesign the system status page.

Show real operational information, including:

- Application availability.
- API health.
- Database connectivity.
- Queue worker status.
- Cron execution status.
- Zernio integration health.
- AI provider availability.
- Webhook processing.
- Background job failures.

Never show fake green operational indicators.

Build actual health checks and monitoring.

---

# 8. SUPER ADMIN / OWNER SYSTEM

This is a critical requirement.

The Super Admin and Owner are the same highest-level account.

The Super Admin/Owner must have authority superior to regular administrators.

### Role hierarchy

Implement a centralized role and permission system.

Recommended hierarchy:

1. Super Admin / Owner.
2. Admin.
3. Support or operational staff, if applicable.
4. Regular user.

The Super Admin must have exclusive access to critical ownership operations.

### Super Admin capabilities

The Super Admin should be able to:

- Manage all users.
- Manage administrators.
- Promote and demote administrators.
- Suspend and reactivate accounts.
- Manage subscriptions.
- Manage billing configurations.
- Configure system-wide settings.
- Manage advertising integrations.
- Configure Zernio.
- Configure AI providers.
- Manage API limits.
- Manage usage limits.
- Manage pricing.
- Manage platform announcements.
- Manage maintenance mode.
- View system-wide analytics.
- View audit logs.
- Monitor cron jobs.
- Monitor queues.
- Monitor failed operations.
- Manage feature flags.
- Configure automation policies.
- Manage security settings.
- Manage system notifications.
- Manage legal and policy content.

Critical operations must be restricted to the Super Admin.

Regular administrators must not be able to promote themselves, change ownership, access protected system secrets, or override owner-only permissions.

### Ownership security

- Protect owner identity.
- Prevent accidental owner deletion.
- Prevent privilege escalation.
- Require strong authentication for sensitive operations.
- Implement CSRF protection.
- Maintain audit trails.
- Log critical configuration changes.
- Protect against IDOR and privilege escalation.

The backend must enforce these permissions. Hiding buttons in the frontend is not sufficient.

### Super Admin announcements

Add the ability for the Super Admin to publish platform updates.

Support:

- Announcements.
- Product updates.
- Maintenance notices.
- Feature releases.
- Important security notices.
- General notifications.

Allow announcements to be targeted to all users or selected audiences.

Include publishing dates, visibility controls, and announcement history.

Make the announcement system functional end to end.

---

# 9. USER AND ADMIN DASHBOARD FUNCTIONALITY

Redesign and audit all user and administrator dashboard pages.

Every dashboard component must display accurate information from the backend.

Implement:

- Real usage statistics.
- Connected account counts.
- Published post counts.
- Scheduled posts.
- Failed posts.
- Active campaigns.
- Campaign expenditure.
- Advertising performance.
- AI usage.
- API usage.
- Subscription status.
- Recent activity.
- Notifications.
- Account health.

Ensure that all dashboard actions work.

Remove placeholder statistics and nonfunctional controls.

Implement proper loading, empty, success, and error states.

---

# 10. CRON JOBS, QUEUES AND BACKGROUND PROCESSING

Perform a complete audit of the existing cron jobs and asynchronous queue architecture.

The existing application uses asynchronous queue processing. Preserve and improve this architecture.

Inspect:

- Cron scheduling.
- Queue dispatch.
- Queue workers.
- Scheduled posts.
- Advertising synchronization.
- Campaign monitoring.
- Subscription renewal.
- Usage accounting.
- Notifications.
- Webhook processing.
- AI automation.
- Cleanup jobs.
- Failed jobs.

### Reliability requirements

Implement:

- Proper job locking.
- Duplicate execution prevention.
- Idempotent operations.
- Retry policies.
- Exponential backoff where appropriate.
- Dead-letter handling.
- Execution timeouts.
- Structured logging.
- Job status tracking.
- Failure alerts.
- Worker health checks.

Ensure scheduled posts and advertising operations cannot accidentally execute multiple times.

Add monitoring for jobs that stop running.

Do not silently swallow exceptions.

---

# 11. GOOGLE ANALYTICS / GOOGLE TAG MANAGER

Add the following tracking script to the project:

<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-NZDVJ9PK"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>

Requirements:

- Integrate the supplied code into the appropriate global frontend layout.
- Avoid duplicate script injection.
- Ensure it works across relevant public and authenticated pages.
- Avoid tracking sensitive information.
- Make tracking consent-aware.
- Respect user cookie preferences.
- Do not load non-essential tracking before the required consent is obtained.
- Verify that the implementation does not break existing scripts.

Important: The supplied script identifies a GTM container. Verify the intended Google Tag Manager installation and whether additional container configuration is needed. Do not invent a GA4 measurement ID.

---

# 12. LEGAL, PRIVACY AND REGULATORY COMPLIANCE

Completely review and update the legal pages.

AdBooster operates online and may serve customers in Nigeria, Africa, Europe, the United States, and Asia.

Research applicable legal requirements rather than writing generic legal text.

Consider:

### Nigeria

- Nigeria Data Protection Act 2023.
- Applicable Nigeria Data Protection Commission requirements.
- Nigerian consumer protection requirements.
- Electronic transaction requirements.
- Applicable business and advertising regulations.

### Africa

- Applicable national data protection laws.
- African Union data protection frameworks.
- Relevant regional regulatory requirements.

### European Union

- GDPR.
- ePrivacy requirements.
- EU consumer protection requirements.
- Digital Services Act where applicable.
- Relevant advertising transparency requirements.

### United States

- Applicable federal privacy requirements.
- California CCPA/CPRA.
- State privacy laws.
- FTC advertising and consumer protection requirements.
- Applicable children's privacy requirements.

### Asia

Assess relevant requirements for the actual markets served, including where applicable:

- Singapore PDPA.
- India's Digital Personal Data Protection Act.
- Japan APPI.
- South Korea PIPA.
- Other applicable local regulations.

Do not falsely claim compliance with every jurisdiction simply because a policy mentions its laws.

Identify where legal counsel or additional operational controls are needed.

### Legal pages to create or update

1. Terms and Conditions.
2. Terms of Use.
3. Privacy Policy.
4. Cookie Policy.
5. Refund Policy.
6. Acceptable Use Policy.
7. Company Policy.
8. Open Source Policy.
9. Donation Policy.
10. Contribution Policy.
11. Data Processing Agreement where applicable.
12. Advertising and Platform Usage Policy.

Avoid contradictory policies and duplicate definitions.

Clearly explain:

- User responsibilities.
- Account security.
- Third-party integrations.
- Advertising account ownership.
- AI-generated content.
- Payments.
- Subscription renewals.
- Refund eligibility.
- Data processing.
- Data retention.
- Account deletion.
- Intellectual property.
- Open-source components.
- Service limitations.
- Liability.
- Dispute resolution.
- Termination.

### Cookie consent

Build a proper cookie consent management system.

The banner must provide meaningful choices, not simply an Accept button.

Include:

- Accept all.
- Reject non-essential cookies.
- Customize preferences.
- Save preferences.

Categorize cookies and trackers appropriately:

- Strictly necessary.
- Functional.
- Analytics.
- Advertising and marketing.

Explain the purpose of each category.

Implement:

- Consent storage.
- Consent withdrawal.
- Preference management.
- Cookie inventory.
- Consent timestamps.
- Applicable consent records.
- Consent-aware tracking.
- A cookie settings control accessible after the initial decision.

Do not load optional tracking technologies before obtaining legally required consent.

The cookie policy must explain the cookies and trackers actually used by the application.

Have jurisdiction-specific legal text reviewed by qualified counsel before representing it as legally approved.

---

# 13. SECURITY AUDIT AND REMEDIATION

Conduct a complete security review.

Investigate:

- Hardcoded credentials.
- API keys.
- Database passwords.
- Exposed temporary passwords.
- Authentication weaknesses.
- Authorization weaknesses.
- CSRF.
- XSS.
- SQL injection.
- IDOR.
- Session management.
- File uploads.
- API authentication.
- Webhook verification.
- Rate limiting.
- Password reset functionality.
- Privilege escalation.
- Secrets in logs.
- Debug endpoints.
- Sensitive information in frontend JavaScript.

### Previously identified security concerns

A previous repository assessment identified:

- Seven hardcoded secret-like strings in one assessment.
- A temporary password literal in `database/admin_sweep.php`.
- Example API keys in developer documentation and SDK-related code.
- Previously committed live keys in `config/apikeys.php`, according to the assessment.

These are reported findings, not independently verified current vulnerabilities.

Inspect the current repository and verify each finding.

Immediately remove exposed credentials from application code.

Move secrets into environment configuration.

Add:

- `.env.example` containing placeholders only.
- `.gitignore` protection.
- Secret scanning.
- Dependency auditing.
- Input validation.
- Output escaping.
- Secure session configuration.
- Appropriate HTTP security headers.

If real credentials have been exposed, document the affected integrations and arrange rotation.

Removing a secret from the latest commit does not remove it from Git history. Assess the exposure and remediate appropriately.

Never commit real secrets.

---

# 14. CODE QUALITY AND ARCHITECTURAL REFACTORING

A previous code-quality assessment reported that AdBooster has a substantial PHP monolith with several oversized files.

Some reported findings include:

- 135,953 source LOC.
- 38 files exceeding 500 lines.
- 12 files exceeding 1,000 lines.
- `modules/ThirdPartyGateway.php` reported at approximately 2,184 lines.
- `includes/app_header.php` reported at approximately 1,742 lines.
- `modules/AsyncQueue.php` reported at approximately 1,364 lines.
- No formal automated test specifications detected in one assessment.
- Missing enforced lint and formatting configuration.
- Inconsistent observability.
- No clearly established health endpoint in the assessed snapshot.

These figures may represent different repository snapshots. Recalculate them from the actual checked-out code.

### Refactoring objectives

Break large files into cohesive modules.

Improve separation of:

- Controllers.
- Services.
- Repositories.
- Models.
- API integrations.
- Authentication.
- Authorization.
- Validation.
- Queue processing.
- AI services.
- Advertising services.
- Social publishing.
- Reporting.
- Logging.

Do not split files merely to reduce line counts.

Preserve existing functionality and public interfaces unless there is a documented reason to change them.

### Gateway architecture

Improve the existing gateway architecture.

Zernio should be the sole social publishing and advertising gateway.

Build clean service boundaries so that the application is easier to test and maintain.

Avoid unnecessary abstraction layers.

Use strict typing where practical.

---

# 15. AUTOMATED TESTING AND CI/CD

One of the most important technical weaknesses identified in the previous assessment was the lack of a meaningful automated test suite.

Fix this properly.

### PHP testing

Use PHPUnit.

Create actual automated tests for:

- Authentication.
- Authorization.
- Role hierarchy.
- Super Admin operations.
- User permissions.
- Zernio integration using mocked HTTP responses.
- Post creation.
- Post editing.
- Scheduling.
- Publishing status.
- Advertising workflows.
- AI tool execution.
- Webhook verification.
- Queue processing.
- Cron execution.
- Billing.
- Subscription management.
- API authentication.
- Data validation.

Do not depend on real advertising accounts or live Zernio credentials to execute ordinary unit tests.

Use mocks and fixtures.

### Frontend testing

Introduce appropriate tests for the existing frontend stack.

Test critical user journeys.

### CI pipeline

Improve GitHub Actions.

Run:

1. PHP syntax checks.
2. PHPUnit.
3. PHP static analysis.
4. PHP linting and formatting checks.
5. JavaScript syntax checks.
6. Frontend tests.
7. Dependency security audits.
8. Build verification.
9. Relevant integration tests.

Fail the pipeline when mandatory checks fail.

Do not create tests that merely assert that a function exists.

Tests must verify meaningful behavior.

---

# 16. FRESH INSTALLATION AND DEVELOPER ONBOARDING

The project must be installable from a fresh clone.

Improve:

- README.
- Installation instructions.
- Environment setup.
- Database setup.
- Cron setup.
- Queue worker setup.
- API configuration.
- AI provider configuration.
- Zernio configuration.
- Testing instructions.
- Deployment instructions.

Create a complete `.env.example`.

Consider Docker and Docker Compose for reproducible local development if compatible with the existing architecture.

A developer should be able to understand how to run the project without needing access to the production environment.

Ensure test execution does not require live third-party credentials.

---

# 17. DATABASE AUDIT — PERFORM THIS LAST

THIS SECTION MUST BE EXECUTED ONLY AFTER THE OTHER PROJECT TRANSFORMATIONS HAVE BEEN COMPLETED, TESTED, AND DOCUMENTED.

The database file:

`livedbsqlfile.sql`

is my live database export.

It contains production-related data that matters.

I want the database schema cleaned up so it accurately reflects the final application architecture.

However, preserving existing customer information is more important than deleting unnecessary tables.

### Absolute database protection rules

NEVER:

- Delete the existing live database.
- Drop all tables and recreate them.
- Delete users.
- Delete customer accounts.
- Delete connected account records.
- Delete advertising history.
- Delete financial transactions.
- Delete subscription records.
- Delete important logs or audit records.
- Truncate production tables.
- Run destructive SQL directly against production.
- Assume an unfamiliar table is unnecessary.

### Database audit procedure

First, inventory every table.

For each table, document:

- Table name.
- Purpose.
- Columns.
- Relationships.
- Foreign keys.
- Indexes.
- Constraints.
- Data dependencies.
- Application files that use it.
- Whether it is still relevant.

Compare the existing database with the final application code.

Identify:

- Duplicate tables.
- Obsolete tables.
- Unused columns.
- Missing columns.
- Missing indexes.
- Broken relationships.
- Legacy Bundle.social references.
- Incorrect schema definitions.
- Missing constraints.
- Tables that no longer have application consumers.

### Cleanup procedure

1. Back up the original SQL file.
2. Create a verified copy of the database.
3. Import the backup into an isolated local database.
4. Audit the schema.
5. Map existing customer data.
6. Build a migration plan.
7. Identify tables that can safely be retired.
8. Check all foreign key dependencies.
9. Implement forward migrations.
10. Test migrations on a copy of the live database.
11. Verify row counts and important relationships.
12. Test all application features against the migrated database.
13. Prepare rollback migrations where feasible.
14. Generate an updated SQL export.

Only remove a table after proving that:

- The application no longer uses it.
- No relevant customer data depends on it.
- No historical records require it.
- No external process depends on it.
- A verified backup exists.
- The migration has been tested.

Prefer archiving or retaining uncertain historical tables over deleting them.

The final database must support the final application without destroying important existing information.

### Database deliverables

Produce:

- Original schema inventory.
- Final schema inventory.
- Database migration files.
- Migration documentation.
- Backup verification report.
- Removed-table report.
- Retained-table report.
- Data integrity test results.
- Updated `livedbsqlfile.sql`.

Do not overwrite the original live SQL export until the replacement has been independently verified.

---

# 18. REMOVE UNNECESSARY PROJECT FILES

Audit the entire repository.

Identify:

- Unused files.
- Obsolete scripts.
- Unused dependencies.
- Duplicate documentation.
- Legacy integrations.
- Dead code.
- Unused assets.
- Old migrations.
- Abandoned experiments.
- Unreferenced SQL files.
- Unnecessary development artifacts.

Do not delete files based on their names alone.

Search references, inspect runtime usage, and verify dependencies.

Preserve:

- Licensing information.
- Copyright notices.
- Security documentation.
- Required legal documents.
- Relevant migration history.
- Important operational scripts.
- Customer data.
- Necessary configuration templates.

Produce a report of removed, retained, and deprecated files.

---

# 19. INSTALL AND USE THE BEST AVAILABLE AI CODING SKILLS

I want you to use the best available coding-agent skills to improve the quality of the implementation.

First, inspect my Ubuntu development environment.

Determine which coding agents, tools, skills, and dependencies are already installed.

Do not reinstall tools unnecessarily.

Search for reputable open-source skills and workflows covering:

### Frontend engineering

- Frontend design.
- UI/UX design.
- React and modern JavaScript.
- Responsive design.
- Accessibility.
- Design systems.
- Advanced animations.
- Motion design.
- Web performance.

### Backend engineering

- PHP architecture.
- API development.
- Database design.
- Security engineering.
- Testing.
- Code refactoring.
- Performance optimization.

### AI engineering

- AI agents.
- Tool calling.
- Multi-agent orchestration.
- Groq integrations.
- Gemini integrations.
- Structured outputs.
- Agent memory.
- Workflow automation.
- AI security.

### Advanced visual engineering

- Three.js.
- WebGL.
- 3D web interfaces.
- GSAP.
- Motion libraries.
- Interactive visualizations.

### DevOps and quality

- GitHub Actions.
- CI/CD.
- Docker.
- Automated testing.
- Code review.
- Security auditing.
- Observability.

Use high-quality, actively maintained skills from trustworthy sources.

Inspect each skill before installation.

Avoid installing:

- Malicious repositories.
- Unverified executable scripts.
- Duplicate skills.
- Unmaintained dependencies.
- Skills that request unnecessary secrets.
- Skills that introduce incompatible project dependencies.

Install compatible skills locally for the coding agent I use.

Ask for authorization before installing system-level packages or modifying global configurations.

Maintain a list of installed skills and their sources.

Use the skills as engineering assistance, not as a substitute for inspecting and testing the code.

---

# 20. GITHUB WORKFLOW — COMMIT AFTER EVERY COMPLETED FEATURE

The GitHub repository must remain organized throughout development.

Repository:

https://github.com/FushionHub/adbooster_net

Before modifying anything:

1. Check the current branch.
2. Check the Git working tree.
3. Inspect existing uncommitted changes.
4. Pull or reconcile remote changes safely.
5. Create a dedicated working branch.
6. Establish a baseline.
7. Run existing tests and document baseline failures.

### Commit policy

After each independently completed feature:

1. Finish implementation.
2. Run relevant tests.
3. Review changed files.
4. Check for secrets.
5. Verify no unrelated changes were introduced.
6. Commit the completed feature.
7. Push the branch to GitHub.
8. Record the commit hash.

Use meaningful commit messages.

Examples:

- `feat(zernio): centralize social publishing integration`
- `feat(ai): implement autonomous campaign management`
- `feat(posts): add post editing and publishing history`
- `feat(admin): introduce owner-level permissions`
- `feat(developer): redesign API console`
- `fix(queue): prevent duplicate scheduled publishing`
- `test(api): add Zernio integration coverage`

Avoid massive commits that mix unrelated features.

Never force-push or overwrite another developer's work without explicit authorization.

Do not push unfinished, untested, or security-sensitive changes simply to satisfy the commit schedule.

If a feature fails testing, fix it before committing.

If GitHub access is unavailable, continue locally and report the blocker rather than pretending a push succeeded.

---

# 21. EXECUTION ORDER

Follow this sequence.

Do not jump directly to implementation without understanding the project.

## Phase 1 — Complete project discovery

- Clone or inspect the repository.
- Understand the architecture.
- Read all relevant documentation.
- Inspect frontend and backend.
- Inspect database interactions.
- Audit Zernio.
- Audit Bundle.social.
- Audit cron jobs.
- Audit queue processing.
- Audit security.
- Audit Git history.
- Establish baseline tests.

Deliverable: A complete technical audit and implementation roadmap.

## Phase 2 — Environment and engineering tools

- Inspect Ubuntu environment.
- Identify installed coding agents.
- Inspect available skills.
- Install approved missing skills.
- Establish development configuration.
- Create `.env.example`.
- Improve local setup.
- Configure quality tooling.

## Phase 3 — Architecture and security foundation

- Improve service boundaries.
- Centralize Zernio integration.
- Remove Bundle.social dependencies safely.
- Improve authentication and authorization.
- Fix security vulnerabilities.
- Introduce structured logging.
- Implement health checks.

## Phase 4 — Zernio product functionality

- Social account management.
- Publishing.
- Scheduling.
- Editing.
- Publishing history.
- Advertising.
- Analytics.
- Webhooks.
- Error recovery.

## Phase 5 — AI agent system

- Groq integration.
- Gemini integration.
- Model selection.
- Agent orchestration.
- Tool calling.
- Automation policies.
- Execution history.
- Autonomous publishing.
- Autonomous advertising workflows.
- AI analytics and reporting.

## Phase 6 — Frontend transformation

- Design system.
- Landing page.
- User dashboard.
- Admin dashboard.
- Super Admin dashboard.
- Post composer.
- Advertising dashboard.
- Developer console.
- Documentation.
- Webhook management.
- Status dashboard.
- Settings and billing.

## Phase 7 — Super Admin and business management

- Owner-level authorization.
- Admin management.
- Platform configuration.
- Announcements.
- Usage controls.
- System monitoring.
- Audit trails.

## Phase 8 — Cron jobs and reliability

- Queue improvements.
- Scheduling reliability.
- Worker monitoring.
- Retry handling.
- Idempotency.
- Failed job recovery.

## Phase 9 — Legal and analytics

- Legal pages.
- Cookie consent.
- Privacy controls.
- Google Tag Manager.
- Consent-aware analytics.

## Phase 10 — Testing and documentation

- PHPUnit.
- Frontend tests.
- API tests.
- CI improvements.
- Security testing.
- Installation documentation.
- Developer documentation.

## Phase 11 — Final database transformation

Only after the preceding phases have been completed and tested:

- Audit `livedbsqlfile.sql`.
- Preserve customer data.
- Implement migrations.
- Retire verified obsolete schema.
- Verify data integrity.
- Generate the final database export.

## Phase 12 — Final production readiness

- Run the full test suite.
- Verify all critical workflows.
- Verify authorization boundaries.
- Verify integrations.
- Verify background jobs.
- Verify database integrity.
- Review performance.
- Review security.
- Review responsive layouts.
- Review GitHub history.
- Prepare deployment instructions.

---

# 22. DEFINITION OF DONE

A feature is not complete simply because its code has been written.

Every feature must satisfy the following:

- Backend implementation works.
- Frontend implementation works.
- Database integration works.
- Authentication is enforced.
- Authorization is enforced.
- Input validation works.
- Error handling works.
- Logging is available.
- Relevant tests pass.
- Documentation is updated.
- No unrelated features are broken.
- Changes are committed and pushed successfully.

The overall project is complete only when:

1. Bundle.social is completely removed from active application functionality.
2. Zernio is the sole social publishing and advertising infrastructure.
3. All supported advertising features work.
4. Social media publishing and editing work.
5. The AI agent can execute authorized workflows.
6. Groq and Gemini integrations work.
7. The frontend has been comprehensively redesigned.
8. User and administrator dashboards work.
9. Super Admin/Owner has superior backend-enforced privileges.
10. Developer tools and documentation are functional.
11. Cron jobs and queues are reliable.
12. Security vulnerabilities have been addressed.
13. Legal pages and consent management are implemented.
14. Automated testing and CI are meaningful.
15. The database is aligned with the final architecture.
16. Existing important customer data is preserved.
17. The repository is documented and maintainable.

---

# 23. IMPORTANT ENGINEERING INSTRUCTIONS

Follow these instructions throughout the project.

**DO NOT:**

- Rewrite the entire application unnecessarily.
- Break working features to introduce new ones.
- Delete important customer data.
- Use fake data to make dashboards appear functional.
- Hardcode API keys.
- Expose secrets in JavaScript.
- Bypass Zernio with unnecessary third-party gateways.
- Implement comments or DM features.
- Introduce unverified API capabilities.
- Create unnecessary microservices.
- Install random coding-agent skills.
- Use untested database migrations.
- Silently swallow exceptions.
- Create nonfunctional UI buttons.
- Claim a feature works without testing it.
- Push broken code.
- Claim legal compliance without verification.
- Execute destructive actions without authorization.

**DO:**

- Read the code before changing it.
- Reuse working functionality.
- Build incrementally.
- Test every feature.
- Prioritize security.
- Preserve customer data.
- Follow the actual Zernio API documentation.
- Maintain clean architecture.
- Use meaningful Git commits.
- Keep documentation updated.
- Report blockers honestly.
- Verify all changes.

---

# 24. FINAL WORKING STYLE AND REPORTING

Work like an experienced engineering team, not an AI assistant trying to finish everything in one response.

Take your time.

Do not sacrifice quality for speed.

Keep a project transformation checklist and update it as features are completed.

For each phase, report:

1. What you inspected.
2. What you discovered.
3. What you changed.
4. Why you changed it.
5. Files affected.
6. Tests executed.
7. Test results.
8. Git commit hash.
9. GitHub push status.
10. Remaining issues.

Maintain a central project document, for example:

`docs/PROJECT_TRANSFORMATION.md`

Also maintain:

- `docs/ARCHITECTURE.md`
- `docs/SECURITY_AUDIT.md`
- `docs/DATABASE_MIGRATION.md`
- `docs/AI_AGENT_ARCHITECTURE.md`
- `docs/ZERNIO_INTEGRATION.md`
- `docs/DEPLOYMENT.md`
- `docs/CHANGELOG.md`

Update these documents as implementation progresses.

Do not create duplicate documentation if equivalent maintained documents already exist.

If you encounter an architectural decision that could significantly affect existing customers, billing, advertising expenditure, or production data, stop and document the decision before proceeding.

# FINAL INSTRUCTION

I am not asking for a superficial redesign or a collection of new features.

I want AdBooster transformed into a serious, reliable, scalable, AI-powered advertising SaaS product.

The vision is simple:

**Zernio handles the social media publishing and advertising infrastructure. Groq and Gemini power an intelligent autonomous agent. AdBooster provides the business logic, user experience, automation, analytics, and management layer that brings everything together.**

The AI should do more than generate content. It should understand the user's objectives, plan campaigns, manage publishing, monitor performance, execute authorized tasks, detect problems, and continuously help users improve their advertising results.

Build it with the mindset of a principal engineer responsible for a production SaaS serving thousands or potentially millions of customers.

Understand first. Plan carefully. Implement incrementally. Test thoroughly. Preserve data. Secure everything. Document your work. Push verified features to GitHub.

**Quality, reliability, security, and customer data preservation take priority over speed.**