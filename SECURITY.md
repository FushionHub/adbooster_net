# Security Policy

## Reporting a vulnerability

Please report suspected vulnerabilities privately to the maintainers —
do **not** open a public GitHub issue for an undisclosed security problem.

- Preferred: GitHub private vulnerability reporting on
  `FushionHub/adbooster_net` (Security → Report a vulnerability).
- Include: affected file/route, reproduction steps, and impact. Proof-of-concept
  requests against production (`adsbooster.net`) or real customer accounts are
  never authorized; test only against your own instance.

We aim to acknowledge reports within a few business days and to ship a fix
or a mitigation plan before any public disclosure, coordinated with the reporter.

## Supported versions

| Version | Supported |
|---|---|
| `main` (latest) | Yes |
| Older snapshots | No — upgrade to `main` |

Runtime floor: **PHP 8.3.38+ or 8.4.29+** on MySQL 8 / MariaDB 10.3+
(older PHP branches are end-of-life upstream and receive no security fixes).

## Credential hygiene

- Never commit live API keys, webhook secrets, or database exports to this
  repository. Credentials resolve via environment variables,
  `config/keys.local.php` (git-ignored, web-inaccessible), or `site_settings`.
- If a credential was ever committed, rotate it at the provider first —
  removing it from HEAD does not purge git history.
- Gateway (Zernio) and payment (Paystack/Flutterwave) keys are deliberately
  not editable from the admin panel; the panel shows read-only health only.

See `docs/SECURITY_AUDIT.md` for the last full security audit record.
