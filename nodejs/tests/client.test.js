// SPDX-License-Identifier: MIT

// 单测：客户端请求构建与信封解析（用本地 node:http 桩服务器，不依赖外网）。
import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';

import { Client } from '../src/client.js';
import { Config, Environment } from '../src/config.js';
import { ApiError, TransportError } from '../src/errors.js';
import { sign } from '../src/signer.js';

const SECRET_PAY = 'sk_pay_0123456789abcdef0123456789abcdef';
const SECRET_PAYOUT = 'sk_payout_0123456789abcdef0123456789abc';
const SECRET_TICKET = 'sk_ticket_example';

// 启动一个一次性桩服务器，回调收到的 (path, body)，并返回指定信封。
function startStub(handler) {
  return new Promise((resolveServer) => {
    const server = http.createServer((req, res) => {
      const chunks = [];
      req.on('data', (c) => chunks.push(c));
      req.on('end', () => {
        const body = JSON.parse(Buffer.concat(chunks).toString('utf8'));
        const envelope = handler(req.url, body, res, req.headers);
        if (res.writableEnded) return;
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify(envelope ?? { code: 0, message: 'ok', data: {} }));
      });
    });
    server.listen(0, '127.0.0.1', () => {
      const { port } = server.address();
      resolveServer({ server, baseUrl: `http://127.0.0.1:${port}/api/open/v1` });
    });
  });
}

function makeClient(baseUrl) {
  return new Client(
    new Config({
      merchantNo: 'M00000001',
      apiKey: 'ak_demo_key',
      apiSecretPay: SECRET_PAY,
      apiSecretPayout: SECRET_PAYOUT,
      apiSecretTicket: SECRET_TICKET,
      baseUrl,
    }),
  );
}

test('Environment 预设：PRODUCTION 无内置 URL，SANDBOX 为本地基址', () => {
  assert.equal(Environment.PRODUCTION, null);
  assert.equal(Environment.SANDBOX, 'http://127.0.0.1:3090/api/open/v1');
});

test('选 PRODUCTION 且不传 baseUrl 抛清晰错误', () => {
  assert.throws(
    () => new Config({ merchantNo: 'M', apiKey: 'k', environment: Environment.PRODUCTION }),
    (err) => {
      assert.ok(err instanceof TypeError);
      assert.match(err.message, /baseUrl is required/);
      assert.match(err.message, /service provider/);
      return true;
    },
  );
});

test('默认 environment 即 PRODUCTION：不传 baseUrl 同样抛错', () => {
  assert.throws(
    () => new Config({ merchantNo: 'M', apiKey: 'k' }),
    (err) => {
      assert.ok(err instanceof TypeError);
      assert.match(err.message, /baseUrl is required/);
      return true;
    },
  );
});

test('Config baseUrl 覆盖优先于 environment 且去除末尾斜杠', () => {
  const c = new Config({
    merchantNo: 'M',
    apiKey: 'k',
    environment: Environment.PRODUCTION,
    baseUrl: 'https://api.custom.example/api/open/v1/',
  });
  assert.equal(c.baseUrl, 'https://api.custom.example/api/open/v1');
});

test('SANDBOX 预设基址仍为 127.0.0.1', () => {
  const c = new Config({
    merchantNo: 'M',
    apiKey: 'k',
    environment: Environment.SANDBOX,
  });
  assert.equal(c.baseUrl, 'http://127.0.0.1:3090/api/open/v1');
});

test('payCreate：注入通用字段/timestamp/nonce，过滤 null，签名用 pay 密钥，命中正确 path', async () => {
  let captured = null;
  const { server, baseUrl } = await startStub((url, body) => {
    captured = { url, body };
    return { code: 0, message: 'ok', data: { order_no: 'P1', status: 'pending' } };
  });
  try {
    const client = makeClient(baseUrl);
    const { data, raw } = await client.payCreate({
      out_order_no: '202501010001',
      amount: 10000,
      currency: 'PHP',
      pay_method: 'gcash',
      country: 'PH',
      notify_url: 'https://merchant.example.com/api/notify/pay',
      return_url: null, // 应被过滤
    });

    assert.equal(captured.url, '/api/open/v1/merchant/pay/create');
    // 通用字段注入
    assert.equal(captured.body.merchant_no, 'M00000001');
    assert.equal(captured.body.api_key, 'ak_demo_key');
    assert.equal(typeof captured.body.timestamp, 'number');
    assert.equal(typeof captured.body.nonce, 'string');
    assert.ok(captured.body.nonce.length > 0);
    // null 字段被过滤
    assert.ok(!('return_url' in captured.body));
    // 签名用 pay 密钥，且对收到的（去 sign）体可复现
    const { sign: gotSign, ...rest } = captured.body;
    assert.equal(gotSign, sign(rest, SECRET_PAY));
    // 信封解析
    assert.equal(data.order_no, 'P1');
    assert.equal(raw.code, 0);
  } finally {
    server.close();
  }
});

test('groupsQuery：走 /merchant/groups/query 且用 pay 密钥', async () => {
  let captured = null;
  const { server, baseUrl } = await startStub((url, body) => {
    captured = { url, body };
    return { code: 0, message: 'ok', data: { groups: [] } };
  });
  try {
    const client = makeClient(baseUrl);
    await client.groupsQuery({ biz_type: 'pay', currency: 'PHP', country: 'PH' });
    assert.equal(captured.url, '/api/open/v1/merchant/groups/query');
    assert.equal(captured.body.biz_type, 'pay');
    const { sign: gotSign, ...rest } = captured.body;
    assert.equal(gotSign, sign(rest, SECRET_PAY));
  } finally {
    server.close();
  }
});

test('countriesQuery：走 /merchant/countries/query、仅公共字段、用 pay 密钥', async () => {
  let captured = null;
  const { server, baseUrl } = await startStub((url, body) => {
    captured = { url, body };
    return {
      code: 0,
      message: 'ok',
      data: {
        countries: [
          {
            country: 'PH',
            name: '菲律宾',
            name_i18n: { 'zh-CN': '菲律宾', 'en-US': 'Philippines' },
            currencies: ['PHP'],
          },
        ],
      },
    };
  });
  try {
    const client = makeClient(baseUrl);
    const { data } = await client.countriesQuery();
    assert.equal(captured.url, '/api/open/v1/merchant/countries/query');
    assert.deepEqual(Object.keys(captured.body).sort(), ['api_key', 'merchant_no', 'nonce', 'sign', 'timestamp']);
    const { sign: gotSign, ...rest } = captured.body;
    assert.equal(gotSign, sign(rest, SECRET_PAY));
    assert.equal(data.countries[0].name_i18n['zh-CN'], '菲律宾');
  } finally {
    server.close();
  }
});

test('payMethodsQuery：name_i18n / logo_svg 原样透传', async () => {
  const { server, baseUrl } = await startStub(() => ({
    code: 0,
    message: 'ok',
    data: {
      methods: [
        {
          pay_method: 'gcash',
          name: 'GCash',
          country: 'PH',
          currency: 'PHP',
          name_i18n: { 'zh-CN': 'GCash 钱包', 'en-US': 'GCash' },
          logo_svg: '<svg viewBox="0 0 24 24"/>',
        },
        {
          pay_method: 'trc20',
          name: 'USDT-TRC20',
          country: null,
          currency: 'USDT',
          name_i18n: { 'zh-CN': 'USDT-TRC20', 'en-US': 'USDT-TRC20' },
          logo_svg: null,
        },
      ],
    },
  }));
  try {
    const client = makeClient(baseUrl);
    const { data } = await client.payMethodsQuery();
    assert.equal(data.methods[0].name_i18n['en-US'], 'GCash');
    assert.equal(data.methods[0].logo_svg, '<svg viewBox="0 0 24 24"/>');
    assert.equal(data.methods[1].logo_svg, null);
  } finally {
    server.close();
  }
});

test('每请求 nonce 唯一', async () => {
  const seen = [];
  const { server, baseUrl } = await startStub((url, body) => {
    seen.push(body.nonce);
    return { code: 0, message: 'ok', data: {} };
  });
  try {
    const client = makeClient(baseUrl);
    await client.balanceQuery({});
    await client.balanceQuery({});
    assert.equal(seen.length, 2);
    assert.notEqual(seen[0], seen[1]);
  } finally {
    server.close();
  }
});

test('payoutCreate：签名用 payout 密钥', async () => {
  let captured = null;
  const { server, baseUrl } = await startStub((url, body) => {
    captured = body;
    return { code: 0, message: 'ok', data: { payout_no: 'W1', status: 'pending' } };
  });
  try {
    const client = makeClient(baseUrl);
    const created = await client.payoutCreate({
      out_payout_no: 'WD1',
      amount: 100000,
      currency: 'PHP',
      pay_method: 'bank',
      country: 'PH',
      notify_url: 'https://m.example.com/cb',
      account_no: '1234567890',
      account_name: 'San Zhang',
      bank_code: 'BDO',
    });
    const { sign: gotSign, ...rest } = captured;
    assert.equal(gotSign, sign(rest, SECRET_PAYOUT));
    assert.equal(created.sign, gotSign);
    // 用 pay 密钥应当对不上
    assert.notEqual(gotSign, sign(rest, SECRET_PAY));
  } finally {
    server.close();
  }
});

test('payoutReceiptQuery：inline 以整数 1/0 发送', async () => {
  const bodies = [];
  const { server, baseUrl } = await startStub((url, body) => {
    bodies.push(body);
    return { code: 0, message: 'ok', data: {} };
  });
  try {
    const client = makeClient(baseUrl);
    await client.payoutReceiptQuery({ payout_no: 'W1', inline: true });
    await client.payoutReceiptQuery({ payout_no: 'W1', inline: false });
    await client.payoutReceiptQuery({ payout_no: 'W1' }); // 省略
    assert.equal(bodies[0].inline, 1);
    assert.strictEqual(bodies[0].inline === true, false); // 不是布尔
    assert.equal(bodies[1].inline, 0);
    assert.ok(!('inline' in bodies[2]));
  } finally {
    server.close();
  }
});

test('code !== 0 抛 ApiError，携带 code/message/data/raw', async () => {
  const { server, baseUrl } = await startStub(() => ({
    code: 100104,
    message: '签名错误',
    data: { missing_fields: ['x'] },
  }));
  try {
    const client = makeClient(baseUrl);
    await assert.rejects(
      () => client.payQuery({ out_order_no: 'x' }),
      (err) => {
        assert.ok(err instanceof ApiError);
        assert.equal(err.code, 100104);
        assert.equal(err.message, '签名错误');
        assert.deepEqual(err.data, { missing_fields: ['x'] });
        assert.equal(err.raw.code, 100104);
        return true;
      },
    );
  } finally {
    server.close();
  }
});

test('HTTP 非 2xx 抛 TransportError', async () => {
  const { server, baseUrl } = await startStub((url, body, res) => {
    res.writeHead(500, { 'Content-Type': 'text/plain' });
    res.end('boom');
  });
  try {
    const client = makeClient(baseUrl);
    await assert.rejects(
      () => client.balanceQuery({}),
      (err) => {
        assert.ok(err instanceof TransportError);
        assert.equal(err.statusCode, 500);
        assert.equal(err.body, 'boom');
        return true;
      },
    );
  } finally {
    server.close();
  }
});

test('响应非合法 JSON 抛 TransportError', async () => {
  const { server, baseUrl } = await startStub((url, body, res) => {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end('not-json');
  });
  try {
    const client = makeClient(baseUrl);
    await assert.rejects(() => client.payMethodsQuery({}), TransportError);
  } finally {
    server.close();
  }
});

test('全部签名业务端点方法均存在', () => {
  const client = makeClient('http://127.0.0.1:1/api/open/v1');
  const methods = [
    'payCreate',
    'payQuery',
    'payMethodsQuery',
    'countriesQuery',
    'groupsQuery',
    'balanceQuery',
    'payTestComplete',
    'payoutCreate',
    'payoutQuery',
    'payoutBanksQuery',
    'payoutProofQuery',
    'payoutReceiptQuery',
    'payoutTestComplete',
    'issueTicketCreate',
    'issueTicketQuery',
    'verifyIssueTicketCallback',
  ];
  for (const m of methods) {
    assert.equal(typeof client[m], 'function', `missing method ${m}`);
  }
});

test('调用 pay 类端点但未配 apiSecretPay 抛 TypeError', async () => {
  const client = new Client(
    new Config({ merchantNo: 'M', apiKey: 'k', apiSecretPayout: SECRET_PAYOUT, baseUrl: 'http://127.0.0.1:1/x' }),
  );
  await assert.rejects(() => client.payCreate({ out_order_no: 'x', amount: 1 }), TypeError);
});

test('issueTicketCreate / issueTicketQuery：命中工单路径、用独立工单密钥、回复回调验签', async () => {
  const seen = [];
  const { server, baseUrl } = await startStub((url, body) => {
    seen.push({ url, body });
    if (url.endsWith('/create')) {
      return { code: 0, message: 'ok', data: { ticket_no: 'TK1', order_no: 'P1', order_type: 'pay' } };
    }
    return { code: 0, message: 'ok', data: { ticket_no: 'TK1', status: 'replied', replies: [] } };
  });
  try {
    const client = makeClient(baseUrl);
    const created = await client.issueTicketCreate({
      order_no: 'P1',
      content: '用户已付款',
      notify_url: 'https://m.example.com/ticket-cb',
    });
    assert.equal(seen[0].url, '/api/open/v1/merchant/issue-ticket/create');
    const { sign: createSign, ...createRest } = seen[0].body;
    assert.equal(createSign, sign(createRest, SECRET_TICKET));
    assert.equal(created.data.ticket_no, 'TK1');

    const queried = await client.issueTicketQuery({ ticket_no: 'TK1' });
    assert.equal(seen[1].url, '/api/open/v1/merchant/issue-ticket/query');
    const { sign: querySign, ...queryRest } = seen[1].body;
    assert.equal(querySign, sign(queryRest, SECRET_TICKET));
    assert.equal(queried.data.status, 'replied');

    const cb = {
      merchant_no: 'M00000001',
      ticket_no: 'TK1',
      order_no: 'W1',
      order_type: 'payout',
      status: 'replied',
      content: '渠道已核实',
    };
    cb.sign = sign(cb, SECRET_TICKET);
    assert.equal(client.verifyIssueTicketCallback(cb), true);
    assert.equal(client.verifyPayCallback(cb), false);
    assert.equal(client.verifyIssueTicketCallback({ ...cb, sign: sign(cb, SECRET_PAY) }), false);
    assert.equal(client.verifyIssueTicketCallback({ ...cb, sign: sign(cb, SECRET_PAYOUT) }), false);
    assert.equal(client.verifyIssueTicketCallback({ ...cb, content: '被篡改' }), false);
  } finally {
    server.close();
  }
});

test('工单客户端只需工单密钥，缺少工单密钥时在本地拒绝', async () => {
  const seen = [];
  const { server, baseUrl } = await startStub((_url, body) => {
    seen.push(body);
  });
  try {
    const common = { merchantNo: 'M1', apiKey: 'shared', baseUrl };
    const client = new Client(new Config({ ...common, apiSecretTicket: SECRET_TICKET }));
    const reply = { ticket_no: 'WO1', reply_id: 1 };
    reply.sign = sign(reply, SECRET_TICKET);
    await client.issueTicketCreate({ order_no: 'W1' });
    await client.issueTicketQuery({ ticket_no: 'WO1' });
    assert.equal(client.verifyIssueTicketCallback(reply), true);
    assert.equal(seen.length, 2);
    for (const body of seen) {
      assert.equal(body.api_key, 'shared');
      assert.equal(body.sign, sign(body, SECRET_TICKET));
    }
    await assert.rejects(client.balanceQuery({}), /apiSecretPay/);
    await assert.rejects(client.payoutQuery({}), /apiSecretPayout/);
    for (const apiSecretTicket of [undefined, '', '   ']) {
      const payment = new Client(
        new Config({ ...common, apiSecretPay: SECRET_PAY, apiSecretPayout: SECRET_PAYOUT, apiSecretTicket }),
      );
      await assert.rejects(payment.issueTicketCreate({ order_no: 'P1' }), /apiSecretTicket/);
      await assert.rejects(payment.issueTicketQuery({ ticket_no: 'WO1' }), /apiSecretTicket/);
      assert.throws(() => payment.verifyIssueTicketCallback(reply), /apiSecretTicket/);
    }
    assert.equal(seen.length, 2);
  } finally {
    server.close();
  }
});

test('payoutReceiptQuery：inline 字符串 "0"/"false" 归一为 0，"1"/"true" 归一为 1', async () => {
  const bodies = [];
  const { server, baseUrl } = await startStub((url, body) => {
    bodies.push(body);
    return { code: 0, message: 'ok', data: {} };
  });
  try {
    const client = makeClient(baseUrl);
    await client.payoutReceiptQuery({ payout_no: 'W1', inline: '0' });
    await client.payoutReceiptQuery({ payout_no: 'W1', inline: 'false' });
    await client.payoutReceiptQuery({ payout_no: 'W1', inline: '1' });
    await client.payoutReceiptQuery({ payout_no: 'W1', inline: 'true' });
    assert.equal(bodies[0].inline, 0);
    assert.equal(bodies[1].inline, 0);
    assert.equal(bodies[2].inline, 1);
    assert.equal(bodies[3].inline, 1);
  } finally {
    server.close();
  }
});

test('HTTP 503/500 携带业务错误信封（300304/300302）抛 ApiError 并保留 statusCode', async () => {
  const { server, baseUrl } = await startStub((url, body, res) => {
    if (body.out_order_no === 'retry-503') {
      res.writeHead(503, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ code: 300304, message: 'temporarily unavailable', data: null }));
      return;
    }
    res.writeHead(500, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ code: 300302, message: 'order data unavailable', data: null }));
  });
  try {
    const client = makeClient(baseUrl);
    await assert.rejects(
      () =>
        client.payCreate({
          out_order_no: 'retry-503',
          amount: 10000,
          currency: 'PHP',
          pay_method: 'gcash',
          notify_url: 'https://m.example.com/cb',
        }),
      (err) => {
        assert.ok(err instanceof ApiError);
        assert.equal(err.code, 300304);
        assert.equal(err.statusCode, 503);
        return true;
      },
    );
    await assert.rejects(
      () =>
        client.payCreate({
          out_order_no: 'err-500',
          amount: 10000,
          currency: 'PHP',
          pay_method: 'gcash',
          notify_url: 'https://m.example.com/cb',
        }),
      (err) => {
        assert.ok(err instanceof ApiError);
        assert.equal(err.code, 300302);
        assert.equal(err.statusCode, 500);
        return true;
      },
    );
  } finally {
    server.close();
  }
});

test('畸形信封（{} / [] / code=null / HTTP 500+code=0）抛 TransportError 且携带 requestSign', async () => {
  let lastSign = null;
  let mode = 'emptyObj';
  const { server, baseUrl } = await startStub((url, body, res) => {
    lastSign = body.sign;
    if (mode === 'emptyObj') {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end('{}');
    } else if (mode === 'array') {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end('[]');
    } else if (mode === 'nullCode') {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end('{"code":null,"message":"bad"}');
    } else if (mode === 'http500ZeroCode') {
      res.writeHead(500, { 'Content-Type': 'application/json' });
      res.end('{"code":0,"message":"ok","data":{}}');
    }
  });
  try {
    const client = makeClient(baseUrl);
    for (const m of ['emptyObj', 'array', 'nullCode', 'http500ZeroCode']) {
      mode = m;
      await assert.rejects(
        () => client.balanceQuery({}),
        (err) => {
          assert.ok(err instanceof TransportError, `mode=${m} should throw TransportError`);
          assert.equal(err.requestSign, lastSign);
          return true;
        },
      );
    }
  } finally {
    server.close();
  }
});

test('纯空白密钥调用 verifyPayCallback / payCreate 抛 TypeError', async () => {
  const client = new Client(
    new Config({
      merchantNo: 'M',
      apiKey: 'k',
      apiSecretPay: '   ',
      apiSecretPayout: SECRET_PAYOUT,
      baseUrl: 'http://127.0.0.1:1/x',
    }),
  );
  assert.throws(() => client.verifyPayCallback({ sign: 'a'.repeat(64) }), TypeError);
  await assert.rejects(() => client.payCreate({ out_order_no: 'x', amount: 1 }), TypeError);
});

test('Config.lang：发送 X-Lang 请求头、空白忽略、非法类型或 CRLF 抛 TypeError', async () => {
  assert.throws(
    () => new Config({ merchantNo: 'M', apiKey: 'k', environment: Environment.SANDBOX, lang: 123 }),
    TypeError,
  );
  assert.throws(
    () => new Config({ merchantNo: 'M', apiKey: 'k', environment: Environment.SANDBOX, lang: 'en-US\r\nX-Bad: 1' }),
    TypeError,
  );
  const blankCfg = new Config({ merchantNo: 'M', apiKey: 'k', environment: Environment.SANDBOX, lang: '   ' });
  assert.equal(blankCfg.lang, null);

  let capturedHeaders = null;
  const { server, baseUrl } = await startStub((_url, _body, _res, headers) => {
    capturedHeaders = headers;
    return { code: 0, message: 'ok', data: {} };
  });
  try {
    const defaultClient = makeClient(baseUrl);
    await defaultClient.balanceQuery({});
    assert.equal(capturedHeaders['x-lang'], undefined);

    const enClient = new Client(
      new Config({
        merchantNo: 'M00000001',
        apiKey: 'ak_demo_key',
        apiSecretPay: SECRET_PAY,
        baseUrl,
        lang: ' en-US ',
      }),
    );
    await enClient.balanceQuery({});
    assert.equal(capturedHeaders['x-lang'], 'en-US');
  } finally {
    server.close();
  }
});
