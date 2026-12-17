<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3).'/config/config.inc.php';

try {
    $connector = Module::getInstanceByName('pcmconnector');
    if (!$connector || !Module::isEnabled('pcmconnector')) {
        throw new RuntimeException('Install and enable the connector first.');
    }
    $connector->poll();
    fwrite(STDOUT, "Inventory sent.\n");
} catch (Exception $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
