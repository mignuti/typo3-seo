<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use Mignuti\Seo\Middleware\PreviewAccess;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Gets the content of a page as visitors see it: fetches the rendered page from this TYPO3 installation (own host
 * only, signed header → hidden pages and content are rendered as a preview, nothing is cached in the page cache) and
 * extracts it. If the frontend cannot be reached (Basic Auth without credentials, access restriction, error), the
 * content is assembled from the content element records instead. Results are cached per page state.
 */
final class ContentFetcher
{
    private const MAX_BYTES = 3000000;
    private string $lastError = '';

    public function lastError(): string
    {
        return $this->lastError;
    }

    /**
     * @return array<string, mixed>
     */
    public function fetch(Site $site, int $pageId, int $languageId, string $url, string $state, Settings $settings, bool $useCache = true, bool $fallback = true): array
    {
        $cache = GeneralUtility::makeInstance(CacheManager::class)->getCache('mignuti_seo');
        $key = 'c_' . sha1($site->getIdentifier() . '|' . $pageId . '|' . $languageId . '|' . $url . '|' . $state . '|' . $settings->string('contentSelector') . '|' . (int) $fallback);
        if ($useCache && \is_array($hit = $cache->get($key))) {
            return $hit;
        }
        $this->lastError = '';
        $data = $this->fromFrontend($url, $settings);
        if ($data === null && !$fallback) {
            // Detail page of a record: the content elements of the plugin page say nothing about the record.
            return ['source' => 'error', 'fetchError' => $this->lastError];
        }
        if ($data === null) {
            $data = $this->fromRecords($pageId, $languageId, $url);
            $data['fetchError'] = $this->lastError;
        }
        $cache->set($key, $data, ['pageId_' . $pageId], 3600);

        return $data;
    }

    /** @return array<string, mixed>|null */
    private function fromFrontend(string $url, Settings $settings): ?array
    {
        $conf = $this->extConf();
        $parts = parse_url($url) ?: [];
        $base = trim((string) ($conf['frontendBaseUrl'] ?? ''));
        if (!isset($parts['host']) && $base === '') {
            // Site base without host and no request host (console): only frontendBaseUrl tells where the site runs.
            $this->lastError = 'no_url';

            return null;
        }
        $fetchUrl = $url;
        $headers = [
            PreviewAccess::HEADER => PreviewAccess::token((string) ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '')),
            'User-Agent' => 'Mignuti-SEO/1.0 (TYPO3 backend check)',
            'Accept' => 'text/html',
        ];
        if ($base !== '' && ($b = parse_url($base)) && isset($b['host'])) {
            $fetchUrl = ($b['scheme'] ?? 'http') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '')
                . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            if (isset($parts['host'])) {
                $headers['Host'] = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }
        $options = [
            'headers' => $headers,
            'timeout' => max(2, (int) ($conf['fetchTimeout'] ?? 8)),
            'connect_timeout' => 4,
            'http_errors' => false,
            'allow_redirects' => false,
            'verify' => (bool) ($conf['verifyTls'] ?? true),
        ];
        $auth = (string) ($conf['httpAuth'] ?? '');
        if ($auth !== '' && str_contains($auth, ':')) {
            $options['auth'] = explode(':', $auth, 2);
        }
        try {
            $response = GeneralUtility::makeInstance(RequestFactory::class)->request($fetchUrl, 'GET', $options);
        } catch (\Throwable $e) {
            $this->lastError = 'connect';

            return null;
        }
        $code = $response->getStatusCode();
        if ($code !== 200) {
            $this->lastError = 'http_' . $code;

            return null;
        }
        if (!str_contains(strtolower($response->getHeaderLine('Content-Type')), 'html')) {
            $this->lastError = 'not_html';

            return null;
        }
        $html = (string) $response->getBody()->read(self::MAX_BYTES);

        return (new HtmlExtractor())->extract($html, $settings->string('contentSelector'), $url);
    }

    /** @return array<string, mixed> */
    private function fromRecords(int $pageId, int $languageId, string $url): array
    {
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $qb = $pool->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll();
        $qb->select('*')->from('tt_content')
            ->where(
                $qb->expr()->eq('pid', $qb->createNamedParameter($pageId, Connection::PARAM_INT)),
                $qb->expr()->in('sys_language_uid', $qb->createNamedParameter([$languageId, -1], Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->eq('hidden', 0)
            )
            ->orderBy('colPos')->addOrderBy('sorting');
        LiveRecords::add($qb, 'tt_content');
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $html = '';
        foreach ($rows as $row) {
            $header = trim((string) ($row['header'] ?? ''));
            $layout = (int) ($row['header_layout'] ?? 0);
            if ($header !== '' && $layout !== 100) {
                $level = $layout >= 1 && $layout <= 6 ? $layout : ($layout >= 10 && (int) ($layout / 10) % 10 >= 1 && (int) ($layout / 10) % 10 <= 6 ? (int) ($layout / 10) % 10 : 2);
                $html .= '<h' . $level . '>' . htmlspecialchars($header) . '</h' . $level . '>';
            }
            if (trim((string) ($row['subheader'] ?? '')) !== '') {
                $html .= '<p>' . htmlspecialchars((string) $row['subheader']) . '</p>';
            }
            $body = (string) ($row['bodytext'] ?? '');
            if ($body !== '' && !str_starts_with(ltrim($body), '<?xml')) {
                $body = (string) preg_replace('/href="t3:\/\/(page|file|record)[^"]*"/i', 'href="/t3-$1"', $body);
                $html .= str_contains($body, '<') ? $body : '<p>' . nl2br(htmlspecialchars($body)) . '</p>';
            }
            foreach ($this->images((int) $row['uid'], $languageId) as $img) {
                $html .= '<img src="' . htmlspecialchars($img['src']) . '"' . ($img['alt'] !== '' ? ' alt="' . htmlspecialchars($img['alt']) . '"' : '') . '>';
            }
        }
        $data = (new HtmlExtractor())->fromRecords($html, $url);
        // Records do not know the head of the page.
        $data['title'] = '';

        return $data;
    }

    /** @return list<array{src: string, alt: string}> */
    private function images(int $contentUid, int $languageId): array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_file_reference');
        $qb->getRestrictions()->removeAll();
        $qb->select('r.alternative', 'f.name', 'm.alternative AS meta_alt')
            ->from('sys_file_reference', 'r')
            ->leftJoin('r', 'sys_file', 'f', 'f.uid = r.uid_local')
            ->leftJoin('f', 'sys_file_metadata', 'm', 'm.file = f.uid AND m.sys_language_uid = 0')
            ->where(
                $qb->expr()->eq('r.tablenames', $qb->createNamedParameter('tt_content')),
                $qb->expr()->eq('r.uid_foreign', $qb->createNamedParameter($contentUid, Connection::PARAM_INT)),
                $qb->expr()->in('r.fieldname', $qb->createNamedParameter(['image', 'assets', 'media'], Connection::PARAM_STR_ARRAY)),
                $qb->expr()->eq('r.deleted', 0),
                $qb->expr()->eq('r.hidden', 0)
            );
        LiveRecords::add($qb, 'sys_file_reference', 'r');
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $out = [];
        foreach ($rows as $r) {
            if (preg_match('/\.(mp4|webm|ogg|mp3|pdf|youtube|vimeo)$/i', (string) $r['name'])) {
                continue;
            }
            $alt = trim((string) ($r['alternative'] ?? ''));
            $out[] = ['src' => (string) $r['name'], 'alt' => $alt !== '' ? $alt : trim((string) ($r['meta_alt'] ?? ''))];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function extConf(): array
    {
        try {
            $conf = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('mignuti_seo');

            return \is_array($conf) ? $conf : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
