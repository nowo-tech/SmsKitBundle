# Configuration

## Table of contents

- [Full reference](#full-reference)
- [Provider and sender fallbacks](#provider-and-sender-fallbacks)
- [http](#http)
  - [Timeout hierarchy (REQ-RUNTIME-001)](#timeout-hierarchy-req-runtime-001)
- [providers](#providers)
- [destinations](#destinations)
- [test_action](#test_action)
- [auth_kit](#auth_kit)
  - [Messenger delivery](#messenger-delivery)
- [The sms settings section](#the-sms-settings-section)
- [Translations](#translations)
- [Profiles](#profiles)
- [Container parameters and services](#container-parameters-and-services)
- [Fail-closed checks](#fail-closed-checks)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)

## Full reference

```yaml
# config/packages/nowo_sms_kit.yaml (defaults shown)
nowo_sms_kit:
    default_provider: 'null'          # provider while sms.provider is not stored: null, log, twilio, sms_bridge or a host provider (2.0: set it, or config_provider, when Instance Settings is not registered)
    sender: null                      # sender while sms.sender is not stored (E.164 or alphanumeric id)
    config_provider: null             # 1.4: service id of a SmsConfigProviderInterface (null = the sms section over this configuration, or this configuration only without Instance Settings (1.5); FallbackSmsConfigProvider = this configuration only)
    http:
        timeout: 5.0                  # idle timeout (s) of a provider request, 0.1 … 60
        max_duration: 15.0            # total duration cap (s), 0.1 … 120, >= timeout
        allow_private_endpoints: false  # loopback / RFC 1918 endpoints (self-hosted SMS Bridge); metadata refused while resolve_dns is on
        resolve_dns: true             # resolve, check and pin the endpoint address; keep it on (Docker service names resolve too)
        require_https: true           # refuse http:// endpoints
        max_response_bytes: 65536     # largest provider response read (1024 … 4194304); larger transfers are aborted
    destinations:
        allowed_country_codes: []     # calling codes a destination must start with, e.g. ['34', '1']; empty = every country
        denied_prefixes: ['870', '878', '881', '882', '883', '888', '979', '991', '808']   # always refused (replaces the defaults when set)
        rate_limit:
            per_destination: { enabled: false, limit: 10, interval: '1 hour' }   # budget per destination number
            global: { enabled: false, limit: 10, interval: '1 hour' }            # budget for the whole instance
    providers:
        log:
            enabled: true             # register the "log" provider
        twilio:
            enabled: true
            api_base_url: 'https://api.twilio.com'
            account_sid: null         # fallbacks while the section stores nothing
            auth_token: null
            messaging_service_sid: null
        sms_bridge:
            enabled: true
            base_url: null
            api_mode: twilio          # twilio (Messages API) | native (/api/v1/sms)
            account_sid: null
            auth_token: null
            device_id: null
    test_action:
        enabled: true                 # "Send a test SMS" button + POST route
        path: /admin/settings/sms/test
        rate_limit:
            limit: 5                  # test sends per user (or per client IP when anonymous) and window
            interval: '15 minutes'    # sliding window
    auth_kit:
        password_reset:
            enabled: false            # decorate AuthKit's PasswordResetNotifierInterface
            phone_property: phone     # user property with the E.164 phone
            phone_resolver: null      # service id of a PhoneNumberResolverInterface
            delivery: deferred        # deferred (after the response) | messenger | sync
            messenger_failures: log   # delivery: messenger only — log (no retry) | rethrow (Messenger retry + failure transport)
        phone_verification:           # 2.1.0 — AuthKit 2.12+ phone verification and QR sign-in SMS step-up codes
            enabled: false            # alias AuthKit's PhoneVerificationNotifierInterface to SmsPhoneVerificationNotifier
            delivery: deferred        # deferred (after the response) | messenger | sync
            web_otp_line: true        # end the SMS with "@<host> #<code>" (WebOTP / SMS Retriever)
            refused_types: [premium_rate, shared_cost, uan, voicemail]   # libphonenumber types refused
            allowed_countries: []     # ISO 3166-1 alpha-2 codes, e.g. [ES, PT]; empty = every country
            daily_cap: 0              # codes per UTC day for the instance; 0 = no cap
            daily_cap_alert_percent: 80   # DailySendCapEvent (threshold) once per day at this percent of the cap
            settings_provider: null   # service id of a PhoneNumberPolicySettingsProviderInterface (runtime countries / cap)
            cache_pool: cache.app     # PSR-6 pool of the daily counter (shared by every host)
```

Unknown keys are rejected. Security switches (`http.allow_private_endpoints`, `http.require_https`, `http.resolve_dns`, `test_action.enabled`, `auth_kit.password_reset.enabled`, `auth_kit.phone_verification.enabled`, `auth_kit.phone_verification.web_otp_line`) must be literal booleans: `%env(bool:…)%` placeholders are refused because they would read as `true` while the container is built.

## Provider and sender fallbacks

Every value of the `sms` section that is not stored falls back to this configuration — the place for environment variables:

```yaml
nowo_sms_kit:
    default_provider: '%env(SMS_PROVIDER)%'           # .env: SMS_PROVIDER=null
    sender: '%env(default::SMS_SENDER)%'
    providers:
        twilio:
            account_sid: '%env(default::TWILIO_ACCOUNT_SID)%'
            auth_token: '%env(default::TWILIO_AUTH_TOKEN)%'
            messaging_service_sid: '%env(default::TWILIO_MESSAGING_SERVICE_SID)%'
        sms_bridge:
            base_url: '%env(default::SMS_BRIDGE_BASE_URL)%'
            account_sid: '%env(default::SMS_BRIDGE_ACCOUNT_SID)%'
            auth_token: '%env(default::SMS_BRIDGE_AUTH_TOKEN)%'
            device_id: '%env(default::SMS_BRIDGE_DEVICE_ID)%'
```

These fallbacks are optional: in **DB-only mode** (1.2+) none of them is set and the `sms` section is the only
source. To move an instance there, seed them once with `nowo:instance-settings:seed-from-fallbacks --section=sms`
before removing them; see [USAGE.md](USAGE.md#db-only-mode).

Provider names are case-insensitive; `''`, `none`, `disabled`, `off` and `null` mean the null provider. An unknown name (a host provider that was removed) also falls back to the null provider and logs a warning. Never write a literal token in YAML.

## http

| Key | Default | Description |
| --- | --- | --- |
| `timeout` | `5.0` | Idle timeout in seconds of every provider request (HttpClient `timeout`). |
| `max_duration` | `15.0` | Total duration cap in seconds, connect included (HttpClient `max_duration`). Must be `>= timeout`. |
| `allow_private_endpoints` | `false` | Allow loopback / private-network endpoints, e.g. an SMS Bridge on the LAN or a Docker network. Cloud metadata **literals** (169.254.0.0/16, fe80::/10, …) and well-known metadata names stay blocked; **hostnames** are checked against metadata only while `resolve_dns` is true. |
| `resolve_dns` | `true` | Resolve the endpoint host, check every answer and pin the checked address (no DNS rebinding between the check and the request). Keep it on: Docker service names resolve through Docker's DNS (with `allow_private_endpoints: true`). With `false`, hostnames are neither resolved nor checked, so a name pointing at cloud metadata (`169.254.169.254.nip.io`, attacker DNS) is **accepted**; combined with `allow_private_endpoints: true` every send logs a warning. |
| `max_response_bytes` | `65536` | Largest provider response body read: a larger `Content-Length` or a transfer that passes the cap is aborted (`on_progress`) and the send fails. |
| `require_https` | `true` | Refuse `http://` endpoints: the Account SID / Auth Token or the client key travel in every request. |

Every request also gets `max_redirects: 0` (a redirect would be an unchecked second URL) and endpoints with user info, a query string or a fragment are refused. The guard is `nowo-tech/outbound-url-guard-bundle`'s `OutboundUrlGuard` service (its `dns_timeout` / `php_binary` apply); SmsKit passes `allow_private_endpoints` and `resolve_dns` on every call.

Other notes:

- **Proxies:** Symfony HttpClient honours `HTTPS_PROXY` / `HTTP_PROXY`; a proxy resolves the host itself, so the DNS pin does not apply. Add the provider hosts to `NO_PROXY` when an outbound proxy is set, or rely on the proxy's own egress policy.
- **Ports** are not restricted: a `bridge_base_url` such as `https://host:22` is attempted (POST, fixed path, rate limited, `sms` area only). Restrict egress at the network layer when that matters.

### Timeout hierarchy (REQ-RUNTIME-001)

| Layer | Default | Rule |
| --- | --- | --- |
| Provider request (`http.timeout` / `http.max_duration`) | 5 s idle / 15 s total | Fires first; the send fails with a transport error |
| DNS lookup of the guard (`nowo_outbound_url_guard.dns_timeout`) | 2 s | Included in the request budget |
| PHP `max_execution_time` | host | Strictly greater than `max_duration` (the demo uses 30 s) |
| Reverse proxy / Caddy write timeout | host | Strictly greater than PHP (the demo uses 40 s) |

Raise them together. Long bulk sends belong in a Messenger worker, not in a web request.

## providers

| Key | Default | Description |
| --- | --- | --- |
| `log.enabled` | `true` | Registers the `log` provider (masked metadata to the `sms` logger channel, nothing sent). Disable it in production if operators must not pick it. |
| `twilio.enabled` | `true` | Registers the `twilio` provider. |
| `twilio.api_base_url` | `https://api.twilio.com` | Twilio API base URL (a regional edge or a test double). |
| `twilio.account_sid` / `auth_token` / `messaging_service_sid` | `null` | Fallbacks of the section fields. |
| `sms_bridge.enabled` | `true` | Registers the `sms_bridge` provider. |
| `sms_bridge.base_url` / `api_mode` / `account_sid` / `auth_token` / `device_id` | `null` / `twilio` / `null` … | Fallbacks of the section fields. `api_mode` is `twilio` (Twilio-compatible Messages API, HTTP Basic with the Account SID and the client key) or `native` (`POST /api/v1/sms`, Bearer `smscli_…`). |

The null provider is always registered. Host providers: see [USAGE](USAGE.md#writing-a-provider).

## destinations

Applied by `ConfiguredSmsSender` to **every** send (application code, CLI, send-test action, AuthKit adapter), after E.164 normalisation, against SMS pumping / toll fraud and SMS bombing:

| Key | Default | Description |
| --- | --- | --- |
| `allowed_country_codes` | `[]` (every country) | Calling codes (digit strings) a destination must start with, e.g. `['34', '351']`. Set it when you know where your users are. |
| `denied_prefixes` | `870`, `878`, `881`, `882`, `883`, `888`, `979`, `991`, `808` | Prefixes always refused: Inmarsat, UPT, satellite (GMSS), international networks, premium IPRS, OCHA, ITPCS, shared cost. Setting the key replaces the list (`[]` disables it). |
| `rate_limit.per_destination` | off | `{enabled: true, limit, interval}`: messages per destination number and sliding window (key: SHA-256 of the number). |
| `rate_limit.global` | off | `{enabled: true, limit, interval}`: messages for the whole instance and window. |

Refusals raise `DestinationNotAllowedException` (a `SmsSendException`). Budgets live in `cache.app`: use a shared pool (Redis, …) when several nodes send. Also enable the provider-side controls (Twilio Geo Permissions, SMS Pumping Protection) and verify phone numbers before using them for password resets.

## test_action

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `true` | Shows **Send a test SMS** on the `sms` section page and registers the POST route of the `nowo_sms_kit` route loader. Ignored (off) without NowoInstanceSettingsBundle (1.5). Needs form CSRF; the button shows on the InstanceSettings section page (without that admin UI the route still answers, protected, and redirects to `/`). |
| `path` | `/admin/settings/sms/test` | Route path. Keep it under the InstanceSettings prefix so the same firewall rule covers it. |
| `rate_limit.limit` | `5` | Messages per window and per user (hash of the user identifier; client IP hash when anonymous). |
| `rate_limit.interval` | `15 minutes` | Sliding window, any relative time `strtotime()` understands. State lives in `cache.app`: per node with the filesystem default, so use a shared pool in a cluster (N nodes otherwise allow N × limit). |

## auth_kit

| Key | Default | Description |
| --- | --- | --- |
| `password_reset.enabled` | `false` | Decorates `Nowo\AuthKitBundle\PasswordReset\PasswordResetNotifierInterface` with `SmsPasswordResetNotifier`: the decorated notifier (your e-mail notifier) runs first, then the reset code (delivery modes `code` / `both`) is sent to the account phone. Requires `nowo-tech/auth-kit-bundle`. |
| `password_reset.phone_property` | `phone` | Property read through `get<Property>()`, `<property>()` or the public property of the AuthKit user. |
| `password_reset.phone_resolver` | `null` | Service id of a `PhoneNumberResolverInterface` when the number lives elsewhere. |
| `password_reset.delivery` | `deferred` | `deferred`: the code SMS is sent after the unit of work (`kernel.terminate`, the end of each handled Messenger message — `WorkerMessageHandledEvent` — or `console.terminate`; a failed Messenger message discards its SMS and the retry queues it again), so the reset response time does not depend on the provider. `messenger`: a `SendSmsMessage` is dispatched (needs `symfony/messenger`; route it to an async transport). `sync`: sent inside the request (timing signal; tests / authenticated flows only). |
| `password_reset.messenger_failures` | `log` | `delivery: messenger` only. `log`: failures are logged and swallowed. `rethrow`: failures propagate so the Messenger retry strategy and failure transport apply. See [Messenger delivery](#messenger-delivery). |
| `phone_verification.enabled` | `false` | 2.1.0: aliases AuthKit's `Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationNotifierInterface` (AuthKit 2.12+) to `SmsPhoneVerificationNotifier`: AuthKit's phone verification codes and QR sign-in SMS step-up codes go out by SMS. Requires `nowo-tech/auth-kit-bundle:^2.12` and `giggsey/libphonenumber-for-php-lite`. |
| `phone_verification.delivery` | `deferred` | Same modes as `password_reset.delivery`. The number policy and the daily cap always run inside the request (a refusal is reported to AuthKit at once); only the provider call is deferred. With `messenger` the Messenger handler is shared with the password-reset adapter (its `messenger_failures` applies). |
| `phone_verification.web_otp_line` | `true` | Appends the origin-bound line `@<host> #<code>` (WebOTP / SMS Retriever) when AuthKit gives the host, so browsers can offer the code (`autocomplete="one-time-code"`). |
| `phone_verification.refused_types` | `[premium_rate, shared_cost, uan, voicemail]` | Number types refused (libphonenumber): `premium_rate`, `shared_cost`, `uan`, `voicemail`, `toll_free`, `pager`, `personal_number`, `voip`, `fixed_line`. Invalid numbers of their numbering plan (short codes, unassigned ranges) are always refused. |
| `phone_verification.allowed_countries` | `[]` | ISO 3166-1 alpha-2 codes a number must belong to; empty = every country. `settings_provider` may override it per send. Recommended: only the countries you serve (SMS pumping uses valid mobile numbers in high-cost countries). While neither this list nor `daily_cap` is in force, every code sent logs a `warning`. |
| `phone_verification.daily_cap` | `0` | Codes sent per UTC day for the whole instance (0 = no cap). Over the cap, codes are refused until the next UTC day. `settings_provider` may override it per send. Recommended: a cost ceiling above your normal daily volume. |
| `phone_verification.daily_cap_alert_percent` | `80` | A `Nowo\SmsKitBundle\Event\DailySendCapEvent` (`kind: threshold`) is dispatched once per UTC day when the sends reach this percent of the cap, and one (`kind: reached`) when the cap is reached. |
| `phone_verification.settings_provider` | `null` | Service id of a `Policy\PhoneNumberPolicySettingsProviderInterface` returning `PhoneNumberPolicySettings` (allowed countries, daily cap; a null field keeps the configuration), read on every send — e.g. an instance setting. |
| `phone_verification.cache_pool` | `cache.app` | PSR-6 pool of the daily counter. With `symfony/lock` (a `lock.factory` service) the counter is exact under concurrency; without it, best effort. Use a shared pool and lock store on several hosts. |

### Messenger delivery

With `password_reset.delivery: messenger`, `MessengerSmsDelivery` dispatches a `SendSmsMessage` (destination + body,
which carries the one-time code) on `messenger.default_bus`, and `SendSmsMessageHandler` sends it in the worker. Route
the message to a private, short-lived async transport:

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            sms: '%env(MESSENGER_TRANSPORT_DSN)%'
        routing:
            Nowo\SmsKitBundle\Delivery\SendSmsMessage: sms
```

- **Dispatch failures** (transport down) are logged on the `sms` channel and never change the reset response, whatever
  `messenger_failures` says.
- **Retry policy, `messenger_failures: log` (default).** The handler sends through `SafeSender`, which logs and
  swallows every failure (provider error, refused destination, settings store). The message is acknowledged:
  Messenger **never retries it** and the **failure transport is not used**. This is deliberate. A reset code is short
  lived, and a retry minutes later delivers a stale code. The user asks for a new code instead.
- **Retry policy, `messenger_failures: rethrow` (opt-in).** The handler sends through `SmsSenderInterface` directly.
  - A provider or transport failure is thrown again as `SmsSendException` with a redacted message (the original
    exception is not chained). The transport's `retry_strategy` (`max_retries`, `delay`, `multiplier`) applies, and once
    the retries are exhausted the message goes to the `failure_transport` if one is configured.
  - A refused destination (country / prefix policy, exhausted send budget) or an invalid number is thrown as
    `UnrecoverableMessageHandlingException`. It is not retried and goes straight to the failure transport.
  - An unconfigured provider is skipped silently, the same as in `log` mode.

  Keep `max_retries` and `delay` small. Retries consume the send budgets of
  [destinations](#destinations).
- **Failure transport.** It is only used with `rethrow`. A failed `SendSmsMessage` stores the destination and the
  one-time code in clear, so prefer no failure transport for this message, or a private one that you purge quickly. Do
  not replay old reset codes with `messenger:failed:retry`.
- **Idempotency.** The message has no idempotency key, and the providers are not idempotent. A redelivery sends a
  second SMS. This happens when a worker crashes after the provider accepted the message but before the ack, or when a
  `rethrow` retry follows a timeout that the provider actually delivered. The user then gets the same code twice: this
  is harmless for a reset code, but it counts against the budgets. Hosts that dispatch their own `SendSmsMessage` for
  other texts need their own deduplication, for example a `DeduplicateStamp` with `symfony/lock` on Symfony 7.3+.

## The sms settings section

Contributed to InstanceSettingsBundle (section name `sms`, translation domain `NowoSmsKitBundle`):

| Field | Type | Fallback | Validation |
| --- | --- | --- | --- |
| `provider` | choice (registered providers) | `default_provider` | one of the registered names |
| `sender` | string | `sender` | E.164 or alphanumeric sender id (1–11 letters, digits, spaces) |
| `test_recipient` | string | — | E.164 |
| `twilio_account_sid` | string | `providers.twilio.account_sid` | `AC` + 32 hex |
| `twilio_auth_token` | **secret** | `providers.twilio.auth_token` | — |
| `twilio_messaging_service_sid` | string | `providers.twilio.messaging_service_sid` | `MG` + 32 hex |
| `bridge_base_url` | url | `providers.sms_bridge.base_url` | absolute http(s) URL |
| `bridge_api_mode` | choice `twilio` / `native` | `providers.sms_bridge.api_mode` | — |
| `bridge_account_sid` | string | `providers.sms_bridge.account_sid` | `AC` + 32 hex |
| `bridge_auth_token` | **secret** | `providers.sms_bridge.auth_token` | — |
| `bridge_device_id` | string | `providers.sms_bridge.device_id` | 1–64 letters, digits, dashes |

Since 1.3 the Twilio rows are shown only for provider `twilio` and the `bridge_*` rows only for `sms_bridge`
(InstanceSettings `visible_when`; host registers the UiKit `visible-when` peer). A save validates and writes only the
rows of the submitted provider; the other providers' values are kept. A provider not registered keeps its rows visible.

Restrict who may edit it with `nowo_instance_settings.security.area_roles.sms: [ROLE_SUPER_ADMIN]` (the send-test action checks the same area). Exports include the plain fields; tokens travel only sealed with the instance key.

## Translations

Domain `NowoSmsKitBundle`, catalogues `en`, `es`, `fr`, `de`, `it`, `pt`, `nl` under `src/Resources/translations/`. Override any key in `translations/NowoSmsKitBundle.<locale>.yaml`:

```yaml
settings:
    sms:
        send_test: 'Send me a test message'
auth_kit:
    password_reset:
        sms_body: 'Acme code: %code%'
    phone_verification:
        sms_body: 'Acme verification code: %code% (valid %minutes% min).'          # %code%, %minutes%
        step_up_sms_body: 'Acme: approve the sign-in with %code%.'                 # QR sign-in step-up
```

## Profiles

Not applicable (REQ-CFG-001): there is one SMS configuration per instance; the runtime choice lives in the `sms` section.

## Container parameters and services

| Id | Description |
| --- | --- |
| `Nowo\SmsKitBundle\Sender\SmsSenderInterface` (public alias) | the sender |
| `Nowo\SmsKitBundle\Provider\SmsProviderRegistry` | registered providers |
| `Nowo\SmsKitBundle\Settings\SmsConfigResolver` | effective configuration (memo, `kernel.reset`) |
| `Nowo\SmsKitBundle\Settings\SmsConfigStatus` (public, 1.2) | required fields missing for the active provider (health / status pages) |
| `nowo_sms_kit.send_test.rate_limiter` | rate limiter factory of the send-test action |
| `nowo_sms_kit.test_action.enabled`, `nowo_sms_kit.test_action.path` | parameters |
| `Nowo\SmsKitBundle\AuthKit\SmsPhoneVerificationNotifier` (2.1.0, `phone_verification.enabled`) | AuthKit's `PhoneVerificationNotifierInterface` (public alias) |
| `Nowo\SmsKitBundle\AuthKit\LibPhoneNumberCanonicalizer` (2.1.0, `phone_verification.enabled`) | AuthKit's `PhoneNumberCanonicalizerInterface` (public alias): canonical E.164 numbers for AuthKit's limits and code binding |
| `Nowo\SmsKitBundle\Policy\PhoneNumberPolicy`, `Nowo\SmsKitBundle\Policy\DailySendCap` (public, 2.1.0) | number policy and daily cap (call them before your own code sends) |
| `libphonenumber\PhoneNumberUtil` (2.1.0) | the libphonenumber utility as a container service (read-only metadata, built once) |

Log records use the `sms` Monolog channel when MonologBundle is installed.

## Fail-closed checks

The container refuses to compile when:

- `test_action.enabled` is true and form CSRF is unavailable or disabled (`framework.csrf_protection`, `framework.form.csrf_protection`);
- `auth_kit.password_reset.enabled` is true without `nowo-tech/auth-kit-bundle`, or `delivery: messenger` without `symfony/messenger`;
- `auth_kit.phone_verification.enabled` is true without `nowo-tech/auth-kit-bundle` 2.12+ or without libphonenumber (`giggsey/libphonenumber-for-php-lite`), or `delivery: messenger` without `symfony/messenger`;
- a security switch is an environment placeholder;
- 2.0: NowoInstanceSettingsBundle is not registered and neither `config_provider` nor `default_provider` is set (no provider source: SMS, AuthKit reset codes included, would be dropped silently). Set one of them (`default_provider: 'null'` keeps SMS disabled on purpose) or install `nowo-tech/instance-settings-bundle`;
- two providers share a name, or a provider name is not lower snake case (at first use).

## Runtime settings (REQ-RUNTIME-004)

Two groups of keys exist. The provider choice, the sender and the provider credentials are DB-capable and already have their port: `config_provider` (`Settings\SmsConfigProviderInterface`, read on every send). Its default implementation reads the `sms` Instance Settings section (see [The sms settings section](#the-sms-settings-section)) over the bundle configuration; `FallbackSmsConfigProvider` reads the configuration only; a host can point `config_provider` at its own store (secret manager, per-tenant table). The configuration values of that group (`default_provider`, `sender`, `providers.twilio.*`, `providers.sms_bridge.*`) are only fallbacks used while the provider stores nothing. Everything else is env-only: resource limits, outbound API settings and security controls are fixed at container build.

| Key | Class | DB-capable | Why env-only / how it is served |
| --- | --- | --- | --- |
| `default_provider`, `sender` | business value | yes, via `config_provider` | Fallback of the `sms.provider` / `sms.sender` settings. |
| `providers.twilio.account_sid`, `messaging_service_sid` | credential id | yes, via `config_provider` | Fallback of the `sms.twilio_*` settings. |
| `providers.twilio.auth_token` | secret | yes, via `config_provider` | Stored sealed (secret field) in the `sms` section; the configuration value is the fallback. |
| `providers.sms_bridge.base_url`, `api_mode`, `account_sid`, `device_id` | credential / endpoint | yes, via `config_provider` | Fallback of the `sms.bridge_*` settings. The endpoint passes the outbound URL guard (`http.*`) on every call. |
| `providers.sms_bridge.auth_token` | secret | yes, via `config_provider` | Stored sealed in the `sms` section. |
| `config_provider` | compile-time wiring | no | Service id fixed at container build. |
| `providers.log.enabled`, `providers.twilio.enabled`, `providers.sms_bridge.enabled` | compile-time wiring | no | Decides which provider services exist. |
| `providers.twilio.api_base_url` | outbound API | no | Base URL of the Twilio API; not a setting (it stays in the configuration). |
| `http.timeout`, `http.max_duration`, `http.max_response_bytes` | resource limit | no | Timeouts and response cap of provider calls; a stored value could stall every send. |
| `http.allow_private_endpoints`, `http.resolve_dns`, `http.require_https` | security control | no | Outbound URL policy (SSRF, DNS rebinding, credentials in clear). |
| `destinations.allowed_country_codes`, `destinations.denied_prefixes` | security control | no | SMS pumping / toll-fraud policy. |
| `destinations.rate_limit.per_destination`, `destinations.rate_limit.global` (`limit`, `interval`) | rate limit | no | Send budgets. |
| `test_action.enabled`, `test_action.path`, `test_action.rate_limit.*` | security control / rate limit | no | Route existence, firewall prefix and test-send throttle. |
| `auth_kit.password_reset.*` (`enabled`, `phone_property`, `phone_resolver`, `delivery`, `messenger_failures`) | compile-time wiring | no | Decides which services decorate AuthKit and how the code SMS is delivered. |
| `auth_kit.phone_verification.enabled`, `delivery`, `web_otp_line`, `settings_provider`, `cache_pool` | compile-time wiring | no | Decides which services implement AuthKit's port and where the counter lives. |
| `auth_kit.phone_verification.refused_types`, `daily_cap_alert_percent` | security control | no | SMS pumping / toll-fraud policy. |
| `auth_kit.phone_verification.allowed_countries`, `daily_cap` | security control | yes, via `settings_provider` | Read per send from the host's `PhoneNumberPolicySettingsProviderInterface`; the configuration is the fallback. |
