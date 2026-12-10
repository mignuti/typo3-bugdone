<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Middleware;

use Mignuti\Bugdone\Error\Reporter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\Stream;

/**
 * Request-ID an den Browser (nur wenn die PHP-Fehlererfassung aktiv ist): Header X-Bugdone-Request an
 * jeder Frontend-Antwort (Seiten, eID/AJAX) und <meta name="bugdone-request-id"> im <head> der Seiten,
 * auf denen die Erweiterung Crash-Reporter oder Meldeknopf einbindet. Der Crash-Reporter im Browser
 * schickt die Kennung mit; bugd.one verknüpft so den Browserfehler mit dem PHP-Fehler derselben Anfrage.
 *
 * Als Middleware (läuft bei jedem Aufruf, auch wenn die Seite aus TYPO3s Seiten-Cache kommt) statt im
 * gecachten TypoScript. Antworten, die ein gemeinsamer Cache (Proxy, CDN) speichern darf
 * (Cache-Control public mit max-age/s-maxage > 0), bekommen keine Kennung – sonst sähen alle Besucher
 * dieselbe. Die Kennung ist ein Zufallswert ohne Personenbezug.
 */
final class RequestId implements MiddlewareInterface
{
    /** Größere Seiten werden nicht nach </head> durchsucht. */
    private const MAX_BODY = 5242880;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        try {
            return $this->decorate($response);
        } catch (\Throwable $e) {
            return $response;
        }
    }

    private function decorate(ResponseInterface $response): ResponseInterface
    {
        if (!Reporter::isActive() || self::sharedCacheable($response) || $response->hasHeader('X-Bugdone-Request')) {
            return $response;
        }
        $id       = Reporter::requestId();
        $response = $response->withHeader('X-Bugdone-Request', $id);

        $type = $response->getHeaderLine('Content-Type');
        if ($type !== '' && \stripos($type, 'text/html') === false) {
            return $response;
        }
        $body = $response->getBody();
        $size = $body->getSize();
        if (!$body->isSeekable() || $size === null || $size === 0 || $size > self::MAX_BODY) {
            return $response;
        }
        $body->rewind();
        $html = $body->getContents();
        // Nur auf Seiten mit Crash-Reporter oder Meldeknopf dieser Erweiterung.
        if (\strpos($html, '/crash-reporter.umd.js') === false && \strpos($html, '/widget.umd.js') === false) {
            return $response;
        }
        if (\strpos($html, 'name="bugdone-request-id"') !== false) {
            return $response;
        }
        $pos = \stripos($html, '</head>');
        if ($pos === false) {
            return $response;
        }
        $meta   = '<meta name="bugdone-request-id" content="' . \htmlspecialchars($id, \ENT_QUOTES, 'UTF-8') . '">' . "\n";
        $stream = new Stream('php://temp', 'rw');
        $stream->write(\substr($html, 0, $pos) . $meta . \substr($html, $pos));
        $stream->rewind();
        $response = $response->withBody($stream);
        if ($response->hasHeader('Content-Length')) {
            $response = $response->withHeader('Content-Length', (string) $stream->getSize());
        }

        return $response;
    }

    /** true, wenn ein gemeinsamer Cache die Antwort speichern darf (public + max-age/s-maxage > 0). */
    private static function sharedCacheable(ResponseInterface $response): bool
    {
        $cc = \strtolower($response->getHeaderLine('Cache-Control'));
        if ($cc === '' || \strpos($cc, 'private') !== false || \strpos($cc, 'no-store') !== false) {
            return false;
        }
        if (\preg_match('/s-maxage\s*=\s*(\d+)/', $cc, $m) === 1 && (int) $m[1] > 0) {
            return true;
        }

        return \strpos($cc, 'public') !== false && \preg_match('/max-age\s*=\s*(\d+)/', $cc, $m) === 1 && (int) $m[1] > 0;
    }
}
