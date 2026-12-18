<?php

use App\Installation\DatabaseSetup;
use App\Installation\HostingRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

ini_set('display_errors', '0');

if (PHP_VERSION_ID < 80400 || !extension_loaded('pdo_mysql')) {
    http_response_code(503);
    exit('El panel requiere PHP 8.4 con PDO MySQL.');
}
if (empty($_SERVER['HTTPS']) || strtolower((string) $_SERVER['HTTPS']) === 'off') {
    http_response_code(403);
    exit('Abre la dirección HTTPS del panel.');
}

try {
    require __DIR__.'/hosting-directory.php';
    $directory = HostingDirectory::locate(__DIR__, (string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $build = require __DIR__.'/app-build.php';
    $project = $directory->prepareApplication(__DIR__.'/app-package.php', $build);
    require $project.'/vendor/autoload.php';
    require $project.'/hosting/SetupFiles.php';
    require $project.'/hosting/WebSetup.php';

    $request = HostingRequest::adapt(Request::createFromGlobals());
    if (!$request->headers->has('Authorization') && function_exists('getallheaders')) {
        $headers = array_change_key_case(getallheaders() ?: [], CASE_LOWER);
        if (isset($headers['authorization'])) {
            $request->headers->set('Authorization', $headers['authorization']);
        }
    }
    $files = new SetupFiles($directory->setupPath());

    if (!$files->isInstalled()) {
        (new WebSetup($files))->handle($request)->send();

        return;
    }

    $kernel = WebSetup::boot($files->configuration());
    if (!$files->isSchemaReady($build)) {
        $lock = $files->lock();
        if ($lock === null) {
            (new Response('El panel está aplicando una actualización. Vuelve a intentarlo en unos segundos.', 503, ['Retry-After' => '5', 'Cache-Control' => 'no-store']))->send();

            return;
        }
        try {
            if (!$files->isSchemaReady($build)) {
                $kernel->getContainer()->get(DatabaseSetup::class)->upgrade();
                $files->markSchemaReady($build);
            }
        } catch (Throwable $error) {
            error_log('PCM schema upgrade: '.$error::class);
            (new Response('No se pudo actualizar la base de datos del panel. Revisa los permisos de la cuenta de base de datos y el registro de errores del alojamiento.', 503, ['Cache-Control' => 'no-store']))->send();

            return;
        } finally {
            fclose($lock);
        }
    }
    ini_set('session.name', 'PCM'.substr(hash('sha256', $request->getBasePath()), 0, 12));
    ini_set('session.cookie_path', $request->getBasePath().'/');
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
} catch (\InvalidArgumentException $error) {
    http_response_code(400);
    exit('Ruta inválida.');
} catch (Throwable $error) {
    error_log('PCM hosting: '.$error::class);
    http_response_code(503);
    exit('El panel necesita acceso de escritura a un directorio privado fuera de la carpeta pública. Consulta la guía del alojamiento.');
}
