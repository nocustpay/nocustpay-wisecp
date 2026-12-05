<?php

namespace WISECP\Modules\Payment;

use LinkGenerator;
use Money;
use NoCustPay\CheckoutSession;
use NoCustPay\Currency;
use NoCustPay\Exception\InsufficientBalance;
use NoCustPay\Exception\InvalidSignature;
use NoCustPay\Exception\ValidationError;
use NoCustPay\Payment;
use NoCustPay\Site;
use NoCustPay\Webhook;
use NoCustPayWiseCp\CheckoutPayer;
use NoCustPayWiseCp\Confirmer;
use NoCustPayWiseCp\Logger;
use NoCustPayWiseCp\PaymentStarter;
use NoCustPayWiseCp\Settings;
use PaymentGatewayModule;
use Throwable;
use WDB;

require_once __DIR__ . '/vendor/autoload.php';

class NoCustPay extends PaymentGatewayModule
{
    private const UNAVAILABLE_COPY = 'Crypto payment is unavailable right now, please choose another method.';
    private const BALANCE_NOTICE = 'Your NoCustPay balance is too low; top up to keep accepting crypto.';
    private const SECRET_FIELDS = ['api_key', 'webhook_secret'];
    private const PAID_STATUS = 'paid';
    private const LOCK_SECONDS = 10;
    private const DEFAULT_PAY_LABEL = 'Pay with NoCustPay';

    public function config_fields()
    {
        $settings = $this->config['settings'] ?? [];

        return [
            'api_key' => [
                'name' => $this->label('api-key', 'API key'),
                'description' => $this->label('api-key-desc', 'Needs the payments:write and payments:read permissions.'),
                'type' => 'password',
                'value' => '',
                'placeholder' => $this->savedPlaceholder($settings, 'api_key'),
            ],
            'webhook_secret' => [
                'name' => $this->label('webhook-secret', 'Webhook signing secret'),
                'description' => $this->label('webhook-secret-desc', 'Copy it from the Webhooks page of the NoCustPay dashboard.'),
                'type' => 'password',
                'value' => '',
                'placeholder' => $this->savedPlaceholder($settings, 'webhook_secret'),
            ],
            'sandbox' => [
                'name' => $this->label('sandbox', 'Sandbox mode'),
                'description' => $this->label('sandbox-desc', 'Use your NoCustPay sandbox API key and webhook secret. Payments are simulated and no real money moves.'),
                'type' => 'approval',
                'value' => 1,
                'checked' => (bool) (int) ($settings['sandbox'] ?? 0),
            ],
            'pay_label' => [
                'name' => $this->label('pay-label', 'Pay button label'),
                'description' => $this->label('pay-label-desc', 'The text on the payment button. Leave blank to use the default.'),
                'type' => 'text',
                'value' => $this->settings()->payLabel(),
                'placeholder' => $this->defaultPayLabel(),
            ],
            'webhook_url' => [
                'name' => $this->label('webhook-url', 'Webhook URL'),
                'type' => 'output',
                'value' => '<code>' . htmlspecialchars((string) ($this->links['callback'] ?? ''), ENT_QUOTES) . '</code>',
            ],
            'debug' => [
                'name' => $this->label('debug', 'Debug log'),
                'description' => $this->label('debug-desc', 'Write request ids and payment statuses to the PHP error log. Errors are always logged.'),
                'type' => 'approval',
                'value' => 1,
                'checked' => (bool) (int) ($settings['debug'] ?? 0),
            ],
        ];
    }

    public function controller_settings($extraFields = []): array
    {
        $saved = $this->config['settings'] ?? [];
        $posted = is_array($_POST['fields'] ?? null) ? $_POST['fields'] : [];

        foreach (self::SECRET_FIELDS as $key) {
            $value = $posted[$key] ?? '';
            if (! is_string($value) || trim($value) === '' || str_starts_with($value, '*')) {
                $posted[$key] = (string) ($saved[$key] ?? '');
            }
        }

        $_POST['fields'] = $posted;

        return parent::controller_settings($extraFields);
    }

    public function area($params = [])
    {
        $logger = $this->logger();
        $checkoutId = (int) ($params['checkout_id'] ?? $this->checkout_id);
        $currency = strtoupper((string) ($params['currency'] ?? ''));

        if (! Currency::isSupported($currency)) {
            $logger->error(sprintf('Checkout %d: currency %s is not supported.', $checkoutId, $currency));
            $this->error = self::UNAVAILABLE_COPY;

            return '';
        }

        try {
            $checkout = (array) $this->get_checkout($checkoutId);
            $redirectUrl = (new PaymentStarter($this->settings()->client(), $this->siteFingerprint()))->redirectUrlFor(
                CheckoutPayer::fromClientInfo($params['clientInfo'] ?? [], (string) ($_SERVER['HTTP_HOST'] ?? '')),
                $checkoutId,
                (float) ($params['amount'] ?? 0),
                $currency,
                $this->callbackUrl($checkoutId),
                (int) strtotime((string) ($checkout['cdate'] ?? ''))
            );
        } catch (Throwable $throwable) {
            $this->reportFailure($throwable, $checkoutId);

            return '';
        }

        $amountDue = Money::formatter_symbol((float) ($params['amount'] ?? 0), (int) ($params['currency_id'] ?? 0));

        return $this->payPaneMarkup($redirectUrl, (string) $amountDue);
    }

    public function callback()
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            return $this->handleWebhook();
        }

        return $this->handleReturn();
    }

    private function handleWebhook()
    {
        try {
            $event = Webhook::receive($this->settings()->webhookSecret());
        } catch (InvalidSignature) {
            $this->respond(401, 'Invalid signature');
        }

        $payment = $event->payment();
        $checkoutId = $this->checkoutIdIn($payment->metadata());
        if ($checkoutId === 0) {
            $this->respond(200, 'Ignored');
        }

        if (! $this->loadCheckout($checkoutId)) {
            $this->respond(404, 'Checkout not found');
        }

        try {
            $result = $this->confirmedResult($payment, $checkoutId);
        } catch (Throwable $throwable) {
            $this->logger()->error(sprintf('Webhook for checkout %d failed: %s', $checkoutId, $throwable->getMessage()));
            $this->respond(500, 'Error');
        }

        if ($result === null) {
            $this->respond(503, 'Checkout busy, retry later');
        }

        return $result + ['callback_message' => 'OK'];
    }

    private function handleReturn()
    {
        $checkoutId = $this->requestedInteger('custom_id');
        if (! $this->loadCheckout($checkoutId)) {
            $this->error = 'Checkout ID unknown';

            return false;
        }

        $sessionId = $this->requestedSessionId();
        if ($sessionId === '') {
            return $this->confirmer()->pending($checkoutId, Confirmer::AWAITING);
        }

        try {
            $session = $this->settings()->client()->checkoutSessions->retrieve($sessionId);
            if ($this->checkoutIdIn($session->metadata()) !== $checkoutId) {
                return $this->confirmer()->pending($checkoutId, Confirmer::AWAITING);
            }

            return $this->confirmedResult($session, $checkoutId) ?? $this->confirmer()->pending($checkoutId, Confirmer::AWAITING);
        } catch (Throwable $throwable) {
            $this->logger()->error(sprintf('Return for checkout %d failed: %s', $checkoutId, $throwable->getMessage()));

            return $this->confirmer()->pending($checkoutId, Confirmer::AWAITING);
        }
    }

    private function confirmedResult(CheckoutSession|Payment $payment, int $checkoutId): ?array
    {
        if (! $payment->isPending() && ! $this->lockUntilShutdown($checkoutId)) {
            return null;
        }

        $checkout = (array) $this->get_checkout($checkoutId);

        return $this->confirmer()->resultFor(
            $payment,
            strtolower((string) ($checkout['status'] ?? '')) === self::PAID_STATUS,
            $checkoutId,
            $this->checkoutCurrencyCode(),
            $this->checkout_currency(),
            $this->amountDue()
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function checkoutIdIn(array $metadata): int
    {
        if (($metadata['platform'] ?? null) !== PaymentStarter::SLUG || ($metadata['site'] ?? null) !== $this->siteFingerprint()) {
            return 0;
        }

        $checkoutId = $metadata['invoice_id'] ?? '';

        return is_string($checkoutId) && ctype_digit($checkoutId) ? (int) $checkoutId : 0;
    }

    private function lockUntilShutdown(int $checkoutId): bool
    {
        $lock = sprintf("'nocustpay_wisecp_%d'", $checkoutId);
        $statement = WDB::query('SELECT GET_LOCK(' . $lock . ', ' . self::LOCK_SECONDS . ')');
        if ($statement === false || (int) $statement->fetchColumn() !== 1) {
            return false;
        }

        register_shutdown_function(static fn () => WDB::query('SELECT RELEASE_LOCK(' . $lock . ')'));

        return true;
    }

    private function loadCheckout(int $checkoutId): bool
    {
        $checkout = $checkoutId > 0 ? $this->get_checkout($checkoutId) : false;
        if (! $checkout) {
            return false;
        }

        $this->set_checkout($checkout);

        return true;
    }

    private function checkoutCurrencyCode(): string
    {
        return (string) $this->cid_convert_code($this->checkout_currency());
    }

    private function amountDue(): string
    {
        $currency = $this->checkoutCurrencyCode();

        return number_format((float) $this->checkout_total(), Currency::isSupported($currency) ? Currency::precision($currency) : 2, '.', '');
    }

    private function siteFingerprint(): string
    {
        $callback = parse_url((string) ($this->links['callback'] ?? ''));
        $origin = is_array($callback) && isset($callback['scheme'], $callback['host'])
            ? $callback['scheme'] . '://' . $callback['host'] . (isset($callback['port']) ? ':' . $callback['port'] : '')
            : '';

        return Site::fingerprint($origin);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function savedPlaceholder(array $settings, string $key): string
    {
        return ($settings[$key] ?? '') !== '' ? '********' : '';
    }

    private function callbackUrl(int $checkoutId): string
    {
        return LinkGenerator::wQS($this->links['callback'], ['custom_id' => $checkoutId]);
    }

    private function payPaneMarkup(string $checkoutUrl, string $amountDue): string
    {
        $buttonLabel = $this->settings()->payLabel() ?: $this->defaultPayLabel();

        return '<div class="d-grid">'
            . '<span class="price-chip num-tabular mb-2">' . htmlspecialchars($amountDue, ENT_QUOTES) . '</span>'
            . '<a class="btn btn-primary btn-lg" href="' . htmlspecialchars($checkoutUrl, ENT_QUOTES) . '">' . htmlspecialchars($buttonLabel, ENT_QUOTES) . '</a>'
            . '</div>';
    }

    private function defaultPayLabel(): string
    {
        return $this->label('pay-button', self::DEFAULT_PAY_LABEL);
    }

    private function reportFailure(Throwable $throwable, int $checkoutId): void
    {
        $this->logger()->error(sprintf('Checkout %d: %s: %s', $checkoutId, $throwable::class, $throwable->getMessage()));
        $this->error = self::UNAVAILABLE_COPY;

        if ($throwable instanceof ValidationError) {
            $this->error = $throwable->getMessage();
        }

        if ($throwable instanceof InsufficientBalance) {
            $this->logger()->error(self::BALANCE_NOTICE);
        }
    }

    private function requestedInteger(string $key): int
    {
        $value = $_GET[$key] ?? '';

        return is_string($value) && ctype_digit($value) ? (int) $value : 0;
    }

    private function requestedSessionId(): string
    {
        $value = $_GET['session_id'] ?? '';

        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,100}$/', $value) === 1 ? $value : '';
    }

    private function respond(int $status, string $body): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
        exit;
    }

    private function label(string $key, string $default): string
    {
        return (string) ($this->lang[$key] ?? $default);
    }

    private function settings(): Settings
    {
        return new Settings($this->config['settings'] ?? []);
    }

    private function logger(): Logger
    {
        return new Logger($this->settings());
    }

    private function confirmer(): Confirmer
    {
        return new Confirmer($this->logger());
    }
}
