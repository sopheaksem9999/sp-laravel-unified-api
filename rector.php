<?php

use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Rector\Php83\Rector\ClassMethod\AddOverrideAttributeToOverriddenMethodsRector;
use Rector\Strict\Rector\Empty_\DisallowedEmptyRuleFixerRector;

return RectorConfig::configure()
    ->withSkip([
        DisallowedEmptyRuleFixerRector::class,
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        RecastingRemovalRector::class,
        // Adopt typed constants and override attributes separately from the PHP floor change.
        AddTypeToConstRector::class,
        AddOverrideAttributeToOverriddenMethodsRector::class,
        __DIR__ . '/vendor/*',
    ])
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withPhpSets(php83: true)
    ->withParallel(timeoutSeconds: 300)
    ->withImportNames(importNames: true, removeUnusedImports: true)
    ->withAttributesSets(doctrine: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        privatization: true,
        naming: false,
        instanceOf: true,
        earlyReturn: true,
        doctrineCodeQuality: true,
        typeDeclarationDocblocks: true,
    )
;
