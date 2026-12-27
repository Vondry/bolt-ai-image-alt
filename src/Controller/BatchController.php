<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Controller;

use Bolt\Controller\CsrfTrait;
use Bolt\Entity\Content;
use Bolt\Entity\User;
use Bolt\Extension\ExtensionController;
use Bolt\Security\ContentVoter;
use Doctrine\DBAL\Exception\RetryableException;
use JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Tomvondracek\AiAlt\AiAltConfig;
use Tomvondracek\AiAlt\AiAltConfigLoader;
use Tomvondracek\AiAlt\Exception\AltAlreadyFilledException;
use Tomvondracek\AiAlt\Exception\ImageNotFoundException;
use Tomvondracek\AiAlt\Extension;
use Tomvondracek\AiAlt\Service\AltWriter;
use Tomvondracek\AiAlt\Service\ContentSource;
use Tomvondracek\AiAlt\Service\MissingAltFinder;
use Tomvondracek\AiAlt\UiTranslations;
use Tomvondracek\AiAlt\Widget\ClientConfig;

/**
 * Batch page: fills missing alt texts on existing content. Captioning runs in
 * the editor's browser; this controller only lists work and stores results.
 *
 * Routes live under `/bolt/ai-alt/`, not `/bolt/extensions/ai-alt/`: core's
 * `bolt_extensions_view` route (`/extensions/{name}` with `name: .+`) is
 * registered first and would swallow them.
 */
#[Route('%bolt.backend_url%/ai-alt', name: 'ai_alt_')]
class BatchController extends ExtensionController
{
    use CsrfTrait;

    public const CSRF_TOKEN_ID = 'ai_alt_save';
    private const MAX_LIMIT = 2000;

    #[Route('/batch', name: 'batch', methods: [Request::METHOD_GET])]
    public function batch(Request $request, AiAltConfigLoader $configLoader, MissingAltFinder $finder): Response
    {
        $config = $configLoader->load();
        $this->denyUnlessBatchPageIsAllowed($config);

        // No counting here: that would scan all content, and the page loads the
        // full list from /missing right away anyway (counts are derived there).
        $contentTypes = $finder->contentTypes();

        $uiLocale = $this->uiLocale();
        $clientConfig = ClientConfig::build($config, [
            'defaultLocale' => null,
            'fieldMeta' => [],
            ...ClientConfig::paths($request->getBasePath()),
            'assetVersion' => Extension::assetVersion(),
            'uiLocale' => $uiLocale,
            'batch' => [
                'missingUrl' => $this->generateUrl('ai_alt_missing'),
                'saveUrl' => $this->generateUrl('ai_alt_save'),
                'tokenUrl' => $this->generateUrl('ai_alt_token'),
                'csrfToken' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)->getValue(),
                'maxAltLength' => AiAltConfig::MAX_LENGTH,
                'contentTypes' => array_map(
                    static fn (array $info): array => ['slug' => $info['slug'], 'name' => $info['name']],
                    array_values($contentTypes)
                ),
            ],
        ]);

        return $this->render('@ai-alt/batch.html.twig', [
            'aiAlt' => $clientConfig,
            'configJson' => ClientConfig::toJson($clientConfig),
            'enabled' => $config->enabled,
            'title' => UiTranslations::translate('batchTitle', $uiLocale),
            'disabledText' => UiTranslations::translate('batchDisabled', $uiLocale),
            'noScriptText' => UiTranslations::translate('batchNoScript', $uiLocale),
        ]);
    }

    #[Route('/missing', name: 'missing', methods: [Request::METHOD_GET])]
    public function missing(Request $request, AiAltConfigLoader $configLoader, MissingAltFinder $finder): JsonResponse
    {
        $this->denyUnlessBatchPageIsAllowed($configLoader->load());

        $contentType = $request->query->getString('contenttype');
        $contentType = $contentType !== '' ? $contentType : null;
        $offset = max(0, $request->query->getInt('offset'));
        $limit = min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', self::MAX_LIMIT)));

        self::closeSession($request);

        // Only records the user may edit: saving would be refused anyway, and
        // titles/filenames of other records are none of their business.
        ['items' => $items, 'next' => $next] = $finder->page($contentType, $this->canEdit(...), $offset, $limit);

        foreach ($items as &$item) {
            $item['editUrl'] = $this->generateUrl('bolt_content_edit', ['id' => $item['contentId'], 'edit_locale' => $item['locale']], UrlGeneratorInterface::ABSOLUTE_PATH);
        }
        unset($item);

        return $this->json([
            'items' => $items,
            // Not a total: that would take the permission check of every record.
            'next' => $next,
            'offset' => $offset,
            'limit' => $limit,
        ]);
    }

    /**
     * A token for the current session: the page has the one of the session it was
     * opened in, which may have ended before the user saves.
     */
    #[Route('/token', name: 'token', methods: [Request::METHOD_GET])]
    public function token(AiAltConfigLoader $configLoader): JsonResponse
    {
        $this->denyUnlessBatchPageIsAllowed($configLoader->load());

        return $this->json([
            'token' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)
                ->getValue(),
        ]);
    }

    #[Route('/save', name: 'save', methods: [Request::METHOD_POST])]
    public function save(Request $request, ContentSource $contentSource, AltWriter $writer, AiAltConfigLoader $configLoader): JsonResponse
    {
        // Same gates as the batch page itself.
        $config = $configLoader->load();
        if (! $config->enabled || ! $config->allowsBatchPage($this->isGranted(...))) {
            return $this->error('not-allowed', 'The AI ALT batch page is disabled or not available to you.', Response::HTTP_FORBIDDEN);
        }

        try {
            $payload = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->error('invalid-request', 'Invalid JSON body.', Response::HTTP_BAD_REQUEST);
        }

        if (! is_array($payload)) {
            return $this->error('invalid-request', 'Invalid JSON body.', Response::HTTP_BAD_REQUEST);
        }

        $token = $request->headers->get('X-CSRF-Token') ?? ($payload['_csrf_token'] ?? null);
        if (! is_string($token) || ! $this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            return $this->error('invalid-token', 'Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $contentId = $payload['contentId'] ?? null;
        $field = $payload['field'] ?? null;
        $index = $payload['index'] ?? null;
        $locale = $payload['locale'] ?? null;
        $alt = $payload['alt'] ?? null;
        $filename = $payload['filename'] ?? null;

        if (! is_int($contentId) || ! is_string($field) || ! is_string($locale) || ! is_string($alt)
            || ($index !== null && ! is_int($index)) || ($filename !== null && ! is_string($filename))) {
            return $this->error('invalid-request', 'Missing or invalid parameters.', Response::HTTP_BAD_REQUEST);
        }

        // Checked before sanitising too: the regexes should not chew on megabytes.
        if (mb_strlen($alt) > AiAltConfig::MAX_LENGTH * 4) {
            return $this->error('invalid-length', 'The alt text is empty or too long.', Response::HTTP_BAD_REQUEST);
        }

        $alt = self::sanitiseAlt($alt);
        if ($alt === '' || mb_strlen($alt) > AiAltConfig::MAX_LENGTH) {
            return $this->error('invalid-length', 'The alt text is empty or too long.', Response::HTTP_BAD_REQUEST);
        }

        $content = $contentSource->find($contentId);
        if ($content === null) {
            return $this->error('not-found', 'Content not found.', Response::HTTP_NOT_FOUND);
        }

        if (! $config->isContentTypeAllowed((string) $content->getContentType())) {
            return $this->error('not-allowed', 'AI ALT is not enabled for this content type.', Response::HTTP_FORBIDDEN);
        }

        if (! $this->isGranted(ContentVoter::CONTENT_EDIT, $content)) {
            return $this->error('not-allowed', 'You are not allowed to edit this content.', Response::HTTP_FORBIDDEN);
        }

        try {
            $writer->write($content, $field, $index, $locale, $alt, $filename);
        } catch (AltAlreadyFilledException $e) {
            return $this->error('conflict', $e->getMessage(), Response::HTTP_CONFLICT);
        } catch (ImageNotFoundException $e) {
            return $this->error('not-found', $e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (RetryableException) {
            // Lock wait timeout or deadlock with another save of the same field.
            return $this->error('busy', 'The record is being saved by someone else, please try again.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->json(['status' => 'saved', 'alt' => $alt]);
    }

    /**
     * Removes markup but keeps literal `<` / `>` (strip_tags() would cut
     * "Price < 5 CZK" to "Price "). Output is escaped by Twig anyway.
     * Control characters are turned into spaces like any other whitespace.
     */
    public static function sanitiseAlt(string $alt): string
    {
        $withoutTags = preg_replace('#</?[a-z][^<>]*>|<!--.*?-->#isu', ' ', $alt) ?? '';

        return mb_trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $withoutTags) ?? '');
    }

    /**
     * Lets the user's other pages run during the scan: PHP runs one request of a session at a time.
     *
     * Closing the session is not enough, because whoever uses it afterwards opens it again. Symfony does at
     * the end of every request, to write the login back, and would so log a user in again who has logged out
     * in another tab in the meantime. The rest of this request gets a copy in memory instead, which nobody
     * stores.
     */
    private static function closeSession(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        $storage = new MockArraySessionStorage($session->getName());
        $storage->setId($session->getId());
        $copy = new Session($storage);
        $copy->replace($session->all());

        $session->save();
        $request->setSession($copy);
    }

    private function denyUnlessBatchPageIsAllowed(AiAltConfig $config): void
    {
        if (! $config->allowsBatchPage($this->isGranted(...))) {
            throw $this->createAccessDeniedException();
        }
    }

    private function canEdit(Content $content): bool
    {
        return $this->isGranted(ContentVoter::CONTENT_EDIT, $content);
    }

    private function uiLocale(): string
    {
        $user = $this->getUser();

        $locale = $user instanceof User ? $user->getLocale() : null;

        return $locale !== null && $locale !== '' ? $locale : 'en';
    }

    /**
     * @param string $code for the browser, which shows it in the user's language (SAVE_ERRORS in assets/batch.ts)
     * @param string $message for logs and other clients
     */
    private function error(string $code, string $message, int $status): JsonResponse
    {
        return $this->json(['status' => 'error', 'code' => $code, 'message' => $message], $status);
    }
}
