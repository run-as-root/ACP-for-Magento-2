<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;

/**
 * Validates request bodies and brings them into the shape the rest of the module works with.
 * Every error names the offending field as a JSONPath.
 */
class RequestParser
{
    private const MAX_NOTES_LENGTH = 5000;
    private const MAX_ITEMS = 100;

    /**
     * Items as [['id' => string, 'quantity' => int], ...], or null when the request does not change them.
     *
     * Reads `line_items` and, for older agents, `items`. The 2026-04-17 schema lists no quantity on
     * request items, so a missing quantity means one.
     *
     * @param array<string, mixed> $body
     * @return array<int, array{id: string, quantity: int}>|null
     */
    public function items(array $body, bool $required): ?array
    {
        $field = array_key_exists('line_items', $body) ? 'line_items' : 'items';
        if (!array_key_exists($field, $body)) {
            if ($required) {
                throw ApiException::missing('$.line_items');
            }
            return null;
        }

        $items = $body[$field];
        if (!is_array($items) || $items === [] || !array_is_list($items) || count($items) > self::MAX_ITEMS) {
            throw ApiException::invalid('line_items must be a non-empty array.', '$.' . $field);
        }

        $merged = [];
        foreach ($items as $index => $item) {
            $path = sprintf('$.%s[%d]', $field, $index);
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            if (!is_string($id) || trim($id) === '') {
                throw ApiException::missing($path . '.id');
            }
            $quantity = $item['quantity'] ?? 1;
            if (!is_int($quantity) && !(is_float($quantity) && floor($quantity) === $quantity)) {
                throw ApiException::invalid('quantity must be a whole number.', $path . '.quantity');
            }
            if ($quantity < 1) {
                throw ApiException::invalid('quantity must be at least 1.', $path . '.quantity');
            }
            $merged[$id] = ($merged[$id] ?? 0) + (int)$quantity;
        }

        $result = [];
        foreach ($merged as $id => $quantity) {
            $result[] = ['id' => (string)$id, 'quantity' => $quantity];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, string>|null
     */
    public function buyer(array $body): ?array
    {
        if (!isset($body['buyer'])) {
            return null;
        }
        $buyer = $body['buyer'];
        if (!is_array($buyer)) {
            throw ApiException::invalid('buyer must be an object.', '$.buyer');
        }

        $result = $this->strings($buyer, ['first_name', 'last_name', 'full_name', 'email', 'phone_number'], '$.buyer');
        if (!isset($result['email'])) {
            throw ApiException::missing('$.buyer.email');
        }
        if (filter_var($result['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw ApiException::invalid('email is not a valid email address.', '$.buyer.email');
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    public function fulfillmentDetails(array $body): ?array
    {
        if (!isset($body['fulfillment_details'])) {
            return null;
        }
        $details = $body['fulfillment_details'];
        if (!is_array($details)) {
            throw ApiException::invalid('fulfillment_details must be an object.', '$.fulfillment_details');
        }

        $result = $this->strings($details, ['name', 'phone_number', 'email'], '$.fulfillment_details');
        if (isset($result['email']) && filter_var($result['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw ApiException::invalid('email is not a valid email address.', '$.fulfillment_details.email');
        }
        if (isset($details['address'])) {
            $result['address'] = $this->address($details['address'], '$.fulfillment_details.address');
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    public function address(mixed $address, string $path): array
    {
        if (!is_array($address)) {
            throw ApiException::invalid('address must be an object.', $path);
        }

        $result = $this->strings(
            $address,
            ['name', 'line_one', 'line_two', 'city', 'state', 'country', 'postal_code', 'company'],
            $path
        );
        foreach (['line_one', 'city', 'country', 'postal_code'] as $field) {
            if (!isset($result[$field])) {
                throw ApiException::missing($path . '.' . $field);
            }
        }
        $result['country'] = strtoupper($result['country']);
        if (preg_match('/^[A-Z]{2}$/', $result['country']) !== 1) {
            throw ApiException::invalid('country must be an ISO 3166-1 alpha-2 code.', $path . '.country');
        }

        return $result;
    }

    /**
     * The id of the fulfillment option the agent selected, or null when the request does not select one.
     *
     * @param array<string, mixed> $body
     */
    public function selectedOption(array $body): ?string
    {
        if (!isset($body['selected_fulfillment_options'])) {
            return null;
        }
        $path = '$.selected_fulfillment_options';
        $selected = $body['selected_fulfillment_options'];
        if (!is_array($selected) || !array_is_list($selected) || $selected === []) {
            throw ApiException::invalid('selected_fulfillment_options must be a non-empty array.', $path);
        }
        if (count($selected) > 1) {
            throw ApiException::invalid(
                'Only one fulfillment option per checkout session is supported.',
                $path,
                'unsupported'
            );
        }

        // 2026-04-17 puts option_id on the entry; an earlier draft nested it under the type name.
        $entry = is_array($selected[0]) ? $selected[0] : [];
        $type = is_string($entry['type'] ?? null) ? $entry['type'] : '';
        $optionId = $entry['option_id'] ?? ($entry[$type]['option_id'] ?? null);
        if (!is_string($optionId) || $optionId === '') {
            throw ApiException::missing($path . '[0].option_id');
        }

        return $optionId;
    }

    /**
     * Discount codes from the discount extension (`discounts.codes`) or the `coupons` field.
     *
     * @param array<string, mixed> $body
     * @return string[]|null
     */
    public function discountCodes(array $body): ?array
    {
        $discounts = $body['discounts'] ?? null;
        if (is_array($discounts) && array_key_exists('codes', $discounts)) {
            $codes = $discounts['codes'];
            $path = '$.discounts.codes';
        } elseif (array_key_exists('coupons', $body)) {
            $codes = $body['coupons'];
            $path = '$.coupons';
        } else {
            return null;
        }

        if ($codes === null) {
            return [];
        }
        if (!is_array($codes) || !array_is_list($codes)) {
            throw ApiException::invalid('Discount codes must be an array of strings.', $path);
        }
        foreach ($codes as $index => $code) {
            if (!is_string($code) || trim($code) === '' || strlen($code) > 255) {
                throw ApiException::invalid('Discount codes must be strings.', sprintf('%s[%d]', $path, $index));
            }
        }

        return array_values(array_unique(array_map('trim', $codes)));
    }

    /**
     * @param array<string, mixed> $body
     */
    public function orderNotes(array $body): ?string
    {
        if (!isset($body['order_notes'])) {
            return null;
        }
        if (!is_string($body['order_notes']) || mb_strlen($body['order_notes']) > self::MAX_NOTES_LENGTH) {
            throw ApiException::invalid('order_notes must be a string of at most 5000 characters.', '$.order_notes');
        }

        return trim($body['order_notes']);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{handler_id: string, instrument_type: string, credential_type: string, token: string,
     *     billing_address: array<string, string>|null}
     */
    public function paymentData(array $body): array
    {
        $data = $body['payment_data'] ?? null;
        if (!is_array($data)) {
            throw ApiException::missing('$.payment_data');
        }
        $handlerId = $data['handler_id'] ?? null;
        $instrument = $data['instrument'] ?? null;
        if (!is_string($handlerId) || $handlerId === '') {
            throw ApiException::missing('$.payment_data.handler_id');
        }
        $credential = is_array($instrument) ? ($instrument['credential'] ?? null) : null;
        $token = is_array($credential) ? ($credential['token'] ?? null) : null;
        if (!is_string($token) || $token === '') {
            throw ApiException::missing('$.payment_data.instrument.credential.token');
        }

        return [
            'handler_id' => $handlerId,
            'instrument_type' => is_string($instrument['type'] ?? null) ? $instrument['type'] : '',
            'credential_type' => is_string($credential['type'] ?? null) ? $credential['type'] : '',
            'token' => $token,
            'billing_address' => isset($data['billing_address'])
                ? $this->address($data['billing_address'], '$.payment_data.billing_address')
                : null,
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @param string[] $fields
     * @return array<string, string>
     */
    private function strings(array $source, array $fields, string $path): array
    {
        $result = [];
        foreach ($fields as $field) {
            if (!isset($source[$field])) {
                continue;
            }
            if (!is_string($source[$field]) || strlen($source[$field]) > 255) {
                throw ApiException::invalid($field . ' must be a string.', $path . '.' . $field);
            }
            if (trim($source[$field]) !== '') {
                $result[$field] = trim($source[$field]);
            }
        }

        return $result;
    }
}
