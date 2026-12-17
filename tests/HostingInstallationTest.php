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
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__).'/hosting/SetupFiles.php';
require_once dirname(__DIR__).'/hosting/WebSetup.php';
require_once dirname(__DIR__).'/hosting/HostingDirectory.php';

final class HostingInstallationTest extends TestCase
{
    public function testPrivateStorageUsesTheNativeDocumentRootPath(): void
    {
        $filesystem = new Filesystem();
        $parent = $filesystem->tempnam(sys_get_temp_dir(), 'pcm-hosting-');
        $filesystem->remove($parent);
        $public = $parent.DIRECTORY_SEPARATOR.'public';
        $package = $public.DIRECTORY_SEPARATOR.'central-manager';
        $previous = getenv('PCM_STORAGE_PARENT');

        try {
            $filesystem->mkdir($package);
            putenv('PCM_STORAGE_PARENT');
            $setupPath = \HostingDirectory::locate($package, $public)->setupPath();
            self::assertSame(realpath($parent), realpath(dirname($setupPath, 2)));
            self::assertDirectoryExists(dirname($setupPath));

            putenv('PCM_STORAGE_PARENT='.$package);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('outside the document root');
            \HostingDirectory::locate($package, $public);
        } finally {
            $previous === false ? putenv('PCM_STORAGE_PARENT') : putenv('PCM_STORAGE_PARENT='.$previous);
            $filesystem->remove($parent);
        }
    }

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
            self::assertSame(403, $installer->handle(Request::create('https://panel.example/', server: [
                'PHP_AUTH_USER' => 'owner',
                'HTTP_REMOTE_USER' => 'owner',
                'HTTP_REDIRECT_REMOTE_USER' => 'owner',
            ]))->getStatusCode());
            self::assertDirectoryDoesNotExist($directory);

            $server = ['REMOTE_USER' => 'owner'];
            $form = $installer->handle(Request::create('https://panel.example/', server: $server));
            self::assertSame(200, $form->getStatusCode());
            self::assertStringNotContainsString('Clave de instalación', $form->getContent());
            self::assertFileDoesNotExist($directory.'/setup-key.php');
            [$token, $cookies] = $this->formCredentials($form);
            self::assertSame(403, $installer->handle(Request::create('https://panel.example/', 'POST', ['_csrf' => $token], server: $server))->getStatusCode());
            self::assertSame(403, $installer->handle(Request::create('https://panel.example/', 'POST', ['_csrf' => $token], $cookies,
                server: ['REMOTE_USER' => 'another-user']))->getStatusCode());
            self::assertNull($files->pending());

            $redirected = ['REDIRECT_REMOTE_USER' => 'owner'];
            $redirectedForm = $installer->handle(Request::create('https://panel.example/', server: $redirected));
            self::assertSame(200, $redirectedForm->getStatusCode());
            self::assertSame(403, $installer->handle(Request::create('https://panel.example/', 'POST', ['_csrf' => $token], $cookies,
                server: ['REMOTE_USER' => 'another-user', ...$redirected]))->getStatusCode());
            $valid = Request::create('https://panel.example/', 'POST', ['_csrf' => $token], $cookies, server: $redirected);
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

    public function testInterruptedInstallationCanMoveToAnotherEmptyDatabase(): void
    {
        $server = $_SERVER;
        $environment = $_ENV;
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($_SERVER['DATABASE_URL']);
        $replacement = substr($params['dbname'], 0, 58).'_retry';
        self::assertMatchesRegularExpression('/\A[a-zA-Z0-9_]{1,64}\z/', $replacement);
        $directory = __DIR__.'/../var/test-setup-'.bin2hex(random_bytes(8));
        $files = new \SetupFiles($directory);
        $installer = new \WebSetup($files);
        $database = DriverManager::getConnection($params);
        $database->executeStatement('CREATE DATABASE '.$replacement.' CHARACTER SET utf8mb4');

        try {
            $url = 'https://panel.example/';
            $authenticated = ['REMOTE_USER' => 'owner'];
            [$token, $cookies] = $this->formCredentials($installer->handle(Request::create($url, server: $authenticated)));
            $pending = ['dsn' => 'mysql://incomplete@localhost/previous', 'secret' => bin2hex(random_bytes(32))];
            $files->prepare($pending);
            $data = [
                '_csrf' => $token, 'host' => $params['host'], 'port' => (string) ($params['port'] ?? 3306),
                'database' => $params['dbname'], 'db_user' => $params['user'], 'db_password' => $params['password'] ?? '',
                'name' => 'Recovery fixture', 'email' => 'recovery@example.test', 'password' => 'recovery password phrase',
            ];
            $occupied = $installer->handle(Request::create($url, 'POST', $data, $cookies, server: $authenticated));
            self::assertSame(422, $occupied->getStatusCode());
            self::assertStringContainsString('Selecciona una base de datos vacía', $occupied->getContent());
            self::assertSame($pending, $files->pending());

            $data['database'] = $replacement;
            [$data['_csrf'], $cookies] = $this->formCredentials($occupied);
            self::assertSame(303, $installer->handle(Request::create($url, 'POST', $data, $cookies, server: $authenticated))->getStatusCode());
            self::assertTrue($files->isInstalled());
            self::assertNull($files->pending());
            self::assertFileDoesNotExist($directory.'/setup-csrf.php');
            self::assertSame($data['email'], $database->fetchOne('SELECT email FROM '.$replacement.'.app_user'));
            self::assertSame(0, (int) $database->fetchOne('SELECT COUNT(*) FROM app_user WHERE email = ?', [$data['email']]));
        } finally {
            $_SERVER = $server;
            $_ENV = $environment;
            (new Filesystem())->remove($directory);
            $database->executeStatement('DROP DATABASE '.$replacement);
        }
    }

    public function testNewPackageUsesFreshApplicationFilesWithExistingPrivateState(): void
    {
        $filesystem = new Filesystem();
        $root = __DIR__.'/../var/test-package-'.bin2hex(random_bytes(8));
        $fixture = $root.'/fixture.php';
        $legacy = $root.'/app/legacy.txt';
        try {
            $filesystem->dumpFile($legacy, 'old code');
            $filesystem->dumpFile($fixture, '<?php return '.var_export(['index.txt' => base64_encode('new code')], true).';');
            $directory = new \HostingDirectory($root);
            $app = $directory->prepareApplication($fixture, '0123456789abcdef');
            self::assertSame('new code', file_get_contents($app.'/index.txt'));
            self::assertFileExists($legacy);
            self::assertSame($app, $directory->prepareApplication($fixture, '0123456789abcdef'));
            self::assertSame($root.'/hosting', $directory->setupPath());
        } finally {
            $filesystem->remove($root);
        }
    }

    private function formCredentials(Response $form): array
    {
        self::assertMatchesRegularExpression('/name="_csrf" value="[a-f0-9]{64}"/', $form->getContent());
        preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $form->getContent(), $matches);
        $cookie = $form->headers->getCookies()[0];
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());

        return [$matches[1], [$cookie->getName() => $cookie->getValue()]];
    }
}
