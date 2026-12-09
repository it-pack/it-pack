<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class InventoryCallableConsoleTest extends TestCase
{
    public function testExcludedComputedAliasPreventsEnumPromotionWithoutWriting(): void
    {
        $root = sys_get_temp_dir() . '/inventory-callable-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Order {\n public function status(bool \$open): string {\n"
            . "  \$status = 'new';\n  if (!\$open) { \$status = 'closed'; }\n  return \$status;\n }\n}\n";
        $excluded = '<?php class Original {} '
            . (Closure::class . '::fromCallable("class_" . "alias")->__invoke(Original::class, "Status");');
        $sdk = DisenchanterFactory::createWithScope(
            new DisenchantScope(),
            namePolicy: new NamePolicy(prefix: 'APP_'),
        )->build();
        self::assertStringContainsString('enum Status:', $sdk->rewrite($source, relativePath: 'source.php'));
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/excluded.php', $excluded);
        file_put_contents($root . '/settings.json', '{"version":1,"naming":{"prefix":"APP_"}}');

        try {
            [$exit] = ConsoleProcess::run($root, 'fix', '--config=settings.json', '--exclude=excluded.php', '.');
            self::assertSame(3, $exit);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));
            file_put_contents($root . '/excluded.php', '<?php class Original {}');
            [$safeExit, , $error] = ConsoleProcess::run(
                $root,
                'fix',
                '--config=settings.json',
                '--exclude=excluded.php',
                '.',
            );
            self::assertSame(0, $safeExit, $error);
            self::assertStringContainsString('enum Status:', (string) file_get_contents($root . '/source.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            unlink($root . '/excluded.php');
            rmdir($root);
        }
    }
}
