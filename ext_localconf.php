<?php

declare(strict_types=1);

defined('TYPO3') or die();

// PHP-Fehler an bugd.one (nur wenn in der Erweiterungs-Konfiguration eingeschaltet und ein Server-Key gesetzt ist)
\Mignuti\Bugdone\Error\Reporter::register();
