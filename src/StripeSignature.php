<?php
declare(strict_types=1);

namespace Shopagg\Stripe;

final class StripeSignature
{
    /**
     * 验证 Stripe-Signature 头（t=<unix>,v1=<hex_hmac_sha256>）。
     */
    public static function verify(
        string $rawPayload,
        string $signatureHeader,
        string $webhookSecret,
        int $toleranceSeconds = 300,
        ?int $now = null
    ): void {
        if ($webhookSecret === '') {
            throw new \RuntimeException('Stripe Webhook Signing Secret 未配置');
        }
        if (trim($signatureHeader) === '') {
            throw new \InvalidArgumentException('缺少 Stripe-Signature 请求头');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't' && ctype_digit($kv[1])) {
                $timestamp = (int)$kv[1];
            } elseif ($kv[0] === 'v1' && $kv[1] !== '') {
                $signatures[] = $kv[1];
            }
        }

        if ($timestamp === null || empty($signatures)) {
            throw new \InvalidArgumentException('Stripe-Signature 格式无效');
        }

        $now = $now ?? time();
        if ($toleranceSeconds > 0 && abs($now - $timestamp) > $toleranceSeconds) {
            throw new \InvalidArgumentException('Stripe Webhook 时间戳已超出允许容差');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawPayload, $webhookSecret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return;
            }
        }

        throw new \InvalidArgumentException('Stripe Webhook 签名校验失败');
    }
}
