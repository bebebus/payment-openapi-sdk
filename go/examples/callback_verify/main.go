// SPDX-License-Identifier: MIT

// 示例：回调验签 + 幂等处理 + 正确应答（验签+处理代码片段，非常驻 HTTP 服务）。
//
// 演示三类回调：
//   - 代收回调：用 api_secret_pay 验签；
//   - 代付回调：用 api_secret_payout 验签。
//   - 工单回复：用 api_secret_ticket 验签，按 reply_id 去重。
//
// 真实接入时，把 handlePayCallback / handlePayoutCallback 挂到你的 HTTP 路由处理器即可：
// 拿原始 body → 解析 → verifyCallback（时序安全）→ 按 status 幂等处理 → 回 HTTP 200 + 纯文本 success。
//
// 运行：go run ./examples/callback_verify
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"

	"github.com/bebebus/SDK/go/v2"
)

const (
	secretPay    = "sk_test_0123456789abcdef0123456789abcdef"
	secretPayout = "sk_test_payout"
	secretTicket = "sk_test_ticket"
)

func main() {
	client := openapi.NewClient(openapi.Config{
		MerchantNo:   "M00000001",
		APIKey:       "ak_demo_key",
		SecretPay:    secretPay,
		SecretPayout: secretPayout,
		SecretTicket: secretTicket,
	})

	// —— 演示 1：构造一段合法的「代收回调」并验签处理 ——
	payBody := signedCallbackBody(map[string]any{
		"event_id":         "evt_pay_P202501010001_success",
		"notify_timestamp": 1735732800,
		"merchant_no":      "M00000001",
		"order_no":         "P202501010001",
		"out_order_no":     "202501010001",
		"amount":           10000,
		"actual_amount":    10000,
		"fee_amount":       180,
		"net_amount":       9820,
		"currency":         "PHP",
		"status":           "success",
		"channel_order_no": nil, // 对外恒 null，不参与签名。
		"paid_at":          "2025-01-01T12:00:00.000Z",
	}, secretPay)

	fmt.Println("== 代收回调 ==")
	demoHandle(client.VerifyPayCallback, payBody)

	// —— 演示 2：构造一段合法的「代付回调」并验签处理 ——
	payoutBody := signedCallbackBody(map[string]any{
		"event_id":         "evt_payout_W202501010001_success",
		"notify_timestamp": 1735736400,
		"merchant_no":      "M00000001",
		"payout_no":        "W202501010001",
		"out_payout_no":    "WD202501010001",
		"amount":           100000,
		"currency":         "PHP",
		"status":           "success",
		"fee_amount":       500,
		"channel_order_no": nil,
		"finished_at":      "2025-01-01T13:00:00.000Z",
	}, secretPayout)

	fmt.Println("== 代付回调 ==")
	demoHandle(client.VerifyPayoutCallback, payoutBody)

	// 代付订单的工单回复也只用工单密钥。
	ticketBody := signedCallbackBody(map[string]any{
		"event_id": "evt_ticket_reply_3", "notify_timestamp": 1736079000,
		"merchant_no": "M00000001", "ticket_no": "WO202501010001", "reply_id": 3,
		"order_no": "W202501010001", "order_type": "payout", "status": "replied", "content": "已核实到账",
	}, secretTicket)
	status, reply := processTicketReply(client, ticketBody)
	fmt.Printf("== 工单回复 ==\nHTTP %d, body=%q\n", status, reply)
}

func processTicketReply(client *openapi.Client, rawBody []byte) (int, string) {
	payload, err := parseJSONObject(rawBody)
	if err != nil || payload["reply_id"] == nil {
		return http.StatusBadRequest, "bad request"
	}
	if !client.VerifyIssueTicketCallback(payload) {
		return http.StatusForbidden, "invalid sign"
	}
	// 在此按 reply_id 幂等保存每条回复，提交成功后再应答。工单不改变支付状态。
	return http.StatusOK, "success"
}

// demoHandle 模拟一次回调进入：解析 → 验签 → 幂等处理 → 应答。
func demoHandle(verify func(map[string]any) bool, rawBody []byte) {
	status, reply := processCallback(verify, rawBody)
	fmt.Printf("HTTP %d, body=%q\n\n", status, reply)
}

// processCallback 是可直接复用的核心逻辑：返回应答状态码与文本。
//
//	verify  —— 代收用 client.VerifyPayCallback，代付用 client.VerifyPayoutCallback；
//	rawBody —— 收到的原始回调请求体。
func processCallback(verify func(map[string]any) bool, rawBody []byte) (int, string) {
	// 1. 解析（UseNumber 保留整数文本形态，避免大整数被 float64 污染）。
	payload, err := parseJSONObject(rawBody)
	if err != nil {
		// 解析失败：返回非成功；同一订单可能再次收到回调。
		return http.StatusBadRequest, "bad request"
	}

	// 2. 时序安全验签（字段无关：除 sign 外全部参与）。
	if !verify(payload) {
		// 验签失败：拒绝处理、不回成功；同一订单可能再次收到回调。
		return http.StatusForbidden, "invalid sign"
	}

	// 3. 按 status 幂等处理（同一订单可能被回调多次）。
	status, _ := payload["status"].(string)
	switch status {
	case "success":
		// TODO: 幂等入账/发货。建议以订单号为键加唯一约束或先查后写，重复回调直接跳过。
		fmt.Println("  -> success：幂等入账/发货")
	case "failed":
		// TODO: 幂等标记失败。
		fmt.Println("  -> failed：幂等标记失败")
	default:
		fmt.Printf("  -> 其他状态 %q：按业务处理\n", status)
	}

	// 4. 正确应答：HTTP 200 + 纯文本 success。
	return http.StatusOK, "success"
}

// 真实接入的 HTTP 处理器写法（按需挂到路由）：
//
//	func payCallbackHandler(client *openapi.Client) http.HandlerFunc {
//	    return func(w http.ResponseWriter, r *http.Request) {
//	        raw, _ := io.ReadAll(r.Body)
//	        status, reply := processCallback(client.VerifyPayCallback, raw)
//	        w.WriteHeader(status)
//	        _, _ = io.WriteString(w, reply)
//	    }
//	}

// parseJSONObject 用 Decoder+UseNumber 把 body 解析为键值表。
func parseJSONObject(raw []byte) (map[string]any, error) {
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.UseNumber()
	var m map[string]any
	if err := dec.Decode(&m); err != nil {
		return nil, err
	}
	if m == nil {
		return nil, fmt.Errorf("回调体必须是 JSON 对象")
	}
	var extra any
	if err := dec.Decode(&extra); err != io.EOF {
		return nil, fmt.Errorf("回调体包含多余内容")
	}
	return m, nil
}

// signedCallbackBody 仅用于本示例：构造带正确 sign 的回调体（模拟收到的报文）。
func signedCallbackBody(fields map[string]any, secret string) []byte {
	// 过滤 nil 后计算 sign（与 SDK 口径一致）。
	signable := map[string]any{}
	for k, v := range fields {
		if v == nil {
			continue
		}
		signable[k] = v
	}
	fields["sign"] = openapi.Sign(signable, secret)

	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false)
	_ = enc.Encode(fields)
	return buf.Bytes()
}

// 确保 io 被引用（真实处理器读取 r.Body 用到）。
var _ = io.ReadAll
