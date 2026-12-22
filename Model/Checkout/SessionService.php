<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\AgenticCommerceProtocol\Exception\OfferChangedException;
use RunAsRoot\AgenticCommerceProtocol\Exception\PaymentDeclinedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render\SessionRenderer;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerPool;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession as SessionResource;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Queue;

/**
 * The checkout session operations: create, update, retrieve, complete, cancel.
 * Each returns the full session object.
 */
class SessionService
{
    public function __construct(
        private readonly SessionResource $sessionResource,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly QuoteFactory $quoteFactory,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly RequestParser $parser,
        private readonly QuoteUpdater $quoteUpdater,
        private readonly Readiness $readiness,
        private readonly SessionRenderer $renderer,
        private readonly HandlerPool $handlerPool,
        private readonly OrderPlacer $orderPlacer,
        private readonly Queue $webhookQueue,
        private readonly StaleSessionRecovery $staleSessionRecovery,
        private readonly Offer $offer,
        private readonly Config $config
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function create(array $body, int $storeId): array
    {
        $store = $this->storeManager->getStore($storeId);
        $currency = strtoupper((string)$store->getDefaultCurrencyCode());
        $requested = $body['currency'] ?? null;
        if ($requested !== null && (!is_string($requested) || strtoupper($requested) !== $currency)) {
            throw ApiException::invalid(
                sprintf('This store sells in %s only.', strtolower($currency)),
                '$.currency',
                'unsupported'
            );
        }

        /** @var Quote $quote */
        $quote = $this->quoteFactory->create();
        $quote->setStore($store);
        $quote->setIsActive(true);
        $quote->setCustomerIsGuest(true);
        $quote->setCheckoutMethod('guest');
        // Both addresses must exist before totals are collected: a virtual quote keeps its totals on the billing one.
        $quote->getBillingAddress();
        $quote->getShippingAddress();

        $session = new Session('cs_' . bin2hex(random_bytes(16)), $storeId);
        $session->data['currency'] = $currency;
        $lifetime = $this->config->getSessionLifetimeHours($storeId) * 3600;
        $session->expiresAt = gmdate('Y-m-d H:i:s', time() + $lifetime);

        $this->apply($session, $quote, $body, true);
        $this->quoteRepository->save($quote);
        $session->quoteId = (int)$quote->getId();
        $this->sessionResource->save($session);

        return $this->render($this->reload($session));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function update(string $sessionId, array $body, int $storeId): array
    {
        $session = $this->load($sessionId, $storeId);
        $this->assertOpen($session);
        $quote = $this->loadQuote($session);
        if ($quote === null) {
            throw ApiException::notFound();
        }

        $this->apply($session, $quote, $body, false);
        $this->quoteRepository->save($quote);
        $this->sessionResource->save($session);

        return $this->render($this->reload($session));
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $sessionId, int $storeId): array
    {
        return $this->render($this->load($sessionId, $storeId));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function cancel(string $sessionId, array $body, int $storeId): array
    {
        $session = $this->load($sessionId, $storeId);
        if (!$this->sessionResource->transition($session, [Session::STATUS_OPEN], Session::STATUS_CANCELED)) {
            throw new ApiException(405, 'not_cancelable', 'The checkout session is already completed or canceled.');
        }

        if (isset($body['intent_trace']) && is_array($body['intent_trace'])) {
            $session->data['intent_trace'] = $body['intent_trace'];
            $this->sessionResource->save($session);
        }
        $quote = $this->loadQuote($session);
        if ($quote !== null && $quote->getIsActive()) {
            $quote->setIsActive(false);
            $this->quoteRepository->save($quote);
        }

        return $this->render($this->reload($session), [[
            'type' => 'info',
            'content_type' => 'plain',
            'content' => (string)__('Checkout session has been canceled.'),
        ]]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function complete(string $sessionId, array $body, int $storeId): array
    {
        $session = $this->load($sessionId, $storeId);
        $this->assertOpen($session);
        $paymentData = $this->parser->paymentData($body);
        $buyer = $this->parser->buyer($body);
        $notes = $this->parser->orderNotes($body);

        $handler = $this->handlerPool->get($paymentData['handler_id'], $storeId);
        if ($handler === null) {
            throw ApiException::invalid(
                sprintf("The payment handler '%s' is not available.", $paymentData['handler_id']),
                '$.payment_data.handler_id'
            );
        }

        // From here on only one request may work on the session.
        if (!$this->sessionResource->transition($session, [Session::STATUS_OPEN], Session::STATUS_IN_PROGRESS)) {
            throw new ApiException(409, 'conflict', 'The checkout session is being completed by another request.');
        }

        try {
            $order = $this->placeOrder($session, $buyer, $notes, $handler, $paymentData);
        } catch (PaymentDeclinedException $exception) {
            $this->sessionResource->transition($session, [Session::STATUS_IN_PROGRESS], Session::STATUS_OPEN);

            return $this->render($this->reload($session), [
                $this->readiness->error('payment_declined', $exception->getMessage(), '$.payment_data'),
            ]);
        } catch (OfferChangedException) {
            $this->sessionResource->transition($session, [Session::STATUS_IN_PROGRESS], Session::STATUS_OPEN);

            return $this->render($this->reload($session), [
                $this->readiness->error(
                    'approval_required',
                    (string)__(
                        'The total or the shipping option changed since the session was last returned. Nothing was '
                        . 'charged. Show the buyer the updated session and complete it again once they agree.'
                    ),
                    '$.totals',
                    'requires_buyer_review'
                ),
            ]);
        } catch (\Throwable $exception) {
            $this->sessionResource->transition($session, [Session::STATUS_IN_PROGRESS], Session::STATUS_OPEN);
            throw $exception;
        }

        $session->status = Session::STATUS_COMPLETED;
        $session->orderId = (int)$order->getEntityId();
        $session->data['affiliate_attribution'] = $body['affiliate_attribution']
            ?? $session->data['affiliate_attribution'] ?? null;
        $this->sessionResource->save($session);
        $this->webhookQueue->enqueue($storeId, (int)$order->getEntityId(), Queue::EVENT_ORDER_CREATE);

        return $this->render($this->reload($session));
    }

    /**
     * @param array<string, string>|null $buyer
     * @param array<string, mixed> $paymentData
     */
    private function placeOrder(
        Session $session,
        ?array $buyer,
        ?string $notes,
        \RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerInterface $handler,
        array $paymentData
    ): Order {
        $quote = $this->loadQuote($session);
        if ($quote === null || !$quote->getIsActive()) {
            throw ApiException::notFound();
        }

        if ($buyer !== null) {
            $session->data['buyer'] = $buyer;
            $this->quoteUpdater->applyBuyer($quote, $buyer);
        }
        if ($notes !== null) {
            $session->data['order_notes'] = $notes;
        }
        if (!$quote->getCustomerEmail()) {
            throw ApiException::missing('$.buyer.email');
        }
        $this->quoteUpdater->applyBillingAddress(
            $quote,
            $paymentData['billing_address'],
            $session->data['buyer'] ?? []
        );
        $this->assertBillingAddress($quote);
        $this->quoteUpdater->recalculate($quote);
        $this->quoteRepository->save($quote);
        $this->sessionResource->save($session);

        $quote = $this->loadQuote($session);
        $blockers = $this->readiness->evaluate($session, $quote);
        if ($blockers !== []) {
            throw new ApiException(
                400,
                $blockers[0]['code'],
                'The checkout session is not ready for payment: ' . $blockers[0]['content'],
                $blockers[0]['param'] ?? null
            );
        }

        // Charge only what the agent has shown the buyer. The session was loaded before the recalculation above.
        if ($session->shownOffer !== $this->offer->describe($quote)) {
            throw new OfferChangedException(__('The offer changed since the session was last returned.'));
        }

        try {
            return $this->orderPlacer->place($quote, $handler, $paymentData, $session->data['order_notes'] ?? null);
        } catch (PaymentDeclinedException | OfferChangedException $exception) {
            throw $exception;
        } catch (LocalizedException $exception) {
            // Magento refused the order (stock ran out, address rejected, ...): the agent can react to that.
            throw ApiException::invalid($exception->getMessage());
        }
    }

    /**
     * Magento would refuse the order with a message the agent cannot act on, so say which field is the problem.
     */
    private function assertBillingAddress(Quote $quote): void
    {
        $billing = $quote->getBillingAddress();
        if (!$billing->getCountryId()) {
            throw ApiException::missing('$.payment_data.billing_address');
        }
        if (!$billing->getTelephone() && $this->config->isTelephoneRequired((int)$quote->getStoreId())) {
            throw ApiException::missing('$.buyer.phone_number');
        }
        $errors = $billing->validate();
        if (is_array($errors)) {
            throw ApiException::invalid(implode(' ', array_map('strval', $errors)), '$.payment_data.billing_address');
        }
    }

    /**
     * Applies the parts of a create or update request to the quote and the session.
     *
     * @param array<string, mixed> $body
     */
    private function apply(Session $session, Quote $quote, array $body, bool $isCreate): void
    {
        $items = $this->parser->items($body, $isCreate);
        $buyer = $this->parser->buyer($body);
        $details = $this->parser->fulfillmentDetails($body);
        $codes = $this->parser->discountCodes($body);
        $notes = $this->parser->orderNotes($body);
        $option = $this->parser->selectedOption($body);

        if ($items !== null) {
            $path = array_key_exists('line_items', $body) ? '$.line_items' : '$.items';
            $session->data['unavailable'] = $this->quoteUpdater->applyItems($quote, $items, $path);
            $session->data['items'] = $items;
        }
        if ($buyer !== null) {
            $session->data['buyer'] = $buyer;
            $this->quoteUpdater->applyBuyer($quote, $buyer);
        }
        if ($details !== null) {
            $session->data['fulfillment_details'] = $details;
            $this->quoteUpdater->applyFulfillmentDetails($quote, $details, $session->data['buyer'] ?? []);
        }
        if ($codes !== null) {
            $session->data['discount_codes'] = $codes;
        }
        if ($notes !== null) {
            $session->data['order_notes'] = $notes;
        }
        if ($isCreate) {
            $extensions = $body['capabilities']['extensions'] ?? [];
            $session->data['agent_extensions'] = is_array($extensions)
                ? array_values(array_filter($extensions, 'is_string'))
                : [];
            foreach (['affiliate_attribution', 'metadata', 'locale'] as $field) {
                if (isset($body[$field])) {
                    $session->data[$field] = $body[$field];
                }
            }
        }

        $this->quoteUpdater->recalculate($quote, $option, $codes === null ? '' : ($codes[0] ?? null));
    }

    private function load(string $sessionId, int $storeId): Session
    {
        $session = $this->sessionResource->loadByPublicId($sessionId);
        if ($session === null || $session->storeId !== $storeId) {
            throw ApiException::notFound();
        }
        $this->staleSessionRecovery->recover($session);

        return $session;
    }

    private function reload(Session $session): Session
    {
        return $this->sessionResource->loadByPublicId($session->publicId) ?? $session;
    }

    private function assertOpen(Session $session): void
    {
        if ($session->isExpired()) {
            throw ApiException::invalid('The checkout session has expired.', null, 'expired');
        }
        if ($session->status === Session::STATUS_IN_PROGRESS) {
            throw new ApiException(409, 'conflict', 'The checkout session is being completed by another request.');
        }
        if ($session->status !== Session::STATUS_OPEN) {
            throw new ApiException(
                409,
                'conflict',
                sprintf('The checkout session is already %s.', $session->status)
            );
        }
    }

    private function loadQuote(Session $session): ?Quote
    {
        if ($session->quoteId === null) {
            return null;
        }
        try {
            /** @var Quote $quote */
            $quote = $this->quoteRepository->get($session->quoteId);
        } catch (NoSuchEntityException) {
            return null;
        }

        return $quote;
    }

    /**
     * Builds the response and remembers the offer in it: the agent may complete the session on these terms only.
     *
     * @param array<int, array<string, string>> $extraMessages
     * @return array<string, mixed>
     */
    private function render(Session $session, array $extraMessages = []): array
    {
        $order = null;
        if ($session->orderId !== null) {
            try {
                /** @var Order $order */
                $order = $this->orderRepository->get($session->orderId);
            } catch (NoSuchEntityException) {
                $order = null;
            }
        }

        $quote = $this->loadQuote($session);
        $result = $this->renderer->render($session, $quote, $order, $extraMessages);
        if ($quote !== null && $session->isOpen()) {
            $offer = $this->offer->describe($quote);
            if ($session->shownOffer !== $offer) {
                $this->sessionResource->saveShownOffer($session, $offer);
            }
        }

        return $result;
    }
}
