<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$path = $argv[2] ?? '';
if (!$id || $path === '' || $path[0] !== '/' || ($argv[3] ?? null) !== '--backup-ready' || $argc !== 4) {
    fwrite(STDERR, "Usage: php module-worker.php PLAN_ID /private/module.zip --backup-ready\n");
    exit(2);
}

$resolved = realpath($path);
$shopRoot = realpath(dirname(__DIR__, 3));
if ($resolved === false || $shopRoot === false || strpos($resolved, $shopRoot.DIRECTORY_SEPARATOR) === 0
    || !is_file($resolved) || !is_readable($resolved)
) {
    fwrite(STDERR, "Use a readable ZIP in a private directory outside the shop.\n");
    exit(2);
}

try {
    // Mirror the bootstrap of the corresponding native PrestaShop console.
    if (is_file($shopRoot.'/app/AdminKernel.php')) {
        require_once $shopRoot.'/autoload.php';
        (new Symfony\Component\Dotenv\Dotenv())->usePutenv(false)->loadEnv($shopRoot.'/.env');
    }
    require_once $shopRoot.'/config/config.inc.php';
    if (!in_array(_PS_VERSION_, ['1.7.8.11', '8.2.6', '9.2.2'], true)) {
        throw new RuntimeException('The module worker is available for PrestaShop 1.7.8.11, 8.2.6 and 9.2.2.');
    }
    if (_PS_VERSION_ === '9.2.2') {
        $kernel = new AdminKernel('prod', false);
    } else {
        $kernel = new AppKernel('prod', false);
    }
    $kernel->boot();
    $context = Context::getContext();
    if (!$context->employee) {
        // The module hooks require an employee object. The CLI worker has no employee account.
        $context->employee = new Employee();
    }
    if (_PS_VERSION_ === '9.2.2') {
        $contextPreparer = $kernel->getContainer()->get(PrestaShop\PrestaShop\Core\Context\ContextBuilderPreparer::class);
        $contextPreparer->prepareFromLegacyContext($context);
        $contextPreparer->prepareLanguageId((int) Configuration::get('PS_LANG_DEFAULT'));
    }
    $connector = Module::getInstanceByName('pcmconnector');
    if (!$connector || !Module::isEnabled('pcmconnector')) {
        throw new RuntimeException('Install and enable the connector first.');
    }
    $source = fopen($resolved, 'rb');
    $snapshot = tmpfile();
    if ($source === false || $snapshot === false) {
        throw new RuntimeException('The worker could not open a private package snapshot.');
    }
    try {
        $limit = 20 * 1024 * 1024;
        $copied = stream_copy_to_stream($source, $snapshot, $limit + 1);
        if ($copied === false || $copied === 0 || $copied > $limit
            || fgetc($source) !== false || !feof($source) || !fflush($snapshot)
        ) {
            throw new RuntimeException('The package snapshot is incomplete or exceeds 20 MiB.');
        }
        $snapshotPath = stream_get_meta_data($snapshot)['uri'];
        fwrite(STDOUT, $connector->runModuleWorker($id, $snapshotPath).PHP_EOL);
    } finally {
        fclose($source);
        fclose($snapshot);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
