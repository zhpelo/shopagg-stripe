<?php
declare(strict_types=1);

namespace Shopagg\Stripe;

use App\Plugins\Contracts\PaymentGatewayInterface;
use App\Plugins\Contracts\PaymentReconcilerInterface;
use App\Plugins\DTO\PaymentRequest;
use App\Plugins\DTO\PaymentResult;
use App\Plugins\DTO\RefundRequest;
use App\Plugins\PluginContext;

final class StripeGateway implements PaymentGatewayInterface, PaymentReconcilerInterface
{
    private const API_BASE = 'https://api.stripe.com/v1';

    public function __construct(private PluginContext $plugin) {}

    public function id(): string
    {
        return 'stripe';
    }

    public function pay(PaymentRequest $request): PaymentResult
    {
        $orderNumber = (string)($request->metadata['order_number'] ?? $request->order->number);
        $currency = strtolower($request->amount->currency ?: 'usd');
        $customerEmail = (string)($request->order->metadata['customer_email'] ?? '');
        $cancelUrl = str_replace('/commerce/payment/return/stripe', '/commerce/payment/cancel/stripe', $request->returnUrl);

        $params = [
            'mode' => 'payment',
            'success_url' => $request->returnUrl . '&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
            'client_reference_id' => $orderNumber,
            'metadata[order_number]' => $orderNumber,
            'payment_intent_data[metadata][order_number]' => $orderNumber,
            'line_items[0][price_data][currency]' => $currency,
            'line_items[0][price_data][unit_amount]' => (string)$request->amount->minorAmount,
            'line_items[0][price_data][product_data][name]' => 'Order #' . $orderNumber,
            'line_items[0][quantity]' => '1',
        ];
        if ($customerEmail !== '') {
            $params['customer_email'] = $customerEmail;
        }

        $res = $this->request('POST', '/checkout/sessions', $params, 'checkout_' . $orderNumber);
        $sessionId = (string)($res['id'] ?? '');
        $checkoutUrl = (string)($res['url'] ?? '');
        if ($sessionId === '' || $checkoutUrl === '') {
            throw new \RuntimeException('Stripe 未返回有效的 Checkout Session URL');
        }

        return new PaymentResult('pending', $sessionId, $checkoutUrl, [
            'order_number' => $orderNumber,
            'session_id' => $sessionId,
        ]);
    }

    public function webhook(string $rawBody, array $headers): PaymentResult
    {
        $lowerHeaders = array_change_key_case($headers, CASE_LOWER);
        $sigHeader = (string)($lowerHeaders['stripe-signature'] ?? '');
        $webhookSecret = trim((string)$this->plugin->settings()->get('webhook_secret', ''));
        $tolerance = max(0, (int)$this->plugin->settings()->get('webhook_tolerance_seconds', 300));

        StripeSignature::verify($rawBody, $sigHeader, $webhookSecret, $tolerance);

        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new \InvalidArgumentException('Stripe Webhook JSON 无效');
        }

        $type = (string)($event['type'] ?? '');
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $orderNumber = (string)($object['metadata']['order_number'] ?? $object['client_reference_id'] ?? '');
        $txId = (string)($object['payment_intent'] ?? $object['id'] ?? '');

        if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            $paymentStatus = (string)($object['payment_status'] ?? '');
            $status = ($paymentStatus === 'paid' || $type === 'checkout.session.async_payment_succeeded') ? 'paid' : 'pending';
            return new PaymentResult($status, $txId !== '' ? $txId : null, null, [
                'event_type' => $type,
                'order_number' => $orderNumber,
                'session_id' => (string)($object['id'] ?? ''),
                'payment_intent' => (string)($object['payment_intent'] ?? ''),
            ]);
        }

        if ($type === 'charge.refunded') {
            return new PaymentResult('refunded', $txId !== '' ? $txId : null, null, [
                'event_type' => $type,
                'order_number' => $orderNumber,
            ]);
        }

        return new PaymentResult('ignored', $txId !== '' ? $txId : null, null, [
            'event_type' => $type,
            'order_number' => $orderNumber,
        ]);
    }

    public function reconcile(string $transactionId, array $context = []): PaymentResult
    {
        $orderNumber = (string)($context['order_number'] ?? '');
        if (str_starts_with($transactionId, 'cs_')) {
            $session = $this->request('GET', '/checkout/sessions/' . rawurlencode($transactionId));
            $paid = ((string)($session['payment_status'] ?? '')) === 'paid';
            $pi = (string)($session['payment_intent'] ?? $transactionId);
            return new PaymentResult($paid ? 'paid' : 'pending', $pi, null, [
                'order_number' => (string)($session['metadata']['order_number'] ?? $session['client_reference_id'] ?? $orderNumber),
                'session_id' => $transactionId,
                'payment_status' => (string)($session['payment_status'] ?? ''),
            ]);
        }

        if (str_starts_with($transactionId, 'pi_')) {
            $pi = $this->request('GET', '/payment_intents/' . rawurlencode($transactionId));
            $paid = ((string)($pi['status'] ?? '')) === 'succeeded';
            return new PaymentResult($paid ? 'paid' : 'pending', $transactionId, null, [
                'order_number' => (string)($pi['metadata']['order_number'] ?? $orderNumber),
                'status' => (string)($pi['status'] ?? ''),
            ]);
        }

        return new PaymentResult('pending', $transactionId, null, ['order_number' => $orderNumber]);
    }

    public function refund(RefundRequest $request): PaymentResult
    {
        $txId = $request->transactionId;
        if (str_starts_with($txId, 'cs_')) {
            $session = $this->request('GET', '/checkout/sessions/' . rawurlencode($txId));
            $txId = (string)($session['payment_intent'] ?? '');
            if ($txId === '') {
                throw new \RuntimeException('无法从 Stripe Checkout Session 解析 payment_intent');
            }
        }

        $params = [
            'payment_intent' => $txId,
            'amount' => (string)$request->amount->minorAmount,
        ];
        if ($request->reason !== '') {
            $params['metadata[reason]'] = substr($request->reason, 0, 450);
        }

        $res = $this->request('POST', '/refunds', $params, 'refund_' . $txId . '_' . $request->amount->minorAmount);
        return new PaymentResult('refunded', (string)($res['id'] ?? $txId), null, [
            'refund_id' => (string)($res['id'] ?? ''),
            'status' => (string)($res['status'] ?? ''),
        ]);
    }

    private function request(string $method, string $path, array $formParams = [], ?string $idempotencyKey = null): array
    {
        $secretKey = trim((string)$this->plugin->settings()->get('secret_key', ''));
        if ($secretKey === '') {
            throw new \RuntimeException('Stripe Secret Key 未配置');
        }

        $ch = curl_init(self::API_BASE . $path);
        if ($ch === false) {
            throw new \RuntimeException('无法初始化 cURL');
        }

        $headers = [
            'Authorization: Bearer ' . $secretKey,
            'Stripe-Version: 2024-06-20',
        ];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($formParams);
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException('Stripe API 请求失败：' . $curlErr);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Stripe API 返回无效响应（HTTP {$httpCode}）");
        }
        if ($httpCode >= 400) {
            $msg = (string)($decoded['error']['message'] ?? "HTTP {$httpCode}");
            throw new \RuntimeException('Stripe 错误：' . $msg);
        }

        return $decoded;
    }
}
