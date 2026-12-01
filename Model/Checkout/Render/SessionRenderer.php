<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render;

use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Readiness;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Config as FeedConfig;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerPool;

/**
 * Builds the checkout session object: the authoritative state every endpoint returns.
 */
class SessionRenderer
{
    public function __construct(
        private readonly LineItems $lineItems,
        private readonly Totals $totals,
        private readonly Fulfillment $fulfillment,
        private readonly OrderRenderer $orderRenderer,
        private readonly Readiness $readiness,
        private readonly HandlerPool $handlerPool,
        private readonly FeedConfig $feedConfig,
        private readonly MinorUnits $minorUnits
    ) {
    }

    /**
     * @param array<int, array<string, string>> $extraMessages messages about the request just handled
     * @return array<string, mixed>
     */
    public function render(Session $session, ?Quote $quote, ?Order $order = null, array $extraMessages = []): array
    {
        $open = $session->status === Session::STATUS_OPEN || $session->status === Session::STATUS_IN_PROGRESS;
        $messages = $quote !== null && $open && !$session->isExpired()
            ? $this->readiness->evaluate($session, $quote)
            : [];
        $currency = (string)($quote?->getQuoteCurrencyCode() ?? $session->data['currency'] ?? '');

        $result = [
            'id' => $session->publicId,
            'protocol' => ['version' => Config::API_VERSION],
            'capabilities' => $this->capabilities($session, $currency),
        ];
        if (isset($session->data['buyer'])) {
            $result['buyer'] = $session->data['buyer'];
        }
        $result += [
            'status' => $this->status($session, $messages),
            'currency' => strtolower($currency),
            'line_items' => $this->lineItems->render($session, $quote),
        ];
        if (isset($session->data['fulfillment_details'])) {
            $result['fulfillment_details'] = $session->data['fulfillment_details'];
        }
        $result += [
            'fulfillment_options' => $quote === null ? [] : $this->fulfillment->options($quote),
            'selected_fulfillment_options' => $quote === null ? [] : $this->fulfillment->selected($quote),
            'totals' => $quote === null ? [] : $this->totals->forQuote($quote),
            'messages' => array_values(array_merge($extraMessages, $messages)),
            'links' => $this->links($session->storeId),
        ];
        if ($quote !== null && array_key_exists('discount_codes', $session->data)) {
            $result['discounts'] = $this->discounts($session, $quote);
        }
        foreach (['created_at' => $session->createdAt, 'updated_at' => $session->updatedAt,
                     'expires_at' => $session->expiresAt] as $field => $date) {
            if ($date !== null) {
                $result[$field] = gmdate('Y-m-d\TH:i:s\Z', (int)strtotime($date . ' UTC'));
            }
        }
        if ($order !== null) {
            $result['order'] = $this->orderRenderer->render($order, $session);
        }

        return $result;
    }

    /**
     * @param array<int, array<string, string>> $messages
     */
    private function status(Session $session, array $messages): string
    {
        if ($session->isExpired()) {
            return 'expired';
        }

        return match ($session->status) {
            Session::STATUS_COMPLETED => 'completed',
            Session::STATUS_CANCELED => 'canceled',
            Session::STATUS_IN_PROGRESS => 'complete_in_progress',
            default => $messages === [] ? 'ready_for_payment' : 'not_ready_for_payment',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function capabilities(Session $session, string $currency): array
    {
        $handlers = [];
        if ($session->isOpen()) {
            foreach ($this->handlerPool->getAvailable($session->storeId) as $handler) {
                $handlers[] = $handler->describe($session->storeId, $currency);
            }
        }
        $capabilities = [
            'payment' => ['handlers' => $handlers],
            // 3-D Secure and other interventions are not implemented, so nothing is offered or required.
            'interventions' => ['supported' => [], 'required' => [], 'enforcement' => 'conditional'],
        ];
        if (in_array('discount', $session->data['agent_extensions'] ?? [], true)) {
            $capabilities['extensions'] = [['name' => 'discount']];
        }

        return $capabilities;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function links(int $storeId): array
    {
        $links = [];
        foreach ([
                     'terms_of_use' => $this->feedConfig->getTermsUrl($storeId),
                     'privacy_policy' => $this->feedConfig->getPrivacyPolicyUrl($storeId),
                     'return_policy' => $this->feedConfig->getReturnPolicyUrl($storeId),
                 ] as $type => $url) {
            if ($url !== null) {
                $links[] = ['type' => $type, 'url' => $url];
            }
        }

        return $links;
    }

    /**
     * The discount extension's view: Magento applies one coupon code per quote.
     *
     * @return array<string, mixed>
     */
    private function discounts(Session $session, Quote $quote): array
    {
        $codes = array_values($session->data['discount_codes']);
        $appliedCode = (string)$quote->getCouponCode();
        $currency = (string)$quote->getQuoteCurrencyCode();
        $applied = $rejected = [];

        foreach ($codes as $index => $code) {
            if ($appliedCode !== '' && strcasecmp($code, $appliedCode) === 0) {
                $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
                $applied[] = [
                    'id' => $appliedCode,
                    'code' => $appliedCode,
                    'coupon' => [
                        'id' => $appliedCode,
                        'name' => (string)($address->getDiscountDescription() ?: $appliedCode),
                    ],
                    'amount' => $this->minorUnits->fromAmount(abs((float)$address->getDiscountAmount()), $currency),
                ];
                continue;
            }
            $rejected[] = $index === 0
                ? ['code' => $code, 'reason' => 'discount_code_invalid']
                : ['code' => $code, 'reason' => 'discount_code_combination_disallowed'];
        }

        return ['codes' => $codes, 'applied' => $applied, 'rejected' => $rejected];
    }
}
