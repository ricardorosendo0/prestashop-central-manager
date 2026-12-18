<?php

namespace App\Service;

use App\Entity\Activity;
use App\Entity\Connection;
use App\Entity\Shop;
use App\Entity\UpdatePlan;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ModulePilots
{
    public function __construct(private EntityManagerInterface $db, private ClockInterface $clock)
    {
    }

    public static function supports(?string $version): bool
    {
        return in_array($version, ['1.7.8.11', '8.2.6', '9.2.1', '9.2.2'], true);
    }

    public function approve(Shop $shop, int $id, User $actor, string $hash): UpdatePlan
    {
        return $this->db->wrapInTransaction(function () use ($shop, $id, $actor, $hash): UpdatePlan {
            $this->db->lock($shop, LockMode::PESSIMISTIC_WRITE);
            $connection = $this->db->getRepository(Connection::class)->findOneBy(['shop' => $shop]);
            if ($connection !== null) {
                $this->db->refresh($connection, LockMode::PESSIMISTIC_WRITE);
            }
            $plan = $this->find($shop, $id);
            if ($plan->kind !== 'module' || $plan->source !== 'zip'
                || strcasecmp($plan->component, 'pcmconnector') === 0 || !preg_match('/\A[a-zA-Z0-9_]+\z/', $plan->component)
                || !in_array($plan->status, ['planned', 'queued'], true)
            ) {
                throw new HttpException(409, 'Este plan no admite la actualización piloto por ZIP.');
            }
            if ($connection === null || !self::supports($connection->report['prestashop'] ?? null)
                || $connection->tokenHash === null || $connection->lastSeenAt === null
                || $connection->lastSeenAt <= $this->clock->now()->modify('-15 minutes')
                || !$this->matchesCurrent($connection, $plan)
            ) {
                throw new HttpException(409, 'El piloto requiere un informe reciente de una versión compatible de PrestaShop con la versión inicial del módulo.');
            }
            if ($plan->status === 'queued' && $plan->packageHash === $hash && $plan->approvalExpiresAt > $this->clock->now()) {
                return $plan;
            }
            $plan->packageHash = $hash;
            $plan->approvalExpiresAt = $this->clock->now()->modify('+30 minutes');
            $plan->status = 'queued';
            $this->record($plan, 'update.zip_approved', $actor);

            return $plan;
        });
    }

    public function queue(Connection $connection, int $after): array
    {
        if ($this->db->getRepository(UpdatePlan::class)->findOneBy([
            'shop' => $connection->shop, 'status' => ['running', 'review'],
        ]) !== null) {
            return [];
        }

        return $this->db->createQueryBuilder()
            ->select('p.id', 'p.packageHash AS sha256')
            ->from(UpdatePlan::class, 'p')
            ->where('p.shop = :shop AND p.id > :after AND p.status IN (:states)')
            ->andWhere("p.kind = 'module' AND p.source = 'zip' AND p.packageHash IS NOT NULL AND p.approvalExpiresAt > :now")
            ->setParameter('shop', $connection->shop)
            ->setParameter('after', $after)
            ->setParameter('states', ['queued', 'dispatched'])
            ->setParameter('now', $this->clock->now())
            ->orderBy('p.id', 'ASC')
            ->setMaxResults(20)
            ->getQuery()->getArrayResult();
    }

    public function claim(Connection $connection, int $id, string $hash, string $attempt, array $module): array
    {
        $plan = $this->find($connection->shop, $id);
        $this->validatePackage($plan, $hash, $module);
        if ($plan->status === 'running' && hash_equals($plan->attempt ?? '', $attempt)) {
            return ['claimed' => true];
        }
        $eligible = $plan->status === 'queued' || ($plan->status === 'dispatched' && hash_equals($plan->attempt ?? '', $attempt));
        if (!$eligible || $connection->lastSeenAt === null
            || $connection->lastSeenAt <= $this->clock->now()->modify('-15 minutes')
            || !self::supports($connection->report['prestashop'] ?? null)
            || !$this->matchesCurrent($connection, $plan) || $this->db
            ->getRepository(UpdatePlan::class)->findOneBy(['shop' => $connection->shop, 'status' => ['running', 'review']]) !== null
        ) {
            throw new HttpException(409, 'Este plan no se puede ejecutar en el estado actual de la tienda.');
        }
        $plan->attempt = $attempt;
        $plan->status = 'running';
        $this->record($plan, 'update.started');

        return ['claimed' => true];
    }

    public function prepare(Connection $connection, int $id, string $hash, string $attempt, array $module): array
    {
        $plan = $this->find($connection->shop, $id);
        $this->validatePackage($plan, $hash, $module);
        if (in_array($plan->status, ['ready', 'dispatched'], true) && hash_equals($plan->attempt ?? '', $attempt)) {
            return ['prepared' => true];
        }
        if ($plan->status !== 'queued') {
            throw new HttpException(409, 'El plan ya está reservado o cerrado.');
        }
        $plan->attempt = $attempt;
        $plan->status = 'ready';
        $this->record($plan, 'update.ready');

        return ['prepared' => true];
    }

    public function dispatch(Shop $shop, int $id, User $actor): void
    {
        $this->db->wrapInTransaction(function () use ($shop, $id, $actor): void {
            $plan = $this->find($shop, $id);
            if ($plan->status === 'dispatched' && $plan->approvalExpiresAt > $this->clock->now()) {
                return;
            }
            if ($plan->status !== 'ready' || $plan->approvalExpiresAt <= $this->clock->now()) {
                throw new HttpException(409, 'La tienda debe preparar el ZIP y mantener la autorización vigente.');
            }
            $plan->status = 'dispatched';
            $this->record($plan, 'update.dispatched', $actor);
        });
    }

    public function dispatchStatus(Connection $connection, int $id, string $attempt): array
    {
        $plan = $this->find($connection->shop, $id);
        if (!hash_equals($plan->attempt ?? '', $attempt) || $plan->approvalExpiresAt <= $this->clock->now()
            || !in_array($plan->status, ['ready', 'dispatched'], true)
        ) {
            throw new HttpException(409, 'La reserva de la tienda ya no está vigente.');
        }

        return ['checked' => true, 'dispatched' => $plan->status === 'dispatched'];
    }

    private function validatePackage(UpdatePlan $plan, string $hash, array $module): void
    {
        if ($plan->component !== ($module['name'] ?? null) || $plan->targetVersion !== ($module['version'] ?? null)
            || $plan->currentVersion !== ($module['installed'] ?? null) || !hash_equals($plan->packageHash ?? '', $hash)
            || $plan->approvalExpiresAt === null || $plan->approvalExpiresAt <= $this->clock->now()
        ) {
            throw new HttpException(409, 'El ZIP, el módulo o las versiones no coinciden con la autorización vigente.');
        }
    }

    public function finish(Connection $connection, int $id, string $attempt, ?string $version, bool $applied): array
    {
        $plan = $this->find($connection->shop, $id);
        if (!hash_equals($plan->attempt ?? '', $attempt)) {
            throw new HttpException(409, 'La ejecución no coincide con el intento registrado.');
        }
        $status = $applied && $version === $plan->targetVersion ? 'applied' : 'review';
        if (in_array($plan->status, [$status, 'reviewed'], true)) {
            return ['recorded' => true];
        }
        if ($plan->status !== 'running') {
            throw new HttpException(409, 'La ejecución ya tiene un resultado registrado.');
        }
        $plan->status = $status;
        $plan->closedAt = $this->clock->now();
        $this->record($plan, 'update.'.$status);

        return ['recorded' => true];
    }

    public function acknowledgeReview(Shop $shop, int $id, User $actor): void
    {
        $this->db->wrapInTransaction(function () use ($shop, $id, $actor): void {
            $plan = $this->find($shop, $id);
            if ($plan->status === 'reviewed') {
                return;
            }
            $interrupted = $plan->status === 'running' && $plan->approvalExpiresAt !== null
                && $plan->approvalExpiresAt->modify('+15 minutes') <= $this->clock->now();
            if ($plan->status !== 'review' && !$interrupted) {
                throw new HttpException(409, 'El plan todavía no se puede cerrar como revisado.');
            }
            $plan->status = 'reviewed';
            $plan->closedAt = $this->clock->now();
            $this->record($plan, 'update.reviewed', $actor);
        });
    }

    public function cancelApprovals(Shop $shop, User $actor): void
    {
        foreach ($this->db->getRepository(UpdatePlan::class)->findBy(['shop' => $shop, 'status' => ['queued', 'ready', 'dispatched']]) as $plan) {
            $this->db->refresh($plan, LockMode::PESSIMISTIC_WRITE);
            if (in_array($plan->status, ['queued', 'ready', 'dispatched'], true)) {
                $plan->status = 'cancelled';
                $plan->closedAt = $this->clock->now();
                $this->record($plan, 'update.cancelled', $actor);
            }
        }
    }

    private function matchesCurrent(Connection $connection, UpdatePlan $plan): bool
    {
        foreach ($connection->report['modules'] ?? [] as $module) {
            if ($module['name'] === $plan->component) {
                return $module['version'] === $plan->currentVersion;
            }
        }

        return false;
    }

    private function find(Shop $shop, int $id): UpdatePlan
    {
        $plan = $this->db->find(UpdatePlan::class, $id, LockMode::PESSIMISTIC_WRITE);
        if ($plan === null || $plan->shop->id !== $shop->id) {
            throw new HttpException(404, 'Plan no encontrado.');
        }

        return $plan;
    }

    private function record(UpdatePlan $plan, string $action, ?User $actor = null): void
    {
        $shop = $plan->shop;
        $this->db->persist(new Activity($shop->client->tenant, $action, $shop->client->id, $shop->id, $actor?->id));
    }
}
