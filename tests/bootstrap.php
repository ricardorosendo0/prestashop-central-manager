<?php

require dirname(__DIR__).'/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$url = getenv('TEST_DATABASE_URL');
if ($url === false || !(str_ends_with((string) parse_url($url, PHP_URL_PATH), '_test'))) {
    throw new RuntimeException('Set TEST_DATABASE_URL to a dedicated MariaDB database ending in _test.');
}

$params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);
$database = $params['dbname'].'_'.bin2hex(random_bytes(5));
if (!preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $database)) {
    throw new RuntimeException('Invalid test database name.');
}
unset($params['dbname']);
$connection = DriverManager::getConnection($params);
$connection->executeStatement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4');
register_shutdown_function(static function () use ($connection, $database): void {
    $connection->executeStatement('DROP DATABASE '.$database);
});

// Replace only the URL path. The username, host and query remain unchanged.
$parts = parse_url($url);
$pathOffset = strrpos(explode('?', $url, 2)[0], '/');
$testUrl = substr_replace($url, '/'.$database, $pathOffset, strlen($parts['path']));
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
$_SERVER['APP_SECRET'] = $_ENV['APP_SECRET'] = bin2hex(random_bytes(32));
$_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $testUrl;

$kernel = new App\Kernel('test', false);
$kernel->boot();
$application = new Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
$application->setAutoExit(false);
$status = $application->run(new Symfony\Component\Console\Input\ArrayInput([
    'command' => 'doctrine:migrations:migrate',
    '--no-interaction' => true,
]), new Symfony\Component\Console\Output\NullOutput());
$kernel->shutdown();
if ($status !== 0) {
    throw new RuntimeException('Could not apply the migrations to the temporary MariaDB database.');
}
