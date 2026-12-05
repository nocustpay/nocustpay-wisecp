<?php

declare(strict_types=1);

namespace NoCustPayWiseCp;

use NoCustPay\Amount;
use NoCustPay\CheckoutSession;
use NoCustPay\Payment;

final class Confirmer
{
    public const AWAITING = 'Awaiting payment confirmation from NoCustPay.';

    public function __construct(private readonly Logger $logger)
    {
    }

    /**
     * @return array{status: string, checkout_id: int, message: array<string, string>|string, paid?: array{amount: float, currency: int}}
     */
    public function resultFor(CheckoutSession|Payment $payment, bool $checkoutPaid, int $checkoutId, string $currencyCode, int $currencyId, string $amountDue): array
    {
        $this->logger->debug(sprintf('Checkout %d, NoCustPay payment %s: %s', $checkoutId, $payment->id(), $payment->status()));

        if ($payment->isPending()) {
            return $this->pending($checkoutId, self::AWAITING);
        }

        if ($checkoutPaid) {
            $this->logger->debug(sprintf('Checkout %d is already paid: %s', $checkoutId, $this->noteFor($payment, 'Nothing applied.')));

            return ['status' => 'successful', 'checkout_id' => $checkoutId, 'message' => ['Transaction ID' => $payment->id()]];
        }

        if ($payment->isUnderpaid()) {
            return $this->pending($checkoutId, $this->logged($checkoutId, $this->noteFor($payment, 'Not applied; review the payment in the NoCustPay dashboard.')));
        }

        if ($payment->isExpired() || $payment->isCancelled()) {
            return ['status' => 'error', 'checkout_id' => $checkoutId, 'message' => $this->logged($checkoutId, $this->noteFor($payment, 'The payment was not completed.'))];
        }

        if (! $payment->isPaid() && ! $payment->isOverpaid()) {
            return $this->pending($checkoutId, self::AWAITING);
        }

        if (strcasecmp($payment->currency(), $currencyCode) !== 0 || ! Amount::equals($payment->amount(), $amountDue, $currencyCode)) {
            return $this->pending($checkoutId, $this->logged($checkoutId, $this->noteFor($payment, sprintf('Amount or currency does not match the checkout total %s %s, not applied.', $amountDue, $currencyCode))));
        }

        if ($payment->isOverpaid()) {
            $this->logged($checkoutId, $this->noteFor($payment, 'Overpaid; refund the difference manually if needed.'));
        }

        return [
            'status' => 'successful',
            'checkout_id' => $checkoutId,
            'message' => ['Transaction ID' => $payment->id()],
            'paid' => ['amount' => (float) $payment->amount(), 'currency' => $currencyId],
        ];
    }

    /**
     * @return array{status: string, checkout_id: int, message: string}
     */
    public function pending(int $checkoutId, string $message): array
    {
        return ['status' => 'pending', 'checkout_id' => $checkoutId, 'message' => $message];
    }

    private function logged(int $checkoutId, string $note): string
    {
        $this->logger->error(sprintf('Checkout %d: %s', $checkoutId, $note));

        return $note;
    }

    private function noteFor(CheckoutSession|Payment $payment, string $text): string
    {
        $parts = [sprintf('NoCustPay payment %s: %s.', $payment->id(), $payment->status()), $text];

        if ($payment instanceof Payment) {
            $received = trim(($payment->receivedAmount() ?? '') . ' ' . ($payment->coin() ?? ''));
            $parts[] = $received === '' ? '' : 'Received ' . $received . ($payment->network() !== null ? ' on ' . $payment->network() : '') . '.';
            $transaction = trim(($payment->txHash() ?? '') . ' ' . ($payment->explorerUrl() ?? ''));
            $parts[] = $transaction === '' ? '' : 'Tx ' . $transaction;
        }

        return implode(' ', array_filter($parts));
    }
}
