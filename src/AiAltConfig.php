<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt;

/**
 * Typed, validated view of `config/extensions/tomvondracek-aialt.yaml`.
 */
final readonly class AiAltConfig
{
    public const FALLBACK_EMPTY = 'empty';
    public const FALLBACK_ENGLISH = 'english';
    public const TASKS = ['<CAPTION>', '<DETAILED_CAPTION>', '<MORE_DETAILED_CAPTION>'];

    /**
     * Longer captions for the more detailed levels, so picking one in the
     * "Generate ALT" dropdown isn't cut back to one short sentence.
     */
    public const DEFAULT_MAX_LENGTHS = [
        '<CAPTION>' => 125,
        '<DETAILED_CAPTION>' => 250,
        '<MORE_DETAILED_CAPTION>' => 400,
    ];

    /**
     * Longest alt text the batch page stores, and so the highest `max_length`.
     */
    public const MAX_LENGTH = 500;

    /**
     * The commit of the default `model` that this release was tested with.
     */
    private const DEFAULT_MODEL_REVISION = 'e88a44eaf3791a35eae0c5a47b3dbcd36e67eb6f';

    private const MIN_MAX_LENGTH = 16;
    private const DEFAULTS = [
        'enabled' => true,
        'auto_on_upload' => true,
        'prewarm_model' => true,
        'model' => 'onnx-community/Florence-2-base-ft',
        'task' => '<CAPTION>',
        'model_host' => 'https://huggingface.co',
        'thumbnail' => '768×768×max',
        'fallback_without_translator' => self::FALLBACK_EMPTY,
        'contenttypes' => [
            'include' => [],
            'exclude' => [],
        ],
        'permissions' => [
            'batch_page' => 'ROLE_EDITOR',
        ],
    ];

    /**
     * @param array<string, int> $maxLengths per task
     * @param list<string> $includeContentTypes
     * @param list<string> $excludeContentTypes
     * @param list<string> $batchPagePermissions one of them is enough; none = nobody
     */
    private function __construct(
        public bool $enabled,
        public bool $autoOnUpload,
        public bool $prewarmModel,
        public string $model,
        public string $modelRevision,
        public string $task,
        public string $modelHost,
        public string $thumbnail,
        /** Limit for the default `task`. */
        public int $maxLength,
        public array $maxLengths,
        public string $fallbackWithoutTranslator,
        public array $includeContentTypes,
        public array $excludeContentTypes,
        public array $batchPagePermissions,
    ) {
    }

    /**
     * @param array<array-key, mixed> $config raw (possibly partial) YAML config
     */
    public static function fromArray(array $config): self
    {
        $contentTypes = is_array($config['contenttypes'] ?? null) ? $config['contenttypes'] : [];

        $task = self::string($config, 'task', self::DEFAULTS['task']);
        if (! in_array($task, self::TASKS, true)) {
            $task = self::TASKS[0];
        }

        $fallback = self::string($config, 'fallback_without_translator', self::FALLBACK_EMPTY);
        if (! in_array($fallback, [self::FALLBACK_EMPTY, self::FALLBACK_ENGLISH], true)) {
            $fallback = self::FALLBACK_EMPTY;
        }

        $maxLengths = self::maxLengths($config['max_length'] ?? null, $task);

        $model = self::string($config, 'model', self::DEFAULTS['model']);

        return new self(
            enabled: self::bool($config, 'enabled'),
            autoOnUpload: self::bool($config, 'auto_on_upload'),
            prewarmModel: self::bool($config, 'prewarm_model'),
            model: $model,
            modelRevision: self::string($config, 'model_revision', $model === self::DEFAULTS['model'] ? self::DEFAULT_MODEL_REVISION : 'main'),
            task: $task,
            modelHost: mb_rtrim(self::string($config, 'model_host', self::DEFAULTS['model_host']), '/'),
            thumbnail: self::string($config, 'thumbnail', self::DEFAULTS['thumbnail']),
            maxLength: $maxLengths[$task],
            maxLengths: $maxLengths,
            fallbackWithoutTranslator: $fallback,
            includeContentTypes: self::stringList($contentTypes['include'] ?? []),
            excludeContentTypes: self::stringList($contentTypes['exclude'] ?? []),
            batchPagePermissions: self::batchPagePermissions($config['permissions'] ?? null),
        );
    }

    public function isContentTypeAllowed(string $slug): bool
    {
        if (in_array($slug, $this->excludeContentTypes, true)) {
            return false;
        }

        return $this->includeContentTypes === [] || in_array($slug, $this->includeContentTypes, true);
    }

    /**
     * @param callable(string): bool $isGranted
     */
    public function allowsBatchPage(callable $isGranted): bool
    {
        return array_any($this->batchPagePermissions, static fn (string $permission): bool => $isGranted($permission));
    }

    /**
     * The part of the configuration the browser needs.
     *
     * @return array<string, mixed>
     */
    public function toClientArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'autoOnUpload' => $this->autoOnUpload,
            'prewarmModel' => $this->prewarmModel,
            'model' => $this->model,
            'modelRevision' => $this->modelRevision,
            'task' => $this->task,
            'modelHost' => $this->modelHost,
            'thumbnail' => $this->thumbnail,
            'maxLength' => $this->maxLength,
            'maxLengths' => $this->maxLengths,
            'fallbackWithoutTranslator' => $this->fallbackWithoutTranslator,
        ];
    }

    /**
     * `permissions.batch_page`: a role, or a list of them as in Bolt's `permissions.yaml`. The default is
     * only for a setting that is not there or empty. Anything else that makes no sense lets nobody in,
     * rather than more people than the owner wrote.
     *
     * @return list<string>
     */
    private static function batchPagePermissions(mixed $permissions): array
    {
        // Not a map: `permissions: ROLE_ADMIN`.
        if (is_array($permissions) && ($permissions === [] || ! array_is_list($permissions))) {
            $permissions = $permissions['batch_page'] ?? null;
        }

        return $permissions === null || $permissions === ''
            ? [self::DEFAULTS['permissions']['batch_page']]
            : self::stringList($permissions);
    }

    /**
     * `max_length` is either a number, which limits the default `task` (the
     * other levels keep their defaults), or a map of task => number.
     *
     * @return array<string, int>
     */
    private static function maxLengths(mixed $value, string $task): array
    {
        $lengths = self::DEFAULT_MAX_LENGTHS;

        if (is_numeric($value)) {
            $value = [
                $task => $value,
            ];
        }

        if (! is_array($value)) {
            return $lengths;
        }

        foreach (self::TASKS as $name) {
            $length = $value[$name] ?? null;
            if (is_numeric($length)) {
                $lengths[$name] = min(self::MAX_LENGTH, max(self::MIN_MAX_LENGTH, (int) $length));
            }
        }

        return $lengths;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function bool(array $config, string $key): bool
    {
        $value = $config[$key] ?? self::DEFAULTS[$key];

        return is_bool($value) ? $value : (bool) filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function string(array $config, string $key, string $default): string
    {
        $value = $config[$key] ?? null;

        return is_string($value) && mb_trim($value) !== '' ? mb_trim($value) : $default;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn ($item): bool => is_string($item) && $item !== ''));
    }
}
