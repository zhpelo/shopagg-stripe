# SHOPAGG Stripe 支付网关（`shopagg-stripe`）v1.0.0

为 `shopagg-commerce`（SHOPAGG 零售电商）提供 Stripe Checkout 国际收款、Webhook 签名校验、主动对账与后台退款能力。

## 功能特性
- **Stripe Checkout 收款**：支持 Visa / Mastercard / Amex / Apple Pay / Google Pay，不经手也不存储任何银行卡信息（天然满足 PCI-DSS SAQ A）；
- **Webhook 安全验签**：严格校验 `Stripe-Signature` HMAC-SHA256 签名与 300 秒防重放时间窗；
- **主动对账**：买家支付回跳或管理员点击对账时主动查询 Checkout Session 状态，避免 Webhook 延迟；
- **后台退款**：支持从订单详情页直接调用 Stripe Refunds API 发起退款（自动解析 Checkout Session 关联的 `payment_intent`）。

## 配置步骤
1. 先安装并启用 `shopagg-commerce >= 1.0.0`；
2. 安装并启用 `shopagg-stripe`，在插件设置填入 `Stripe Secret Key`（`sk_test_` 或 `sk_live_`）；
3. 在 Stripe Dashboard → Developers → Webhooks 添加端点：`https://你的域名/commerce/payment/webhook/stripe`，监听事件 `checkout.session.completed`、`checkout.session.async_payment_succeeded`、`charge.refunded`；
4. 将生成的 `whsec_...` 填入插件设置中的 `Webhook Signing Secret`。

## 停用与卸载
停用后结账页自动隐藏 Stripe 选项，不影响已创建的订单与历史支付记录。
