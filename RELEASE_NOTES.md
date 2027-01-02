# Release Notes

This file summarizes user-visible changes for each SDK release. It is maintained alongside the GitHub Releases page and is not a raw Git history export.

## v2.4.0 (2027-01-02) — dedicated ticket secret for OpenAPI 1.5.0

- This is a pre-integration exception to v1 compatibility for tickets. The base path stays `/api/open/v1`. Ticket creation, queries and reply callbacks require `api_secret_ticket`, including tickets about payouts. Collection signatures are no longer accepted for tickets.
- Use the existing merchant number and API Key with a ticket secret initialized separately for each environment. Payment integrations need no additional secret. Go callers using unkeyed `Config` literals must switch to named fields.
- The five SDKs now verify 16 shared signing vectors, including ticket creation, query and reply. Ticket clients need SDK 2.4.0 or later.
- The error code appendices include OpenAPI 1.4.0 codes `210004`, `210005`, `300417` and `300418`.
- Go module installation uses `go get github.com/bebebus/SDK/go/v2@v2.4.0`. Java is distributed as source.

## v2.3.1 (2026-11-27) — signing parity fix, OpenAPI review contract alignment & runnable examples

- **PHP SDK signing & wire-encoding fix (`U+2028` / `U+2029`)**:
  - Added `JSON_UNESCAPED_LINE_TERMINATORS` in `php/src/Signer.php` and `php/src/Client.php` so payloads containing Unicode line/paragraph separators (`U+2028` / `U+2029`) produce identical JSON bytes and HMAC-SHA256 signatures to Node.js, Python, Go, Java, and the server (`100104` fix).
  - Expanded shared `test-vectors.json` from 11 to 13 vectors (adding `empty_string_and_nested_null` and `unicode_line_terminators`) and verified all 13 vectors byte-for-byte across all five SDKs and server `openApiSign.js`.
- **Error-code appendices synced across all five languages (`appendix/error-codes.*`, 31 codes)**:
  - Added `100107` (system under maintenance: HTTP 200 envelope with `Retry-After` header; notes that `payout/proof/query` also pauses during `write_only` maintenance because it queries upstream channels).
  - Added non-retryable `300415` (`PAY_UPSTREAM_REJECTED`: upstream channel rejected collection order creation, order already marked `failed` and `out_order_no` occupied — use a new `out_order_no`) and `300416` (`PAYOUT_RECEIPT_NOT_SUPPORTED`: receipt not supported in test environment or current channel).
  - Updated `300410` retryability to `depends` (retry only while the payout order is still `pending`, never once `failed`), scrubbed internal architecture jargon from `300304`, updated `100103` replay window from `300s` to `600s` (`2×300s`), and removed obsolete `200002` / `210002` (unified under `100000`).
- **Optional response-language header (`Config.lang` → `X-Lang`) across all five SDKs**:
  - Added optional `lang` configuration (`lang` in Node.js/Python, `$lang` in PHP, `Lang` in Go, `.lang(...)` in Java) that trims whitespace, rejects CR/LF header injection, and attaches `X-Lang: <lang>` on outgoing HTTP requests (never added to the signed JSON body).
- **Issue-ticket idempotency (`out_ticket_no`)**:
  - Added optional `out_ticket_no` parameter to `Client.issue_ticket_create(...)` in Python (and documented it across Node.js, PHP, Go, and Java map/array callers) to prevent duplicate tickets on timeout retries.
- **Contract, signing & security documentation alignment (`INTERFACES(.en).md`, `SIGNING(.en).md`, `README(.en).md`, `SECURITY*.md`)**:
  - Annotated all amount/fee/freeze/balance fields as `int64` with per-currency decimal step rules (`VND`/`IDR`/`KRW`/`JPY`/`MMK` integer major units, `PHP`/`CNY`/etc. up to 2 decimals, `USDT`/default up to 4 decimals) and unified UTC ISO 8601 (`YYYY-MM-DDTHH:mm:ss.sssZ`) timestamps.
  - Documented incremental fields: `pay-methods/query` (`biz_types`, `amount_limits`), `payout/receipt/query` (`receipt_path`, `receipt_token` for reverse-proxy deployments), all four callbacks (`event_id`, `notify_timestamp`, 10-attempt retry window ~15h48m, `User-Agent: openapi-merchant-notify`, guaranteed non-null `actual_amount`/`fee_amount`/`net_amount` on collection success callbacks), ticket callbacks/queries (`reply_id`, `out_ticket_no`, `WO`/`TWO` vs `W`/`TW` prefix overlap warning), payout precheck (`User-Agent: openapi-payout-precheck`, transport-error-only `requestSign` with Go `errors.As` assertion), and minimum runtime versions per SDK.
  - Updated PHP/Go `U+2028`/`U+2029` caveats in `SIGNING(.en).md`, migrated OpenSSF Scorecard links to `bebebus/payment-openapi-sdk`, and updated `/merchant/pay/test/complete` & `/merchant/payout/test/complete` response shapes.
- **Runnable examples & READMEs (all five languages)**:
  - Updated PHP demo amounts across READMEs and runnable examples (`pay_create.*`, `go/examples/dev_smoke/main.go`) to `100000` (10 PHP minimum), and aligned all five `callback_verify` examples with `event_id`, `notify_timestamp`, UTC ISO `.000Z` timestamps, `refund_no` branching, and direct `actual_amount` crediting.
- **No runtime/API breaking changes**: all existing method signatures remain backward-compatible (Python `issue_ticket_create` adds optional `out_ticket_no=None`).
- Version bumped to `2.3.1` across all five SDKs (`package.json`/`package-lock.json`, `pyproject.toml`, `Client::VERSION`/`Version`/`VERSION` constants, `java/pom.xml`, and source-run version fallbacks). Go: `go get github.com/bebebus/SDK/go/v2@v2.3.1` (tag `go/v2.3.1`).

## v2.3.0 (2026-11-21) — issue tickets, non-2xx business errors & security/protocol hardening

- **New issue-ticket endpoints & callback verifier (all five languages)**:
  - `POST /merchant/issue-ticket/create` (`issueTicketCreate` / `issue_ticket_create` / `IssueTicketCreate`)
  - `POST /merchant/issue-ticket/query` (`issueTicketQuery` / `issue_ticket_query` / `IssueTicketQuery`)
  - Ticket-reply callback verification (`verifyIssueTicketCallback` / `verify_issue_ticket_callback` / `VerifyIssueTicketCallback`)
  - All ticket operations and callbacks are signed with `api_secret_pay` (even when the referenced order is a payout order).
- **Non-2xx business error envelopes parsed as business errors (all five languages)**:
  - When the server returns a non-2xx HTTP status with a valid business JSON envelope and non-zero integer `code` (such as HTTP `503` + `300304` retryable create failure or HTTP `500` + `300302`), all five SDKs now raise/return `ApiError` / `ApiException` / `*APIError` with the HTTP status code preserved.
  - Non-2xx responses with `code === 0` or invalid envelopes remain fail-closed as transport errors (`TransportError` / `TransportException`).
- **Payout precheck timeout recovery (`requestSign` on transport errors, all five languages)**:
  - Transport failures now attach the exact `sign` sent on the wire (`err.requestSign` in Node.js, `err.request_sign` in Python, `$e->requestSign` / `$client->lastRequestSign()` in PHP, `te.RequestSign` in Go, `e.requestSign()` in Java) so payout precheck can still verify orders that timed out after server acceptance.
- **Security & cross-language parity fixes**:
  - **Java**: removed the `SANDBOX` early-return bypass of HTTPS validation, switched host validation to `java.net.URI` (blocking `file://` and userinfo-spoofed URLs like `http://localhost:80@evil.example.com`), rejected blank secrets in `requireSecretPay/Payout`, converted overflowing response codes (e.g. `1e20`) into `TransportException` instead of leaking `ArithmeticException`, normalized integer `BigDecimal` values (`1.0` → `"1"`) while rejecting non-integer decimals during signing.
  - **Go**: changed envelope `Code` decoding to `*int` (rejecting `{}` / `{"code":null}` instead of treating them as success `Code == 0`), returned errors instead of panicking in `Client.call()` for missing secrets or invalid signing values, enforced integer validation on nested `json.Number`.
  - **Python**: added `Client.verify_pay_callback` and `Client.verify_payout_callback`, removed obsolete `biz_type`/`currency` parameters from `pay_methods_query`, rejected boolean `code` values (`False == 0`), recursively rejected nested floats in signing.
  - **Node.js**: fixed `payoutReceiptQuery` `inline: '0'`/`'false'` normalization (no longer coerced to `1`), classified malformed envelopes (`{}`/`[]`/`code: null`) as `TransportError`, attached `res.on('error')` handling, rejected whitespace-only secrets.
  - **PHP**: made `Config` secrets optional for single-side integrations while rejecting empty/blank `merchantNo`/`apiKey`, added `requireSecretPay()`/`requireSecretPayout()`, added `$httpStatus` to `ApiException` and `$requestSign` to `TransportException`.
  - **Uniform callback `sign` pre-check**: all five SDKs now pre-validate callback `sign` as strictly 64 lowercase hexadecimal characters (`[0-9a-f]{64}`) before constant-time comparison.
- **Appendices & documentation**:
  - Synced all five `appendix/error-codes.*` files to the server's 30 error codes (adding `100108`, `300302`, `300308`, `300309`).
  - Updated `INTERFACES.md`/`INTERFACES.en.md`, `SIGNING.md`/`SIGNING.en.md`, and all READMEs to 15 signed endpoints, per-currency amount limits, updated response/callback fields, and `bebebus/payment-openapi-sdk` repository links.
- Version bumped to `2.3.0` across all five SDKs (`package.json`/`package-lock.json`, `pyproject.toml`, `Client::VERSION`/`Version`/`VERSION` constants, `java/pom.xml`, and source-run version fallbacks). Go: `go get github.com/bebebus/SDK/go/v2@v2.3.0` (tag `go/v2.3.0`).

## v2.2.0 (2026-11-09) — payout precheck

Merchant payout precheck helper in all five languages. During review the platform POSTs JSON to a merchant-owned public HTTPS URL. This is not a platform endpoint and not the final callback. The helper does not send HTTP. It compares the body with the account number, merchant payout number, and create-request `sign` saved from `payout/create`, and returns the exact ASCII text `approve` or `reject`.

The posted object must contain exactly four non-empty strings: `out_payout_no`, `payout_no`, `account_no`, and `original_sign`. `payout_no` must be present and non-empty and is not compared with the create request. `original_sign` is compared with the saved create `sign` as equal-length UTF-8 bytes, using a constant-time compare. Any other input returns `reject` and does not throw. The merchant writes that string as the entire HTTP 200 body, with no space, newline, BOM, or JSON. `approve` only passes this check and does not skip the existing review.

The create request `sign` is now available on the call result, because the SDK generates it: Node.js `result.sign`, Python `result.sign`, PHP `lastRequestSign()` (read immediately after the synchronous call), Go `Response.Sign`, and Java `ApiResponse.requestSign()`.

Names: `decidePayoutPrecheck` (Node.js), `decide_payout_precheck` (Python), `PayoutPrecheck::decide` (PHP), `DecidePayoutPrecheck` (Go), `PayoutPrecheck.decide` (Java).

Non-breaking for existing callers: no signature-algorithm change (`test-vectors.json` untouched) and no existing method signature changed. Python successful `data` is still dict-equal to the server object; `.sign` is an attribute. Same-account payout review is a platform rule and adds no SDK method.

## v2.1.0 (2026-09-29) — countries/query

New endpoint (all five languages): `POST /merchant/countries/query` — available countries/currencies, signed with `api_secret_pay`, request carries common fields only, response is `data.countries[]` of `{country, name, name_i18n{zh-CN,en-US}, currencies[]}`. Exposed as `countriesQuery` (Node.js/PHP/Java), `countries_query()` (Python) and `CountriesQuery` (Go), mirroring `payMethodsQuery`.

`pay-methods/query` response documented with two additional per-method fields: `name_i18n` (`{zh-CN, en-US}` display names) and `logo_svg` (inline SVG string, nullable). No SDK code change is required to read them — every language passes `data` through untyped.

Non-breaking: no signature-algorithm change (`test-vectors.json` untouched), no existing method signature changed. Upgrade impact: none for existing callers.

- Version bumped to `2.1.0` across all five SDKs (`package.json`/`package-lock.json`, `pyproject.toml`, `Client::VERSION`/`Version`/`VERSION` constants, `java/pom.xml`, and the source-run version fallbacks). Go: `go get github.com/bebebus/SDK/go/v2@v2.1.0` (tag `go/v2.1.0`).

## v2.0.0 (2026-08-18) — OpenAPI v2 fully withdrawn

Server contract (decided 2026-08-18): OpenAPI v2 has been physically removed from the server — the entire `/api/open/v2` base now returns 404 for every route, not only `payout/*`. There is no v2 base left to fall back from, so this release removes the now-dead v2 request-binding machinery from all five SDKs and returns every default/preset base URL to `/api/open/v1`. Only 11 of the 14 shared signing vectors (`test-vectors.json`) survive — the 3 `v2_binding_*` vectors are removed; the remaining 11 v1 vectors are byte-for-byte unchanged.

**Breaking changes (all five languages)**:
- **Request binding removed.** The `METHOD\npath\n` v2 signing prefix and its supporting API are gone:
  - Node.js: `buildSignBase(payload, secret)` / `sign(payload, secret)` no longer accept a trailing `binding` argument; the exported `SignBinding` TypeScript type is removed.
  - Python: `build_sign_base(payload, secret)` / `sign(payload, secret)` no longer accept a `binding` argument.
  - PHP: `Signer::buildSignBase()` / `Signer::sign()` no longer accept a `$binding` argument; the public `Signer::bindingPrefix()` method is removed.
  - Go: `BuildSignBaseWithBinding` / `SignWithBinding` and the exported `SignBinding` struct are removed; use the 2-argument `BuildSignBase(payload, secret)` / `Sign(payload, secret)` (now body-only, matching pre-1.2.0 behavior).
  - Java: `SignBinding.java` (public class) is deleted; the 3-argument `Signer.buildSignBase(...)` / `Signer.sign(...)` overloads are removed — use the 2-argument versions.
- **Payout v1<->v2 auto-fallback removed.** Since v2 no longer exists at all, the automatic base-URL rewrite (`/api/open/v2` → `/api/open/v1`) that payout methods performed under a v2 baseUrl has been deleted along with its helpers (`requestBinding`/`isPayoutPath`/`resolveRequestBase` and language equivalents). All requests now go straight to whatever `baseUrl` is configured — which must be a v1 base.
- **SANDBOX preset changed.** `Environment.SANDBOX` (and the `PRODUCTION`-without-`baseUrl` error hint) now points at `http://127.0.0.1:3090/api/open/v1` in every language, not `/api/open/v2`.
- **Breaking (Python only)**: `pay_create` drops the `channel_code` keyword argument (it never existed in the v1 server contract); `pay_method` is now required and a missing `pay_method` raises `TypeError`, mirroring the existing `payout_create` v1 contract. Callers passing `channel_code=` will get a `TypeError: Client.pay_create() got an unexpected keyword argument 'channel_code'` and must switch to `pay_method`.
- **Breaking (Go only)**: the module path is now `github.com/bebebus/SDK/go/v2` (Go semantic import versioning — a v2+ module must carry a `/vN` path suffix, or the version cannot be resolved by `go get`/`go list` at all). Update `go get github.com/bebebus/SDK/go/v2@v2.0.0` and `import "github.com/bebebus/SDK/go/v2"`; the release tag itself stays `go/v2.0.0` (no repeated `/v2` segment, per Go's tag-mapping rule for subdirectory modules). The 1.x module path (`github.com/bebebus/SDK/go`, no `/v2`) and its tags remain resolvable for callers pinned to 1.x.
- **Docs (SIGNING/INTERFACES/README, zh/en)**: the v2 request-binding section, the "payout exception" callout, and every `channel_code` / `pay_methods` + `channel_codes` mention describing v2-only response shapes are removed. `pay/create` and `pay-methods/query` are documented as v1-only: `pay_method` required, `data.methods[]` response. The same cleanup was applied to source docblocks (`groupsQuery`/`GroupsQuery` in all five languages previously pointed callers at a `channel_codes` field that no longer exists anywhere in v1).
- Version bumped to `2.0.0` across all five SDKs (`package.json`, `pyproject.toml`, `Client::VERSION`/`Version`/`VERSION` constants, and the corresponding source-run version fallbacks).

Non-breaking: callback verification, all other request/response fields, error codes, and the underlying canonical-body signing algorithm (filter/sort/stringify/HMAC) are unchanged — only the v2 binding prefix that used to be prepended to it is gone.

## v1.3.0 (2026-08-15) — Payout fully withdrawn from v2

- Appendix config files you can view or download for all five languages: client config templates and country/currency catalogs under `<language>/appendix/` (Node.js/PHP/Python/Go/Java). Download URLs are listed in the root README and on the public docs site.

- Server contract (decided 2026-08-15): payout endpoints are registered only on the v1 base. On the v2 base every `payout/*` route — `payout/create`, `payout/query`, `payout/test/complete`, `payout/banks/query`, `payout/proof/query`, `payout/receipt/query`, and the receipt file — returns 404 (server v2 version 2.2.0).
- All five SDKs: when the configured baseUrl is a v2 base, payout methods automatically fall back to the corresponding v1 base (`/api/open/v2` → `/api/open/v1`) and sign body-only (no v2 METHOD+path binding prefix). Collection (pay) behavior on v2 is unchanged.
- **Breaking (Python)**: `payout_create` no longer accepts the `channel_code` parameter (removed from the signature and the request body); `pay_method` is now required and a missing `pay_method` raises `TypeError`. Callers passing `channel_code` will get a `TypeError` and must switch to `pay_method`.
- Docs (INTERFACES/SIGNING/README, zh/en): payout contract restored to v1 semantics — `pay_method` required, `channel_code`/`group_code` not accepted; the `channel_codes` dictionary from `pay-methods/query` lists collection groups only.
- Signing vectors are unchanged; payout vectors were already pure v1.

## v1.2.1 — Shared v2 signing vectors and release hygiene

- `test-vectors.json` now carries three v2 binding vectors (minimal anchor with lowercase-method normalization, real collection payload, nested `extra`), cross-verified byte-for-byte against the server implementation; all five language test harnesses consume the `binding` field.
- SIGNING.md (zh/en): explicit uppercase-method normalization rule; the shared vector file is again the single source of truth including v2.
- PUBLISHING.md: releases must be tagged on `main` (postmortem of the orphaned v1.2.0 tags after a squash merge).
- Source-run version fallbacks in Node.js/Python aligned; README Go install example points at the current tag.
- No API endpoints, request parameters, signing algorithms, or business processing behavior changed. Installed 1.2.0 packages sign identically; this release aligns repository assets and metadata.

## v1.2.0 — OpenAPI v2 group-code ordering

- Default sandbox Base URL is now `http://127.0.0.1:3090/api/open/v2`.
- Collection and payout create accept `channel_code` (recommended on v2) or `pay_method`. Existing `pay_method` callers stay valid.
- `payMethodsQuery` on v2 returns two arrays: `pay_methods` (payment method + description) and `channel_codes` (group code + description). Obtain `channel_code` from the operations team.
- v2 signing prepends `POST\n` + canonical path + `\n` to the existing canonical body (OpenAPI 2.1.0). v1 and callbacks stay body-only.
- `groupsQuery` remains as a compatibility alias of `/merchant/groups/query`; new integrations should read `channel_codes` from `payMethodsQuery`.
- Examples and interface docs use v2 + `channel_code`.
- Upgrade impact: callers that relied on the sandbox path `/api/open/v1` should either keep passing an explicit v1 `baseUrl`, or move to v2. v1 `payMethodsQuery` still returns `data.methods`.

## v1.1.2 — Documentation and interface declaration updates

- Reworked Chinese and English OpenAPI documentation from a merchant developer perspective.
- Clarified the documented behavior and usage of order, payout, refund, callback, payment-method, bank-code, and proof fields.
- Synchronized README files, interface contracts, signing guidance, examples, and type comments across Node.js, Python, PHP, Go, and Java.
- No API endpoints, request parameters, signing algorithms, or business processing behavior changed.
- Upgrade impact: documentation and type-description update; existing valid SDK calls remain compatible.

## v1.1.1 — Type declarations and defense-in-depth hardening

- Added complete TypeScript declarations for the Node.js SDK.
- Added five-language GitHub Actions test-vector CI.
- Hardened Go nonce generation, Node.js callback signature validation, and Python per-operation secret handling.
- Unified SDK version and User-Agent sources and added missing interface error codes.
- Upgrade impact: backward compatible; the 11 standard signing vectors are unchanged byte-for-byte.

## v1.1.0 — Fail-closed callback verification hardening

- Rejects empty or invalid callback secrets and malformed signatures before HMAC verification.
- Makes callback verification fail closed for malformed input instead of allowing exceptions or empty-key verification paths.
- Correctly signs concrete Go containers such as `map[string]string`, `[]string`, and structs.
- Rejects unsafe numeric inputs and enforces HTTPS/transport hardening where applicable.
- Adds PHP raw callback verification that preserves large integer values.
- Upgrade impact: valid integer payloads and non-empty secrets remain compatible; previously tolerated invalid inputs now fail explicitly.

## v1.0.0 — Initial public release

- Published the PHP, Python, Java, Go, and Node.js SDKs for Merchant Payment OpenAPI.
- Covers collection, payout, callback verification, dual environments, and all 11 signed business endpoints.
- Provides byte-for-byte cross-language HMAC-SHA256 signing vectors and zero runtime third-party dependencies.

## Vulnerability disclosure note

No release listed above was created to remediate a publicly assigned CVE or other public runtime vulnerability identifier. Security hardening changes without a CVE are described in the relevant release section and in [`SECURITY-AUDIT.md`](./SECURITY-AUDIT.md).
