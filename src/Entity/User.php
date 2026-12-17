<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 255)]
    public string $password = '';

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)] public Tenant $tenant,
        #[ORM\Column(length: 180, unique: true)] public string $email,
        #[ORM\Column] public bool $admin,
        #[ORM\ManyToOne] public ?Client $client = null,
    ) {
        if (($admin && $client !== null) || (!$admin && $client?->tenant !== $tenant)) {
            throw new \InvalidArgumentException('Invalid account scope.');
        }
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        return $this->admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function eraseCredentials(): void
    {
    }
}
