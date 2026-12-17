<?php

namespace App\Tests;

use App\Installation\HostingRequest;
use App\Installation\DatabaseSetup;
use App\Kernel;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

require_once dirname(__DIR__).'/hosting/SetupFiles.php';
require_once dirname(__DIR__).'/hosting/WebSetup.php';

final class HostingInstallationTest extends TestCase
{
    public function testPhpEntryPointRoutesRequestsInsideASubdirectory(): void
    {
        $request = Request::create(
            'https://panel.example/central-manager/index.php?route=%2Fapi%2Fdashboard',
            server: ['SCRIPT_NAME' => '/central-manager/index.php', 'SCRIPT_FILENAME' => '/hosting/central-manager/index.php'],
        );
        $routed = HostingRequest::adapt($request);
        self::assertSame('/api/dashboard', $routed->getPathInfo());
        self::assertSame('/central-manager', $routed->getBasePath());
        self::assertTrue($routed->attributes->getBoolean('_pcm_query_routing'));
        self::assertTrue($routed->isSecure());
    }

    public function testInstallerRequiresHttpsAndProofOfHostingAccess(): void
    {
        $directory = __DIR__.'/../var/test-setup-'.bin2hex(random_bytes(8));
        $files = new \SetupFiles($directory);
        $installer = new \WebSetup($files);

        try {
            self::assertSame(403, $installer->handle(Request::create('http://panel.example/'))->getStatusCode());
            self::assertDirectoryDoesNotExist($directory);

            $form = $installer->handle(Request::create('https://panel.example/'));
            self::assertSame(200, $form->getStatusCode());
            self::assertFileExists($files->keyPath());
            self::assertStringNotContainsString($files->key(), $form->getContent());
            self::assertSame(403, $installer->handle(Request::create('https://panel.example/', 'POST', ['key' => 'wrong']))->getStatusCode());
            self::assertNull($files->pending());

            $valid = Request::create('https://panel.example/', 'POST', ['key' => $files->key()]);
            self::assertSame(422, $installer->handle($valid)->getStatusCode());
            self::assertFalse($files->isInstalled());
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testInitialMigrationAndAdminCreationShareTheSameDatabaseConnection(): void
    {
        $originalUrl = $_SERVER['DATABASE_URL'];
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($originalUrl);
        $database = substr($params['dbname'], 0, 60).'_web';
        self::assertMatchesRegularExpression('/\A[a-zA-Z0-9_]{1,64}\z/', $database);
        $db = DriverManager::getConnection($params);
        $db->executeStatement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4');
        $path = parse_url($originalUrl, PHP_URL_PATH);
        $offset = strrpos(explode('?', $originalUrl, 2)[0], '/');
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = substr_replace($originalUrl, '/'.$database, $offset, strlen($path));
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
            $setup = $kernel->getContainer()->get(DatabaseSetup::class);
            $events = [];
            $prepare = static function () use (&$events): void {
                $events[] = 'prepared';
            };
            $activate = static function () use (&$events): void {
                $events[] = 'activated';
            };
            $setup->install('Fixture', 'admin@example.test', 'testing password phrase', false, $prepare, $activate);
            self::assertSame(['prepared', 'activated'], $events);
            self::assertSame('admin@example.test', $db->fetchOne('SELECT email FROM '.$database.'.app_user'));
            self::assertSame('admin.created', $db->fetchOne('SELECT action FROM '.$database.'.activity'));

            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Selecciona una base de datos vacía');
            $setup->install('Fixture', 'other@example.test', 'testing password phrase', false, $prepare, $activate);
        } finally {
            $kernel->shutdown();
            $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $originalUrl;
            $db->executeStatement('DROP DATABASE '.$database);
        }
    }
}
