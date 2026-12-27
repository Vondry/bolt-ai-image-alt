<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Service;

use Bolt\Configuration\Config;
use Bolt\Entity\Content;
use Bolt\Entity\Field;
use Bolt\Entity\FieldTranslation;
use Bolt\Twig\ContentExtension;
use Bolt\Utils\ContentHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;
use Tomvondracek\AiAlt\AiAltConfigLoader;

/**
 * Finds images in top-level `image` / `imagelist` fields that have a file but
 * no alt text, for the batch page.
 *
 * @phpstan-type MissingAlt array{
 *     key: string,
 *     contentId: int,
 *     contentType: string,
 *     title: string,
 *     field: string,
 *     fieldLabel: string,
 *     index: int|null,
 *     locale: string,
 *     textLocale: string,
 *     filename: string
 * }
 * @phpstan-type ContentTypeInfo array{
 *     slug: string,
 *     name: string,
 *     defaultLocale: string,
 *     locales: list<string>,
 *     fields: array<string, array{type: string, localized: bool, label: string}>,
 *     titleNeedsAllFields: bool
 * }
 */
class MissingAltFinder
{
    /**
     * What `title_format` can name besides fields, and Bolt reads from the record itself.
     */
    private const RECORD_PROPERTIES = ['id', 'status', 'author', 'contenttype', 'createdAt', 'modifiedAt', 'publishedAt', 'depublishedAt'];

    public function __construct(
        private readonly Config $boltConfig,
        private readonly ContentSource $contentSource,
        private readonly FieldMetaProvider $fieldMetaProvider,
        private readonly AiAltConfigLoader $configLoader,
        private readonly ImageFileLocator $fileLocator,
        #[Autowire(param: 'locale')]
        private readonly string $siteDefaultLocale,
        private readonly ContentExtension $contentExtension,
    ) {
    }

    /**
     * ContentTypes the batch page can work on: allowed by config and having
     * at least one image field with an alt text.
     *
     * @return array<string, ContentTypeInfo>
     */
    public function contentTypes(): array
    {
        $config = $this->configLoader->load();
        $result = [];

        $contentTypes = $this->boltConfig->get('contenttypes');
        if (! is_iterable($contentTypes)) {
            return [];
        }

        foreach ($contentTypes as $slug => $contentType) {
            if (! is_string($slug) && ! is_int($slug)) {
                continue;
            }

            $slug = (string) $slug;

            if (! is_iterable($contentType) || ! $config->isContentTypeAllowed($slug)) {
                continue;
            }

            $definition = is_array($contentType) ? $contentType : iterator_to_array($contentType);
            $fieldDefinitions = $definition['fields'] ?? [];
            $fields = is_iterable($fieldDefinitions) ? $this->fieldMetaProvider->batchableFields($fieldDefinitions) : [];

            if ($fields === []) {
                continue;
            }

            foreach ($fields as $name => $field) {
                $fields[$name] = [
                    ...$field,
                    'label' => self::fieldLabel($fieldDefinitions, $name),
                ];
            }

            $locales = $definition['locales'] ?? null;

            $result[$slug] = [
                'slug' => $slug,
                'name' => is_string($definition['name'] ?? null) ? $definition['name'] : $slug,
                'defaultLocale' => LocaleResolver::defaultLocale(is_iterable($locales) ? $locales : null, $this->siteDefaultLocale),
                'locales' => self::localeList($locales),
                'fields' => $fields,
                'titleNeedsAllFields' => self::titleNeedsAllFields($definition['title_format'] ?? null, $fieldDefinitions),
            ];
        }

        return $result;
    }

    /**
     * The whole list.
     *
     * @param string|null $contentType limit to one ContentType slug
     * @param (callable(Content): bool)|null $canEdit only records this returns true for
     *
     * @return list<MissingAlt>
     */
    public function find(?string $contentType = null, ?callable $canEdit = null): array
    {
        return $this->page($contentType, $canEdit)['items'];
    }

    /**
     * A part of the list. Only its own records are loaded, for their title and the permission check, so
     * `$offset` and `$limit` count the images before that check: a page can have fewer items than
     * `$limit`, or none. Only `next`, the offset of the next page, tells whether there are more.
     *
     * @param string|null $contentType limit to one ContentType slug
     * @param (callable(Content): bool)|null $canEdit only records this returns true for
     *
     * @return array{items: list<MissingAlt>, next: int|null}
     */
    public function page(?string $contentType = null, ?callable $canEdit = null, int $offset = 0, ?int $limit = null): array
    {
        $items = [];
        // Images to skip, and images to list, that are left.
        $skip = $offset;
        $room = $limit;

        foreach ($this->contentTypes() as $slug => $info) {
            if ($contentType !== null && $contentType !== '' && $slug !== $contentType) {
                continue;
            }

            $images = $this->missingImages($info);
            $page = array_slice($images, $skip, $room);
            $rest = count($images) - $skip - count($page);
            $skip = max(0, $skip - count($images));
            $room = $room === null ? null : $room - count($page);

            $items = [...$items, ...$this->items($info, $page, $canEdit)];

            if ($rest > 0) {
                return [
                    'items' => $items,
                    'next' => $offset + (int) $limit,
                ];
            }
        }

        return [
            'items' => $items,
            'next' => null,
        ];
    }

    /**
     * @param ContentTypeInfo $info
     * @param list<array{contentId: int, field: string, index: int|null, filename: string, locale: string}> $images
     * @param (callable(Content): bool)|null $canEdit
     *
     * @return list<MissingAlt>
     */
    private function items(array $info, array $images, ?callable $canEdit): array
    {
        $byRecord = [];
        foreach ($images as $image) {
            $byRecord[$image['contentId']][] = $image;
        }

        $items = [];
        foreach ($this->contentSource->byIds(array_keys($byRecord), $info['titleNeedsAllFields']) as $content) {
            if ($canEdit !== null && ! $canEdit($content)) {
                continue;
            }

            $title = $this->title($content);
            foreach ($byRecord[(int) $content->getId()] ?? [] as $image) {
                $items[] = self::item($title, $info, $image);
            }
        }

        return $items;
    }

    /**
     * By record, and in the order of the fields.
     *
     * @param ContentTypeInfo $info
     *
     * @return list<array{contentId: int, field: string, index: int|null, filename: string, locale: string}>
     */
    private function missingImages(array $info): array
    {
        $missing = [];

        foreach ($this->contentSource->values($info['slug'], array_keys($info['fields'])) as $row) {
            $meta = $info['fields'][$row['field']] ?? null;
            if ($meta === null || ! self::isShown($row['locale'], $meta['localized'], $this->siteDefaultLocale, $info['locales'])) {
                continue;
            }

            foreach (AltValue::missing($meta['type'], $row['value']) as $image) {
                // Bolt's /thumbs route answers a missing file with a "404" placeholder
                // (HTTP 200), which the model would happily describe.
                if ($this->fileLocator->exists($image['filename'])) {
                    $missing[$row['contentId']][$row['field']][] = [
                        'contentId' => $row['contentId'],
                        'field' => $row['field'],
                        ...$image,
                        'locale' => $row['locale'],
                    ];
                }
            }
        }

        $images = [];
        foreach ($missing as $byField) {
            foreach (array_keys($info['fields']) as $name) {
                foreach ($byField[$name] ?? [] as $image) {
                    $images[] = $image;
                }
            }
        }

        return $images;
    }

    /**
     * @param ContentTypeInfo $info
     * @param array{contentId: int, field: string, index: int|null, filename: string, locale: string} $image
     *
     * @return MissingAlt
     */
    private static function item(string $title, array $info, array $image): array
    {
        $contentId = $image['contentId'];
        $name = $image['field'];
        $meta = $info['fields'][$name];

        return [
            'key' => implode(':', [$contentId, $name, $image['index'] ?? '-', $image['locale']]),
            'contentId' => $contentId,
            'contentType' => $info['slug'],
            'title' => $title,
            'field' => $name,
            'fieldLabel' => $meta['label'],
            'index' => $image['index'],
            'locale' => $image['locale'],
            'textLocale' => LocaleResolver::textLocale($meta['localized'], $image['locale'], $info['defaultLocale']),
            'filename' => $image['filename'],
        ];
    }

    /**
     * The translation rows Bolt actually reads for this field.
     *
     * @param list<string> $locales the ContentType's `locales`; empty = no restriction
     *
     * @return list<FieldTranslation>
     */
    public static function relevantTranslations(Field $field, bool $localized, array $locales = []): array
    {
        return array_values(array_filter(
            $field->getTranslations()->toArray(),
            static fn (FieldTranslation $translation): bool => self::isShown($translation->getLocale(), $localized, $field->getDefaultLocale(), $locales)
        ));
    }

    /**
     * Whether Bolt reads a value stored in this locale: any for a localized field,
     * only the default one otherwise (`Field::getValue()` uses
     * `translate($defaultLocale, false)`). Rows in other locales, e.g. left over from
     * when the field was localized, are never shown, so writing an alt there would be
     * pointless.
     *
     * For localized fields, locales the ContentType no longer lists are left out too:
     * Bolt offers no way to edit or show them.
     *
     * @param list<string> $locales the ContentType's `locales`; empty = no restriction
     */
    private static function isShown(string $locale, bool $localized, string $defaultLocale, array $locales): bool
    {
        return $localized ? $locales === [] || in_array($locale, $locales, true) : $locale === $defaultLocale;
    }

    /**
     * @return list<string>
     */
    public static function localeList(mixed $locales): array
    {
        if (! is_iterable($locales)) {
            return [];
        }

        $list = [];
        foreach ($locales as $locale) {
            if (is_string($locale) && $locale !== '') {
                $list[] = $locale;
            }
        }

        return $list;
    }

    /**
     * Not `$content->getExtras()['title']`: Bolt would also make an excerpt and links with CSRF tokens, which
     * need the session, for every record.
     */
    private function title(Content $content): string
    {
        try {
            $title = mb_trim(strip_tags($this->contentExtension->getAnyTitle($content, 80)));
        } catch (Throwable) {
            $title = '';
        }

        return $title !== '' ? $title : '#' . $content->getId();
    }

    /**
     * Whether the title can come from a set or collection: `title_format` names one, or something that
     * Bolt works out from all fields, such as `{excerpt}`. Without a name Bolt guesses the field.
     *
     * @param iterable<mixed> $fieldDefinitions
     */
    private static function titleNeedsAllFields(mixed $format, iterable $fieldDefinitions): bool
    {
        $simple = self::RECORD_PROPERTIES;
        foreach ($fieldDefinitions as $name => $definition) {
            $definition = is_iterable($definition) ? iterator_to_array($definition) : [];
            if ((is_string($name) || is_int($name)) && ! in_array($definition['type'] ?? null, ['collection', 'set'], true)) {
                $simple[] = (string) $name;
            }
        }

        $names = is_string($format) ? ContentHelper::getFieldNames($format) : [];
        foreach ($names as $name) {
            if (! in_array($name, $simple, true)) {
                return true;
            }
        }

        return $names === [];
    }

    /**
     * @param iterable<mixed> $fieldDefinitions
     */
    private static function fieldLabel(iterable $fieldDefinitions, string $name): string
    {
        foreach ($fieldDefinitions as $key => $definition) {
            if ((is_string($key) || is_int($key)) && (string) $key === $name && is_iterable($definition)) {
                $definition = is_array($definition) ? $definition : iterator_to_array($definition);

                return is_string($definition['label'] ?? null) ? $definition['label'] : $name;
            }
        }

        return $name;
    }
}
