<?php

declare(strict_types=1);

namespace Tests\Integration;

use InvalidArgumentException;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanation;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\Support\ConsoleProcess;
use ValueError;

final class ConfigurationResolverTest extends TestCase
{
    private string $directory;

    public function testNamingAndDictionarySurviveResolution(): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"naming":{"prefix":"APP_","casing":"upper_snake"},'
                . '"dictionary":{"a.b":"DOT","d_612e62":"PREFIX","42":"NUMBER",'
                . '"":"EMPTY","a/b":"SLASH","\\u00e9":"ACCENT","active":"ENABLED"}}',
        );
        $result = $this->resolver()->resolve($this->directory, null);
        self::assertSame(['prefix' => 'APP_', 'casing' => 'upper_snake'], $result['values']['naming']);
        self::assertSame([
            'a.b' => 'DOT', 'd_612e62' => 'PREFIX', 42 => 'NUMBER', '' => 'EMPTY',
            'a/b' => 'SLASH', "\u{e9}" => 'ACCENT', 'active' => 'ENABLED',
        ], $result['values']['dictionary']);
        [$exit, , $error] = $this->execute('config:validate');
        self::assertSame(0, $exit, $error);
    }

    public function testDictionaryKeyAtByteLimitSurvivesResolution(): void
    {
        $key = str_repeat('a', 4096);
        file_put_contents($this->directory . '/disenchant.json', json_encode([
            'version' => 1, 'dictionary' => [$key => 'NAME'],
        ], JSON_THROW_ON_ERROR));

        self::assertSame([$key => 'NAME'], $this->resolver()->resolve($this->directory, null)['values']['dictionary']);
        [$exit, , $error] = $this->execute('config:validate');
        self::assertSame(0, $exit, $error);
    }

    public function testDictionaryKeyAboveByteLimitIsRejected(): void
    {
        file_put_contents($this->directory . '/disenchant.json', json_encode([
            'version' => 1, 'dictionary' => [str_repeat('a', 4097) => 'NAME'],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve($this->directory, null);
    }

    public function testScopeValuesSurviveResolution(): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"scope":{"excludeLiteralValues":["private_token"]}}',
        );
        $result = $this->resolver()->resolve($this->directory, null);
        self::assertSame(['excludeLiteralValues' => ['private_token']], $result['values']['scope']);
    }

    #[DataProvider('promotionSwitches')]
    #[\Codeception\Attribute\DataProvider('promotionSwitches')]
    public function testPromotionSwitchesResolveIndependently(string $field, string $other): void
    {
        file_put_contents($this->directory . '/disenchant.json', json_encode([
            'version' => 1, 'promotion' => [$field => false],
        ], JSON_THROW_ON_ERROR));
        $result = $this->resolver()->resolve($this->directory, null);
        $explanation = new ConfigurationExplanation($result['values'], $result['origins'])->jsonSerialize();

        self::assertIsArray($result['values']['promotion']);
        self::assertFalse($result['values']['promotion'][$field]);
        self::assertTrue($result['values']['promotion'][$other]);
        self::assertSame(['value' => false, 'origin' => 'file'], $explanation['promotion.' . $field]);
        self::assertSame(['value' => true, 'origin' => 'default'], $explanation['promotion.' . $other]);
    }

    /** @return array<string, array{string, string}> */
    public static function promotionSwitches(): array
    {
        return ['flag sets' => ['flagSets', 'backedEnums'], 'backed enums' => ['backedEnums', 'flagSets']];
    }

    public function testEmptyScopeObjectUsesDefaults(): void
    {
        file_put_contents($this->directory . '/disenchant.json', '{"version":1,"scope":{}}');
        $result = $this->resolver()->resolve($this->directory, null);
        $explanation = new ConfigurationExplanation($result['values'], $result['origins'])->jsonSerialize();

        self::assertArrayNotHasKey('scope', $result['values']);
        self::assertSame(['value' => '[redacted]', 'origin' => 'default'], $explanation['scope.includePaths']);
        self::assertSame(['value' => false, 'origin' => 'default'], $explanation['scope.ignoreTests']);
    }

    public function testExplicitEmptyScopeListsRetainFileOrigin(): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"scope":{"includePaths":[],"excludeLiteralValues":[]}}',
        );
        $result = $this->resolver()->resolve($this->directory, null);

        self::assertSame(['includePaths' => [], 'excludeLiteralValues' => []], $result['values']['scope']);
        self::assertSame('file', $result['origins']['scope.includePaths']);
        self::assertSame('file', $result['origins']['scope.excludeLiteralValues']);
    }

    public function testExecutableExplainsEmptyScopeLikeOmittedScope(): void
    {
        file_put_contents($this->directory . '/disenchant.json', '{"version":1}');
        [$defaultExit, $defaultOutput, $defaultError] = $this->execute('config:explain', ['--format=json']);
        file_put_contents($this->directory . '/disenchant.json', '{"version":1,"scope":{}}');
        [$emptyExit, $emptyOutput, $emptyError] = $this->execute('config:explain', ['--format=json']);

        self::assertSame(0, $defaultExit, $defaultError);
        self::assertSame(0, $emptyExit, $emptyError);
        self::assertSame($defaultOutput, $emptyOutput);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/disenchant-config-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testDefaultsEnvironmentAndExplicitCli(): void
    {
        $result = $this->resolver()->resolve(
            $this->directory,
            null,
            ['DISENCHANT_MIN_OCCURRENCES' => '3', 'DISENCHANT_VERIFY_SYNTAX' => 'false'],
            [],
            [],
        );
        self::assertSame([], $result['values']['paths']);
        self::assertSame([], $result['values']['exclude']);
        self::assertSame(3, $result['values']['minOccurrences']);
        self::assertSame('cli', $result['origins']['paths']);
        self::assertSame('environment', $result['origins']['verification.syntax']);
        self::assertSame('default', $result['origins']['output.format']);
    }

    public function testDefaultPathIsNormalizedWhenInvocationDirectoryHasTrailingSlash(): void
    {
        $result = $this->resolver()->resolve($this->directory . '/', null);
        self::assertSame([$this->directory . '/src'], $result['values']['paths']);
        self::assertSame('default', $result['origins']['paths']);
    }

    #[DataProvider('configuredFindingLimits')]
    #[\Codeception\Attribute\DataProvider('configuredFindingLimits')]
    public function testFindingLimitEndToEnd(?int $limit, int $exitExpected, int $findingsExpected): void
    {
        $source = '<?php class Example { function a() { return "private_token"; } '
            . 'function b() { return "private_token"; } }';
        file_put_contents($this->directory . '/source.php', $source);
        $output = $limit === null ? ['format' => 'json'] : ['format' => 'json', 'maxFindings' => $limit];
        file_put_contents($this->directory . '/disenchant.json', json_encode([
            'version' => 1, 'paths' => ['source.php'], 'output' => $output,
        ], JSON_THROW_ON_ERROR));
        $resolved = $this->resolver()->resolve($this->directory, null);
        self::assertIsArray($resolved['values']['output']);
        self::assertSame($limit ?? 10000, $resolved['values']['output']['maxFindings']);
        self::assertSame($limit === null ? 'default' : 'file', $resolved['origins']['output.maxFindings']);
        self::assertSame('default', $resolved['origins']['output.includeSourceDetails']);
        [$exit, $stdout, $stderr] = $this->execute('detect', ['--format=json']);
        self::assertSame($exitExpected, $exit, $stderr);
        $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame($exitExpected === 0, $report['complete']);
        self::assertIsArray($report['findings']);
        self::assertCount($findingsExpected, $report['findings']);
        self::assertStringNotContainsString('private_token', $stdout . $stderr);
        self::assertStringNotContainsString($this->directory, $stdout . $stderr);
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));
        [$exit, $explanation] = $this->execute('config:explain', ['--format=json']);
        self::assertSame(0, $exit);
        $data = json_decode($explanation, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['configuration']);
        self::assertSame(
            ['value' => $limit ?? 10000, 'origin' => $limit === null ? 'default' : 'file'],
            $data['configuration']['output.maxFindings'],
        );
        self::assertSame(
            ['value' => 1000, 'origin' => 'default'],
            $data['configuration']['output.maxDiagnostics'],
        );
        self::assertSame(
            ['value' => 10000, 'origin' => 'default'],
            $data['configuration']['output.maxRecorderEvents'],
        );
    }

    /** @return array<string, array{?int, int, int}> */
    public static function configuredFindingLimits(): array
    {
        return ['default' => [null, 0, 2], 'exact' => [2, 0, 2], 'exceeded' => [1, 3, 0]];
    }

    #[DataProvider('reportLimits')]
    #[\Codeception\Attribute\DataProvider('reportLimits')]
    public function testConfiguredReportLimit(int $limit, string $format, int $expected): void
    {
        file_put_contents($this->directory . '/disenchant.json', json_encode([
            'version' => 1, 'output' => ['maxReportBytes' => $limit],
        ], JSON_THROW_ON_ERROR));
        $resolved = $this->resolver()->resolve($this->directory, null);
        self::assertIsArray($resolved['values']['output']);
        self::assertSame($limit, $resolved['values']['output']['maxReportBytes']);
        self::assertSame('file', $resolved['origins']['output.maxReportBytes']);
        [$exit, $stdout, $stderr] = $this->execute('config:explain', ['--format=' . $format]);
        self::assertSame($expected, $exit);
        if ($expected === 3) {
            self::assertSame('', $stdout);
            self::assertSame("The report exceeds the allowed size.\n", $stderr);
        } else {
            self::assertStringContainsString('output.maxReportBytes', $stdout);
            self::assertSame('', $stderr);
        }
    }

    /** @return array<string, array{int, string, int}> */
    public static function reportLimits(): array
    {
        return ['minimum text' => [1, 'text', 3], 'minimum json' => [1, 'json', 3],
            'maximum text' => [67108864, 'text', 0], 'maximum json' => [67108864, 'json', 0]];
    }

    #[DataProvider('configuredReportBoundaryCases')]
    #[\Codeception\Attribute\DataProvider('configuredReportBoundaryCases')]
    public function testConfiguredReportBoundary(int $limit, int $exitExpected): void
    {
        file_put_contents($this->directory . '/disenchant.json', json_encode([
            'version' => 1, 'output' => ['maxReportBytes' => $limit],
        ], JSON_THROW_ON_ERROR));
        [$exit, $stdout, $stderr] = $this->execute('config:validate', ['--format=text']);
        self::assertSame($exitExpected, $exit);
        self::assertSame($exitExpected === 0 ? "config:validate: success\n" : '', $stdout);
        self::assertSame($exitExpected === 0 ? '' : "The report exceeds the allowed size.\n", $stderr);
    }

    /** @return array<string, array{int, int}> */
    public static function configuredReportBoundaryCases(): array
    {
        return ['below' => [25, 0], 'exact' => [24, 0], 'above' => [23, 3]];
    }

    public function testDetectionFailureUsesResolvedReportLimit(): void
    {
        file_put_contents($this->directory . '/disenchant.json', '{"version":1,"output":{"maxReportBytes":1}}');
        [$exit, $stdout, $stderr] = $this->execute('detect', ['--format=json']);
        self::assertSame(3, $exit);
        self::assertSame('', $stdout);
        self::assertSame("The report exceeds the allowed size.\n", $stderr);
    }

    public function testDefaultAndFileFieldProvenanceMatrix(): void
    {
        $resolver = $this->resolver();
        $defaults = $resolver->resolve($this->directory, null);
        $expected = [
            'version' => [1, 1],
            'paths' => [[$this->directory . '/src'], [$this->directory . '/app']],
            'exclude' => [[], ['cache/**']],
            'minOccurrences' => [1, 4],
            'promotion.fqcn' => [false, true],
            'output.format' => ['text', 'json'],
            'output.includeSourceDetails' => [false, true],
            'verification.syntax' => [false, true],
            'semconv.enabled' => [false, true],
            'semconv.path' => [null, $this->directory . '/registry.php'],
        ];
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["app"],"exclude":["cache/**"],"minOccurrences":4,'
                . '"promotion":{"fqcn":true},"output":{"format":"json","includeSourceDetails":true},'
                . '"verification":{"syntax":true},"semconv":{"enabled":true,"path":"registry.php"}}',
        );
        $file = $resolver->resolve($this->directory, null);
        foreach ($expected as $field => [$defaultValue, $fileValue]) {
            $parts = explode('.', $field);
            $default = $defaults['values'];
            $configured = $file['values'];
            foreach ($parts as $part) {
                self::assertIsArray($default);
                self::assertIsArray($configured);
                $default = $default[$part];
                $configured = $configured[$part];
            }
            self::assertSame($defaultValue, $default, $field);
            self::assertSame($fileValue, $configured, $field);
            self::assertSame('default', $defaults['origins'][$field], $field);
            self::assertSame('file', $file['origins'][$field], $field);
        }
    }

    /** @param array<string, array<string, bool|string>> $fields */
    #[DataProvider('nestedFields')]
    #[\Codeception\Attribute\DataProvider('nestedFields')]
    public function testNestedFileFieldsKeepSiblingDefaultsAndOrigins(array $fields): void
    {
        $resolver = $this->resolver();
        file_put_contents(
            $this->directory . '/disenchant.json',
            json_encode(['version' => 1] + $fields, JSON_THROW_ON_ERROR),
        );
        $result = $resolver->resolve($this->directory, null);
        foreach ([
            'output.format' => 'text',
            'output.includeSourceDetails' => false,
            'semconv.enabled' => false,
            'semconv.path' => null,
        ] as $field => $default) {
            [$section, $name] = explode('.', $field);
            $present = array_key_exists($name, $fields[$section] ?? []);
            $value = $fields[$section][$name] ?? $default;
            if ($field === 'semconv.path' && $present) {
                $value = $this->directory . '/registry.php';
            }
            self::assertIsArray($result['values'][$section]);
            self::assertSame($value, $result['values'][$section][$name], $field);
            self::assertSame($present ? 'file' : 'default', $result['origins'][$field], $field);
        }
    }

    /** @return array<string, array{array<string, array<string, bool|string>>}> */
    public static function nestedFields(): array
    {
        return [
            'output format' => [['output' => ['format' => 'json']]],
            'output source details' => [['output' => ['includeSourceDetails' => true]]],
            'semconv enabled' => [['semconv' => ['enabled' => true]]],
            'semconv path' => [['semconv' => ['path' => 'registry.php']]],
        ];
    }

    public function testExplicitFileFalsyFieldsRetainFileProvenance(): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"promotion":{"fqcn":false},"output":{"includeSourceDetails":false},'
                . '"verification":{"syntax":false},"semconv":{"enabled":false,"path":null}}',
        );
        $result = $this->resolver()->resolve($this->directory, null);
        foreach ([
            'promotion.fqcn' => false,
            'output.includeSourceDetails' => false,
            'verification.syntax' => false,
            'semconv.enabled' => false,
            'semconv.path' => null,
        ] as $field => $value) {
            [$section, $name] = explode('.', $field);
            self::assertIsArray($result['values'][$section]);
            self::assertSame($value, $result['values'][$section][$name], $field);
            self::assertSame('file', $result['origins'][$field], $field);
        }
        self::assertSame('default', $result['origins']['output.format']);
    }

    #[DataProvider('unsafeDirectorySuffixes')]
    #[\Codeception\Attribute\DataProvider('unsafeDirectorySuffixes')]
    public function testInvocationDirectoryMustBeSafeEvenWhenPathsAreOverridden(string $suffix): void
    {
        try {
            $this->resolver()->resolve($this->directory . $suffix, null, paths: []);
            self::fail('Expected invalid configuration.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertSame('Invalid configuration.', $invalidArgumentException->getMessage());
        }
    }

    /** @return array<string, array{string}> */
    public static function unsafeDirectorySuffixes(): array
    {
        return ['newline' => ["\n"], 'colon' => [':'], 'backslash' => ['\\'], 'invalid utf8' => ["\xff"]];
    }

    public function testDefaultPathLengthIncludesInvocationDirectory(): void
    {
        $directory = '/' . str_repeat('a', 4092);
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve($directory, null, paths: []);
    }

    public function testExplanationRedactsPaths(): void
    {
        $result = $this->resolver()->resolve($this->directory, null, paths: ['secret-value']);
        $json = json_encode(new ConfigurationExplanation($result['values'], $result['origins']), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret-value', $json);
        self::assertStringNotContainsString($this->directory, $json);
        self::assertStringContainsString('"origin":"cli"', $json);
    }

    public function testExplicitMissingFileFailsWithoutOpening(): void
    {
        $this->expectException(RuntimeException::class);
        $this->resolver()->resolve($this->directory, 'missing.json');
    }

    public function testDiscoveredFileIsResolved(): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["app"],"minOccurrences":2,"verification":{"syntax":true},'
                . '"output":{},"exclude":["vendor/**"]}',
        );
        $result = $this->resolver()->resolve(
            $this->directory,
            null,
            ['DISENCHANT_MIN_OCCURRENCES' => '4'],
            [],
        );
        self::assertSame([], $result['values']['paths']);
        self::assertSame(['vendor/**'], $result['values']['exclude']);
        self::assertSame(4, $result['values']['minOccurrences']);
        self::assertIsArray($result['values']['verification']);
        self::assertIsArray($result['values']['output']);
        self::assertTrue($result['values']['verification']['syntax']);
        self::assertSame('text', $result['values']['output']['format']);
        self::assertSame('file', $result['origins']['verification.syntax']);
        self::assertSame('environment', $result['origins']['minOccurrences']);
        self::assertSame('cli', $result['origins']['paths']);
    }

    public function testLayerPrecedenceAndExplicitFalsyValues(): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["file"],"exclude":["vendor/**"],"minOccurrences":7,'
                . '"promotion":{"fqcn":false},"verification":{"syntax":true},"semconv":{"path":null}}',
        );
        $resolver = $this->resolver();
        $file = $resolver->resolve($this->directory, null);
        self::assertSame([$this->directory . '/file'], $file['values']['paths']);
        self::assertSame(['vendor/**'], $file['values']['exclude']);
        self::assertSame(7, $file['values']['minOccurrences']);
        self::assertSame('file', $file['origins']['promotion.fqcn']);
        self::assertSame('file', $file['origins']['semconv.path']);
        self::assertIsArray($file['values']['semconv']);
        self::assertNull($file['values']['semconv']['path']);

        $mixed = $resolver->resolve(
            $this->directory,
            null,
            ['DISENCHANT_MIN_OCCURRENCES' => '1', 'DISENCHANT_VERIFY_SYNTAX' => 'false'],
            ['cli'],
            [],
        );
        self::assertSame([$this->directory . '/cli'], $mixed['values']['paths']);
        self::assertSame([], $mixed['values']['exclude']);
        self::assertSame(1, $mixed['values']['minOccurrences']);
        self::assertIsArray($mixed['values']['verification']);
        self::assertFalse($mixed['values']['verification']['syntax']);
        self::assertSame('cli', $mixed['origins']['paths']);
        self::assertSame('cli', $mixed['origins']['exclude']);
        self::assertSame('environment', $mixed['origins']['minOccurrences']);
        self::assertSame('environment', $mixed['origins']['verification.syntax']);
        self::assertSame('default', $mixed['origins']['output.format']);
    }

    /**
     * @param list<string>|null $paths
     * @param list<string>|null $excludes
     * @param list<string> $expectedPaths
     * @param list<string> $expectedExcludes
     */
    #[DataProvider('overridePairs')]
    #[\Codeception\Attribute\DataProvider('overridePairs')]
    public function testApplicableOverridePairsAndOmittedSiblings(
        ?array $paths,
        ?array $excludes,
        array $expectedPaths,
        array $expectedExcludes,
        string $pathOrigin,
        string $excludeOrigin,
    ): void {
        $resolver = $this->resolver();
        $environment = ['DISENCHANT_MIN_OCCURRENCES' => '8', 'DISENCHANT_VERIFY_SYNTAX' => 'true'];
        $result = $resolver->resolve($this->directory, null, $environment, ['cli.php'], ['cli/**']);
        self::assertSame(8, $result['values']['minOccurrences']);
        self::assertSame('environment', $result['origins']['minOccurrences']);
        self::assertIsArray($result['values']['verification']);
        self::assertTrue($result['values']['verification']['syntax']);
        self::assertSame('environment', $result['origins']['verification.syntax']);
        self::assertSame([$this->directory . '/cli.php'], $result['values']['paths']);
        self::assertSame(['cli/**'], $result['values']['exclude']);
        self::assertSame('cli', $result['origins']['paths']);
        self::assertSame('cli', $result['origins']['exclude']);

        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["file.php"],"exclude":["file/**"],"minOccurrences":4,'
                . '"verification":{"syntax":true},"output":{"format":"json"}}',
        );
        $result = $resolver->resolve(
            $this->directory,
            null,
            ['DISENCHANT_MIN_OCCURRENCES' => '1', 'DISENCHANT_VERIFY_SYNTAX' => 'false'],
            $paths,
            $excludes,
        );
        self::assertSame(
            array_map(fn (string $path): string => $this->directory . '/' . $path, $expectedPaths),
            $result['values']['paths'],
        );
        self::assertSame($expectedExcludes, $result['values']['exclude']);
        self::assertSame($pathOrigin, $result['origins']['paths']);
        self::assertSame($excludeOrigin, $result['origins']['exclude']);
        self::assertSame(1, $result['values']['minOccurrences']);
        self::assertSame('environment', $result['origins']['minOccurrences']);
        self::assertIsArray($result['values']['verification']);
        self::assertFalse($result['values']['verification']['syntax']);
        self::assertSame('environment', $result['origins']['verification.syntax']);
        self::assertIsArray($result['values']['output']);
        self::assertSame('json', $result['values']['output']['format']);
        self::assertSame('file', $result['origins']['output.format']);
        self::assertFalse($result['values']['output']['includeSourceDetails']);
        self::assertSame('default', $result['origins']['output.includeSourceDetails']);
    }

    /** @return array<string, array{?list<string>, ?list<string>, list<string>, list<string>, string, string}> */
    public static function overridePairs(): array
    {
        return [
            'file defaults' => [null, null, ['file.php'], ['file/**'], 'file', 'file'],
            'cli path' => [['cli.php'], null, ['cli.php'], ['file/**'], 'cli', 'file'],
            'empty cli exclusions' => [null, [], ['file.php'], [], 'file', 'cli'],
            'empty cli paths' => [[], ['cli/**'], [], ['cli/**'], 'cli', 'cli'],
        ];
    }

    public function testExecutableMixedSourcesAndFormatOverride(): void
    {
        $source = '<?php class Example { public function value(): string { return "private_token"; } }';
        file_put_contents($this->directory . '/source.php', $source);
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["missing.php"],"exclude":["source.php"],"minOccurrences":2,'
                . '"verification":{"syntax":true},"output":{"format":"text"}}',
        );
        $environment = ['DISENCHANT_MIN_OCCURRENCES' => '1', 'DISENCHANT_VERIFY_SYNTAX' => 'false'];
        [$exit, $output, $error] = $this->execute(
            'detect',
            ['--format=json', '--exclude=other.php', 'source.php'],
            $environment,
        );
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('success', $result['status']);
        self::assertNotEmpty($result['findings']);
        self::assertStringNotContainsString('private_token', $output);
        self::assertStringNotContainsString($this->directory, $output);
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));

        [$exit, $output, $error] = $this->execute('config:explain', ['--format=json'], $environment);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        $explanation = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($explanation);
        self::assertIsArray($explanation['configuration']);
        self::assertSame(['value' => 1, 'origin' => 'environment'], $explanation['configuration']['minOccurrences']);
        self::assertSame(
            ['value' => false, 'origin' => 'environment'],
            $explanation['configuration']['verification.syntax'],
        );
        self::assertSame(['value' => 'json', 'origin' => 'cli'], $explanation['configuration']['output.format']);
        self::assertSame(['value' => false, 'origin' => 'default'], $explanation['configuration']['promotion.fqcn']);
        self::assertStringNotContainsString($this->directory, $output);
        self::assertStringNotContainsString('missing.php', $output);

        [$exit, $output, $error] = $this->execute('config:explain', [], $environment);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        self::assertStringContainsString('output.format: "text" (file)', $output);
    }

    public function testFileEmptyListsReplaceDefaultsAndCliPathsUseInvocationDirectory(): void
    {
        mkdir($this->directory . '/nested');
        try {
            file_put_contents($this->directory . '/nested/settings.json', '{"version":1,"paths":[],"exclude":[]}');
            $resolver = $this->resolver();
            $file = $resolver->resolve($this->directory, 'nested/settings.json');
            self::assertSame([], $file['values']['paths']);
            self::assertSame([], $file['values']['exclude']);
            self::assertSame('file', $file['origins']['paths']);
            self::assertSame('file', $file['origins']['exclude']);
            $cli = $resolver->resolve($this->directory, 'nested/settings.json', paths: ['src']);
            self::assertSame([$this->directory . '/src'], $cli['values']['paths']);
            self::assertSame('cli', $cli['origins']['paths']);
        } finally {
            unlink($this->directory . '/nested/settings.json');
            rmdir($this->directory . '/nested');
        }
    }

    public function testTrueEnvironmentSyntaxOverridesFalseFileWithProvenance(): void
    {
        $resolver = $this->resolver();
        $default = $resolver->resolve($this->directory, null);
        self::assertIsArray($default['values']['verification']);
        self::assertFalse($default['values']['verification']['syntax']);
        self::assertSame('default', $default['origins']['verification.syntax']);

        file_put_contents($this->directory . '/disenchant.json', '{"version":1,"verification":{"syntax":false}}');
        $file = $resolver->resolve($this->directory, null);
        self::assertIsArray($file['values']['verification']);
        self::assertFalse($file['values']['verification']['syntax']);
        self::assertSame('file', $file['origins']['verification.syntax']);

        $environment = ['DISENCHANT_VERIFY_SYNTAX' => 'true'];
        $overridden = $resolver->resolve($this->directory, null, $environment);
        self::assertIsArray($overridden['values']['verification']);
        self::assertTrue($overridden['values']['verification']['syntax']);
        self::assertSame('environment', $overridden['origins']['verification.syntax']);

        [$exit, $output, $error] = $this->execute('config:explain');
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        self::assertStringContainsString('verification.syntax: false (file)', $output);

        [$exit, $output, $error] = $this->execute('config:explain', [], $environment);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        self::assertStringContainsString('verification.syntax: true (environment)', $output);
        self::assertStringNotContainsString($this->directory, $output . $error);
    }

    public function testEnvironmentOccurrenceThresholdOverridesFileDuringDetection(): void
    {
        $source = '<?php class Example { public function value(): string { return "private_token"; } }';
        file_put_contents($this->directory . '/source.php', $source);
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["source.php"],"minOccurrences":2,"output":{"format":"json"}}',
        );

        $resolver = $this->resolver();
        $file = $resolver->resolve($this->directory, null);
        self::assertSame(2, $file['values']['minOccurrences']);
        self::assertSame('file', $file['origins']['minOccurrences']);
        $environment = ['DISENCHANT_MIN_OCCURRENCES' => '1'];
        $override = $resolver->resolve($this->directory, null, $environment);
        self::assertSame(1, $override['values']['minOccurrences']);
        self::assertSame('environment', $override['origins']['minOccurrences']);

        [$exit, $output, $error] = $this->execute('detect', ['--format=json']);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        $fileResult = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($fileResult);
        self::assertSame([], $fileResult['findings']);

        [$exit, $output, $error] = $this->execute('detect', ['--format=json'], $environment);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        $overrideResult = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($overrideResult);
        self::assertIsArray($overrideResult['findings']);
        self::assertNotEmpty($overrideResult['findings']);
        self::assertStringNotContainsString('private_token', $output . $error);
        self::assertStringNotContainsString($this->directory, $output . $error);
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));

        [$exit, $output, $error] = $this->execute('config:explain', ['--format=json'], $environment);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        $explanation = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($explanation);
        self::assertIsArray($explanation['configuration']);
        self::assertSame(['value' => 1, 'origin' => 'environment'], $explanation['configuration']['minOccurrences']);
        self::assertStringNotContainsString($this->directory, $output . $error);
    }

    public function testFalseEnvironmentSyntaxOverridesTrueFileDuringDetection(): void
    {
        $source = '<?php class Example { public function value(): string { return "private_token"; } }';
        file_put_contents($this->directory . '/source.php', $source);
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["source.php"],"minOccurrences":1,'
                . '"verification":{"syntax":true},"output":{"format":"json"}}',
        );

        [$exit, $output, $error] = $this->execute('detect');
        self::assertSame(2, $exit, $output . $error);
        self::assertStringContainsString('The configuration is invalid.', $output . $error);
        self::assertStringNotContainsString('private_token', $output . $error);
        self::assertStringNotContainsString($this->directory, $output . $error);
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));

        $environment = ['DISENCHANT_VERIFY_SYNTAX' => 'false'];
        [$exit, $output, $error] = $this->execute('detect', ['--format=json'], $environment);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('success', $result['status']);
        self::assertNotEmpty($result['findings']);
        self::assertStringNotContainsString('private_token', $output . $error);
        self::assertStringNotContainsString($this->directory, $output . $error);
        self::assertSame($source, file_get_contents($this->directory . '/source.php'));

        [$exit, $output, $error] = $this->execute('config:explain', ['--format=json'], $environment);
        self::assertSame(0, $exit, $error);
        self::assertSame('', $error);
        $explanation = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($explanation);
        self::assertIsArray($explanation['configuration']);
        self::assertSame(
            ['value' => false, 'origin' => 'environment'],
            $explanation['configuration']['verification.syntax'],
        );
        self::assertStringNotContainsString($this->directory, $output . $error);
    }

    /** @param array<string, string> $environment */
    #[DataProvider('invalidEnvironments')]
    #[\Codeception\Attribute\DataProvider('invalidEnvironments')]
    public function testEnvironmentRejectsInvalidValuesAndUnknownNamesWithoutDisclosure(array $environment): void
    {
        try {
            $this->resolver()->resolve($this->directory, null, $environment);
            self::fail('Expected invalid environment.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertSame('Invalid configuration.', $invalidArgumentException->getMessage());
        }
    }

    /** @return array<string, array{array<string, string>}> */
    public static function invalidEnvironments(): array
    {
        return [
            'zero' => [['DISENCHANT_MIN_OCCURRENCES' => '0']],
            'leading zero' => [['DISENCHANT_MIN_OCCURRENCES' => '01']],
            'too large' => [['DISENCHANT_MIN_OCCURRENCES' => '1000000']],
            'newline' => [['DISENCHANT_MIN_OCCURRENCES' => "2\nSECRET=payload"]],
            'uppercase boolean' => [['DISENCHANT_VERIFY_SYNTAX' => 'TRUE']],
            'empty boolean' => [['DISENCHANT_VERIFY_SYNTAX' => '']],
            'unknown name' => [['SECRET_NAME' => 'secret-payload']],
        ];
    }

    public function testExplicitFilePathsResolveFromFileDirectory(): void
    {
        mkdir($this->directory . '/nested');
        try {
            file_put_contents(
                $this->directory . '/nested/settings.json',
                '{"version":1,"paths":["src"],"semconv":{"path":"registry.php"}}',
            );
            $result = $this->resolver()->resolve($this->directory, 'nested/settings.json');
            self::assertSame([$this->directory . '/nested/src'], $result['values']['paths']);
            self::assertIsArray($result['values']['semconv']);
            self::assertSame($this->directory . '/nested/registry.php', $result['values']['semconv']['path']);
            self::assertSame('file', $result['origins']['paths']);
        } finally {
            unlink($this->directory . '/nested/settings.json');
            rmdir($this->directory . '/nested');
        }
    }

    public function testInvalidFileDoesNotLeakPayload(): void
    {
        file_put_contents($this->directory . '/disenchant.json', '{"version":1,"secret-payload":42}');
        try {
            $this->resolver()->resolve($this->directory, null);
            self::fail('Expected rejection.');
        } catch (ValueError $valueError) {
            self::assertStringNotContainsString('secret-payload', $valueError->getMessage());
        }
    }

    public function testNormalizesDotComponentsWithoutFilesystemResolution(): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["./src/.","."],"exclude":["./vendor/**","."],'
                . '"semconv":{"path":"./registry.php"}}',
        );
        $result = $this->resolver()->resolve($this->directory, null);
        self::assertSame([$this->directory . '/src', $this->directory], $result['values']['paths']);
        self::assertSame(['vendor/**', '.'], $result['values']['exclude']);
        self::assertIsArray($result['values']['semconv']);
        self::assertSame($this->directory . '/registry.php', $result['values']['semconv']['path']);
        $result = $this->resolver()->resolve(
            $this->directory,
            null,
            paths: ['./src', '.'],
            excludes: ['./tests/?oo'],
        );
        self::assertSame([$this->directory . '/src', $this->directory], $result['values']['paths']);
        self::assertSame(['tests/?oo'], $result['values']['exclude']);
    }

    /** @param array<string, array<string, string>|list<string>> $fields */
    #[DataProvider('unsafeFileFields')]
    #[\Codeception\Attribute\DataProvider('unsafeFileFields')]
    public function testRejectsUnsafeFilePathsBeforeCliOverrides(array $fields): void
    {
        file_put_contents(
            $this->directory . '/disenchant.json',
            json_encode(['version' => 1] + $fields, JSON_THROW_ON_ERROR),
        );
        try {
            $this->resolver()->resolve($this->directory, null, paths: ['src'], excludes: []);
            self::fail('Expected invalid configuration.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertSame('Invalid configuration.', $invalidArgumentException->getMessage());
        }
        [$exit] = $this->execute('config:validate');
        self::assertSame(2, $exit);
    }

    /** @return array<string, array{array<string, array<string, string>|list<string>>}> */
    public static function unsafeFileFields(): array
    {
        return [
            'parent path' => [['paths' => ['../secret']]],
            'nested parent path' => [['paths' => ['src/../secret']]],
            'colon path' => [['paths' => ['src:secret']]],
            'backslash path' => [['paths' => ['src\\secret']]],
            'exclusion character class' => [['exclude' => ['vendor/[ab]']]],
            'parent exclusion' => [['exclude' => ['../vendor']]],
            'semconv parent path' => [['semconv' => ['path' => 'src/../registry.php']]],
        ];
    }

    #[DataProvider('schemaInvalidFiles')]
    #[\Codeception\Attribute\DataProvider('schemaInvalidFiles')]
    public function testRejectsSchemaInvalidFileBeforeHigherPrecedenceOverrides(string $json): void
    {
        $source = $this->directory . '/source.php';
        $contents = '<?php $token = "unchanged";';
        file_put_contents($source, $contents);
        file_put_contents($this->directory . '/disenchant.json', $json);
        try {
            $this->resolver()->resolve(
                $this->directory,
                null,
                ['DISENCHANT_MIN_OCCURRENCES' => '2', 'DISENCHANT_VERIFY_SYNTAX' => 'false'],
                ['source.php'],
                [],
            );
            self::fail('Expected invalid configuration.');
        } catch (ValueError $valueError) {
            self::assertSame('Invalid configuration.', $valueError->getMessage());
        }
        self::assertSame($contents, file_get_contents($source));
    }

    /** @return array<string, array{string}> */
    public static function schemaInvalidFiles(): array
    {
        return [
            'paths object' => ['{"version":1,"paths":{},"exclude":[]}'],
            'exclude object' => ['{"version":1,"paths":["src"],"exclude":{}}'],
            'threshold string' => ['{"version":1,"minOccurrences":"secret-payload"}'],
            'finding limit zero' => ['{"version":1,"output":{"maxFindings":0}}'],
            'report limit zero' => ['{"version":1,"output":{"maxReportBytes":0}}'],
            'report limit too large' => ['{"version":1,"output":{"maxReportBytes":67108865}}'],
            'report limit string' => ['{"version":1,"output":{"maxReportBytes":"secret-payload"}}'],
            'report limit null' => ['{"version":1,"output":{"maxReportBytes":null}}'],
            'report limit fractional' => ['{"version":1,"output":{"maxReportBytes":1.5}}'],
            'finding limit too large' => ['{"version":1,"output":{"maxFindings":10001}}'],
            'finding limit string' => ['{"version":1,"output":{"maxFindings":"secret-payload"}}'],
            'finding limit null' => ['{"version":1,"output":{"maxFindings":null}}'],
            'finding limit fractional' => ['{"version":1,"output":{"maxFindings":1.5}}'],
            'diagnostic limit zero' => ['{"version":1,"output":{"maxDiagnostics":0}}'],
            'diagnostic limit too large' => ['{"version":1,"output":{"maxDiagnostics":1001}}'],
            'diagnostic limit string' => ['{"version":1,"output":{"maxDiagnostics":"secret-payload"}}'],
            'recorder limit zero' => ['{"version":1,"output":{"maxRecorderEvents":0}}'],
            'recorder limit too large' => ['{"version":1,"output":{"maxRecorderEvents":100001}}'],
            'recorder limit string' => ['{"version":1,"output":{"maxRecorderEvents":"secret-payload"}}'],
            'syntax string' => ['{"version":1,"verification":{"syntax":"secret-payload"}}'],
        ];
    }

    #[DataProvider('unsafeCliPaths')]
    #[\Codeception\Attribute\DataProvider('unsafeCliPaths')]
    public function testRejectsUnsafeCliPathsAndExclusions(string $path, bool $exclusion): void
    {
        try {
            $this->resolver()->resolve(
                $this->directory,
                null,
                paths: $exclusion ? null : [$path],
                excludes: $exclusion ? [$path] : null,
            );
            self::fail('Expected invalid configuration.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertSame('Invalid configuration.', $invalidArgumentException->getMessage());
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function unsafeCliPaths(): array
    {
        return [
            'parent' => ['../secret', false], 'colon' => ['src:secret', false],
            'backslash' => ['src\\secret', false], 'invalid utf8' => ["\xff", false],
            'exclusion character class' => ['vendor/[ab]', true],
        ];
    }

    public function testPathLimitsUseBytesEvenWhenMultibyteFileValueIsOverridden(): void
    {
        $multibyte = str_repeat("\xc3\xa9", 2048);
        $resolver = $this->resolver();
        $result = $resolver->resolve($this->directory, null, excludes: [$multibyte]);
        self::assertSame([$multibyte], $result['values']['exclude']);
        self::assertSame('cli', $result['origins']['exclude']);

        file_put_contents(
            $this->directory . '/disenchant.json',
            json_encode(['version' => 1, 'exclude' => [$multibyte . 'a']], JSON_THROW_ON_ERROR),
        );
        $this->expectException(InvalidArgumentException::class);
        $resolver->resolve($this->directory, null, excludes: []);
    }

    public function testResolvedPathLengthIncludesInvocationDirectory(): void
    {
        $resolver = $this->resolver();
        $path = str_repeat('a', 4096 - strlen($this->directory) - 1);
        $result = $resolver->resolve($this->directory, null, paths: [$path]);
        self::assertSame([$this->directory . '/' . $path], $result['values']['paths']);

        $this->expectException(InvalidArgumentException::class);
        $resolver->resolve($this->directory, null, paths: [$path . 'a']);
    }

    public function testOversizedFileIsRejected(): void
    {
        $json = '{"version":1}';
        file_put_contents($this->directory . '/disenchant.json', $json . str_repeat(' ', 262145 - strlen($json)));
        $this->expectException(RuntimeException::class);
        $this->resolver()->resolve($this->directory, null);
    }

    public function testFileAtExactByteLimitIsAccepted(): void
    {
        $json = '{"version":1}';
        file_put_contents($this->directory . '/disenchant.json', $json . str_repeat(' ', 262144 - strlen($json)));
        self::assertSame(1, $this->resolver()->resolve($this->directory, null)['values']['version']);
    }

    public function testDiscoveredDanglingSymlinkFails(): void
    {
        symlink('missing.json', $this->directory . '/disenchant.json');
        $this->expectException(RuntimeException::class);
        $this->resolver()->resolve($this->directory, null);
    }

    public function testDiscoveredFifoIsRejectedWithoutOpening(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('POSIX FIFO support unavailable.');
        }
        self::assertTrue(posix_mkfifo($this->directory . '/disenchant.json', 0o600));
        $this->expectException(RuntimeException::class);
        $this->resolver()->resolve($this->directory, null);
    }

    public function testFifoSubstitutionAtOpenDoesNotBlock(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_mkfifo')) {
            self::markTestSkipped('Linux and the POSIX extension are required.');
        }
        file_put_contents($this->directory . '/disenchant.json', '{"version":1}');
        self::assertTrue(posix_mkfifo($this->directory . '/fifo', 0o600));
        $script = <<<'PHP'
                namespace ItPack\DisenchantItCommand\Adapter;
                function fopen(string $path, string $mode) {
                    if (!rename($GLOBALS['argv'][1] . '/fifo', $path)) {
                        throw new \RuntimeException('FIFO substitution failed.');
                    }
                    return \fopen($path, $mode);
                }
                require $argv[2];
                try {
                    new ConfigurationResolver(
                        new ConfigurationJsonDecoder(new \JsonSchema\Validator()),
                        new \ItPack\ConfigureIt\Core\ConfigurationDocumentFactory(),
                        new \ItPack\ConfigureIt\Core\ConfigurationPipeline(),
                    )->resolve($argv[1], null);
                    echo 'accepted';
                } catch (\RuntimeException $exception) {
                    echo $exception->getMessage();
                }
            PHP;
        $process = new Process(
            [PHP_BINARY, '-r', $script, $this->directory, dirname(__DIR__, 2) . '/vendor/autoload.php'],
        );
        $process->setTimeout(5.0);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            self::fail('Configuration loader did not return promptly after FIFO substitution.');
        }
        self::assertSame('Unable to read configuration.', $process->getOutput());
        self::assertSame('', $process->getErrorOutput());
    }

    public function testPhpConfigurationIsNeverExecuted(): void
    {
        file_put_contents(
            $this->directory . '/config.php',
            '<?php file_put_contents("' . $this->directory . '/executed", "bad");',
        );
        try {
            $this->resolver()->resolve($this->directory, 'config.php');
            self::fail('Expected rejection.');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($this->directory . '/executed');
        }
    }

    public function testEnvironmentNewlineFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve($this->directory, null, ['DISENCHANT_VERIFY_SYNTAX' => "true\nOTHER=1"]);
    }

    public function testExecutableExplainsDefaultsWithoutLeakingPaths(): void
    {
        [$exit, $output, $error] = $this->execute('config:explain');
        self::assertSame(0, $exit);
        self::assertSame('', $error);
        self::assertStringContainsString('output.format: "text" (default)', $output);
        self::assertStringNotContainsString($this->directory, $output);
    }

    public function testExecutableRejectsDiscoveredFileWithoutLeakingPayload(): void
    {
        file_put_contents($this->directory . '/disenchant.json', '{"version":1,"secret-payload":42}');
        [$exit, $output, $error] = $this->execute('config:validate');
        self::assertSame(2, $exit);
        self::assertStringNotContainsString('secret-payload', $output . $error);
    }

    #[DataProvider('executableInvalidFiles')]
    #[\Codeception\Attribute\DataProvider('executableInvalidFiles')]
    public function testExecutableRejectsInvalidFileValuesEvenWhenOverridden(string $json): void
    {
        $source = $this->directory . '/source.php';
        $contents = '<?php class Example { public function value(): string { return "token"; } }';
        file_put_contents($source, $contents);
        $environment = ['DISENCHANT_MIN_OCCURRENCES' => '2', 'DISENCHANT_VERIFY_SYNTAX' => 'false'];
        $arguments = ['--exclude=other.php', 'source.php'];

        file_put_contents($this->directory . '/disenchant.json', $json);
        [$exit, $output, $error] = $this->execute('detect', $arguments, $environment);
        self::assertSame(2, $exit, $json . ': ' . $output . $error);
        self::assertStringContainsString('The configuration is invalid.', $output . $error);
        self::assertStringNotContainsString('secret-payload', $output . $error);
        self::assertStringNotContainsString($this->directory, $output . $error);
        self::assertSame($contents, file_get_contents($source));

        file_put_contents(
            $this->directory . '/disenchant.json',
            '{"version":1,"paths":["missing.php"],"exclude":["source.php"],'
                . '"minOccurrences":3,"verification":{"syntax":true}}',
        );
        [$exit, $output, $error] = $this->execute('detect', $arguments, $environment);
        self::assertSame(0, $exit, $output . $error);
        self::assertSame('', $error);
        self::assertSame($contents, file_get_contents($source));

        [$exit, $output, $error] = $this->execute('config:explain', [], $environment);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('minOccurrences: 2 (environment)', $output);
        self::assertStringContainsString('verification.syntax: false (environment)', $output);
    }

    /** @return array<string, array{string}> */
    public static function executableInvalidFiles(): array
    {
        return [
            'paths object' => ['{"version":1,"paths":{}}'],
            'exclude object' => ['{"version":1,"exclude":{}}'],
            'unsafe path' => ['{"version":1,"paths":["../secret-payload"]}'],
            'unsafe exclusion' => ['{"version":1,"exclude":["../secret-payload"]}'],
            'threshold string' => ['{"version":1,"minOccurrences":"secret-payload"}'],
            'finding limit zero' => ['{"version":1,"output":{"maxFindings":0}}'],
            'finding limit too large' => ['{"version":1,"output":{"maxFindings":10001}}'],
            'finding limit string' => ['{"version":1,"output":{"maxFindings":"secret-payload"}}'],
            'diagnostic limit zero' => ['{"version":1,"output":{"maxDiagnostics":0}}'],
            'recorder limit too large' => ['{"version":1,"output":{"maxRecorderEvents":100001}}'],
            'syntax string' => ['{"version":1,"verification":{"syntax":"secret-payload"}}'],
        ];
    }

    private function resolver(): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private function execute(string $command, array $arguments = [], array $environment = []): array
    {
        return ConsoleProcess::runProcess(
            [PHP_BINARY, __DIR__ . '/../../bin/disenchant', $command, ...$arguments],
            $this->directory,
            $environment,
            60.0,
        );
    }
}
