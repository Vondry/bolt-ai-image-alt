<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Service;

use Bolt\Entity\Content;
use Bolt\Entity\Field\CollectionField;
use Bolt\Entity\Field\SetField;
use Bolt\Entity\FieldTranslation;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineContentSource implements ContentSource
{
    /**
     * Records loaded per query.
     */
    public const CHUNK_SIZE = 100;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function values(string $contentType, array $fields): iterable
    {
        if ($fields === []) {
            return;
        }

        // From the translations: Doctrine can't iterate over a query that starts from Field.
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.id AS contentId', 'f.name AS field', 't.locale AS locale', 't.value AS value')
            ->from(FieldTranslation::class, 't')
            ->join('t.translatable', 'f')
            ->join('f.content', 'c')
            ->where('c.contentType = :contentType')
            ->andWhere('f.parent IS NULL')
            ->andWhere('f.name IN (:fields)')
            ->setParameter('contentType', $contentType)
            ->setParameter('fields', $fields)
            ->orderBy('c.id', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->toIterable([], AbstractQuery::HYDRATE_SCALAR);

        foreach ($rows as $row) {
            if (! is_array($row) || ! is_numeric($row['contentId'] ?? null) || ! is_string($row['field'] ?? null) || ! is_string($row['locale'] ?? null)) {
                continue;
            }

            $value = $row['value'] ?? null;
            $value = is_string($value) ? json_decode($value, true) : $value;

            yield [
                'contentId' => (int) $row['contentId'],
                'field' => $row['field'],
                'locale' => $row['locale'],
                'value' => is_array($value) ? $value : [],
            ];
        }
    }

    /**
     * Loads records in chunks, with their fields and field translations
     * fetch-joined: a plain `findBy()` loads those per record. For every set and
     * collection that is loaded, Bolt runs another query, so they are left out
     * unless the caller needs them.
     *
     * Each record is detached once the caller is done with it, so a large site
     * does not keep every record in the identity map.
     */
    public function byIds(array $ids, bool $complete = false): iterable
    {
        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $query = $this->entityManager->createQueryBuilder()
                ->select('c', 'f', 't')
                ->from(Content::class, 'c')
                ->leftJoin('c.fields', 'f')
                ->leftJoin('f.translations', 't')
                ->where('c.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->orderBy('c.id', 'ASC');

            if (! $complete) {
                $query->andWhere('f.parent IS NULL')
                    ->andWhere(sprintf('f NOT INSTANCE OF (%s, %s)', SetField::class, CollectionField::class));
            }

            /** @var list<Content> $contents */
            $contents = $query->getQuery()
                ->getResult();

            foreach ($contents as $content) {
                yield $content;
                $this->detach($content);
            }
        }
    }

    /**
     * Not `clear()`: that would also detach the logged-in user (loaded as an
     * author), which the security token and voters keep using.
     */
    private function detach(Content $content): void
    {
        foreach ($content->getRawFields() as $field) {
            foreach ($field->getTranslations() as $translation) {
                $this->entityManager->detach($translation);
            }
            $this->entityManager->detach($field);
        }

        $this->entityManager->detach($content);
    }

    public function find(int $id): ?Content
    {
        return $this->entityManager->getRepository(Content::class)->find($id);
    }
}
