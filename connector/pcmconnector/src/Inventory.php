<?php

namespace PcmConnector;

abstract class InventoryAdapter
{
    public function read()
    {
        $modules = \Module::getModulesInstalled();
        if (!is_array($modules)) {
            throw new \RuntimeException('PrestaShop did not return the installed modules.');
        }

        $inventory = [];
        foreach ($modules as $module) {
            if (empty($module['name']) || !isset($module['version'])) {
                throw new \RuntimeException('PrestaShop returned an incomplete module record.');
            }
            $inventory[] = [
                'name' => (string) $module['name'],
                'version' => $module['version'] === '' ? 'unknown' : (string) $module['version'],
                'enabled' => (bool) \Module::isEnabled($module['name']),
            ];
        }

        return $inventory;
    }

    public function activeTheme()
    {
        $theme = \Context::getContext()->shop->theme ?? null;
        if (!$theme) {
            return null;
        }

        $name = $theme->getName();
        $version = $theme->get('version');
        if (!is_string($name) || $name === '' || strlen($name) > 96) {
            return null;
        }

        return [
            'name' => $name,
            'version' => is_string($version) && $version !== '' && strlen($version) <= 64 ? $version : null,
        ];
    }

    public static function forVersion($version)
    {
        if (preg_match('/^1\.7\./', $version)) {
            return new PrestaShop17Adapter();
        }
        if (preg_match('/^8\./', $version)) {
            return new PrestaShop8Adapter();
        }
        if (preg_match('/^9\./', $version)) {
            return new PrestaShop9Adapter();
        }

        throw new \InvalidArgumentException('Unsupported PrestaShop version.');
    }
}

final class PrestaShop17Adapter extends InventoryAdapter
{
}

final class PrestaShop8Adapter extends InventoryAdapter
{
}

final class PrestaShop9Adapter extends InventoryAdapter
{
}
