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
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

class Pcmconnector extends Module
{
    const SETTINGS = 'PCMCONNECTOR_SETTINGS';
    private const FORM_TOKEN_ID = 'pcmconnector_configuration';

    public function __construct()
    {
        $this->name = 'pcmconnector';
        $this->tab = 'administration';
        $this->version = '0.2.0';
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

        $tokenManager = null;
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            // The PrestaShop 9 admin token is masked on each request. Use a dedicated Symfony form token.
            $requests = $this->get('request_stack');
            $request = $requests instanceof RequestStack ? $requests->getCurrentRequest() : null;
            if (!$request || !$request->hasSession()) {
                return $this->displayError($this->l('Reopen the module from the back office to start a form session.'));
            }
            $tokenManager = new CsrfTokenManager(null, new SessionTokenStorage($requests), $requests);
        }
        $formToken = $tokenManager ? $tokenManager->getToken(self::FORM_TOKEN_ID)->getValue() : Tools::getAdminTokenLite('AdminModules');

        $message = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($_POST['pcm_action'] ?? null)) {
            $submittedToken = $_POST['pcm_csrf'] ?? null;
            $valid = is_string($submittedToken) && $submittedToken !== '' && ($tokenManager
                ? $tokenManager->isTokenValid(new CsrfToken(self::FORM_TOKEN_ID, $submittedToken))
                : hash_equals($formToken, $submittedToken));
            if (!$valid) {
                $message = $this->displayError($this->l('The form session has expired. Submit the form again.'));
            } else {
                $message = $this->handleForm($_POST['pcm_action']);
            }
        }

        $stored = $this->settings();
        $csrf = Tools::safeOutput($formToken);
        $html = '<div class="panel"><h3>'.$this->l('Central Manager').'</h3>'
            .'<form method="post" class="form">'
            .'<input type="hidden" name="pcm_csrf" value="'.$csrf.'">';
        if (empty($stored['paired'])) {
            $endpoint = Tools::safeOutput($stored['endpoint'] ?? '');
            $id = Tools::safeOutput($stored['id'] ?? '');
            $html .= '<div class="row"><div class="col-12 col-lg-8">'
                .'<div class="form-group"><label for="pcm_endpoint">'.$this->l('Central panel HTTPS URL').'</label>'
                .'<input class="form-control" id="pcm_endpoint" name="pcm_endpoint" type="url" value="'.$endpoint.'" required></div>'
                .'<div class="form-group"><label for="pcm_id">'.$this->l('Connection ID').'</label>'
                .'<input class="form-control" id="pcm_id" name="pcm_id" value="'.$id.'" maxlength="32" autocomplete="off" spellcheck="false" required></div>'
                .'<div class="form-group"><label for="pcm_code">'.$this->l('Pairing code').'</label>'
                .'<input class="form-control" id="pcm_code" name="pcm_code" type="password" maxlength="64" autocomplete="off" required></div>'
                .'</div></div>'
                .'<button type="submit" class="btn btn-primary" name="pcm_action" value="pair">'.$this->l('Pair').'</button>';
        } else {
            $html .= '<p>'.$this->l('Paired to').' '.Tools::safeOutput($stored['endpoint']).'</p>'
                .'<button type="submit" class="btn btn-primary" name="pcm_action" value="poll">'.$this->l('Send inventory now').'</button>';
        }
        if ($stored) {
            $html .= ' <button type="submit" class="btn btn-default" name="pcm_action" value="forget" formnovalidate>'.$this->l('Forget local credential').'</button>';
        }

        return $message.$html.'</form></div>';
    }

    private function handleForm(string $action)
    {
        try {
            $this->withLock(function () use ($action) {
                switch ($action) {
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
            return $this->displayConfirmation($this->l('Connector settings updated.'));
        } catch (Exception $e) {
            return $this->displayError(Tools::safeOutput($e->getMessage()));
        }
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
        $inventory = InventoryAdapter::forVersion(_PS_VERSION_);
        $modules = $inventory->read();
        $theme = $inventory->activeTheme();
        $settings['sequence']++;
        $this->save($settings);
        $token = (new Credentials(_COOKIE_KEY_))->open($settings['credential'], $scope);
        (new Transport())->post(Transport::connectorUrl($endpoint, $settings['id'], 'poll'), $token, [
            'sequence' => $settings['sequence'],
            'prestashop' => _PS_VERSION_,
            'php' => PHP_VERSION,
            'health' => (bool) Configuration::get('PS_SHOP_ENABLE') ? 'healthy' : 'degraded',
            'modules' => $modules,
            'theme' => $theme,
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
