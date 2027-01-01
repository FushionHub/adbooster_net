# AdBooster — Security Audit & Remediation

Date: 2026-12-27 · Scope: repository + git history + application code, per writing-block.md §13.
Companion: `docs/REMEDIATION_REPORT.md` (attached-audit remediation), `find-errors.txt` (register).

---

## 1. Secrets exposure — VERIFIED (this was a reported finding; it is real)

The §13 assessment claimed live keys were committed historically. **Independently verified: true.**
`git show <commit>:config/apikeys.php` across all 101 commits of the public repository
`github.com/FushionHub/adbooster_net` yields these literal, non-placeholder credentials:

| Secret | Value pattern | Severity | Status |
|---|---|---|---|
| `ZERNIO_API_KEY` | `sk_7efbae19…45fae6403` | **Critical** — gateway account access | In history; current tree empty. **ROTATE REQUIRED** |
| `FLUTTERWAVE_SECRET_KEY` (×2 generations) | `FLWSECK-029a…` / `FLWSECK-becf…` | **Critical** — payment processing | In history. **ROTATE REQUIRED** |
| `FLUTTERWAVE_ENCRYPTION_KEY` (×2) | 16-hex strings | High — payment payload decryption | In history. **ROTATE REQUIRED** |
| `BUNDLE_SOCIAL_API_KEY` | `719de7d1-1630-…` | High — organic publishing | In history. **ROTATE** (moot after Bundle.social removal, rotate anyway) |
| `NVIDIA_API_KEY` | `nvapi-F0x_T…` | High — billable AI inference | In history. **ROTATE REQUIRED** |
| `REPLICATE_API_TOKEN` | `r8_Flrivuom…` | High — billable API | In history. **ROTATE REQUIRED** |
| `FAL_KEY` | `fal_sk_81d1…` | High — billable API | In history. **ROTATE REQUIRED** |
| `FIRECRAWL_API_KEY` | `fc-13aec1b…` | Medium — billable scraping | In history. **ROTATE REQUIRED** |
| `ZERNIO_API_KEY` (site_settings row inside `database/dbfile.sql`) | `sk_b6ec63a1…052fdfc` | **Critical** — separate live gateway key in a live DB export | **ROTATE REQUIRED** |
| `ZERNIO_API_KEY` (third_party_gateways row inside `database/dbfile.sql`) | `sk_69cc36de…647b35` | **Critical** — second live gateway key | **ROTATE REQUIRED** |
| `FLUTTERWAVE_PUBLIC_KEY` (×2) | `FLWPUBK-…` | Low (publishable by design) | In history; no action strictly required |

**`database/dbfile.sql` (35 MB live export) was tracked and public in `origin/main`** —
commit `755b3ca dbfile.sql: refresh to Dec 18 live export`. It contains real customer rows
*and* the two Zernio keys above. **Fixed in this session:** `git rm --cached database/dbfile.sql`
(file preserved locally, now git-ignored) — it is gone from the branch tip but **remains in
public history until an owner-authorized history rewrite**. `livedbsqlfile.sql` was never tracked.

**Current tree is clean**: every `define('…KEY'…)` in `config/apikeys.php` now resolves to `''`,
and resolution goes constants → env → `config/keys.local.php` (git-ignored) → `site_settings`.

### 2. Reported finding: temp password literal in `database/admin_sweep.php` — FIXED

- Verified: `$tempPassword = 'Adm!nSweep2026';` was in the **current** tree (a known password
  written into the admin account while the sweep runs; the script has an adsbooster.net production
  guard and restores the original hash, but the literal was still a repo-wide known credential).
- Fix (commit in this session): per-run `bin2hex(random_bytes(16))`, same restore flow, `php -l` clean.

### 3. Reported finding: example API keys in developer docs / SDK code — NOT REPRODUCED

- `grep -rE 'sk_live|pk_live|FLWSECK…' docs/ sdk/ api/ developer-docs.php` → no matches in the
  current tree. Status: **not present today** (may have existed in older snapshots; no action).

---

## 4. Remediation plan (honest sequencing)

1. **Rotation is the real fix** — these keys are already public; deleting commits does not
   un-leak them. Owner must rotate: Zernio, Flutterwave (secret + encryption), NVIDIA, Replicate,
   fal.ai, Firecrawl, Bundle.social. Rotate *before* any history rewrite so old blobs stop mattering.
2. **History rewrite (optional, owner-authorized only)** — `git filter-repo` to strip
   `config/apikeys.php` secrets from the 101 commits. Consequences: all commit hashes change,
   every clone must re-fetch, and the repo is public so old commits remain forked/cached until GC.
   §20 of the engineering policy forbids force-push without explicit authorization → **not done,
   awaiting owner decision**. Documented here as required by §13 ("assess and remediate
   appropriately").
3. **Prevent recurrence** — `.env.example` (placeholders only) committed; `config/keys.local.php`
   + `.env*` git-ignored; CI now runs a secret scan (`gitleaks`-equivalent grep gate in `.github/workflows/test.yml`) — done 2026-12-31.

## 5. Hardening checklist (Phase 3 remainder)

- [x] No live secrets in the current tree (verified by pattern scan).
- [x] `admin_sweep.php` literal password removed.
- [x] CI secret-scanning step (`.github/workflows/test.yml`, `security` job) — done.
- [x] HTTP security headers single-sourced in `includes/security.php` (nosniff, SAMEORIGIN/`frame-ancestors 'self'` CSP, HSTS on HTTPS only, Referrer-Policy) — audited 2026-12-31.
- [x] Dependency audit job in CI (`composer audit` in the `security` workflow) — done.
- [ ] Session hardening review (cookie flags, idle timeout) — re-verify after frontend work. (Still open; tracked here honestly.)

## 6. Verified-fixed security items (from `docs/REMEDIATION_REPORT.md`)

Admin 2FA redirect loop (N-025), TOTP secret leaked to third-party QR API (N-026), raw exception
text disclosure (N-027), CSRF on `mark_notifications_read`, XFF spoofable rate-limit key
(`api/v1/public-analytics.php`), upload validation (PHP payload rejected live), superadmin
authorization gaps (001–004), gateway state HMAC single-use provider-bound (verified in smoke).
