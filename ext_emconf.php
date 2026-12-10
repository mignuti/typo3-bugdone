<?php

/**
 * Extension-Manager-Konfiguration für „bugdone“ (klassische Installation ohne Composer).
 */
$EM_CONF['bugdone'] = [
    'title' => 'bugd.one – Bug Reports & Error Tracking',
    'description' => 'Bug-report button for visitors plus optional JavaScript and PHP error tracking (exceptions, content element errors, fatal errors) for your TYPO3 site, delivered to your bugd.one dashboard (EU-hosted). Added via TypoScript – no template editing.',
    'category' => 'fe',
    'author' => 'Mignuti Media',
    'author_email' => 'media@mignuti.com',
    'author_company' => 'Mignuti Media',
    'state' => 'stable',
    'version' => '1.3.0',
    'constraints' => [
        'depends' => [
            'typo3' => '11.5.0-14.4.99',
            'php' => '7.4.0-8.5.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
    'autoload' => [
        'psr-4' => [
            'Mignuti\\Bugdone\\' => 'Classes',
        ],
    ],
];
