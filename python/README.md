> 中文 | [English](./README.en.md)

# 商户支付 OpenAPI — Python SDK

[![PyPI](https://img.shields.io/pypi/v/bebebus-merchant-openapi-sdk?label=PyPI)](https://pypi.org/project/bebebus-merchant-openapi-sdk/) [![License: MIT](https://img.shields.io/badge/license-MIT-green)](LICENSE)

**零第三方依赖**的 Python 3 SDK：HTTP 用 `urllib.request`，签名用 `hmac`/`hashlib`，测试用标准库 `unittest`。无需 `pip install` 任何运行时依赖。

签名算法与服务端签名实现逐字节一致，单测对 [`../test-vectors.json`](../test-vectors.json) 全量复现 `base` 与 `sign`。

## 引入（无需安装依赖）

把 `openapi_sdk/` 目录放进你的项目（或把本目录加入 `sys.path` / `PYTHONPATH`）即可：

```python
import sys
sys.path.insert(0, "/path/to/python")

from openapi_sdk import Client, Config, Environment
```

可选地用标准打包安装（仍零依赖）：

```bash
cd python
pip install .        # 或 python3 -m build；本身不拉任何第三方运行时依赖
```

## 快速开始

```python
from openapi_sdk import Client, Config, Environment, ApiError, TransportError

config = Config(
    merchant_no="M00000001",
    api_key="ak_xxx",
    api_secret_pay="sk_pay_xxx",        # pay 类接口 + 代收/退款回调
    api_secret_payout="sk_payout_xxx",  # payout 类接口 + 代付回调
    environment=Environment.SANDBOX,    # 或 Environment.PRODUCTION（须显式传 base_url）
)
client = Client(config)

try:
    # 金额是最小单位整数：10000 = 1 元（PHP 下限 10 PHP = 100000）
    order = client.pay_create(
        out_order_no="ORD1", amount=100000, currency="PHP",
        pay_method="gcash", country="PH",
        notify_url="https://m.example.com/api/notify/pay",
    )
    print(order["pay_url"])
except ApiError as e:        # 业务失败 code != 0
    print(e.code, e.message, e.data)
except TransportError as e:  # HTTP / 网络 / 超时
    print(e, e.status_code)
```

## 仅接入工单

接入 OpenAPI 1.5.0 时，在商户后台「安全中心 → OpenAPI 接入 → 工单密钥」分环境初始化 `api_secret_ticket`。沿用该环境的商户号和 API Key。工单创建、查询和回复验签只需要工单密钥，关联代付订单时也一样。`Config` 和 `Client.for_environment` 的 `api_secret_ticket` 参数均追加在末尾，原位置参数顺序不变。工单路径的 `call_raw` 始终使用配置中的工单密钥，忽略显式传入的 `secret`。缺少工单密钥时抛出 `ValueError`。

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

## 双环境与自定义基址

| 环境 | 基址 |
|------|------|
| `Environment.PRODUCTION` | 无内置基址，**必须显式传 `base_url`** |
| `Environment.SANDBOX` | `http://127.0.0.1:3090/api/open/v1` |

正式环境地址请向服务商获取（形如 `https://api.<service_domain>/api/open/v1`），用 `base_url=` 显式传入。选 `PRODUCTION` 又不传 `base_url` 会抛 `ValueError`（提示 `baseUrl is required`）：

```python
config = Config(
    merchant_no="M00000001", api_key="ak_xxx",
    api_secret_pay="...", api_secret_payout="...",
    base_url="https://api.service.example.com/api/open/v1",  # 正式环境必传
)
```

## 全部 15 个端点

代收（密钥 `api_secret_pay`，自动选用）：

| 方法 | 端点 |
|------|------|
| `pay_create(...)` | `/merchant/pay/create` |
| `pay_query(order_no=, out_order_no=)` | `/merchant/pay/query` |
| `pay_methods_query(country=)` | `/merchant/pay-methods/query` |
| `groups_query(biz_type=, currency=, country=)` | `/merchant/groups/query`（兼容别名） |
| `countries_query()` | `/merchant/countries/query` |
| `balance_query(currency=)` | `/merchant/balance/query` |
| `pay_test_complete(result=, ...)` | `/merchant/pay/test/complete`（仅测试密钥） |

代付（密钥 `api_secret_payout`，自动选用）：

| 方法 | 端点 |
|------|------|
| `payout_create(...)` | `/merchant/payout/create` |
| `payout_query(payout_no=, out_payout_no=)` | `/merchant/payout/query` |
| `payout_banks_query(pay_method=, country=, currency=)` | `/merchant/payout/banks/query` |
| `payout_proof_query(payout_no=, out_payout_no=)` | `/merchant/payout/proof/query` |
| `payout_receipt_query(..., inline=)` | `/merchant/payout/receipt/query` |
| `payout_test_complete(result=, ...)` | `/merchant/payout/test/complete`（仅测试密钥） |

工单（密钥 `api_secret_ticket`，自动选用；对应代付单时也用此密钥）：

| 方法 | 端点 |
|------|------|
| `issue_ticket_create(order_no=, ...)` | `/merchant/issue-ticket/create` |
| `issue_ticket_query(ticket_no=, order_no=)` | `/merchant/issue-ticket/query` |

约定：

- 每请求自动注入 `merchant_no`/`api_key`/`timestamp`(Unix 秒)/唯一 `nonce` 与 `sign`。
- 值为 `None` 的参数不放入请求体、也不参与签名。
- `payout_receipt_query` 的 `inline` 以整数 **1/0** 发送（`True`→1 内联 base64 图片；`False`→0 返回带 token 的 URL）。
- 金额是最小单位整数（`10000 = 1 元`），用 `int` 类型传入。
- 成功返回 `data`（dict）；`code != 0`（含 HTTP 503+`300304`、HTTP 500+`300302` 等非 2xx 业务信封）抛 `ApiError`（携带 `code`/`message`/`data`/`status_code`）；HTTP/网络错误抛 `TransportError`（附带 `request_sign`）。
- 需要原始信封时用 `client.call_raw(path, body, secret)`（不因 `code != 0` 抛异常）。

## 签名工具（可单独使用）

```python
from openapi_sdk import build_sign_base, sign, verify_callback

base = build_sign_base(payload, secret)   # 逐字节可断言的签名 base
sig  = sign(payload, secret)              # HMAC-SHA256 -> hex 小写
ok   = verify_callback(callback, secret)  # 时序安全（hmac.compare_digest），字段无关
```

## 回调验签 + 处理

参见[回调处理示例](examples/callback_verify.py)。代收和退款用 `client.verify_pay_callback`，代付用 `client.verify_payout_callback`，工单回复用 `client.verify_issue_ticket_callback`。按 `reply_id` 对工单回复去重。验签和业务处理成功后再返回 **HTTP 200 和纯文本 `success`**。

## 代付反查

平台审核时向商户自己的 HTTPS 地址 POST JSON。`decide_payout_precheck(body, saved)` 的返回值原样作为 HTTP 200 正文，只能是 `approve` 或 `reject`。`saved["sign"]` 用代付下单返回数据上的 `.sign`（若下单遇传输超时，可从 `TransportError.request_sign` 读取本次实际发出的 `sign`）。`payout_no` 必须出现，但不与下单请求比较。

```python
from openapi_sdk import decide_payout_precheck

text = decide_payout_precheck(body, saved)
```

## 示例

```bash
cd python
python3 examples/pay_create.py
python3 examples/payout_create.py
python3 examples/callback_verify.py   # 自演示：造签名回调 -> 验签 -> 应答 -> 篡改反例
```

## 跑测试

```bash
cd python
python3 -m unittest discover -s tests
```

测试包含：

- 读取 `../test-vectors.json`，对每个向量断言 `build_sign_base == base` 且 `sign == sign`；
- 回调验签正例 + 篡改一字节反例（含错误密钥、缺 sign）；
- 客户端请求构建（通用字段注入、`None` 过滤、密钥选择、`inline` 整数化、信封解析与异常分类）。
