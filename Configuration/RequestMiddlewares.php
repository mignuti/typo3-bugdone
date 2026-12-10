<?php

declare(strict_types=1);

/*
 * Request-ID für den Browser (Header X-Bugdone-Request und Meta-Tag), nur bei aktiver PHP-Fehlererfassung.
 * Weit außen im Frontend-Stapel, damit auch eID-/AJAX-Antworten und Seiten aus dem Seiten-Cache sie bekommen.
 */
return [
    'frontend' => [
        'mignuti/bugdone/request-id' => [
            'target' => \Mignuti\Bugdone\Middleware\RequestId::class,
            'before' => [
                'typo3/cms-frontend/eid',
            ],
        ],
    ],
];
