<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Payment\Stripe;

use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Exception\PaymentDeclinedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\PaymentResult;

/**
 * Card payments through Stripe: the agent delivers a Shared Payment Token (spt_...),
 * which is charged with a PaymentIntent on the merchant's own Stripe account.
 *
 * @see https://docs.stripe.com/agentic-commerce/concepts/shared-payment-tokens
 */
class SharedPaymentTokenHandler implements HandlerInterface
{
    public const ID = 'card_tokenized';

    public function __construct(
        private readonly Client $client,
        private readonly Config $config,
        private readonly MinorUnits $minorUnits,
        private readonly LoggerInterface $logger
    ) {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function isAvailable(int $storeId): bool
    {
        return $this->config->isStripeEnabled($storeId);
    }

    /**
     * @inheritDoc
     */
    public function describe(int $storeId, string $currencyCode): array
    {
        $secretKey = (string)$this->config->getStripeSecretKey($storeId);
        $config = [
            'psp' => 'stripe',
            'accepted_brands' => $this->config->getStripeAcceptedBrands($storeId),
            'supports_3ds' => false,
            'environment' => str_contains($secretKey, '_test_') ? 'sandbox' : 'production',
        ];
        if ($this->config->getStripeAccountId($storeId) !== null) {
            $config = ['merchant_id' => $this->config->getStripeAccountId($storeId)] + $config;
        }

        return [
            'id' => self::ID,
            'name' => 'dev.acp.tokenized.card',
            'display_name' => (string)__('Card'),
            'version' => '2026-01-22',
            'spec' => 'https://acp.dev/handlers/tokenized.card',
            'requires_delegate_payment' => true,
            'requires_pci_compliance' => false,
            'psp' => 'stripe',
            'config_schema' => 'https://acp.dev/schemas/handlers/tokenized.card/config.json',
            'instrument_schemas' => ['https://acp.dev/schemas/handlers/tokenized.card/instrument.json'],
            'config' => $config,
        ];
    }

    /**
     * @inheritDoc
     */
    public function charge(Order $order, array $paymentData): PaymentResult
    {
        $storeId = (int)$order->getStoreId();
        $currency = (string)$order->getOrderCurrencyCode();

        $response = $this->client->post(
            '/v1/payment_intents',
            [
                'amount' => $this->minorUnits->fromAmount($order->getGrandTotal(), $currency),
                'currency' => strtolower($currency),
                'payment_method_data[shared_payment_granted_token]' => (string)$paymentData['token'],
                'confirm' => 'true',
                'description' => 'Order ' . $order->getIncrementId(),
                'metadata[order_increment_id]' => (string)$order->getIncrementId(),
                'metadata[integration]' => 'magento_acp',
            ],
            $storeId,
            // One charge per order and token, even if the request is sent twice.
            'acp-' . hash('sha256', $storeId . '|' . $order->getIncrementId() . '|' . $paymentData['token'])
        );

        $intent = $response['body'];
        $status = (string)($intent['status'] ?? '');
        if ($response['status'] >= 200 && $response['status'] < 300 && $status === 'succeeded') {
            return new PaymentResult((string)$intent['id'], $this->details($intent));
        }

        $this->logger->warning('ACP: Stripe did not accept the payment', [
            'order' => $order->getIncrementId(),
            'http_status' => $response['status'],
            'intent_status' => $status,
            'error_code' => $intent['error']['code'] ?? null,
            'decline_code' => $intent['error']['decline_code'] ?? null,
        ]);

        // A PaymentIntent that waits for the buyer (3-D Secure) cannot be finished here: release it.
        if (isset($intent['id']) && $status !== '' && $status !== 'canceled') {
            $this->client->post('/v1/payment_intents/' . rawurlencode((string)$intent['id']) . '/cancel', [], $storeId);
        }

        throw new PaymentDeclinedException(
            $status === 'requires_action'
                ? __('The payment needs additional authentication, which this store cannot perform.')
                : __('The payment was declined.')
        );
    }

    public function refund(string $transactionId, int $storeId): void
    {
        $response = $this->client->post('/v1/refunds', ['payment_intent' => $transactionId], $storeId);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new \RuntimeException(sprintf('Stripe refund of %s failed.', $transactionId));
        }
    }

    /**
     * @param array<string, mixed> $intent
     * @return array<string, string>
     */
    private function details(array $intent): array
    {
        $details = ['stripe_payment_intent' => (string)$intent['id']];
        $charge = $intent['latest_charge'] ?? null;
        if (is_string($charge)) {
            $details['stripe_charge'] = $charge;
        }
        $card = is_array($charge) ? ($charge['payment_method_details']['card'] ?? null) : null;
        if (is_array($card)) {
            $details['card_brand'] = (string)($card['brand'] ?? '');
            $details['card_last4'] = (string)($card['last4'] ?? '');
        }

        return array_filter($details, static fn (string $value): bool => $value !== '');
    }
}
