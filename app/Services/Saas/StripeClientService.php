<?php

namespace App\Services\Saas;

use RuntimeException;
use Stripe\Event;
use Stripe\StripeClient;
use Stripe\Webhook;

class StripeClientService
{
    private ?StripeClient $client = null;

    public function __construct(
        private readonly SaasSettingsService $settings
    ) {
    }

    public function isEnabled(): bool
    {
        return (bool) config('stripe.enabled', false)
            && $this->settings->isStripeEnabled();
    }

    public function getMode(): string
    {
        $mode = config('stripe.mode', 'test');

        if (!in_array($mode, ['test', 'live'], true)) {
            throw new RuntimeException(
                'Invalid Stripe operating mode.'
            );
        }

        return $mode;
    }

    public function isTestMode(): bool
    {
        return $this->getMode() === 'test';
    }

    public function isLiveMode(): bool
    {
        return $this->getMode() === 'live';
    }

    public function hasApiCredentials(): bool
    {
        try {
            $this->validateApiCredentials();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function getWebhookSecret(): string
    {
        $mode = $this->getMode();

        $secret = config(
            'stripe.webhook.secrets.' . $mode
        );

        if (
            !is_string($secret)
            || !str_starts_with($secret, 'whsec_')
            || strlen($secret) <= 6
        ) {
            throw new RuntimeException(
                'Stripe webhook signing secret is not configured '
                . 'for the selected operating mode.'
            );
        }

        return $secret;
    }

    public function hasWebhookSecret(): bool
    {
        try {
            $this->getWebhookSecret();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function isReady(): bool
    {
        return $this->isEnabled()
            && $this->hasApiCredentials()
            && $this->hasWebhookSecret();
    }

    public function getClient(): StripeClient
    {
        $this->assertReady();

        return $this->buildClient();
    }

    public function getReconciliationClient(): StripeClient
    {
        if (!config('stripe.enabled', false)) {
            throw new RuntimeException(
                'Stripe integration is disabled.'
            );
        }

        $this->validateApiCredentials();

        return $this->buildClient();
    }

    public function getPublishableKey(): string
    {
        $this->assertReady();

        return (string) config(
            'stripe.publishable_key'
        );
    }

    public function assertReady(): void
    {
        if (!$this->isEnabled()) {
            throw new RuntimeException(
                'Stripe billing is disabled.'
            );
        }

        $this->validateApiCredentials();

        $this->getWebhookSecret();
    }

    public function verifyWebhook(
        string $payload,
        string $signature
    ): Event {
        $secret = $this->getWebhookSecret();

        if ($payload === '' || trim($signature) === '') {
            throw new RuntimeException(
                'Invalid Stripe webhook request.'
            );
        }

        $event = Webhook::constructEvent(
            $payload,
            $signature,
            $secret,
            (int) config(
                'stripe.webhook.tolerance',
                300
            )
        );

        $this->assertEventMode($event);

        return $event;
    }

    public function assertEventMode(
        Event $event
    ): void {
        $expectedLiveMode = $this->isLiveMode();

        if (
            !is_bool($event->livemode)
            || $event->livemode !== $expectedLiveMode
        ) {
            throw new RuntimeException(
                'Stripe webhook mode does not match '
                . 'the configured operating mode.'
            );
        }
    }

    public function getStatus(): array
    {
        return [
            'environment_enabled' =>
                (bool) config('stripe.enabled', false),

            'commercial_enabled' =>
                $this->settings->isStripeEnabled(),

            'enabled' => $this->isEnabled(),

            'mode' => $this->getMode(),

            'api_credentials_configured' =>
                $this->hasApiCredentials(),

            'webhook_secret_configured' =>
                $this->hasWebhookSecret(),

            'api_version' =>
                config('stripe.api_version'),

            'ready' => $this->isReady(),
        ];
    }

    private function buildClient(): StripeClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $configuration = [
            'api_key' => (string) config(
                'stripe.secret_key'
            ),

            'max_network_retries' => max(
                0,
                min(
                    5,
                    (int) config(
                        'stripe.max_network_retries',
                        2
                    )
                )
            ),
        ];

        $apiVersion = config('stripe.api_version');

        if (
            is_string($apiVersion)
            && trim($apiVersion) !== ''
        ) {
            $configuration['stripe_version'] =
                trim($apiVersion);
        }

        $this->client = new StripeClient(
            $configuration
        );

        return $this->client;
    }

    private function validateApiCredentials(): void
    {
        $mode = $this->getMode();

        $secret = config('stripe.secret_key');
        $publishable = config('stripe.publishable_key');

        if (
            !is_string($secret)
            || trim($secret) === ''
            || !is_string($publishable)
            || trim($publishable) === ''
        ) {
            throw new RuntimeException(
                'Stripe API credentials are not configured.'
            );
        }

        $secretPrefix = 'sk_' . $mode . '_';
        $restrictedPrefix = 'rk_' . $mode . '_';
        $publishablePrefix = 'pk_' . $mode . '_';

        if (
            !str_starts_with($secret, $secretPrefix)
            && !str_starts_with(
                $secret,
                $restrictedPrefix
            )
        ) {
            throw new RuntimeException(
                'Stripe secret key does not match '
                . 'the configured operating mode.'
            );
        }

        if (!str_starts_with(
            $publishable,
            $publishablePrefix
        )) {
            throw new RuntimeException(
                'Stripe publishable key does not match '
                . 'the configured operating mode.'
            );
        }
    }
}
