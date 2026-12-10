<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Health;

use Mignuti\Bugdone\Error\Redact;
use Mignuti\Bugdone\Error\Reporter;
use Mignuti\Bugdone\Support\Config;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Bestand der Erweiterungen und stille Fehler.
 *
 * 1. Bestand („Seit dem Update von …“): Namen und Versionen von TYPO3, PHP und den installierten
 *    Erweiterungen (aktiv oder nicht) gehen an POST {host}/api/v1/components – nur wenn sie sich
 *    geändert haben (Hash), geprüft höchstens alle 10 Minuten und sofort nach (De-)Aktivierungen.
 * 2. Stille Fehler: Probleme ohne PHP-Fehler (Scheduler-Aufgaben überfällig oder fehlgeschlagen,
 *    E-Mail-Versand fehlgeschlagen) werden als „SilentFailure“ gemeldet – geprüft höchstens alle
 *    15 Minuten, jede Prüfung höchstens einmal in 6 Stunden, solange das Problem besteht.
 *
 * Beides läuft am Ende einer Anfrage (Shutdown, nach der Antwort an den Besucher, wo der Server das
 * unterstützt) – auch ohne Scheduler, damit ein hängender Scheduler auffällt. Zustand in
 * var/bugdone/state.json (kein Datenbankzugriff, solange nichts fällig ist). Keine personenbezogenen
 * Daten: nur Namen, Versionen und Anzahlen. Wirft nie.
 */
final class Health
{
    /** Sekunden zwischen zwei Prüfungen des Bestands. */
    private const COMPONENTS_EVERY = 600;

    /** Nach 401/403 frühestens nach 24 h erneut senden */
    private const DENIED_WAIT = 86400;

    /** Sekunden zwischen zwei Durchläufen der stillen Prüfungen. */
    private const SILENT_EVERY = 900;

    /** Sekunden, bevor dieselbe stille Prüfung erneut gemeldet wird. */
    private const SILENT_REPEAT = 21600;

    /** Scheduler-Aufgabe gilt ab so vielen Sekunden Verspätung als überfällig. */
    private const OVERDUE_AFTER = 3600;

    private const MAX_COMPONENTS = 1000;

    private static bool $registered = false;

    private static bool $done = false;

    /** Bestandsprüfung in dieser Anfrage erzwingen ((De-)Aktivierung einer Erweiterung). */
    private static bool $forceComponents = false;

    /** Fehlgeschlagene E-Mails in dieser Anfrage. */
    private static int $mailFailed = 0;

    private function __construct()
    {
    }

    /** Aus Reporter::register(): Shutdown-Funktion einmal registrieren. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        \register_shutdown_function([self::class, 'run']);
    }

    /** Nach (De-)Aktivierung einer Erweiterung: Bestand am Ende der Anfrage sofort prüfen. */
    public static function markComponentsDue(): void
    {
        self::$forceComponents = true;
    }

    /** Symfony Mailer konnte eine E-Mail nicht senden (FailedMessageEvent). */
    public static function noteMailFailure(): void
    {
        self::$mailFailed++;
    }

    /** Ende der Anfrage: fällige Prüfungen. Gesendet wird nur, wenn etwas zu melden ist. */
    public static function run(): void
    {
        if (self::$done) {
            return;
        }
        self::$done = true;
        try {
            $settings = Config::health();
            if ($settings === null) {
                return;
            }
            if ($settings['silent'] === true && Reporter::isActive()) {
                self::silent();
            }
            if ($settings['components'] === true) {
                self::components($settings);
            }
        } catch (\Throwable $e) {
            // nie die Website stören
        }
    }

    // ---------------------------------------------------------------- stille Fehler

    private static function silent(): void
    {
        $now   = \time();
        $state = self::readState();
        $due   = self::isDue($state['silent_at'] ?? 0, self::SILENT_EVERY, $now);
        if (self::$mailFailed === 0 && !$due) {
            return;
        }
        self::updateState(static function (array $state) use ($now, $due): array {
            // E-Mail-Fehler: je Stunde gezählt, sofort gemeldet (höchstens alle 6 Stunden).
            $mail = isset($state['mail']) && \is_array($state['mail']) ? $state['mail'] : [];
            if (empty($mail['since']) || $now - (int) $mail['since'] > 3600) {
                $mail = [];
            }
            if (self::$mailFailed > 0) {
                $mail = [
                    'since' => !empty($mail['since']) ? (int) $mail['since'] : $now,
                    'count' => (int) ($mail['count'] ?? 0) + self::$mailFailed,
                ];
                self::report($state, 'typo3_mail_failed', \sprintf('Sending e-mail failed %d time(s) in the last hour', $mail['count']), [
                    'failed_last_hour' => $mail['count'],
                ], $now);
            }
            $state['mail'] = $mail;
            if ($due) {
                $state['silent_at'] = $now;
                $state              = self::checkScheduler($state, $now);
            }

            return $state;
        });
        // Eingereihte Meldungen senden (die Shutdown-Funktion des Reporters lief schon).
        Reporter::sendQueued();
    }

    /**
     * Scheduler (nur wenn installiert): Aufgaben, deren letzte Ausführung fehlschlug, und Aufgaben, die
     * mehr als eine Stunde überfällig sind. „Überfällig“ wird erst gemeldet, wenn dieselbe Aufgabe schon
     * bei der vorigen Prüfung (≥ 15 Minuten vorher) überfällig war – ein Scheduler, der gerade läuft
     * oder erst eingerichtet wird, löst so keinen Alarm aus.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function checkScheduler(array $state, int $now): array
    {
        if (!ExtensionManagementUtility::isLoaded('scheduler')) {
            return $state;
        }
        try {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_scheduler_task');
            $qb->getRestrictions()->removeAll();
            $rows = $qb->select('uid', 'nextexecution', 'lastexecution_failure', 'disable')
                ->from('tx_scheduler_task')
                ->where($qb->expr()->eq('deleted', 0))
                ->executeQuery()
                ->fetchAllAssociative();
        } catch (\Throwable $e) {
            return $state;
        }
        $failed  = 0;
        $overdue = [];
        $oldest  = 0;
        foreach ($rows as $row) {
            if ((int) ($row['disable'] ?? 0) === 1) {
                continue;
            }
            if (\trim((string) ($row['lastexecution_failure'] ?? '')) !== '') {
                $failed++;
            }
            $next = (int) ($row['nextexecution'] ?? 0);
            if ($next > 0 && $now - $next > self::OVERDUE_AFTER) {
                $overdue[] = (int) $row['uid'];
                $oldest    = $oldest === 0 ? $next : \min($oldest, $next);
            }
        }
        if ($failed > 0) {
            self::report($state, 'typo3_scheduler_failed', \sprintf('TYPO3 scheduler: %d task(s) failed on their last run', $failed), [
                'failed_tasks' => $failed,
            ], $now);
        }
        $previous = isset($state['overdue']) && \is_array($state['overdue']) ? \array_map('intval', $state['overdue']) : [];
        if ($overdue !== [] && \array_intersect($overdue, $previous) !== []) {
            $hours = (int) \floor(($now - $oldest) / 3600);
            self::report($state, 'typo3_scheduler_overdue', \sprintf('TYPO3 scheduler is %d h overdue (%d task(s) waiting)', $hours, \count($overdue)), [
                'overdue_hours' => $hours,
                'tasks_waiting' => \count($overdue),
            ], $now);
        }
        $state['overdue'] = \array_slice($overdue, 0, 50);

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $context
     */
    private static function report(array &$state, string $check, string $message, array $context, int $now): void
    {
        $last = (int) ($state['sent'][$check] ?? 0);
        if ($last > 0 && $last <= $now && $now - $last < self::SILENT_REPEAT) {
            return;
        }
        if (Reporter::reportSilent($check, $message, $context)) {
            if (!isset($state['sent']) || !\is_array($state['sent'])) {
                $state['sent'] = [];
            }
            $state['sent'][$check] = $now;
        }
    }

    // ---------------------------------------------------------------- Bestand

    /** @param array<string, mixed> $settings Config::health() */
    private static function components(array $settings): void
    {
        $now   = \time();
        $state = self::readState();
        if (!self::$forceComponents && !self::isDue($state['comp_at'] ?? 0, self::COMPONENTS_EVERY, $now)) {
            return;
        }
        // Zeitpunkt zuerst setzen: parallele Anfragen überspringen die Prüfung. Ist der Zustand nicht
        // speicherbar, nichts senden (sonst bei jedem Aufruf erneut).
        $claimed = self::updateState(static function (array $state) use ($now): array {
            $state['comp_at'] = $now;

            return $state;
        });
        if ($claimed === null) {
            return;
        }
        $components = self::inventory();
        if ($components === []) {
            return;
        }
        $json = \json_encode(['components' => $components], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (!\is_string($json)) {
            return;
        }
        // Ziel (Host + Key) gehört zum Hash: neuer Key oder Host bekommt den vollständigen Bestand erneut.
        $hash = \md5($settings['host'] . '|' . \substr(\hash('sha256', (string) $settings['serverKey']), 0, 16) . '|' . $json);
        if (($state['comp_hash'] ?? '') === $hash) {
            return;
        }
        // Nach 401/403 (Key ungültig, Projekt schreibgeschützt, z. B. Testphase abgelaufen) 24 h warten –
        // außer Host oder Key wurden geändert.
        $target = \substr(\hash('sha256', $settings['host'] . '|' . (string) $settings['serverKey']), 0, 16);
        $denied = (int) ($state['comp_denied_at'] ?? 0);
        if (($state['comp_denied_to'] ?? '') === $target && !self::isDue($denied, self::DENIED_WAIT, $now)) {
            return;
        }
        $status = Reporter::sendComponents($json, (string) $settings['serverKey'], (string) $settings['host']);
        // 2xx: gespeichert. 400/413 (dauerhaft ungültig): nicht wiederholen, bis sich der Bestand ändert.
        // 401/403: Hash NICHT merken (nach dem Bezahlen soll der Bestand ankommen), frühestens nach 24 h erneut.
        // 429, 5xx, andere 4xx und Verbindungsfehler: bei der nächsten Prüfung erneut.
        if (($status >= 200 && $status < 300) || $status === 400 || $status === 413) {
            self::updateState(static function (array $state) use ($hash): array {
                $state['comp_hash'] = $hash;
                unset($state['comp_denied_at'], $state['comp_denied_to']);

                return $state;
            });
        } elseif ($status === 401 || $status === 403) {
            self::updateState(static function (array $state) use ($now, $target): array {
                $state['comp_denied_at'] = $now;
                $state['comp_denied_to'] = $target;

                return $state;
            });
        }
    }

    /**
     * Bestand: TYPO3, PHP und alle installierten Erweiterungen außer den Systemerweiterungen des Cores
     * (die ändern sich nur mit dem Core). Slug = Extension-Key, wie er in Pfaden steht
     * (typo3conf/ext/<key>/ bzw. packages/<key>/).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function inventory(): array
    {
        $list   = [];
        $list[] = self::entry('core', 'typo3', 'TYPO3', Config::typo3Version(), true);
        $list[] = self::entry('runtime', 'php', 'PHP', \PHP_VERSION, true);
        try {
            $manager = GeneralUtility::makeInstance(PackageManager::class);
            foreach ($manager->getAvailablePackages() as $key => $package) {
                $key = (string) $key;
                if (self::isCorePackage($package)) {
                    continue;
                }
                $meta    = $package->getPackageMetaData();
                $title   = \method_exists($meta, 'getTitle') ? (string) $meta->getTitle() : '';
                $version = (string) $meta->getVersion();
                $list[]  = self::entry('plugin', $key, $title !== '' ? $title : $key, $version, $manager->isPackageActive($key));
            }
        } catch (\Throwable $e) {
            // ohne Paketliste nur Core und PHP
        }
        $list = \array_values(\array_filter($list));
        \usort($list, static function (array $a, array $b): int {
            return \strcmp($a['kind'] . ':' . \strtolower($a['slug']), $b['kind'] . ':' . \strtolower($b['slug']));
        });

        return \array_slice($list, 0, self::MAX_COMPONENTS);
    }

    /**
     * Extension-Key zu einer Datei (auch für Composer-Installationen unter vendor/<vendor>/<paket>/),
     * '' für Core-Dateien oder unbekannte Pfade. Für context.plugin/plugin_in_stack der Crash-Meldungen,
     * damit bugd.one Fehler einer kurz vorher aktualisierten Erweiterung zuordnen kann.
     */
    public static function extensionKeyForFile(string $file): string
    {
        static $paths = null;
        if ($file === '') {
            return '';
        }
        $f = \str_replace(\chr(92), '/', $file);
        if (\preg_match('~/typo3conf/ext/([A-Za-z0-9_]+)/~', $f, $m) === 1) {
            return $m[1];
        }
        if ($paths === null) {
            $paths = [];
            try {
                $manager = GeneralUtility::makeInstance(PackageManager::class);
                foreach ($manager->getActivePackages() as $key => $package) {
                    if (!self::isCorePackage($package)) {
                        $paths[\rtrim(\str_replace(\chr(92), '/', (string) $package->getPackagePath()), '/') . '/'] = (string) $key;
                    }
                }
            } catch (\Throwable $e) {
                $paths = [];
            }
        }
        foreach ($paths as $path => $key) {
            if (\strpos($f, $path) === 0) {
                return $key;
            }
        }

        return '';
    }

    /** @param mixed $package */
    private static function isCorePackage($package): bool
    {
        try {
            $path = \str_replace(\chr(92), '/', (string) $package->getPackagePath());
            if (\strpos($path, '/typo3/sysext/') !== false || \strpos($path, '/vendor/typo3/cms-') !== false) {
                return true;
            }
            $meta = $package->getPackageMetaData();
            if (\method_exists($meta, 'isFrameworkType') && $meta->isFrameworkType()) {
                return true;
            }
        } catch (\Throwable $e) {
            return true;
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private static function entry(string $kind, string $slug, string $name, string $version, bool $active): ?array
    {
        $slug = \trim($slug);
        if (\preg_match('~^[A-Za-z0-9][A-Za-z0-9._@/+-]{0,159}$~D', $slug) !== 1) {
            return null;
        }
        $name    = \trim(\strip_tags($name));
        $version = \trim(\strip_tags($version));

        return [
            'kind'    => $kind,
            'slug'    => $slug,
            'name'    => $name !== '' ? Redact::truncate($name, 200) : $slug,
            'version' => Redact::truncate($version, 60),
            'active'  => $active,
        ];
    }

    // ---------------------------------------------------------------- Zustand (var/bugdone/state.json)

    /** @param mixed $last */
    private static function isDue($last, int $every, int $now): bool
    {
        $last = (int) $last;

        return $last <= 0 || $last > $now || $now - $last >= $every;
    }

    /** Ohne Sperre lesen (für die billige Prüfung „ist etwas fällig?“). @return array<string, mixed> */
    private static function readState(): array
    {
        $file = self::stateFile();
        if ($file === '' || !\is_file($file)) {
            return [];
        }
        $raw   = @\file_get_contents($file);
        $state = \is_string($raw) && $raw !== '' ? \json_decode($raw, true) : null;

        return \is_array($state) ? $state : [];
    }

    /**
     * Zustand unter Sperre (flock) lesen, ändern und schreiben.
     *
     * null = nicht speicherbar (dann wird nichts geprüft und nichts gesendet).
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed>|null
     */
    private static function updateState(callable $change): ?array
    {
        $file = self::stateFile();
        if ($file === '') {
            return null;
        }
        $fh = Reporter::openSafe($file);
        if ($fh === false) {
            return null;
        }
        try {
            if (!\flock($fh, \LOCK_EX)) {
                return null;
            }
            $raw   = \stream_get_contents($fh);
            $state = \is_string($raw) && $raw !== '' ? \json_decode($raw, true) : null;
            $state = $change(\is_array($state) ? $state : []);
            \ftruncate($fh, 0);
            \rewind($fh);
            \fwrite($fh, (string) \json_encode($state, \JSON_UNESCAPED_SLASHES));
            \fflush($fh);

            return $state;
        } finally {
            @\flock($fh, \LOCK_UN);
            @\fclose($fh);
        }
    }

    /**
     * var/bugdone/state.json bzw. state-<uid>.json, wenn ein anderer Benutzer (z. B. die Konsole als root) die
     * gemeinsame Datei angelegt hat – dieselbe Regel für Lesen und Schreiben. '' = nicht speicherbar.
     */
    public static function stateFile(): string
    {
        return Reporter::stateFilePath(Reporter::stateDir(), 'state');
    }
}
