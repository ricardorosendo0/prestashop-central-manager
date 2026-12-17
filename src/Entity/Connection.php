<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'shop_connection')]
class Connection
{
    #[ORM\Id, ORM\Column(length: 32)]
    public private(set) string $id;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $pairingHash = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $pairingExpiresAt = null;
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $tokenHash = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $revokedAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastSeenAt = null;
    #[ORM\Column(nullable: true)]
    public ?int $lastReportSequence = null;
    #[ORM\Column(nullable: true)]
    public ?array $report = null;

    public function __construct(
        #[ORM\OneToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] public Shop $shop,
    ) {
        $this->id = bin2hex(random_bytes(16));
    }

    public function status(\DateTimeImmutable $now): string
    {
        return match (true) {
            $this->revokedAt !== null => 'revoked',
            $this->tokenHash === null && $this->pairingExpiresAt > $now => 'pending',
            $this->tokenHash === null => 'unpaired',
            $this->lastSeenAt === null => 'paired',
            $this->lastSeenAt < $now->modify('-15 minutes') => 'stale',
            ($this->report['health'] ?? null) === 'degraded' => 'degraded',
            default => 'online',
        };
    }
}
