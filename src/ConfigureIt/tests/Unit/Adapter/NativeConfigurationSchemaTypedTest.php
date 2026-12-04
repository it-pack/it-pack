<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\ConfigureIt\Adapter\FileReader;
use ItPack\ConfigureIt\Adapter\FileSource;
use ItPack\ConfigureIt\Adapter\JsonLoader;
use ItPack\ConfigureIt\Adapter\NativeConfigurationSchema;
use ItPack\ConfigureIt\Adapter\PhpLoader;
use ItPack\ConfigureIt\Adapter\Processor;
use ItPack\ConfigureIt\Core\ConfigurationGraph;
use ItPack\ConfigureIt\Core\ConfigurationNode;
use ItPack\ConfigureIt\Core\ConfigurationSnapshot;
use ItPack\ConfigureIt\Core\TypedSnapshot;
use ItPack\ConfigureIt\ValueObject\ValidationResultFactory;
use Nette\Schema\Expect;
use Tests\Support\Extension\VirtualFileSystem;

class NativeConfigurationSchemaTypedTest extends Unit
{
    use VirtualFileSystem;

    private string $dir;

    public function testEnumeratesScalarTypesFromNetteStructure(): void
    {
        $schema = new NativeConfigurationSchema(
            Expect::structure([
                'app' => Expect::structure([
                    'name' => Expect::string(),
                    'port' => Expect::int(),
                    'debug' => Expect::bool(),
                    'path' => Expect::string()->nullable(),
                    'count' => Expect::type('int|null'),
                    'items' => Expect::list()->nullable(),
                    'repeat' => Expect::type('?int')->nullable(),
                    'alias' => Expect::type('integer|null'),
                    'boolean' => Expect::type('?boolean'),
                    'array' => Expect::type('array|null'),
                    'union' => Expect::type('int|string|null'),
                    'extra' => Expect::mixed(),
                ]),
            ]),
            new Processor(),
            new ValidationResultFactory()
        );

        verify($schema->scalarTypes())->equals([
            'app.name' => 'string',
            'app.port' => 'int',
            'app.debug' => 'bool',
            'app.path' => '?string',
            'app.count' => '?int',
            'app.items' => '?list',
            'app.repeat' => '?int',
            'app.alias' => '?int',
            'app.boolean' => '?bool',
        ]);
    }

    /**
     * @dataProvider arrayValues
     * @param array<array-key, mixed>|null $value
     */
    public function testNullableArrayAcceptsEveryArrayShape(?array $value): void
    {
        $schema = new NativeConfigurationSchema(
            Expect::structure(['value' => Expect::type('array|null')]),
            new Processor(),
            new ValidationResultFactory(),
        );
        $graph = new ConfigurationGraph([new ConfigurationNode('value', $value, 'base', 10)]);

        verify($schema->validate($graph)->valid())->true();
        verify($schema->scalarTypes())->equals([]);
        verify(new TypedSnapshot(ConfigurationSnapshot::fromGraph($graph), $schema->scalarTypes())->get('value'))->equals($value);
    }

    /** @return array<string, array{array<array-key, mixed>|null}> */
    public function arrayValues(): array
    {
        return [
            'null' => [null],
            'empty' => [[]],
            'list' => [['a', 'b']],
            'map' => [['a' => 'b']],
        ];
    }

    public function testResolverMintsTypedSnapshotWhenSchemaDeclaresTypes(): void
    {
        $schema = new NativeConfigurationSchema(
            Expect::structure([
                'app' => Expect::structure([
                    'name' => Expect::string(),
                    'port' => Expect::int(),
                    'debug' => Expect::bool(),
                    'path' => Expect::string()->nullable(),
                ]),
            ])->otherItems(Expect::mixed())->castTo('array'),
            new Processor(),
            new ValidationResultFactory()
        );

        $resolver = \ItPack\ConfigureIt\Wiring\Configurations::builder()
            ->addReader(new FileReader())
            ->addSource(new FileSource($this->dir))
            ->addLoader(new PhpLoader())
            ->addLoader(new JsonLoader())
            ->withSchema($schema)
            ->build()
        ;

        $snapshot = $resolver->resolve();

        verify($snapshot->string('app.name'))->equals('svc');
        verify($snapshot->int('app.port'))->equals(8080);
        verify($snapshot->bool('app.debug'))->true();
        verify($snapshot->has('app.path'))->true();
        verify($snapshot->get('app.path'))->null();
        self::assertSame(['name' => 'svc', 'port' => 8080, 'debug' => true, 'path' => null], $snapshot->all()['app']);
    }

    protected function _before(): void
    {
        $this->dir = $this->vfsPath('/configure-it-typed-' . uniqid());
        mkdir($this->dir, 0o700, true);

        file_put_contents($this->dir . '/config.php', "<?php return ['app' => ['name' => 'svc', 'port' => 8080, 'debug' => true, 'path' => null]];");
        file_put_contents($this->dir . '/config.json', (string) json_encode(['app' => ['name' => 'svc', 'port' => 8080, 'debug' => true, 'path' => null]]));
    }

    protected function _after(): void
    {
        $files = array_values(array_filter(
            scandir($this->dir),
            static fn (string $file): bool => !in_array($file, ['.', '..'], true),
        ));

        foreach ($files as $file) {
            unlink($this->dir . '/' . $file);
        }

        rmdir($this->dir);
    }
}
