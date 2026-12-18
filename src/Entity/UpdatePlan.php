<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_update_plan_shop_status', columns: ['shop_id', 'status'])]
class UpdatePlan
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 16)]
    public string $status = 'planned';

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $packageHash = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $approvalExpiresAt = null;

    #[ORM\Column(length: 32, nullable: true)]
    public ?string $attempt = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] public Shop $shop,
        #[ORM\Column(length: 12)] public string $kind,
        #[ORM\Column(length: 96)] public string $component,
        #[ORM\Column(length: 64)] public string $currentVersion,
        #[ORM\Column(length: 64)] public string $targetVersion,
        #[ORM\Column(length: 12)] public string $source,
        #[ORM\Column] public \DateTimeImmutable $createdAt,
    ) {
    }
}
