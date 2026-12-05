<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in(__DIR__)
    ->exclude('var')
    ->exclude('vendor')
    ->exclude('tests/Support/Fixture')
    ->name('*.php')
    ->notName('*.inc');

return (new Config())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules([
        '@PHP83Migration' => true,
        '@PHP84Migration' => true,
        '@PhpCsFixer' => true,
        '@Symfony' => true,
        'declare_strict_types' => true,
        'strict_param' => true,
        'strict_comparison' => true,
        'no_unused_imports' => true,
        'ordered_imports' => [
            'sort_algorithm' => 'alpha',
        ],
        'no_superfluous_phpdoc_tags' => [
            'allow_mixed' => true,
        ],
        'phpdoc_types' => true,
        'phpdoc_return_self_reference' => true,
        'phpdoc_tag_type' => true,
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/var/cache/.php-cs-fixer.cache');
