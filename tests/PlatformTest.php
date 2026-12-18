<?php

namespace App\Tests;

use App\Entity\Tenant;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PlatformTest extends WebTestCase
{
    private const PASSWORD = 'sufficient test phrase';

    public function testAuthenticationAndScope(): void
    {
        $browser = self::createClient();
        $admin = $this->createAdmin();
        $outsider = $this->createAdmin();

        $this->request($browser, 'GET', '/api/dashboard', 401);
        $this->request($browser, 'POST', '/api/login', 401, form: ['email' => $admin, 'password' => self::PASSWORD]);
        $csrf = $this->signIn($browser, $admin);
        $this->request($browser, 'POST', '/api/clients', 403, ['name' => 'Missing token']);
        $this->request($browser, 'POST', '/api/clients', 400, ['name' => '  '], $csrf);
        $browser->request('POST', '/api/clients', server: ['HTTP_X_CSRF_TOKEN' => $csrf], content: '{');
        self::assertResponseStatusCodeSame(400);
        $browser->request('POST', '/api/clients', server: ['HTTP_X_CSRF_TOKEN' => $csrf], content: str_repeat(' ', 8193));
        self::assertResponseStatusCodeSame(413);

        $first = $this->request($browser, 'POST', '/api/clients', 201, ['name' => 'First client'], $csrf)['id'];
        $second = $this->request($browser, 'POST', '/api/clients', 201, ['name' => 'Second client'], $csrf)['id'];
        $shop = $this->request($browser, 'POST', '/api/shops', 201, [
            'clientId' => $first, 'name' => 'Shop one', 'url' => 'https://shop.example',
        ], $csrf)['id'];
        $this->request($browser, 'POST', '/api/shops', 201, [
            'clientId' => $second, 'name' => 'Shop two', 'url' => 'https://other.example',
        ], $csrf);
        $this->request($browser, 'PUT', '/api/shops/'.$shop, 400, [
            'clientId' => $second, 'name' => 'Moved', 'url' => 'https://shop.example',
        ], $csrf);
        $this->request($browser, 'PUT', '/api/clients/'.$first, 200, ['name' => 'First updated'], $csrf);
        $this->request($browser, 'PUT', '/api/shops/'.$shop, 200, ['name' => 'Shop updated', 'url' => 'https://shop.example'], $csrf);

        $email = bin2hex(random_bytes(6)).'@example.test';
        $user = $this->request($browser, 'POST', '/api/users', 201, [
            'clientId' => $first, 'email' => $email, 'password' => self::PASSWORD,
        ], $csrf)['id'];
        $this->request($browser, 'DELETE', '/api/clients/'.$first, 409, csrf: $csrf);

        $browser->restart();
        $customerCsrf = $this->signIn($browser, $email);
        $data = $this->request($browser, 'GET', '/api/dashboard', 200);
        self::assertSame([$first], array_column($data['clients'], 'id'));
        self::assertSame([$shop], array_column($data['shops'], 'id'));
        self::assertSame([$first], array_values(array_unique(array_column($data['activity'], 'clientId'))));
        $this->request($browser, 'GET', '/api/users', 403);
        $this->request($browser, 'DELETE', '/api/shops/'.$shop, 403, csrf: $customerCsrf);

        $browser->restart();
        $foreignCsrf = $this->signIn($browser, $outsider);
        self::assertSame([], $this->request($browser, 'GET', '/api/dashboard', 200)['shops']);
        $this->request($browser, 'DELETE', '/api/clients/'.$first, 404, csrf: $foreignCsrf);
        $this->request($browser, 'POST', '/api/shops/'.$shop.'/connection', 404, csrf: $foreignCsrf);
        $this->request($browser, 'DELETE', '/api/users/'.$user, 404, csrf: $foreignCsrf);

        $browser->restart();
        $csrf = $this->signIn($browser, $admin);
        $this->request($browser, 'PUT', '/api/users/'.$user, 200, ['password' => 'changed test phrase'], $csrf);
        $this->request($browser, 'DELETE', '/api/users/'.$user, 204, csrf: $csrf);
        $this->request($browser, 'DELETE', '/api/shops/'.$shop, 204, csrf: $csrf);
        $this->request($browser, 'DELETE', '/api/clients/'.$first, 204, csrf: $csrf);

        $session = $this->request($browser, 'GET', '/api/session', 200);
        self::assertNotNull($session['user']);
        $this->request($browser, 'POST', '/api/logout', 302, form: ['_csrf_token' => $session['logoutCsrf']]);
        $this->request($browser, 'GET', '/api/dashboard', 401);
    }

    public function testConnectorPairReportRetryAndRevoke(): void
    {
        $browser = self::createClient();
        $csrf = $this->signIn($browser, $this->createAdmin());
        $client = $this->request($browser, 'POST', '/api/clients', 201, ['name' => 'Pilot fixture'], $csrf)['id'];
        $shop = $this->request($browser, 'POST', '/api/shops', 201, [
            'clientId' => $client, 'name' => 'Pilot fixture', 'url' => 'https://shop.example',
        ], $csrf)['id'];
        $old = $this->request($browser, 'POST', '/api/shops/'.$shop.'/connection', 201, csrf: $csrf);
        $new = $this->request($browser, 'POST', '/api/shops/'.$shop.'/connection', 201, csrf: $csrf);
        self::assertSame($old['id'], $new['id']);
        $path = '/api/connector/'.$new['id'];
        $token = bin2hex(random_bytes(32));
        $wrong = bin2hex(random_bytes(32));
        $this->request($browser, 'POST', $path.'/pair', 401, ['code' => $old['code']], token: $token);
        $this->request($browser, 'POST', $path.'/pair', 200, ['code' => $new['code']], token: $token);
        $this->request($browser, 'POST', $path.'/pair', 200, ['code' => $new['code']], token: $token);
        $this->request($browser, 'POST', $path.'/pair', 401, ['code' => $new['code']], token: $wrong);
        $this->request($browser, 'POST', '/api/shops/'.$shop.'/connection', 409, csrf: $csrf);

        $report = [
            'sequence' => 7, 'prestashop' => '8.2.6', 'php' => '8.1.32', 'health' => 'healthy',
            'modules' => [['name' => 'catalog', 'version' => '1.2.3', 'enabled' => true]],
        ];
        $this->request($browser, 'POST', $path.'/poll', 401, $report);
        $this->request($browser, 'POST', $path.'/poll', 401, $report, token: $wrong);
        self::assertSame([], $this->request($browser, 'POST', $path.'/poll', 200, $report, token: $token)['jobs']);
        $report['health'] = 'degraded';
        $this->request($browser, 'POST', $path.'/poll', 200, $report, token: $token);
        $report['sequence'] = 6;
        $this->request($browser, 'POST', $path.'/poll', 200, $report, token: $token);

        $view = $this->request($browser, 'GET', '/api/dashboard', 200);
        self::assertSame('online', $view['shops'][0]['connection']['status']);
        self::assertSame('catalog', $view['shops'][0]['connection']['inventory']['modules'][0]['name']);
        self::assertArrayNotHasKey('theme', $view['shops'][0]['connection']['inventory']);
        self::assertSame(1, count(array_keys(array_column($view['activity'], 'action'), 'connection.inventory_received', true)));
        $this->request($browser, 'POST', $path.'/pair', 401, ['code' => $new['code']], token: $token);
        $report['sequence'] = 8;
        $this->request($browser, 'POST', $path.'/poll', 400, $report + ['theme' => 'classic'], token: $token);
        $report['theme'] = ['name' => 'classic', 'version' => '3.1.0'];
        $report['modules'][0]['availableVersion'] = '1.3.0';
        $this->request($browser, 'POST', $path.'/poll', 400, $report, token: $token);
        $report['moduleScanAt'] = time();
        $this->request($browser, 'POST', $path.'/poll', 200, $report, token: $token);
        $connection = $this->request($browser, 'GET', '/api/dashboard', 200)['shops'][0]['connection'];
        self::assertSame('degraded', $connection['status']);
        self::assertSame($report['theme'], $connection['inventory']['theme']);
        self::assertSame($report['moduleScanAt'], $connection['inventory']['moduleScanAt']);
        self::assertSame('1.3.0', $connection['inventory']['modules'][0]['availableVersion']);
        $report['sequence'] = 9;
        $report['moduleScanAt'] -= 86401;
        $this->request($browser, 'POST', $path.'/poll', 200, $report, token: $token);
        $expired = $this->request($browser, 'GET', '/api/dashboard', 200)['shops'][0]['connection']['inventory'];
        self::assertArrayNotHasKey('moduleScanAt', $expired);
        self::assertArrayNotHasKey('availableVersion', $expired['modules'][0]);

        $this->request($browser, 'DELETE', '/api/shops/'.$shop.'/connection', 204, csrf: $csrf);
        $this->request($browser, 'DELETE', '/api/shops/'.$shop.'/connection', 204, csrf: $csrf);
        $this->request($browser, 'POST', $path.'/poll', 401, $report, token: $token);
        $view = $this->request($browser, 'GET', '/api/dashboard', 200);
        self::assertSame('revoked', $view['shops'][0]['connection']['status']);
        self::assertNull($view['shops'][0]['connection']['inventory']);
        self::assertSame(1, count(array_keys(array_column($view['activity'], 'action'), 'connection.revoked', true)));
    }

    public function testUpdatesRequireAnAuthorizedShopAndVerifyTheReportedTargetVersion(): void
    {
        $browser = self::createClient();
        $owner = $this->createAdmin();
        $csrf = $this->signIn($browser, $owner);
        $client = $this->request($browser, 'POST', '/api/clients', 201, ['name' => 'Update fixture'], $csrf)['id'];
        $shop = $this->request($browser, 'POST', '/api/shops', 201, [
            'clientId' => $client, 'name' => 'Update fixture', 'url' => 'https://shop.example',
        ], $csrf)['id'];
        $path = "/api/shops/$shop/updates";
        $incoming = ['kind' => 'module', 'component' => 'catalog', 'source' => 'catalog', 'targetVersion' => '1.3.0'];
        $this->request($browser, 'POST', $path, 403, $incoming);
        $this->request($browser, 'POST', $path, 409, $incoming, $csrf);

        $pair = $this->request($browser, 'POST', "/api/shops/$shop/connection", 201, csrf: $csrf);
        $poll = '/api/connector/'.$pair['id'];
        $token = bin2hex(random_bytes(32));
        $this->request($browser, 'POST', $poll.'/pair', 200, ['code' => $pair['code']], token: $token);
        $report = [
            'sequence' => 1, 'prestashop' => '1.7.8.11', 'php' => '7.4.33', 'health' => 'healthy',
            'modules' => [['name' => 'catalog', 'version' => '1.2.3', 'enabled' => true]],
            'theme' => ['name' => 'classic', 'version' => '3.1.0'],
        ];
        $this->request($browser, 'POST', $poll.'/poll', 200, $report, token: $token);
        $inventoryView = $this->request($browser, 'GET', '/api/dashboard', 200)['shops'][0]['connection'];
        self::assertTrue($inventoryView['moduleZipPilot']);
        $this->request($browser, 'POST', $path, 409, [...$incoming, 'targetVersion' => '1.0.0'], $csrf);
        $module = $this->request($browser, 'POST', $path, 201, $incoming, $csrf);
        self::assertSame('1.2.3', $module['currentVersion']);
        self::assertSame($module['id'], $this->request($browser, 'POST', $path, 201, $incoming, $csrf)['id']);
        $this->request($browser, 'POST', $path, 409, [...$incoming, 'targetVersion' => '1.4.0'], $csrf);
        $theme = $this->request($browser, 'POST', $path, 201, [
            'kind' => 'theme', 'component' => 'classic', 'source' => 'zip', 'targetVersion' => '3.2.0',
        ], $csrf);

        $browser->restart();
        $foreign = $this->signIn($browser, $this->createAdmin());
        $this->request($browser, 'GET', $path, 404);
        $this->request($browser, 'DELETE', $path.'/'.$module['id'], 404, csrf: $foreign);
        $this->request($browser, 'POST', $poll.'/poll', 200, [
            ...$report, 'modules' => [['name' => 'catalog', 'version' => '1.3.0', 'enabled' => true]],
        ], token: $token);
        $this->request($browser, 'POST', $poll.'/poll', 200, [
            ...$report, 'sequence' => 2, 'modules' => [['name' => 'catalog', 'version' => '1.3.0', 'enabled' => true]],
        ], token: $token);
        $this->request($browser, 'POST', $poll.'/poll', 200, [
            ...$report, 'sequence' => 3, 'modules' => [['name' => 'catalog', 'version' => '1.3.0', 'enabled' => true]],
        ], token: $token);

        $browser->restart();
        $csrf = $this->signIn($browser, $owner);
        $history = array_column($this->request($browser, 'GET', $path, 200), 'status', 'id');
        self::assertSame('observed', $history[$module['id']]);
        self::assertSame('planned', $history[$theme['id']]);
        $this->request($browser, 'DELETE', $path.'/'.$module['id'], 409, csrf: $csrf);
        $this->request($browser, 'DELETE', $path.'/'.$theme['id'], 204, csrf: $csrf);
        $this->request($browser, 'DELETE', $path.'/'.$theme['id'], 204, csrf: $csrf);
        $history = array_column($this->request($browser, 'GET', $path, 200), 'status', 'id');
        self::assertSame('cancelled', $history[$theme['id']]);
        $activity = array_column($this->request($browser, 'GET', '/api/dashboard', 200)['activity'], 'action');
        self::assertSame(1, count(array_keys($activity, 'update.observed', true)));
        self::assertSame(1, count(array_keys($activity, 'update.cancelled', true)));
    }

    #[TestWith(['1.7.8.11'])]
    #[TestWith(['8.2.6'])]
    #[TestWith(['9.2.1'])]
    #[TestWith(['9.2.2'])]
    public function testZipPilotBindsApprovalAndResultToTheShopAndOneAttempt(string $version): void
    {
        $browser = self::createClient();
        $csrf = $this->signIn($browser, $this->createAdmin());
        $client = $this->request($browser, 'POST', '/api/clients', 201, ['name' => 'Pilot'], $csrf)['id'];
        $shop = $this->request($browser, 'POST', '/api/shops', 201, [
            'clientId' => $client, 'name' => 'Pilot', 'url' => 'https://pilot.example',
        ], $csrf)['id'];
        $pair = $this->request($browser, 'POST', "/api/shops/$shop/connection", 201, csrf: $csrf);
        $connector = '/api/connector/'.$pair['id'];
        $token = bin2hex(random_bytes(32));
        $this->request($browser, 'POST', $connector.'/pair', 200, ['code' => $pair['code']], token: $token);
        $this->request($browser, 'POST', $connector.'/poll', 200, [
            'sequence' => 1, 'prestashop' => $version, 'php' => '8.5.13', 'health' => 'healthy',
            'modules' => [['name' => 'sample', 'version' => '1.0.0', 'enabled' => true]],
        ], token: $token);
        self::assertTrue($this->request($browser, 'GET', '/api/dashboard', 200)['shops'][0]['connection']['moduleZipPilot']);
        $path = "/api/shops/$shop/updates";
        $plan = $this->request($browser, 'POST', $path, 201, [
            'kind' => 'module', 'component' => 'sample', 'source' => 'zip', 'targetVersion' => '1.1.0',
        ], $csrf);
        $id = $plan['id'];
        $hash = hash('sha256', 'approved archive fixture');
        $attempt = bin2hex(random_bytes(16));
        $claim = ['attempt' => $attempt, 'sha256' => $hash, 'name' => 'sample', 'version' => '1.1.0', 'installed' => '1.0.0'];
        $remote = "$connector/updates/$id";
        $queue = "$connector/updates/queue";
        $checkQueue = $version === '8.2.6';
        if ($checkQueue) {
            self::assertSame([], $this->request($browser, 'POST', $queue, 200, ['after' => 0], token: $token)['plans']);
            $this->request($browser, 'POST', $queue, 401, ['after' => 0], token: bin2hex(random_bytes(32)));
        }
        $this->request($browser, 'POST', "$remote/claim", 409, $claim, token: $token);
        $this->request($browser, 'POST', "$path/$id/approve-zip", 403, ['sha256' => $hash]);
        self::assertSame('queued', $this->request($browser, 'POST', "$path/$id/approve-zip", 200, ['sha256' => $hash], $csrf)['status']);
        $this->request($browser, 'POST', "$path/$id/approve-zip", 200, ['sha256' => $hash], $csrf);
        if ($checkQueue) {
            self::assertSame([['id' => $id, 'sha256' => $hash]], $this->request($browser, 'POST', $queue, 200, ['after' => 0], token: $token)['plans']);
            self::assertSame([], $this->request($browser, 'POST', $queue, 200, ['after' => $id], token: $token)['plans']);
            self::assertSame($hash.'.zip', $this->request($browser, 'GET', $path, 200)[0]['packageFilename']);
            $otherShop = $this->request($browser, 'POST', '/api/shops', 201, [
                'clientId' => $client, 'name' => 'Other pilot', 'url' => 'https://other.example',
            ], $csrf)['id'];
            $otherPair = $this->request($browser, 'POST', "/api/shops/$otherShop/connection", 201, csrf: $csrf);
            $otherToken = bin2hex(random_bytes(32));
            $otherConnector = '/api/connector/'.$otherPair['id'];
            $this->request($browser, 'POST', "$otherConnector/pair", 200, ['code' => $otherPair['code']], token: $otherToken);
            self::assertSame([], $this->request($browser, 'POST', "$otherConnector/updates/queue", 200, ['after' => 0], token: $otherToken)['plans']);
        }
        $this->request($browser, 'POST', "$remote/claim", 401, $claim, token: bin2hex(random_bytes(32)));
        $this->request($browser, 'POST', "$remote/claim", 409, [...$claim, 'sha256' => hash('sha256', 'different')], token: $token);
        $this->request($browser, 'POST', "$remote/claim", 409, [...$claim, 'version' => '1.2.0'], token: $token);
        $this->request($browser, 'POST', "$path/$id/dispatch", 409, [], $csrf);
        $this->request($browser, 'POST', "$remote/prepare", 200, $claim, token: $token);
        $this->request($browser, 'POST', "$remote/prepare", 200, $claim, token: $token);
        self::assertSame('ready', $this->request($browser, 'GET', $path, 200)[0]['status']);
        if ($checkQueue) {
            self::assertSame([], $this->request($browser, 'POST', $queue, 200, ['after' => 0], token: $token)['plans']);
        }
        $this->request($browser, 'POST', "$remote/claim", 409, $claim, token: $token);
        $this->request($browser, 'POST', "$path/$id/dispatch", 403, []);
        self::assertFalse($this->request($browser, 'POST', "$remote/dispatch-status", 200, ['attempt' => $attempt], token: $token)['dispatched']);
        $this->request($browser, 'POST', "$path/$id/dispatch", 204, [], $csrf);
        $this->request($browser, 'POST', "$path/$id/dispatch", 204, [], $csrf);
        self::assertTrue($this->request($browser, 'POST', "$remote/dispatch-status", 200, ['attempt' => $attempt], token: $token)['dispatched']);
        if ($checkQueue) {
            self::assertSame([['id' => $id, 'sha256' => $hash]], $this->request($browser, 'POST', $queue, 200, ['after' => 0], token: $token)['plans']);
        }
        $this->request($browser, 'POST', "$remote/prepare", 200, $claim, token: $token);
        $this->request($browser, 'POST', "$remote/prepare", 409, [...$claim, 'attempt' => str_repeat('a', 32)], token: $token);
        $this->request($browser, 'POST', "$remote/claim", 409, [...$claim, 'attempt' => str_repeat('a', 32)], token: $token);
        $this->request($browser, 'POST', "$remote/claim", 200, $claim, token: $token);
        if ($checkQueue) {
            self::assertSame([], $this->request($browser, 'POST', $queue, 200, ['after' => 0], token: $token)['plans']);
        }
        $this->request($browser, 'POST', "$remote/claim", 200, $claim, token: $token);
        $this->request($browser, 'POST', "$remote/claim", 409, [...$claim, 'attempt' => bin2hex(random_bytes(16))], token: $token);
        $this->request($browser, 'DELETE', "$path/$id", 409, csrf: $csrf);
        $this->request($browser, 'POST', "$path/$id/review", 409, ['reviewed' => true], $csrf);
        $this->request($browser, 'POST', "$remote/prepare", 409, $claim, token: $token);
        $receipt = ['attempt' => $attempt, 'version' => '1.1.0', 'applied' => true];
        $this->request($browser, 'POST', "$remote/finish", 200, $receipt, token: $token);
        $this->request($browser, 'POST', "$remote/finish", 200, $receipt, token: $token);
        self::assertSame('applied', $this->request($browser, 'GET', $path, 200)[0]['status']);
        $activity = array_column($this->request($browser, 'GET', '/api/dashboard', 200)['activity'], 'action');
        foreach (['update.zip_approved', 'update.ready', 'update.dispatched', 'update.started', 'update.applied'] as $action) {
            self::assertSame(1, count(array_keys($activity, $action, true)));
        }

        $this->request($browser, 'POST', $connector.'/poll', 200, [
            'sequence' => 2, 'prestashop' => $version, 'php' => '8.5.13', 'health' => 'degraded',
            'modules' => [['name' => 'sample', 'version' => '1.1.0', 'enabled' => true]],
        ], token: $token);
        // Planning requires a healthy report. Approval and execution remain compatible with maintenance mode.
        $this->request($browser, 'POST', $connector.'/poll', 200, [
            'sequence' => 3, 'prestashop' => $version, 'php' => '8.5.13', 'health' => 'healthy',
            'modules' => [['name' => 'sample', 'version' => '1.1.0', 'enabled' => true]],
        ], token: $token);
        $retry = $this->request($browser, 'POST', $path, 201, [
            'kind' => 'module', 'component' => 'sample', 'source' => 'zip', 'targetVersion' => '1.2.0',
        ], $csrf);
        $retryId = $retry['id'];
        $retryAttempt = bin2hex(random_bytes(16));
        $this->request($browser, 'POST', "$path/$retryId/approve-zip", 200, ['sha256' => $hash], $csrf);
        $this->request($browser, 'POST', "$connector/updates/$retryId/claim", 200, [
            ...$claim, 'attempt' => $retryAttempt, 'installed' => '1.1.0', 'version' => '1.2.0',
        ], token: $token);
        $failed = ['attempt' => $retryAttempt, 'version' => '1.1.0', 'applied' => true];
        $this->request($browser, 'POST', "$connector/updates/$retryId/finish", 200, $failed, token: $token);
        self::assertSame('review', $this->request($browser, 'GET', $path, 200)[0]['status']);
        $this->request($browser, 'POST', "$path/$retryId/review", 204, ['reviewed' => true], $csrf);
        $this->request($browser, 'POST', "$connector/updates/$retryId/finish", 200, $failed, token: $token);
        self::assertSame('reviewed', $this->request($browser, 'GET', $path, 200)[0]['status']);
    }

    private function createAdmin(): string
    {
        $container = self::getContainer();
        $db = $container->get(EntityManagerInterface::class);
        $tenant = new Tenant('Tenant fixture');
        $user = new User($tenant, bin2hex(random_bytes(6)).'@example.test', true);
        $user->password = $container->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD);
        $db->persist($tenant);
        $db->persist($user);
        $db->flush();

        return $user->email;
    }

    private function signIn(KernelBrowser $browser, string $email): string
    {
        $session = $this->request($browser, 'GET', '/api/session', 200);
        $this->request($browser, 'POST', '/api/login', 200, form: [
            'email' => $email, 'password' => self::PASSWORD, '_csrf_token' => $session['csrf'],
        ]);

        return $this->request($browser, 'GET', '/api/session', 200)['csrf'];
    }

    private function request(
        KernelBrowser $browser, string $method, string $url, int $expected, ?array $body = null,
        ?string $csrf = null, ?string $token = null, array $form = [],
    ): array {
        $headers = ['HTTP_ACCEPT' => 'application/json'];
        if ($csrf !== null) {
            $headers['HTTP_X_CSRF_TOKEN'] = $csrf;
        }
        if ($token !== null) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        if ($body === null) {
            $browser->request($method, $url, $form, server: $headers);
        } else {
            $browser->jsonRequest($method, $url, $body, $headers);
        }
        $response = $browser->getResponse();
        self::assertSame($expected, $response->getStatusCode(), $method.' '.$url.' '.substr((string) $response->getContent(), 0, 450));

        return json_decode($response->getContent() ?: '', true) ?? [];
    }
}
