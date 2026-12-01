<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Api;

/**
 * Canonical form of a decoded JSON value, used to compare request bodies for idempotency:
 * object keys are sorted, array order is kept, 1.0 equals 1, null differs from absent.
 */
class CanonicalJson
{
    public function hash(mixed $value): string
    {
        return hash('sha256', $this->json($value));
    }

    /**
     * The canonical JSON text. An empty array is written as an object, as request bodies are objects.
     */
    public function encode(mixed $value): string
    {
        if ($value === []) {
            return '{}';
        }

        return $this->json($value);
    }

    private function json(mixed $value): string
    {
        return (string)json_encode($this->normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function normalize(mixed $value): mixed
    {
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (int)$value;
        }
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn (mixed $item): mixed => $this->normalize($item), $value);
    }
}
