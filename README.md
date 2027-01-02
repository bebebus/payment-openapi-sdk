> 中文 | [English](./README.en.md)

# 商户支付 OpenAPI 多语言 SDK

[![npm](https://img.shields.io/npm/v/@bebebus/merchant-openapi-sdk?label=npm)](https://www.npmjs.com/package/@bebebus/merchant-openapi-sdk) [![PyPI](https://img.shields.io/pypi/v/bebebus-merchant-openapi-sdk?label=PyPI)](https://pypi.org/project/bebebus-merchant-openapi-sdk/) [![Packagist](https://img.shields.io/packagist/v/bebebus/merchant-openapi-sdk?label=Packagist)](https://packagist.org/packages/bebebus/merchant-openapi-sdk) [![Go Reference](https://pkg.go.dev/badge/github.com/bebebus/SDK/go/v2.svg)](https://pkg.go.dev/github.com/bebebus/SDK/go/v2) [![License: MIT](https://img.shields.io/badge/license-MIT-green)](./LICENSE)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/bebebus/payment-openapi-sdk/badge)](https://scorecard.dev/viewer/?uri=github.com/bebebus/payment-openapi-sdk)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/13569/badge)](https://www.bestpractices.dev/projects/13569)

为商户支付开放接口（代收 / 代付 / 工单 / 回调）提供 **PHP / Python / Java / Go / Node.js** 五套 SDK。

设计原则：**零第三方依赖**（仅用各语言标准库/官方内建：HTTP、JSON、HMAC、测试框架），
**全部 15 个签名业务端点**（代收 7 + 代付 6 + 工单 2，均只存在于 v1 Base；另有 `/version`、回单下载、落地页只读等非签名端点），
**测试 + 正式双环境**，**跨语言签名逐字节一致**（同一份标准答案向量五套都绿）。

## 目录结构

```
SDK/
├── README.md            # 本文件
├── SIGNING.md           # 签名算法权威说明 + 逐语言序列化坑（实现/排错必读）
├── INTERFACES.md        # 15 个签名业务端点字段级请求/响应、回调字段、错误码
├── ARCHITECTURE.md      # 组件、信任边界、威胁及验证限制
├── ASSURANCE.md         # 安全目标、威胁、证据和剩余风险
├── CONTRIBUTING.md      # 分支、Pull Request、测试和发布前贡献要求
├── GOVERNANCE.md        # 项目治理和维护职责
├── CODE_OF_CONDUCT.md   # 社区行为守则
├── COVERAGE.md          # 覆盖率测量范围、命令和限制
├── ROADMAP.md           # 未来一年的维护方向
├── UPGRADING.md         # 安装版本、升级与 1.x 迁移
├── RELEASE_NOTES.md     # 各版本面向用户的变更摘要
├── test-vectors.json    # 跨语言签名「标准答案」向量（16 条，五种语言均验证）
├── appendix/            # 附录配置与国家/币种/银行代码参考表、JSON、CSV
├── _tooling/
│   └── generate-vectors.mjs   # 向量生成器（含工单请求和回复）
├── nodejs/   # Node.js (ESM)         —— node:https/http + node:crypto + node:test
├── python/   # Python 3             —— urllib.request + hmac/hashlib + unittest
├── php/      # PHP 8                —— cURL/ext-json + hash_hmac + 自写零依赖 runner
├── java/     # Java 17 (无 Maven)    —— java.net.http + javax.crypto + 自写断言 runner
└── go/       # Go 1.2x (stdlib)      —— net/http + crypto/hmac + testing
```

## 语言矩阵

npm / PyPI / Packagist / Go 四套上架对应包索引（scoped 到 `bebebus`，MIT，零运行时依赖）；
**Java 不发 Maven，仅源码引入**（把 `java/src/main/java` 直接加入你的工程，或用 `pom.xml` 自行打 jar）。发布命令见 [`PUBLISHING.md`](./PUBLISHING.md)。

| 语言 | 最低运行版本 | 安装 / 引入 | HTTP（无第三方） | 测试命令 |
|------|--------------|-------------|------------------|----------|
| Node.js | Node.js >= 18（仅 ESM） | `npm i @bebebus/merchant-openapi-sdk`；`import { Client } from '@bebebus/merchant-openapi-sdk'` | `node:https` / `node:http` | `cd nodejs && node --test` |
| Python | Python >= 3.8 | `pip install bebebus-merchant-openapi-sdk`；`from openapi_sdk import Client` | `urllib.request` | `cd python && python3 -m unittest discover -s tests` |
| PHP | PHP >= 8.1 | `composer require bebebus/merchant-openapi-sdk`；命名空间 `Merchant\Openapi` | cURL 扩展 | `cd php && php tests/run.php` |
| Go | Go >= 1.21 | `go get github.com/bebebus/SDK/go/v2@v2.3.1`；`import openapi "github.com/bebebus/SDK/go/v2"` | `net/http` | `cd go && go test -count=1 ./...` |
| Java | JDK >= 17 | **源码引入（不发 Maven）**；`import cloud.cniia.openapi.sdk.Client` | `java.net.http.HttpClient` | `cd java && bash run-tests.sh` |

> Go 测试读取外部 `test-vectors.json`，`go test` 的缓存不追踪该文件，**改向量后用 `-count=1`** 强制重跑。

## 涵盖的接口（每语言均实现）

**代收**：`payCreate`（下单，`pay_method` 必填）、`payQuery`（查单）、`payMethodsQuery`（可用支付方式）、`groupsQuery`（兼容别名）、`countriesQuery`（可用国家）、`balanceQuery`（余额）、`payTestComplete`（测试单完成，仅测试密钥）
**代付**：`payoutCreate`（`pay_method` 必填，不收 `channel_code`）、`payoutQuery`、`payoutBanksQuery`（可用银行）、`payoutProofQuery`（凭证）、`payoutReceiptQuery`（收据）、`payoutTestComplete`（测试单完成，仅测试密钥）
**工单**：`issueTicketCreate`、`issueTicketQuery`（独立工单密钥，`notify_url` 可选）
**回调**：`verifyPayCallback` / `verifyPayoutCallback` / `verifyIssueTicketCallback`（验签，时序安全比较；工单回复使用 `api_secret_ticket`）
**代付反查**：`decidePayoutPrecheck`（商户自己的接口里比对账号、商户单号和下单 `sign`，响应正文精确为 `approve` 或 `reject`）

各方法的请求/响应字段见 [`INTERFACES.md`](./INTERFACES.md)。方法名按各语言习惯（Java/JS/PHP 驼峰、Python 蛇形 `pay_create`、Go 导出驼峰），语义一一对应。

## 工单接入（OpenAPI 1.5.0）

在商户后台「安全中心 → OpenAPI 接入 → 工单密钥」选择正式或沙箱环境。先确保该环境已有可用的 OpenAPI 凭据，再初始化并安全保存仅显示一次的 `api_secret_ticket`。工单客户端只需服务地址、商户号、该环境的共享 `api_key` 和工单密钥。只接入支付的商户无需配置工单密钥。

建单、查询和回复回调都只用工单密钥，包括代付订单的工单。重置工单密钥后，立即更新调用端和回调接收端。重置支付凭据后，工单密钥不变，但要同步更新工单客户端的 `api_key`。

此处 1.5.0 是 OpenAPI 协议版本。接入工单前请确认所用 SDK 支持独立工单密钥，已发布的 SDK 2.3.1 仍使用旧签名，无法对接新版工单接口。

## 环境

每套 SDK 都提供两个预设基址，并支持**自定义 baseUrl 覆盖**（优先级最高，会去掉末尾斜杠）：

| 预设 | 基址 |
|------|------|
| `PRODUCTION`（正式） | **无内置默认值，必须显式传 baseUrl** |
| `SANDBOX`（测试/本地） | `http://127.0.0.1:3090/api/open/v1` |

> 正式环境地址请向你的服务商获取（形如 `https://api.<service_domain>/api/open/v1`）。SDK **不内置任何正式主机名**：选 `PRODUCTION`（默认）时必须通过 `baseUrl` 显式传入，否则构造时报错。
> 「测试密钥沙箱」可用上述正式 baseUrl + 测试密钥（测试单标记 `is_test`，不动真钱，可调 `*/test/complete`）。
>
> 代付下单 `pay_method` 必填、不收 `channel_code`。

## 快速开始（以 Node.js 为例，其余语言见各自 README）

```js
import { Client, Config, Environment } from './nodejs/src/index.js';

const client = new Client(new Config({
  merchantNo: process.env.MERCHANT_NO,
  apiKey: process.env.API_KEY,
  apiSecretPay: process.env.API_SECRET_PAY,
  apiSecretPayout: process.env.API_SECRET_PAYOUT,
  // 正式环境必须显式传 baseUrl（请向服务商获取：https://api.<service_domain>/api/open/v1）
  baseUrl: process.env.API_BASE_URL,
  // 本地联调可改用：environment: Environment.SANDBOX,
}));

// 代收下单（pay_method 必填；金额为最小单位整数，10000 = 1 元，PHP 下限 10 PHP = 100000）
const { data } = await client.payCreate({
  out_order_no: 'order-' + Date.now(),
  amount: 100000, currency: 'PHP', pay_method: 'gcash', country: 'PH',
  notify_url: 'https://merchant.example.com/api/notify/pay',
});
console.log(data.order_no, data.pay_url);
```

各语言对应的 `pay_create` / `payout_create` / `callback_verify` 可运行示例见 `<语言>/examples/`。

## 附录数据（查看 / 下载）

国家、币种、银行代码的完整参考表见 [代码表](./appendix/REFERENCE-CODES.md)，支持 [JSON](./appendix/reference-codes.json) 与 CSV（[国家](./appendix/countries.csv) / [币种](./appendix/currencies.csv) / [银行](./appendix/banks.csv)）下载。代码表包含标准字典与区域扩展，不表示商户当前已开通；实际范围以商户查询接口为准。

越南银行参考包含 [76 项公开目录](./appendix/bank-directories.csv)，现已全部关联统一的项目银行码；项目码册另保留 LIOBANK，共 77 项。发布方代码、BIN 与项目银行码分别列出，实际可用银行仍需查询接口确认。目录含银行、分支和其他机构，不应按条目数推断银行法人数量。

五语言国家/币种字典由同一份参考数据生成，客户端配置模板也在本仓库维护：

- Node.js 数据：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/nodejs/appendix/catalog.json
- PHP 数据：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/php/appendix/catalog.php
- Python 数据：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/python/appendix/catalog.py
- Go 数据：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/go/appendix/catalog.go
- Java 数据：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/java/appendix/catalog.json
- Node.js 错误码：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/nodejs/appendix/error-codes.json
- PHP 错误码：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/php/appendix/error-codes.php
- Python 错误码：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/python/appendix/error-codes.py
- Go 错误码：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/go/appendix/error-codes.go
- Java 错误码：https://raw.githubusercontent.com/bebebus/payment-openapi-sdk/main/java/appendix/error-codes.json

完整索引见 [`appendix/README.md`](./appendix/README.md)。

## 回调（验签 + 处理片段）

订单满足回调条件后（代收仅 `success`，代付/退款为终态 `success`/`failed`，工单有新回复时），服务会向你的 `notify_url` 发送 JSON 回调（`User-Agent: openapi-merchant-notify`），体内含 `event_id`、`notify_timestamp` 与 `sign`。处理要点（示例见各语言 `examples/callback_verify.*`）：

1. 读原始 body → 解析 JSON。
2. 验签：代收和退款回调用 `api_secret_pay`（退款须先判断 `refund_no` 分流），代付回调用 `api_secret_payout`，工单回复用 `api_secret_ticket`。使用**时序安全比较**，按"除 `sign` 外所有字段参与"通用计算（不硬编码字段表）。
3. 按业务单号（工单按 `reply_id`，可辅以 `event_id`）**幂等**处理（同一事件可能被回调多次）；代收入账以 `actual_amount` / `net_amount` 为准。
4. 应答：HTTP 200 + 纯文本 `success`。未返回约定的成功应答时，同一任务默认按 `1m/2m/5m/10m/30m/1h/2h/4h/8h` 退避重试，含首次在内共最多 10 次（总窗口约 15 小时 48 分钟）。

## 金额约定

所有金额为 **64 位整数（`int64`）**（= 实际金额 × 10000，例如 `10 PHP` 传 `100000`、`1.2345 USDT` 传 `12345`；严禁使用 32 位 `int32`），且须满足币种小数步长（`VND`/`IDR`/`KRW`/`JPY`/`MMK` 0 位小数须整除 `10000`，`PHP`/`CNY` 等 2 位小数须整除 `100`，`USDT` 最多 4 位小数；超精度返回 `100001`）。SDK 金额参数请用 64 位整数类型，避免浮点跨语言格式化差异。

## 签名

HMAC-SHA256 → 十六进制小写。算法与逐语言落地坑（嵌套 JSON 序列化必须对齐 JS：不转义 `/`、非 ASCII、`<>&`、`U+2028`/`U+2029`；顶层布尔归一 `true/false`；空对象 `{}` ≠ 空数组 `[]`）见 [`SIGNING.md`](./SIGNING.md)。

五套 SDK 的单测逐字节校验 [`test-vectors.json`](./test-vectors.json) 中 16 条向量的 `base` 和 `sign`，包括工单创建、查询及回复回调。运行 `node _tooling/generate-vectors.mjs` 可重算向量。

## 一次性跑全部测试

```bash
cd nodejs && node --test && cd ..
cd python && python3 -m unittest discover -s tests && cd ..
cd php    && php tests/run.php && cd ..
cd java   && bash run-tests.sh && cd ..
cd go     && go test -count=1 ./... && cd ..
```

## 安全约定

- **凭证从环境变量/配置注入**，示例与测试不含任何真实密钥（向量用合成密钥）。请勿把生产密钥提交进仓库。
- 回调验签务必用 SDK 提供的时序安全比较；验签失败一律拒绝、不回 `success`。
- 启用 IP 白名单时，出口 IP 需在商户后台登记。

## 第三方安全验证

SDK 已接入 [OpenSSF Scorecard](https://scorecard.dev/)，结果会在 GitHub Actions 中持续生成，并同步到公开报告与 Code Scanning。它属于自动化开源供应链安全评估，**不等同于独立安全公司的人工代码审计或渗透测试**。

详见 [`SECURITY-AUDIT.md`](./SECURITY-AUDIT.md)，包括公开报告、API、评估规则和当前状态；贡献流程见 [`CONTRIBUTING.md`](./CONTRIBUTING.md)。
