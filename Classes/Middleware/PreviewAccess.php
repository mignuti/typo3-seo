<?php

declare(strict_types=1);

namespace Mignuti\Seo\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\VisibilityAspect;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Aspect\PreviewAspect;

/**
 * Frontend: a page fetch of the SEO check (header signed with the encryption key, bound to the requested path and
 * valid for one to two minutes – a copied header is of little use) renders hidden and scheduled pages and content
 * like a backend preview, so an editor can check a page before publishing it. Preview mode keeps the result out of
 * the page cache. Without a valid header: nothing, not even a database query.
 */
final class PreviewAccess implements MiddlewareInterface
{
    public const HEADER = 'X-Mignuti-Seo';
    private const WINDOW = 60;

    public static function token(string $pathAndQuery, int $offset = 0): string
    {
        $key = (string) ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');

        return hash_hmac('sha256', 'mignuti_seo|v2|' . $pathAndQuery . '|' . (intdiv(time(), self::WINDOW) + $offset), $key . '|mignuti_seo');
    }

    public static function isValid(ServerRequestInterface $request): bool
    {
        $sent = $request->getHeaderLine(self::HEADER);
        if ($sent === '' || ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '') === '') {
            return false;
        }
        $uri = $request->getUri();
        $target = $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');

        // Current and previous minute; +1 tolerates a slightly different clock of another web server node.
        foreach ([0, -1, 1] as $offset) {
            if (hash_equals(self::token($target, $offset), $sent)) {
                return true;
            }
        }

        return false;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!self::isValid($request)) {
            return $handler->handle($request);
        }
        $context = GeneralUtility::makeInstance(Context::class);
        $context->setAspect('visibility', new VisibilityAspect(true, true, false, true));
        $context->setAspect('frontend.preview', new PreviewAspect(true));
        $response = $handler->handle($request->withAttribute('noCache', true));

        return $response->withHeader('X-Robots-Tag', 'noindex')->withHeader('Cache-Control', 'no-store, private');
    }
}
