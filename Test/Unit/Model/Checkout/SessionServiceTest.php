<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout;

use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Exception\OfferChangedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Offer;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\OrderPlacer;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\QuoteUpdater;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Readiness;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render\SessionRenderer;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\RequestParser;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\SessionService;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\StaleSessionRecovery;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerPool;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession as SessionResource;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Queue;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;

/**
 * Completing a session must only charge what the agent was last shown.
 */
final class SessionServiceTest extends TestCase
{
    use StubsMagicMethods;

    private const SHOWN = '5760 EUR flatrate_flatrate';
    private const CHANGED = '6400 EUR flatrate_flatrate';

    private Session $session;
    private OrderPlacer&MockObject $orderPlacer;
    private Queue&MockObject $webhookQueue;
    /** What the quote amounts to after the recalculation. */
    private string $currentOffer = self::SHOWN;
    /** @var string[] */
    private array $savedOffers = [];
    /** @var array<int, array<string, string>> */
    private array $messages = [];
    private SessionService $service;

    protected function setUp(): void
    {
        $this->session = new Session('cs_1', 1, Session::STATUS_OPEN, 7, entityId: 3, shownOffer: self::SHOWN);

        $sessionResource = $this->createMock(SessionResource::class);
        $sessionResource->method('loadByPublicId')->willReturnCallback(fn (): Session => clone $this->session);
        $sessionResource->method('save')->willReturnCallback(function (Session $session): void {
            $this->session = clone $session;
        });
        $sessionResource->method('transition')->willReturnCallback(
            function (Session $session, array $from, string $to): bool {
                if (!in_array($this->session->status, $from, true)) {
                    return false;
                }
                $this->session->status = $session->status = $to;
                return true;
            }
        );
        $sessionResource->method('saveShownOffer')->willReturnCallback(
            function (Session $session, string $offer): void {
                $this->session->shownOffer = $session->shownOffer = $offer;
                $this->savedOffers[] = $offer;
            }
        );

        $quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $quoteRepository->method('get')->with(7)->willReturn($this->createQuote());
        $offer = $this->createMock(Offer::class);
        $offer->method('describe')->willReturnCallback(fn (): string => $this->currentOffer);

        $parser = $this->createMock(RequestParser::class);
        $parser->method('paymentData')->willReturn(
            ['handler_id' => 'card_tokenized', 'token' => 'spt_1', 'billing_address' => null]
        );
        $handlerPool = $this->createMock(HandlerPool::class);
        $handlerPool->method('get')->willReturn($this->createMock(HandlerInterface::class));
        $readiness = $this->createPartialMock(Readiness::class, ['evaluate']);
        $readiness->method('evaluate')->willReturn([]);
        $renderer = $this->createMock(SessionRenderer::class);
        $renderer->method('render')->willReturnCallback(
            function (Session $session, ?Quote $quote, ?Order $order, array $messages): array {
                $this->messages = $messages;
                return ['status' => $session->status];
            }
        );
        $this->orderPlacer = $this->createMock(OrderPlacer::class);
        $this->webhookQueue = $this->createMock(Queue::class);

        $this->service = new SessionService(
            $sessionResource,
            $quoteRepository,
            $this->createMock(QuoteFactory::class),
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(StoreManagerInterface::class),
            $parser,
            $this->createMock(QuoteUpdater::class),
            $readiness,
            $renderer,
            $handlerPool,
            $this->orderPlacer,
            $this->webhookQueue,
            $this->createMock(StaleSessionRecovery::class),
            $offer,
            $this->createMock(Config::class)
        );
    }

    public function test_an_unchanged_offer_is_charged(): void
    {
        $this->orderPlacer->expects($this->once())->method('place')->willReturn($this->createOrder());

        $result = $this->service->complete('cs_1', [], 1);

        $this->assertSame(Session::STATUS_COMPLETED, $result['status']);
        $this->assertSame([], $this->savedOffers);
    }

    public function test_a_changed_offer_is_not_charged_but_returned_for_approval(): void
    {
        $this->currentOffer = self::CHANGED;
        $this->orderPlacer->expects($this->never())->method('place');
        $this->webhookQueue->expects($this->never())->method('enqueue');

        $result = $this->service->complete('cs_1', [], 1);

        $this->assertSame(Session::STATUS_OPEN, $result['status']);
        $this->assertSame(Session::STATUS_OPEN, $this->session->status);
        $this->assertCount(1, $this->messages);
        $this->assertSame('approval_required', $this->messages[0]['code']);
        $this->assertSame('requires_buyer_review', $this->messages[0]['resolution']);
        $this->assertSame([self::CHANGED], $this->savedOffers);
    }

    public function test_completing_again_accepts_the_changed_offer(): void
    {
        $this->currentOffer = self::CHANGED;
        $this->orderPlacer->expects($this->once())->method('place')->willReturn($this->createOrder());

        $this->service->complete('cs_1', [], 1);
        $result = $this->service->complete('cs_1', [], 1);

        $this->assertSame(Session::STATUS_COMPLETED, $result['status']);
    }

    public function test_a_session_without_a_known_offer_needs_approval(): void
    {
        // Sessions created before the module remembered the offer.
        $this->session->shownOffer = null;
        $this->orderPlacer->expects($this->never())->method('place');

        $this->service->complete('cs_1', [], 1);

        $this->assertSame('approval_required', $this->messages[0]['code']);
        $this->assertSame(self::SHOWN, $this->session->shownOffer);
    }

    public function test_a_total_that_changes_while_the_order_is_placed_needs_approval(): void
    {
        $this->orderPlacer->expects($this->once())->method('place')->willReturnCallback(function (): never {
            $this->currentOffer = self::CHANGED;
            throw new OfferChangedException(__('changed'));
        });

        $result = $this->service->complete('cs_1', [], 1);

        $this->assertSame(Session::STATUS_OPEN, $result['status']);
        $this->assertSame('approval_required', $this->messages[0]['code']);
        $this->assertSame(self::CHANGED, $this->session->shownOffer);
    }

    public function test_reading_an_open_session_remembers_the_offer(): void
    {
        $this->currentOffer = self::CHANGED;

        $this->service->get('cs_1', 1);

        $this->assertSame([self::CHANGED], $this->savedOffers);
    }

    public function test_reading_a_session_that_is_being_completed_does_not_approve_anything(): void
    {
        $this->session->status = Session::STATUS_IN_PROGRESS;
        $this->currentOffer = self::CHANGED;

        $this->service->get('cs_1', 1);

        $this->assertSame([], $this->savedOffers);
    }

    private function createQuote(): Quote&MockObject
    {
        $billing = $this->createMock(Address::class);
        $this->stub($billing, 'getCountryId', 'DE');
        $this->stub($billing, 'getTelephone', '0931 1');
        $this->stub($billing, 'validate', true);
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getIsActive', true);
        $this->stub($quote, 'getCustomerEmail', 'buyer@example.com');
        $this->stub($quote, 'getBillingAddress', $billing);

        return $quote;
    }

    private function createOrder(): Order&MockObject
    {
        $order = $this->createMock(Order::class);
        $this->stub($order, 'getEntityId', 15);

        return $order;
    }
}
