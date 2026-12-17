<?php

declare(strict_types=1);

$root = $argv[1];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$paths = [];
foreach ($files as $file) {
    if (!$file->isFile() || $file->isLink()) {
        throw new RuntimeException('The hosting package accepts regular files only.');
    }
    $paths[] = $file->getPathname();
}
sort($paths);

echo "<?php\nif (!defined('PCM_LOAD_PACKAGE')) { http_response_code(404); exit; }\nreturn [\n";
foreach ($paths as $path) {
    echo var_export(substr($path, strlen($root) + 1), true), ' => ', var_export(base64_encode(file_get_contents($path)), true), ",\n";
}
echo "];\n";
