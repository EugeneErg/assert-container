<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

return (new Config())
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setCacheFile(__DIR__ . '/var/.php-cs-fixer.cache')
    ->setRiskyAllowed(true)
    ->setRules([
        '@PhpCsFixer' => true,
        '@PhpCsFixer:risky' => true,
        '@PER-CS3x0' => true,
        '@PER-CS3x0:risky' => true,
        '@PHP8x3Migration' => true,
        '@PHP8x3Migration:risky' => true,
        '@PHPUnit11x0Migration:risky' => true,

        'declare_strict_types' => true,
        'final_class' => true,
        'final_public_method_for_abstract_class' => true,
        'global_namespace_import' => ['import_classes' => true, 'import_constants' => false, 'import_functions' => false],
        'native_function_invocation' => ['include' => ['@compiler_optimized'], 'scope' => 'namespaced', 'strict' => true],
        'nullable_type_declaration_for_default_null_value' => true,
        'ordered_interfaces' => true,
        'php_unit_attributes' => true,
        'php_unit_test_class_requires_covers' => false, // it does not know CoversNamespace and says that nothing is covered
        'php_unit_strict' => ['assertions' => ['assertNotEquals']], // assertEquals stays for value objects
        'php_unit_test_case_static_method_calls' => ['call_type' => 'self'],
        'static_lambda' => true,
        'strict_comparison' => false, // phpstan-strict-rules forbids ==; the one deliberate == is marked there
        'strict_param' => true,
        'yoda_style' => ['equal' => false, 'identical' => false, 'less_and_greater' => false],
    ])
    ->setFinder(
        (new Finder())
            ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    )
;
