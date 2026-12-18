<?php

namespace App\Tests\Fixture {
    final class ModuleApi
    {
        public static function getModulesInstalled(): array
        {
            return [
                ['name' => 'catalog', 'version' => '2.1'],
                ['name' => 'search', 'version' => '1.0'],
            ];
        }

        public static function isEnabled(string $name): bool
        {
            return $name === 'catalog';
        }
    }

    final class ContextApi
    {
        public static ?object $theme = null;

        public static function getContext(): object
        {
            return (object) ['shop' => (object) ['theme' => self::$theme]];
        }
    }
}

namespace App\Tests {
    use App\Tests\Fixture\ContextApi;
    use App\Tests\Fixture\ModuleApi;
    use PcmConnector\Credentials;
    use PcmConnector\InventoryAdapter;
    use PcmConnector\Transport;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    require_once dirname(__DIR__).'/connector/pcmconnector/src/Inventory.php';
    require_once dirname(__DIR__).'/connector/pcmconnector/src/Credentials.php';
    require_once dirname(__DIR__).'/connector/pcmconnector/src/Transport.php';

    final class ConnectorTest extends TestCase
    {
        public static function adapterVersions(): iterable
        {
            yield '1.7' => ['1.7.8.11', 'PrestaShop17Adapter'];
            yield '8' => ['8.2.6', 'PrestaShop8Adapter'];
            yield '9' => ['9.0.0', 'PrestaShop9Adapter'];
        }

        #[DataProvider('adapterVersions')]
        public function testInventoryAdapter(string $version, string $class): void
        {
            if (!class_exists('Module', false)) {
                class_alias(ModuleApi::class, 'Module');
            }
            $adapter = InventoryAdapter::forVersion($version);
            self::assertInstanceOf('PcmConnector\\'.$class, $adapter);
            self::assertSame([
                ['name' => 'catalog', 'version' => '2.1', 'enabled' => true],
                ['name' => 'search', 'version' => '1.0', 'enabled' => false],
            ], $adapter->read());
        }

        public function testVersionOutsideMatrixIsRejected(): void
        {
            $this->expectException(\InvalidArgumentException::class);
            InventoryAdapter::forVersion('10.0.0');
        }

        public function testActiveThemeKeepsAnUnknownVersionDistinctFromAMissingTheme(): void
        {
            class_alias(ContextApi::class, 'Context');
            $adapter = InventoryAdapter::forVersion('9.2.1');
            self::assertNull($adapter->activeTheme());
            ContextApi::$theme = new class {
                public function getName(): string
                {
                    return 'classic';
                }

                public function get(string $name): ?string
                {
                    return null;
                }
            };
            self::assertSame(['name' => 'classic', 'version' => null], $adapter->activeTheme());
        }

        public function testProtectedCredentialCannotBeTransferredToAnotherEndpoint(): void
        {
            $vault = new Credentials('fixture key');
            $token = bin2hex(random_bytes(32));
            $scope = 'https://central.example/api/connector/abc';
            $sealed = $vault->seal($token, $scope);
            self::assertStringNotContainsString($token, $sealed);
            self::assertSame($token, $vault->open($sealed, $scope));
            $this->expectException(\RuntimeException::class);
            $vault->open($sealed, 'https://other.example/api/connector/abc');
        }

        public function testConnectorSupportsTheStandalonePhpEntryPoint(): void
        {
            self::assertSame(
                'https://panel.example/central/index.php?route=%2Fapi%2Fconnector%2F123%2Fpoll',
                Transport::connectorUrl('https://panel.example/central/index.php', '123', 'poll'),
            );
            self::assertSame(
                'https://panel.example/central/api/connector/123/pair',
                Transport::connectorUrl('https://panel.example/central', '123', 'pair'),
            );
        }

        public function testTransportRejectsInsecureUrl(): void
        {
            self::assertSame('https://central.example/panel', Transport::endpoint('https://central.example/panel/'));
            $this->expectException(\InvalidArgumentException::class);
            Transport::endpoint('http://central.example');
        }
    }
}
