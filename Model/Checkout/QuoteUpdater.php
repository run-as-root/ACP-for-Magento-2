<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;

/**
 * Applies what the agent sent to the quote. Nothing is saved here.
 */
class QuoteUpdater
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly AddressMapper $addressMapper
    ) {
    }

    /**
     * Makes the quote contain exactly the given items. The item id is the SKU, as in the product feed.
     *
     * @param array<int, array{id: string, quantity: int}> $items
     * @return array<string, array{code: string, message: string, name: string, unit_amount: float}>
     *     items that could not be put into the quote, by SKU
     * @throws ApiException when an item does not exist
     */
    public function applyItems(Quote $quote, array $items, string $path = '$.line_items'): array
    {
        $wanted = [];
        foreach ($items as $index => $item) {
            $wanted[$item['id']] = ['quantity' => $item['quantity'], 'index' => $index];
        }

        foreach ($quote->getAllVisibleItems() as $quoteItem) {
            $sku = (string)$quoteItem->getSku();
            if (!isset($wanted[$sku])) {
                $quote->removeItem($quoteItem->getId());
                continue;
            }
            if ((float)$quoteItem->getQty() !== (float)$wanted[$sku]['quantity']) {
                $quoteItem->setQty($wanted[$sku]['quantity']);
            }
            unset($wanted[$sku]);
        }

        $unavailable = [];
        foreach ($wanted as $sku => $request) {
            $sku = (string)$sku;
            $product = $this->loadProduct($sku, $quote, sprintf('%s[%d].id', $path, $request['index']));
            $failure = $this->addProduct($quote, $product, $request['quantity']);
            if ($failure !== null) {
                $unavailable[$sku] = $failure + [
                    'name' => (string)$product->getName(),
                    'unit_amount' => (float)$product->getFinalPrice(),
                ];
            }
        }

        return $unavailable;
    }

    /**
     * @param array<string, string> $buyer
     */
    public function applyBuyer(Quote $quote, array $buyer): void
    {
        [$firstname, $lastname] = $this->addressMapper->splitName($buyer['full_name'] ?? '');
        $quote->setCustomerEmail($buyer['email']);
        $quote->setCustomerFirstname($buyer['first_name'] ?? $firstname);
        $quote->setCustomerLastname($buyer['last_name'] ?? $lastname);
    }

    /**
     * @param array<string, mixed> $details fulfillment_details
     * @param array<string, string> $buyer
     */
    public function applyFulfillmentDetails(Quote $quote, array $details, array $buyer = []): void
    {
        $contact = [
            'name' => $details['name'] ?? trim(($buyer['first_name'] ?? '') . ' ' . ($buyer['last_name'] ?? '')),
            'phone_number' => $details['phone_number'] ?? $buyer['phone_number'] ?? null,
            'email' => $details['email'] ?? $buyer['email'] ?? null,
        ];
        if ($quote->getCustomerEmail() === null && $contact['email'] !== null) {
            $quote->setCustomerEmail($contact['email']);
        }
        $address = $quote->getShippingAddress();
        if (!isset($details['address'])) {
            // Contact details only: keep the address that is already there.
            if ($address->getCountryId()) {
                $address->setTelephone($contact['phone_number'] ?? $address->getTelephone());
                $address->setEmail($contact['email'] ?? $address->getEmail());
            }
            return;
        }

        $address->addData($this->addressMapper->toQuoteAddress($details['address'], array_filter($contact)));
        $address->setSameAsBilling(0);
        $address->setCollectShippingRates(true);
    }

    /**
     * Sets the billing address: the one that came with the payment, else the shipping address.
     *
     * @param array<string, string>|null $billingAddress
     * @param array<string, string> $buyer
     */
    public function applyBillingAddress(Quote $quote, ?array $billingAddress, array $buyer): void
    {
        $billing = $quote->getBillingAddress();
        $shipping = $quote->getShippingAddress();

        if ($billingAddress !== null) {
            $billing->addData($this->addressMapper->toQuoteAddress($billingAddress, [
                'name' => trim(($buyer['first_name'] ?? '') . ' ' . ($buyer['last_name'] ?? '')),
                'phone_number' => $buyer['phone_number'] ?? $shipping->getTelephone(),
                'email' => $buyer['email'] ?? null,
            ]));
        } elseif (!$quote->isVirtual()) {
            foreach (['firstname', 'lastname', 'company', 'city', 'postcode', 'country_id', 'telephone', 'region',
                         'region_id', 'region_code'] as $field) {
                $billing->setData($field, $shipping->getData($field));
            }
            $billing->setStreet($shipping->getStreet());
        }

        $billing->setEmail($quote->getCustomerEmail());
        if (!$billing->getTelephone()) {
            $billing->setTelephone($buyer['phone_number'] ?? $shipping->getTelephone());
        }
        if (!$quote->getCustomerFirstname()) {
            $quote->setCustomerFirstname($billing->getFirstname());
            $quote->setCustomerLastname($billing->getLastname());
        }
    }

    /**
     * Collects shipping rates and totals and settles on a shipping method.
     *
     * Without a request, the current method stays; if there is none (or it is gone), the cheapest rate is taken.
     *
     * @throws ApiException when the requested option does not exist
     */
    public function recalculate(Quote $quote, ?string $requestedOption = null, ?string $couponCode = ''): void
    {
        if ($couponCode !== '') {
            $quote->setCouponCode((string)$couponCode);
        }

        if ($quote->isVirtual() || !$quote->getShippingAddress()->getCountryId()) {
            if ($requestedOption !== null && !($quote->isVirtual() && $requestedOption === 'digital')) {
                throw $this->unknownOption($requestedOption);
            }
            $quote->setTotalsCollectedFlag(false)->collectTotals();
            return;
        }

        // A loaded quote holds its shipping method twice. Saving would restore the one in the shipping assignment and
        // discard the method set below, so leave the address as the only source, as it is on a new quote.
        $quote->getExtensionAttributes()?->setShippingAssignments([]);

        $address = $quote->getShippingAddress();
        $address->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();

        $prices = [];
        foreach ($address->getAllShippingRates() as $rate) {
            if (!$rate->getErrorMessage()) {
                $prices[(string)$rate->getCode()] = (float)$rate->getPrice();
            }
        }
        if ($requestedOption !== null && !isset($prices[$requestedOption])) {
            throw $this->unknownOption($requestedOption);
        }

        $method = $requestedOption ?? (string)$address->getShippingMethod();
        if (!isset($prices[$method])) {
            asort($prices);
            $method = (string)array_key_first($prices);
        }
        if ((string)$address->getShippingMethod() !== $method) {
            $address->setShippingMethod($method);
            $address->setCollectShippingRates(true);
            $quote->setTotalsCollectedFlag(false)->collectTotals();
        }
    }

    private function loadProduct(string $sku, Quote $quote, string $path): Product
    {
        try {
            /** @var Product $product */
            $product = $this->productRepository->get($sku, false, (int)$quote->getStoreId());
        } catch (NoSuchEntityException) {
            $product = null;
        }

        if ($product === null
            || (int)$product->getStatus() !== Status::STATUS_ENABLED
            || !in_array((int)$quote->getStore()->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)
        ) {
            throw ApiException::invalid(sprintf("The item ID '%s' does not exist.", $sku), $path, 'invalid_item_id');
        }

        return $product;
    }

    /**
     * @return array{code: string, message: string}|null the reason the product could not be added
     */
    private function addProduct(Quote $quote, Product $product, int $quantity): ?array
    {
        $flag = $product->getData('acp_enable_checkout');
        if ($flag !== null && $flag !== '' && (int)$flag === 0) {
            return ['code' => 'unsupported', 'message' => (string)__('This item cannot be bought through an agent.')];
        }
        if (!$product->isSalable()) {
            return ['code' => 'out_of_stock', 'message' => (string)__('This item is out of stock.')];
        }

        try {
            $result = $quote->addProduct($product, new DataObject(['qty' => $quantity]));
        } catch (LocalizedException $exception) {
            return ['code' => 'invalid', 'message' => $exception->getMessage()];
        }

        return is_string($result) ? ['code' => 'invalid', 'message' => $result] : null;
    }

    private function unknownOption(string $optionId): ApiException
    {
        return ApiException::invalid(
            sprintf("The fulfillment option '%s' is not available.", $optionId),
            '$.selected_fulfillment_options[0].option_id'
        );
    }
}
