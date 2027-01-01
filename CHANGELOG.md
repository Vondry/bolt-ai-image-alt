# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.2.1] - 2027-01-01

### Changed

- Updated `@huggingface/transformers` to 4.4.0 and rebuilt the browser files in `public/`
  (`public/ai-alt.worker.js` and the ONNX Runtime WASM files in `public/ort/`).

### Development

- Added a 3-day release age cooldown for npm (`.npmrc`: `min-release-age=3`) and Dependabot
  (`cooldown.default-days: 3`) to reduce supply-chain risk.
- Temporarily ignored the two `api-platform/core` advisories (`PKSA-y368-ctxy-f5hd`,
  `PKSA-18x2-3py2-6t3d`) already fixed in 4.3.24 (`api-platform/core#9107`) while their metadata
  still lists `<4.4.13`.
- Development dependencies updated: Bolt Core 6.1.11, PHPUnit 12.5.52, ECS 13.4.2, Rector 2.9.8,
  and `typescript-eslint` 8.79.0.
- Restored missing `@img/sharp-*` optional platform entries in `package-lock.json`.

## [1.2.0] - 2026-12-27

### Upgrading

- Run `bin/console extensions:configure` and clear the cache, as after every update.
- `permissions.batch_page` can be a list of roles. Until now a list was ignored, and the batch page was
  open to every editor. If your setting is a list, it takes effect now. Other values that are not a role,
  such as `false`, close the page for everybody. Without the setting, or when it is empty, it stays
  `ROLE_EDITOR`.
- If your site has its own voter for the `edit` permission: on the list of the batch page it gets the
  records without their sets and collections. When a text is saved, it gets the complete record.

### Changed

- `/bolt/ai-alt/missing`, which the batch page reads the list from, answers with `next`, the offset of
  the next page or `null`, instead of `total`.

### Fixed

- `model_revision` with a slash, such as `refs/pr/3`: the model was removed from the browser's cache
  right after it was loaded, and downloaded again each time.

### Security

- A user who logged out in another tab while the list of the batch page was loading could be logged in
  again by its answer.
- A list of roles in `permissions.batch_page` is no longer ignored (see Upgrading).

### Performance

- The list of missing texts is also fast when most records have none, as after the installation: Bolt no
  longer runs queries for the sets and collections of each record, and each request loads only the
  records of its own part of the list. In a test with 10,000 records it took 5 seconds instead of 34.
- The user's other backend pages no longer wait for the list. The fix in 1.1.0 worked only until the
  first record with a missing text.

### Development

- The list is tested through Bolt's own kernel, with its firewall, voters and PHP's sessions.
- PHPUnit ignores deprecations that one dependency causes in another, such as Bolt's on PHP 8.6.

## [1.1.1] - 2026-12-26

### Changed

- The browser files in `public/` are rebuilt with Vite 8.4.6. Their source, Transformers.js and the
  ONNX Runtime files are unchanged.

### Development

- Tested on PHP 8.6 too.
- Development dependencies updated: PHPStan 2.4.1 and ECS 13.3.28.
- Build and test tools updated: Vite 8.4.6, typescript-eslint 8.77 and globals 17.15.1.

## [1.1.0] - 2026-12-24

### Upgrading

- Run `bin/console extensions:configure` and clear the cache, as after every update.
- Every browser downloads the model once more, because it now comes from a fixed commit. The copy
  from the old address is removed from the browser's cache.

### Changed

- The model comes from a commit that was tested with this release, instead of whatever is the newest
  one on Hugging Face. `model_revision` sets another one.
- `prewarm_model` loads the model when the editor turns to an image field, no longer on every edit
  page, and not at all with the browser's data saver on. The model is freed after 5 minutes without a
  caption.
- `max_length` is at most 500, the longest text that the batch page saves.
- Requires Twig 3.32.1 or newer, which fixes four security vulnerabilities. If your site has an older
  Twig, update with `-W`.

### Fixed

- Batch page: after the session had ended, texts were shown as saved but were lost. Now the page says
  so and keeps them. After a new login in another tab they can be saved without a reload.
- Batch page: when the model can't be loaded, the run stops and can be started again, instead of
  marking all images as failed. "Start" also tries failed images again.
- Batch page: the browser asks before the tab is closed while texts wait for review.
- Batch page: all controls have a name for screen readers, and error messages are translated.
- Edit page: a replaced image no longer keeps the text generated for the old one. A text that the
  editor has changed still stays.
- Edit page: a text that waits for a click to be translated replaces the old one, if that was asked.
- Edit page: with `ajaxy_saving`, the notice about unfinished texts appears, and Bolt warns about
  unsaved changes.
- The Content Security Policy in the README is enough now, also when it is sent with static files.
- Browsers notice a new version of the ONNX Runtime.
- After a timeout on WebGPU the model runs on WebAssembly. A download that stalls, of the model or of a
  language pack, no longer blocks the queue.
- A conflict with another save is reported as such, also when the database notices it at commit time.

### Performance

- The list of missing texts is made with one query per ContentType, instead of loading every record
  with its sets and collections.
- The list no longer blocks the user's other backend pages while it loads.
- An image that is used in several languages or records is described once.

### Development

- Listing and saving are tested on SQLite with Bolt's own entities.

## [1.0.8] - 2026-12-20

### Development

- Removed the `config.policy` exception for api-platform/core: the security fixes are now also in
  4.3.23, which bolt/core 6.1 allows, so the development install no longer needs it.
- PHPUnit 12 is allowed next to PHPUnit 11: Composer installs 12 on PHP 8.3 and newer, and 11 on
  PHP 8.2.

## [1.0.7] - 2026-12-20

### Changed

- Requires Twig 3.32 or newer (was 3.30). This rules out the Twig versions with the sandbox and
  autoescaping vulnerabilities fixed in 3.31.0 and 3.31.1. If your site has an older Twig,
  update with `-W` (`composer update tomvondracek/bolt-ai-image-alt -W`), otherwise Composer keeps the extension at its current
  version.
- The browser files in `public/` are rebuilt with Vite 8.4.4. Their source, Transformers.js and
  the ONNX Runtime files are unchanged.

### Development

- Development dependencies updated: Rector 2.9.7 and ECS 13.3.27.
- Build and test tools updated: Vite 8.4.4, ESLint 10.17, typescript-eslint 8.76, Prettier
  3.10.3 and jsdom 31.3.

## [1.0.6] - 2026-12-11

### Changed

- `public/ai-alt.worker.js` is rebuilt with Vite 8.4, which changed only its bundler helper
  code; the other files in `public/` are byte-identical to 1.0.5.

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.4.0,
  phpstan-deprecation-rules 2.0.7, phpstan-phpunit 2.1.11, phpstan-strict-rules 2.1.3,
  Rector 2.9.4, ECS 13.3.25 and extension-installer 1.4.4.
- Rector skips `DoctrineQueryBuilderSortDirectionRector`: the `\SortDirection` enum it writes
  comes from `symfony/polyfill-php86`, which only doctrine/orm 3.7+ requires, and Bolt allows
  doctrine/orm ^3.5. The sort directions stay strings.
- Build and test tools updated: Vite 8.4.2, Vitest 5.1.2, ESLint 10.16, typescript-eslint 8.75,
  Prettier 3.10.2, jsdom 31.2 and eslint-config-prettier 10.2.
- `MissingAltFinder` adds the field labels in a way PHPStan 2.4 can follow; the result is the same.
- Composer 2.11 no longer installs bolt/core 6.1.10 for development: the api-platform/core
  versions it allows have security advisories, and the fix (4.4.11) needs Symfony 7.4.
  `config.policy` lets the development install use them until bolt/core allows the fix;
  `composer audit` still reports them. Sites that install the extension are not affected.

## [1.0.5] - 2026-11-23

### Changed

- The `@ai-alt` Twig namespace is also registered at container level, in
  `config/services.yaml`, so the templates resolve on the CLI too (`lint:twig`,
  `cache:warmup`). Run `bin/console extensions:configure` after the update.

### Development

- CI uses the same workflows as the other extensions: PHPUnit runs in its own
  workflow on PHP 8.2 to 8.5 with a syntax check and at least 95 % line
  coverage; ECS, `composer validate`, `composer audit` and actionlint run once;
  newer pushes cancel older runs.
- `SECURITY.md`, this changelog, and `support` and `funding` in `composer.json`.

## [1.0.4] - 2026-11-22

### Changed

- `composer require` no longer installs the tests, CI, tool configuration,
  TypeScript/CSS sources or build scripts. `assets/langs/`, which the extension
  reads at runtime, and the built files in `public/` still ship.

### Fixed

- Composer no longer installs the extension next to a `bolt/core` outside 6.x
  (`conflict: <6.0 || >=7.0`).

### Development

- PHPStan adds `phpstan-strict-rules` and `phpstan-phpunit`; ECS and Rector
  check the tests too, and PHPUnit runs in random order and fails on warnings,
  notices and deprecations.
- ECS, PHPStan, PHPUnit and Rector use the same configuration as the other
  extensions, and GitHub Actions are pinned to commit SHAs.

## [1.0.3] - 2026-11-21

### Development

- Build and test tools updated (Vite 8.3.8, ESLint 10.15, Vitest 5.1.1). The
  shipped files in `public/` are byte-identical to 1.0.2.

## [1.0.2] - 2026-11-21

### Development

- Development tools updated; Dependabot proposes updates to the Composer and
  npm dependencies and GitHub Actions once a month.

## [1.0.1] - 2026-10-30

### Changed

- `@huggingface/transformers` 4.3.0 → 4.3.2 in the bundled worker;
  `symfony/polyfill-php84` is now `^1.43.0`.
- ContentType `fields` and `contenttypes` entries whose key isn't a name are
  skipped instead of being cast to a string.

### Development

- PHPStan runs at level max (was 8), for `src/` and the tests.

## [1.0.0] - 2026-09-30

### Added

- First release: image ALT texts generated in the editor's browser with
  Florence-2 (Transformers.js, WebGPU or WebAssembly) and translated with
  Chrome's Translator API. "Generate ALT" buttons, a level of detail, automatic
  generation after upload, a batch page for missing alts, an "AI – please
  review" marker and a UI in 11 languages.

[Unreleased]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.2.1...HEAD
[1.2.1]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.1.1...v1.2.0
[1.1.1]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.8...v1.1.0
[1.0.8]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.7...v1.0.8
[1.0.7]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.6...v1.0.7
[1.0.6]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.5...v1.0.6
[1.0.5]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/Vondry/bolt-ai-image-alt/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/Vondry/bolt-ai-image-alt/releases/tag/v1.0.0
