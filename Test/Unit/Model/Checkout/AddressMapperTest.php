<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout;

use Magento\Directory\Model\Region;
use Magento\Directory\Model\RegionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\AddressMapper;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;

final class AddressMapperTest extends TestCase
{
    use StubsMagicMethods;

    /**
     * @dataProvider nameProvider
     */
    #[DataProvider('nameProvider')]
    public function test_split_name(string $name, array $expected): void
    {
        $this->assertSame($expected, $this->createMapper(null)->splitName($name));
    }

    public static function nameProvider(): array
    {
        return [
            'two parts' => ['Erika Musterfrau', ['Erika', 'Musterfrau']],
            'several first names' => ['Anna Maria  Schmidt', ['Anna Maria', 'Schmidt']],
            'single name fills both' => ['Cher', ['Cher', 'Cher']],
            'empty' => ['  ', ['', '']],
        ];
    }

    public function test_address_is_mapped_with_a_known_region(): void
    {
        $data = $this->createMapper(81)->toQuoteAddress(
            [
                'name' => 'Erika Musterfrau',
                'line_one' => 'Domstrasse 1',
                'line_two' => '2. OG',
                'city' => 'Wuerzburg',
                'state' => 'BY',
                'country' => 'DE',
                'postal_code' => '97070',
            ],
            ['phone_number' => '+4993112345', 'email' => 'erika@example.com']
        );

        $this->assertSame('Erika', $data['firstname']);
        $this->assertSame('Musterfrau', $data['lastname']);
        $this->assertSame(['Domstrasse 1', '2. OG'], $data['street']);
        $this->assertSame('DE', $data['country_id']);
        $this->assertSame('97070', $data['postcode']);
        $this->assertSame('+4993112345', $data['telephone']);
        $this->assertSame(81, $data['region_id']);
        $this->assertSame('Bayern', $data['region']);
    }

    public function test_unknown_region_is_kept_as_text(): void
    {
        $data = $this->createMapper(null)->toQuoteAddress(
            ['line_one' => 'x', 'city' => 'x', 'state' => 'Somewhere', 'country' => 'XX', 'postal_code' => '1'],
            ['name' => 'Erika Musterfrau']
        );

        $this->assertNull($data['region_id']);
        $this->assertSame('Somewhere', $data['region']);
        $this->assertSame('Erika', $data['firstname']);
        $this->assertSame(['x'], $data['street']);
    }

    private function createMapper(?int $regionId): AddressMapper
    {
        $region = $this->createMock(Region::class);
        $region->method('loadByCode')->willReturnSelf();
        $region->method('loadByName')->willReturnSelf();
        $this->stub($region, 'getId', $regionId);
        $this->stub($region, 'getName', 'Bayern');
        $this->stub($region, 'getCode', 'BY');

        $factory = $this->createMock(RegionFactory::class);
        $factory->method('create')->willReturn($region);

        return new AddressMapper($factory);
    }
}
