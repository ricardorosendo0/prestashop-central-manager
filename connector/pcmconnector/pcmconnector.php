<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__.'/src/Credentials.php';
require_once __DIR__.'/src/Inventory.php';
require_once __DIR__.'/src/Transport.php';
require_once __DIR__.'/src/ModulePilot.php';

use PcmConnector\Credentials;
use PcmConnector\InventoryAdapter;
use PcmConnector\ModulePilot;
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
        $this->version = '0.2.9';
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
                .'<button type="submit" class="btn btn-primary" name="pcm_action" value="poll">'.$this->l('Send inventory now').'</button>'
                .' <button type="submit" class="btn btn-default" name="pcm_action" value="scan_updates">'.$this->l('Check module updates and send inventory').'</button>';
        }
        if ($stored) {
            $html .= ' <button type="submit" class="btn btn-default" name="pcm_action" value="forget" formnovalidate>'.$this->l('Forget local credential').'</button>';
        }

        $html .= '</form>';
        if (!empty($stored['paired']) && $this->pilotAvailable()) {
            $html .= '<hr><h4>'.$this->l('Apply approved module ZIP').'</h4>'
                .'<form id="pcm-pilot-form" method="post" enctype="multipart/form-data">'
                .'<input type="hidden" name="pcm_csrf" value="'.$csrf.'">'
                .'<div class="form-group"><label for="pcm_plan">'.$this->l('Central plan ID').'</label>'
                .'<input class="form-control" type="number" min="1" id="pcm_plan" name="pcm_plan" required></div>'
                .'<div class="form-group"><label for="pcm_zip">'.$this->l('Approved module ZIP').'</label>'
                .'<input class="form-control" type="file" id="pcm_zip" name="pcm_zip" accept=".zip" required></div>'
                .'<label><input type="checkbox" name="pcm_backup" value="1" required> '.$this->l('This is a test shop and I have a current backup.').'</label> '
                .'<button type="submit" class="btn btn-primary" name="pcm_action" value="apply_zip">'.$this->l('Apply module update').'</button> '
                .'<button type="button" id="pcm-wait-panel" class="btn btn-default" hidden>'.$this->l('Wait for the central panel').'</button>'
                .'<p id="pcm-pilot-status" role="status"></p></form>'
                .'<script defer src="'.Tools::safeOutput(__PS_BASE_URI__.'modules/pcmconnector/views/central-pilot.js').'"></script>';
        }

        return $message.$html.'</div>';
    }

    private function handleForm(string $action)
    {
        try {
            if (in_array($action, ['prepare_zip', 'dispatch_status'], true)) {
                $state = 'waiting';
                $this->withLock(function () use ($action, &$state) {
                    if ($action === 'prepare_zip') {
                        $this->applyPilot(true);
                        return;
                    }
                    $settings = $this->settings();
                    if (!$this->pilotAvailable() || empty($settings['paired'])) {
                        throw new RuntimeException('An active administrator session in maintenance mode is required.');
                    }
                    [$id, $attempt] = $this->panelAttempt();
                    $data = $this->pilotRequest($settings, $id, 'dispatch-status', ['attempt' => $attempt], 'checked');
                    $state = ($data['dispatched'] ?? null) === true ? 'execute' : 'waiting';
                });
                return '<span hidden data-pcm-gate="'.$state.'"></span>';
            }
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
                    case 'scan_updates':
                        $this->pollLocked(true);
                        break;
                    case 'apply_zip':
                        $this->applyPilot();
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

    private function pollLocked(bool $scan = false)
    {
        $settings = $this->settings();
        if (empty($settings['paired'])) {
            throw new RuntimeException('Pair the shop before sending a report.');
        }
        $this->sendPilotReceipt($settings);
        $endpoint = Transport::endpoint($settings['endpoint']);
        $scope = $endpoint.'/api/connector/'.$settings['id'];
        $inventory = InventoryAdapter::forVersion(_PS_VERSION_);
        $modules = $inventory->read();
        $theme = $inventory->activeTheme();
        if ($scan) {
            $settings['moduleScan'] = ['at' => time(), 'versions' => $inventory->suggestedUpdates($modules)];
        }
        $snapshot = $settings['moduleScan'] ?? null;
        if ($snapshot && $snapshot['at'] >= time() - 86400) {
            foreach ($modules as &$module) {
                $candidate = $snapshot['versions'][$module['name']] ?? null;
                if ($candidate && $candidate['installed'] === $module['version']) {
                    $module['availableVersion'] = $candidate['available'];
                }
            }
            unset($module);
        } else {
            $snapshot = null;
            unset($settings['moduleScan']);
        }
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
            'moduleScanAt' => $snapshot['at'] ?? null,
        ], 'accepted');
    }

    private function pilotAvailable(): bool
    {
        return in_array(_PS_VERSION_, ['1.7.8.11', '8.2.6', '9.2.1', '9.2.2'], true) && class_exists('ZipArchive') && function_exists('simplexml_load_string')
            && (!in_array(_PS_VERSION_, ['1.7.8.11', '8.2.6'], true) || DIRECTORY_SEPARATOR === '/')
            && (string) Configuration::get('PS_SHOP_ENABLE') === '0'
            && $this->context->employee && $this->context->employee->isSuperAdmin();
    }

    private function applyPilot(bool $prepare = false): void
    {
        $settings = $this->settings();
        if (!$this->pilotAvailable() || empty($settings['paired']) || ($_POST['pcm_backup'] ?? null) !== '1') {
            throw new RuntimeException('Use a supported, paired PrestaShop test shop in maintenance mode and confirm the backup.');
        }
        $this->sendPilotReceipt($settings);
        $id = filter_var($_POST['pcm_plan'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $file = $_FILES['pcm_zip'] ?? [];
        $path = $file['tmp_name'] ?? null;
        if (!$id || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new RuntimeException('Enter the approved plan ID and upload the module ZIP.');
        }
        $package = ModulePilot::inspect($path);
        $installed = ModulePilot::installedVersion($package['name']);
        if ($installed === null || !version_compare($package['version'], $installed, '>')) {
            throw new RuntimeException('The package must update an installed module to a newer version.');
        }
        $attempt = isset($_POST['pcm_attempt']) || $prepare ? $this->panelAttempt()[1] : bin2hex(random_bytes(16));
        $request = $package + ['attempt' => $attempt, 'installed' => $installed];
        if ($prepare) {
            $this->pilotRequest($settings, $id, 'prepare', $request, 'prepared');

            return;
        }
        $this->executePreparedModule($settings, $id, $path, $request);
    }

    private function requireModuleWorker(): void
    {
        if (PHP_SAPI !== 'cli' || !in_array(_PS_VERSION_, ['1.7.8.11', '8.2.6', '9.2.2'], true)
            || DIRECTORY_SEPARATOR !== '/'
            || (string) Configuration::get('PS_SHOP_ENABLE') !== '0'
            || !class_exists('ZipArchive') || !function_exists('simplexml_load_string')
        ) {
            throw new RuntimeException('The worker requires a supported PrestaShop test shop in maintenance mode.');
        }
    }

    public function moduleWorkerQueue(int $after): array
    {
        $this->requireModuleWorker();
        $plans = [];
        $this->withLock(function () use ($after, &$plans) {
            if ($after === 0) {
                $this->pollLocked();
            }
            $settings = $this->settings();
            $endpoint = Transport::endpoint($settings['endpoint']);
            $scope = $endpoint.'/api/connector/'.$settings['id'];
            $token = (new Credentials(_COOKIE_KEY_))->open($settings['credential'], $scope);
            $response = (new Transport())->post(
                Transport::connectorUrl($endpoint, $settings['id'], 'updates/queue'), $token, ['after' => $after], 'listed'
            );
            $plans = $response['plans'] ?? null;
            if (!is_array($plans) || count($plans) > 20) {
                throw new RuntimeException('The panel returned an invalid module queue.');
            }
            foreach ($plans as $plan) {
                if (!is_int($plan['id'] ?? null) || $plan['id'] <= $after
                    || !is_string($plan['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $plan['sha256'])
                ) {
                    throw new RuntimeException('The panel returned an invalid module queue.');
                }
                $after = $plan['id'];
            }
        });

        return $plans;
    }

    public function runModuleWorker(int $id, string $path): string
    {
        $this->requireModuleWorker();
        $result = '';
        $this->withLock(function () use ($id, $path, &$result) {
            $settings = $this->settings();
            if (empty($settings['paired'])) {
                throw new RuntimeException('Pair the test shop before using the worker.');
            }
            $this->sendPilotReceipt($settings);
            $package = ModulePilot::inspect($path);
            $installed = ModulePilot::installedVersion($package['name']);
            if ($installed === $package['version']) {
                $this->pollLocked();
                $result = 'The target version is already installed. Inventory sent.';

                return;
            }
            if ($installed === null || !version_compare($package['version'], $installed, '>')) {
                throw new RuntimeException('The package must update an installed module to a newer version.');
            }

            // Bind the central dispatch to the same local package on each run.
            $scope = ['module-worker', $settings['endpoint'], $settings['id'], $id, $package['sha256']];
            $attempt = substr(hash_hmac('sha256', json_encode($scope), _COOKIE_KEY_), 0, 32);
            $request = $package + ['attempt' => $attempt, 'installed' => $installed];
            $this->pollLocked();
            $settings = $this->settings();
            $this->pilotRequest($settings, $id, 'prepare', $request, 'prepared');
            $status = $this->pilotRequest($settings, $id, 'dispatch-status', ['attempt' => $attempt], 'checked');
            if (($status['dispatched'] ?? false) !== true) {
                $result = 'ZIP prepared. Waiting for the central panel.';

                return;
            }
            $this->executePreparedModule($settings, $id, $path, $request);
            $result = 'Module updated and verified.';
        });

        return $result;
    }

    private function executePreparedModule(array $settings, int $id, string $path, array $request): void
    {
        $this->pilotRequest($settings, $id, 'claim', $request, 'claimed');
        try {
            $applied = ModulePilot::apply($request['name'], $path, $request['version']);
        } catch (Throwable $error) {
            error_log('PCM module pilot: '.get_class($error));
            $applied = false;
        }
        $version = ModulePilot::installedVersion($request['name']);
        $settings['pilotReceipt'] = ['id' => $id, 'attempt' => $request['attempt'], 'version' => $version, 'applied' => $applied];
        $this->save($settings);
        $this->sendPilotReceipt($settings);
        if (!$applied || $version !== $request['version']) {
            throw new RuntimeException('Review the module in PrestaShop and restore the backup if needed.');
        }
        $this->pollLocked();
    }

    private function sendPilotReceipt(array &$settings): void
    {
        $receipt = $settings['pilotReceipt'] ?? null;
        if ($receipt !== null) {
            $id = $receipt['id'];
            unset($receipt['id']);
            $this->pilotRequest($settings, $id, 'finish', $receipt, 'recorded');
            unset($settings['pilotReceipt']);
            $this->save($settings);
        }
    }

    private function panelAttempt(): array
    {
        $id = filter_var($_POST['pcm_plan'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $attempt = $_POST['pcm_attempt'] ?? null;
        if (!$id || !is_string($attempt) || !preg_match('/\A[a-f0-9]{32}\z/', $attempt)) {
            throw new RuntimeException('The execution reservation is invalid.');
        }

        return [$id, $attempt];
    }

    private function pilotRequest(array $settings, int $id, string $operation, array $payload, string $expected): array
    {
        $endpoint = Transport::endpoint($settings['endpoint']);
        $scope = $endpoint.'/api/connector/'.$settings['id'];
        $token = (new Credentials(_COOKIE_KEY_))->open($settings['credential'], $scope);
        $url = Transport::connectorUrl($endpoint, $settings['id'], 'updates/'.$id.'/'.$operation);
        return (new Transport())->post($url, $token, $payload, $expected);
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
