// SPDX-License-Identifier: MIT

package openapi

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestAllEndpointRoutesAndSecrets(t *testing.T) {
	var path string
	var payload map[string]any
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		path = r.URL.Path
		if err := json.NewDecoder(r.Body).Decode(&payload); err != nil {
			t.Errorf("decode: %v", err)
		}
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"code":0,"data":{"ok":true}}`))
	}))
	defer server.Close()
	c := NewClient(Config{BaseURL: server.URL, MerchantNo: "M1", APIKey: "key", SecretPay: "pay", SecretPayout: "payout", SecretTicket: "ticket"})
	cases := []struct {
		path   string
		secret string
		call   func(context.Context, map[string]any) (*Response, error)
	}{
		{"/merchant/pay/create", "pay", c.PayCreate},
		{"/merchant/pay/query", "pay", c.PayQuery},
		{"/merchant/pay-methods/query", "pay", c.PayMethodsQuery},
		{"/merchant/countries/query", "pay", c.CountriesQuery},
		{"/merchant/groups/query", "pay", c.GroupsQuery},
		{"/merchant/balance/query", "pay", c.BalanceQuery},
		{"/merchant/pay/test/complete", "pay", c.PayTestComplete},
		{"/merchant/payout/create", "payout", c.PayoutCreate},
		{"/merchant/payout/query", "payout", c.PayoutQuery},
		{"/merchant/payout/banks/query", "payout", c.PayoutBanksQuery},
		{"/merchant/payout/proof/query", "payout", c.PayoutProofQuery},
		{"/merchant/payout/test/complete", "payout", c.PayoutTestComplete},
		{"/merchant/issue-ticket/create", "ticket", c.IssueTicketCreate},
		{"/merchant/issue-ticket/query", "ticket", c.IssueTicketQuery},
	}
	for _, tc := range cases {
		t.Run(tc.path, func(t *testing.T) {
			result, err := tc.call(context.Background(), map[string]any{"order_no": "test"})
			if err != nil {
				t.Fatal(err)
			}
			if path != tc.path || result.Data["ok"] != true {
				t.Fatalf("path=%q result=%+v", path, result)
			}
			if !VerifyCallback(payload, tc.secret) {
				t.Fatal("请求签名与密钥不匹配")
			}
		})
	}
	pay := map[string]any{"order_no": "test"}
	pay["sign"] = Sign(pay, "pay")
	payout := map[string]any{"payout_no": "test"}
	payout["sign"] = Sign(payout, "payout")
	ticket := map[string]any{"ticket_no": "TK1", "order_no": "W1", "order_type": "payout", "status": "replied", "content": "ok"}
	ticket["sign"] = Sign(ticket, "ticket")
	if !c.VerifyPayCallback(pay) || !c.VerifyPayoutCallback(payout) || c.VerifyPayCallback(payout) ||
		!c.VerifyIssueTicketCallback(ticket) || c.VerifyPayoutCallback(ticket) || c.VerifyPayCallback(ticket) {
		t.Fatal("回调密钥选择错误")
	}
}

func TestTicketOnlyAndMissingSecret(t *testing.T) {
	var body map[string]any
	server := newTestServer(t, &body, `{"code":0,"data":{}}`)
	defer server.Close()
	ctx := context.Background()
	c := NewClient(Config{BaseURL: server.URL, MerchantNo: "M1", APIKey: "shared", SecretTicket: "ticket"})
	for _, call := range []func(context.Context, map[string]any) (*Response, error){c.IssueTicketCreate, c.IssueTicketQuery} {
		if _, err := call(ctx, Payload{"order_no": "W1"}); err != nil {
			t.Fatal(err)
		}
		if body["api_key"] != "shared" || !VerifyCallback(body, "ticket") {
			t.Fatal("工单应使用共享 API Key 和独立工单密钥")
		}
	}
	reply := Payload{"ticket_no": "WO1", "reply_id": 1}
	for _, wrong := range []string{"pay", "payout"} {
		reply["sign"] = Sign(reply, wrong)
		if c.VerifyIssueTicketCallback(reply) {
			t.Fatal("不接受支付密钥签名的工单回复")
		}
	}
	reply["sign"] = Sign(reply, "ticket")
	if !c.VerifyIssueTicketCallback(reply) {
		t.Fatal("工单专用客户端验签失败")
	}
	body = nil
	if _, err := c.BalanceQuery(ctx, nil); !errors.Is(err, ErrSecretRequired) {
		t.Fatalf("缺代收密钥应拒绝查询余额，得到 %v", err)
	}
	for _, missing := range []string{"", "  "} {
		payment := NewClient(Config{BaseURL: server.URL, SecretPay: "pay", SecretPayout: "payout", SecretTicket: missing})
		if _, err := payment.IssueTicketCreate(ctx, nil); !errors.Is(err, ErrSecretRequired) {
			t.Fatalf("缺工单密钥应拒绝建单，得到 %v", err)
		}
		if _, err := payment.IssueTicketQuery(ctx, nil); !errors.Is(err, ErrSecretRequired) {
			t.Fatalf("缺工单密钥应拒绝查单，得到 %v", err)
		}
		reply["sign"] = Sign(reply, "pay")
		if payment.VerifyIssueTicketCallback(reply) || body != nil {
			t.Fatal("缺少工单密钥时禁止验签成功或发送工单请求")
		}
	}
}
