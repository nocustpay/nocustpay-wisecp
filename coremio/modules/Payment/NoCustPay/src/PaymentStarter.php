<?php

declare(strict_types=1);

namespace NoCustPayWiseCp;

use NoCustPay\CheckoutSession;
use NoCustPay\Client;
use NoCustPay\Currency;
use NoCustPay\Data\CreateCheckoutSessionData;

final class PaymentStarter
{
    public const SLUG = 'wisecp';
    public const VERSION = '1.0.0';

    public function __construct(
        private readonly Client $client,
        private readonly string $site
    ) {
    }

    public function redirectUrlFor(CheckoutPayer $payer, int $checkoutId, float $amount, string $currency, string $returnUrl, int $checkoutCreatedAt): string
    {
        $request = CreateCheckoutSessionData::make($payer->name, $payer->email, number_format($amount, Currency::precision($currency), '.', ''), $currency)
            ->withDescription(sprintf('Checkout #%d – %s', $checkoutId, $payer->siteName))
            ->withSuccessUrl($returnUrl)
            ->withCancelUrl($returnUrl)
            ->withWebhookUrl($returnUrl)
            ->withMetadata([
                'platform' => self::SLUG,
                'invoice_id' => (string) $checkoutId,
                'plugin_version' => self::VERSION,
                'site' => $this->site,
            ]);
        $fields = $request->toArray();
        $externalId = sprintf('%s-%s-%d-%s-%s', self::SLUG, $this->site, $checkoutId, $fields['amount'], $fields['currency']);

        $session = $this->client->checkoutSessions->create($request->withExternalId($externalId));
        if ($session->isExpired() || $session->isCancelled() || $this->predates($session, $checkoutCreatedAt)) {
            $session = $this->client->checkoutSessions->create($request->withExternalId($externalId . '-' . time()));
        }

        if ($session->isPending()) {
            return $session->url();
        }

        return $returnUrl . (str_contains($returnUrl, '?') ? '&' : '?') . http_build_query(['session_id' => $session->id()]);
    }

    private function predates(CheckoutSession $session, int $checkoutCreatedAt): bool
    {
        $createdAt = strtotime((string) $session->createdAt());

        return $createdAt !== false && $checkoutCreatedAt > 0 && $createdAt < $checkoutCreatedAt;
    }
}
