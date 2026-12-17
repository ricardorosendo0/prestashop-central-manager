<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__.'/src/Credentials.php';
require_once __DIR__.'/src/Inventory.php';
require_once __DIR__.'/src/Transport.php';

use PcmConnector\Credentials;
use PcmConnector\InventoryAdapter;
use PcmConnector\Transport;

class Pcmconnector extends Module
{
    const SETTINGS = 'PCMCONNECTOR_SETTINGS';

    public function __construct()
    {
        $this->name = 'pcmconnector';
        $this->tab = 'administration';
        $this->version = '0.1.1';
        $this->author = 'PrestaShop Central Manager';
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => '9.99.99'];
        parent::__construct();
        $this->displayName = $this->l('Central Manager');
        $this->description = $this->l('Connects this shop to the central inventory panel.');
    }

    public function install()
    {
        if (PHP_VERSION_ID < 70100 || !extension_loaded('curl') || !extension_loaded('openssl')
            || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true) || Shop::isFeatureActive()
        ) {
            $this->_errors[] = $this->l('The connector requires PHP 7.1+, cURL, OpenSSL with AES-GCM, and a single shop.');

            return false;
        }

        return parent::install();
    }

    public function uninstall()
    {
        return parent::uninstall() && Configuration::deleteByName(self::SETTINGS);
    }

    public function getContent()
    {
        if (Shop::isFeatureActive()) {
            return $this->displayError($this->l('This release supports single-shop installations.'));
        }

        $message = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && Tools::isSubmit('pcm_action')) {
            if (!hash_equals(Tools::getAdminTokenLite('AdminModules'), (string) Tools::getValue('pcm_csrf'))) {
                return $this->displayError($this->l('The form session has expired.'));
            }
            try {
                $this->withLock(function () {
                    switch (Tools::getValue('pcm_action')) {
                        case 'pair':
                            $this->pair(
                                (string) Tools::getValue('pcm_endpoint'),
                                (string) Tools::getValue('pcm_id'),
                                (string) Tools::getValue('pcm_code')
                            );
                            break;
                        case 'poll':
                            $this->pollLocked();
                            break;
                        case 'forget':
                            if (!Configuration::deleteByName(self::SETTINGS)) {
                                throw new RuntimeException('Could not remove the local credential.');
                            }
                            break;
                        default:
                            throw new InvalidArgumentException('Unknown action.');
                    }
                });
                $message = $this->displayConfirmation($this->l('Connector settings updated.'));
            } catch (Exception $e) {
                $message = $this->displayError(Tools::safeOutput($e->getMessage()));
            }
        }

        $stored = $this->settings();
        $csrf = Tools::safeOutput(Tools::getAdminTokenLite('AdminModules'));
        $html = '<div class="panel"><h3>Central Manager</h3><form method="post">'
            .'<input type="hidden" name="pcm_csrf" value="'.$csrf.'">';
        if (empty($stored['paired'])) {
            $endpoint = Tools::safeOutput($stored['endpoint'] ?? '');
            $id = Tools::safeOutput($stored['id'] ?? '');
            $html .= '<label for="pcm_endpoint">Central panel HTTPS URL</label>'
                .'<input id="pcm_endpoint" name="pcm_endpoint" type="url" value="'.$endpoint.'">'
                .'<label for="pcm_id">Connection ID</label>'
                .'<input id="pcm_id" name="pcm_id" value="'.$id.'">'
                .'<label for="pcm_code">Pairing code</label>'
                .'<input id="pcm_code" name="pcm_code" type="password" autocomplete="off">'
                .'<button class="btn btn-primary" name="pcm_action" value="pair">Pair</button>';
        } else {
            $html .= '<p>Paired to '.Tools::safeOutput($stored['endpoint']).'</p>'
                .'<button class="btn btn-primary" name="pcm_action" value="poll">Send inventory now</button>';
        }
        if ($stored) {
            $html .= ' <button class="btn btn-default" name="pcm_action" value="forget" formnovalidate>Forget local credential</button>';
        }

        return $message.$html.'</form></div>';
    }

    public function poll()
    {
        $this->withLock(function () {
            $this->pollLocked();
        });
    }

    private function pair($endpoint, $id, $code)
    {
        $endpoint = Transport::endpoint(trim($endpoint));
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id) || !preg_match('/\A[a-f0-9]{64}\z/', $code)) {
            throw new InvalidArgumentException('Invalid connection ID or pairing code.');
        }
        $existing = $this->settings();
        if (!empty($existing['paired'])) {
            throw new RuntimeException('Forget the local credential before pairing again.');
        }

        $credentials = new Credentials(_COOKIE_KEY_);
        $scope = $endpoint.'/api/connector/'.$id;
        if (($existing['endpoint'] ?? null) === $endpoint && ($existing['id'] ?? null) === $id) {
            $settings = $existing;
            $token = $credentials->open($settings['credential'], $scope);
        } else {
            $token = bin2hex(random_bytes(32));
            $settings = [
                'endpoint' => $endpoint,
                'id' => $id,
                'credential' => $credentials->seal($token, $scope),
                'sequence' => 0,
                'paired' => false,
            ];
            $this->save($settings);
        }

        (new Transport())->post(Transport::connectorUrl($endpoint, $id, 'pair'), $token, ['code' => $code], 'paired');
        $settings['paired'] = true;
        $this->save($settings);
    }

    private function pollLocked()
    {
        $settings = $this->settings();
        if (empty($settings['paired'])) {
            throw new RuntimeException('Pair the shop before sending a report.');
        }
        $endpoint = Transport::endpoint($settings['endpoint']);
        $scope = $endpoint.'/api/connector/'.$settings['id'];
        $modules = InventoryAdapter::forVersion(_PS_VERSION_)->read();
        $settings['sequence']++;
        $this->save($settings);
        $token = (new Credentials(_COOKIE_KEY_))->open($settings['credential'], $scope);
        (new Transport())->post(Transport::connectorUrl($endpoint, $settings['id'], 'poll'), $token, [
            'sequence' => $settings['sequence'],
            'prestashop' => _PS_VERSION_,
            'php' => PHP_VERSION,
            'health' => (bool) Configuration::get('PS_SHOP_ENABLE') ? 'healthy' : 'degraded',
            'modules' => $modules,
        ], 'accepted');
    }

    private function withLock(callable $callback)
    {
        if (Shop::isFeatureActive()) {
            throw new RuntimeException('This release supports single-shop installations.');
        }
        $lock = fopen(_PS_CACHE_DIR_.'/pcmconnector.lock', 'c');
        if (!$lock) {
            throw new RuntimeException('Could not open the connector lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('A connector operation is already running.');
            }
            $callback();
        } finally {
            fclose($lock);
        }
    }

    private function settings()
    {
        return json_decode((string) Configuration::getGlobalValue(self::SETTINGS), true) ?: [];
    }

    private function save(array $settings)
    {
        if (!Configuration::updateGlobalValue(self::SETTINGS, json_encode($settings))) {
            throw new RuntimeException('Could not save the connector settings.');
        }
    }
}
