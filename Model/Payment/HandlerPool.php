<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Payment;

/**
 * The payment handlers registered through di.xml.
 */
class HandlerPool
{
    /**
     * @param HandlerInterface[] $handlers
     */
    public function __construct(
        private readonly array $handlers = []
    ) {
    }

    /**
     * @return HandlerInterface[]
     */
    public function getAvailable(int $storeId): array
    {
        return array_values(array_filter(
            $this->handlers,
            static fn (HandlerInterface $handler): bool => $handler->isAvailable($storeId)
        ));
    }

    public function get(string $handlerId, int $storeId): ?HandlerInterface
    {
        foreach ($this->getAvailable($storeId) as $handler) {
            if ($handler->getId() === $handlerId) {
                return $handler;
            }
        }

        return null;
    }
}
