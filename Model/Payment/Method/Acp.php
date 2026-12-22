<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Payment\Method;

use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Payment\Model\Method\Logger;
use Magento\Quote\Api\Data\CartInterface;
use RunAsRoot\AgenticCommerceProtocol\Exception\OfferChangedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\PaymentContext;

/**
 * Payment method of orders placed through the checkout API.
 *
 * It is only available while such an order is being placed, so it never shows up in the storefront
 * or admin checkout. The charge itself is done by the payment handler the agent chose.
 */
class Acp extends AbstractMethod
{
    public const CODE = 'acp';

    /** @var string */
    protected $_code = self::CODE;
    /** @var bool */
    protected $_isGateway = true;
    /** @var bool */
    protected $_canCapture = true;
    /** @var bool */
    protected $_canUseInternal = false;
    /** @var bool */
    protected $_canUseCheckout = false;

    /**
     * @param array<string, mixed> $data
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ExtensionAttributesFactory $extensionFactory,
        AttributeValueFactory $customAttributeFactory,
        PaymentHelper $paymentData,
        ScopeConfigInterface $scopeConfig,
        Logger $logger,
        private readonly PaymentContext $paymentContext,
        private readonly MinorUnits $minorUnits,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
        ?DirectoryHelper $directory = null
    ) {
        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
            $logger,
            $resource,
            $resourceCollection,
            $data,
            $directory
        );
    }

    /**
     * @inheritDoc
     */
    public function isAvailable(?CartInterface $quote = null)
    {
        return $quote !== null && $this->paymentContext->isActiveFor((int)$quote->getId());
    }

    /**
     * @inheritDoc
     */
    public function getConfigPaymentAction()
    {
        return self::ACTION_AUTHORIZE_CAPTURE;
    }

    /**
     * @inheritDoc
     */
    public function capture(InfoInterface $payment, $amount)
    {
        $order = $payment->getOrder();
        $handler = $this->paymentContext->getHandler();
        if ($handler === null || !$this->paymentContext->isActiveFor((int)$order->getQuoteId())) {
            throw new LocalizedException(__('This payment can only be captured while the order is placed.'));
        }

        // Placing the order can still change the total, for example through a cart price rule on the payment method.
        $total = $this->minorUnits->fromAmount($order->getGrandTotal(), (string)$order->getOrderCurrencyCode());
        $approvedTotal = $this->paymentContext->getApprovedTotal();
        if ($total !== $approvedTotal) {
            throw new OfferChangedException(__(
                'The order total (%1 in minor units) differs from the total the agent was shown (%2).',
                $total,
                (string)$approvedTotal
            ));
        }

        $result = $handler->charge($order, $this->paymentContext->getPaymentData());
        $this->paymentContext->markCharged($result->transactionId);

        $payment->setTransactionId($result->transactionId);
        $payment->setIsTransactionClosed(true);
        $payment->setAdditionalInformation('acp_handler', $handler->getId());
        foreach ($result->details as $key => $value) {
            $payment->setAdditionalInformation($key, $value);
        }

        return $this;
    }
}
