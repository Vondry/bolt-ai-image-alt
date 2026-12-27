<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Tests\Service;

use Bolt\Configuration\Config;
use Bolt\Entity\Content;
use Bolt\Entity\Field;
use Bolt\Twig\ContentExtension;
use Doctrine\Persistence\ManagerRegistry;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Tomvondracek\AiAlt\AiAltConfig;
use Tomvondracek\AiAlt\AiAltConfigLoader;
use Tomvondracek\AiAlt\Service\AltWriter;
use Tomvondracek\AiAlt\Service\DoctrineContentSource;
use Tomvondracek\AiAlt\Service\FieldMetaProvider;
use Tomvondracek\AiAlt\Service\ImageFileLocator;
use Tomvondracek\AiAlt\Service\MissingAltFinder;
use Tomvondracek\AiAlt\Tests\Database;
use Tomvondracek\AiAlt\Tests\Fixtures;

/**
 * Listing and saving on real tables, with Bolt's own entities and listeners.
 */
final class BatchDatabaseTest extends TestCase
{
    private Database $database;
    private Config $boltConfig;
    private ContentExtension $contentExtension;

    protected function setUp(): void
    {
        $text = [
            'type' => 'text',
            'localize' => false,
        ];
        $pages = Fixtures::contentType([
            // Bolt sets it for every ContentType.
            'title_format' => '{title}',
            'fields' => [
                'title' => [
                    'type' => 'text',
                    'label' => 'Title',
                    'localize' => true,
                ],
                'image' => [
                    'type' => 'image',
                    'label' => 'Main image',
                    'localize' => false,
                ],
                'gallery' => [
                    'type' => 'imagelist',
                    'label' => 'Gallery',
                    'localize' => true,
                ],
                'blocks' => [
                    'type' => 'collection',
                    'localize' => false,
                    'fields' => [
                        'block' => [
                            'type' => 'set',
                            'localize' => false,
                            'fields' => [
                                'text' => $text,
                                'image' => [
                                    'type' => 'image',
                                    'localize' => false,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $this->boltConfig = self::createStub(Config::class);
        $this->boltConfig->method('get')
            ->willReturnCallback(static fn (string $path): mixed => match ($path) {
                'contenttypes' => new Collection([
                    'pages' => $pages,
                ]),
                'general/localization' => new Collection([
                    'fallback_when_missing' => true,
                ]),
                default => null,
            });
        $contentExtension = self::createStub(ContentExtension::class);
        // Bolt stores it with the record when that is saved.
        $contentExtension->method('getAnyTitle')
            ->willReturn('A page');
        $contentExtension->method('getListFormat')
            ->willReturn('A page');
        $this->contentExtension = $contentExtension;
        $this->database = new Database($this->boltConfig, self::createStub(ManagerRegistry::class), $contentExtension);
    }

    public function testListsWhatBoltShowsForTheRecord(): void
    {
        $this->database->record(1, 'pages');
        $this->image(1, 'image', [
            'cs' => ['filename' => 'main.jpg', 'alt' => ''],
            // Left over from when the field was localized; Bolt never shows it.
            'en' => ['filename' => 'old.jpg', 'alt' => ''],
        ]);
        $this->database->field(1, 'imagelist', 'gallery', [
            'cs' => [['filename' => 'a.jpg', 'alt' => 'Pes'], ['filename' => 'b.jpg']],
            'en' => [['filename' => 'a.jpg', 'alt' => '']],
        ]);
        $this->database->record(2, 'pages');
        $this->image(2, 'image', [
            'cs' => ['filename' => 'done.jpg', 'alt' => 'Hotovo'],
        ]);
        $this->database->record(3, 'entries');
        $this->image(3, 'image', [
            'cs' => ['filename' => 'other.jpg', 'alt' => ''],
        ]);

        self::assertSame(['1:image:-:cs', '1:gallery:1:cs', '1:gallery:0:en'], array_column($this->finder()->find(), 'key'));
    }

    /**
     * Bolt loads every set and collection of a record with queries of their own.
     */
    public function testRecordsWithATextCostNoQueries(): void
    {
        for ($id = 1; $id <= 60; ++$id) {
            $this->pageWithBlocks($id, $id === 60 ? '' : 'Filled');
        }

        $this->database->queries = [];
        self::assertSame(['60:image:-:cs'], array_column($this->finder()->find(), 'key'));

        // The values, the one record with a missing text with its blocks, and its author.
        self::assertLessThan(15, count($this->database->queries));
    }

    /**
     * That is every record, on a site that has just installed the extension.
     */
    public function testRecordsWithoutATextCostNoQueriesOfTheirOwn(): void
    {
        for ($id = 1; $id <= 60; ++$id) {
            $this->pageWithBlocks($id, '');
        }

        $this->database->queries = [];
        self::assertCount(60, $this->finder()->find());

        // The values, the records, and their author.
        self::assertLessThan(5, count($this->database->queries));
    }

    /**
     * Images inside sets and collections are not on the batch page.
     */
    public function testAnImageOfTheSameNameInsideABlockDoesNotCount(): void
    {
        $this->pageWithBlocks(1, 'Filled');

        self::assertSame([], $this->finder()->find());
    }

    /**
     * A large site would fill the memory otherwise.
     */
    public function testRecordsAreForgottenOnceTheCallerIsDone(): void
    {
        $this->pageWithBlocks(1, '');
        $this->pageWithBlocks(2, '');
        $unitOfWork = $this->database->entityManager->getUnitOfWork();

        $ids = [];
        foreach ((new DoctrineContentSource($this->database->entityManager))->byIds([1, 2]) as $content) {
            $ids[] = $content->getId();
            self::assertTrue($unitOfWork->isInIdentityMap($content), 'the caller still works on it');
        }

        self::assertSame([1, 2], $ids);
        $managed = $unitOfWork->getIdentityMap();
        self::assertSame([], $managed[Content::class] ?? []);
        self::assertEmpty(array_filter($managed[Field::class] ?? [], static fn (object $field): bool => $field instanceof Field && ! $field->hasParent()));
    }

    public function testSavingChangesOneTranslationOnly(): void
    {
        $this->database->record(1, 'pages');
        $gallery = $this->database->field(1, 'imagelist', 'gallery', [
            'cs' => [['filename' => 'a.jpg', 'alt' => ''], ['filename' => 'b.jpg', 'alt' => 'Kočka']],
            'en' => [['filename' => 'a.jpg', 'alt' => '']],
        ]);
        $content = $this->database->entityManager->find(Content::class, 1);
        self::assertInstanceOf(Content::class, $content);

        (new AltWriter($this->database->entityManager, new EventDispatcher(), new FieldMetaProvider()))->write($content, 'gallery', 0, 'cs', 'Pes', 'a.jpg');

        $rows = $this->database->entityManager->getConnection()
            ->fetchAllKeyValue('SELECT locale, value FROM field_translation WHERE translatable_id = ' . $gallery . ' ORDER BY locale');
        self::assertSame([
            'cs' => [['filename' => 'a.jpg', 'alt' => 'Pes'], ['filename' => 'b.jpg', 'alt' => 'Kočka']],
            'en' => [['filename' => 'a.jpg', 'alt' => '']],
        ], array_map(static fn (mixed $json): mixed => json_decode(is_string($json) ? $json : '', true), $rows));
    }

    private function pageWithBlocks(int $id, string $alt): void
    {
        $this->database->record($id, 'pages');
        $this->image($id, 'image', [
            'cs' => ['filename' => "{$id}.jpg", 'alt' => $alt],
        ]);
        $blocks = $this->database->field($id, 'collection', 'blocks', [
            'cs' => [],
        ]);
        foreach ([1, 2, 3] as $n) {
            $set = $this->database->field($id, 'set', 'block', [
                'cs' => [],
            ], $blocks);
            $this->database->field($id, 'text', 'text', [
                'cs' => ["Block {$n}"],
            ], $set);
            $this->database->field($id, 'image', 'image', [
                'cs' => ['filename' => 'block.jpg', 'alt' => ''],
            ], $set);
        }
    }

    /**
     * @param array<string, array<array-key, mixed>> $valuesByLocale
     */
    private function image(int $record, string $name, array $valuesByLocale): void
    {
        $this->database->field($record, 'image', $name, $valuesByLocale);
    }

    private function finder(): MissingAltFinder
    {
        $loader = self::createStub(AiAltConfigLoader::class);
        $loader->method('load')
            ->willReturn(AiAltConfig::fromArray([]));
        $fileLocator = self::createStub(ImageFileLocator::class);
        $fileLocator->method('exists')
            ->willReturn(true);

        return new MissingAltFinder($this->boltConfig, new DoctrineContentSource($this->database->entityManager), new FieldMetaProvider(), $loader, $fileLocator, 'cs', $this->contentExtension);
    }
}
