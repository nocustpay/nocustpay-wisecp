<?php

declare(strict_types=1);

namespace NoCustPayWiseCp;

final readonly class CheckoutPayer
{
    public function __construct(
        public string $name,
        public string $email,
        public string $siteName
    ) {
    }

    /**
     * @param array<string, mixed>|object $clientInfo
     */
    public static function fromClientInfo(array|object $clientInfo, string $siteName): self
    {
        $info = (array) $clientInfo;
        $email = self::text($info, 'email');
        $name = self::text($info, 'full_name');
        if ($name === '') {
            $name = trim(self::text($info, 'name') . ' ' . self::text($info, 'surname'));
        }

        return new self($name !== '' ? $name : $email, $email, $siteName);
    }

    /**
     * @param array<mixed> $info
     */
    private static function text(array $info, string $key): string
    {
        $value = $info[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
