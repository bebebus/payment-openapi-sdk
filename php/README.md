# 商户支付 OpenAPI — PHP 8 SDK

> 中文 | [English](./README.en.md)

[![Packagist](https://img.shields.io/packagist/v/bebebus/merchant-openapi-sdk?label=Packagist)](https://packagist.org/packages/bebebus/merchant-openapi-sdk) [![License: MIT](https://img.shields.io/badge/license-MIT-green)](LICENSE)

零第三方依赖的 PHP 8 SDK，覆盖商户支付 OpenAPI 全部 15 个签名端点 + HMAC-SHA256 签名 + 回调验签。
仅使用 PHP 标准库与核心扩展（`ext-curl`、`ext-json`），**不依赖 composer 安装任何包**（如 Guzzle/PHPUnit 等一概不用）。

签名算法以仓库根的 [`SIGNING.md`](../SIGNING.md) 为单一事实源，并通过 [`test-vectors.json`](../test-vectors.json) 跨语言向量逐字节校验。

附录配置文件（可直接查看或下载）：

- 客户端配置（PHP 数组）：[`appendix/config.example.php`](./appendix/config.example.php)
  - 下载：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/php/appendix/config.example.php
  - 文档站：https://openapi.overseas.cniia.cloud/sdk-config/config.example.php
- 国家 / 币种附录（PHP 数组）：[`appendix/catalog.php`](./appendix/catalog.php)
  - 下载：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/php/appendix/catalog.php
  - 文档站：https://openapi.overseas.cniia.cloud/appendix/catalog.php

## 环境要求

- PHP >= 8.1
- 扩展：`ext-curl`（HTTP）、`ext-json`（JSON）——均为 PHP 核心扩展，无需 composer 拉取

## 引入（无需安装依赖）

本 SDK 无运行时依赖。两种引入方式：

### 方式一：直接 require 内置自动加载器（推荐，零安装）

```php
require __DIR__ . '/path/to/php/autoload.php';

use Merchant\Openapi\Client;
use Merchant\Openapi\Config;
use Merchant\Openapi\Environment;
```

### 方式二：composer PSR-4（仅注册 autoload，无 require 第三方包）

`composer.json` 只声明 `Merchant\Openapi\` → `src/` 的 PSR-4 映射，`require` 段仅有 PHP 版本与核心扩展。
若你已有 composer 工程，可把本目录作为 path 仓库或合并其 `autoload` 段：

```json
{
  "autoload": { "psr-4": { "Merchant\\Openapi\\": "src/" } }
}
```

然后 `composer dump-autoload` 即可（不会下载任何包）。

## 快速开始

```php
require __DIR__ . '/php/autoload.php';

use Merchant\Openapi\Client;
use Merchant\Openapi\Config;
use Merchant\Openapi\Environment;
use Merchant\Openapi\Exception\ApiException;
use Merchant\Openapi\Exception\TransportException;

$config = new Config(
    merchantNo: 'M00000001',
    apiKey: 'ak_demo_key',
    apiSecretPay: 'sk_pay_xxx',       // 代收类与代收/退款回调用
    apiSecretPayout: 'sk_payout_xxx', // 代付类与代付回调用
    environment: Environment::PRODUCTION,
    baseUrl: 'https://api.<service_domain>/api/open/v1', // 正式必传
);

$client = new Client($config);

try {
    // 金额是最小单位整数：10000 = 1.00 元（PHP 下限 10 PHP = 100000）
    $data = $client->payCreate([
        'out_order_no' => 'ORDER20250101',
        'amount'       => 100000,
        'currency'     => 'PHP',
        'pay_method'   => 'gcash',
        'country'      => 'PH',
        'notify_url'   => 'https://merchant.example.com/api/notify/pay',
    ]);
    echo $data['order_no'], ' ', $data['status'], "\n";
} catch (ApiException $e) {
    // 业务错误码非 0（含 HTTP 503+300304 / 500+300302）：$e->apiCode / $e->apiMessage / $e->data / $e->httpStatus
} catch (TransportException $e) {
    // 网络/HTTP 错误：$e->httpStatus / $e->rawBody / $e->requestSign
}
```

## 仅接入工单

接入 OpenAPI 1.5.0 时，在商户后台「安全中心 → OpenAPI 接入 → 工单密钥」分环境初始化 `api_secret_ticket`。沿用该环境的商户号和 API Key。工单创建、查询和回复验签只需要工单密钥，关联代付订单时也一样。`apiSecretTicket` 追加在 `Config` 构造参数末尾，原位置参数顺序不变。工单密钥缺失或为空白时抛出 `InvalidArgumentException`。

```php
$tickets = new Client(new Config(
    merchantNo: getenv('MERCHANT_NO'),
    apiKey: getenv('API_KEY'),
    apiSecretTicket: getenv('API_SECRET_TICKET'),
    baseUrl: getenv('API_BASE_URL'),
));
$data = $tickets->issueTicketQuery(['ticket_no' => 'WO202501010001']);
```

## 双环境与自定义基址

```php
// 预设：正式（无内置地址，必须显式传 baseUrl，否则构造时抛错）
new Config(..., environment: Environment::PRODUCTION, baseUrl: 'https://api.<service_domain>/api/open/v1');
// 预设：本地/沙箱（http://127.0.0.1:3090/api/open/v1）
new Config(..., environment: Environment::SANDBOX);

// 自定义基址覆盖（服务商提供的地址 / 自建端口），优先级高于 environment
new Config(..., baseUrl: 'https://api.<service_domain>/api/open/v1');
```

> `PRODUCTION` **不内置任何正式地址**：正式地址请向服务商获取（形如 `https://api.<service_domain>/api/open/v1`），必须用 `baseUrl` 显式传入。选 `PRODUCTION` 而不传 `baseUrl` 会在构造 `Config` 时抛 `InvalidArgumentException`。

## 端点方法（全 15 个）

| 方法 | 端点 | 密钥 |
|------|------|------|
| `payCreate($params)` | `/merchant/pay/create` | pay |
| `payQuery($params)` | `/merchant/pay/query` | pay |
| `payMethodsQuery($params = [])` | `/merchant/pay-methods/query` | pay |
| `groupsQuery($params = [])` | `/merchant/groups/query` | pay（兼容别名） |
| `countriesQuery($params = [])` | `/merchant/countries/query` | pay |
| `balanceQuery($params = [])` | `/merchant/balance/query` | pay |
| `payTestComplete($params)` | `/merchant/pay/test/complete`（仅测试密钥） | pay |
| `payoutCreate($params)` | `/merchant/payout/create` | payout |
| `payoutQuery($params)` | `/merchant/payout/query` | payout |
| `payoutBanksQuery($params)` | `/merchant/payout/banks/query` | payout |
| `payoutProofQuery($params)` | `/merchant/payout/proof/query` | payout |
| `payoutReceiptQuery($params)` | `/merchant/payout/receipt/query` | payout |
| `payoutTestComplete($params)` | `/merchant/payout/test/complete`（仅测试密钥） | payout |
| `issueTicketCreate($params)` | `/merchant/issue-ticket/create` | ticket |
| `issueTicketQuery($params)` | `/merchant/issue-ticket/query` | ticket |

约定：

- 每请求自动注入 `merchant_no` / `api_key` / `timestamp`(Unix 秒) / `nonce`(每请求唯一)。
- 值为 `null` 的字段**不放入请求体也不参与签名**。
- 客户端自动按业务选用 `api_secret_pay`、`api_secret_payout` 或 `api_secret_ticket`。
- `payoutReceiptQuery` 的 `inline` 以**整数 1/0** 发送（避免布尔签名歧义）：`true`→`1`，`false`/省略→`0`。
- 金额一律最小单位整数（`10000` = 1 元），用 `int` 类型传。
- 成功返回 `data`（关联数组）；可用 `$client->lastRawResponse()` 取最近一次完整信封 `{code,message,data}`。

## 签名与回调验签

```php
use Merchant\Openapi\Signer;

// 计算签名（pay 用 api_secret_pay，payout 用 api_secret_payout，工单用 api_secret_ticket）
$sign = Signer::sign($payload, $secret);

// 单独取 base 串（便于逐字节断言/排查）
$base = Signer::buildSignBase($payload, $secret);

// 回调验签（时序安全比较，除 sign 外所有字段参与，不硬编码字段表）
$ok = Signer::verifyCallback($callbackPayload, $secret);

// 推荐：大整数安全的便捷验签——直接传原始 body，SDK 用 JSON_BIGINT_AS_STRING 解析，
// 把超出 PHP 整数范围的大整数（如 64 位订单号）保留为字符串后再验签，避免精度丢失致签名分叉。
$ok = Signer::verifyCallbackRaw($rawBody, $secret);

// 便捷方法（密钥取自 Config）
$client->verifyPayCallback($payload);    // 代收/退款回调，用 api_secret_pay
$client->verifyPayoutCallback($payload); // 代付回调，用 api_secret_payout
$client->verifyIssueTicketCallback($payload); // 工单回复回调，用 api_secret_ticket，按 reply_id 去重
```

回调处理范式（见 `examples/callback_verify.php`）：拿原始 body → 优先用 `verifyCallbackRaw($rawBody, $secret)`
（或 `json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING)` 后再 `verifyCallback`，保大整数为字符串）→
按 `status`（success/failed）**幂等**处理 → 回 **HTTP 200 + 纯文本 `success`**。验签失败不要回成功；同一订单可能再次收到回调。

**安全约束**（fail-closed，仅拦非法输入，不影响合法签名结果）：

- **空密钥拒绝**：`secret` 为空串/全空白时，`sign()` 抛 `InvalidArgumentException`、`verifyCallback()/verifyCallbackRaw()` 直接返回 `false`（不会用空密钥算出任何签名）。
- **验签异常归 false**：回调体非对象、`sign` 非字符串/非 64 位小写十六进制/长度异常 → `verifyCallback*()` 返回 `false`，绝不抛异常冒泡。
- **数值必须整数**：参与签名的数值不允许 `float`（含 `NaN`/`Infinity`/`1.0`）——金额请用整数最小单位（`10000` = 1 元），传 float 会抛 `InvalidArgumentException`。
- **传输 https**：`Config` 的 `baseUrl` 非 `localhost`/`127.0.0.1` 时强制 `https://`，否则拒绝构造；cURL 钉死证书校验（`SSL_VERIFYPEER`/`SSL_VERIFYHOST`）、限协议为 https|http、关闭重定向跟随。

## 代付反查

平台审核时向商户自己的 HTTPS 地址 POST JSON。`PayoutPrecheck::decide($body, $saved)` 的返回值原样输出为 HTTP 200 正文，只能是 `approve` 或 `reject`，不要另加换行。`$saved['sign']` 用 `payoutCreate` 返回后立刻读取的 `lastRequestSign()`。`payout_no` 必须出现，但不与下单请求比较。

```php
use Merchant\Openapi\PayoutPrecheck;

$text = PayoutPrecheck::decide($body, $saved);
```

## 示例

- `examples/pay_create.php` — 代收下单 + 查单
- `examples/payout_create.php` — 查银行 + 代付下单 + 查单
- `examples/callback_verify.php` — 代收、代付和工单回复验签与幂等处理（自带样例，可直接 `php examples/callback_verify.php` 跑通）

## 跑测试

零依赖手写 runner（禁 PHPUnit）。会读取 `../test-vectors.json` 对每个向量断言 `buildSignBase==base` 且 `sign==sign`，并覆盖回调验签正/反例与边界单测：

```bash
cd php
php tests/run.php
```

## 第三方安全验证

本 PHP SDK 所属的多语言 SDK 仓库已接入 [OpenSSF Scorecard](https://scorecard.dev/)，用于持续进行自动化开源供应链安全评估。

公开验证入口见主仓库的 [第三方安全验证说明](https://github.com/bebebus/payment-openapi-sdk/blob/main/SECURITY-AUDIT.md)。该评估不等同于独立安全公司的人工代码审计或渗透测试。

退出码 `0` = 全绿；非 `0` = 有失败（CI 可直接据此判定）。
