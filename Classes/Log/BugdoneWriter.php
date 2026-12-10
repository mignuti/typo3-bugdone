<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Log;

use Mignuti\Bugdone\Error\Reporter;
use TYPO3\CMS\Core\Log\LogRecord;
use TYPO3\CMS\Core\Log\Writer\AbstractWriter;
use TYPO3\CMS\Core\Log\Writer\WriterInterface;

/**
 * Log-Writer: Protokolleinträge ab „error“ (bzw. „warning“, wenn Warnungen gemeldet werden) an
 * bugd.one. Fängt Fehler, die TYPO3 selbst abfängt und nur protokolliert – z. B. Fehler in
 * Inhaltselementen („Oops, an error occurred!“) oder fehlgeschlagene Scheduler-Aufgaben.
 * Eingetragen von Reporter::register() (nur bei eingeschalteter PHP-Fehlererfassung).
 */
final class BugdoneWriter extends AbstractWriter
{
    public function writeLog(LogRecord $record): WriterInterface
    {
        Reporter::reportLogRecord($record);

        return $this;
    }
}
