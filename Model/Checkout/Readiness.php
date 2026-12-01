<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Quote\Model\Quote;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerPool;

/**
 * Finds out what keeps a session from being paid. No error messages means ready for payment.
 */
class Readiness
{
    public function __construct(
        private readonly Config $config,
        private readonly HandlerPool $handlerPool
    ) {
    }

    /**
     * @return array<int, array<string, string>> protocol messages of type "error"
     */
    public function evaluate(Session $session, Quote $quote): array
    {
        $storeId = $session->storeId;
        $messages = $this->itemMessages($session, $quote);

        if (!$quote->hasItems() && $messages === []) {
            $messages[] = $this->error('missing', (string)__('The checkout session has no items.'), '$.line_items');
        }
        if (!$this->config->isGuestCheckoutAllowed($storeId)) {
            $messages[] = $this->error(
                'requires_sign_in',
                (string)__('This store does not allow guest checkout.'),
                null,
                'requires_buyer_input'
            );
        }
        if ($quote->hasItems() && !$quote->isVirtual()) {
            $messages = array_merge($messages, $this->fulfillmentMessages($quote));
        }
        if ($quote->hasItems() && !$quote->validateMinimumAmount()) {
            $messages[] = $this->error(
                'minimum_not_met',
                (string)__('The minimum order amount of this store is not reached.'),
                '$.line_items'
            );
        }
        if ($this->handlerPool->getAvailable($storeId) === []) {
            $messages[] = $this->error('unsupported', (string)__('No payment method is available for this session.'));
        }

        return $messages;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function itemMessages(Session $session, Quote $quote): array
    {
        $indexes = [];
        foreach ($session->data['items'] ?? [] as $index => $item) {
            $indexes[$item['id']] = $index;
        }

        $messages = [];
        foreach ($session->data['unavailable'] ?? [] as $sku => $failure) {
            $messages[] = $this->error(
                $failure['code'],
                sprintf('%s: %s', $failure['name'], $failure['message']),
                sprintf('$.line_items[%d]', $indexes[$sku] ?? 0)
            );
        }
        foreach ($quote->getAllVisibleItems() as $item) {
            if (!$item->getHasError()) {
                continue;
            }
            $messages[] = $this->error(
                $item->getProduct()->isSalable() ? 'quantity_exceeded' : 'out_of_stock',
                sprintf('%s: %s', $item->getName(), $item->getMessage() ?: __('This item is not available.')),
                sprintf('$.line_items[%d]', $indexes[(string)$item->getSku()] ?? 0)
            );
        }

        return $messages;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function fulfillmentMessages(Quote $quote): array
    {
        $address = $quote->getShippingAddress();
        if (!$address->getCountryId()) {
            return [$this->error(
                'missing',
                (string)__('A fulfillment address is required.'),
                '$.fulfillment_details.address'
            )];
        }

        $messages = [];
        if (!$address->getTelephone() && $this->config->isTelephoneRequired((int)$quote->getStoreId())) {
            $messages[] = $this->error(
                'missing',
                (string)__('A phone number is required.'),
                '$.fulfillment_details.phone_number'
            );
        } else {
            $errors = $address->validate();
            if (is_array($errors)) {
                $messages[] = $this->error(
                    'invalid',
                    implode(' ', array_map('strval', $errors)),
                    '$.fulfillment_details.address'
                );
            }
        }

        if (!$address->getShippingMethod()) {
            $messages[] = $this->error(
                'unsupported',
                (string)__('No fulfillment option is available for this address.'),
                '$.fulfillment_details.address'
            );
        }

        return $messages;
    }

    /**
     * @return array<string, string>
     */
    public function error(
        string $code,
        string $content,
        ?string $param = null,
        string $resolution = 'recoverable'
    ): array {
        $message = ['type' => 'error', 'code' => $code, 'resolution' => $resolution];
        if ($param !== null) {
            $message['param'] = $param;
        }

        return $message + ['content_type' => 'plain', 'content' => $content];
    }
}
