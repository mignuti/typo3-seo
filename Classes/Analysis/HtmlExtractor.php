<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

/**
 * Reads what a visitor (and a search engine) gets from the rendered page: head tags (title, description, robots,
 * canonical, Open Graph), all H1 of the document and – inside the content area (setting contentSelector, default
 * <main>) – headings, text blocks, images and links. Navigation, header and footer outside the content area do not
 * count, so the text length is the text of the page and not of the menu.
 */
final class HtmlExtractor
{
    private const BLOCK = ['address', 'article', 'aside', 'blockquote', 'dd', 'details', 'div', 'dl', 'dt', 'fieldset',
        'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav',
        'ol', 'p', 'pre', 'section', 'summary', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul', 'br', 'caption'];
    private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'object', 'button', 'select', 'textarea', 'head'];

    /** @var list<array{type: string, text: string}> */
    private array $blocks = [];
    private string $buffer = '';
    private string $bufferType = 'p';

    /**
     * @return array<string, mixed>
     */
    public function extract(string $html, string $selector, string $pageUrl): array
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, \LIBXML_NONET | \LIBXML_NOWARNING | \LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xp = new \DOMXPath($doc);

        $meta = static function (string $query) use ($xp): string {
            $node = $xp->query($query)?->item(0);

            return $node instanceof \DOMElement ? self::clean((string) $node->getAttribute('content')) : '';
        };
        $titleNode = $xp->query('//head/title')?->item(0) ?? $xp->query('//title')?->item(0);
        $canonical = $xp->query('//link[translate(@rel,"CANONICAL","canonical")="canonical"]')?->item(0);

        $scope = null;
        foreach (array_filter(array_map('trim', explode(',', $selector))) as $sel) {
            $q = self::xpath($sel);
            if ($q !== '' && ($node = $xp->query($q)?->item(0)) instanceof \DOMElement) {
                $scope = $node;
                break;
            }
        }
        $scopeFound = $scope !== null;
        $scope ??= $xp->query('//body')?->item(0) ?? $doc->documentElement;

        $h1 = [];
        foreach ($xp->query('//h1') ?: [] as $node) {
            $h1[] = self::clean($node->textContent);
        }

        $headings = [];
        $images = [];
        $links = [];
        $host = strtolower((string) parse_url($pageUrl, \PHP_URL_HOST));
        if ($scope instanceof \DOMNode) {
            foreach ($xp->query('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6', $scope) ?: [] as $node) {
                $headings[] = ['level' => (int) substr($node->nodeName, 1), 'text' => self::clean($node->textContent)];
            }
            foreach ($xp->query('.//img', $scope) ?: [] as $node) {
                /** @var \DOMElement $node */
                if ($node->getAttribute('role') === 'presentation' || $node->getAttribute('aria-hidden') === 'true') {
                    continue;
                }
                $images[] = [
                    'src' => (string) ($node->getAttribute('src') ?: $node->getAttribute('data-src')),
                    'alt' => $node->hasAttribute('alt') ? self::clean($node->getAttribute('alt')) : null,
                ];
            }
            foreach ($xp->query('.//a[@href]', $scope) ?: [] as $node) {
                /** @var \DOMElement $node */
                $href = trim($node->getAttribute('href'));
                if ($href === '' || $href[0] === '#' || preg_match('/^(mailto|tel|javascript|data):/i', $href)) {
                    continue;
                }
                $linkHost = strtolower((string) parse_url($href, \PHP_URL_HOST));
                $text = self::clean($node->textContent);
                if ($text === '') {
                    $img = $xp->query('.//img[@alt]', $node)?->item(0);
                    $text = $img instanceof \DOMElement ? self::clean($img->getAttribute('alt')) : '';
                }
                $text = $text !== '' ? $text : self::clean($node->getAttribute('aria-label') ?: $node->getAttribute('title'));
                $links[] = [
                    'href' => $href,
                    'text' => $text,
                    'internal' => $linkHost === '' || $linkHost === $host || preg_replace('/^www\./', '', $linkHost) === preg_replace('/^www\./', '', $host),
                ];
            }
            $this->blocks = [];
            $this->buffer = '';
            $this->walk($scope);
            $this->flush();
        }

        return [
            'source' => 'frontend',
            'url' => $pageUrl,
            'scopeFound' => $scopeFound,
            'title' => $titleNode instanceof \DOMNode ? self::clean($titleNode->textContent) : '',
            'description' => $meta('//meta[translate(@name,"DESCRIPTION","description")="description"]'),
            'robots' => strtolower($meta('//meta[translate(@name,"ROBOTS","robots")="robots"]')),
            'canonical' => $canonical instanceof \DOMElement ? trim($canonical->getAttribute('href')) : '',
            'ogTitle' => $meta('//meta[@property="og:title"]'),
            'ogDescription' => $meta('//meta[@property="og:description"]'),
            'ogImage' => $meta('//meta[@property="og:image"]'),
            'lang' => (string) ($doc->documentElement instanceof \DOMElement ? $doc->documentElement->getAttribute('lang') : ''),
            'h1' => $h1,
            'headings' => $headings,
            'blocks' => $this->blocks,
            'images' => $images,
            'links' => $links,
        ];
    }

    /**
     * Content from records (fallback when the frontend cannot be fetched): HTML assembled from the content elements
     * (headings with their level, text fields, images with alternative text).
     *
     * @return array<string, mixed>
     */
    public function fromRecords(string $bodyHtml, string $pageUrl): array
    {
        $data = $this->extract('<html><body><main>' . $bodyHtml . '</main></body></html>', 'main', $pageUrl);
        $data['source'] = 'records';

        return $data;
    }

    private function walk(\DOMNode $node): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $this->buffer .= $child->data;
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $name = strtolower($child->nodeName);
            if (\in_array($name, self::SKIP, true) || $child->hasAttribute('hidden') || $child->getAttribute('aria-hidden') === 'true') {
                continue;
            }
            if (\in_array($name, self::BLOCK, true)) {
                $this->flush();
                $type = $name[0] === 'h' && \strlen($name) === 2 && ctype_digit($name[1]) ? 'h' : ($name === 'li' ? 'li' : 'p');
                $this->bufferType = $type;
                $this->walk($child);
                $this->flush();
                $this->bufferType = 'p';
                continue;
            }
            $this->walk($child);
        }
    }

    private function flush(): void
    {
        $text = self::clean($this->buffer);
        if ($text !== '') {
            $this->blocks[] = ['type' => $this->bufferType, 'text' => $text];
        }
        $this->buffer = '';
    }

    /** Whitespace normalised. No entity decoding: DOM text is already decoded (a typed „&amp;“ must stay as typed). */
    public static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{200B}]+/u', ' ', $text));
    }

    /** Simple CSS selector → XPath: tag, #id, .class, tag.class, tag#id, [role=main]. */
    private static function xpath(string $selector): string
    {
        if (preg_match('/^\[role=["\']?([a-z]+)["\']?\]$/i', $selector, $m)) {
            return '//*[@role="' . $m[1] . '"]';
        }
        if (!preg_match('/^([a-z][a-z0-9-]*)?(?:#([A-Za-z0-9_-]+))?((?:\.[A-Za-z0-9_-]+)*)$/', $selector, $m) || $selector === '') {
            return '';
        }
        $q = '//' . (($m[1] ?? '') !== '' ? $m[1] : '*');
        if (($m[2] ?? '') !== '') {
            $q .= '[@id="' . $m[2] . '"]';
        }
        foreach (array_filter(explode('.', $m[3] ?? '')) as $class) {
            $q .= '[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]';
        }

        return $q;
    }
}
