<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Tests\Menu;

use Knp\Menu\MenuFactory;
use Knp\Menu\MenuItem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Tomvondracek\AiAlt\AiAltConfig;
use Tomvondracek\AiAlt\AiAltConfigLoader;
use Tomvondracek\AiAlt\Menu\AiAltMenu;

final class AiAltMenuTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    private function menu(array $config, bool $granted): MenuItem
    {
        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')
            ->with('ROLE_EDITOR')
            ->willReturn($granted);

        return $this->build($config, $authorization);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function menuFor(string $role, array $config): MenuItem
    {
        $authorization = self::createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')
            ->willReturnCallback(static fn (mixed $attribute): bool => $attribute === $role);

        return $this->build($config, $authorization);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function build(array $config, AuthorizationCheckerInterface $authorization): MenuItem
    {
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')
            ->willReturn('/bolt/ai-alt/batch');

        $loader = self::createStub(AiAltConfigLoader::class);
        $loader->method('load')
            ->willReturn(AiAltConfig::fromArray($config));

        $menu = new MenuItem('root', new MenuFactory());
        (new AiAltMenu($urlGenerator, $authorization, $loader))->addItems($menu);

        return $menu;
    }

    public function testAddsBatchPageLink(): void
    {
        $item = $this->menu([], true)->getChild('AI ALT');

        self::assertNotNull($item);
        self::assertSame('/bolt/ai-alt/batch', $item->getUri());
        self::assertSame('fa-magic', $item->getExtra('icon'));
    }

    public function testHiddenWithoutPermission(): void
    {
        self::assertNull($this->menu([], false)->getChild('AI ALT'));
    }

    public function testFollowsAListOfRoles(): void
    {
        $config = [
            'permissions' => [
                'batch_page' => ['ROLE_ADMIN', 'ROLE_CHIEF_EDITOR'],
            ],
        ];

        self::assertNull($this->menuFor('ROLE_EDITOR', $config)->getChild('AI ALT'));
        self::assertNotNull($this->menuFor('ROLE_CHIEF_EDITOR', $config)->getChild('AI ALT'));
    }

    public function testHiddenWhenDisabled(): void
    {
        self::assertNull($this->menu(['enabled' => false], true)->getChild('AI ALT'));
    }
}
