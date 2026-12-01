<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout;

use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\RequestParser;

final class RequestParserTest extends TestCase
{
    private RequestParser $parser;

    protected function setUp(): void
    {
        $this->parser = new RequestParser();
    }

    public function test_items_default_to_quantity_one(): void
    {
        $this->assertSame(
            [['id' => 'MUG-350', 'quantity' => 1]],
            $this->parser->items(['line_items' => [['id' => 'MUG-350']]], true)
        );
    }

    public function test_repeated_items_are_merged(): void
    {
        $items = $this->parser->items(
            ['line_items' => [['id' => 'A', 'quantity' => 2], ['id' => 'B'], ['id' => 'A', 'quantity' => 1.0]]],
            true
        );

        $this->assertSame([['id' => 'A', 'quantity' => 3], ['id' => 'B', 'quantity' => 1]], $items);
    }

    public function test_numeric_skus_stay_strings(): void
    {
        $this->assertSame([['id' => '24', 'quantity' => 1]], $this->parser->items(['line_items' => [['id' => '24']]], true));
    }

    public function test_legacy_items_field_is_read(): void
    {
        $this->assertSame(
            [['id' => 'A', 'quantity' => 2]],
            $this->parser->items(['items' => [['id' => 'A', 'quantity' => 2]]], true)
        );
    }

    public function test_items_are_optional_on_update(): void
    {
        $this->assertNull($this->parser->items([], false));
    }

    public function test_missing_items_on_create(): void
    {
        $this->assertError('missing', '$.line_items', fn () => $this->parser->items([], true));
    }

    public function test_item_errors_name_the_field(): void
    {
        $this->assertError('invalid', '$.line_items', fn () => $this->parser->items(['line_items' => []], true));
        $this->assertError(
            'missing',
            '$.line_items[1].id',
            fn () => $this->parser->items(['line_items' => [['id' => 'A'], ['quantity' => 1]]], true)
        );
        $this->assertError(
            'invalid',
            '$.line_items[0].quantity',
            fn () => $this->parser->items(['line_items' => [['id' => 'A', 'quantity' => 0]]], true)
        );
        $this->assertError(
            'invalid',
            '$.line_items[0].quantity',
            fn () => $this->parser->items(['line_items' => [['id' => 'A', 'quantity' => 1.5]]], true)
        );
        $this->assertError(
            'invalid',
            '$.items[0].quantity',
            fn () => $this->parser->items(['items' => [['id' => 'A', 'quantity' => '2']]], true)
        );
    }

    public function test_buyer_needs_a_valid_email(): void
    {
        $this->assertNull($this->parser->buyer([]));
        $this->assertSame(
            ['first_name' => 'Erika', 'email' => 'erika@example.com'],
            $this->parser->buyer(['buyer' => ['first_name' => ' Erika ', 'email' => 'erika@example.com', 'x' => 1]])
        );
        $this->assertError('missing', '$.buyer.email', fn () => $this->parser->buyer(['buyer' => ['first_name' => 'E']]));
        $this->assertError('invalid', '$.buyer.email', fn () => $this->parser->buyer(['buyer' => ['email' => 'nope']]));
    }

    public function test_address_is_validated_and_country_upper_cased(): void
    {
        $details = $this->parser->fulfillmentDetails(['fulfillment_details' => [
            'name' => 'Erika Musterfrau',
            'address' => ['line_one' => 'Domstrasse 1', 'city' => 'Wuerzburg', 'country' => 'de', 'postal_code' => '97070'],
        ]]);

        $this->assertSame('DE', $details['address']['country']);
        $this->assertSame('Erika Musterfrau', $details['name']);
        $this->assertError(
            'missing',
            '$.fulfillment_details.address.city',
            fn () => $this->parser->fulfillmentDetails(['fulfillment_details' => [
                'address' => ['line_one' => 'Domstrasse 1', 'country' => 'DE', 'postal_code' => '97070'],
            ]])
        );
        $this->assertError(
            'invalid',
            '$.fulfillment_details.address.country',
            fn () => $this->parser->fulfillmentDetails(['fulfillment_details' => [
                'address' => ['line_one' => 'x', 'city' => 'x', 'country' => 'Germany', 'postal_code' => '1'],
            ]])
        );
    }

    public function test_selected_option_in_both_shapes(): void
    {
        $this->assertNull($this->parser->selectedOption([]));
        $this->assertSame('flatrate_flatrate', $this->parser->selectedOption(['selected_fulfillment_options' => [
            ['type' => 'shipping', 'option_id' => 'flatrate_flatrate', 'item_ids' => ['A']],
        ]]));
        $this->assertSame('flatrate_flatrate', $this->parser->selectedOption(['selected_fulfillment_options' => [
            ['type' => 'shipping', 'shipping' => ['option_id' => 'flatrate_flatrate', 'item_ids' => ['A']]],
        ]]));
    }

    public function test_only_one_selected_option_is_supported(): void
    {
        $this->assertError('unsupported', '$.selected_fulfillment_options', fn () => $this->parser->selectedOption([
            'selected_fulfillment_options' => [
                ['type' => 'shipping', 'option_id' => 'a', 'item_ids' => ['A']],
                ['type' => 'digital', 'option_id' => 'b', 'item_ids' => ['B']],
            ],
        ]));
    }

    public function test_discount_codes_from_extension_or_coupons(): void
    {
        $this->assertNull($this->parser->discountCodes([]));
        $this->assertSame(['SAVE10'], $this->parser->discountCodes(['discounts' => ['codes' => ['SAVE10', ' SAVE10 ']]]));
        $this->assertSame(['A', 'B'], $this->parser->discountCodes(['coupons' => ['A', 'B']]));
        $this->assertSame([], $this->parser->discountCodes(['discounts' => ['codes' => []]]));
        $this->assertError('invalid', '$.coupons[0]', fn () => $this->parser->discountCodes(['coupons' => [5]]));
    }

    public function test_order_notes_are_limited(): void
    {
        $this->assertSame('Ring twice', $this->parser->orderNotes(['order_notes' => ' Ring twice ']));
        $this->assertError(
            'invalid',
            '$.order_notes',
            fn () => $this->parser->orderNotes(['order_notes' => str_repeat('a', 5001)])
        );
    }

    public function test_payment_data(): void
    {
        $data = $this->parser->paymentData(['payment_data' => [
            'handler_id' => 'card_tokenized',
            'instrument' => ['type' => 'card', 'credential' => ['type' => 'spt', 'token' => 'spt_123']],
        ]]);

        $this->assertSame('card_tokenized', $data['handler_id']);
        $this->assertSame('spt_123', $data['token']);
        $this->assertSame('spt', $data['credential_type']);
        $this->assertNull($data['billing_address']);
    }

    public function test_payment_data_errors(): void
    {
        $this->assertError('missing', '$.payment_data', fn () => $this->parser->paymentData([]));
        $this->assertError(
            'missing',
            '$.payment_data.handler_id',
            fn () => $this->parser->paymentData(['payment_data' => ['purchase_order_number' => 'PO-1']])
        );
        $this->assertError(
            'missing',
            '$.payment_data.instrument.credential.token',
            fn () => $this->parser->paymentData(['payment_data' => ['handler_id' => 'x', 'instrument' => ['type' => 'card']]])
        );
    }

    private function assertError(string $code, string $param, callable $call): void
    {
        try {
            $call();
        } catch (ApiException $exception) {
            $this->assertSame(400, $exception->getHttpStatus());
            $this->assertSame($code, $exception->getErrorCode());
            $this->assertSame($param, $exception->toArray()['param'] ?? null);
            return;
        }
        $this->fail('Expected an ApiException.');
    }
}
