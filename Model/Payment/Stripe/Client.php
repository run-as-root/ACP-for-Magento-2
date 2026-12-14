<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Payment\Stripe;

use Magento\Framework\HTTP\Client\CurlFactory;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;

/**
 * The few Stripe API calls this module needs, without the SDK.
 */
class Client
{
    private const TIMEOUT_SECONDS = 30;

    public function __construct(
        private readonly CurlFactory $curlFactory,
        private readonly Config $config
    ) {
    }

    /**
     * @param array<string, scalar> $params form parameters, nested keys already written as a[b]
     * @return array{status: int, body: array<string, mixed>}
     */
    public function post(string $path, array $params, int $storeId, ?string $idempotencyKey = null): array
    {
        $url = $this->config->getStripeApiBase($storeId) . $path;
        $curl = $this->curlFactory->create();
        $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
        $curl->setTimeout(self::TIMEOUT_SECONDS);
        $curl->setCredentials((string)$this->config->getStripeSecretKey($storeId), '');
        $curl->addHeader('Content-Type', 'application/x-www-form-urlencoded');
        if ($this->config->getStripeApiVersion($storeId) !== '') {
            $curl->addHeader('Stripe-Version', $this->config->getStripeApiVersion($storeId));
        }
        if ($idempotencyKey !== null) {
            $curl->addHeader('Idempotency-Key', $idempotencyKey);
        }

        $curl->post($url, http_build_query($params));
        $body = json_decode((string)$curl->getBody(), true);

        return ['status' => (int)$curl->getStatus(), 'body' => is_array($body) ? $body : []];
    }
}
