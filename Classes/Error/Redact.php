<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Error;

use TYPO3\CMS\Core\Core\Environment;

/**
 * Entfernt personenbezogene Daten und Geheimnisse aus Texten, bevor sie den Server verlassen.
 * Portierung von wordpress-plugin/bugdone/includes/class-bugdone-redact.php (gleiche Regeln),
 * Pfade relativ zum TYPO3-Projekt statt zu WordPress.
 */
final class Redact
{
    private function __construct()
    {
    }

    /**
     * Schwärzt E-Mail-Adressen, Tokens, Secrets, Query-Strings in URLs und absolute Serverpfade.
     */
    public static function text(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Zugangsdaten in URLs/DSNs (mysql://user:pass@host, https://user:pass@host, redis://:pass@host)
        $text = self::replace('~\b([a-z][a-z0-9+.-]{1,20}://)[^\s/@"\'<>`]+@~i', '$1[redacted]@', $text);

        // URLs: Query-String und Fragment entfernen (enthalten oft Tokens, IDs, E-Mail-Adressen)
        $stripped = \preg_replace_callback(
            '~\b(?:https?|wss?)://[^\s"\'<>`]+~i',
            static function (array $m): string {
                $parts = \preg_split('~[?#]~', $m[0], 2);

                return \is_array($parts) ? $parts[0] : $m[0];
            },
            $text
        );
        if ($stripped === null) {
            return '';
        }
        $text = $stripped;

        $rules = [
            '~\bAuthorization("?\s*[=:]\s*"?)(?:(?:Basic|Bearer|Digest|Token)\s+)?[^\s"\',;]+~i' => 'Authorization$1[redacted]',
            '~\bBearer\s+[A-Za-z0-9\-._\~+/]+=*~i'                         => 'Bearer [token]',
            '~\beyJ[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]*~' => '[token]',
            // Bekannte API-Key-Formate (bugd.one, Stripe, GitHub, GitLab, Slack, OpenAI/Anthropic, AWS, Google)
            '~\b(?:bk_server_|bk_live_|[sr]k_(?:live|test)_|whsec_|gh[pousr]_|github_pat_|glpat-|xox[abprs]-|sk-)[A-Za-z0-9_-]{8,}~' => '[token]',
            '~\b(?:AKIA|ASIA)[0-9A-Z]{16}\b~'                              => '[token]',
            '~\bAIza[0-9A-Za-z_-]{30,}~'                                   => '[token]',
            '~[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}~i'                     => '[email]',
            // Datenbank-Zugangsdaten wie 'user'@'host' in Verbindungsfehlern
            "~'[^'\\s]{1,64}'@'[^'\\s]{1,255}'~"                           => "'[redacted]'@'[redacted]'",
            '~\b[a-f0-9]{32,}\b~i'                                         => '[token]',
            // PHP-Session-Dateien/-IDs (sess_<id>)
            '~\bsess_[A-Za-z0-9,-]{16,}~'                                  => 'sess_[redacted]',
            // key=value / "key": "value". "::" (Class::method) ist kein Trenner.
            '~([A-Za-z0-9_-]*(?:token|key|secret|password|passwd|pwd|auth|credential)[A-Za-z0-9_-]*)("?\s*(?:=|:(?!:))\s*"?)(?!\[(?:token|redacted)\])([^\s&"\',;}]+)~i' => '$1$2[redacted]',
        ];
        foreach ($rules as $pattern => $replacement) {
            $text = self::replace($pattern, $replacement, $text);
        }

        $text = self::paths($text);

        // Home-Verzeichnisse außerhalb des Projekts verraten Systembenutzernamen
        return self::replace('~(^|[\s(\'"=:])(/home\d*/|/Users/|/var/www/vhosts/|[A-Za-z]:/Users/)[^/\s\'"]+/~', '$1$2[user]/', $text);
    }

    /** Entfernt den absoluten Projektpfad (Composer-Root bzw. Web-Root) aus Dateipfaden. */
    public static function paths(string $text): string
    {
        $text  = \str_replace(\chr(92), '/', $text);
        $roots = [];
        try {
            $roots[] = Environment::getProjectPath();
            $roots[] = Environment::getPublicPath();
        } catch (\Throwable $e) {
            // Environment noch nicht initialisiert
        }
        // Längster Pfad zuerst (Web-Root liegt oft unterhalb des Projekts)
        $roots = \array_unique(\array_filter(\array_map(static function ($root): string {
            return \rtrim(\str_replace(\chr(92), '/', (string) $root), '/');
        }, $roots)));
        \usort($roots, static function (string $a, string $b): int {
            return \strlen($b) - \strlen($a);
        });
        foreach ($roots as $root) {
            if ($root !== '') {
                $text = \str_replace($root . '/', '', $text);
            }
        }

        return $text;
    }

    public static function file(string $path): string
    {
        return self::paths($path);
    }

    public static function truncate(string $text, int $max): string
    {
        return \function_exists('mb_substr') ? \mb_substr($text, 0, $max, 'UTF-8') : \substr($text, 0, $max);
    }

    /** preg_replace, das bei Fehlern (ungültiges UTF-8, Backtrack-Limit) den Text unverändert lässt. */
    private static function replace(string $pattern, string $replacement, string $text): string
    {
        $result = \preg_replace($pattern, $replacement, $text);

        return $result === null ? $text : $result;
    }
}
