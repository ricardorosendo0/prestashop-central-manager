<?php

namespace PcmConnector;

use PrestaShop\PrestaShop\Core\Addon\Module\ModuleManagerBuilder;

final class ModulePilot
{
    public static function inspect(string $path): array
    {
        if (!is_file($path) || filesize($path) > 20 * 1024 * 1024) {
            throw new \RuntimeException('Select a module ZIP of up to 20 MiB.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, defined('ZipArchive::RDONLY') ? \ZipArchive::RDONLY : 0) !== true) {
            throw new \RuntimeException('Select a valid module ZIP.');
        }
        try {
            if ($zip->numFiles < 2 || $zip->numFiles > 4000) {
                throw new \RuntimeException('The module archive has an unsupported number of entries.');
            }
            $root = null;
            $entries = [];
            $total = 0;
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $entry = $zip->statIndex($index);
                if (!$entry || !preg_match('~\A([a-zA-Z0-9_]{1,96})/(?:[^\\\\:\x00-\x1f]+)?\z~', $entry['name'], $parts)
                    || preg_match('~(?:^|/)\.{1,2}(?:/|$)|//~', $entry['name'])
                    || isset($entries[strtolower(rtrim($entry['name'], '/'))])
                ) {
                    throw new \RuntimeException('The ZIP must contain one module folder with valid file paths.');
                }
                $root = $root ?? $parts[1];
                if ($parts[1] !== $root || strcasecmp($root, 'pcmconnector') === 0) {
                    throw new \RuntimeException('Select the ZIP for the specific module you want to update.');
                }
                if (!$zip->getExternalAttributesIndex($index, $system, $attributes)) {
                    throw new \RuntimeException('The archive entry could not be checked.');
                }
                $type = ($attributes >> 16) & 0170000;
                if ($system === \ZipArchive::OPSYS_UNIX && !in_array($type, [0, 0040000, 0100000], true)) {
                    throw new \RuntimeException('The archive contains an unsupported file type.');
                }
                if (in_array(_PS_VERSION_, ['1.7.8.11', '8.2.6'], true)) {
                    self::checkLegacyDestination($entry['name']);
                }
                $entries[strtolower(rtrim($entry['name'], '/'))] = true;
                $total += $entry['size'];
                if ($total > 100 * 1024 * 1024) {
                    throw new \RuntimeException('The extracted module exceeds 100 MiB.');
                }
            }
            $config = $zip->statName($root.'/config.xml');
            if (!$config || $config['size'] > 32768 || $zip->locateName($root.'/'.$root.'.php') === false) {
                throw new \RuntimeException('The module ZIP needs its main PHP file and a small config.xml.');
            }
            $xml = $zip->getFromName($root.'/config.xml', 32768);
            $metadata = is_string($xml) && stripos($xml, '<!DOCTYPE') === false
                ? @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET) : false;
            if (!$metadata || $metadata->getName() !== 'module' || (string) $metadata->name !== $root
                || !preg_match('/\A[0-9]+(?:\.[0-9]+)*(?:[-+][0-9a-zA-Z.-]+)?\z/', (string) $metadata->version)
                || strlen((string) $metadata->version) > 64
            ) {
                throw new \RuntimeException('The config.xml module name or version is invalid.');
            }

            return ['name' => $root, 'version' => (string) $metadata->version, 'sha256' => hash_file('sha256', $path)];
        } finally {
            $zip->close();
        }
    }

    public static function installedVersion(string $name): ?string
    {
        foreach (\Module::getModulesInstalled() as $module) {
            if ($module['name'] === $name) {
                return (string) $module['version'];
            }
        }

        return null;
    }

    private static function checkLegacyDestination(string $entry): void
    {
        // The older ZIP handlers write into the installed module directory.
        $destination = rtrim(_PS_MODULE_DIR_, '/');
        foreach (explode('/', rtrim($entry, '/')) as $part) {
            $destination .= '/'.$part;
            if (is_link($destination) || (is_file($destination) && (stat($destination)['nlink'] ?? 0) !== 1)) {
                throw new \RuntimeException('The installed module contains a linked destination. Review it before updating.');
            }
        }
    }

    public static function apply(string $name, string $path, string $version): bool
    {
        $updater = ModuleManagerBuilder::getInstance()->build();
        return _PS_VERSION_ === '1.7.8.11'
            ? (bool) $updater->upgrade($name, $version, $path)
            : $updater->upgrade($name, $path);
    }
}
