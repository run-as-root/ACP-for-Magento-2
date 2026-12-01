<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Directory\Model\RegionFactory;

/**
 * Maps protocol addresses to the fields of a Magento quote address.
 */
class AddressMapper
{
    public function __construct(
        private readonly RegionFactory $regionFactory
    ) {
    }

    /**
     * @param array<string, string> $address protocol address
     * @param array<string, string> $contact name, phone_number and email to fall back on
     * @return array<string, mixed>
     */
    public function toQuoteAddress(array $address, array $contact = []): array
    {
        [$firstname, $lastname] = $this->splitName($address['name'] ?? $contact['name'] ?? '');

        $data = [
            'firstname' => $firstname,
            'lastname' => $lastname,
            'company' => $address['company'] ?? null,
            'street' => array_values(array_filter([$address['line_one'] ?? '', $address['line_two'] ?? ''])),
            'city' => $address['city'] ?? null,
            'postcode' => $address['postal_code'] ?? null,
            'country_id' => $address['country'] ?? null,
            'telephone' => $contact['phone_number'] ?? null,
            'email' => $contact['email'] ?? null,
            'region' => null,
            'region_id' => null,
            'region_code' => null,
        ];

        $state = $address['state'] ?? '';
        if ($state !== '' && $data['country_id'] !== null) {
            $region = $this->regionFactory->create()->loadByCode($state, $data['country_id']);
            if (!$region->getId()) {
                $region = $this->regionFactory->create()->loadByName($state, $data['country_id']);
            }
            $data['region'] = $region->getId() ? $region->getName() : $state;
            $data['region_id'] = $region->getId() ? (int)$region->getId() : null;
            $data['region_code'] = $region->getId() ? $region->getCode() : null;
        }

        return $data;
    }

    /**
     * Magento needs a first and a last name; the protocol has one name field.
     *
     * @return array{0: string, 1: string}
     */
    public function splitName(string $name): array
    {
        $name = trim((string)preg_replace('/\s+/', ' ', $name));
        if ($name === '') {
            return ['', ''];
        }
        $position = strrpos($name, ' ');
        if ($position === false) {
            return [$name, $name];
        }

        return [substr($name, 0, $position), substr($name, $position + 1)];
    }
}
