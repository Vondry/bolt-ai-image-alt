<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Tests\Bolt;

use Bolt\Entity\User;
use Bolt\Enum\UserStatus;
use Bolt\Repository\FieldRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * The list of the batch page through Bolt's kernel, with its firewall, voters, listeners and database, and
 * with PHP's own sessions.
 */
#[Group('bolt')]
final class BatchInBoltTest extends TestCase
{
    private const SESSION_ID = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6';

    private static string $directory;
    private static TestKernel $kernel;
    private EntityManagerInterface $entityManager;
    private int $fields = 0;

    public static function setUpBeforeClass(): void
    {
        self::$directory = TestKernel::createProject();
        file_put_contents(self::$directory . '/public/files/a.jpg', 'x');
        self::$kernel = new TestKernel('test', false);
    }

    public static function tearDownAfterClass(): void
    {
        self::$kernel->shutdown();
        TestKernel::removeProject();
    }

    protected function setUp(): void
    {
        self::assertFalse(headers_sent($file, $line), "PHP can't start a session any more, because of the output from {$file}:{$line}");
        self::$kernel->shutdown();
        self::$kernel->boot();
        $this->entityManager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        // Bolt does this on every request.
        FieldRepository::setEntityManager($this->entityManager);
        $schema = new SchemaTool($this->entityManager);
        $schema->dropDatabase();
        $schema->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        array_map(unlink(...), $this->sessionFiles());
        $this->logIn();
    }

    /**
     * PHP runs one request of a session at a time, so the user's other pages wait for as long as it is open.
     */
    public function testTheSessionStaysClosedDuringTheScan(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->page($id);
        }
        $states = [];
        $stored = null;
        $this->probe()->onQuestion = function () use (&$states, &$stored): void {
            $states[] = session_status();
            $stored ??= $this->sessions();
        };

        self::assertCount(3, $this->items($this->get('/bolt/ai-alt/missing')));

        self::assertSame([PHP_SESSION_NONE], array_values(array_unique($states)));
        self::assertNotNull($stored);
        self::assertSame($stored, $this->sessions(), 'nothing is written to it after the scan either');
    }

    /**
     * In another tab: the scan has begun with a login, but must not bring it back.
     */
    public function testALogoutDuringTheScanIsFinal(): void
    {
        $this->page(1);
        $this->probe()->onQuestion = function (): void {
            // What Bolt's logout does to the session.
            @unlink($this->sessionFile());
        };

        $response = $this->get('/bolt/ai-alt/missing');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $this->sessionCookies($response));
        self::assertSame([], $this->sessions());
        self::assertSame('/bolt/login', $this->get('/bolt/ai-alt/token')->headers->get('Location'));
    }

    public function testTheUserStaysLoggedInAfterTheScan(): void
    {
        $this->page(1);

        $response = $this->get('/bolt/ai-alt/missing');

        self::assertSame([], $this->sessionCookies($response));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertSame(Response::HTTP_OK, $this->get('/bolt/ai-alt/token')->getStatusCode());
    }

    /**
     * A site has thousands of records without a text after the installation.
     */
    public function testAPageOfTheListOnlyLoadsItsOwnRecords(): void
    {
        foreach (range(1, 6) as $id) {
            $this->page($id);
        }

        self::assertSame([3, 4], array_column($this->items($this->get('/bolt/ai-alt/missing?offset=2&limit=2')), 'contentId'));

        self::assertSame([3, 4], $this->probe()->records);
    }

    /**
     * Each block is a set, and Bolt has a query for each of them.
     */
    public function testNumberOfQueriesDoesNotGrowWithTheRecords(): void
    {
        $this->page(1);
        $this->queries();
        $this->get('/bolt/ai-alt/missing');
        $one = count($this->queries());

        foreach (range(2, 20) as $id) {
            $this->page($id);
        }
        $this->queries();
        self::assertCount(20, $this->items($this->get('/bolt/ai-alt/missing')));

        self::assertGreaterThan(0, $one);
        self::assertCount($one, $this->queries());
    }

    public function testTitlesAreThoseThatBoltMakes(): void
    {
        $this->page(1, [
            'cs' => 'O nás & <b>firma</b>',
            'en' => 'About us & <b>company</b>',
        ]);
        $this->page(2, [
            'en' => 'English only',
        ]);
        $this->person(3, 'Jan', 'Novák');

        self::assertSame(
            ['O nás & firma', 'English only', 'Jan Novák (3)'],
            array_column($this->items($this->get('/bolt/ai-alt/missing')), 'title')
        );
    }

    private function get(string $path): Response
    {
        // As in a new process: PHP keeps the id of the last request, and old versions of Symfony prefer it to the cookie.
        session_id('');

        return self::$kernel->handle(Request::create('http://localhost' . $path, cookies: [
            'PHPSESSID' => self::SESSION_ID,
        ]));
    }

    /**
     * @return list<array<mixed>>
     */
    private function items(Response $response): array
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), mb_substr(strip_tags((string) $response->getContent()), 0, 500));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['items']);

        return array_values(array_filter($data['items'], is_array(...)));
    }

    /**
     * A page whose image has no text, with two blocks.
     *
     * @param array<string, string> $titles
     */
    private function page(int $id, array $titles = ['cs' => 'Stránka']): void
    {
        $this->record($id, 'pages');
        $this->field($id, 'text', 'title', array_map(static fn (string $title): array => [$title], $titles));
        $blocks = $this->field($id, 'collection', 'blocks', ['cs' => []]);
        foreach (['One', 'Two'] as $text) {
            $block = $this->field($id, 'set', 'block', ['cs' => []], $blocks);
            $this->field($id, 'text', 'text', ['cs' => [$text]], $block);
        }
    }

    private function person(int $id, string $first, string $last): void
    {
        $this->record($id, 'people');
        $name = $this->field($id, 'set', 'name', ['cs' => []]);
        $this->field($id, 'text', 'first', ['cs' => [$first]], $name);
        $this->field($id, 'text', 'last', ['cs' => [$last]], $name);
    }

    private function record(int $id, string $contentType): void
    {
        $this->entityManager->getConnection()
            ->insert('bolt_content', [
                'id' => $id,
                'author_id' => 1,
                'content_type' => $contentType,
                'status' => 'published',
                'created_at' => '2026-01-01 00:00:00',
                'published_at' => '2026-01-01 00:00:00',
            ]);
        $this->field($id, 'slug', 'slug', ['cs' => ['record-' . $id]]);
        $this->field($id, 'image', 'image', ['cs' => ['filename' => 'a.jpg', 'alt' => '']]);
    }

    /**
     * @param array<string, array<array-key, mixed>> $valuesByLocale
     *
     * @return int the id of the field, for fields inside it
     */
    private function field(int $record, string $type, string $name, array $valuesByLocale, ?int $parent = null): int
    {
        $connection = $this->entityManager->getConnection();
        $connection->insert('bolt_field', [
            'id' => ++$this->fields,
            'content_id' => $record,
            'parent_id' => $parent,
            'name' => $name,
            'sortorder' => $this->fields,
            'type' => $type,
        ]);
        foreach ($valuesByLocale as $locale => $value) {
            $connection->insert('bolt_field_translation', [
                'translatable_id' => $this->fields,
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
                'locale' => $locale,
            ]);
        }

        return $this->fields;
    }

    /**
     * An editor with an English backend, in a session as the login leaves it.
     */
    private function logIn(): void
    {
        $user = new User();
        $user->setUsername('editor');
        $user->setDisplayName('Editor');
        $user->setEmail('editor@example.org');
        $user->setPassword('x');
        $user->setRoles(['ROLE_EDITOR']);
        $user->setStatus(UserStatus::ENABLED);
        $user->setLocale('en');
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        file_put_contents($this->sessionFile(), '_sf2_attributes|' . serialize([
            '_security_main' => serialize(new PostAuthenticationToken($user, 'main', $user->getRoles())),
            '_backend_locale' => 'en',
        ]));
        // As in the next request.
        $this->entityManager->clear();
    }

    private function sessionFile(): string
    {
        return self::$directory . '/var/sessions/sess_' . self::SESSION_ID;
    }

    /**
     * @return list<string>
     */
    private function sessionFiles(): array
    {
        $files = glob(self::$directory . '/var/sessions/sess_*');

        return $files === false ? [] : $files;
    }

    /**
     * @return array<string, string|false> contents of all stored sessions by file name
     */
    private function sessions(): array
    {
        $sessions = [];
        foreach ($this->sessionFiles() as $file) {
            $sessions[basename($file)] = file_get_contents($file);
        }

        return $sessions;
    }

    /**
     * @return list<string>
     */
    private function sessionCookies(Response $response): array
    {
        return array_values(array_map(
            strval(...),
            array_filter($response->headers->getCookies(), static fn (Cookie $cookie): bool => $cookie->getName() === 'PHPSESSID')
        ));
    }

    private function probe(): EditProbe
    {
        return $this->service(EditProbe::class, EditProbe::class);
    }

    /**
     * The statements since the last call.
     *
     * @return list<string>
     */
    private function queries(): array
    {
        $holder = $this->service('doctrine.debug_data_holder', DebugDataHolder::class);
        $queries = [];
        foreach ((array) ($holder->getData()['default'] ?? []) as $query) {
            if (is_array($query) && is_string($query['sql'] ?? null)) {
                $queries[] = $query['sql'];
            }
        }
        $holder->reset();

        return $queries;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $container = self::$kernel->getContainer()
            ->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $service = $container->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
