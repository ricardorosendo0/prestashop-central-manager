<?php

namespace App\Installation;

use App\Service\AdminRegistration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class DatabaseSetup
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')] private DependencyFactory $migrations,
        private AdminRegistration $admins,
    ) {
    }

    public function install(
        string $name,
        string $email,
        #[\SensitiveParameter] string $password,
        bool $resuming,
        callable $prepare,
        callable $activate,
    ): void {
        $connection = $this->migrations->getConnection();
        $databaseLock = hash('sha256', 'pcm-install:'.$connection->getDatabase());
        if ((int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$databaseLock]) !== 1) {
            throw new \DomainException('Hay otra instalación preparando esa base de datos.');
        }

        try {
            if (!$resuming) {
                $schema = $connection->createSchemaManager();
                if ($schema->listTableNames() !== [] || $schema->listViews() !== []) {
                    throw new \DomainException('Selecciona una base de datos vacía dedicada al panel.');
                }
                $prepare();
            }

            $this->migrations->getMetadataStorage()->ensureInitialized();
            $latest = $this->migrations->getVersionAliasResolver()->resolveVersionAlias('latest');
            $plan = $this->migrations->getMigrationPlanCalculator()->getPlanUntilVersion($latest);
            if (count($plan->getItems()) > 0) {
                $this->migrations->getMigrator()->migrate($plan, new MigratorConfiguration());
            }

            $this->admins->createFirst($name, $email, $password);
            $activate();
        } finally {
            $connection->close(); // Releases the database advisory lock.
        }
    }
}
