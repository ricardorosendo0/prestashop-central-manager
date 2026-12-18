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
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class UpdatePlans
{
    public function __construct(private EntityManagerInterface $db, private ClockInterface $clock)
    {
    }

    public function create(Shop $shop, User $actor, array $data): UpdatePlan
    {
        $kind = $data['kind'] ?? null;
        $source = $data['source'] ?? null;
        $component = Input::text($data, 'component', 96);
        $target = Input::text($data, 'targetVersion', 64);
        if (!in_array($kind, ['module', 'theme'], true) || !in_array($source, ['catalog', 'zip'], true)
            || !$this->isVersion($target)
        ) {
            throw new BadRequestHttpException('Selecciona un tipo, una fuente y una versión de destino válidos.');
        }

        return $this->db->wrapInTransaction(function () use ($shop, $actor, $kind, $source, $component, $target): UpdatePlan {
            $this->db->lock($shop, LockMode::PESSIMISTIC_WRITE);
            $connection = $this->db->getRepository(Connection::class)->findOneBy(['shop' => $shop]);
            if ($connection !== null) {
                $this->db->refresh($connection, LockMode::PESSIMISTIC_WRITE);
            }
            if ($connection === null || $connection->status($this->clock->now()) !== 'online') {
                throw new HttpException(409, 'Se requiere un inventario reciente de una tienda en línea.');
            }
            $current = $this->versionInReport($connection->report, $kind, $component);
            if ($current === null || !$this->isVersion($current) || !version_compare($target, $current, '>')) {
                throw new HttpException(409, 'Selecciona un componente inventariado y una versión superior a la instalada.');
            }
            $pending = $this->db->getRepository(UpdatePlan::class)->findBy(['shop' => $shop, 'status' => ['planned', 'queued', 'ready', 'dispatched', 'running']]);
            foreach ($pending as $plan) {
                if ($plan->kind === $kind && $plan->component === $component) {
                    if ($plan->targetVersion === $target && $plan->source === $source) {
                        return $plan;
                    }
                    throw new HttpException(409, 'El componente ya tiene una actualización planificada.');
                }
            }
            if (count($pending) >= 25) {
                throw new HttpException(409, 'La tienda alcanzó el límite de 25 planes pendientes.');
            }
            $plan = new UpdatePlan($shop, $kind, $component, $current, $target, $source, $this->clock->now());
            $this->db->persist($plan);
            $this->record($plan, 'update.planned', $actor);

            return $plan;
        });
    }

    public function cancel(Shop $shop, int $id, User $actor): void
    {
        $this->db->wrapInTransaction(function () use ($shop, $id, $actor): void {
            $plan = $this->db->find(UpdatePlan::class, $id, LockMode::PESSIMISTIC_WRITE);
            if ($plan === null || $plan->shop->id !== $shop->id) {
                throw new HttpException(404, 'Plan no encontrado.');
            }
            if ($plan->status === 'cancelled') {
                return;
            }
            if (!in_array($plan->status, ['planned', 'queued', 'ready', 'dispatched'], true)) {
                throw new HttpException(409, 'Solo se pueden cancelar los planes que aún no se han ejecutado.');
            }
            $plan->status = 'cancelled';
            $plan->closedAt = $this->clock->now();
            $this->record($plan, 'update.cancelled', $actor);
        });
    }

    public function verify(Shop $shop, array $report): void
    {
        $plans = $this->db->getRepository(UpdatePlan::class)->findBy(['shop' => $shop, 'status' => 'planned']);
        foreach ($plans as $plan) {
            if ($this->versionInReport($report, $plan->kind, $plan->component) !== $plan->targetVersion) {
                continue;
            }
            $this->db->refresh($plan, LockMode::PESSIMISTIC_WRITE);
            if ($plan->status === 'planned') {
                $plan->status = 'observed';
                $plan->closedAt = $this->clock->now();
                $this->record($plan, 'update.observed');
            }
        }
    }

    private function isVersion(string $version): bool
    {
        return (bool) preg_match('/\A[0-9]+(?:\.[0-9]+)*(?:[-+][0-9a-zA-Z.-]+)?\z/', $version);
    }

    private function versionInReport(array $report, string $kind, string $component): ?string
    {
        if ($kind === 'theme') {
            return ($report['theme']['name'] ?? null) === $component ? ($report['theme']['version'] ?? null) : null;
        }
        foreach ($report['modules'] as $module) {
            if ($module['name'] === $component) {
                return $module['version'];
            }
        }

        return null;
    }

    private function record(UpdatePlan $plan, string $action, ?User $actor = null): void
    {
        $shop = $plan->shop;
        $this->db->persist(new Activity($shop->client->tenant, $action, $shop->client->id, $shop->id, $actor?->id));
    }
}
