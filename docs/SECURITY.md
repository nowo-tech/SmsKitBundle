# Security

Bundle-specific security analysis. The short GitHub reporting policy lives in [`.github/SECURITY.md`](../.github/SECURITY.md).

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model and mitigations](#threat-model-and-mitigations)
- [Admin action exposure](#admin-action-exposure)
- [Secrets and cryptography](#secrets-and-cryptography)
- [Logging](#logging)
- [Resource limits](#resource-limits)
- [CSRF](#csrf)
- [Dependencies and updates](#dependencies-and-updates)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [AI security audit (REQ-SEC-004)](#ai-security-audit-req-sec-004)
- [Reporting a vulnerability](#reporting-a-vulnerability)

## Scope

Covers the sender (`ConfiguredSmsSender`), the provider registry and the bundled providers (Twilio, SMS Bridge, log,
null), the guarded provider HTTP client, the configuration resolver and the `sms` settings section, the
`nowo:sms:send` command, the send-test admin action (controller, route loader, rate limiter, compile-time guards), the
AuthKit password-reset adapter and the configuration tree. It does **not** cover the host firewall, the InstanceSettings
admin UI and storage (see that bundle's security guide), DoctrineEncryptBundle's cryptography and key storage, host
providers, the providers' own services (Twilio, SMS Bridge), or what callers put in a message body.

## Attack surface

| Input | Where | Notes |
| --- | --- | --- |
| Admin HTTP `POST` (session) | `test_action.path` (only when the host imports the `nowo_sms_kit` route loader) | InstanceSettings access checker for the `sms` area, FormKit CSRF-only form, rate limit; sends only to the saved test recipient. |
| Settings values | `sms` section (admin UI, import, code) | Validated by InstanceSettings with the field types and constraints of the section (E.164, sender id, SID patterns, absolute URL). |
| Provider endpoints | `twilio.api_base_url` (config), `bridge_base_url` (setting / config) | Every request goes through the outbound URL guard and the endpoint checks below. |
| Provider responses | Twilio / SMS Bridge | Decoded as JSON with `toArray(false)`; non-JSON bodies are ignored; error texts are masked and truncated before they reach exceptions, flashes or logs. |
| `SmsMessage` from callers | application code, AuthKit adapter, CLI | Destination and sender validated (E.164 / sender id), body trimmed and length-capped. |
| CLI arguments | `nowo:sms:send` | Operator input; same validation as code. |
| Configuration | `nowo_sms_kit.*` | Validated at compile time; security switches must be literal booleans. |

## Threat model and mitigations

| Threat | Mitigation |
| --- | --- |
| **SSRF through a provider URL** (an admin or an import points `bridge_base_url` at an internal service or cloud metadata) | `nowo-tech/outbound-url-guard-bundle` on every request: private / loopback ranges refused unless `http.allow_private_endpoints` is true; with `http.resolve_dns: true` (default) every hostname is resolved, checked (cloud metadata refused, also when private endpoints are allowed) and the checked address pinned (`resolve`, no DNS rebinding); metadata literals and well-known metadata names are always refused. **With `resolve_dns: false` hostnames are not checked**: a name resolving to metadata is accepted — keep it on (Docker service names resolve too); the bundle logs a warning on every send when `resolve_dns: false` meets `allow_private_endpoints: true`. Also: IDN / `%`-encoded hosts refused, `max_redirects: 0`, HTTPS required by default, URLs with user info, query or fragment refused, response bodies capped (`http.max_response_bytes`, 64 KiB). Provider texts never reach the UI (see below), so an internal endpoint's answer cannot be read back through the send-test action. Residual: ports are not restricted (port probing of hosts the policy accepts, POST only, rate limited); outbound proxies (`HTTPS_PROXY`) resolve hosts themselves, bypassing the pin — use `NO_PROXY` for provider hosts. |
| **Credential disclosure** | Auth Tokens and client keys are `SettingField::secret()` values (encrypted at rest by InstanceSettings / DoctrineEncrypt, never rendered back); config fallbacks should be `%env()%`. `SmsConfig` / `SmsFallbacks` mark them `#[SensitiveParameter]` and mask them in `__debugInfo()`. Credentials are sent only in the `Authorization` header (HTTP Basic or Bearer), never in URLs, logs, flashes or exception messages. |
| **Personal data and provider text in logs / UI** (phone numbers, one-time codes, internal responses) | Exception messages are written by the bundle (numbers masked); whatever the provider or the transport said goes to `SmsSendException::getDetail()` only (string value of a documented key, masked by `Redactor`: numbers, `AC…` / `MG…` / `SM…` SIDs, whole `smscli_` keys whatever their separators, text after a CR / LF dropped; truncated to 120 characters) and is logged on the `sms` channel — never flashed, never `json_encode` of a whole payload. The send-test flash shows the bundle reason plus a random reference that points to the log entry. The body is never logged (the log provider records its length only). `SmsSendResult::raw` may contain the destination: callers must not log it. |
| **SMS pumping, toll fraud, SMS bombing** (anonymous AuthKit resets, test action, application code) | Destination policy on every send (`nowo_sms_kit.destinations`): premium / satellite / international-network prefixes refused by default (`+870`, `+878`, `+881`, `+882`, `+883`, `+888`, `+979`, `+991`, `+808`), optional `allowed_country_codes`, optional per-destination and global budgets (RateLimiter). The send-test action is also private (InstanceSettings checker for the `sms` area, `ROLE_ADMIN`), CSRF-protected, POST only, rate limited per user (client IP when anonymous) and sends only to the **saved** test recipient. Residual: the policy cannot tell a legitimate number from an attacker-registered one — verify phone numbers before they receive reset codes and enable the provider's fraud controls (Twilio Geo Permissions / SMS Pumping Protection). |
| **SMS pumping through phone verification codes** (2.1.0, `auth_kit.phone_verification`; signed-in accounts, self-registration) | Every code goes through `Policy\PhoneNumberPolicy` (valid number for its numbering plan, refused types: premium rate, shared cost, UAN, voicemail by default; `allowed_countries`) and `Policy\DailySendCap` before it leaves the request. The code is sent to, and counted as, the canonical E.164 number (libphonenumber), and SmsKit is AuthKit's number canonicalizer, so trunk-prefix spellings of one handset (`+4407911123456`, `+447911123456`) share one per-number limit and one destination budget. Residual: International Revenue Share Fraud uses valid mobile ranges in high-cost countries, which the type filter does not stop, and AuthKit's per-account / per-number / per-IP limits scale with the number of accounts an attacker registers. `allowed_countries` and `daily_cap` are off by default (compatibility): while neither is in force, every code sent logs a `warning`. Set the countries you serve and a daily cost ceiling (or a `settings_provider`). |
| **Unauthorized access / misconfiguration** | The container refuses to compile the action without form CSRF (pattern P2); the InstanceSettings access checker (always registered) guards it; the controller is not autoconfigured, so `routing.controllers` never mounts it (REQ-SF-004 rule 7, integration test); the controller checks access itself, so a custom path outside the settings prefix stays protected. |
| **Password-reset hijack / enumeration through SMS** | The AuthKit adapter sends only to the number stored on the resolved account (`context->user` / `token->user`, AuthKit 1.31 contract), never to request input; nothing is sent without a code or a valid E.164 number. Guarantees: the reset **response body** does not change; with the default `delivery: deferred` the send happens after the response (`kernel.terminate`, after `fastcgi_finish_request()` on PHP-FPM / FrankenPHP), so the **response time** does not depend on the provider; any `\Throwable` of the SMS part is caught and logged without the code, so the response **status** does not change either. Residual: a few milliseconds of local work (phone lookup, translation) happen only for accounts with a phone; `delivery: sync` reintroduces the provider latency (tests / authenticated flows only); AuthKit's own `throttled` outcome and per-IP limiter are AuthKit concerns. |
| **Reset or verification code at rest in the Messenger transport** (`password_reset.delivery: messenger`, `phone_verification.delivery: messenger`) | The queued `SendSmsMessage` carries the destination and the body, so the one-time reset or phone verification code is stored in the transport (database table, Redis, AMQP queue) until a worker consumes it; with `messenger_failures: rethrow` a failed message also keeps the code in the `failure_transport` until it is removed. Recommendation: route `SendSmsMessage` to a dedicated private transport that is encrypted at rest (or wrap it with an encrypting serializer) or expires messages quickly (short TTL), give the failure transport the same treatment and purge it, or keep the default `delivery: deferred`, which never stores the code. |
| **Hanging requests (FrankenPHP worker / FPM pool)** | Every provider request has an idle timeout and a total `max_duration` (defaults 5 s / 15 s); the guard's DNS lookup has its own timeout. See the [timeout hierarchy](CONFIGURATION.md#timeout-hierarchy-req-runtime-001). |
| **Silent misdelivery** | The null provider is the default; an unknown provider name falls back to null with a warning instead of picking another provider; `isConfigured()` lets callers hide SMS features. |
| **Cross-request state leaks (FrankenPHP worker)** | Providers and the sender are stateless; the configuration memo is bound to the main request (`WeakReference`) and cleared by `kernel.reset` and `SettingsChangedEvent`. See [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md). |
| **XSS** | No Twig templates in the bundle; flash messages and labels are rendered (escaped) by the InstanceSettings / UiKit scaffold. |

## Admin action exposure

The send-test action spends money and sends to a real phone. Keep it behind the firewall (`access_control` on the
InstanceSettings prefix, which contains the default `test_action.path`) **and** the InstanceSettings checker; restrict
the section to fewer people with `nowo_instance_settings.security.area_roles.sms`. Disable it with
`nowo_sms_kit.test_action.enabled: false` on instances where nobody should trigger sends from the browser. The demo uses
InstanceSettings' `allow_unauthenticated` (debug only) and the log provider, so nothing is sent.

## Secrets and cryptography

- No cryptography of its own: secrets are encrypted at rest by InstanceSettings with DoctrineEncryptBundle and exported
  only sealed with the instance key.
- Transport security is TLS through Symfony HttpClient (HTTPS required by default). HTTP Basic credentials (Twilio,
  SMS Bridge Twilio-compatible mode) and Bearer keys (SMS Bridge native mode) are sent on each request only.
- Fixtures and the demo use obvious placeholders built at runtime (`AC` + zeros, `test-token-…`, `smscli_` + zeros) and
  numbers in the reserved fictional `+1 555 01xx` range.

## Logging

- `info` "SMS sent." — provider, masked destination, provider message id, status.
- `warning` "SMS not sent." — provider, masked destination, bundle reason, provider / transport detail (masked, single line, 120 characters).
- `warning` "Test SMS failed." — the reference shown in the flash, reason, detail.
- `warning` unknown provider name; `warning` "Password-reset code SMS not scheduled." / "Deferred SMS not sent." (exception class, masked message — never the code).
- `warning` "… checked without DNS resolution …" when `resolve_dns: false` meets `allow_private_endpoints: true`.
- `info` from the log provider — masked destination / sender, body length, generated id.
- Never logged: the body, tokens, client keys, full phone numbers, whole provider payloads. Channel: `sms`.

## Resource limits

- One provider request per message, idle timeout + total duration cap, no redirects, no retries (retry and queueing
  belong to the caller, e.g. a Messenger handler with its own retry policy).
- Body length capped at 1600 characters; provider responses capped at `http.max_response_bytes` (64 KiB); the send-test action is rate limited (5 / 15 min per user by default; use a shared cache pool in a cluster); optional per-destination and global send budgets.
- No subprocesses of its own (the guard's bounded DNS child process is part of OutboundUrlGuardBundle).

## CSRF

Applies to the send-test action (session-authenticated POST): FormKit CSRF-only form (`nowo_sms_kit_send_test`)
validated with `handleRequest()` / `isValid()`, 403 otherwise, container refuses to compile without form CSRF. The CLI
and the sender API have no session and no CSRF.

## Dependencies and updates

- Runtime dependencies: Symfony components (HttpClient, RateLimiter, Form, Validator, Security CSRF, …),
  OutboundUrlGuardBundle, FormKit, UiKit; InstanceSettingsBundle (with Doctrine and DoctrineEncrypt) when the host
  installs it (suggested since 2.0, `conflict` below 1.3). CI runs
  `composer audit --locked` on every matrix cell; Dependabot groups Composer and GitHub Actions updates.
- Security fixes are released as patch versions and noted in the changelog.
- Supported versions: 2.x ✅; 1.x security fixes (Moderate+) until 6 months after 2.0.0. Fixes rated Moderate and
  above are backported to the last 1.x minor as a 1.x patch; Low ones are fixed in 2.x only.

## Release security checklist (12.4.1)

| Item | How it is satisfied |
| --- | --- |
| SECURITY.md | This document + `.github/SECURITY.md`. |
| `.env` in `.gitignore` | Root and demo `.gitignore` exclude `.env`, `.env.local`, `.env.dev`, key files. |
| No secrets | Placeholders built at runtime in fixtures; the demo uses the log provider and a generated key. |
| Safe config / recipe | Recipe ships provider `null`, HTTPS-only endpoints, the rate-limited action and commented `%env()%` fallbacks. |
| Input / output | E.164 / sender / body validation, section constraints, masked and truncated provider errors. |
| Dependencies | `composer audit --locked` in CI. |
| No-secret logs | See [Logging](#logging). |
| Cryptography | Delegated to InstanceSettings / DoctrineEncrypt; TLS for transport. |
| Permissions / exposure | Opt-in route, InstanceSettings checker for the `sms` area, CSRF, rate limit, fail-closed compile checks. |
| Limits / DoS | Provider timeouts, response size cap, no redirects, body cap, destination policy and budgets, rate limit. |
| SSRF | Outbound URL guard on every request, HTTPS required, private endpoints opt-in. |
| AI security audit (REQ-SEC-004) | Appendix BZ: Pass (good) / Low, findings fixed — see below. |

## AI security audit (REQ-SEC-004)

| Field | Value |
| --- | --- |
| Audit | Appendix **BZ** of the monorepo `BUNDLES_SECURITY_ANALYSIS.md` |
| Date / revision | 2026-10-31, `main` `0d0b9ff` (1.0.0 candidate) |
| Method | Independent AI static review + PoCs (provider double, fake DNS) |
| Grade | **Pass (good) — Low**; no Critical / High / Medium |

Findings and their state in this release:

| Id | Finding | State |
| --- | --- | --- |
| L1 | AuthKit adapter sent synchronously (timing signal), non-`SmsSendException` throwables broke the reset | Fixed: `delivery: deferred` (default) / `messenger` / `sync`, `\Throwable` caught, wording corrected |
| L2 | No destination / cost policy | Fixed: `destinations.allowed_country_codes`, default denied premium / satellite prefixes, optional per-destination and global budgets |
| L3 | Provider response read without a size cap | Fixed: `http.max_response_bytes` (64 KiB), `Content-Length` + `on_progress` abort |
| L4 | Provider error text (or whole JSON) flashed | Fixed: bundle-written messages, detail in logs only, flash reference |
| L5 | Docs claimed metadata blocked with `resolve_dns: false` | Fixed: docs corrected, recipe keeps `resolve_dns` on, runtime warning |
| I1 / I2 | Redactor key charset, `$` anchors | Fixed: whole keys masked, CR / LF cut, `D` modifier |
| I3 / I4 / I5 / I6 / I10 | Proxies, long-running CLI memo, per-node rate-limit storage, ports, AuthKit-side outcomes | Documented (residual) |
| I7 | Caller-supplied callback URL / ids | Fixed: public https callback checked by the guard, id formats validated |
| I8 / I9 | Demo e2e `sharp`, demo port | Fixed: `sharp` 0.35.x, port bound to 127.0.0.1 |

Open residuals: ports not restricted (I6), proxy env bypasses the DNS pin (I3), rate-limit state per node without a
shared pool (I5), destination policy cannot detect attacker-registered numbers (verify phones), `delivery: sync`.

## Reporting a vulnerability

Please follow [`.github/SECURITY.md`](../.github/SECURITY.md) — do not open a public issue.
