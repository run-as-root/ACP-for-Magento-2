<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

// Bootstrap for running the unit tests outside a Magento installation (composer install in the module root).
// Inside Magento, run them with dev/tests/unit/phpunit.xml.dist instead.
$autoloaders = [
    __DIR__ . '/../../vendor/autoload.php',          // module checked out on its own
    __DIR__ . '/../../../../autoload.php',           // module installed in vendor/
    __DIR__ . '/../../../../../../vendor/autoload.php', // module in app/code
];
foreach ($autoloaders as $autoloader) {
    if (is_file($autoloader)) {
        require_once $autoloader;
        break;
    }
}

// Magento generates *Factory classes at runtime. The tests only mock them, so an empty shell is enough.
spl_autoload_register(static function (string $className): void {
    if (!str_ends_with($className, 'Factory') || !preg_match('/^[A-Za-z0-9_\\\\]+$/', $className)) {
        return;
    }
    $separator = strrpos($className, '\\');
    $namespace = $separator === false ? '' : substr($className, 0, $separator);
    $shortName = $separator === false ? $className : substr($className, $separator + 1);

    // phpcs:ignore Squiz.PHP.Eval.Discouraged
    eval(sprintf(
        'namespace %s { class %s { public function create(array $data = []) { return null; } } }',
        $namespace,
        $shortName
    ));
});
