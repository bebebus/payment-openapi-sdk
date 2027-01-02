// SPDX-License-Identifier: MIT

// 环境预设与客户端配置。
import { URL } from 'node:url';

// [D 传输 https] 校验基址传输安全：
//  - localhost / 127.0.0.1 / ::1 放行 http（本地联调）；
//  - 其余主机强制 https://，否则拒绝（防止凭证/签名明文上链路被中间人窃取或篡改）。
// 解析失败（非法 URL）同样拒绝，给出清晰错误。
function assertSecureBaseUrl(resolved) {
  let parsed;
  try {
    parsed = new URL(resolved);
  } catch {
    throw new TypeError(`Config: baseUrl is not a valid URL: ${resolved}`);
  }
  const host = parsed.hostname;
  // URL 解析 IPv6 主机名带方括号（如 [::1]），归一去掉后再比较。
  const normalizedHost = host.replace(/^\[|\]$/g, '');
  const isLocal = normalizedHost === 'localhost' || normalizedHost === '127.0.0.1' || normalizedHost === '::1';
  if (parsed.protocol === 'https:') return;
  if (parsed.protocol === 'http:' && isLocal) return;
  throw new TypeError(
    `Config: baseUrl must use https:// for non-localhost hosts (got ${parsed.protocol}//${host}); ` +
      'plaintext http is only allowed for localhost/127.0.0.1 local debugging',
  );
}

// 预设：PRODUCTION（正式，无内置 URL）与 SANDBOX（本地联调）。
// 正式地址请向服务商获取（https://api.<service_domain>/api/open/v1），必须通过 baseUrl 显式传入。
export const Environment = Object.freeze({
  PRODUCTION: null,
  SANDBOX: 'http://127.0.0.1:3090/api/open/v1',
});

// 归一化可选语言标记（X-Lang 头）：未传/空白返回 null；禁止含回车换行防响应头注入。
function normalizeLang(lang) {
  if (lang === null || lang === undefined) return null;
  if (typeof lang !== 'string') {
    throw new TypeError('Config: lang must be a string');
  }
  const trimmed = lang.trim();
  if (!trimmed) return null;
  if (/[\r\n]/.test(trimmed)) {
    throw new TypeError('Config: lang must not contain CR or LF');
  }
  return trimmed;
}

// 客户端配置。
//  - merchantNo / apiKey：鉴权
//  - apiSecretPay：pay 类接口与代收/退款回调密钥
//  - apiSecretPayout：payout 类接口与代付回调密钥
//  - apiSecretTicket：工单请求和回复回调的独立密钥
//  - environment：Environment.PRODUCTION | Environment.SANDBOX（默认 PRODUCTION）
//  - baseUrl：显式覆盖基址（优先级高于 environment）；PRODUCTION 无内置 URL，必须显式传入
//  - timeout：单请求超时（毫秒，默认 30000）
//  - lang：可选响应语言（通过 X-Lang 请求头传递，如 'en-US'；不传默认服务端中文）
export class Config {
  constructor({
    merchantNo,
    apiKey,
    apiSecretPay,
    apiSecretPayout,
    apiSecretTicket,
    environment = Environment.PRODUCTION,
    baseUrl,
    timeout = 30000,
    lang = null,
  } = {}) {
    if (!merchantNo) throw new TypeError('Config: merchantNo is required');
    if (!apiKey) throw new TypeError('Config: apiKey is required');

    this.merchantNo = merchantNo;
    this.apiKey = apiKey;
    this.apiSecretPay = apiSecretPay ?? null;
    this.apiSecretPayout = apiSecretPayout ?? null;
    this.apiSecretTicket = apiSecretTicket ?? null;

    // baseUrl 显式覆盖优先；否则取环境预设（PRODUCTION 无内置 URL）。
    // 若最终基址为空（选了 PRODUCTION 又没传 baseUrl）→ 抛清晰错误。
    const resolved = baseUrl || environment;
    if (!resolved) {
      throw new TypeError(
        'Config: baseUrl is required: obtain the production URL from your service provider ' +
          '(e.g. https://api.<domain>/api/open/v1)',
      );
    }
    // [D 传输 https] 非 localhost 必须 https，否则拒绝（localhost 放行 http 兼容本地联调）。
    assertSecureBaseUrl(resolved);
    // 去掉末尾斜杠，避免拼接出双斜杠。
    let trimEnd = resolved.length;
    while (trimEnd > 0 && resolved.charCodeAt(trimEnd - 1) === 47) trimEnd--;
    this.baseUrl = resolved.slice(0, trimEnd);

    this.timeout = timeout;
    this.lang = normalizeLang(lang);
  }
}
