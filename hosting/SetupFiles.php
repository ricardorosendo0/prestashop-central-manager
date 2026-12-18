<?php

final class SetupFiles
{
    public function __construct(private string $directory)
    {
    }

    public function lock()
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('The hosting directory is not writable.');
        }
        $handle = fopen($this->directory.'/install.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the installation lock.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    public function isInstalled(): bool
    {
        clearstatcache(true, $this->directory.'/active.php');

        return is_file($this->directory.'/active.php');
    }

    public function configuration(): array
    {
        return require $this->directory.'/active.php';
    }

    public function csrfSecret(): string
    {
        $path = $this->directory.'/setup-csrf.php';
        if (!is_file($path)) {
            $this->write('setup-csrf.php', bin2hex(random_bytes(32)));
        }

        return require $path;
    }

    public function isSchemaReady(string $build): bool
    {
        clearstatcache(true, $this->directory.'/schema-'.$build.'.php');

        return is_file($this->directory.'/schema-'.$build.'.php');
    }

    public function markSchemaReady(string $build): void
    {
        $this->write('schema-'.$build.'.php', $build);
    }

    public function pending(): ?array
    {
        $path = $this->directory.'/pending.php';

        return is_file($path) ? require $path : null;
    }

    public function prepare(#[SensitiveParameter] array $config): void
    {
        $this->write('pending.php', $config);
    }

    public function activate(): void
    {
        if (!rename($this->directory.'/pending.php', $this->directory.'/active.php')) {
            throw new RuntimeException('Cannot activate the panel.');
        }
        @unlink($this->directory.'/setup-key.php');
        @unlink($this->directory.'/setup-csrf.php');
    }

    private function write(string $name, #[SensitiveParameter] string|array $value): void
    {
        $temporary = tempnam($this->directory, 'write-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create private setup file.');
        }

        try {
            $contents = "<?php\nreturn ".var_export($value, true).";\n";
            if (!chmod($temporary, 0600) || file_put_contents($temporary, $contents) !== strlen($contents)
                || !rename($temporary, $this->directory.'/'.$name)
            ) {
                throw new RuntimeException('Cannot save private setup file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
