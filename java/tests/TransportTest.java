// SPDX-License-Identifier: MIT

import cloud.cniia.openapi.sdk.*;
import com.sun.net.httpserver.HttpServer;
import java.net.InetSocketAddress;
import java.nio.charset.StandardCharsets;
import java.util.Map;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicReference;

/** 使用回环 HTTP 服务测试请求签名、业务错误和传输错误。 */
public final class TransportTest {
    private static void check(boolean ok, String message) {
        if (!ok) throw new AssertionError(message);
    }

    private static void checkTicketIsolation(String baseUrl, AtomicReference<String> captured,
                                             Map<String, Object> ticketCb) {
        Client tickets = new Client(Config.builder().baseUrl(baseUrl).merchantNo("M1")
                .apiKey("shared").apiSecretTicket("ticket-secret").build());
        check(tickets.verifyIssueTicketCallback(ticketCb), "仅配置工单密钥时可验签");
        for (String wrong : new String[]{"pay-secret", "payout-secret"}) {
            var invalid = new java.util.LinkedHashMap<>(ticketCb);
            invalid.put("sign", Signer.sign(ticketCb, wrong));
            check(!tickets.verifyIssueTicketCallback(invalid), "拒绝支付密钥签名");
        }
        tickets.issueTicketCreate(Map.of("order_no", "W1"));
        tickets.issueTicketQuery(Map.of("ticket_no", "WO1"));
        for (String op : new String[]{"create", "query"}) {
            for (boolean payout : new boolean[]{true, false}) {
                tickets.callRaw("/merchant/issue-ticket/" + op, Map.of("order_no", "W1"), payout);
                var request = Json.parseObject(captured.get());
                check("shared".equals(request.get("api_key")), "工单共用 API Key");
                check(Signer.verifyCallback(request, "ticket-secret"), "callRaw 工单路径只用工单密钥");
            }
        }
        captured.set(null);
        for (String missing : new String[]{null, "   "}) {
            Client payment = new Client(Config.builder().baseUrl(baseUrl).merchantNo("M1").apiKey("key")
                    .apiSecretPay("pay-secret").apiSecretPayout("payout-secret").apiSecretTicket(missing).build());
            for (Runnable call : new Runnable[]{
                    () -> payment.issueTicketCreate(Map.of()),
                    () -> payment.issueTicketQuery(Map.of()),
                    () -> payment.callRaw("/merchant/issue-ticket/create", Map.of(), true),
                    () -> payment.callRaw("/merchant/issue-ticket/query", Map.of(), false),
                    () -> payment.verifyIssueTicketCallback(ticketCb)}) {
                try {
                    call.run();
                    throw new AssertionError("缺少工单密钥应拒绝调用");
                } catch (IllegalStateException expected) {
                    check(expected.getMessage().contains("apiSecretTicket"), "错误提示工单密钥缺失");
                }
            }
        }
        check(captured.get() == null, "缺工单密钥不应发送请求");
    }

    public static void main(String[] args) throws Exception {
        AtomicReference<String> response = new AtomicReference<>("{\"code\":0,\"data\":{\"order_no\":\"P1\"}}");
        AtomicInteger status = new AtomicInteger(200);
        AtomicReference<String> captured = new AtomicReference<>();
        AtomicReference<String> path = new AtomicReference<>();
        AtomicReference<String> capturedLang = new AtomicReference<>();
        HttpServer server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        server.createContext("/", exchange -> {
            path.set(exchange.getRequestURI().getPath());
            capturedLang.set(exchange.getRequestHeaders().getFirst("X-Lang"));
            captured.set(new String(exchange.getRequestBody().readAllBytes(), StandardCharsets.UTF_8));
            byte[] bytes = response.get().getBytes(StandardCharsets.UTF_8);
            exchange.sendResponseHeaders(status.get(), bytes.length);
            try (var body = exchange.getResponseBody()) { body.write(bytes); }
        });
        server.start();
        try {
            Config config = Config.builder().baseUrl("http://127.0.0.1:" + server.getAddress().getPort())
                    .merchantNo("M1").apiKey("key").apiSecretPay("pay-secret")
                    .apiSecretPayout("payout-secret").apiSecretTicket("ticket-secret").build();
            Client client = new Client(config);
            ApiResponse result = client.payQuery(Map.of("out_order_no", "merchant-order"));
            check(result.isSuccess() && "P1".equals(result.dataAsMap().get("order_no")), "成功响应");
            check(capturedLang.get() == null, "默认不发送 X-Lang 头");
            Config enConfig = Config.builder().baseUrl("http://127.0.0.1:" + server.getAddress().getPort())
                    .merchantNo("M1").apiKey("key").apiSecretPay("pay-secret").lang(" en-US ").build();
            new Client(enConfig).balanceQuery(Map.of());
            check("en-US".equals(capturedLang.get()), "配置 lang 后发送 X-Lang: en-US");
            Config blankLangCfg = Config.builder().baseUrl("http://127.0.0.1:" + server.getAddress().getPort())
                    .merchantNo("M1").apiKey("key").apiSecretPay("pay-secret").lang("   ").build();
            check(blankLangCfg.lang() == null, "空白 lang 归一为 null");
            try {
                Config.builder().baseUrl("http://127.0.0.1:" + server.getAddress().getPort())
                        .merchantNo("M1").apiKey("key").lang("en-US\r\nX-Bad: 1").build();
                throw new AssertionError("含 CRLF 的 lang 应抛异常");
            } catch (IllegalArgumentException expected) {
                // expected
            }
            result = client.payQuery(Map.of("out_order_no", "merchant-order"));
            check("/merchant/pay/query".equals(path.get()), "请求路径");
            @SuppressWarnings("unchecked")
            Map<String, Object> payload = (Map<String, Object>) Json.parse(captured.get());
            check("M1".equals(payload.get("merchant_no")), "商户号");
            check("merchant-order".equals(payload.get("out_order_no")), "商户单号");
            check(Signer.sign(payload, "pay-secret").equals(payload.get("sign")), "代收签名");
            check(result.requestSign().equals(payload.get("sign")), "返回请求签名");
            client.payoutQuery(Map.of("out_payout_no", "wd1"));
            @SuppressWarnings("unchecked")
            Map<String, Object> payout = (Map<String, Object>) Json.parse(captured.get());
            check("/merchant/payout/query".equals(path.get()), "代付请求路径");
            check(Signer.sign(payout, "payout-secret").equals(payout.get("sign")), "代付签名");
            String[] expectedPaths = {
                "/merchant/pay/create", "/merchant/pay-methods/query", "/merchant/countries/query",
                "/merchant/groups/query", "/merchant/balance/query", "/merchant/pay/test/complete",
                "/merchant/issue-ticket/create", "/merchant/issue-ticket/query",
                "/merchant/payout/create", "/merchant/payout/banks/query", "/merchant/payout/proof/query",
                "/merchant/payout/receipt/query", "/merchant/payout/test/complete"
            };
            Runnable[] calls = {
                () -> client.payCreate(Map.of()), () -> client.payMethodsQuery(Map.of()),
                () -> client.countriesQuery(), () -> client.groupsQuery(Map.of()),
                () -> client.balanceQuery(Map.of()), () -> client.payTestComplete(Map.of()),
                () -> client.issueTicketCreate(Map.of("order_no", "P1")),
                () -> client.issueTicketQuery(Map.of("ticket_no", "TK1")),
                () -> client.payoutCreate(Map.of()), () -> client.payoutBanksQuery(Map.of()),
                () -> client.payoutProofQuery(Map.of()),
                () -> client.payoutReceiptQuery(Map.of("inline", true)),
                () -> client.payoutTestComplete(Map.of())
            };
            for (int i = 0; i < calls.length; i++) {
                calls[i].run();
                check(expectedPaths[i].equals(path.get()), "端点路径: " + expectedPaths[i]);
                @SuppressWarnings("unchecked")
                Map<String, Object> request = (Map<String, Object>) Json.parse(captured.get());
                String secret = expectedPaths[i].startsWith("/merchant/issue-ticket/") ? "ticket-secret"
                        : expectedPaths[i].startsWith("/merchant/payout/") ? "payout-secret" : "pay-secret";
                check(Signer.sign(request, secret).equals(request.get("sign")), "端点签名: " + expectedPaths[i]);
                if (i == 11) check(Long.valueOf(1).equals(request.get("inline")), "收据 inline 归一化");
            }
            Map<String, Object> ticketCb = new java.util.LinkedHashMap<>();
            ticketCb.put("merchant_no", "M1");
            ticketCb.put("ticket_no", "TK1");
            ticketCb.put("order_no", "W1");
            ticketCb.put("order_type", "payout");
            ticketCb.put("status", "replied");
            ticketCb.put("content", "已核实");
            ticketCb.put("sign", Signer.sign(ticketCb, "ticket-secret"));
            check(client.verifyIssueTicketCallback(ticketCb), "工单回调验签通过");
            check(!client.verifyPayoutCallback(ticketCb), "工单回调不能用代付密钥验签");
            check(!client.verifyPayCallback(ticketCb), "工单回调不能用代收密钥验签");
            checkTicketIsolation(config.baseUrl(), captured, ticketCb);
            response.set("{\"code\":123,\"message\":\"declined\",\"data\":{\"reason\":\"x\"}}");
            try {
                client.payQuery(Map.of());
                throw new AssertionError("业务错误应抛异常");
            } catch (ApiException e) {
                check(e.code() == 123 && e.statusCode() == 200 && "x".equals(e.dataAsMap().get("reason")), "业务错误信息");
            }
            check(client.callRaw("/merchant/pay/query", Map.of(), false).code() == 123, "原始信封");
            status.set(503);
            response.set("{\"code\":300304,\"message\":\"retryable\",\"data\":null}");
            try {
                client.payQuery(Map.of());
                throw new AssertionError("503 携带业务信封应抛 ApiException");
            } catch (ApiException e) {
                check(e.code() == 300304 && e.statusCode() == 503, "503 业务码与状态码");
            }
            status.set(500);
            response.set("{\"code\":0,\"message\":\"ok\",\"data\":{}}");
            try {
                client.payQuery(Map.of());
                throw new AssertionError("500 + code=0 应抛 TransportException");
            } catch (TransportException e) {
                check(e.statusCode() == 500 && e.requestSign() != null && e.requestSign().length() == 64, "500+code=0 保留 requestSign");
            }
            status.set(503);
            response.set("retry");
            try {
                client.payQuery(Map.of());
                throw new AssertionError("HTTP 错误应抛异常");
            } catch (TransportException e) {
                check(e.statusCode() == 503 && "retry".equals(e.rawBody()) && e.requestSign() != null, "HTTP 错误信息");
            }
            status.set(200);
            for (String body : new String[] {"bad-json", "[]", "{}", "{\"code\":0.5}", "{\"code\":1e20}"}) {
                response.set(body);
                try {
                    client.payQuery(Map.of());
                    throw new AssertionError("无效信封应抛异常: " + body);
                } catch (TransportException e) {
                    check(body.equals(e.rawBody()) && e.requestSign() != null, "保留无效响应与 requestSign");
                }
            }
            System.out.println("TransportTest 通过");
        } finally {
            server.stop(0);
        }
    }
}
