<?php

namespace App\Service;

use App\Entity\Activity;
use App\Entity\Tenant;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminRegistration
{
    public function __construct(
        private EntityManagerInterface $db,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    public function create(string $name, string $email, #[\SensitiveParameter] string $password): void
    {
        $this->db->wrapInTransaction(function () use ($name, $email, $password): void {
            $tenant = new Tenant($name);
            $user = new User($tenant, $email, true);
            $user->password = $this->hasher->hashPassword($user, $password);
            $this->db->persist($tenant);
            $this->db->persist($user);
            $this->db->flush();
            $this->db->persist(new Activity($tenant, 'admin.created', null, null, $user->id));
        });
    }

    public function createFirst(string $name, string $email, #[\SensitiveParameter] string $password): void
    {
        $users = $this->db->getRepository(User::class)->findBy([], limit: 2);
        if ($users === []) {
            $this->create($name, $email, $password);

            return;
        }

        // A previous request may have saved the administrator before activation finished.
        $user = $users[0];
        if (count($users) !== 1 || !$user->admin || $user->email !== $email || $user->tenant->name !== $name
            || !$this->hasher->isPasswordValid($user, $password)
        ) {
            throw new \RuntimeException('The database already has an administrator with different credentials.');
        }
    }
}
