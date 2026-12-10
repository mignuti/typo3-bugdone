<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\EventListener;

use Mignuti\Bugdone\Health\Health;

/**
 * Anlässe für Bestand und stille Fehler (Configuration/Services.yaml):
 *  - Erweiterung aktiviert/deaktiviert → Bestand am Ende der Anfrage sofort prüfen,
 *  - Symfony Mailer meldet einen fehlgeschlagenen Versand (FailedMessageEvent) → zählen.
 * Die Ereignisse werden als Objekt angenommen, damit die Klasse auch ohne symfony/mailer ladbar bleibt.
 */
final class HealthListener
{
    public function packageChanged(object $event): void
    {
        Health::markComponentsDue();
    }

    public function mailFailed(object $event): void
    {
        Health::noteMailFailure();
    }
}
