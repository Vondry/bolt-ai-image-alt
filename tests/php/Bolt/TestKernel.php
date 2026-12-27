<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Tests\Bolt;

use Bolt\Kernel;
use ComposerPackages\Types;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Bolt's own kernel on a copy of `project/`, with the extension where Composer would install it.
 */
final class TestKernel extends Kernel
{
    private static ?string $directory = null;

    /**
     * @return string the directory of the project
     */
    public static function createProject(): string
    {
        if (! class_exists(Types::class)) {
            require_once __DIR__ . '/ComposerPackages/Packages.php';
            require_once __DIR__ . '/ComposerPackages/Types.php';
        }

        $directory = sys_get_temp_dir() . '/ai-alt-bolt-' . bin2hex(random_bytes(4));
        $root = dirname(__DIR__, 3);
        $files = new Filesystem();
        $files->mirror(__DIR__ . '/project', $directory);
        $files->mkdir([$directory . '/var/sessions', $directory . '/vendor/tomvondracek', $directory . '/public/theme/test', $directory . '/public/files']);
        $files->symlink($root . '/vendor/bolt', $directory . '/vendor/bolt');
        $files->symlink($root, $directory . '/vendor/tomvondracek/bolt-ai-image-alt');

        // What `extensions:configure` copies.
        $files->copy($root . '/config/routes.yaml', $directory . '/config/routes/extension_bolt-ai-image-alt.yaml');
        $files->copy($root . '/config/services.yaml', $directory . '/config/packages/extension_bolt-ai-image-alt.yaml');

        return self::$directory = $directory;
    }

    public static function removeProject(): void
    {
        if (self::$directory !== null) {
            // Removes the links, not what they point to.
            (new Filesystem())->remove(self::$directory);
        }
    }

    public function getProjectDir(): string
    {
        return self::$directory ?? __DIR__ . '/project';
    }
}
