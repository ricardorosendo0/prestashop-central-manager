<?php

namespace App\Installation;

use App\Service\AdminRegistration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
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

            $this->migratePending();

            $this->admins->createFirst($name, $email, $password);
            $activate();
        } finally {
            $connection->close(); // Releases the database advisory lock.
        }
    }

    public function upgrade(): void
    {
        $connection = $this->migrations->getConnection();
        $databaseLock = hash('sha256', 'pcm-install:'.$connection->getDatabase());
        if ((int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$databaseLock]) !== 1) {
            throw new \DomainException('Hay otro proceso preparando esa base de datos.');
        }
        try {
            $this->migratePending();
        } finally {
            $connection->close();
        }
    }

    private function migratePending(): void
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();
        $pending = $this->migrations->getMigrationStatusCalculator()->getNewMigrations()->getItems();
        if ($pending) {
            $versions = array_map(static fn ($migration) => $migration->getVersion(), $pending);
            $plan = $this->migrations->getMigrationPlanCalculator()->getPlanForVersions($versions, Direction::UP);
            $this->migrations->getMigrator()->migrate($plan, new MigratorConfiguration());
        }
    }
}
