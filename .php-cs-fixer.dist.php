<?php

declare(strict_types=1);

/**
 * Code style rules.
 * The base is the official CodeIgniter 4 style.
 */

use CodeIgniter\CodingStandard\CodeIgniter4;
use Nexus\CsConfig\Factory;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in([
        __DIR__ . '/app',
        __DIR__ . '/tests',
    ])
    ->exclude([
        'ThirdParty',
        'Views',
    ])
    ->notName('#Logger\.php$#')
    ->append([
        __FILE__,
        __DIR__ . '/preload.php',
        __DIR__ . '/spark',
    ]);

$overrides = [];

$options = [
    'finder'       => $finder,
    'cacheFile'    => 'writable/cache/.php-cs-fixer.cache',
    'customFixers' => [],
];

return Factory::create(new CodeIgniter4(), $overrides, $options)->forProjects();
