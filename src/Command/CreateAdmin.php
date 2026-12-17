<?php

namespace App\Command;

use App\Entity\Activity;
use App\Entity\Tenant;
use App\Entity\User;
use App\Service\Input;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:admin:create', description: 'Crea una organización con su primera cuenta administradora.')]
final class CreateAdmin extends Command
{
    public function __construct(private EntityManagerInterface $db, private UserPasswordHasherInterface $hasher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED)
            ->addArgument('tenant', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->isInteractive()) {
            $io->error('Ejecuta este comando de forma interactiva para introducir la contraseña oculta.');

            return self::INVALID;
        }

        $email = Input::email(['email' => $input->getArgument('email')]);
        if ($this->db->getRepository(User::class)->findOneBy(['email' => $email])) {
            $io->error('El correo ya está registrado.');

            return self::FAILURE;
        }

        $name = Input::text(['name' => $input->getArgument('tenant')], 'name', 120);
        $password = Input::password(['password' => $io->askHidden('Contraseña del administrador')]);
        $this->db->wrapInTransaction(function () use ($name, $email, $password): void {
            $tenant = new Tenant($name);
            $user = new User($tenant, $email, true);
            $user->password = $this->hasher->hashPassword($user, $password);
            $this->db->persist($tenant);
            $this->db->persist($user);
            $this->db->flush();
            $this->db->persist(new Activity($tenant, 'admin.created', null, null, $user->id));
        });
        $io->success('Organización y cuenta administradora creadas.');

        return self::SUCCESS;
    }
}
