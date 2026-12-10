<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\EventListener;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Package\Event\AfterPackageDeactivationEvent;

/**
 * Beim Deaktivieren der Erweiterung (Extension-Manager, „extension:deactivate“) die lokale Drossel
 * var/bugdone/throttle.json, den Zustand (state*.json) und den Ordner var/bugdone entfernen.
 *
 * Die Erweiterungs-Konfiguration (Server-Key) verwaltet TYPO3 selbst; wer sie ganz entfernen will,
 * löscht EXTENSIONS/bugdone in config/system/settings.php bzw. die Umgebungsvariable
 * BUGDONE_SERVER_KEY (siehe README, „Deinstallieren“). Bei Composer-Installationen gibt es kein
 * Ereignis beim Entfernen des Pakets – dort den Ordner var/bugdone von Hand löschen.
 */
final class PackageDeactivation
{
    public function __invoke(AfterPackageDeactivationEvent $event): void
    {
        if ($event->getPackageKey() !== 'bugdone') {
            return;
        }
        try {
            $dir = \rtrim(Environment::getVarPath(), '/') . '/bugdone';
            foreach (\array_merge([$dir . '/throttle.json'], \glob($dir . '/state*.json') ?: []) as $file) {
                if (\is_file($file)) {
                    @\unlink($file);
                }
            }
            if (\is_dir($dir)) {
                @\rmdir($dir);
            }
        } catch (\Throwable $e) {
            // Aufräumen ist optional – nie die Deaktivierung stören.
        }
    }
}
