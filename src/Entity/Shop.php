<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Shop
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)] public Client $client,
        #[ORM\Column(length: 120)] public string $name,
        #[ORM\Column(length: 255)] public string $url,
    ) {
    }
}
