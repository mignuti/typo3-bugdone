<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Frontend;

use Mignuti\Bugdone\Support\Config;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * bugd.one für TYPO3: baut die beiden <script>-Blöcke aus den TypoScript-Konstanten –
 * den Crash-Reporter für page.headerData und das Meldeformular für page.footerData
 * (Configuration/TypoScript/setup.typoscript, USER-Objekte).
 *
 * Jeder Wert aus dem Constant Editor wird hier geprüft (Key-Format, Host, Farbe, Auswahllisten)
 * und kodiert ausgegeben (htmlspecialchars für das src-Attribut, json_encode mit HEX-Flags für
 * die Inline-Konfiguration). Fehlt der Key oder ist er ungültig, gibt die Erweiterung nichts aus.
 * Keine Daten von Website-Benutzern (keine IDs, keine E-Mail-Adressen).
 *
 * Ziel: TYPO3 11.5 – 13.4, PHP 7.4+.
 */
final class Snippet
{
    /** Sprachen des Meldeformulars (widget-standalone/src/i18n.ts); andere: Auto-Erkennung. */
    private const LOCALES = ['de', 'en', 'fr', 'es', 'it', 'pt', 'nl', 'pl'];

    private const STYLES = ['pill', 'pill-always', 'icon', 'text', 'tab'];

    private const POSITIONS = ['bottom-right', 'bottom-left'];

    private const JSON_FLAGS = \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT
        | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;

    /**
     * TYPO3 11 setzt die Eigenschaft direkt, ab 12 über setContentObjectRenderer().
     *
     * @var ContentObjectRenderer|null
     */
    public $cObj;

    public function setContentObjectRenderer(ContentObjectRenderer $cObj): void
    {
        $this->cObj = $cObj;
    }

    /**
     * Crash-Reporter für page.headerData ('' wenn aus oder nicht konfiguriert).
     *
     * Das Attribut gibt die Methode in neueren TYPO3-Versionen für TypoScript-Aufrufe frei;
     * PHP 7.4 und ältere TYPO3-Versionen ignorieren es.
     *
     * @param array<string, mixed> $conf
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function head(string $content, array $conf, ?ServerRequestInterface $request = null): string
    {
        $s = $this->settings($conf);
        if ($s === null || $s['jsCapture'] !== true) {
            return '';
        }
        $config = [
            'projectKey' => $s['key'],
            'host'       => $s['host'],
            'release'    => $s['release'],
            // Kein Sitzungs-Signal pro Seitenaufruf (Release-Gesundheit): nur bei Fehlern Daten an bugd.one
            'sessions'   => false,
        ];
        // Fehlgeschlagene Anfragen an die eigene Website (5xx, Netzwerkfehler) als eigene Meldungen
        if ($s['httpErrors'] === true) {
            $config['captureHttpErrors'] = true;
        }
        if ($s['environment'] !== '') {
            $config['environment'] = $s['environment'];
        }

        $json = \json_encode($config, self::JSON_FLAGS);
        if (!\is_string($json)) {
            return '';
        }
        $host = \htmlspecialchars($s['host'], \ENT_QUOTES, 'UTF-8');
        $src  = \htmlspecialchars($s['host'] . '/crash-reporter.umd.js', \ENT_QUOTES, 'UTF-8');

        // Blockiert den Seitenaufbau nicht (defer). Fehler, die vorher passieren, sammelt ein kleiner
        // Puffer und meldet sie nach, sobald der Crash-Reporter gestartet ist (DOMContentLoaded).
        return '<link rel="preconnect" href="' . $host . '" crossorigin>' . "\n"
            . '<script>(function(w,d){var q=[];function e(v){if(v&&v.error&&q.length<10)q.push(v.error)}'
            . 'function r(v){if(v&&q.length<10)q.push(v.reason)}w.addEventListener("error",e);w.addEventListener("unhandledrejection",r);'
            . 'function s(){w.removeEventListener("error",e);w.removeEventListener("unhandledrejection",r);var C=w.BugdoneCrashReporter;'
            . 'if(!C)return;C.initCrashReporter(' . $json . ');for(var i=0;i<q.length;i++){C.captureException(q[i],{phase:"page-load"})}q=[]}'
            . 'if(d.readyState==="loading"){d.addEventListener("DOMContentLoaded",s)}else{s()}})(window,document);</script>' . "\n"
            . '<script defer src="' . $src . '"></script>';
    }

    /**
     * Meldeformular für page.footerData ('' wenn aus oder nicht konfiguriert).
     *
     * @param array<string, mixed> $conf
     */
    #[\TYPO3\CMS\Core\Attribute\AsAllowedCallable]
    public function body(string $content, array $conf, ?ServerRequestInterface $request = null): string
    {
        $s = $this->settings($conf);
        if ($s === null || $s['widget'] !== true) {
            return '';
        }
        $config = [
            'projectKey' => $s['key'],
            'host'       => $s['host'],
            'position'   => $s['position'],
            'appVersion' => $s['release'],
        ];
        if ($s['style'] !== 'pill') {
            $config['triggerStyle'] = $s['style'];
        }
        // Abstand vom Rand nur, wenn gesetzt (sonst Standard 16 px im Widget; gilt nicht für „tab“).
        if ($s['offsetX'] !== null) {
            $config['offsetX'] = $s['offsetX'];
        }
        if ($s['offsetY'] !== null) {
            $config['offsetY'] = $s['offsetY'];
        }
        if ($s['color'] !== '') {
            $config['primaryColor'] = $s['color'];
        }
        $locale = $this->locale($request);
        if ($locale !== '') {
            $config['locale'] = $locale;
        }
        if ($s['environment'] !== '') {
            $config['environment'] = $s['environment'];
        }
        // Einwilligungstext verlinkt auf die Datenschutzerklärung der Website
        // (der Website-Betreiber ist Verantwortlicher für die Meldungen).
        $privacy = $this->privacyUrl($s['privacyPage']);
        if ($privacy !== '') {
            $config['privacyUrl'] = $privacy;
        }

        $json = \json_encode($config, self::JSON_FLAGS);
        $src  = \json_encode($s['host'] . '/widget.umd.js', self::JSON_FLAGS);
        if (!\is_string($json) || !\is_string($src)) {
            return '';
        }

        // Meldeknopf erst nach dem load-Ereignis laden (wenn der Browser Zeit hat, spätestens nach 3 s).
        return '<script>(function(w,d){function l(){var s=d.createElement("script");s.src=' . $src . ';s.async=true;'
            . 's.onload=function(){if(w.Bugdone){w.Bugdone.initBugdone(' . $json . ')}};(d.head||d.body).appendChild(s)}'
            . 'function i(){if(w.requestIdleCallback){w.requestIdleCallback(l,{timeout:3000})}else{setTimeout(l,200)}}'
            . 'if(d.readyState==="complete"){i()}else{w.addEventListener("load",i)}})(window,document);</script>';
    }

    /**
     * Prüft die Konstanten (übergeben als settings.* im USER-Objekt).
     * null = nichts ausgeben (Key fehlt/ungültig, Host ungültig oder alles aus).
     *
     * @param array<string, mixed> $conf
     * @return array<string, mixed>|null
     */
    private function settings(array $conf): ?array
    {
        $raw = isset($conf['settings.']) && \is_array($conf['settings.']) ? $conf['settings.'] : [];
        $get = static function (string $name) use ($raw): string {
            $value = $raw[$name] ?? '';

            return \is_scalar($value) ? \trim((string) $value) : '';
        };

        $key = $get('projectKey');
        if (\preg_match(Config::PUBLISHABLE_KEY_PATTERN, $key) !== 1) {
            return null;
        }
        $widget    = $get('widget') === '1';
        $jsCapture = $get('jsCapture') === '1';
        if (!$widget && !$jsCapture) {
            return null;
        }
        $host = Config::normalizeHost($get('host'));
        if ($host === '') {
            return null;
        }
        $style    = $get('buttonStyle');
        $position = $get('position');
        $release  = Config::truncate($get('release'), 100);

        return [
            'key'         => $key,
            'host'        => $host,
            'widget'      => $widget,
            'jsCapture'   => $jsCapture,
            'httpErrors'  => $get('httpErrors') === '1',
            'environment' => Config::environment($get('environment')),
            'style'       => \in_array($style, self::STYLES, true) ? $style : 'pill',
            'position'    => \in_array($position, self::POSITIONS, true) ? $position : 'bottom-right',
            'offsetX'     => Config::normalizeOffset($get('offsetX')),
            'offsetY'     => Config::normalizeOffset($get('offsetY')),
            'color'       => Config::normalizeColor($get('color')),
            'release'     => $release !== '' ? $release : Config::defaultRelease(),
            'privacyPage' => \max(0, (int) $get('privacyPage')),
        ];
    }

    /**
     * Sprache der aktuellen Seite → Sprache des Meldeformulars ('' = Auto-Erkennung im Browser).
     * TYPO3 12+: SiteLanguage::getLocale() liefert ein Locale-Objekt, 11: einen String wie de_DE.UTF-8.
     */
    private function locale(?ServerRequestInterface $request): string
    {
        $request = $request ?? ($GLOBALS['TYPO3_REQUEST'] ?? null);
        if (!$request instanceof ServerRequestInterface) {
            return '';
        }
        $language = $request->getAttribute('language');
        if (!\is_object($language)) {
            return '';
        }
        $code = '';
        try {
            if (\method_exists($language, 'getLocale')) {
                $locale = $language->getLocale();
                if (\is_object($locale) && \method_exists($locale, 'getLanguageCode')) {
                    $code = (string) $locale->getLanguageCode();
                } elseif (\is_string($locale)) {
                    $code = $locale;
                }
            }
            if ($code === '' && \method_exists($language, 'getTwoLetterIsoCode')) {
                $code = (string) $language->getTwoLetterIsoCode();
            }
        } catch (\Throwable $e) {
            return '';
        }
        if (\preg_match('/^([a-z]{2})(?:$|[^a-z])/i', $code, $m) !== 1) {
            return '';
        }
        $lang = \strtolower($m[1]);

        return \in_array($lang, self::LOCALES, true) ? $lang : '';
    }

    /** Absolute URL der Datenschutzseite (Seiten-ID aus den Konstanten) oder ''. */
    private function privacyUrl(int $pageId): string
    {
        if ($pageId <= 0 || !$this->cObj instanceof ContentObjectRenderer) {
            return '';
        }
        try {
            $url = (string) $this->cObj->typoLink_URL(['parameter' => $pageId, 'forceAbsoluteUrl' => true]);
        } catch (\Throwable $e) {
            return '';
        }

        return \preg_match('~^https?://~i', $url) === 1 ? $url : '';
    }
}
