<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Service;

use Bolt\Entity\Content;

/**
 * Where the batch page reads content records from. Abstracted so the finder
 * and writer can be tested without a database.
 */
interface ContentSource
{
    /**
     * The stored values of these top-level fields, one per translation, ordered by
     * record. Reads the values only: loading a record makes Bolt run queries for
     * every set and collection in it.
     *
     * @param list<string> $fields
     *
     * @return iterable<array{contentId: int, field: string, locale: string, value: array<array-key, mixed>}>
     */
    public function values(string $contentType, array $fields): iterable;

    /**
     * The records with these ids, ordered by id. Each is only for reading, and
     * only until the next one is asked for.
     *
     * @param list<int> $ids
     * @param bool $complete with sets and collections, which cost queries for each record
     *
     * @return iterable<Content>
     */
    public function byIds(array $ids, bool $complete = false): iterable;

    public function find(int $id): ?Content;
}
