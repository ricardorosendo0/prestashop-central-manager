<?php

namespace App\Service;

use App\Entity\Activity;
use App\Entity\Connection;
use App\Entity\Shop;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Connections
{
    public function __construct(
        private EntityManagerInterface $db, private ClockInterface $clock,
        private UpdatePlans $updates, private ModulePilots $modulePilots,
    )
    {
    }

    public function issue(Shop $shop, User $actor): array
    {
        return $this->db->wrapInTransaction(function () use ($shop, $actor): array {
            $this->db->lock($shop, LockMode::PESSIMISTIC_WRITE);
            $connection = $this->db->getRepository(Connection::class)->findOneBy(['shop' => $shop]);
            if ($connection === null) {
                $connection = new Connection($shop);
            } else {
                $this->db->refresh($connection, LockMode::PESSIMISTIC_WRITE);
            }
            if ($connection->tokenHash !== null) {
                throw new HttpException(409, 'Revoca la conexión actual antes de emitir otro código.');
            }

            $code = bin2hex(random_bytes(32));
            $connection->pairingHash = hash('sha256', $code);
            $connection->pairingExpiresAt = $this->clock->now()->modify('+10 minutes');
            $connection->revokedAt = null;
            $this->db->persist($connection);
            $this->record($connection, 'connection.code_issued', $actor);

            return [
                'id' => $connection->id,
                'code' => $code,
                'expiresAt' => $connection->pairingExpiresAt->format(DATE_ATOM),
            ];
        });
    }

    public function revoke(Shop $shop, User $actor): void
    {
        $this->db->wrapInTransaction(function () use ($shop, $actor): void {
            $this->db->lock($shop, LockMode::PESSIMISTIC_WRITE);
            $connection = $this->db->getRepository(Connection::class)->findOneBy(['shop' => $shop]);
            if (!$connection) {
                return;
            }
            $this->db->refresh($connection, LockMode::PESSIMISTIC_WRITE);
            if ($connection->revokedAt !== null) {
                return;
            }
            $connection->revokedAt = $this->clock->now();
            $connection->tokenHash = $connection->pairingHash = null;
            $connection->pairingExpiresAt = null;
            $connection->lastReportSequence = null;
            $connection->lastSeenAt = null;
            $connection->report = null;
            $this->modulePilots->cancelApprovals($shop, $actor);
            $this->record($connection, 'connection.revoked', $actor);
        });
    }

    public function pair(string $id, string $code, string $token): void
    {
        $this->db->wrapInTransaction(function () use ($id, $code, $token): void {
            $connection = $this->db->find(Connection::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (
                !$connection || $connection->revokedAt !== null
                || $connection->pairingExpiresAt === null || $connection->pairingExpiresAt <= $this->clock->now()
                || !hash_equals($connection->pairingHash ?? '', hash('sha256', $code))
            ) {
                throw $this->denied();
            }

            $hash = hash('sha256', $token);
            if ($connection->tokenHash !== null) {
                if (!hash_equals($connection->tokenHash, $hash)) {
                    throw $this->denied();
                }

                return;
            }

            $connection->tokenHash = $hash;
            $this->record($connection, 'connection.paired');
        });
    }

    public function report(string $id, string $token, int $sequence, array $inventory): void
    {
        $this->withCredential($id, $token, function (Connection $connection) use ($sequence, $inventory): void {
            if ($connection->lastReportSequence !== null && $sequence <= $connection->lastReportSequence) {
                return;
            }

            if ($connection->report !== $inventory) {
                $this->record($connection, 'connection.inventory_received');
            }
            $connection->report = $inventory;
            $connection->lastSeenAt = $this->clock->now();
            $connection->lastReportSequence = $sequence;
            $connection->pairingHash = null;
            $connection->pairingExpiresAt = null;
            $this->updates->verify($connection->shop, $inventory);
        });
    }

    public function withCredential(string $id, string $token, callable $action): mixed
    {
        return $this->db->wrapInTransaction(function () use ($id, $token, $action) {
            $connection = $this->db->find(Connection::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (!$connection || $connection->revokedAt !== null || !hash_equals($connection->tokenHash ?? '', hash('sha256', $token))) {
                throw $this->denied();
            }

            return $action($connection);
        });
    }

    private function record(Connection $connection, string $action, ?User $actor = null): void
    {
        $shop = $connection->shop;
        $this->db->persist(new Activity($shop->client->tenant, $action, $shop->client->id, $shop->id, $actor?->id));
    }

    private function denied(): HttpException
    {
        return new HttpException(401, 'Credenciales de conexión inválidas o caducadas.');
    }
}
