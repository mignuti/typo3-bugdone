<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Error;

use Mignuti\Bugdone\Health\Health;
use Mignuti\Bugdone\Log\BugdoneWriter;
use Mignuti\Bugdone\Support\Config;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Log\LogRecord;

/**
 * PHP-Fehler der TYPO3-Installation an bugd.one melden (POST {host}/api/v1/crashes, Server-Key).
 * Portierung von wordpress-plugin/bugdone/includes/class-bugdone-reporter.php.
 *
 * Erfasst werden (Einstellungen: Erweiterungs-Konfiguration „bugdone“, siehe Support\Config::phpErrors):
 *  - nicht abgefangene Exceptions: eigener Handler vor dem von TYPO3, der danach unverändert weiterläuft
 *  - Fehler, die TYPO3 selbst abfängt und nur protokolliert – vor allem Fehler in Inhaltselementen
 *    („Oops, an error occurred!“) und fehlgeschlagene Scheduler-Aufgaben: Log-Writer ab Level „error“
 *  - fatale Fehler (E_ERROR, E_PARSE …, auch „Speicher erschöpft“): Shutdown-Funktion
 *  - optional Warnungen: verketteter Error-Handler + Log-Writer ab „warning“
 *
 * Nie wird während der Anfrage gesendet: Meldungen kommen in eine Warteschlange, die die
 * Shutdown-Funktion nach der Antwort an den Besucher abarbeitet (2 s Timeout je Meldung, höchstens
 * 3 s insgesamt, nach einem Verbindungsfehler wird der Rest verworfen). Lokale Drossel: derselbe
 * Fehler höchstens alle 5 Minuten, höchstens 30 Meldungen pro 10 Minuten, 5 Warnungen bzw.
 * Protokolleinträge pro Anfrage (fatale Fehler und Exceptions immer).
 * Kein Cookie, keine Formulardaten, kein Query-String, keine IP-Adresse; Texte laufen durch Redact.
 * Wirft nie und ändert TYPO3s eigene Fehlerbehandlung nicht.
 */
final class Reporter
{
    public const VERSION = '1.3.0';

    /** E_ERROR (1) | E_PARSE (4) | E_CORE_ERROR (16) | E_COMPILE_ERROR (64) */
    private const FATAL_MASK = 85;

    private const DEDUPE_SECONDS = 300;

    private const GLOBAL_MAX = 30;

    private const GLOBAL_WINDOW = 600;

    /** Höchstens so viele Warnungen/Protokolleinträge pro Anfrage in der Warteschlange (fatale Fehler und Exceptions immer). */
    private const REQUEST_MAX = 5;

    /** Gesamtzeit in Sekunden für das Senden der Warteschlange am Ende einer Anfrage. */
    private const SEND_BUDGET = 3.0;

    /** Timeout je Meldung in Sekunden. */
    private const SEND_TIMEOUT = 2.0;

    private const MAX_FRAMES = 30;

    private const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    /** @var callable|null */
    private static $prevExceptionHandler = null;

    /** @var callable|null */
    private static $prevErrorHandler = null;

    private static bool $registered = false;

    /** Rekursionsschutz: während des Meldens wird nichts erneut gemeldet. */
    private static bool $busy = false;

    /** @var array<string, bool> In dieser Anfrage schon gemeldete Fehler */
    private static array $reported = [];

    /** Eine nicht abgefangene Exception wurde gemeldet → das „Uncaught …“ beim Shutdown überspringen */
    private static bool $exceptionReported = false;

    /** @var array<int, array<string, mixed>> */
    private static array $queue = [];

    /** Kleine Reserve, die nach „Allowed memory size exhausted“ freigegeben wird, um noch melden zu können. */
    private static ?string $memoryReserve = null;

    /** @var array<string, mixed>|null */
    private static ?array $config = null;

    private static ?string $requestId = null;

    private static bool $responseFinished = false;

    /** bugd.one war in dieser Anfrage nicht erreichbar → nichts weiter senden. */
    private static bool $transportFailed = false;

    private function __construct()
    {
    }

    /** Aus ext_localconf.php: Handler und Log-Writer registrieren, wenn die Erfassung eingeschaltet ist. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        try {
            $config = Config::phpErrors();
            if ($config !== null) {
                self::$registered    = true;
                self::$config        = $config;
                self::$memoryReserve = \str_repeat(' ', 32768);

                self::$prevExceptionHandler = \set_exception_handler([self::class, 'handleException']);
                \register_shutdown_function([self::class, 'handleShutdown']);
                if ($config['warnings'] === true) {
                    self::$prevErrorHandler = \set_error_handler([self::class, 'handleError']);
                }
                self::registerLogWriter($config['warnings'] === true ? 'warning' : 'error');
            }
            // Bestand und stille Fehler: eigene Shutdown-Funktion, läuft nach handleShutdown().
            if (Config::health() !== null) {
                Health::register();
            }
        } catch (\Throwable $e) {
            // nie die Website stören
        }
    }

    /** true, wenn die PHP-Fehlererfassung in dieser Anfrage aktiv ist (Request-ID, stille Fehler). */
    public static function isActive(): bool
    {
        return self::$registered && self::$config !== null;
    }

    /**
     * Zufällige Kennung dieser Anfrage (32 Hex-Zeichen), einmal erzeugt und wiederverwendet. Geht mit
     * jedem PHP-Fehler der Anfrage mit (context.request_id) und an den Browser (Header
     * X-Bugdone-Request und Meta-Tag), damit bugd.one Server- und Browserfehler desselben Aufrufs
     * verknüpfen kann. Kein Personenbezug.
     */
    public static function requestId(): string
    {
        if (self::$requestId === null) {
            try {
                self::$requestId = \bin2hex(\random_bytes(16));
            } catch (\Throwable $e) {
                self::$requestId = \md5(\uniqid((string) \mt_rand(), true));
            }
        }

        return self::$requestId;
    }

    /**
     * Stillen Fehler einreihen (Problem ohne PHP-Fehler, z. B. Scheduler hängt): eine feste Stack-Zeile
     * „silent:<prüfung>“, damit jede Prüfung genau eine Crash-Gruppe in bugd.one bildet. Wie oft eine
     * Prüfung meldet, begrenzt Health (6 Stunden); die lokale Drossel gilt zusätzlich. Gesendet wird mit
     * sendQueued().
     *
     * @param array<string, scalar> $context Zahlen und technische Namen, nichts Personenbezogenes
     */
    public static function reportSilent(string $check, string $message, array $context = []): bool
    {
        if (self::$busy || self::$config === null) {
            return false;
        }
        $check = (string) \preg_replace('/[^a-z0-9_]/', '', \strtolower($check));
        if ($check === '') {
            return false;
        }
        self::$busy = true;
        try {
            if (!self::allow(\md5('silent|' . $check . '|' . $message))) {
                return false;
            }
            $typo3   = Config::typo3Version();
            $ctx     = [
                'silent_check'        => $check,
                'php_version'         => \PHP_VERSION,
                'typo3_version'       => $typo3,
                'request_type'        => self::requestType(),
                'application_context' => self::applicationContext(),
                'request_id'          => self::requestId(),
            ];
            foreach ($context as $k => $v) {
                if (\is_string($k) && \is_scalar($v)) {
                    $ctx[$k] = \is_string($v) ? Redact::truncate(Redact::text($v), 200) : $v;
                }
            }
            self::$queue[] = [
                'message'     => Redact::truncate(Redact::text($message), 1000),
                'stack'       => 'silent:' . $check,
                'platform'    => 'php',
                'type'        => 'SilentFailure',
                'release'     => (string) self::$config['release'],
                'environment' => Config::environmentOrProduction((string) self::$config['environment']),
                'user_agent'  => 'PHP/' . \PHP_VERSION . ' TYPO3/' . $typo3,
                'context'     => $ctx,
            ];

            return true;
        } catch (\Throwable $e) {
            return false;
        } finally {
            self::$busy = false;
        }
    }

    /** Eingereihte Meldungen jetzt senden (für Health, nach der Shutdown-Funktion des Reporters). */
    public static function sendQueued(): void
    {
        self::flush();
    }

    /**
     * Bestand senden: POST {host}/api/v1/components (Server-Key), nach der Antwort an den Besucher.
     *
     * @return int HTTP-Status, 0 bei Verbindungsfehler
     */
    public static function sendComponents(string $json, string $key, string $host): int
    {
        if (self::$transportFailed) {
            return 0;
        }
        // Kann die Antwort nicht vorher abgeschlossen werden (Apache mod_php), wartet der Besucher mit:
        // dann kürzer warten (der Bestand wird bei einem Fehlschlag später erneut gesendet).
        $timeout = self::finishResponse() ? self::SEND_TIMEOUT : 1.0;
        $busy       = self::$busy;
        self::$busy = true;
        try {
            return self::postJson('/api/v1/components', $json, $key, $host, $timeout)['status'];
        } catch (\Throwable $e) {
            return 0;
        } finally {
            self::$busy = $busy;
        }
    }

    /**
     * Antwort an den Besucher abschließen, bevor gesendet wird (PHP-FPM, LiteSpeed; nicht in der CLI).
     * true, wenn niemand mehr wartet (CLI oder Antwort abgeschlossen).
     */
    private static function finishResponse(): bool
    {
        if (\PHP_SAPI === 'cli') {
            return true;
        }
        if (!self::$responseFinished) {
            if (\function_exists('fastcgi_finish_request')) {
                self::$responseFinished = \fastcgi_finish_request();
            } elseif (\function_exists('litespeed_finish_request')) {
                self::$responseFinished = \litespeed_finish_request();
            }
        }

        return self::$responseFinished;
    }

    /**
     * Log-Writer an der Wurzel der LOG-Konfiguration und an jeder spezielleren writerConfiguration
     * eintragen: TYPO3 nimmt pro Komponente die speziellste Konfiguration (keine Zusammenführung).
     * Deprecation-Protokolle bleiben außen vor. Gilt für Logger, die nach ext_localconf.php entstehen
     * (u. a. Inhaltselement-Fehler, Scheduler, Extbase); früh erzeugte Logger fängt der Exception-Handler ab.
     */
    private static function registerLogWriter(string $minimumLevel): void
    {
        if (!isset($GLOBALS['TYPO3_CONF_VARS']['LOG']) || !\is_array($GLOBALS['TYPO3_CONF_VARS']['LOG'])) {
            $GLOBALS['TYPO3_CONF_VARS']['LOG'] = [];
        }
        self::addWriter($GLOBALS['TYPO3_CONF_VARS']['LOG'], $minimumLevel, []);
    }

    /**
     * @param array<string|int, mixed> $node
     * @param array<int, string>       $path
     */
    private static function addWriter(array &$node, string $level, array $path): void
    {
        if (\in_array('deprecations', $path, true)) {
            return;
        }
        if ($path === [] && (!isset($node['writerConfiguration']) || !\is_array($node['writerConfiguration']))) {
            $node['writerConfiguration'] = [];
        }
        if (isset($node['writerConfiguration']) && \is_array($node['writerConfiguration'])) {
            $node['writerConfiguration'][$level][BugdoneWriter::class] = [];
        }
        foreach ($node as $key => &$child) {
            if ($key === 'writerConfiguration' || $key === 'processorConfiguration' || !\is_array($child)) {
                continue;
            }
            self::addWriter($child, $level, \array_merge($path, [(string) $key]));
        }
        unset($child);
    }

    /**
     * Nicht abgefangene Exception: melden, dann TYPO3s Handler wie gewohnt.
     *
     * @throws \Throwable wenn es keinen vorherigen Handler gibt (PHP behandelt sie dann wie üblich)
     */
    public static function handleException(\Throwable $e): void
    {
        static $handling = false;
        if ($handling) {
            return;
        }
        $handling = true;
        try {
            if (self::reportThrowable($e, ['handled_by' => 'exception_handler'])) {
                self::$exceptionReported = true;
            }
        } catch (\Throwable $ignored) {
        }
        if (\is_callable(self::$prevExceptionHandler)) {
            \call_user_func(self::$prevExceptionHandler, $e);

            return;
        }
        throw $e;
    }

    /**
     * Warnungen/Hinweise (nur wenn eingeschaltet). Meldet und gibt IMMER an den vorherigen Handler
     * (TYPO3) weiter. Fehler, die TYPO3 als Exception wirft (SYS/exceptionalErrors), meldet der
     * Exception-Weg – hier nicht doppelt.
     *
     * @param mixed $errno
     * @param mixed $errstr
     * @param mixed $errfile
     * @param mixed $errline
     * @return bool
     */
    public static function handleError($errno, $errstr, $errfile = '', $errline = 0)
    {
        try {
            $errno       = (int) $errno;
            $wanted      = \E_WARNING | \E_USER_WARNING | \E_NOTICE | \E_USER_NOTICE | \E_RECOVERABLE_ERROR;
            $exceptional = (int) ($GLOBALS['TYPO3_CONF_VARS']['SYS']['exceptionalErrors'] ?? 0);
            // error_reporting() berücksichtigt den @-Operator
            if (($errno & $wanted) && (\error_reporting() & $errno) && !($exceptional & $errno) && !self::$busy) {
                $trace = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_FRAMES + 3);
                \array_shift($trace);
                self::report([
                    'type'    => self::errorName($errno),
                    'message' => (string) $errstr,
                    'file'    => (string) $errfile,
                    'line'    => (int) $errline,
                    'trace'   => $trace,
                    'label'   => self::errorName($errno),
                ]);
            }
        } catch (\Throwable $ignored) {
        }
        if (\is_callable(self::$prevErrorHandler)) {
            return (bool) \call_user_func(self::$prevErrorHandler, $errno, $errstr, $errfile, $errline);
        }

        return false;
    }

    /**
     * Shutdown: fatale Fehler melden und die Warteschlange senden.
     */
    public static function handleShutdown(): void
    {
        try {
            self::$memoryReserve = null;
            $error = \error_get_last();
            if (\is_array($error) && isset($error['type'])) {
                $type    = (int) $error['type'];
                $message = isset($error['message']) ? (string) $error['message'] : '';
                $isFatal = ($type & self::FATAL_MASK) !== 0 || $type === \E_USER_ERROR;
                if ($isFatal && !(self::$exceptionReported && \strpos($message, 'Uncaught ') === 0)) {
                    self::raiseMemoryLimit($message);
                    $parsed = self::parseFatalMessage($message);
                    self::report([
                        'type'    => $parsed['class'] !== '' ? $parsed['class'] : self::errorName($type),
                        'message' => $parsed['message'],
                        'file'    => isset($error['file']) ? (string) $error['file'] : '',
                        'line'    => isset($error['line']) ? (int) $error['line'] : 0,
                        'trace'   => $parsed['trace'],
                        'label'   => self::errorName($type),
                        'fatal'   => true,
                    ], ['handled_by' => 'shutdown']);
                }
            }
            self::flush();
        } catch (\Throwable $ignored) {
        }
    }

    /** Vom Log-Writer: Protokolleintrag ab „error“ (bzw. „warning“) melden. */
    public static function reportLogRecord(LogRecord $record): void
    {
        if (self::$busy || !self::$registered) {
            return;
        }
        try {
            $component = (string) $record->getComponent();
            if (\strpos($component, 'Mignuti.Bugdone') === 0 || \strpos($component, 'Mignuti\\Bugdone') === 0) {
                return;
            }
            $level = self::levelName($record->getLevel());
            $data  = $record->getData();
            $data  = \is_array($data) ? $data : [];
            $extra = [
                'component'  => Redact::truncate($component, 200),
                'log_level'  => $level,
                'handled_by' => 'log',
            ];
            $exception = $data['exception'] ?? null;
            if ($exception instanceof \Throwable) {
                self::reportThrowable($exception, $extra);

                return;
            }
            $trace = self::callerTrace();
            self::report([
                'type'    => 'TYPO3.Log.' . \ucfirst($level),
                'message' => self::interpolate((string) $record->getMessage(), $data),
                'file'    => isset($trace[0]['file']) ? (string) $trace[0]['file'] : '',
                'line'    => isset($trace[0]['line']) ? (int) $trace[0]['line'] : 0,
                'trace'   => \array_slice($trace, 1),
                'label'   => 'log:' . $level,
            ], $extra);
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * @param array<string, mixed> $extra zusätzlicher Kontext
     */
    public static function reportThrowable(\Throwable $e, array $extra = []): bool
    {
        $message = $e->getMessage();
        $code    = $e->getCode();
        if (\is_int($code) && $code !== 0) {
            $extra['exception_code'] = $code;
        }

        return self::report([
            'type'    => \get_class($e),
            'message' => $message !== '' ? $message : \get_class($e),
            'file'    => $e->getFile(),
            'line'    => $e->getLine(),
            'trace'   => $e->getTrace(),
            'label'   => \get_class($e),
            'fatal'   => true,
        ], $extra);
    }

    /**
     * Drosseln und einreihen (gesendet wird erst in handleShutdown()). Die Grenze pro Anfrage zählt nur
     * eingereihte Meldungen (gedrosselte verbrauchen sie nicht) und gilt nie für fatale Fehler und
     * Exceptions – ein fataler Fehler nach mehreren Warnungen geht so nicht verloren.
     *
     * @param array<string, mixed> $error type, message, file, line, trace, label, fatal (optional)
     * @param array<string, mixed> $extra
     */
    public static function report(array $error, array $extra = []): bool
    {
        if (self::$busy || self::$config === null) {
            return false;
        }
        self::$busy = true;
        try {
            $hash = \md5($error['type'] . '|' . $error['message'] . '|' . $error['file'] . '|' . $error['line']);
            if (isset(self::$reported[$hash])) {
                return false;
            }
            self::$reported[$hash] = true;
            if (empty($error['fatal']) && \count(self::$queue) >= self::REQUEST_MAX) {
                return false;
            }
            if (!self::allow($hash)) {
                return false;
            }
            self::$queue[] = self::buildPayload($error, $extra, self::$config);

            return true;
        } catch (\Throwable $ignored) {
            return false;
        } finally {
            self::$busy = false;
        }
    }

    /**
     * Testfehler (Befehl bugdone:test). Ohne Drossel, immer als „development“ (keine Benachrichtigungen).
     *
     * @return array{ok: bool, message: string}
     */
    public static function sendTest(): array
    {
        $config = Config::phpErrors(false);
        if ($config === null) {
            return ['ok' => false, 'message' => 'No valid server key (bk_server_…): set the environment variable BUGDONE_SERVER_KEY or enter it in the extension configuration "bugdone" (Admin Tools → Settings → Extension Configuration).'];
        }
        $payload = self::buildPayload([
            'type'    => 'BugdoneTestError',
            'message' => 'bugd.one test error from TYPO3 - you can ignore this crash.',
            'file'    => __FILE__,
            'line'    => __LINE__,
            'trace'   => [['file' => __FILE__, 'line' => __LINE__, 'function' => 'sendTest', 'class' => self::class, 'type' => '::']],
            'label'   => 'BugdoneTestError',
        ], ['handled_by' => 'test'], $config);
        $payload['environment'] = 'development';

        $result = self::post($payload, $config['serverKey'], $config['host'], 10.0);
        if ($result['ok']) {
            $hint = Config::isOn($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['bugdone']['phpErrors'] ?? '')
                ? ''
                : ' Note: "Report PHP errors" is still switched off in the extension configuration.';

            return ['ok' => true, 'message' => 'Test error sent (environment: development – no notifications). Check bugd.one → Crashes.' . $hint];
        }
        if ($result['status'] === 0) {
            return ['ok' => false, 'message' => 'bugd.one could not be reached: ' . $result['error']];
        }
        if ($result['status'] === 401 || ($result['status'] === 403 && \in_array($result['code'], ['invalid_api_key', 'server_key_required'], true))) {
            return ['ok' => false, 'message' => 'Server key invalid – copy it again from bugd.one → Project → Settings.'];
        }
        if ($result['status'] === 403) {
            return ['ok' => false, 'message' => 'bugd.one refused the request (no active plan or read-only project). Check your plan in the bugd.one dashboard.'];
        }
        if ($result['status'] === 429) {
            return ['ok' => false, 'message' => 'Too many requests or quota used up. Please try again later.'];
        }

        return ['ok' => false, 'message' => 'bugd.one answered with an unexpected status (HTTP ' . $result['status'] . ').'];
    }

    /**
     * @param array<string, mixed> $error
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function buildPayload(array $error, array $extra, array $config): array
    {
        $type    = Redact::truncate((string) \preg_replace('/[^A-Za-z0-9_\\\\:.-]/', '', (string) $error['type']), 100);
        $message = Redact::truncate(Redact::text((string) $error['message']), 1000);
        if (\trim($message) === '') {
            $message = $type !== '' ? $type : 'PHP error';
        }
        $file  = (string) $error['file'];
        $stack = Redact::truncate(Redact::text(self::formatStack($file, (int) $error['line'], $error['trace'], (string) $error['label'])), 20000);

        $typo3   = Config::typo3Version();
        $context = [
            'php_version'         => \PHP_VERSION,
            'typo3_version'       => $typo3,
            'request_type'        => self::requestType(),
            'request'             => self::requestMethod(),
            'application_context' => self::applicationContext(),
            'request_id'          => self::requestId(),
        ];
        foreach ($extra as $k => $v) {
            if (\is_scalar($v)) {
                $context[$k] = \is_string($v) ? Redact::truncate(Redact::text($v), 200) : $v;
            }
        }
        $extension = self::extensionFromFile($file);
        if ($extension !== '') {
            $context['extension'] = $extension;
        } else {
            $inStack = self::extensionInTrace($error['trace']);
            if ($inStack !== '') {
                $context['extension_in_stack'] = $inStack;
            }
        }
        // Extension-Key (auch bei Composer-Pfaden vendor/<vendor>/<paket>/) für die Update-Zuordnung
        // in bugd.one („Seit dem Update von …“): plugin = Fehlerort, plugin_in_stack = erster Aufrufer.
        $key = Health::extensionKeyForFile($file);
        if ($key !== '') {
            $context['plugin'] = $key;
        } elseif (\is_array($error['trace'])) {
            foreach (\array_slice($error['trace'], 0, 15) as $frame) {
                $key = \is_array($frame) && isset($frame['file']) ? Health::extensionKeyForFile((string) $frame['file']) : '';
                // Die eigene Middleware umschließt jede Frontend-Anfrage – nie als Verursacher nennen.
                if ($key !== '' && $key !== 'bugdone') {
                    $context['plugin_in_stack'] = $key;
                    break;
                }
            }
        }

        $payload = [
            'message'     => $message,
            'stack'       => $stack,
            'platform'    => 'php',
            'type'        => $type,
            'release'     => (string) $config['release'],
            'environment' => Config::environmentOrProduction((string) $config['environment']),
            'user_agent'  => 'PHP/' . \PHP_VERSION . ' TYPO3/' . $typo3,
            'context'     => $context,
        ];
        $url = self::requestUrl();
        if ($url !== '') {
            $payload['url'] = $url;
        }

        return $payload;
    }

    /**
     * Warteschlange senden – nach der Antwort an den Besucher, wo der Server das unterstützt.
     * Höchstens SEND_BUDGET Sekunden insgesamt; nach einem Verbindungsfehler (bugd.one nicht
     * erreichbar) wird der Rest verworfen, statt für jede Meldung erneut auf den Timeout zu warten.
     */
    private static function flush(): void
    {
        if (self::$queue === [] || self::$config === null) {
            self::$queue = [];

            return;
        }
        if (self::$transportFailed) {
            self::$queue = [];

            return;
        }
        self::finishResponse();
        self::$busy = true;
        $deadline   = \microtime(true) + self::SEND_BUDGET;
        try {
            while (self::$queue !== []) {
                $remaining = $deadline - \microtime(true);
                if ($remaining < 0.5) {
                    break;
                }
                $payload = \array_shift(self::$queue);
                $result  = self::post($payload, (string) self::$config['serverKey'], (string) self::$config['host'], \min(self::SEND_TIMEOUT, $remaining));
                if ($result['status'] === 0 && $result['transport']) {
                    self::$transportFailed = true;
                    break;
                }
            }
        } catch (\Throwable $ignored) {
        } finally {
            self::$queue = [];
            self::$busy  = false;
        }
    }

    /**
     * POST {host}/api/v1/crashes – cURL, sonst PHP-Streams. Kein TYPO3-HTTP-Client (dessen
     * Protokollierung könnte im Fehlerfall wieder hier landen).
     *
     * @param array<string, mixed> $payload
     * @param float                $timeout Sekunden (Verbindung und gesamte Anfrage)
     * @return array{ok: bool, status: int, error: string, code: string, transport: bool}
     *   transport = true: keine HTTP-Antwort (Verbindung, DNS, TLS, Timeout)
     */
    private static function post(array $payload, string $key, string $host, float $timeout): array
    {
        $json = \json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (!\is_string($json)) {
            return ['ok' => false, 'status' => 0, 'error' => 'JSON encoding failed', 'code' => '', 'transport' => false];
        }

        return self::postJson('/api/v1/crashes', $json, $key, $host, $timeout);
    }

    /**
     * @return array{ok: bool, status: int, error: string, code: string, transport: bool}
     */
    private static function postJson(string $path, string $json, string $key, string $host, float $timeout): array
    {
        $timeoutMs = \max(100, (int) \round($timeout * 1000));
        $url     = $host . $path;
        $headers = [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: bugdone-typo3/' . self::VERSION,
        ];
        $status = 0;
        $body   = '';
        $error  = '';
        if (\function_exists('curl_init')) {
            $ch = \curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'status' => 0, 'error' => 'cURL init failed', 'code' => '', 'transport' => false];
            }
            \curl_setopt_array($ch, [
                \CURLOPT_POST           => true,
                \CURLOPT_POSTFIELDS     => $json,
                \CURLOPT_HTTPHEADER     => $headers,
                \CURLOPT_RETURNTRANSFER => true,
                \CURLOPT_FOLLOWLOCATION => false,
                \CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
                \CURLOPT_TIMEOUT_MS        => $timeoutMs,
                // Ohne NOSIGNAL bricht cURL Timeouts unter einer Sekunde mit manchen Resolvern sofort ab.
                \CURLOPT_NOSIGNAL          => true,
            ]);
            $response = \curl_exec($ch);
            $status   = (int) \curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
            $body     = \is_string($response) ? $response : '';
            $error    = $response === false ? \curl_error($ch) : '';
            // Kein curl_close(): seit PHP 8.0 wirkungslos, ab 8.5 veraltet. unset() gibt das Handle frei.
            unset($ch);
        } else {
            $context = \stream_context_create([
                'http' => [
                    'method'          => 'POST',
                    'header'          => \implode("\r\n", $headers),
                    'content'         => $json,
                    'timeout'         => $timeoutMs / 1000,
                    'ignore_errors'   => true,
                    'follow_location' => 0,
                ],
            ]);
            $response = @\file_get_contents($url, false, $context);
            $body     = \is_string($response) ? $response : '';
            // PHP 8.4+: http_get_last_response_headers(); davor die von PHP befüllte lokale Variable.
            // Deren Name steht absichtlich nicht wörtlich im Code: PHP 8.5 meldet sie sonst schon
            // beim Kompilieren als veraltet.
            $legacyHeaders   = 'http_response_header';
            $responseHeaders = \function_exists('http_get_last_response_headers')
                ? (\http_get_last_response_headers() ?? [])
                : (isset($$legacyHeaders) && \is_array($$legacyHeaders) ? $$legacyHeaders : []);
            if (isset($responseHeaders[0]) && \preg_match('~^HTTP/\S+\s+(\d{3})~', (string) $responseHeaders[0], $m) === 1) {
                $status = (int) $m[1];
            }
            if ($response === false && $status === 0) {
                $error = 'connection failed';
            }
        }
        $data = \json_decode($body, true);

        return [
            'ok'        => $status >= 200 && $status < 300,
            'status'    => $status,
            'error'     => \is_array($data) && isset($data['error']) && \is_string($data['error']) ? $data['error'] : $error,
            'code'      => \is_array($data) && isset($data['code']) && \is_string($data['code']) ? $data['code'] : '',
            'transport' => $status === 0,
        ];
    }

    /**
     * Lokale Drossel über eine Datei in var/bugdone (Sperre per flock): derselbe Fehler höchstens alle
     * 5 Minuten, höchstens 30 Meldungen pro 10 Minuten. Ohne beschreibbares Verzeichnis: erlauben.
     */
    private static function allow(string $hash): bool
    {
        $dir = self::stateDir();
        if ($dir === '') {
            return true;
        }
        $fh = self::openStateFile($dir, 'throttle');
        if ($fh === false) {
            return true;
        }
        try {
            if (!\flock($fh, \LOCK_EX)) {
                return true;
            }
            $raw   = \stream_get_contents($fh);
            $state = \is_string($raw) && $raw !== '' ? \json_decode($raw, true) : null;
            $state = \is_array($state) ? $state : [];
            $now   = \time();
            $seen  = isset($state['seen']) && \is_array($state['seen']) ? $state['seen'] : [];
            foreach ($seen as $h => $t) {
                if (!\is_int($t) || $now - $t > self::DEDUPE_SECONDS) {
                    unset($seen[$h]);
                }
            }
            $key = \substr($hash, 0, 20);
            if (isset($seen[$key])) {
                return false;
            }
            $start = (int) ($state['start'] ?? 0);
            $count = (int) ($state['count'] ?? 0);
            if ($now - $start > self::GLOBAL_WINDOW) {
                $start = $now;
                $count = 0;
            }
            if ($count >= self::GLOBAL_MAX) {
                return false;
            }
            $seen[$key] = $now;
            \ftruncate($fh, 0);
            \rewind($fh);
            \fwrite($fh, (string) \json_encode(['start' => $start, 'count' => $count + 1, 'seen' => $seen]));
            \fflush($fh);

            return true;
        } catch (\Throwable $e) {
            return true;
        } finally {
            @\flock($fh, \LOCK_UN);
            @\fclose($fh);
        }
    }

    public static function stateDir(): string
    {
        try {
            $dir = \rtrim(Environment::getVarPath(), '/') . '/bugdone';
        } catch (\Throwable $e) {
            return '';
        }

        return self::ensureDir($dir);
    }

    /**
     * Ordner anlegen (0775, nie 0777; Symlinks werden nicht benutzt). Legt ihn root an (Kommandozeile),
     * bekommt er Besitzer und Gruppe des übergeordneten Ordners, damit der Webserver weiter hineinschreiben kann.
     */
    public static function ensureDir(string $dir): string
    {
        if (\is_link($dir)) {
            return '';
        }
        if (!\is_dir($dir)) {
            if (!@\mkdir($dir, 0775, true) && !\is_dir($dir)) {
                return '';
            }
            self::adoptParentOwner($dir);
        }

        return !\is_link($dir) && \is_writable($dir) ? $dir : '';
    }

    /** Als root angelegter Ordner: Besitzer/Gruppe des Elternordners übernehmen (lchown folgt keinem Symlink). */
    private static function adoptParentOwner(string $dir): void
    {
        if (!\function_exists('posix_geteuid') || \posix_geteuid() !== 0 || !\function_exists('lchown')) {
            return;
        }
        $parent = @\stat(\dirname($dir));
        if (!\is_array($parent) || (int) $parent['uid'] === 0) {
            return;
        }
        @\lchown($dir, (int) $parent['uid']);
        @\lchgrp($dir, (int) $parent['gid']);
    }

    /**
     * Die Zustandsdatei, die tatsächlich benutzt wird – dieselbe Regel für Lesen („ist etwas fällig?“) und
     * Schreiben: <name>.json, wenn sie fehlt oder dem effektiven Benutzer gehört, sonst (z. B. von root in der
     * Kommandozeile angelegt) <name>-<uid>.json. '' = nicht speicherbar (auch, wenn ein Symlink im Weg liegt).
     */
    public static function stateFilePath(string $dir, string $name): string
    {
        if ($dir === '') {
            return '';
        }
        \clearstatcache();
        $euid  = \function_exists('posix_geteuid') ? (int) \posix_geteuid() : -1;
        $files = [$dir . '/' . $name . '.json'];
        if ($euid >= 0) {
            $files[] = $dir . '/' . $name . '-' . $euid . '.json';
        }
        foreach ($files as $file) {
            if (\is_link($file)) {
                return '';
            }
            if (!\file_exists($file)) {
                return $file;
            }
            if (\is_file($file) && \is_writable($file) && ($euid < 0 || (int) @\fileowner($file) === $euid)) {
                return $file;
            }
        }

        return '';
    }

    /**
     * Zustandsdatei öffnen (lesen + schreiben, ohne zu kürzen; Datei laut stateFilePath()). false = nicht
     * speicherbar.
     *
     * @return resource|false
     */
    public static function openStateFile(string $dir, string $name)
    {
        $file = self::stateFilePath($dir, $name);

        return $file === '' ? false : self::openSafe($file);
    }

    /**
     * Sicher öffnen: neue Dateien nur exklusiv (x+, folgt keinem Symlink, 0664), vorhandene mit r+ (legt nichts
     * an). Danach muss der Pfad noch genau auf die geöffnete Datei zeigen (kein Symlink, kein harter Link), sie
     * eine reguläre Datei sein und – wenn posix verfügbar – dem effektiven Benutzer gehören; sonst wird nichts
     * geschrieben. Schützt eine als root laufende Kommandozeile vor untergeschobenen Links auf Systemdateien.
     *
     * @return resource|false
     */
    public static function openSafe(string $file)
    {
        if (\is_link($file)) {
            return false;
        }
        $mask = \umask(0002);
        $fh   = @\fopen($file, 'x+');
        \umask($mask);
        if ($fh === false) {
            $fh = @\fopen($file, 'r+');
        }
        if ($fh === false) {
            return false;
        }
        $st = @\fstat($fh);
        $ln = @\lstat($file);
        $ok = \is_array($st) && \is_array($ln)
            && ((int) $st['mode'] & 0170000) === 0100000
            && ((int) $ln['mode'] & 0170000) === 0100000
            && (int) $st['nlink'] === 1
            && (\DIRECTORY_SEPARATOR === '\\' || ((int) $st['ino'] === (int) $ln['ino'] && (int) $st['dev'] === (int) $ln['dev']))
            && (!\function_exists('posix_geteuid') || (int) $st['uid'] === (int) \posix_geteuid());
        if (!$ok) {
            @\fclose($fh);

            return false;
        }

        return $fh;
    }

    /**
     * Stack im PHP-Stil „#N datei(zeile): funktion()“ (ohne Argumente); #0 ist der Fehlerort.
     *
     * @param mixed $trace getTrace()-Frames oder bereits formatierte Zeilen
     */
    private static function formatStack(string $file, int $line, $trace, string $label): string
    {
        $lines = ['#0 ' . Redact::file($file) . '(' . $line . '): [' . $label . ']'];
        $n     = 1;
        if (\is_string($trace)) {
            foreach ((array) \preg_split('/\r?\n/', $trace) as $row) {
                if ($n > self::MAX_FRAMES) {
                    break;
                }
                if (\preg_match('/^#\d+\s+(.*)$/', (string) $row, $m) === 1) {
                    $lines[] = '#' . $n . ' ' . Redact::file($m[1]);
                    $n++;
                }
            }
        } elseif (\is_array($trace)) {
            foreach ($trace as $frame) {
                if ($n > self::MAX_FRAMES) {
                    break;
                }
                if (!\is_array($frame)) {
                    continue;
                }
                $func = '';
                if (isset($frame['class'])) {
                    $func .= $frame['class'] . ($frame['type'] ?? '::');
                }
                $func   .= $frame['function'] ?? '{unknown}';
                $where   = isset($frame['file'])
                    ? Redact::file((string) $frame['file']) . '(' . (int) ($frame['line'] ?? 0) . ')'
                    : '[internal function]';
                $lines[] = '#' . $n . ' ' . $where . ': ' . $func . '()';
                $n++;
            }
        }
        $lines[] = '#' . $n . ' {main}';

        return \implode("\n", $lines);
    }

    /**
     * „Uncaught Foo: message in /pfad:12\nStack trace:\n#0 …“ zerlegen.
     *
     * @return array{class: string, message: string, trace: string}
     */
    private static function parseFatalMessage(string $message): array
    {
        $result = ['class' => '', 'message' => $message, 'trace' => ''];
        $pos    = \strpos($message, "\nStack trace:\n");
        if ($pos !== false) {
            $result['trace'] = (string) \substr($message, $pos + \strlen("\nStack trace:\n"));
            $message         = (string) \substr($message, 0, $pos);
        }
        $parts             = \preg_split('/\r?\n/', $message);
        $result['message'] = \is_array($parts) ? (string) $parts[0] : $message;
        if (\preg_match('/^Uncaught ([A-Za-z0-9_\\\\]+):/', $result['message'], $m) === 1) {
            $result['class'] = $m[1];
        }

        return $result;
    }

    private static function raiseMemoryLimit(string $message): void
    {
        if (\strpos($message, 'Allowed memory size') === false || \trim((string) \ini_get('memory_limit')) === '-1') {
            return;
        }
        @\ini_set('memory_limit', (string) (\memory_get_usage(true) + 16 * 1024 * 1024));
    }

    private static function errorName(int $type): string
    {
        $names = [
            \E_ERROR             => 'E_ERROR',
            \E_WARNING           => 'E_WARNING',
            \E_PARSE             => 'E_PARSE',
            \E_NOTICE            => 'E_NOTICE',
            \E_CORE_ERROR        => 'E_CORE_ERROR',
            \E_CORE_WARNING      => 'E_CORE_WARNING',
            \E_COMPILE_ERROR     => 'E_COMPILE_ERROR',
            \E_COMPILE_WARNING   => 'E_COMPILE_WARNING',
            \E_USER_ERROR        => 'E_USER_ERROR',
            \E_USER_WARNING      => 'E_USER_WARNING',
            \E_USER_NOTICE       => 'E_USER_NOTICE',
            \E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
        ];

        return $names[$type] ?? 'E_UNKNOWN';
    }

    /** @param mixed $level PSR-Level-String (TYPO3 11+) oder Zahl (ältere Konfigurationen) */
    private static function levelName($level): string
    {
        if (\is_int($level)) {
            return self::LEVELS[$level] ?? 'error';
        }
        $name = \strtolower((string) $level);

        return \in_array($name, self::LEVELS, true) ? $name : 'error';
    }

    /**
     * Platzhalter {name} im Protokolltext durch skalare Werte ersetzen (wie PSR-3).
     *
     * @param array<string|int, mixed> $data
     */
    private static function interpolate(string $message, array $data): string
    {
        if (\strpos($message, '{') === false) {
            return $message;
        }
        $replace = [];
        foreach ($data as $key => $value) {
            if (\is_scalar($value) || (\is_object($value) && \method_exists($value, '__toString'))) {
                $replace['{' . $key . '}'] = Redact::truncate((string) $value, 300);
            }
        }

        return \strtr($message, $replace);
    }

    /**
     * Aufrufstelle des Loggers: Frames des Logging (TYPO3, PSR, diese Erweiterung) überspringen.
     * Element 0 enthält Datei und Zeile des Logger-Aufrufs.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function callerTrace(): array
    {
        $frames = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_FRAMES + 20);
        $last   = -1;
        foreach ($frames as $i => $frame) {
            $class = isset($frame['class']) ? (string) $frame['class'] : '';
            if ($class !== '' && (\strpos($class, 'Mignuti\\Bugdone\\') === 0 || \strpos($class, 'TYPO3\\CMS\\Core\\Log\\') === 0 || \strpos($class, 'Psr\\Log\\') === 0)) {
                $last = $i;
                continue;
            }
            if ($last >= 0) {
                break;
            }
        }

        return \array_values(\array_slice($frames, \max(0, $last)));
    }

    /**
     * Erweiterung, in der die Datei liegt: typo3conf/ext/<key>, packages/<key>, vendor/<vendor>/<paket>,
     * Core (typo3/sysext/<key> bzw. vendor/typo3/cms-<key>) als „core:<key>“. Sonst ''.
     */
    private static function extensionFromFile(string $file): string
    {
        $f = \str_replace(\chr(92), '/', $file);
        if (\preg_match('~/typo3conf/ext/([A-Za-z0-9_]+)/~', $f, $m) === 1) {
            return $m[1];
        }
        if (\preg_match('~/typo3/sysext/([A-Za-z0-9_]+)/~', $f, $m) === 1) {
            return 'core:' . $m[1];
        }
        if (\preg_match('~/vendor/typo3/cms-([a-z0-9-]+)/~', $f, $m) === 1) {
            return 'core:' . \str_replace('-', '_', $m[1]);
        }
        if (\preg_match('~/vendor/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/~', $f, $m) === 1) {
            return $m[1];
        }
        if (\preg_match('~/packages/([A-Za-z0-9_.-]+)/~', $f, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /**
     * Erste Nicht-Core-Erweiterung im Stack (sonst die erste Core-Erweiterung).
     *
     * @param mixed $trace
     */
    private static function extensionInTrace($trace): string
    {
        if (!\is_array($trace)) {
            return '';
        }
        $core = '';
        foreach (\array_slice($trace, 0, 15) as $frame) {
            if (!\is_array($frame) || !isset($frame['file'])) {
                continue;
            }
            $ext = self::extensionFromFile((string) $frame['file']);
            if ($ext === '') {
                continue;
            }
            if (\strpos($ext, 'core:') !== 0) {
                return $ext;
            }
            if ($core === '') {
                $core = $ext;
            }
        }

        return $core;
    }

    private static function requestType(): string
    {
        try {
            if (Environment::isCli()) {
                return 'cli';
            }
        } catch (\Throwable $e) {
        }
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($request instanceof ServerRequestInterface) {
            $type = $request->getAttribute('applicationType');
            if ($type === 1) {
                return 'frontend';
            }
            if ($type === 2) {
                return 'backend';
            }
        }

        return '';
    }

    private static function requestMethod(): string
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? \strtoupper((string) \preg_replace('/[^A-Za-z]/', '', (string) $_SERVER['REQUEST_METHOD'])) : '';

        return \in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true) ? $method : '';
    }

    private static function applicationContext(): string
    {
        try {
            return (string) Environment::getContext();
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Adresse der Anfrage ohne Query-String, Fragment und Zugangsdaten; '' in der CLI. */
    private static function requestUrl(): string
    {
        $scheme = '';
        $host   = '';
        $path   = '';
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($request instanceof ServerRequestInterface) {
            $uri    = $request->getUri();
            $scheme = $uri->getScheme();
            $host   = $uri->getHost() . ($uri->getPort() !== null ? ':' . $uri->getPort() : '');
            $path   = $uri->getPath();
        } elseif (!empty($_SERVER['HTTP_HOST']) && !empty($_SERVER['REQUEST_URI'])) {
            $https  = !empty($_SERVER['HTTPS']) && \strtolower((string) $_SERVER['HTTPS']) !== 'off';
            $scheme = $https ? 'https' : 'http';
            $host   = (string) $_SERVER['HTTP_HOST'];
            $path   = (string) \parse_url((string) $_SERVER['REQUEST_URI'], \PHP_URL_PATH);
        }
        if (($scheme !== 'http' && $scheme !== 'https') || \preg_match('/^[A-Za-z0-9.:\[\]-]+$/', $host) !== 1) {
            return '';
        }
        $path = Redact::text((string) \preg_replace('/[^\x21-\x7e]/', '', $path));

        return Redact::truncate($scheme . '://' . \strtolower($host) . $path, 500);
    }
}
