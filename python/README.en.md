> [中文](./README.md) | English

# Merchant Payment OpenAPI — Python SDK

[![PyPI](https://img.shields.io/pypi/v/bebebus-merchant-openapi-sdk?label=PyPI)](https://pypi.org/project/bebebus-merchant-openapi-sdk/) [![License: MIT](https://img.shields.io/badge/license-MIT-green)](LICENSE)

A **zero-dependency** Python 3 SDK: HTTP via `urllib.request`, signing via `hmac`/`hashlib`, and tests via the standard-library `unittest`. No runtime dependency needs `pip install`.

The signing algorithm is byte-for-byte consistent with the server-side signing implementation, and the unit tests fully reproduce `base` and `sign` against [`../test-vectors.json`](../test-vectors.json).

## Importing (no dependency install needed)

Just drop the `openapi_sdk/` directory into your project (or add this directory to `sys.path` / `PYTHONPATH`):

```python
import sys
sys.path.insert(0, "/path/to/python")

from openapi_sdk import Client, Config, Environment
```

Optionally, install it via standard packaging (still zero dependencies):

```bash
cd python
pip install .        # or python3 -m build; it pulls in no third-party runtime dependencies
```

## Quick start

```python
from openapi_sdk import Client, Config, Environment, ApiError, TransportError

config = Config(
    merchant_no="M00000001",
    api_key="ak_xxx",
    api_secret_pay="sk_pay_xxx",        # pay endpoints + collection/refund callbacks
    api_secret_payout="sk_payout_xxx",  # payout endpoints + payout callbacks
    environment=Environment.SANDBOX,    # or Environment.PRODUCTION (base_url must be passed explicitly)
)
client = Client(config)

try:
    # Amount is an integer in the smallest unit: 10000 = 1 unit of currency (PHP minimum: 10 PHP = 100000)
    order = client.pay_create(
        out_order_no="ORD1", amount=100000, currency="PHP",
        pay_method="gcash", country="PH",
        notify_url="https://m.example.com/api/notify/pay",
    )
    print(order["pay_url"])
except ApiError as e:        # business failure code != 0
    print(e.code, e.message, e.data)
except TransportError as e:  # HTTP / network / timeout
    print(e, e.status_code)
```

## Ticket-only client

For OpenAPI 1.5.0, initialize `api_secret_ticket` separately for production and sandbox in the merchant portal. Use the same merchant number and API Key as payments in that environment. Ticket creation, queries and reply verification need only the ticket secret, even for payout orders. `Config` and `Client.for_environment` append `api_secret_ticket` after the existing parameters, preserving positional calls. For ticket paths, `call_raw` always uses the configured ticket secret and ignores the explicit `secret` argument. A missing ticket secret raises `ValueError`.

```python
import os

tickets = Client.for_environment(
    merchant_no=os.environ["MERCHANT_NO"],
    api_key=os.environ["API_KEY"],
    api_secret_ticket=os.environ["API_SECRET_TICKET"],
    base_url=os.environ["API_BASE_URL"],
)
data = tickets.issue_ticket_query(ticket_no="WO202501010001")
```

## Dual environments and custom base URL

| Environment | Base URL |
|------|------|
| `Environment.PRODUCTION` | No built-in base URL; **`base_url` must be passed explicitly** |
| `Environment.SANDBOX` | `http://127.0.0.1:3090/api/open/v1` |

Obtain the production address from your service provider (in the form `https://api.<service_domain>/api/open/v1`) and pass it explicitly via `base_url=`. Choosing `PRODUCTION` without passing `base_url` raises a `ValueError` (with the message `baseUrl is required`):

```python
config = Config(
    merchant_no="M00000001", api_key="ak_xxx",
    api_secret_pay="...", api_secret_payout="...",
    base_url="https://api.service.example.com/api/open/v1",  # required in production
)
```

## All 15 endpoints

Collection (secret `api_secret_pay`, selected automatically):

| Method | Endpoint |
|------|------|
| `pay_create(...)` | `/merchant/pay/create` |
| `pay_query(order_no=, out_order_no=)` | `/merchant/pay/query` |
| `pay_methods_query(country=)` | `/merchant/pay-methods/query` |
| `groups_query(biz_type=, currency=, country=)` | `/merchant/groups/query` (compatibility alias) |
| `countries_query()` | `/merchant/countries/query` |
| `balance_query(currency=)` | `/merchant/balance/query` |
| `pay_test_complete(result=, ...)` | `/merchant/pay/test/complete` (test secret only) |

Payout (secret `api_secret_payout`, selected automatically):

| Method | Endpoint |
|------|------|
| `payout_create(...)` | `/merchant/payout/create` |
| `payout_query(payout_no=, out_payout_no=)` | `/merchant/payout/query` |
| `payout_banks_query(pay_method=, country=, currency=)` | `/merchant/payout/banks/query` |
| `payout_proof_query(payout_no=, out_payout_no=)` | `/merchant/payout/proof/query` |
| `payout_receipt_query(..., inline=)` | `/merchant/payout/receipt/query` |
| `payout_test_complete(result=, ...)` | `/merchant/payout/test/complete` (test secret only) |

Ticket (secret `api_secret_ticket`, selected automatically — also used for payout orders):

| Method | Endpoint |
|------|------|
| `issue_ticket_create(order_no=, ...)` | `/merchant/issue-ticket/create` |
| `issue_ticket_query(ticket_no=, order_no=)` | `/merchant/issue-ticket/query` |

Conventions:

- Each request automatically injects `merchant_no`/`api_key`/`timestamp` (Unix seconds)/a unique `nonce` and `sign`.
- Parameters whose value is `None` are neither placed in the request body nor included in the signature.
- The `inline` field of `payout_receipt_query` is sent as the integer **1/0** (`True`→1 inlines a base64 image; `False`→0 returns a token-bearing URL).
- The amount is an integer in the smallest unit (`10000 = 1 unit of currency`), passed as `int`.
- On success, returns `data` (a dict); `code != 0` (including non-2xx business envelopes like HTTP 503+`300304` or HTTP 500+`300302`) raises `ApiError` (carrying `code`/`message`/`data`/`status_code`); HTTP/network errors raise `TransportError` (carrying `request_sign`).
- When you need the raw envelope, use `client.call_raw(path, body, secret)` (which does not throw on `code != 0`).

## Signing utilities (usable standalone)

```python
from openapi_sdk import build_sign_base, sign, verify_callback

base = build_sign_base(payload, secret)   # byte-for-byte assertable signature base
sig  = sign(payload, secret)              # HMAC-SHA256 -> lowercase hex
ok   = verify_callback(callback, secret)  # timing-safe (hmac.compare_digest), field-agnostic
```

## Callback signature verification + processing

See [the callback example](examples/callback_verify.py). Use `client.verify_pay_callback` for collections and refunds, `client.verify_payout_callback` for payouts, and `client.verify_issue_ticket_callback` for ticket replies. Deduplicate replies by `reply_id`. Acknowledge with **HTTP 200 and plain text `success`** only after successful verification and processing.

## Payout precheck

During review the platform POSTs JSON to the merchant's own HTTPS URL. Use the return value of `decide_payout_precheck(body, saved)` as the entire HTTP 200 body. It is only `approve` or `reject`. Use `.sign` on the payout create result as `saved["sign"]` (if create fails with a transport timeout, read the sent `sign` from `TransportError.request_sign`). `payout_no` must be present and is not compared with the create request.

```python
from openapi_sdk import decide_payout_precheck

text = decide_payout_precheck(body, saved)
```

## Examples

```bash
cd python
python3 examples/pay_create.py
python3 examples/payout_create.py
python3 examples/callback_verify.py   # self-demo: build a signed callback -> verify -> acknowledge -> tampering counter-example
```

## Running the tests

```bash
cd python
python3 -m unittest discover -s tests
```

The tests include:

- Reading `../test-vectors.json` and, for each vector, asserting `build_sign_base == base` and `sign == sign`;
- A positive callback signature verification case plus negative cases for tampering one byte (including the wrong secret and missing sign);
- Client request building (common field injection, `None` filtering, secret selection, `inline` integer conversion, envelope parsing and exception classification).
