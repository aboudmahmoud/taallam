<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/app',
        __DIR__.'/config',
        __DIR__.'/database',
        __DIR__.'/routes',
        __DIR__.'/tests',
    ])
    ->withCache(__DIR__.'/storage/framework/cache/rector')
    ->withPhpSets(php83: true)
    ->withComposerBased(laravel: true)
    ->withPreparedSets(deadCode: true, typeDeclarations: true, laravelCodeQuality: true)
    ->withImportNames(importShortClasses: false, removeUnusedImports: true);
