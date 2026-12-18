<?php

namespace App\Controller;

use App\Entity\Activity;
use App\Entity\Client;
use App\Entity\Connection;
use App\Entity\Shop;
use App\Entity\User;
use App\Entity\UpdatePlan;
use App\Service\Connections;
use App\Service\Input;
use App\Service\ModulePilots;
use App\Service\UpdatePlans;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
final class ManagementController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $db,
        private ClockInterface $clock,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    #[Route('/dashboard', methods: ['GET'])]
    public function dashboard(): JsonResponse
    {
        $user = $this->user();
        $clients = $user->admin
            ? $this->db->getRepository(Client::class)->findBy(['tenant' => $user->tenant], ['name' => 'ASC'])
            : [$user->client];
        $shops = $clients ? $this->db->getRepository(Shop::class)->findBy(['client' => $clients], ['name' => 'ASC']) : [];
        $connections = [];
        if ($shops) {
            foreach ($this->db->getRepository(Connection::class)->findBy(['shop' => $shops]) as $connection) {
                $connections[$connection->shop->id] = $connection;
            }
        }
        $filter = ['tenant' => $user->tenant];
        if (!$user->admin) {
            $filter['clientId'] = $user->client->id;
        }
        $activities = $this->db->getRepository(Activity::class)->findBy($filter, ['id' => 'DESC'], 50);

        return $this->json([
            'clients' => array_map($this->clientData(...), $clients),
            'shops' => array_map(fn (Shop $shop) => $this->shopData($shop, $connections[$shop->id] ?? null), $shops),
            'activity' => array_map(static fn (Activity $entry) => [
                'id' => $entry->id,
                'action' => $entry->action,
                'clientId' => $entry->clientId,
                'shopId' => $entry->shopId,
                'actorId' => $entry->actorId,
                'at' => $entry->createdAt->format(DATE_ATOM),
            ], $activities),
            'example' => $connections ? null : ['online' => 3, 'offline' => 1],
        ], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/clients', methods: ['POST'])]
    #[Route('/clients/{id}', requirements: ['id' => '\d+'], methods: ['PUT', 'DELETE'])]
    public function client(Request $request, ?int $id = null): JsonResponse
    {
        $user = $this->authorizeWrite($request);
        $client = $id === null ? null : $this->findClient($id, $user);
        if ($request->isMethod('DELETE')) {
            $this->delete($client, new Activity($user->tenant, 'client.deleted', $id, null, $user->id));

            return $this->json(null, 204);
        }

        $name = Input::text(Input::json($request), 'name', 120);
        if ($client === null) {
            $client = new Client($user->tenant, $name);
            $this->db->persist($client);
        } else {
            $client->name = $name;
        }
        $this->db->wrapInTransaction(function () use ($client, $user, $id): void {
            $this->db->flush();
            $this->db->persist(new Activity($user->tenant, $id === null ? 'client.created' : 'client.updated', $client->id, null, $user->id));
        });

        return $this->json($this->clientData($client), $id === null ? 201 : 200);
    }

    #[Route('/shops', methods: ['POST'])]
    #[Route('/shops/{id}', requirements: ['id' => '\d+'], methods: ['PUT', 'DELETE'])]
    public function shop(Request $request, ?int $id = null): JsonResponse
    {
        $user = $this->authorizeWrite($request);
        $shop = $id === null ? null : $this->findShop($id, $user);
        if ($request->isMethod('DELETE')) {
            $this->delete($shop, new Activity($user->tenant, 'shop.deleted', $shop->client->id, $id, $user->id));

            return $this->json(null, 204);
        }

        $body = Input::json($request);
        $name = Input::text($body, 'name', 120);
        $url = Input::text($body, 'url', 255);
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new HttpException(400, 'Usa una URL HTTPS sin credenciales, consulta ni fragmento.');
        }

        if ($shop === null) {
            if (!is_int($body['clientId'] ?? null) || $body['clientId'] < 1) {
                throw new HttpException(400, 'Selecciona un cliente.');
            }
            $shop = new Shop($this->findClient($body['clientId'], $user), $name, $url);
            $this->db->persist($shop);
        } else {
            if (array_key_exists('clientId', $body) && $body['clientId'] !== $shop->client->id) {
                throw new HttpException(400, 'La tienda pertenece a su cliente original.');
            }
            $shop->name = $name;
            $shop->url = $url;
        }

        $this->db->wrapInTransaction(function () use ($shop, $user, $id): void {
            $this->db->flush();
            $this->db->persist(new Activity($user->tenant, $id === null ? 'shop.created' : 'shop.updated', $shop->client->id, $shop->id, $user->id));
        });

        return $this->json($this->shopData($shop, $this->db->getRepository(Connection::class)->findOneBy(['shop' => $shop])), $id === null ? 201 : 200);
    }

    #[Route('/users', methods: ['GET', 'POST'])]
    #[Route('/users/{id}', requirements: ['id' => '\d+'], methods: ['PUT', 'DELETE'])]
    public function users(Request $request, ?int $id = null): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $actor = $this->user();
        if ($request->isMethod('GET')) {
            $users = $this->db->getRepository(User::class)->findBy(['tenant' => $actor->tenant, 'admin' => false], ['email' => 'ASC']);

            return $this->json(array_map($this->userData(...), $users), headers: ['Cache-Control' => 'no-store']);
        }
        $this->authorizeWrite($request);
        $account = $id === null ? null : $this->db->getRepository(User::class)->findOneBy([
            'id' => $id, 'tenant' => $actor->tenant, 'admin' => false,
        ]);
        if ($id !== null && $account === null) {
            throw $this->createNotFoundException('Usuario no encontrado.');
        }
        if ($request->isMethod('DELETE')) {
            $this->delete($account, new Activity($actor->tenant, 'user.deleted', $account->client->id, null, $actor->id));

            return $this->json(null, 204);
        }

        $body = Input::json($request);
        $password = Input::password($body);
        if ($account === null) {
            $email = Input::email($body);
            if (!is_int($body['clientId'] ?? null) || $body['clientId'] < 1) {
                throw new HttpException(400, 'Selecciona un cliente.');
            }
            $account = new User($actor->tenant, $email, false, $this->findClient($body['clientId'], $actor));
            $this->db->persist($account);
        }
        $account->password = $this->hasher->hashPassword($account, $password);
        $this->db->persist(new Activity($actor->tenant, $id === null ? 'user.created' : 'user.password_changed', $account->client->id, null, $actor->id));
        try {
            $this->db->flush();
        } catch (ConstraintViolationException) {
            throw new HttpException(409, 'No se pudo guardar la cuenta con esos datos.');
        }

        return $this->json($this->userData($account), $id === null ? 201 : 200);
    }

    #[Route('/shops/{id}/connection', requirements: ['id' => '\d+'], methods: ['POST', 'DELETE'])]
    public function connection(int $id, Request $request, Connections $connections): JsonResponse
    {
        $user = $this->authorizeWrite($request);
        $shop = $this->findShop($id, $user);
        if ($request->isMethod('DELETE')) {
            $connections->revoke($shop, $user);

            return $this->json(null, 204);
        }

        return $this->json($connections->issue($shop, $user), 201, ['Cache-Control' => 'no-store']);
    }

    #[Route('/shops/{id}/updates', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[Route('/shops/{id}/updates/{planId}', requirements: ['id' => '\d+', 'planId' => '\d+'], methods: ['DELETE'])]
    public function updates(int $id, Request $request, UpdatePlans $updates, ?int $planId = null): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $actor = $request->isMethod('GET') ? $this->user() : $this->authorizeWrite($request);
        $shop = $this->findShop($id, $actor);
        if ($request->isMethod('DELETE')) {
            $updates->cancel($shop, $planId, $actor);

            return $this->json(null, 204);
        }
        if ($request->isMethod('POST')) {
            $plan = $updates->create($shop, $actor, Input::json($request));

            return $this->json($this->updateData($plan), 201);
        }
        $repository = $this->db->getRepository(UpdatePlan::class);
        $plans = $repository->findBy(['shop' => $shop, 'status' => ['planned', 'queued', 'ready', 'dispatched', 'running', 'review']], ['id' => 'DESC']);
        $history = $repository->findBy(['shop' => $shop, 'status' => ['observed', 'cancelled', 'applied', 'reviewed']], ['id' => 'DESC'], 50);

        return $this->json(array_map($this->updateData(...), [...$plans, ...$history]), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/shops/{id}/updates/{planId}/approve-zip', requirements: ['id' => '\d+', 'planId' => '\d+'], methods: ['POST'])]
    public function approveZip(int $id, int $planId, Request $request, ModulePilots $pilots): JsonResponse
    {
        $actor = $this->authorizeWrite($request);
        $shop = $this->findShop($id, $actor);
        $data = Input::json($request);
        $hash = strtolower(Input::text($data, 'sha256', 64));
        if (!preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new HttpException(400, 'Introduce la suma SHA-256 del paquete autorizado.');
        }

        return $this->json($this->updateData($pilots->approve($shop, $planId, $actor, $hash)), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/shops/{id}/updates/{planId}/dispatch', requirements: ['id' => '\d+', 'planId' => '\d+'], methods: ['POST'])]
    public function dispatchZip(int $id, int $planId, Request $request, ModulePilots $pilots): JsonResponse
    {
        $actor = $this->authorizeWrite($request);
        $pilots->dispatch($this->findShop($id, $actor), $planId, $actor);

        return $this->json(null, 204);
    }

    #[Route('/shops/{id}/updates/{planId}/review', requirements: ['id' => '\d+', 'planId' => '\d+'], methods: ['POST'])]
    public function finishReview(int $id, int $planId, Request $request, ModulePilots $pilots): JsonResponse
    {
        $actor = $this->authorizeWrite($request);
        $shop = $this->findShop($id, $actor);
        if ((Input::json($request)['reviewed'] ?? null) !== true) {
            throw new HttpException(400, 'Confirma que revisaste el estado de la tienda.');
        }
        $pilots->acknowledgeReview($shop, $planId, $actor);

        return $this->json(null, 204);
    }

    private function updateData(UpdatePlan $plan): array
    {
        return [
            'id' => $plan->id, 'kind' => $plan->kind, 'component' => $plan->component,
            'currentVersion' => $plan->currentVersion, 'targetVersion' => $plan->targetVersion,
            'source' => $plan->source, 'status' => $plan->status,
            'approvalExpiresAt' => $plan->approvalExpiresAt?->format(DATE_ATOM),
            'packageFilename' => $plan->packageHash === null ? null : $plan->packageHash.'.zip',
            'createdAt' => $plan->createdAt->format(DATE_ATOM), 'closedAt' => $plan->closedAt?->format(DATE_ATOM),
        ];
    }

    private function user(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function authorizeWrite(Request $request): User
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        if (!$this->isCsrfTokenValid('api', $request->headers->get('X-CSRF-Token', ''))) {
            throw new HttpException(403, 'La sesión o el token CSRF han caducado.');
        }

        return $this->user();
    }

    private function findClient(int $id, User $user): Client
    {
        return $this->db->getRepository(Client::class)->findOneBy(['id' => $id, 'tenant' => $user->tenant])
            ?? throw $this->createNotFoundException('Cliente no encontrado.');
    }

    private function findShop(int $id, User $user): Shop
    {
        $shop = $this->db->getRepository(Shop::class)->createQueryBuilder('s')
            ->join('s.client', 'c')->where('s.id = :id AND c.tenant = :tenant')
            ->setParameter('id', $id)->setParameter('tenant', $user->tenant)
            ->getQuery()->getOneOrNullResult();

        return $shop ?? throw $this->createNotFoundException('Tienda no encontrada.');
    }

    private function delete(object $record, Activity $event): void
    {
        $this->db->remove($record);
        $this->db->persist($event);
        try {
            $this->db->flush();
        } catch (ConstraintViolationException) {
            throw new HttpException(409, 'Elimina primero las tiendas y cuentas asociadas.');
        }
    }

    private function clientData(Client $client): array
    {
        return ['id' => $client->id, 'name' => $client->name];
    }

    private function shopData(Shop $shop, ?Connection $connection): array
    {
        return [
            'id' => $shop->id, 'clientId' => $shop->client->id, 'name' => $shop->name, 'url' => $shop->url,
            'connection' => [
                'status' => $connection?->status($this->clock->now()) ?? 'unpaired',
                'lastSeenAt' => $connection?->lastSeenAt?->format(DATE_ATOM),
                'inventory' => $connection?->report,
                'moduleZipPilot' => ModulePilots::supports($connection?->report['prestashop'] ?? null),
            ],
        ];
    }

    private function userData(User $user): array
    {
        return ['id' => $user->id, 'email' => $user->email, 'clientId' => $user->client->id];
    }
}
