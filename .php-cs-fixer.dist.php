<?php

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/plugin/post-mirror', __DIR__ . '/tests'])
    ->name('*.php')
    ->append([__FILE__]);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS' => true,
        'array_syntax' => ['syntax' => 'short'],
    ])
    ->setFinder($finder);
