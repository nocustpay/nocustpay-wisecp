<?php

declare(strict_types=1);

namespace NoCustPayWiseCp;

use NoCustPay\Client;

final class Settings
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(private readonly array $values)
    {
    }

    public function webhookSecret(): string
    {
        return $this->text('webhook_secret');
    }

    public function payLabel(): string
    {
        return $this->text('pay_label');
    }

    public function isSandbox(): bool
    {
        return (int) ($this->values['sandbox'] ?? 0) === 1;
    }

    public function isDebug(): bool
    {
        return (int) ($this->values['debug'] ?? 0) === 1;
    }

    public function client(): Client
    {
        return Client::make($this->text('api_key'), $this->isSandbox());
    }

    private function text(string $key): string
    {
        $value = $this->values[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
