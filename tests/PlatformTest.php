<?php

namespace App\Tests;

use App\Entity\Tenant;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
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
        $this->request($browser, 'POST', $path.'/poll', 200, $report, token: $token);
        $connection = $this->request($browser, 'GET', '/api/dashboard', 200)['shops'][0]['connection'];
        self::assertSame('degraded', $connection['status']);
        self::assertSame($report['theme'], $connection['inventory']['theme']);

        $this->request($browser, 'DELETE', '/api/shops/'.$shop.'/connection', 204, csrf: $csrf);
        $this->request($browser, 'DELETE', '/api/shops/'.$shop.'/connection', 204, csrf: $csrf);
        $this->request($browser, 'POST', $path.'/poll', 401, $report, token: $token);
        $view = $this->request($browser, 'GET', '/api/dashboard', 200);
        self::assertSame('revoked', $view['shops'][0]['connection']['status']);
        self::assertNull($view['shops'][0]['connection']['inventory']);
        self::assertSame(1, count(array_keys(array_column($view['activity'], 'action'), 'connection.revoked', true)));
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
