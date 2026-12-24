<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Tests;

use Bolt\Configuration\Config;
use Bolt\Event\Listener\ContentFillListener;
use Bolt\Event\Listener\FieldDiscriminatorListener;
use Bolt\Event\Listener\TranslatableListener;
use Bolt\Locale\LocaleProviderInterface;
use Bolt\Repository\FieldRepository;
use Bolt\Repository\UserRepository;
use Bolt\Twig\ContentExtension;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\AbstractLogger;
use ReflectionClass;
use Stringable;

/**
 * Bolt's entities and Doctrine listeners on an in-memory SQLite database, without booting Bolt.
 */
final class Database
{
    public readonly EntityManager $entityManager;

    /**
     * The statements since the last reset.
     *
     * @var list<string>
     */
    public array $queries = [];

    private int $fields = 0;

    public function __construct(
        private readonly Config $boltConfig,
        ManagerRegistry&Stub $registry,
        ContentExtension $contentExtension,
    ) {
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 2) . '/vendor/bolt/core/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        $config->setProxyDir(sys_get_temp_dir());
        $config->setProxyNamespace('AiAltTestProxies');
        $config->setMiddlewares([new Middleware(new class($this) extends AbstractLogger {
            public function __construct(
                private readonly Database $database,
            ) {
            }

            /**
             * @param array<array-key, mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                if (is_string($context['sql'] ?? null)) {
                    $this->database->queries[] = $context['sql'];
                }
            }
        })]);

        $this->entityManager = new EntityManager(DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ], $config), $config);
        $registry->method('getManagerForClass')
            ->willReturn($this->entityManager);

        $locales = new class() implements LocaleProviderInterface {
            public function provideCurrentLocale(): string
            {
                return 'cs';
            }

            public function provideFallbackLocale(): string
            {
                return 'cs';
            }
        };
        $events = $this->entityManager->getEventManager();
        $events->addEventListener([Events::loadClassMetadata], new FieldDiscriminatorListener($this->entityManager));
        // As in config/services.yaml of a Bolt project.
        $events->addEventListener([Events::loadClassMetadata, Events::postLoad, Events::prePersist], new TranslatableListener($locales, 'LAZY', 'LAZY'));

        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        $this->entityManager->getConnection()
            ->insert('user', [
                'id' => 1,
                'display_name' => 'Editor',
                'username' => 'editor',
                'email' => 'editor@example.org',
                'password' => 'x',
                'roles' => '[]',
                'status' => 'enabled',
            ]);

        // Fills in sets and collections, with a query for each.
        $events->addEventListener([Events::postLoad], new ContentFillListener(
            $this->boltConfig,
            $contentExtension,
            (new ReflectionClass(UserRepository::class))->newInstanceWithoutConstructor(),
            new FieldRepository($registry),
            'cs',
        ));
    }

    public function record(int $id, string $contentType, string $status = 'published', ?string $modifiedAt = null): void
    {
        $this->entityManager->getConnection()
            ->insert('content', [
                'id' => $id,
                'author_id' => 1,
                'content_type' => $contentType,
                'status' => $status,
                'created_at' => '2026-01-01 00:00:00',
                'modified_at' => $modifiedAt,
                'published_at' => '2026-01-01 00:00:00',
            ]);
    }

    /**
     * @param array<string, array<array-key, mixed>> $valuesByLocale
     *
     * @return int the id of the field, for fields inside it
     */
    public function field(int $record, string $type, string $name, array $valuesByLocale, ?int $parent = null): int
    {
        $connection = $this->entityManager->getConnection();
        $connection->insert('field', [
            'id' => ++$this->fields,
            'content_id' => $record,
            'parent_id' => $parent,
            'name' => $name,
            'sortorder' => $this->fields,
            'type' => $type,
        ]);
        foreach ($valuesByLocale as $locale => $value) {
            $connection->insert('field_translation', [
                'translatable_id' => $this->fields,
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
                'locale' => $locale,
            ]);
        }

        return $this->fields;
    }
}
