<?php

use App\Installation\DatabaseSetup;
use App\Kernel;
use App\Service\Input;
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class WebSetup
{
    public function __construct(private SetupFiles $files)
    {
    }

    public static function boot(#[SensitiveParameter] array $configuration): Kernel
    {
        foreach ([
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'APP_SECRET' => $configuration['secret'],
            'DATABASE_URL' => $configuration['dsn'],
            'TRUSTED_PROXIES' => '',
        ] as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        $kernel = new Kernel('prod', false);
        $kernel->boot();

        return $kernel;
    }

    public function handle(Request $request): Response
    {
        if ($request->getPathInfo() !== '/') {
            return new Response('', 404);
        }
        if (!$request->isSecure()) {
            return new Response('Abre la dirección HTTPS del panel para instalarlo.', 403);
        }
        // Apache can preserve the authenticated directory user under REDIRECT_REMOTE_USER after an internal redirect.
        $hostingUser = $request->server->getString('REMOTE_USER');
        if ($hostingUser === '') {
            $hostingUser = $request->server->getString('REDIRECT_REMOTE_USER');
        }
        if ($hostingUser === '') {
            return new Response(
                'Protege esta carpeta desde cPanel → Privacidad del directorio y después abre el instalador con el usuario que creaste allí.',
                403,
                ['Cache-Control' => 'no-store'],
            );
        }

        $lock = $this->files->lock();
        if ($lock === null) {
            return new Response('Hay otra instalación en curso. Vuelve a intentarlo en unos segundos.', 409, ['Cache-Control' => 'no-store']);
        }

        try {
            if ($this->files->isInstalled()) {
                return $this->redirect($request);
            }
            if ($request->isMethod('GET')) {
                return $this->page($request, $hostingUser);
            }
            if (!$request->isMethod('POST')) {
                return new Response('', 405, ['Allow' => 'GET, POST']);
            }
            $data = $request->request->all();
            $token = $data['_csrf'] ?? null;
            if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)
                || !hash_equals($this->signToken($hostingUser, $token), $request->cookies->getString($this->cookieName($request)))
            ) {
                return $this->page($request, $hostingUser, 'El formulario ha caducado. Vuelve a completar los datos.', 403);
            }

            return $this->install($request, $hostingUser, $data);
        } finally {
            fclose($lock);
        }
    }

    private function install(Request $request, string $hostingUser, #[SensitiveParameter] array $data): Response
    {
        try {
            $name = Input::text($data, 'name', 120);
            $email = Input::email($data);
            $password = Input::password($data);
            $dsn = $this->databaseUrl($data);
            $pending = $this->files->pending();
            $resuming = $pending !== null && $pending['dsn'] === $dsn;
            $config = $resuming ? $pending : ['dsn' => $dsn, 'secret' => bin2hex(random_bytes(32))];
            $kernel = self::boot($config);
            try {
                $kernel->getContainer()->get(DatabaseSetup::class)->install(
                    $name, $email, $password, $resuming,
                    fn () => $this->files->prepare($config),
                    $this->files->activate(...),
                );
            } finally {
                $kernel->shutdown();
            }

            return $this->redirect($request);
        } catch (BadRequestHttpException|DomainException $error) {
            return $this->page($request, $hostingUser, $error->getMessage(), 422);
        } catch (DbalException $error) {
            error_log('PCM database setup: '.$error::class);

            return $this->page($request, $hostingUser, 'Comprueba la conexión y los permisos de la base de datos. Si la instalación se interrumpió al crear las tablas, consulta la guía de recuperación.', 422);
        } catch (Throwable $error) {
            error_log('PCM setup: '.$error::class);

            return $this->page($request, $hostingUser, 'La instalación se interrumpió. Comprueba los permisos del alojamiento y vuelve a intentarlo con los mismos datos.', 500);
        }
    }

    private function databaseUrl(#[SensitiveParameter] array $data): string
    {
        $host = Input::text($data, 'host', 253);
        $name = Input::text($data, 'database', 64);
        $user = Input::text($data, 'db_user', 128);
        $password = $data['db_password'] ?? null;
        $port = filter_var($data['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (!preg_match('/\A[a-z0-9][a-z0-9.-]*\z/i', $host) || !preg_match('/\A[a-z0-9_$-]+\z/i', $name)
            || $port === false || !is_string($password) || strlen($password) > 1024
        ) {
            throw new BadRequestHttpException('Revisa el servidor, el puerto y el nombre de la base de datos.');
        }

        return sprintf('mysql://%s:%s@%s:%d/%s?charset=utf8mb4',
            rawurlencode($user), rawurlencode($password), $host, $port, rawurlencode($name));
    }

    private function redirect(Request $request): RedirectResponse
    {
        $response = new RedirectResponse($request->getBasePath().'/index.php', 303, ['Cache-Control' => 'no-store']);
        $response->headers->clearCookie($this->cookieName($request), '/', secure: true, sameSite: Cookie::SAMESITE_STRICT);

        return $response;
    }

    private function cookieName(Request $request): string
    {
        return '__Host-pcm-setup-'.substr(hash('sha256', $request->getBasePath()), 0, 12);
    }

    private function signToken(string $hostingUser, string $token): string
    {
        return hash_hmac('sha256', $token."\0".$hostingUser, $this->files->csrfSecret());
    }

    private function page(Request $request, string $hostingUser, string $error = '', int $status = 200): Response
    {
        $token = bin2hex(random_bytes(32));
        ob_start();
        require __DIR__.'/setup-form.php';

        $response = new Response(ob_get_clean(), $status, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
        $response->headers->setCookie(Cookie::create(
            $this->cookieName($request),
            $this->signToken($hostingUser, $token),
            secure: true,
            sameSite: Cookie::SAMESITE_STRICT,
        ));

        return $response;
    }
}
