<?php

final class HostingDirectory
{
    public function __construct(private string $root)
    {
    }

    public static function locate(string $webPackage, string $documentRoot): self
    {
        $public = $documentRoot === '' ? false : realpath($documentRoot);
        $configured = trim((string) getenv('PCM_STORAGE_PARENT'));
        $parent = $configured === '' && $public !== false ? dirname($public) : realpath($configured);
        if ($public === false || $parent === false || dirname($public) === $public) {
            throw new RuntimeException('A private hosting directory outside the document root is required.');
        }

        $publicPath = self::comparablePath($public);
        $parentPath = self::comparablePath($parent);
        if ($parentPath === $publicPath || str_starts_with($parentPath, $publicPath.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('A private hosting directory outside the document root is required.');
        }

        $root = rtrim($parent, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR
            .'.pcm-panel-'.substr(hash('sha256', self::comparablePath($webPackage)), 0, 12);
        if (!is_dir($root) && !@mkdir($root, 0700) && !is_dir($root)) {
            throw new RuntimeException('The private hosting directory is not writable.');
        }
        $resolved = realpath($root);
        if (is_link($root) || $resolved === false || self::comparablePath($resolved) !== self::comparablePath($root)
            || !is_writable($resolved)
        ) {
            throw new RuntimeException('The private hosting directory is invalid.');
        }

        return new self($resolved);
    }

    private static function comparablePath(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? strtolower(str_replace('/', '\\', $path)) : $path;
    }

    public function setupPath(): string
    {
        return $this->root.'/hosting';
    }

    public function prepareApplication(string $package, string $revision): string
    {
        if (!preg_match('/\A[a-f0-9]{16}\z/', $revision)) {
            throw new RuntimeException('Invalid panel package revision.');
        }
        $application = $this->root.'/app-'.$revision;
        if (is_dir($application)) {
            return $application;
        }

        $lock = fopen($this->root.'/package.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the package.');
        }
        try {
            if (!is_dir($application)) {
                $this->extract($package, $application);
            }
        } finally {
            fclose($lock);
        }

        return $application;
    }

    private function extract(string $package, string $application): void
    {
        $staging = $this->root.'/extract-'.bin2hex(random_bytes(8));
        mkdir($staging, 0700);
        try {
            if (!defined('PCM_LOAD_PACKAGE')) {
                define('PCM_LOAD_PACKAGE', true);
            }
            foreach (require $package as $relative => $encoded) {
                $path = $staging.'/'.$relative;
                $parent = dirname($path);
                if (!is_dir($parent)) {
                    mkdir($parent, 0700, true);
                }
                $contents = base64_decode($encoded, true);
                if ($contents === false || file_put_contents($path, $contents) !== strlen($contents)) {
                    throw new RuntimeException('Cannot extract the panel package.');
                }
            }
            if (!rename($staging, $application)) {
                throw new RuntimeException('Cannot activate the package files.');
            }
        } finally {
            if (is_dir($staging)) {
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($staging);
            }
        }
    }
}
