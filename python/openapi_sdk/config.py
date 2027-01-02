# SPDX-License-Identifier: MIT

"""环境与客户端配置。

- ``Environment``：预设环境枚举（PRODUCTION / SANDBOX）。
- ``Config``：商户号 + API Key + 分业务密钥 + 基址 + 超时。

正式环境（PRODUCTION）没有内置基址：请向服务商获取正式地址
（``https://api.<domain>/api/open/v1``），并显式传入 ``base_url``。
沙箱（SANDBOX）保留本地预设基址，便于本地联调。
"""

from __future__ import annotations

from enum import Enum
from typing import Optional
from urllib.parse import urlparse

__all__ = ["Environment", "Config"]


def _host_is_local(host: Optional[str]) -> bool:
    """是否本地回环 host（放行 http 以兼容本地联调）。"""
    return host in ("localhost", "127.0.0.1", "::1")


class Environment(Enum):
    """预设环境。

    - ``PRODUCTION``：无内置基址（空字符串），必须显式传 ``base_url``。
    - ``SANDBOX``：本地预设基址。
    """

    PRODUCTION = ""
    SANDBOX = "http://127.0.0.1:3090/api/open/v1"

    @property
    def base_url(self) -> str:
        return self.value


def _normalize_lang(lang: Optional[str]) -> Optional[str]:
    """归一化可选响应语言（X-Lang 头），拒绝非法类型与 CRLF 注入。"""
    if lang is None:
        return None
    if not isinstance(lang, str):
        raise ValueError("lang 必须为字符串")
    trimmed = lang.strip()
    if not trimmed:
        return None
    if "\r" in trimmed or "\n" in trimmed:
        raise ValueError("lang 不能包含换行符")
    return trimmed


class Config:
    """客户端配置。

    ``api_secret_pay`` 用于 pay 类接口与代收/退款回调；
    ``api_secret_payout`` 用于 payout 类接口与代付回调；
    ``api_secret_ticket`` 用于工单请求与回复回调。

    基址优先级：显式 ``base_url`` > ``environment`` 预设。``base_url`` 末尾斜杠会被去除。
    若最终基址为空（如选了 PRODUCTION 又未传 ``base_url``）则抛 ``ValueError``。
    可选 ``lang`` 通过 ``X-Lang`` 请求头告知服务端错误消息语言（如 ``"en-US"``）。
    """

    def __init__(
        self,
        merchant_no: str,
        api_key: str,
        api_secret_pay: str = "",
        api_secret_payout: str = "",
        environment: Environment = Environment.PRODUCTION,
        base_url: Optional[str] = None,
        timeout: float = 30.0,
        lang: Optional[str] = None,
        api_secret_ticket: str = "",
    ) -> None:
        if not merchant_no:
            raise ValueError("merchant_no 不能为空")
        if not api_key:
            raise ValueError("api_key 不能为空")
        # 支持仅配置一种业务密钥，调用对应接口或验签回调时才校验。
        self.merchant_no = merchant_no
        self.api_key = api_key
        self.api_secret_pay = api_secret_pay if isinstance(api_secret_pay, str) else ""
        self.api_secret_payout = (
            api_secret_payout if isinstance(api_secret_payout, str) else ""
        )
        self.api_secret_ticket = (
            api_secret_ticket if isinstance(api_secret_ticket, str) else ""
        )
        self.environment = environment
        resolved = base_url if base_url else environment.base_url
        if not resolved:
            raise ValueError(
                "baseUrl is required: obtain the production URL from your service "
                "provider (e.g. https://api.<domain>/api/open/v1)"
            )
        resolved = resolved.rstrip("/")
        # [D] 传输层 fail-closed：
        # - 仅允许 http/https scheme（拒绝 file:// 等，规避 urllib FileHandler 风险）。
        # - 非本地回环 host 强制 https（localhost/127.0.0.1/::1 放行 http 便于本地联调）。
        parsed = urlparse(resolved)
        scheme = parsed.scheme.lower()
        if scheme not in ("http", "https"):
            raise ValueError(
                f"base_url 仅支持 http/https，拒绝 scheme={scheme!r}: {resolved}"
            )
        if scheme == "http" and not _host_is_local(parsed.hostname):
            raise ValueError(
                "base_url 非本地地址必须使用 https://（仅 localhost/127.0.0.1 放行 http）："
                f" {resolved}"
            )
        self.base_url = resolved
        self.timeout = timeout
        self.lang = _normalize_lang(lang)

    # [L14] 按需取密钥：调用对应业务方法时才校验，缺失即 fail-closed（绝不空密钥签名）。
    def require_secret_pay(self) -> str:
        """取代收/退款密钥（pay 类）。未配置则抛 ValueError。"""
        if not isinstance(self.api_secret_pay, str) or self.api_secret_pay.strip() == "":
            raise ValueError("未配置 api_secret_pay，无法调用 pay 类接口或验签代收回调")
        return self.api_secret_pay

    def require_secret_payout(self) -> str:
        """取代付密钥（payout 类）。未配置则抛 ValueError。"""
        if (
            not isinstance(self.api_secret_payout, str)
            or self.api_secret_payout.strip() == ""
        ):
            raise ValueError("未配置 api_secret_payout，无法调用 payout 类接口或验签代付回调")
        return self.api_secret_payout

    def require_secret_ticket(self) -> str:
        """取工单请求和回复回调的专用密钥。"""
        if (
            not isinstance(self.api_secret_ticket, str)
            or self.api_secret_ticket.strip() == ""
        ):
            raise ValueError("未配置 api_secret_ticket，无法调用工单接口或验签工单回调")
        return self.api_secret_ticket
