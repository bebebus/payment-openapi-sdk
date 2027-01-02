// SPDX-License-Identifier: MIT

package appendix

import "testing"

func TestExampleConfigFields(t *testing.T) {
	keys := []string{
		"merchant_no",
		"api_key",
		"api_secret_pay",
		"api_secret_payout",
		"api_secret_ticket",
		"base_url",
		"timeout_ms",
	}
	for _, key := range keys {
		if _, ok := ExampleConfig[key]; !ok {
			t.Fatalf("missing %s", key)
		}
	}
	baseURL, _ := ExampleConfig["base_url"].(string)
	if len(baseURL) < 8 || baseURL[:8] != "https://" {
		t.Fatalf("base_url must be https: %v", ExampleConfig["base_url"])
	}
}

func TestCatalogHasPHAndUSDT(t *testing.T) {
	foundPH := false
	for _, c := range Countries {
		if c.Code != "PH" {
			continue
		}
		foundPH = true
		hasPHP := false
		for _, cur := range c.Currencies {
			if cur == "PHP" {
				hasPHP = true
			}
		}
		if !hasPHP {
			t.Fatal("PH missing PHP")
		}
	}
	if !foundPH {
		t.Fatal("missing PH")
	}
	foundUSDT := false
	for _, c := range Currencies {
		if c.Code != "USDT" {
			continue
		}
		foundUSDT = true
		if c.Kind != "crypto" {
			t.Fatalf("USDT kind=%s", c.Kind)
		}
	}
	if !foundUSDT {
		t.Fatal("missing USDT")
	}
}

func TestErrorCodes(t *testing.T) {
	if len(ErrorCodes) == 0 {
		t.Fatal("empty ErrorCodes")
	}
	// 约定非 200 的错误码：100108（落地页限流 429）、300302（订单数据暂不可用 500）、300304（建单暂不可用 503）。
	knownNon200 := map[string]int{"100108": 429, "300302": 500, "300304": 503}
	found := false
	found100107 := false
	for _, e := range ErrorCodes {
		if e.Code == "200002" || e.Code == "210002" {
			t.Fatalf("obsolete code %s should be removed", e.Code)
		}
		want := 200
		if v, ok := knownNon200[e.Code]; ok {
			want = v
		}
		if e.HTTP != want {
			t.Fatalf("%s http=%d, want %d", e.Code, e.HTTP, want)
		}
		if e.Code == "100000" {
			found = true
			if e.Retryable != "depends" {
				t.Fatalf("100000 retryable=%s", e.Retryable)
			}
		}
		if e.Code == "100107" {
			found100107 = true
			if e.Retryable != "yes" {
				t.Fatalf("100107 retryable=%s", e.Retryable)
			}
		}
	}
	if !found {
		t.Fatal("missing 100000")
	}
	if !found100107 {
		t.Fatal("missing 100107")
	}
	for _, code := range []string{"210004", "210005", "300417", "300418"} {
		count := 0
		for _, e := range ErrorCodes {
			if e.Code == code {
				count++
				if e.Retryable != "no" {
					t.Errorf("%s retryable=%s, want no", code, e.Retryable)
				}
			}
		}
		if count != 1 {
			t.Errorf("%s occurs %d times, want 1", code, count)
		}
	}
}
