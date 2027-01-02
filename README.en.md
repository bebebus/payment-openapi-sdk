> [中文](./README.md) | English

# Merchant Payment OpenAPI Multi-Language SDK

[![npm](https://img.shields.io/npm/v/@bebebus/merchant-openapi-sdk?label=npm)](https://www.npmjs.com/package/@bebebus/merchant-openapi-sdk) [![PyPI](https://img.shields.io/pypi/v/bebebus-merchant-openapi-sdk?label=PyPI)](https://pypi.org/project/bebebus-merchant-openapi-sdk/) [![Packagist](https://img.shields.io/packagist/v/bebebus/merchant-openapi-sdk?label=Packagist)](https://packagist.org/packages/bebebus/merchant-openapi-sdk) [![Go Reference](https://pkg.go.dev/badge/github.com/bebebus/SDK/go/v2.svg)](https://pkg.go.dev/github.com/bebebus/SDK/go/v2) [![License: MIT](https://img.shields.io/badge/license-MIT-green)](./LICENSE)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/bebebus/payment-openapi-sdk/badge)](https://scorecard.dev/viewer/?uri=github.com/bebebus/payment-openapi-sdk)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/13569/badge)](https://www.bestpractices.dev/projects/13569)

Provides five SDKs in **PHP / Python / Java / Go / Node.js** for the merchant payment open API (collection / payout / ticket / callback).

Design principles: **zero third-party dependencies** (only each language's standard library / official built-ins: HTTP, JSON, HMAC, test framework), **all 15 signed business endpoints** (7 collection + 6 payout + 2 ticket, all on the v1 base; plus non-signed endpoints such as `/version`, receipt download, and landing-page read endpoints), **dual environments (sandbox/production)**, **byte-for-byte identical signing across languages** (the same signature test vectors pass green in all five).

## Directory Structure

```
SDK/
├── README.md            # This file
├── SIGNING.md           # Authoritative signing algorithm description + per-language serialization pitfalls (required reading for implementation/debugging)
├── INTERFACES.md        # Field-level request/response for the 15 signed business endpoints, callback fields, error codes
├── CONTRIBUTING.md      # Branch, pull request, testing, and release contribution requirements
├── RELEASE_NOTES.md     # Human-readable summaries for each user-facing release
├── test-vectors.json    # Cross-language signing test vectors (16 entries verified by all five test suites)
├── appendix/            # Appendix config and country/currency data index
├── _tooling/
│   └── generate-vectors.mjs   # Vector generator including ticket requests and replies
├── nodejs/   # Node.js (ESM)         —— node:https/http + node:crypto + node:test
├── python/   # Python 3             —— urllib.request + hmac/hashlib + unittest
├── php/      # PHP 8                —— cURL/ext-json + hash_hmac + self-written zero-dependency runner
├── java/     # Java 17 (no Maven)    —— java.net.http + javax.crypto + self-written assertion runner
└── go/       # Go 1.2x (stdlib)      —— net/http + crypto/hmac + testing
```

## Language Matrix

npm / PyPI / Packagist / Go are published to their respective package indexes (scoped to `bebebus`, MIT, zero runtime dependencies);
**Java is NOT published to Maven — source import only** (add `java/src/main/java` to your project, or build a jar yourself via `pom.xml`). Publishing commands are in [`PUBLISHING.md`](./PUBLISHING.md).

| Language | Minimum Runtime | Install / Import | HTTP (no third-party) | Test command |
|------|-----------------|-------------|------------------|----------|
| Node.js | Node.js >= 18 (ESM only) | `npm i @bebebus/merchant-openapi-sdk`; `import { Client } from '@bebebus/merchant-openapi-sdk'` | `node:https` / `node:http` | `cd nodejs && node --test` |
| Python | Python >= 3.8 | `pip install bebebus-merchant-openapi-sdk`; `from openapi_sdk import Client` | `urllib.request` | `cd python && python3 -m unittest discover -s tests` |
| PHP | PHP >= 8.1 | `composer require bebebus/merchant-openapi-sdk`; namespace `Merchant\Openapi` | cURL extension | `cd php && php tests/run.php` |
| Go | Go >= 1.21 | `go get github.com/bebebus/SDK/go/v2@v2.3.1`; `import openapi "github.com/bebebus/SDK/go/v2"` | `net/http` | `cd go && go test -count=1 ./...` |
| Java | JDK >= 17 | **Source import (NOT published to Maven)**; `import cloud.cniia.openapi.sdk.Client` | `java.net.http.HttpClient` | `cd java && bash run-tests.sh` |

> The Go tests read the external `test-vectors.json`, and `go test`'s cache does not track that file, so **after changing the vectors use `-count=1`** to force a re-run.

## Covered Endpoints (implemented in every language)

**Collection**: `payCreate` (create order, `pay_method` required), `payQuery` (query order), `payMethodsQuery` (available pay methods), `groupsQuery` (compatibility alias), `countriesQuery` (available countries), `balanceQuery` (balance), `payTestComplete` (complete test order, test key only)
**Payout**: `payoutCreate` (`pay_method` required, `channel_code` not accepted), `payoutQuery`, `payoutBanksQuery` (available banks), `payoutProofQuery` (proof), `payoutReceiptQuery` (receipt), `payoutTestComplete` (complete test order, test key only)
**Ticket**: `issueTicketCreate`, `issueTicketQuery` (dedicated ticket secret, optional `notify_url`)
**Callback**: `verifyPayCallback` / `verifyPayoutCallback` / `verifyIssueTicketCallback` (callback signature verification, constant-time comparison; ticket replies use `api_secret_ticket`)
**Payout precheck**: `decidePayoutPrecheck` (inside the merchant's own endpoint, compare the account, merchant payout number, and create `sign`; the response body is exactly `approve` or `reject`)

The request/response fields for each method are in [`INTERFACES.md`](./INTERFACES.en.md). Method names follow each language's conventions (Java/JS/PHP camelCase, Python snake_case `pay_create`, Go exported camelCase), with a one-to-one semantic correspondence.

## Ticket integration (OpenAPI 1.5.0)

Open **Security Center → OpenAPI Integration → Ticket secret** in the merchant portal. Choose production or sandbox, make sure the environment has active OpenAPI credentials, and initialize `api_secret_ticket`. Store it securely when it appears. It is shown only once. A ticket-only client needs the base URL, merchant number, shared `api_key` for that environment, and ticket secret. Payment-only integrations require no additional secret.

Use the ticket secret for creation, queries and reply callbacks, including tickets about payouts. After rotating the ticket secret, update both the client and the callback receiver immediately. Resetting payment credentials changes the shared `api_key`. Update it in the ticket client and keep the existing ticket secret.

1.5.0 refers to the OpenAPI protocol. Choose an SDK with ticket secret support. Published SDK 2.3.1 uses the old signature and cannot handle tickets under this contract.

## Environment

Each SDK provides two preset base URLs and supports a **custom baseUrl override** (highest priority, trailing slash stripped):

| Preset | Base URL |
|------|------|
| `PRODUCTION` | **No built-in default; baseUrl must be passed explicitly** |
| `SANDBOX` (test/local) | `http://127.0.0.1:3090/api/open/v1` |

> Obtain the production address from your service provider (in the form `https://api.<service_domain>/api/open/v1`). The SDK **does not embed any production host name**: when choosing `PRODUCTION` (the default) you must pass `baseUrl` explicitly, otherwise construction throws an error.
> The "test key sandbox" can use the production baseUrl above + a test key (test orders are flagged `is_test`, do not touch real money, and can call `*/test/complete`).
>
> Payout creation requires `pay_method` and does not accept `channel_code`.

## Quick Start (Node.js as an example; see each language's own README for the rest)

```js
import { Client, Config, Environment } from './nodejs/src/index.js';

const client = new Client(new Config({
  merchantNo: process.env.MERCHANT_NO,
  apiKey: process.env.API_KEY,
  apiSecretPay: process.env.API_SECRET_PAY,
  apiSecretPayout: process.env.API_SECRET_PAYOUT,
  // In production you must pass baseUrl explicitly (obtain it from your service provider: https://api.<service_domain>/api/open/v1)
  baseUrl: process.env.API_BASE_URL,
  // For local integration testing, switch to: environment: Environment.SANDBOX,
}));

// Create a collection order (pay_method required; amount is a minor-unit integer)
const { data } = await client.payCreate({
  out_order_no: 'order-' + Date.now(),
  amount: 100000, currency: 'PHP', pay_method: 'gcash', country: 'PH',
  notify_url: 'https://merchant.example.com/api/notify/pay',
});
console.log(data.order_no, data.pay_url);
```

Runnable examples of `pay_create` / `payout_create` / `callback_verify` for each language are in `<language>/examples/`.

## Appendix data (view / download)

The country/currency catalog and client config templates live in this repository:

- Node.js data: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/nodejs/appendix/catalog.json
- PHP data: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/php/appendix/catalog.php
- Python data: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/python/appendix/catalog.py
- Go data: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/go/appendix/catalog.go
- Java data: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/java/appendix/catalog.json
- Node.js error codes: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/nodejs/appendix/error-codes.json
- PHP error codes: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/php/appendix/error-codes.php
- Python error codes: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/python/appendix/error-codes.py
- Go error codes: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/go/appendix/error-codes.go
- Java error codes: https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/java/appendix/error-codes.json

See [`appendix/README.md`](./appendix/README.md) for the full index.

## Callback (signature verification + handling snippet)

When an order meets the callback trigger condition (collection on `success` only; payout/refund on both `success`/`failed`; ticket on each new reply), the service sends a JSON callback (`User-Agent: openapi-merchant-notify`) to your `notify_url` with `event_id`, `notify_timestamp`, and `sign`. Key handling points (examples in each language's `examples/callback_verify.*`):

1. Read the raw body → parse JSON.
2. Verify the signature: use `api_secret_pay` for collection/refund callbacks (check `refund_no` first to separate refunds from collections), `api_secret_payout` for payout callbacks, and `api_secret_ticket` for ticket replies. Use a **constant-time comparison** and compute generically over "all fields except `sign` participate" (do not hard-code the field table).
3. Process **idempotently** by order number (`reply_id` for ticket replies, with `event_id` for tracing); credit collections by `actual_amount` / `net_amount`.
4. Respond with HTTP 200 + plain text `success`. If the expected success response is not returned, the delivery retries with backoff `1m/2m/5m/10m/30m/1h/2h/4h/8h`, up to 10 attempts total (~15h 48m coverage window).

## Amount Convention

All amounts are **64-bit integers (`int64`)** (= actual value × 10000, e.g. `10 PHP` is `100000`, `1.2345 USDT` is `12345`; never use 32-bit `int32`), and must obey per-currency decimal steps (`VND`/`IDR`/`KRW`/`JPY`/`MMK`: 0 decimals = multiple of `10000`; `PHP`/`CNY`/etc.: 2 decimals = multiple of `100`; `USDT`/default: up to 4 decimals; excess precision returns `100001`). Use 64-bit integer types for SDK amount parameters to avoid cross-language floating-point formatting differences.

## Signing

HMAC-SHA256 → lowercase hexadecimal. For the algorithm and per-language landing pitfalls (nested JSON serialization must align with JS: do not escape `/`, non-ASCII, `<>&`, or `U+2028`/`U+2029`; normalize top-level booleans to `true/false`; empty object `{}` ≠ empty array `[]`), see [`SIGNING.md`](./SIGNING.en.md).

Cross-language consistency is guaranteed by [`test-vectors.json`](./test-vectors.json) (16 signature test vectors): the unit tests of all five SDKs assert that `base` and `sign` are byte-for-byte equal for every vector. To recompute the vectors: `node _tooling/generate-vectors.mjs`.

## Run All Tests at Once

```bash
cd nodejs && node --test && cd ..
cd python && python3 -m unittest discover -s tests && cd ..
cd php    && php tests/run.php && cd ..
cd java   && bash run-tests.sh && cd ..
cd go     && go test -count=1 ./... && cd ..
```

## Security Conventions

- **Inject credentials from environment variables/configuration**; examples and tests contain no real keys (vectors use synthetic keys). Do not commit production keys into the repository.
- Always use the SDK-provided constant-time comparison for callback signature verification; on verification failure, always reject and do not respond `success`.
- When IP allowlisting is enabled, the egress IP must be registered in the merchant backend.

## Third-Party Security Verification

The SDK is connected to [OpenSSF Scorecard](https://scorecard.dev/). Results are generated continuously by GitHub Actions and published to the public report and Code Scanning. This is an automated open-source supply-chain security assessment; **it is not a manual code audit or penetration test by an independent security firm**.

See [`SECURITY-AUDIT.en.md`](./SECURITY-AUDIT.en.md) for the public report, API, check definitions, and current status; contribution requirements are in [`CONTRIBUTING.en.md`](./CONTRIBUTING.en.md).
