<?php
// SPDX-License-Identifier: MIT

declare(strict_types=1);

/**
 * 零依赖测试 runner（禁 PHPUnit）。
 *
 * 跑法：php tests/run.php
 * 退出码 0 = 全绿；非 0 = 有失败。
 *
 * 覆盖：
 *  (a) 读取 ../../test-vectors.json，对每个向量断言 buildSignBase == base 且 sign == sign；
 *  (b) 回调验签正例（pay/payout/ticket）+ 篡改一字节的反例；
 *  (c) 若干边界单测（null 跳过、布尔归一、inline 1/0、自定义基址、信封解析与异常）。
 */

require __DIR__ . '/../autoload.php';

use Merchant\Openapi\Client;
use Merchant\Openapi\Config;
use Merchant\Openapi\Environment;
use Merchant\Openapi\Exception\ApiException;
use Merchant\Openapi\Exception\TransportException;
use Merchant\Openapi\PayoutPrecheck;
use Merchant\Openapi\Signer;

/* ---------------------------- 轻量断言框架 ---------------------------- */

$passed = 0;
$failed = 0;
$failures = [];

/**
 * @param mixed $expected
 * @param mixed $actual
 */
function check(string $name, $expected, $actual): void
{
    global $passed, $failed, $failures;
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $failed++;
    $failures[] = sprintf(
        "FAIL: %s\n  expected: %s\n  actual:   %s",
        $name,
        var_export($expected, true),
        var_export($actual, true)
    );
}

function checkTrue(string $name, bool $cond): void
{
    check($name, true, $cond);
}

function checkFalse(string $name, bool $cond): void
{
    check($name, false, $cond);
}

/* ---------------------------- (a) 向量复现 ---------------------------- */

$vectorsPath = __DIR__ . '/../../test-vectors.json';
if (!is_file($vectorsPath)) {
    fwrite(STDERR, "找不到向量文件: $vectorsPath\n");
    exit(2);
}

$raw = file_get_contents($vectorsPath);
if ($raw === false) {
    fwrite(STDERR, "读取向量文件失败\n");
    exit(2);
}

// 按「对象」解码（不传 true）：JSON {} → stdClass、JSON [] → array，
// 才能区分空对象 {} 与空数组 []（assoc 解码会把 {} 塌成 []，致空对象签名分叉）。
$doc = json_decode($raw);
if (!is_object($doc) || !isset($doc->vectors) || !is_array($doc->vectors)) {
    fwrite(STDERR, "向量文件格式异常\n");
    exit(2);
}

$vectorCount = 0;
foreach ($doc->vectors as $vec) {
    $vectorCount++;
    $vname = (string) ($vec->name ?? 'unnamed');
    $secret = (string) $vec->secret;
    // 顶层 stdClass → 关联数组（嵌套对象保持 stdClass、嵌套数组保持 array）
    $payload = (array) $vec->payload;

    $base = Signer::buildSignBase($payload, $secret);
    $sign = Signer::sign($payload, $secret);

    check("vector[$vname] base", $vec->base, $base);
    check("vector[$vname] sign", $vec->sign, $sign);
}

echo "已加载向量数: $vectorCount\n";

/* ---------------------------- (b) 回调验签 ---------------------------- */

$paySecret = 'sk_test_pay_secret_aaaaaaaaaaaaaaaa';
$payoutSecret = 'sk_test_payout_secret_bbbbbbbbbbbb';
$ticketSecret = 'sk_test_ticket_secret_cccccccccccc';

// 代收回调：构造一段无 sign 的载荷，自己算 sign 塞回去，应验签通过
$payCallback = [
    'merchant_no' => 'M00000001',
    'order_no' => 'P202501010001',
    'out_order_no' => '202501010001',
    'amount' => 10000,
    'actual_amount' => 10000,
    'fee_amount' => 180,
    'net_amount' => 9820,
    'currency' => 'PHP',
    'status' => 'success',
    'channel_order_no' => null,
    'paid_at' => '2025-01-01T08:00:00+08:00',
];
$payCallback['sign'] = Signer::sign($payCallback, $paySecret);

checkTrue('callback pay 正例 verifyCallback', Signer::verifyCallback($payCallback, $paySecret));

// 通过 Client 便捷方法验签（密钥取自 Config）
$cfg = new Config('M00000001', 'ak_demo_key', $paySecret, $payoutSecret, Environment::SANDBOX, apiSecretTicket: $ticketSecret);
$client = new Client($cfg);
checkTrue('callback pay 正例 client->verifyPayCallback', $client->verifyPayCallback($payCallback));

// 反例：篡改一字节（amount 末位 0→1），sign 不变，应验签失败
$tampered = $payCallback;
$tampered['amount'] = 10001;
checkFalse('callback pay 反例（篡改 amount 一字节）', Signer::verifyCallback($tampered, $paySecret));

// 反例：篡改 sign 本身一个十六进制字符
$tamperedSign = $payCallback;
$s = $tamperedSign['sign'];
$lastChar = substr($s, -1);
$tamperedSign['sign'] = substr($s, 0, -1) . ($lastChar === 'a' ? 'b' : 'a');
checkFalse('callback pay 反例（篡改 sign 一字节）', Signer::verifyCallback($tamperedSign, $paySecret));

// 反例：用错密钥（payout 密钥验代收回调）
checkFalse('callback pay 反例（错用 payout 密钥）', Signer::verifyCallback($payCallback, $payoutSecret));

// 反例：缺 sign 字段
$noSign = $payCallback;
unset($noSign['sign']);
checkFalse('callback 反例（缺 sign 字段）', Signer::verifyCallback($noSign, $paySecret));

// 代付回调正例
$payoutCallback = [
    'merchant_no' => 'M00000001',
    'payout_no' => 'W202501010001',
    'out_payout_no' => 'WD202501010001',
    'amount' => 100000,
    'currency' => 'PHP',
    'status' => 'success',
    'fee_amount' => 500,
    'channel_order_no' => null,
    'finished_at' => '2025-01-01T08:05:00+08:00',
    'failed_reason' => null,
];
$payoutCallback['sign'] = Signer::sign($payoutCallback, $payoutSecret);
checkTrue('callback payout 正例 verifyCallback', Signer::verifyCallback($payoutCallback, $payoutSecret));
checkTrue('callback payout 正例 client->verifyPayoutCallback', $client->verifyPayoutCallback($payoutCallback));

$payoutTampered = $payoutCallback;
$payoutTampered['status'] = 'failed';
checkFalse('callback payout 反例（篡改 status）', Signer::verifyCallback($payoutTampered, $payoutSecret));

/* ---------------------------- (c) 边界单测 ---------------------------- */

// 布尔顶层归一：true→"true" false→"false"（防 PHP (string)true=="1"）
check(
    'scalar bool 归一',
    'a=true&b=false&secret=s',
    Signer::buildSignBase(['a' => true, 'b' => false], 's')
);

// null 跳过 + sign 跳过
check(
    'null/sign 跳过',
    'a=1&secret=s',
    Signer::buildSignBase(['a' => '1', 'b' => null, 'sign' => 'x'], 's')
);

// 整数顶层
check('整数顶层', 'n=10000&secret=s', Signer::buildSignBase(['n' => 10000], 's'));

// 空对象（stdClass）→ {}，与空数组 [] → [] 区分（HIGH 项回归）
check('空对象 stdClass → {}', 'extra={}&secret=s', Signer::buildSignBase(['extra' => new \stdClass()], 's'));
check('空数组 [] → []', 'extra=[]&secret=s', Signer::buildSignBase(['extra' => []], 's'));
check(
    '嵌套空对象/空数组',
    'm={"a":{},"b":[]}&secret=s',
    Signer::buildSignBase(['m' => (object) ['a' => new \stdClass(), 'b' => []]], 's')
);

// 自定义 baseUrl 覆盖 Environment（即使选 PRODUCTION，传了 baseUrl 即生效并去尾斜杠）
$cfgCustom = new Config('M', 'k', 'p', 'q', Environment::PRODUCTION, 'https://api.agent.example.com/api/open/v1/');
check('自定义 baseUrl 覆盖（去尾斜杠）', 'https://api.agent.example.com/api/open/v1', $cfgCustom->baseUrl);

// PRODUCTION 无内置地址：不传 baseUrl 必须抛清晰错误（正式地址按上级代理专有域名派生）
$prodThrew = false;
try {
    new Config('M', 'k', 'p', 'q', Environment::PRODUCTION);
} catch (\InvalidArgumentException $e) {
    $prodThrew = true;
    checkTrue('PRODUCTION 缺 baseUrl 错误含提示', str_contains($e->getMessage(), 'baseUrl is required'));
}
checkTrue('PRODUCTION 缺 baseUrl 抛 InvalidArgumentException', $prodThrew);

// SANDBOX 预设仍内置本地基址
$cfgSand = new Config('M', 'k', 'p', 'q', Environment::SANDBOX);
check('SANDBOX 基址', 'http://127.0.0.1:3090/api/open/v1', $cfgSand->baseUrl);

/* ---- 用注入的 HTTP 桩验证：请求构建（通用字段/nonce/签名/null 过滤）+ 信封解析 + 密钥选择 ---- */

// 捕获最近一次发出的请求体
$captured = ['url' => null, 'body' => null];
$stub = function (string $url, string $json, int $timeout) use (&$captured): array {
    $captured['url'] = $url;
    $captured['body'] = json_decode($json, true);
    return ['status' => 200, 'body' => json_encode(['code' => 0, 'message' => 'ok', 'data' => ['echo' => true]])];
};

$stubClient = new Client(
    new Config('M00000001', 'ak_demo_key', $paySecret, $payoutSecret, Environment::SANDBOX, apiSecretTicket: $ticketSecret),
    $stub
);

// pay/create：null 字段不应进入请求体；通用字段齐全；sign 用 pay 密钥
$data = $stubClient->payCreate([
    'out_order_no' => '202501010001',
    'amount' => 10000,
    'currency' => 'PHP',
    'pay_method' => 'gcash',
    'country' => 'PH',
    'notify_url' => 'https://merchant.example.com/api/notify/pay',
    'return_url' => null, // 应被过滤
    'subject' => null,    // 应被过滤
]);

check('stub payCreate 返回 data', ['echo' => true], $data);
check('stub payCreate URL', 'http://127.0.0.1:3090/api/open/v1/merchant/pay/create', $captured['url']);
checkTrue('stub 通用字段 merchant_no', $captured['body']['merchant_no'] === 'M00000001');
checkTrue('stub 通用字段 api_key', $captured['body']['api_key'] === 'ak_demo_key');
checkTrue('stub 通用字段 timestamp 是整数', is_int($captured['body']['timestamp']));
checkTrue('stub 通用字段 nonce 存在且非空', is_string($captured['body']['nonce']) && $captured['body']['nonce'] !== '');
checkTrue('stub 含 sign', isset($captured['body']['sign']) && is_string($captured['body']['sign']));
checkFalse('stub null 字段 return_url 被过滤', array_key_exists('return_url', $captured['body']));
checkFalse('stub null 字段 subject 被过滤', array_key_exists('subject', $captured['body']));

// 验证 sign 确实用 pay 密钥算（拿请求体去掉 sign 自算应一致）
$bodyNoSign = $captured['body'];
$receivedSign = $bodyNoSign['sign'];
unset($bodyNoSign['sign']);
check('stub payCreate sign 用 pay 密钥', Signer::sign($bodyNoSign, $paySecret), $receivedSign);

$stubClient->groupsQuery(['biz_type' => 'pay', 'currency' => 'PHP', 'country' => 'PH']);
check('stub groupsQuery URL', 'http://127.0.0.1:3090/api/open/v1/merchant/groups/query', $captured['url']);
$groupsBody = $captured['body'];
$groupsSign = $groupsBody['sign'];
unset($groupsBody['sign']);
check('stub groupsQuery sign 用 pay 密钥', Signer::sign($groupsBody, $paySecret), $groupsSign);

$stubClient->countriesQuery();
check('stub countriesQuery URL', 'http://127.0.0.1:3090/api/open/v1/merchant/countries/query', $captured['url']);
$ctBody = $captured['body'];
$ctSign = $ctBody['sign'];
unset($ctBody['sign']);
check('stub countriesQuery sign 用 pay 密钥', Signer::sign($ctBody, $paySecret), $ctSign);
$ctKeys = array_keys($captured['body']);
sort($ctKeys);
check('countriesQuery 仅公共字段', ['api_key', 'merchant_no', 'nonce', 'sign', 'timestamp'], $ctKeys);

// 其余接口逐一验证目标路径及密钥类型，避免跨语言端点映射或密钥选择回归。
foreach ([
    ['payMethodsQuery', '/merchant/pay-methods/query', $paySecret],
    ['balanceQuery', '/merchant/balance/query', $paySecret],
    ['payTestComplete', '/merchant/pay/test/complete', $paySecret],
    ['issueTicketCreate', '/merchant/issue-ticket/create', $ticketSecret],
    ['issueTicketQuery', '/merchant/issue-ticket/query', $ticketSecret],
    ['payoutQuery', '/merchant/payout/query', $payoutSecret],
    ['payoutBanksQuery', '/merchant/payout/banks/query', $payoutSecret],
    ['payoutProofQuery', '/merchant/payout/proof/query', $payoutSecret],
    ['payoutTestComplete', '/merchant/payout/test/complete', $payoutSecret],
] as [$method, $path, $secret]) {
    $stubClient->$method(['sample' => 'value']);
    check("$method 路径", 'http://127.0.0.1:3090/api/open/v1' . $path, $captured['url']);
    $payload = $captured['body'];
    $signature = $payload['sign'];
    unset($payload['sign']);
    check("$method 签名密钥", Signer::sign($payload, $secret), $signature);
}

// 工单回复使用独立密钥，包括代付订单工单。
$ticketCallback = [
    'event_id' => 'evt_ticket_reply_3',
    'notify_timestamp' => 1735732800,
    'merchant_no' => 'M00000001',
    'ticket_no' => 'WO202609010001',
    'reply_id' => 3,
    'order_no' => 'W202609010001',
    'order_type' => 'payout',
    'status' => 'replied',
    'content' => '已核实到账',
];
$ticketCallback['sign'] = Signer::sign($ticketCallback, $ticketSecret);
checkTrue('工单回复通过验签', $client->verifyIssueTicketCallback($ticketCallback));
checkFalse('代收回调验签拒绝工单密钥', $client->verifyPayCallback($ticketCallback));
$ticketTampered = $ticketCallback;
$ticketTampered['content'] = '已篡改';
checkFalse('工单回复内容被修改', $client->verifyIssueTicketCallback($ticketTampered));
foreach ([$paySecret, $payoutSecret] as $wrongSecret) {
    $ticketWrongKey = $ticketCallback;
    $ticketWrongKey['sign'] = Signer::sign($ticketCallback, $wrongSecret);
    checkFalse('工单拒绝支付密钥', $client->verifyIssueTicketCallback($ticketWrongKey));
}
$ticketOnly = new Client(
    new Config('M', 'shared', environment: Environment::SANDBOX, apiSecretTicket: $ticketSecret),
    $stub
);
foreach (['issueTicketCreate', 'issueTicketQuery'] as $method) {
    $ticketOnly->$method(['order_no' => 'W1']);
    check("$method 使用共享 API Key", 'shared', $captured['body']['api_key']);
    checkTrue("$method 只配置工单密钥即可签名", Signer::verifyCallback($captured['body'], $ticketSecret));
}
checkTrue('只有工单密钥时能验签', $ticketOnly->verifyIssueTicketCallback($ticketCallback));
foreach (['', '   '] as $missing) {
    $payment = new Client(
        new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX, null, 30, 'en-US', $missing),
        static function (): never { throw new RuntimeException('缺失工单密钥时不应发 HTTP 请求'); }
    );
    foreach (['issueTicketCreate', 'issueTicketQuery', 'verifyIssueTicketCallback'] as $method) {
        try {
            $payment->$method($ticketCallback);
            checkTrue("$method 缺工单密钥应报错", false);
        } catch (InvalidArgumentException $e) {
            checkTrue("$method 缺工单密钥", str_contains($e->getMessage(), 'apiSecretTicket'));
        }
    }
}

// nonce 每请求唯一
$firstNonce = $captured['body']['nonce'];
$stubClient->payQuery(['out_order_no' => '202501010001']);
$secondNonce = $captured['body']['nonce'];
checkTrue('nonce 每请求唯一', $firstNonce !== $secondNonce);

// payout 类用 payout 密钥。
$stubClient->payoutCreate([
    'out_payout_no' => 'WD1',
    'amount' => 100000,
    'currency' => 'PHP',
    'pay_method' => 'bank',
    'notify_url' => 'https://m.example.com/cb',
    'account_no' => '123',
    'account_name' => 'San Zhang',
    'bank_code' => 'BDO',
]);
check('stub payoutCreate URL', 'http://127.0.0.1:3090/api/open/v1/merchant/payout/create', $captured['url']);
$pbody = $captured['body'];
$psign = $pbody['sign'];
unset($pbody['sign']);
check('stub payoutCreate sign 用 payout 密钥', Signer::sign($pbody, $payoutSecret), $psign);
check('payoutCreate lastRequestSign 等于请求 sign', $psign, $stubClient->lastRequestSign());

// receipt inline 归一为整数 1/0
$stubClient->payoutReceiptQuery(['out_payout_no' => 'WD1', 'inline' => true]);
check('receipt inline true→1', 1, $captured['body']['inline']);
checkTrue('receipt inline 是整数', is_int($captured['body']['inline']));
$stubClient->payoutReceiptQuery(['out_payout_no' => 'WD1', 'inline' => false]);
check('receipt inline false→0', 0, $captured['body']['inline']);

// countriesQuery 响应形状：data.countries[]，每项含 name_i18n{zh-CN,en-US}
$countriesStub = fn (string $u, string $j, int $t): array => [
    'status' => 200,
    'body' => json_encode([
        'code' => 0,
        'message' => 'ok',
        'data' => [
            'countries' => [
                [
                    'country' => 'PH',
                    'name' => '菲律宾',
                    'name_i18n' => ['zh-CN' => '菲律宾', 'en-US' => 'Philippines'],
                    'currencies' => ['PHP'],
                ],
            ],
        ],
    ]),
];
$countriesClient = new Client(new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX), $countriesStub);
$countriesData = $countriesClient->countriesQuery();
check('countriesQuery 响应 name_i18n zh-CN', '菲律宾', $countriesData['countries'][0]['name_i18n']['zh-CN']);
check('countriesQuery 响应 currencies', ['PHP'], $countriesData['countries'][0]['currencies']);

// 业务码非 0 → ApiException（携带 code/message/data）
$errStub = fn (string $u, string $j, int $t): array => [
    'status' => 200,
    'body' => json_encode(['code' => 100104, 'message' => '签名错误', 'data' => ['missing_fields' => ['x']]]),
];
$errClient = new Client(new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX), $errStub);
$caught = null;
try {
    $errClient->payQuery(['out_order_no' => 'x']);
} catch (ApiException $e) {
    $caught = $e;
}
checkTrue('业务码非0 抛 ApiException', $caught instanceof ApiException);
check('ApiException code', 100104, $caught?->apiCode);
check('ApiException message', '签名错误', $caught?->apiMessage);
check('ApiException data', ['missing_fields' => ['x']], $caught?->data);

// HTTP 非 2xx 且非业务信封 → TransportException（携带 requestSign）
$httpErrStub = fn (string $u, string $j, int $t): array => ['status' => 502, 'body' => 'Bad Gateway'];
$httpErrClient = new Client(new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX), $httpErrStub);
$caughtT = null;
try {
    $httpErrClient->payQuery(['out_order_no' => 'x']);
} catch (TransportException $e) {
    $caughtT = $e;
}
checkTrue('HTTP 非2xx 抛 TransportException', $caughtT instanceof TransportException);
check('TransportException httpStatus', 502, $caughtT?->httpStatus);
checkTrue('TransportException 附带 requestSign', is_string($caughtT?->requestSign) && strlen($caughtT->requestSign) === 64);
check('TransportException requestSign 与 lastRequestSign 一致', $httpErrClient->lastRequestSign(), $caughtT?->requestSign);

// HTTP 503 + 合法非 0 业务码（如 300304 渠道暂不可用）→ ApiException（保留 httpStatus=503）
$http503Client = new Client(
    new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX),
    fn (string $u, string $j, int $t): array => [
        'status' => 503,
        'body' => json_encode(['code' => 300304, 'message' => '渠道暂时不可用', 'data' => ['retryable' => true]]),
    ]
);
$caught503 = null;
try {
    $http503Client->payCreate([
        'out_order_no' => 'O503',
        'amount' => 10000,
        'currency' => 'PHP',
        'pay_method' => 'gcash',
        'notify_url' => 'https://m.example.com/cb',
    ]);
} catch (ApiException $e) {
    $caught503 = $e;
}
checkTrue('HTTP 503 + 300304 抛 ApiException', $caught503 instanceof ApiException);
check('HTTP 503 ApiException apiCode', 300304, $caught503?->apiCode);
check('HTTP 503 ApiException httpStatus', 503, $caught503?->httpStatus);
check('HTTP 503 ApiException data', ['retryable' => true], $caught503?->data);

// HTTP 500 + 合法非 0 业务码（300302）→ ApiException（保留 httpStatus=500）
$http500ApiClient = new Client(
    new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX),
    fn (string $u, string $j, int $t): array => [
        'status' => 500,
        'body' => json_encode(['code' => 300302, 'message' => '系统异常', 'data' => null]),
    ]
);
$caught500Api = null;
try {
    $http500ApiClient->payQuery(['out_order_no' => 'x']);
} catch (ApiException $e) {
    $caught500Api = $e;
}
checkTrue('HTTP 500 + 300302 抛 ApiException', $caught500Api instanceof ApiException);
check('HTTP 500 ApiException apiCode', 300302, $caught500Api?->apiCode);
check('HTTP 500 ApiException httpStatus', 500, $caught500Api?->httpStatus);

// HTTP 500 + {"code":0} → 绝不当成成功，必须抛 TransportException 且保留 requestSign
$http500ZeroClient = new Client(
    new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX),
    fn (string $u, string $j, int $t): array => [
        'status' => 500,
        'body' => json_encode(['code' => 0, 'message' => 'ok', 'data' => ['ok' => true]]),
    ]
);
$caught500Zero = null;
try {
    $http500ZeroClient->payoutCreate([
        'out_payout_no' => 'WD500',
        'amount' => 10000,
        'currency' => 'PHP',
        'pay_method' => 'bank',
        'notify_url' => 'https://m.example.com/cb',
        'account_no' => '123',
    ]);
} catch (TransportException $e) {
    $caught500Zero = $e;
}
checkTrue('HTTP 500 + code=0 必须抛 TransportException', $caught500Zero instanceof TransportException);
check('HTTP 500 + code=0 httpStatus', 500, $caught500Zero?->httpStatus);
check('HTTP 500 + code=0 附带 requestSign', $http500ZeroClient->lastRequestSign(), $caught500Zero?->requestSign);

// 底层传输超时抛 TransportException → 自动补挂 requestSign 供代付反查使用
$timeoutClient = new Client(
    new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX),
    function (string $u, string $j, int $t): array {
        throw new TransportException('cURL timeout');
    }
);
$caughtTimeout = null;
try {
    $timeoutClient->payoutCreate([
        'out_payout_no' => 'WD_TO',
        'amount' => 10000,
        'currency' => 'PHP',
        'pay_method' => 'bank',
        'notify_url' => 'https://m.example.com/cb',
        'account_no' => '123',
    ]);
} catch (TransportException $e) {
    $caughtTimeout = $e;
}
checkTrue('底层超时抛 TransportException', $caughtTimeout instanceof TransportException);
checkTrue('底层超时 TransportException 附带 64 位 requestSign', is_string($caughtTimeout?->requestSign) && strlen($caughtTimeout->requestSign) === 64);
check('底层超时 TransportException requestSign 等于 lastRequestSign', $timeoutClient->lastRequestSign(), $caughtTimeout?->requestSign);

// 非法 JSON 信封 → TransportException
$badJsonStub = fn (string $u, string $j, int $t): array => ['status' => 200, 'body' => 'not json'];
$badJsonClient = new Client(new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX), $badJsonStub);
$caughtJ = null;
try {
    $badJsonClient->payQuery(['out_order_no' => 'x']);
} catch (TransportException $e) {
    $caughtJ = $e;
}
checkTrue('非法 JSON 抛 TransportException', $caughtJ instanceof TransportException);

foreach (['{}', '[]', '{"message":"missing code"}', '{"code":"invalid"}', '{"code":0.5}',
          '{"code":true}', '{"code":null}', '{"code":[]}', '{"code":"999999999999999999999999"}'] as $invalidEnvelope) {
    $invalidClient = new Client(
        new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX),
        fn (string $u, string $j, int $t): array => ['status' => 200, 'body' => $invalidEnvelope]
    );
    $rejected = false;
    try {
        $invalidClient->payQuery(['out_order_no' => 'x']);
    } catch (TransportException $e) {
        $rejected = true;
        check('无效信封状态码', 200, $e->httpStatus);
    }
    checkTrue('无效信封必须拒绝', $rejected);
}

$stringCodeClient = new Client(
    new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX),
    fn (string $u, string $j, int $t): array => ['status' => 200, 'body' => '{"code":"0","data":{"ok":true}}']
);
check('字符串整数业务码可用', ['ok' => true], $stringCodeClient->payQuery(['out_order_no' => 'x']));

// 原始响应保留途径
checkTrue('lastRawResponse 可取', is_array($stubClient->lastRawResponse()));

// 在本机回环启动短生命周期 HTTP 服务，验证默认 cURL 传输与重定向策略。
$listener = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
if ($listener === false) {
    throw new RuntimeException("测试监听端口分配失败: $socketMessage");
}
$address = stream_socket_get_name($listener, false);
$port = (int) substr(strrchr($address, ':'), 1);
fclose($listener);
$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$process = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/http-fixture.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $nullDevice, 'w'], 2 => ['file', $nullDevice, 'w']],
    $pipes
);
if (!is_resource($process)) {
    throw new RuntimeException('无法启动本地 HTTP 测试服务');
}
try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $probe = @stream_socket_client("tcp://127.0.0.1:$port", $socketError, $socketMessage, 0.1);
        if ($probe !== false) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(20000);
    }
    if (!$ready) {
        throw new RuntimeException('本地 HTTP 测试服务未能启动');
    }
    $networkClient = new Client(new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX, "http://127.0.0.1:$port"));
    $networkData = $networkClient->payQuery(['out_order_no' => 'test-order']);
    check('真实传输路径', '/merchant/pay/query', $networkData['path']);
    check('真实传输业务字段', 'test-order', $networkData['request']['out_order_no']);
    check('真实传输签名', Signer::sign($networkData['request'], $paySecret), $networkData['request']['sign']);
    $redirectClient = new Client(new Config('M', 'k', $paySecret, $payoutSecret, Environment::SANDBOX, "http://127.0.0.1:$port/redirect"));
    $redirectStatus = null;
    try {
        $redirectClient->payQuery(['out_order_no' => 'test-order']);
    } catch (TransportException $e) {
        $redirectStatus = $e->httpStatus;
    }
    check('真实传输不跟随重定向', 302, $redirectStatus);
} finally {
    fclose($pipes[0]);
    proc_terminate($process);
    proc_close($process);
}

/* ---------------------------- (d) fail-closed 守卫 ---------------------------- */

// [A] 空/空白 secret：sign 抛错、verifyCallback 直接 false（算 HMAC 前就拒绝）
$guardPayload = ['amount' => 10000, 'api_key' => 'ak_demo_key'];
$guardSign = Signer::sign($guardPayload, $paySecret);
$guardCallback = $guardPayload + ['sign' => $guardSign];

$emptySignThrew = false;
try {
    Signer::sign($guardPayload, '');
} catch (\InvalidArgumentException $e) {
    $emptySignThrew = true;
}
checkTrue('[A] 空 secret sign 抛 InvalidArgumentException', $emptySignThrew);

$blankSignThrew = false;
try {
    Signer::sign($guardPayload, "  \t ");
} catch (\InvalidArgumentException $e) {
    $blankSignThrew = true;
}
checkTrue('[A] 全空白 secret sign 抛错', $blankSignThrew);

checkFalse('[A] 空 secret verifyCallback=false', Signer::verifyCallback($guardCallback, ''));
checkFalse('[A] 全空白 secret verifyCallback=false', Signer::verifyCallback($guardCallback, "\n\t "));
checkTrue('[A] 合法 secret verifyCallback=true', Signer::verifyCallback($guardCallback, $paySecret));

// [B] 攻击者可控的非法 sign（非字符串/非hex/长度异常/大写）一律 false，绝不抛
$nonStr = $guardCallback;
$nonStr['sign'] = 12345;
checkFalse('[B] sign 非字符串=false', Signer::verifyCallback($nonStr, $paySecret));
$nonHex = $guardCallback;
$nonHex['sign'] = str_repeat('z', 64);
checkFalse('[B] sign 非hex=false', Signer::verifyCallback($nonHex, $paySecret));
$badLen = $guardCallback;
$badLen['sign'] = str_repeat('a', 63);
checkFalse('[B] sign 长度异常=false', Signer::verifyCallback($badLen, $paySecret));
$upper = $guardCallback;
$upper['sign'] = strtoupper($guardSign);
checkFalse('[B] sign 大写hex=false（服务端固定小写）', Signer::verifyCallback($upper, $paySecret));

// [C] 浮点拒绝（NaN/Infinity/非整数/整数值float/-0.0），整数仍正常
foreach (['NaN' => NAN, 'Infinity' => INF, '-Infinity' => -INF, '1.5' => 1.5, '1.0' => 1.0, '-0.0' => -0.0] as $label => $fv) {
    $threw = false;
    try {
        Signer::buildSignBase(['amount' => $fv], 's');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    checkTrue("[C] 浮点 $label 拒绝", $threw);
}
$nestedFloatThrew = false;
try {
    Signer::buildSignBase(['extra' => ['x' => 1.5]], 's');
} catch (\InvalidArgumentException $e) {
    $nestedFloatThrew = true;
}
checkTrue('[C] 嵌套浮点拒绝', $nestedFloatThrew);
check('[C] 整数 0 仍正常 → "0"', 'count=0&secret=s', Signer::buildSignBase(['count' => 0], 's'));

// 大整数安全验签便捷方法 verifyCallbackRaw
$rawOk = json_encode($guardCallback, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
checkTrue('verifyCallbackRaw 正例', Signer::verifyCallbackRaw($rawOk, $paySecret));
checkFalse('verifyCallbackRaw 非JSON=false', Signer::verifyCallbackRaw('not json', $paySecret));
checkFalse('verifyCallbackRaw 顶层标量=false', Signer::verifyCallbackRaw('123', $paySecret));
checkFalse('verifyCallbackRaw null=false', Signer::verifyCallbackRaw('null', $paySecret));
checkFalse('verifyCallbackRaw 空secret=false', Signer::verifyCallbackRaw($rawOk, ''));

// [D] Config 传输安全：非 localhost http 拒绝；https/本地回环放行
$httpDomainThrew = false;
try {
    new Config('M', 'k', 'p', 'q', Environment::PRODUCTION, 'http://api.example.com/api/open/v1');
} catch (\InvalidArgumentException $e) {
    $httpDomainThrew = true;
}
checkTrue('[D] http 非本地域名拒绝', $httpDomainThrew);

$ftpThrew = false;
try {
    new Config('M', 'k', 'p', 'q', Environment::PRODUCTION, 'ftp://x/api');
} catch (\InvalidArgumentException $e) {
    $ftpThrew = true;
}
checkTrue('[D] 非 http(s) 协议拒绝', $ftpThrew);

$cfgHttps = new Config('M', 'k', 'p', 'q', Environment::PRODUCTION, 'https://api.example.com/api/open/v1');
check('[D] https 通过', 'https://api.example.com/api/open/v1', $cfgHttps->baseUrl);
$cfgLocal = new Config('M', 'k', 'p', 'q', Environment::PRODUCTION, 'http://localhost:3090/api/open/v1');
check('[D] http localhost 放行', 'http://localhost:3090/api/open/v1', $cfgLocal->baseUrl);
$cfgLoop = new Config('M', 'k', 'p', 'q', Environment::PRODUCTION, 'http://127.0.0.1:3090/api/open/v1');
check('[D] http 127.0.0.1 放行', 'http://127.0.0.1:3090/api/open/v1', $cfgLoop->baseUrl);

// [D+] userinfo 伪装 localhost 拒绝
$userinfoThrew = false;
try {
    new Config('M', 'k', 'p', 'q', Environment::PRODUCTION, 'http://localhost:80@evil.example.com/api/open/v1');
} catch (\InvalidArgumentException $e) {
    $userinfoThrew = true;
}
checkTrue('[D] userinfo 伪装 localhost 拒绝', $userinfoThrew);

// [E] Config 必填校验与单侧密钥支持
foreach ([['', 'k'], ['   ', 'k'], ['M', ''], ['M', " \t "]] as [$m, $k]) {
    $credThrew = false;
    try {
        new Config($m, $k, $paySecret, $payoutSecret, Environment::SANDBOX);
    } catch (\InvalidArgumentException $e) {
        $credThrew = true;
    }
    checkTrue('[E] 空/空白 merchantNo 或 apiKey 拒绝', $credThrew);
}

$payOnlyClient = new Client(
    new Config('M', 'k', apiSecretPay: $paySecret, environment: Environment::SANDBOX),
    $stub
);
$payOnlyClient->payQuery(['out_order_no' => 'x']);
checkTrue('[E] 仅配 paySecret 可调代收接口', true);
checkTrue('[E] 仅配 paySecret 可验代收回调', $payOnlyClient->verifyPayCallback($payCallback));
$missingPayoutThrew = false;
try {
    $payOnlyClient->payoutQuery(['out_payout_no' => 'x']);
} catch (\InvalidArgumentException $e) {
    $missingPayoutThrew = true;
}
checkTrue('[E] 仅配 paySecret 调代付抛 InvalidArgumentException', $missingPayoutThrew);
$missingPayoutVerifyThrew = false;
try {
    $payOnlyClient->verifyPayoutCallback($payoutCallback);
} catch (\InvalidArgumentException $e) {
    $missingPayoutVerifyThrew = true;
}
checkTrue('[E] 仅配 paySecret 验代付回调抛 InvalidArgumentException', $missingPayoutVerifyThrew);

/* ---------------------------- 附录配置文件 ---------------------------- */

$errorCodesAppendix = require __DIR__ . '/../appendix/error-codes.php';
checkTrue('[appendix] error-codes.php 返回数组含 errors', is_array($errorCodesAppendix) && isset($errorCodesAppendix['errors']) && is_array($errorCodesAppendix['errors']));
check('[appendix] error-codes.php 共 35 个错误码', 35, count($errorCodesAppendix['errors']));
$errorCodeSet = array_column($errorCodesAppendix['errors'], 'code');
foreach (['100107', '100108', '300302', '300304', '300308', '300309', '300415', '300416'] as $expectedCode) {
    checkTrue("[appendix] error-codes 含 {$expectedCode}", in_array($expectedCode, $errorCodeSet, true));
}
foreach (['210004', '210005', '300417', '300418'] as $expectedCode) {
    $matches = array_values(array_filter($errorCodesAppendix['errors'], static fn ($e) => $e['code'] === $expectedCode));
    check("[appendix] {$expectedCode} 仅出现一次", 1, count($matches));
    check("[appendix] {$expectedCode} HTTP 状态码", 200, $matches[0]['http'] ?? null);
    check("[appendix] {$expectedCode} 不可重试下单", 'no', $matches[0]['retryable'] ?? null);
}
foreach (['200002', '210002'] as $removedCode) {
    checkTrue("[appendix] error-codes 不含已废弃 {$removedCode}", !in_array($removedCode, $errorCodeSet, true));
}

$cfgAppendix = require __DIR__ . '/../appendix/config.example.php';
checkTrue('[appendix] config.example.php 返回数组', is_array($cfgAppendix));
foreach (['merchant_no', 'api_key', 'api_secret_pay', 'api_secret_payout', 'api_secret_ticket', 'base_url', 'timeout_seconds'] as $k) {
    checkTrue("[appendix] config 含 {$k}", array_key_exists($k, $cfgAppendix));
}
checkTrue('[appendix] config base_url 为 https', str_starts_with((string) $cfgAppendix['base_url'], 'https://'));

$catalogAppendix = require __DIR__ . '/../appendix/catalog.php';
checkTrue('[appendix] catalog.php 返回数组', is_array($catalogAppendix));
checkTrue('[appendix] catalog 含 countries', isset($catalogAppendix['countries']) && is_array($catalogAppendix['countries']));
checkTrue('[appendix] catalog 含 currencies', isset($catalogAppendix['currencies']) && is_array($catalogAppendix['currencies']));
$ph = null;
foreach ($catalogAppendix['countries'] as $row) {
    if (($row['code'] ?? '') === 'PH') {
        $ph = $row;
        break;
    }
}
checkTrue('[appendix] catalog 含 PH', is_array($ph) && in_array('PHP', $ph['currencies'] ?? [], true));

/* ---------------------------- 代付反查 ---------------------------- */

$precheckSaved = [
    'out_payout_no' => 'merchant-order-no',
    'account_no' => 'account',
    'sign' => 'abc123',
];
$precheckBody = [
    'out_payout_no' => 'merchant-order-no',
    'payout_no' => 'W100',
    'account_no' => 'account',
    'original_sign' => 'abc123',
];
check('precheck 一致', PayoutPrecheck::APPROVE, PayoutPrecheck::decide($precheckBody, $precheckSaved));
$precheckBody['payout_no'] = 'W-other';
check('precheck 不比较 payout_no', PayoutPrecheck::APPROVE, PayoutPrecheck::decide($precheckBody, $precheckSaved));
$utfSaved = $precheckSaved;
$utfSaved['sign'] = '商户签';
$utfBody = $precheckBody;
$utfBody['original_sign'] = '商户签';
$utfBody['payout_no'] = 'W100';
check('precheck UTF-8 一致', PayoutPrecheck::APPROVE, PayoutPrecheck::decide($utfBody, $utfSaved));
$utfBody['original_sign'] = '商户钱';
check('precheck UTF-8 不一致', PayoutPrecheck::REJECT, PayoutPrecheck::decide($utfBody, $utfSaved));
$badSign = $precheckBody;
$badSign['original_sign'] = 'abc124';
$badSign['payout_no'] = 'W100';
check('precheck 错误签名', PayoutPrecheck::REJECT, PayoutPrecheck::decide($badSign, $precheckSaved));
$extra = $precheckBody;
$extra['extra'] = 'x';
check('precheck 多字段', PayoutPrecheck::REJECT, PayoutPrecheck::decide($extra, $precheckSaved));
check('precheck 非数组', PayoutPrecheck::REJECT, PayoutPrecheck::decide(null, $precheckSaved));
check('precheck 列表', PayoutPrecheck::REJECT, PayoutPrecheck::decide(['a', 'b', 'c', 'd'], $precheckSaved));
check('precheck 保存信息非数组', PayoutPrecheck::REJECT, PayoutPrecheck::decide($precheckBody, null));
foreach (['account_no', 'out_payout_no', 'original_sign', 'payout_no'] as $key) {
    $missing = $precheckBody;
    unset($missing[$key]);
    check("precheck 缺少 $key", PayoutPrecheck::REJECT, PayoutPrecheck::decide($missing, $precheckSaved));
    foreach (['', 123, null] as $invalid) {
        $bad = $precheckBody;
        $bad[$key] = $invalid;
        check("precheck 非法 $key", PayoutPrecheck::REJECT, PayoutPrecheck::decide($bad, $precheckSaved));
    }
}
foreach (['account_no', 'out_payout_no', 'sign'] as $key) {
    $badSaved = $precheckSaved;
    $badSaved[$key] = '';
    check("precheck 保存的 $key 为空", PayoutPrecheck::REJECT, PayoutPrecheck::decide($precheckBody, $badSaved));
}
foreach (['account_no', 'out_payout_no', 'original_sign'] as $key) {
    $different = $precheckBody;
    $different[$key] .= '-different';
    check("precheck 不匹配 $key", PayoutPrecheck::REJECT, PayoutPrecheck::decide($different, $precheckSaved));
}

/* ---------------------------- X-Lang 响应语言头 ---------------------------- */

$cfgLangDefault = new Config('M', 'k', 'p', 'q', Environment::SANDBOX);
check('Config lang 默认为 null', null, $cfgLangDefault->lang);
$cfgLangBlank = new Config('M', 'k', 'p', 'q', Environment::SANDBOX, null, 30, '   ');
check('Config lang 空白归一为 null', null, $cfgLangBlank->lang);
$cfgLangEn = new Config('M', 'k', 'p', 'q', Environment::SANDBOX, null, 30, ' en-US ');
check('Config lang 去除首尾空白', 'en-US', $cfgLangEn->lang);
$langCrlfThrew = false;
try {
    new Config('M', 'k', 'p', 'q', Environment::SANDBOX, null, 30, "en-US\r\nX-Bad: 1");
} catch (\InvalidArgumentException $e) {
    $langCrlfThrew = true;
}
checkTrue('Config lang 含 CRLF 抛 InvalidArgumentException', $langCrlfThrew);

$headerMethod = new \ReflectionMethod(Client::class, 'buildHttpHeaders');
$defaultHeaders = $headerMethod->invoke(new Client($cfgLangDefault));
checkFalse('默认请求头不含 X-Lang', in_array('X-Lang: en-US', $defaultHeaders, true));
$enHeaders = $headerMethod->invoke(new Client($cfgLangEn));
checkTrue('配置 lang 后请求头含 X-Lang: en-US', in_array('X-Lang: en-US', $enHeaders, true));

/* ---------------------------- 汇总 ---------------------------- */

echo "\n";
foreach ($failures as $f) {
    echo $f . "\n";
}

$total = $passed + $failed;
echo str_repeat('-', 48) . "\n";
echo sprintf("测试结果: %d 通过, %d 失败 (共 %d 断言)\n", $passed, $failed, $total);

if ($failed > 0) {
    echo "RESULT: FAILED\n";
    exit(1);
}

echo "RESULT: PASSED\n";
exit(0);
