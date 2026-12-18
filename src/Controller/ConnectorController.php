<?php

namespace App\Controller;

use App\Service\Connections;
use App\Service\Input;
use App\Service\ModulePilots;
use App\Entity\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/connector/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
final class ConnectorController
{
    public function __construct(
        private Connections $connections,
        #[Autowire(service: 'limiter.connector')] private RateLimiterFactoryInterface $limiter,
        #[Autowire('%kernel.environment%')] private string $environment,
    ) {
    }

    #[Route('/pair', methods: ['POST'])]
    public function pair(string $id, Request $request): JsonResponse
    {
        $this->checkTransport($request);
        $data = Input::json($request);
        $code = $data['code'] ?? null;
        if (!is_string($code) || !preg_match('/\A[a-f0-9]{64}\z/', $code)) {
            throw new BadRequestHttpException('Código de emparejamiento inválido.');
        }
        $this->connections->pair($id, $code, $this->token($request));

        return new JsonResponse(['paired' => true], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/poll', methods: ['POST'])]
    public function poll(string $id, Request $request): JsonResponse
    {
        $this->checkTransport($request);
        $token = $this->token($request);
        $data = Input::json($request, 262144);
        $sequence = $data['sequence'] ?? null;
        $health = $data['health'] ?? null;
        $modules = $data['modules'] ?? null;
        if (!is_int($sequence) || $sequence < 1 || $sequence > 2147483647
            || !in_array($health, ['healthy', 'degraded'], true)
            || !is_array($modules) || !array_is_list($modules) || count($modules) > 1500
        ) {
            throw new BadRequestHttpException('El formato del inventario es inválido.');
        }

        $scanAt = $data['moduleScanAt'] ?? null;
        if ($scanAt !== null && (!is_int($scanAt) || $scanAt < 1 || $scanAt > time() + 300)) {
            throw new BadRequestHttpException('La fecha de la consulta de módulos es inválida.');
        }
        $inventory = [];
        foreach ($modules as $module) {
            if (!is_array($module) || !is_bool($module['enabled'] ?? null)) {
                throw new BadRequestHttpException('El formato de módulo es inválido.');
            }
            $name = Input::text($module, 'name', 96);
            if (isset($inventory[$name])) {
                throw new BadRequestHttpException('El inventario contiene módulos duplicados.');
            }
            $inventory[$name] = ['name' => $name, 'version' => Input::text($module, 'version', 64), 'enabled' => $module['enabled']];
            if (isset($module['availableVersion'])) {
                $available = Input::text($module, 'availableVersion', 64);
                $installed = $inventory[$name]['version'];
                if ($scanAt === null || !preg_match('/\A[0-9][a-zA-Z0-9.+_-]{0,63}\z/', $available)
                    || !preg_match('/\A[0-9][a-zA-Z0-9.+_-]{0,63}\z/', $installed) || !version_compare($available, $installed, '>')
                ) {
                    throw new BadRequestHttpException('La versión sugerida del módulo es inválida.');
                }
                if ($scanAt >= time() - 86400) {
                    $inventory[$name]['availableVersion'] = $available;
                }
            }
        }
        ksort($inventory, SORT_STRING);
        $theme = $data['theme'] ?? null;
        if ($theme !== null && !is_array($theme)) {
            throw new BadRequestHttpException('El formato del tema activo es inválido.');
        }
        $report = [
            'prestashop' => Input::text($data, 'prestashop', 32),
            'php' => Input::text($data, 'php', 32),
            'health' => $health,
            'modules' => array_values($inventory),
        ];
        if ($scanAt !== null && $scanAt >= time() - 86400) {
            $report['moduleScanAt'] = $scanAt;
        }
        if ($theme !== null) {
            $report['theme'] = [
                'name' => Input::text($theme, 'name', 96),
                'version' => isset($theme['version']) ? Input::text($theme, 'version', 64) : null,
            ];
        }
        $this->connections->report($id, $token, $sequence, $report);

        return new JsonResponse(['accepted' => true, 'jobs' => []], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/updates/queue', methods: ['POST'])]
    public function moduleQueue(string $id, Request $request, ModulePilots $pilots): JsonResponse
    {
        $this->checkTransport($request);
        $token = $this->token($request);
        $after = Input::json($request)['after'] ?? 0;
        if (!is_int($after) || $after < 0 || $after > 2147483647) {
            throw new BadRequestHttpException('La posición en la cola es inválida.');
        }
        $plans = $this->connections->withCredential($id, $token, fn (Connection $connection) => $pilots->queue($connection, $after));

        return new JsonResponse(['listed' => true, 'plans' => $plans], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/updates/{planId}/{operation}', requirements: ['planId' => '\d+', 'operation' => 'claim|finish|prepare|dispatch-status'], methods: ['POST'])]
    public function modulePilot(string $id, int $planId, string $operation, Request $request, ModulePilots $pilots): JsonResponse
    {
        $this->checkTransport($request);
        $token = $this->token($request);
        $data = Input::json($request);
        $attempt = Input::text($data, 'attempt', 32);
        if (!preg_match('/\A[a-f0-9]{32}\z/', $attempt)) {
            throw new BadRequestHttpException('El identificador del intento es inválido.');
        }
        if (in_array($operation, ['prepare', 'claim'], true)) {
            $hash = Input::text($data, 'sha256', 64);
            if (!preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
                throw new BadRequestHttpException('La suma SHA-256 es inválida.');
            }
            $module = [
                'name' => Input::text($data, 'name', 96),
                'version' => Input::text($data, 'version', 64),
                'installed' => Input::text($data, 'installed', 64),
            ];
            $response = $this->connections->withCredential($id, $token, fn (Connection $connection) =>
                $operation === 'prepare' ? $pilots->prepare($connection, $planId, $hash, $attempt, $module)
                    : $pilots->claim($connection, $planId, $hash, $attempt, $module));
        } elseif ($operation === 'dispatch-status') {
            $response = $this->connections->withCredential($id, $token, fn (Connection $connection) =>
                $pilots->dispatchStatus($connection, $planId, $attempt));
        } else {
            $applied = $data['applied'] ?? null;
            if (!is_bool($applied)) {
                throw new BadRequestHttpException('El resultado de la ejecución es inválido.');
            }
            $version = isset($data['version']) ? Input::text($data, 'version', 64) : null;
            $response = $this->connections->withCredential($id, $token, fn (Connection $connection) =>
                $pilots->finish($connection, $planId, $attempt, $version, $applied));
        }

        return new JsonResponse($response, headers: ['Cache-Control' => 'no-store']);
    }

    private function checkTransport(Request $request): void
    {
        $localDev = $this->environment === 'dev' && !$request->isFromTrustedProxy()
            && in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true);
        if (!$request->isSecure() && !$localDev && $this->environment !== 'test') {
            throw new HttpException(403, 'Esta API requiere HTTPS.');
        }
        $limit = $this->limiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            $seconds = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            throw new HttpException(429, 'Demasiadas solicitudes.', headers: ['Retry-After' => (string) $seconds]);
        }
    }

    private function token(Request $request): string
    {
        if (!preg_match('/\ABearer ([a-f0-9]{64})\z/i', $request->headers->get('Authorization', ''), $matches)) {
            throw new HttpException(401, 'Se requiere una credencial de conexión.');
        }

        return strtolower($matches[1]);
    }
}
