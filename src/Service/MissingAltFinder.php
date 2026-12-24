<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Service;

use Bolt\Configuration\Config;
use Bolt\Entity\Content;
use Bolt\Entity\Field;
use Bolt\Entity\FieldTranslation;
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
 *     fields: array<string, array{type: string, localized: bool, label: string}>
 * }
 */
class MissingAltFinder
{
    public function __construct(
        private readonly Config $boltConfig,
        private readonly ContentSource $contentSource,
        private readonly FieldMetaProvider $fieldMetaProvider,
        private readonly AiAltConfigLoader $configLoader,
        private readonly ImageFileLocator $fileLocator,
        #[Autowire(param: 'locale')]
        private readonly string $siteDefaultLocale = 'en',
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
            ];
        }

        return $result;
    }

    /**
     * @param string|null $contentType limit to one ContentType slug
     * @param (callable(Content): bool)|null $canEdit only records this returns true for
     *
     * @return list<MissingAlt>
     */
    public function find(?string $contentType = null, ?callable $canEdit = null): array
    {
        $items = [];

        foreach ($this->contentTypes() as $slug => $info) {
            if ($contentType !== null && $contentType !== '' && $slug !== $contentType) {
                continue;
            }

            // Only records with work are loaded, for their title and the permission check.
            $missing = $this->missingImages($info);
            foreach ($this->contentSource->byIds(array_keys($missing)) as $content) {
                if ($canEdit !== null && ! $canEdit($content)) {
                    continue;
                }

                $id = (int) $content->getId();
                $title = self::title($content);
                foreach (array_keys($info['fields']) as $name) {
                    foreach ($missing[$id][$name] ?? [] as $image) {
                        $items[] = self::item($id, $title, $info, $name, $image);
                    }
                }
            }
        }

        return $items;
    }

    /**
     * @param ContentTypeInfo $info
     *
     * @return array<int, array<string, list<array{index: int|null, filename: string, locale: string}>>> by record and field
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
                        ...$image,
                        'locale' => $row['locale'],
                    ];
                }
            }
        }

        return $missing;
    }

    /**
     * @param ContentTypeInfo $info
     * @param array{index: int|null, filename: string, locale: string} $image
     *
     * @return MissingAlt
     */
    private static function item(int $contentId, string $title, array $info, string $name, array $image): array
    {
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

    public static function title(Content $content): string
    {
        try {
            $title = $content->getExtras()['title'] ?? '';
        } catch (Throwable) {
            $title = '';
        }

        $title = is_scalar($title) ? mb_trim(strip_tags((string) $title)) : '';

        return $title !== '' ? $title : '#' . $content->getId();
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
