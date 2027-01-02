// SPDX-License-Identifier: MIT

// 跨语言签名「标准答案」向量生成器（自包含，零外部依赖）。
//
// 产出一组确定的 (payload, base, sign) 向量，作为 PHP / Python / Java / Go / Node 五套
// SDK 单元测试的共同锚点——任一语言的签名器复现不出这里的 base 与 sign，即说明它与
// 服务端不一致（签名是整套 SDK 唯一「一个字节都不能错」的部分）。
//
// 本文件内置的算法实现即服务端权威签名算法（HMAC-SHA256 → hex 小写，规则见 SIGNING.md），
// 并已通过对真实服务端的端到端联调验证。
//
// 运行：node _tooling/generate-vectors.mjs   （在仓库根目录下）

import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const OUT = path.resolve(__dirname, '..', 'test-vectors.json');

// --- 权威算法实现 ---
function stableStringify(value) {
  if (value === null) return 'null';
  if (typeof value !== 'object') return JSON.stringify(value);
  if (Array.isArray(value)) return '[' + value.map(stableStringify).join(',') + ']';
  const keys = Object.keys(value).sort();
  return '{' + keys.map((k) => JSON.stringify(k) + ':' + stableStringify(value[k])).join(',') + '}';
}
function signValue(v) {
  if (v === null || v === undefined) return 'null';
  if (typeof v === 'object') return stableStringify(v);
  return String(v);
}
function buildBase(data, secret) {
  const keys = Object.keys(data).filter((k) => k !== 'sign' && data[k] != null).sort();
  return keys.map((k) => `${k}=${signValue(data[k])}`).join('&') + `&secret=${secret}`;
}
function hmac(base, secret) {
  return crypto.createHmac('sha256', secret).update(base, 'utf8').digest('hex');
}

const SECRET = 'sk_test_0123456789abcdef0123456789abcdef'; // 合成密钥，非任何真实凭证

const TICKET_SECRET = 'sk_test_ticket_0123456789abcdef0123456789abcdef';

// 向量集合：覆盖标量 / 排序 / null 跳过 / sign 排除 / 嵌套对象 / 数组 / 布尔与整数 /
// Unicode 与特殊字符转义（最致命的跨语言坑）/ 深层嵌套 / 空容器 / 真实代收代付载荷。
const VECTORS = [
  {
    name: 'pay_create_scalars',
    desc: '代收下单纯标量：校验 key 升序、整数 String() 形态、HMAC 输出',
    secret: SECRET,
    payload: {
      merchant_no: 'M00000001', api_key: 'ak_demo_key', timestamp: 1736073600,
      out_order_no: '202501010001', amount: 10000, currency: 'PHP',
      pay_method: 'gcash', country: 'PH', notify_url: 'https://merchant.example.com/api/notify/pay',
    },
  },
  {
    name: 'extra_nested_object',
    desc: 'extra.customer 嵌套对象：故意乱序，序列化后 key 递归升序、紧凑无空格',
    secret: SECRET,
    payload: {
      api_key: 'k', timestamp: 1,
      extra: { customer: { phone: '0900', email: 'a@b.com', first_name: 'San', last_name: 'Zhang' } },
    },
  },
  {
    name: 'null_skipped',
    desc: 'null 值字段不参与签名（与服务端 != null 过滤一致）',
    secret: SECRET,
    payload: { a: '1', b: null, c: null, d: '4', amount: 500 },
  },
  {
    name: 'sign_field_excluded',
    desc: 'sign 字段本身永不参与签名',
    secret: SECRET,
    payload: { a: '1', amount: 2, sign: 'should_be_ignored' },
  },
  {
    name: 'unicode_and_special_chars',
    desc: '最致命跨语言坑：嵌套字符串的 JSON 转义须对齐 JS（不转义 / 非ASCII <>& ，转义 " \\ 与控制字符）；顶层字符串用原始 String() 不加引号不转义',
    secret: SECRET,
    payload: {
      subject: '订单/支付 <A&B>', // 顶层字符串：原样 String()，含中文/斜杠/尖括号/&
      notify_url: 'https://m.example.com/cb?a=1&b=2', // 顶层字符串含 & 与 =（与服务端同样不转义，验签自洽）
      extra: { note: '中文"<>&/\\\n\t末', tag: 'plain' }, // 嵌套字符串：须 JSON 转义且与 JS 一致
    },
  },
  {
    name: 'array_values',
    desc: '数组字段：标量数组与对象数组，元素保序、对象内 key 升序',
    secret: SECRET,
    payload: {
      api_key: 'k', timestamp: 2,
      tags: ['b', 'a', 'c'],
      items: [{ z: 1, a: 2 }, { c: 3, b: 4 }],
    },
  },
  {
    name: 'boolean_and_int_toplevel',
    desc: '顶层布尔/整数强转：各语言须归一 true→"true" false→"false" 0→"0"（防 PHP (string)true="1"、Python str(True)="True"）',
    secret: SECRET,
    payload: { api_key: 'k', inline: true, disabled: false, count: 0, amount: 12345 },
  },
  {
    name: 'payout_create_bank',
    desc: '代付下单（银行类）真实载荷',
    secret: SECRET,
    payload: {
      merchant_no: 'M00000001', api_key: 'ak_demo_key', timestamp: 1736073600,
      out_payout_no: 'WD202501010001', amount: 100000, currency: 'PHP', pay_method: 'bank',
      country: 'PH', notify_url: 'https://merchant.example.com/api/notify/payout',
      account_name: 'San Zhang', account_no: '1234567890', bank_code: 'BDO',
    },
  },
  {
    name: 'single_field',
    desc: '最小载荷：单字段 + secret 收尾',
    secret: SECRET,
    payload: { amount: 1 },
  },
  {
    name: 'deep_nested',
    desc: '深层嵌套：对象套数组套对象，含嵌套整数与非ASCII',
    secret: SECRET,
    payload: { api_key: 'k', extra: { a: { z: [{ y: 1, x: 2 }], m: '中' } } },
  },
  {
    name: 'empty_and_nested_containers',
    desc: '空对象 {} 与空数组 [] 的区分：顶层空对象 extra={}，嵌套空对象 a={}、嵌套空数组 b=[]、非空数组 c=[1]（钉死 PHP 等语言的 object/list 边界，防空对象签名分叉）',
    secret: SECRET,
    payload: { api_key: 'k', extra: {}, meta: { a: {}, b: [], c: [1] } },
  },
  {
    name: 'empty_string_and_nested_null',
    desc: '空字符串与嵌套 null：顶层空字符串 "" 保留（拼为 remark=）、顶层 null 跳过，嵌套对象/数组中的 "" 与 null 均原样保留',
    secret: SECRET,
    payload: {
      api_key: 'k',
      ignored: null,
      remark: '',
      extra: { empty: '', keep_null: null, arr: [null, ''] },
    },
  },
  {
    name: 'unicode_line_terminators',
    desc: 'U+2028 / U+2029 行分隔符：嵌套 JSON 必须原样 UTF-8 输出，不得转义为 \\u2028 / \\u2029（防 PHP 漏 JSON_UNESCAPED_LINE_TERMINATORS 或 Go 误用 encoding/json 导致签名分叉）',
    secret: SECRET,
    payload: {
      api_key: 'k',
      subject: 'line\u2028sep\u2029top',
      extra: { text: 'a\u2028b\u2029c' },
    },
  },
  {
    name: 'issue_ticket_create',
    desc: '商户用共享 API Key 与独立工单密钥为代付单创建工单',
    secret: TICKET_SECRET,
    payload: {
      merchant_no: 'M00000001', api_key: 'ak_demo_key', timestamp: 1736073600,
      nonce: 'demo-create-001', order_no: 'W202501010001', out_ticket_no: 'TKT001',
      content: '请核实到账情况', notify_url: 'https://merchant.example.com/api/notify/ticket',
    },
  },
  {
    name: 'issue_ticket_query',
    desc: '查询工单仅使用工单密钥',
    secret: TICKET_SECRET,
    payload: {
      merchant_no: 'M00000001', api_key: 'ak_demo_key', timestamp: 1736073601,
      nonce: 'demo-query-001', ticket_no: 'WO202501010001',
    },
  },
  {
    name: 'issue_ticket_reply',
    desc: '代付单的工单回复回调仍使用工单密钥',
    secret: TICKET_SECRET,
    payload: {
      event_id: 'evt_ticket_reply_3', notify_timestamp: 1736073900, merchant_no: 'M00000001',
      ticket_no: 'WO202501010001', reply_id: 3, order_no: 'W202501010001',
      order_type: 'payout', status: 'replied', content: '已核实到账',
    },
  },
];

const vectors = VECTORS.map((v) => {
  const base = buildBase(v.payload, v.secret);
  const out = { name: v.name, desc: v.desc, secret: v.secret, payload: v.payload };
  out.base = base;
  out.sign = hmac(base, v.secret);
  return out;
});

const doc = {
  _comment:
    '跨语言签名标准答案向量。由 _tooling/generate-vectors.mjs 生成（算法即服务端权威签名算法，见 SIGNING.md）。' +
    '各语言 SDK 单测须对每个向量复现 base 与 sign（HMAC-SHA256 hex 小写）。',
  algorithm: {
    filter: '排除 key==="sign"，且跳过值为 null/undefined 的字段',
    sort: 'key 按 ASCII/码点升序',
    value: '顶层标量用 String(v)（无引号）；object/array 用稳定 JSON 序列化（key 递归升序、紧凑无空格、嵌套标量用 JSON.stringify 带引号）',
    json_escape: '嵌套 JSON 序列化须对齐 JS JSON.stringify：不转义 / ，不转义非 ASCII（含 U+2028/U+2029），不做 HTML(<>&) 转义；转义 " \\ 及控制字符(\\b\\f\\n\\r\\t 与其余 \\u00XX)',
    boolean: '布尔统一序列化为 true/false（顶层强转也须如此，勿用各语言默认 cast）',
    join: 'key=value 用 & 连接，末尾追加 &secret=<secret>',
    hmac: 'HMAC-SHA256(base, key=secret)，输出十六进制小写',
    secret: 'pay 类接口/回调用 api_secret_pay；payout 类用 api_secret_payout；工单请求与回复回调用 api_secret_ticket',
  },
  vectors,
};
fs.writeFileSync(OUT, JSON.stringify(doc, null, 2) + '\n', 'utf8');
console.log(`已写出 ${vectors.length} 个向量到 ${OUT}`);
