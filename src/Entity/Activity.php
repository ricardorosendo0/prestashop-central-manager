<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Activity
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)] public Tenant $tenant,
        #[ORM\Column(length: 48)] public string $action,
        #[ORM\Column(nullable: true)] public ?int $clientId,
        #[ORM\Column(nullable: true)] public ?int $shopId,
        #[ORM\Column(nullable: true)] public ?int $actorId,
    ) {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
