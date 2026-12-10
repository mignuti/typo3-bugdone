<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Support;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Gemeinsame Prüfungen für Frontend (Snippet) und PHP-Fehlererfassung (Reporter):
 * Host, Farbe, Umgebung, Release, Erweiterungs-Konfiguration.
 */
final class Config
{
    public const DEFAULT_HOST = 'https://bugd.one';

    /** Gültiger Publishable Key (wie im WordPress- und JTL-Plugin). */
    public const PUBLISHABLE_KEY_PATTERN = '/^bk_live_[A-Za-z0-9_-]{12,150}$/D';

    /** Gültiger Server-Key (geheim, nur für PHP-Fehler). */
    public const SERVER_KEY_PATTERN = '/^bk_server_[A-Za-z0-9_-]{12,150}$/D';

    /** Umgebungsvariable mit dem Server-Key (Vorrang vor der Erweiterungs-Konfiguration). */
    public const ENV_SERVER_KEY = 'BUGDONE_SERVER_KEY';

    /** Host der ersten Site für die Konsole (null = noch nicht ermittelt). */
    private static ?string $cliHost = null;

    private function __construct()
    {
    }

    /**
     * Einstellungen der PHP-Fehlererfassung (Admin Tools → Settings → Extension Configuration → bugdone),
     * gespeichert in config/system/settings.php bzw. LocalConfiguration.php – in Frontend, Backend und CLI
     * verfügbar. null = aus oder unvollständig. $requireEnabled = false für den Testbefehl
     * (prüft den Server-Key schon, bevor die Erfassung eingeschaltet ist). Der Server-Key kommt aus
     * der Umgebungsvariable BUGDONE_SERVER_KEY, sonst aus der Erweiterungs-Konfiguration.
     *
     * @return array{serverKey: string, host: string, warnings: bool, environment: string, release: string}|null
     */
    public static function phpErrors(bool $requireEnabled = true): ?array
    {
        $raw = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['bugdone'] ?? null;
        $raw = \is_array($raw) ? $raw : [];
        if ($requireEnabled && !self::isOn($raw['phpErrors'] ?? '')) {
            return null;
        }
        $key = self::serverKey($raw);
        if (\preg_match(self::SERVER_KEY_PATTERN, $key) !== 1) {
            return null;
        }
        $host = self::normalizeHost(\is_scalar($raw['host'] ?? null) ? (string) $raw['host'] : '');
        if ($host === '') {
            return null;
        }
        $release = \is_scalar($raw['release'] ?? null) ? \trim((string) $raw['release']) : '';

        return [
            'serverKey'   => $key,
            'host'        => $host,
            'warnings'    => self::isOn($raw['phpWarnings'] ?? ''),
            'environment' => self::environment(\is_scalar($raw['environment'] ?? null) ? (string) $raw['environment'] : 'auto'),
            'release'     => $release !== '' ? self::truncate($release, 100) : self::defaultRelease(),
        ];
    }

    /**
     * Bestand der Erweiterungen und stille Fehler (Health): Server-Key und Host wie bei den PHP-Fehlern,
     * die beiden Schalter sind ohne Eintrag (ältere Konfiguration) eingeschaltet. Der Bestand braucht nur
     * den Server-Key; stille Fehler zusätzlich die eingeschaltete PHP-Fehlererfassung (prüft Health).
     * null = kein gültiger Server-Key oder beides aus.
     *
     * @return array{serverKey: string, host: string, components: bool, silent: bool}|null
     */
    public static function health(): ?array
    {
        $raw = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['bugdone'] ?? null;
        $raw = \is_array($raw) ? $raw : [];
        $components = !\array_key_exists('reportComponents', $raw) || self::isOn($raw['reportComponents']);
        $silent     = !\array_key_exists('silentFailures', $raw) || self::isOn($raw['silentFailures']);
        if (!$components && !$silent) {
            return null;
        }
        $config = self::phpErrors(false);
        if ($config === null) {
            return null;
        }

        return [
            'serverKey'  => $config['serverKey'],
            'host'       => $config['host'],
            'components' => $components,
            'silent'     => $silent,
        ];
    }

    /**
     * Server-Key: Umgebungsvariable BUGDONE_SERVER_KEY (z. B. aus .env oder der Server-Konfiguration)
     * hat Vorrang, sonst das Feld der Erweiterungs-Konfiguration (steht im Klartext in settings.php).
     *
     * @param array<string, mixed> $raw Erweiterungs-Konfiguration
     */
    public static function serverKey(array $raw): string
    {
        $env = self::env(self::ENV_SERVER_KEY);
        if ($env !== '') {
            return $env;
        }

        return \is_scalar($raw['serverKey'] ?? null) ? \trim((string) $raw['serverKey']) : '';
    }

    /** true, wenn der Server-Key aus der Umgebungsvariable kommt. */
    public static function serverKeyFromEnv(): bool
    {
        return self::env(self::ENV_SERVER_KEY) !== '';
    }

    /** Wert einer Umgebungsvariable ($_SERVER/$_ENV, sonst getenv()), '' wenn nicht gesetzt. */
    public static function env(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? \getenv($name);

        return \is_string($value) ? \trim($value) : '';
    }

    /** @param mixed $value */
    public static function isOn($value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    /**
     * '' = nicht mitschicken (bugd.one meldet dann production, localhost/private IPs automatisch
     * development). „auto“ folgt dem TYPO3-Anwendungskontext (Development/Testing → development).
     */
    public static function environment(string $value): string
    {
        if ($value === 'staging' || $value === 'development') {
            return $value;
        }
        if ($value === 'production') {
            return '';
        }
        try {
            return Environment::getContext()->isProduction() ? '' : 'development';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Für PHP-Fehler: '' heißt production – außer die Website läuft unter einem lokalen/privaten Host
     * (localhost, *.local, *.test, 10.x, 192.168.x …), dann development wie im Browser. In der
     * Konsole (Scheduler, Befehle) fehlt HTTP_HOST: dann zählt der Host der ersten Site.
     */
    public static function environmentOrProduction(string $resolved): string
    {
        if ($resolved !== '') {
            return $resolved;
        }
        $host = isset($_SERVER['HTTP_HOST']) && \is_string($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        $hostname = \strtolower((string) \preg_replace('/:\d+$/', '', $host));
        if ($hostname === '' && \PHP_SAPI === 'cli') {
            $hostname = self::cliHost();
        }

        return $hostname !== '' && self::isLocalHostname($hostname) ? 'development' : 'production';
    }

    /**
     * Host aus der Basis-URL der ersten Site (Site Management → Sites), '' wenn keine Site oder nur ein
     * relativer Pfad als Basis eingetragen ist. Einmal pro Prozess ermittelt.
     */
    public static function cliHost(): string
    {
        if (self::$cliHost !== null) {
            return self::$cliHost;
        }
        self::$cliHost = '';
        try {
            foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites() as $site) {
                self::$cliHost = \strtolower(\trim((string) $site->getBase()->getHost(), '[]'));
                break;
            }
        } catch (\Throwable $e) {
            self::$cliHost = '';
        }

        return self::$cliHost;
    }

    public static function typo3Version(): string
    {
        try {
            return (new Typo3Version())->getVersion();
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function defaultRelease(): string
    {
        $version = self::typo3Version();

        return $version !== '' ? 'TYPO3 ' . $version : 'TYPO3';
    }

    /**
     * Host-URL ohne Schrägstrich am Ende, '' wenn ungültig. Leer = https://bugd.one,
     * ohne Schema wird https:// angenommen.
     */
    public static function normalizeHost(string $raw): string
    {
        $host = \rtrim(\trim($raw), '/');
        if ($host === '') {
            return self::DEFAULT_HOST;
        }
        if (\strpos($host, '://') === false) {
            $host = 'https://' . $host;
        }

        return self::validHost($host) ? $host : '';
    }

    /**
     * Schema + Host + optionaler Port, sonst nichts (wie valid_host im WordPress-Plugin).
     * https immer; http nur für lokale/private Hosts (wie die Prüfung im Widget).
     */
    public static function validHost(string $host): bool
    {
        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
        $port  = '(?::[0-9]{1,5})?';
        if (\preg_match('~^https://(?:' . $label . '\.)*' . $label . $port . '$~iD', $host) === 1) {
            return true;
        }
        if (\preg_match('~^http://(\[::1\]|(?:' . $label . '\.)*' . $label . ')' . $port . '$~iD', $host, $m) !== 1) {
            return false;
        }

        return self::isLocalHostname($m[1]);
    }

    /**
     * Lokale/private Hosts wie isLocalHostname() in widget-standalone/src/environment.ts:
     * localhost, 0.0.0.0, [::1], *.local, *.localhost, *.test, 127.x, 10.x, 192.168.x, 172.16–31.x.
     */
    public static function isLocalHostname(string $hostname): bool
    {
        $h = \strtolower($hostname);
        if (\in_array($h, ['localhost', '0.0.0.0', '[::1]'], true)) {
            return true;
        }
        if (\preg_match('/\.(?:local|localhost|test)$/D', $h) === 1) {
            return true;
        }
        if (\preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/D', $h, $m) !== 1) {
            return false;
        }
        $a = (int) $m[1];
        $b = (int) $m[2];

        return $a === 127 || $a === 10 || ($a === 192 && $b === 168) || ($a === 172 && $b >= 16 && $b <= 31);
    }

    /**
     * #rgb / #rrggbb (auch ohne #) → #rrggbb in Kleinbuchstaben, sonst ''.
     * Das Widget akzeptiert nur #rrggbb.
     */
    public static function normalizeColor(string $raw): string
    {
        if (\preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/iD', \trim($raw), $m) !== 1) {
            return '';
        }
        $hex = \strtolower($m[1]);
        if (\strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return '#' . $hex;
    }

    /**
     * Abstand des Meldeknopfs in Pixeln (offsetX/offsetY des Widgets): nur Ziffern, 0–400.
     * Leer oder ungültig → null (dann nicht übergeben, das Widget nimmt 16 px).
     */
    public static function normalizeOffset(string $raw): ?int
    {
        $raw = \trim($raw);
        if (\preg_match('/^[0-9]{1,3}$/D', $raw) !== 1) {
            return null;
        }
        $value = (int) $raw;

        return $value <= 400 ? $value : null;
    }

    public static function truncate(string $text, int $max): string
    {
        return \function_exists('mb_substr') ? \mb_substr($text, 0, $max, 'UTF-8') : \substr($text, 0, $max);
    }
}
