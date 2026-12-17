<?php

use App\Installation\DatabaseSetup;
use App\Kernel;
use App\Service\Input;
use Doctrine\DBAL\Exception as DbalException;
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

        $lock = $this->files->lock();
        if ($lock === null) {
            return $this->page('Hay otra instalación en curso. Vuelve a intentarlo en unos segundos.', 409);
        }

        try {
            if ($this->files->isInstalled()) {
                return $this->redirect($request);
            }
            $key = $this->files->key();
            if ($request->isMethod('GET')) {
                return $this->page('');
            }
            if (!$request->isMethod('POST')) {
                return new Response('', 405, ['Allow' => 'GET, POST']);
            }
            $data = $request->request->all();
            if (!is_string($data['key'] ?? null) || !hash_equals($key, trim($data['key']))) {
                return $this->page('La clave de instalación no es válida.', 403);
            }

            return $this->install($request, $data);
        } finally {
            fclose($lock);
        }
    }

    private function install(Request $request, #[SensitiveParameter] array $data): Response
    {
        try {
            $name = Input::text($data, 'name', 120);
            $email = Input::email($data);
            $password = Input::password($data);
            $dsn = $this->databaseUrl($data);
            $pending = $this->files->pending();
            if ($pending !== null && $pending['dsn'] !== $dsn) {
                return $this->page('Hay una instalación pendiente. Vuelve a introducir los mismos datos de conexión.', 409);
            }
            $config = $pending ?? ['dsn' => $dsn, 'secret' => bin2hex(random_bytes(32))];
            $kernel = self::boot($config);
            try {
                $kernel->getContainer()->get(DatabaseSetup::class)->install(
                    $name, $email, $password, $pending !== null,
                    fn () => $this->files->prepare($config),
                    $this->files->activate(...),
                );
            } finally {
                $kernel->shutdown();
            }

            return $this->redirect($request);
        } catch (BadRequestHttpException|DomainException $error) {
            return $this->page($error->getMessage(), 422);
        } catch (DbalException $error) {
            error_log('PCM database setup: '.$error::class);

            return $this->page('Comprueba la conexión y los permisos de la base de datos. Si la instalación se interrumpió al crear las tablas, consulta la guía de recuperación.', 422);
        } catch (Throwable $error) {
            error_log('PCM setup: '.$error::class);

            return $this->page('La instalación se interrumpió. Comprueba los permisos del alojamiento y vuelve a intentarlo con los mismos datos.', 500);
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
        return new RedirectResponse($request->getBasePath().'/index.php', 303, ['Cache-Control' => 'no-store']);
    }

    private function page(string $error, int $status = 200): Response
    {
        $keyPath = $this->files->keyPath();
        $keyFile = basename(dirname($keyPath, 2)).'/hosting/setup-key.php';
        ob_start();
        require __DIR__.'/setup-form.php';

        return new Response(ob_get_clean(), $status, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }
}
