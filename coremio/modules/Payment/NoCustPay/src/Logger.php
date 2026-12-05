<?php

declare(strict_types=1);

namespace NoCustPayWiseCp;

final class Logger
{
    private const PREFIX = 'NoCustPay Crypto: ';

    public function __construct(private readonly Settings $settings)
    {
    }

    public function error(string $message): void
    {
        error_log(self::PREFIX . $message);
    }

    public function debug(string $message): void
    {
        if (! $this->settings->isDebug()) {
            return;
        }

        error_log(self::PREFIX . $message);
    }
}
