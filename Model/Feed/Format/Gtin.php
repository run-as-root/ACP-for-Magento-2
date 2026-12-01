<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format;

/**
 * Normalises a GTIN (EAN/UPC) and rejects values the feed would refuse.
 */
class Gtin
{
    private const VALID_LENGTHS = [8, 12, 13, 14];

    /**
     * Returns the digits of a valid GTIN, or null when the value is not one.
     */
    public function normalize(?string $value): ?string
    {
        $digits = preg_replace('/[\s-]+/', '', (string)$value);
        if ($digits === '' || $digits === null || !ctype_digit($digits)) {
            return null;
        }
        if (!in_array(strlen($digits), self::VALID_LENGTHS, true)) {
            return null;
        }

        return $this->hasValidCheckDigit($digits) ? $digits : null;
    }

    private function hasValidCheckDigit(string $digits): bool
    {
        $sum = 0;
        $payload = strrev(substr($digits, 0, -1));
        foreach (str_split($payload) as $index => $digit) {
            $sum += (int)$digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int)substr($digits, -1);
    }
}
