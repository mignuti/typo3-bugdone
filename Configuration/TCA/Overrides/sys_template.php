<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Statisches TypoScript registrieren: Template-Modul → Includes → „Include static (from extensions)“ → bugd.one.
// Muss hier stehen (TCA-Override), nicht in ext_localconf.php – dort kommt es nie in der Auswahl an.
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addStaticFile(
    'bugdone',
    'Configuration/TypoScript',
    'bugd.one – Bug Reports & Error Tracking'
);
