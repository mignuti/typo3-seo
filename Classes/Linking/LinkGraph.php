<?php

declare(strict_types=1);

namespace Mignuti\Seo\Linking;

use Mignuti\Seo\Analysis\Analyzer;
use Mignuti\Seo\Analysis\LiveRecords;
use Mignuti\Seo\Analysis\Settings;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Internal links between the pages of a site (Pro, WORD-171). Two sources, both only from the content – menus,
 * header and footer do not count:
 *  - content elements of every page (t3://page links in texts, header links, menu elements with selected pages) –
 *    read directly from tt_content, so it is complete without any page having been checked;
 *  - links in the content area of the rendered page (also links from plugins and templates), stored per page when
 *    the page is checked (table tx_mignutiseo_linkgraph, together with the normalised text and the frequent terms).
 * Detail pages of records (WORD-165) are stored too (page = 0, record_key = entry id): their links count as incoming
 * links of pages, and links to their URLs (column paths) show which detail pages are linked at all.
 */
final class LinkGraph
{
    private const TABLE = 'tx_mignutiseo_linkgraph';
    private const BODY_MAX = 60000;
    private const CACHE_SECONDS = 300;
    private const MENU_SELECTED = ['menu_pages', 'menu_abstract', 'menu_card_list', 'menu_thumbnail_list'];
    private const MENU_CHILDREN = ['menu_subpages', 'menu_card_dir', 'menu_thumbnail_dir', 'menu_sitemap_pages'];

    /** @var array<string, array<int, int>> site identifier → page uid → parent uid (default language) */
    private static array $tree = [];
    /** @var array<string, array<int, true>> site identifier → hidden pages (their links do not count) */
    private static array $hidden = [];
    /** @var array<string, array<string, int>> */
    private static array $paths = [];
    /** @var array<string, array<int, array<int, true>>> */
    private static array $incoming = [];

    /**
     * @param array<string, mixed>|null $content HtmlExtractor result of the page
     * @param string $recordKey id of a detail page of a record (RecordPages entry); then $uid = 0, $defaultUid = plugin page
     */
    public function store(Site $site, int $uid, int $defaultUid, int $languageId, ?array $content, string $recordKey = ''): void
    {
        $targets = [];
        $paths = [];
        foreach ((array) ($content['links'] ?? []) as $link) {
            if (empty($link['internal'])) {
                continue;
            }
            $t = $this->resolve($site, $languageId, (string) $link['href']);
            if ($t === null) {
                // Not a page of the tree – maybe a detail page of a record (route enhancer): keep the path.
                $key = self::urlKey((string) $link['href']);
                if ($key !== '') {
                    $paths[$key] = true;
                }
            } elseif ($t !== $defaultUid || $recordKey !== '') {
                $targets[$t] = true;
            }
        }
        $text = implode(' ', array_map(static fn (array $b): string => (string) $b['text'], (array) ($content['blocks'] ?? [])));
        $terms = array_map(static fn (array $t): string => Analyzer::normalize((string) $t[0]), Keyphrases::topTerms($text, Settings::forSite($site)->stopwords(), 15));
        $row = [
            'page' => $uid,
            'record_key' => $recordKey,
            'page_default' => $defaultUid,
            'sys_language_uid' => $languageId,
            'site' => $site->getIdentifier(),
            'targets' => implode(',', array_keys($targets)),
            'paths' => mb_substr(implode("\n", array_keys($paths)), 0, 60000),
            'terms' => mb_substr(implode(',', $terms), 0, 1000),
            'body' => mb_substr(Analyzer::normalize($text), 0, self::BODY_MAX),
            'source' => (string) ($content['source'] ?? ''),
            'updated' => time(),
        ];
        $conn = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $where = ['page' => $uid, 'record_key' => $recordKey];
        if ($conn->count('uid', self::TABLE, $where) > 0) {
            $conn->update(self::TABLE, $row, $where);
        } else {
            $conn->insert(self::TABLE, $row);
        }
        unset(self::$incoming[$site->getIdentifier()]);
        self::cache()?->remove('linkgraph_in_' . sha1($site->getIdentifier()));
    }

    private static function cache(): ?\TYPO3\CMS\Core\Cache\Frontend\FrontendInterface
    {
        try {
            return GeneralUtility::makeInstance(\TYPO3\CMS\Core\Cache\CacheManager::class)->getCache('mignuti_seo');
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null stored row of a page record */
    public function row(int $uid): ?array
    {
        $row = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->select(['*'], self::TABLE, ['page' => $uid, 'record_key' => ''])->fetchAssociative();

        return \is_array($row) ? $row : null;
    }

    /** @return list<int> */
    public static function ints(string $list): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $list))));
    }

    /**
     * Default-language page uid of an internal link: ?id=123 or the URL path of a page of the site (language base +
     * slug; translations, then the default language as fallback). Detail pages of records (route enhancers) are not
     * resolved – they are no pages of the tree.
     */
    public function resolve(Site $site, int $languageId, string $href): ?int
    {
        if (preg_match('/[?&]id=(\d+)/', $href, $m)) {
            $uid = (int) $m[1];

            return isset($this->tree($site)[$uid]) ? $uid : null;
        }
        $path = (string) parse_url($href, \PHP_URL_PATH);
        if ($path === '' || $path[0] !== '/') {
            return null;
        }
        $key = self::normPath($path);
        foreach (array_unique([$languageId, 0]) as $lang) {
            $map = $this->paths($site, $lang);
            if (isset($map[$key])) {
                return $map[$key];
            }
            // Page type suffix (e.g. .html)
            $plain = (string) preg_replace('/\.[a-z0-9]{2,5}$/', '', $key);
            if ($plain !== $key && isset($map[$plain])) {
                return $map[$plain];
            }
        }

        return null;
    }

    /** @return array<int, int> page uid → parent uid of all default-language pages of the site (also hidden ones) */
    public function tree(Site $site): array
    {
        $id = $site->getIdentifier();
        if (isset(self::$tree[$id])) {
            return self::$tree[$id];
        }
        $root = $site->getRootPageId();
        $out = [$root => 0];
        $hidden = [];
        $queue = [$root];
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        while ($queue !== [] && \count($out) < 20000) {
            $chunk = array_splice($queue, 0, 500);
            $qb = $pool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid', 'pid', 'is_siteroot', 'hidden')->from('pages')->where(
                $qb->expr()->in('pid', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('sys_language_uid', 0),
                $qb->expr()->eq('deleted', 0)
            );
            LiveRecords::add($qb, 'pages');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $r) {
                $uid = (int) $r['uid'];
                // A nested site root starts another site.
                if ((int) $r['is_siteroot'] === 1 || isset($out[$uid])) {
                    continue;
                }
                $out[$uid] = (int) $r['pid'];
                if ((int) $r['hidden'] === 1) {
                    $hidden[$uid] = true;
                }
                $queue[] = $uid;
            }
        }

        self::$hidden[$id] = $hidden;

        return self::$tree[$id] = $out;
    }

    /** @return array<int, true> hidden default-language pages of the site */
    public function hidden(Site $site): array
    {
        $this->tree($site);

        return self::$hidden[$site->getIdentifier()] ?? [];
    }

    /** @return array<string, int> normalised URL path → default page uid */
    private function paths(Site $site, int $languageId): array
    {
        $key = $site->getIdentifier() . '|' . $languageId;
        if (isset(self::$paths[$key])) {
            return self::$paths[$key];
        }
        try {
            $base = (string) parse_url((string) $site->getLanguageById($languageId)->getBase(), \PHP_URL_PATH);
        } catch (\Throwable) {
            return self::$paths[$key] = [];
        }
        $base = rtrim($base, '/');
        $tree = $this->tree($site);
        $out = [];
        foreach (array_chunk(array_keys($tree), 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid', 'l10n_parent', 'slug')->from('pages')->where(
                $qb->expr()->in($languageId > 0 ? 'l10n_parent' : 'uid', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($languageId, Connection::PARAM_INT)),
                $qb->expr()->eq('deleted', 0)
            );
            LiveRecords::add($qb, 'pages');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $r) {
                $out[self::normPath($base . '/' . ltrim((string) $r['slug'], '/'))] = $languageId > 0 ? (int) $r['l10n_parent'] : (int) $r['uid'];
            }
        }

        return self::$paths[$key] = $out;
    }

    /** Comparable key of a link or detail page URL: path (lower case, no trailing slash) plus query, no host. */
    public static function urlKey(string $url): string
    {
        $path = (string) parse_url($url, \PHP_URL_PATH);
        if ($path === '' || $path[0] !== '/') {
            return '';
        }
        $query = (string) parse_url($url, \PHP_URL_QUERY);
        parse_str($query, $q);
        unset($q['cHash']);
        ksort($q);

        return self::normPath($path) . ($q !== [] ? '?' . http_build_query($q) : '');
    }

    private static function normPath(string $path): string
    {
        $p = mb_strtolower(rawurldecode($path));
        $p = (string) preg_replace('#/+#', '/', $p);

        return '/' . trim($p, '/');
    }

    /**
     * Links from content elements of the given pages (all languages of a page: tt_content.pid is the default uid).
     *
     * @param list<int> $pids
     * @param array<int, int> $tree page → parent (for menus of subpages)
     * @return array<int, array<int, true>> source page → target pages
     */
    public function contentTargets(array $pids, array $tree, bool $hiddenElements = false): array
    {
        $children = [];
        foreach ($tree as $uid => $parent) {
            $children[$parent][] = $uid;
        }
        $out = [];
        $columns = $this->contentColumns();
        foreach (array_chunk($pids, 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tt_content');
            $qb->getRestrictions()->removeAll();
            $qb->select('pid', 'CType', ...$columns)->from('tt_content')->where(
                $qb->expr()->in('pid', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->eq('hidden', $hiddenElements ? 1 : 0)
            );
            LiveRecords::add($qb, 'tt_content');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $r) {
                $src = (int) $r['pid'];
                $targets = [];
                foreach ($columns as $c) {
                    if ($c === 'pages') {
                        continue;
                    }
                    $v = (string) ($r[$c] ?? '');
                    if ($v === '') {
                        continue;
                    }
                    if (preg_match_all('#t3://page\?uid=(\d+)#', $v, $m)) {
                        array_push($targets, ...array_map('intval', $m[1]));
                    }
                    if (preg_match_all('#<link\s+(\d+)#', $v, $m)) {
                        array_push($targets, ...array_map('intval', $m[1]));
                    }
                    if ($c === 'header_link' && preg_match('/^(\d+)\b/', trim($v), $m)) {
                        $targets[] = (int) $m[1];
                    }
                }
                $ctype = (string) $r['CType'];
                if (\in_array('pages', $columns, true) && (string) ($r['pages'] ?? '') !== '') {
                    $selected = array_map('intval', array_map(static fn (string $p): string => (string) preg_replace('/^pages_/', '', $p), explode(',', (string) $r['pages'])));
                    if (\in_array($ctype, self::MENU_SELECTED, true)) {
                        array_push($targets, ...$selected);
                    } elseif (\in_array($ctype, self::MENU_CHILDREN, true)) {
                        foreach ($selected as $p) {
                            array_push($targets, ...($children[$p] ?? []));
                        }
                    }
                }
                foreach ($targets as $t) {
                    if ($t > 0 && $t !== $src) {
                        $out[$src][$t] = true;
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<string> tt_content columns that can hold page links */
    private function contentColumns(): array
    {
        $cols = [];
        foreach (['bodytext', 'header_link', 'pages', 'subheader'] as $c) {
            if (isset($GLOBALS['TCA']['tt_content']['columns'][$c])) {
                $cols[] = $c;
            }
        }

        return $cols ?: ['bodytext'];
    }

    /**
     * Incoming internal links of all pages of the site: target → sources (default-language uids, „r:<id>“ for
     * detail pages of records; no self links).
     *
     * @return array<int, array<int|string, true>>
     */
    public function incoming(Site $site): array
    {
        $id = $site->getIdentifier();
        if (isset(self::$incoming[$id])) {
            return self::$incoming[$id];
        }
        // Reading the links of all content elements is the expensive part (live check while typing): cache for a few
        // minutes, dropped when a page is checked; content changes show up after at most CACHE_SECONDS.
        $cache = self::cache();
        $cacheKey = 'linkgraph_in_' . sha1($id);
        if ($cache !== null && \is_array($cached = $cache->get($cacheKey))) {
            return self::$incoming[$id] = $cached;
        }
        $tree = $this->tree($site);
        $in = [];
        $hidden = $this->hidden($site);
        // Links on hidden pages are not visible to anyone.
        $visiblePages = array_keys(array_diff_key($tree, $hidden));
        $visible = $this->contentTargets($visiblePages, $tree);
        foreach ($visible as $src => $targets) {
            foreach ($targets as $t => $_) {
                $in[$t][$src] = true;
            }
        }
        // The check renders hidden content elements too (preview): their links in the stored HTML do not count.
        $hiddenElements = $this->contentTargets($visiblePages, $tree, true);
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
        $rows = $qb->select('page_default', 'record_key', 'targets')->from(self::TABLE)
            ->where($qb->expr()->eq('site', $qb->createNamedParameter($id)), $qb->expr()->neq('targets', $qb->createNamedParameter('')))
            ->executeQuery()->fetchAllAssociative();
        foreach ($rows as $r) {
            // A detail page of a record is its own source (also when it links to its plugin page).
            $src = (string) $r['record_key'] !== '' ? 'r:' . $r['record_key'] : (int) $r['page_default'];
            if (\is_int($src) && isset($hidden[$src])) {
                continue;
            }
            foreach (self::ints((string) $r['targets']) as $t) {
                if (\is_int($src) && isset($hiddenElements[$src][$t]) && !isset($visible[$src][$t])) {
                    continue;
                }
                if ($t !== $src) {
                    $in[$t][$src] = true;
                }
            }
        }

        $cache?->set($cacheKey, $in, [], self::CACHE_SECONDS);

        return self::$incoming[$id] = $in;
    }

    /** Rows stored for the pages of one site and language (for suggestions). */
    public function rows(string $siteId, int $languageId, string $columns = 'page,page_default,targets,terms'): array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);

        return $qb->select(...explode(',', $columns))->from(self::TABLE)->where(
            $qb->expr()->eq('site', $qb->createNamedParameter($siteId)),
            $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($languageId, Connection::PARAM_INT)),
            $qb->expr()->eq('record_key', $qb->createNamedParameter(''))
        )->executeQuery()->fetchAllAssociative();
    }

    /**
     * Pages of the site and language whose stored text contains all content words of the phrase (database search,
     * the texts are not loaded).
     *
     * @return list<int> default page uids
     */
    public function pagesMentioning(string $siteId, int $languageId, string $phrase, int $limit = 30): array
    {
        $words = array_values(array_filter(explode(' ', Analyzer::normalize($phrase)), static fn (string $w): bool => mb_strlen($w) >= 3));
        if ($words === []) {
            return [];
        }
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
        $qb->select('page_default')->from(self::TABLE)->where(
            $qb->expr()->eq('site', $qb->createNamedParameter($siteId)),
            $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($languageId, Connection::PARAM_INT)),
            $qb->expr()->eq('record_key', $qb->createNamedParameter(''))
        )->setMaxResults($limit);
        foreach (\array_slice($words, 0, 6) as $w) {
            $qb->andWhere($qb->expr()->like('body', $qb->createNamedParameter('%' . $qb->escapeLikeWildcards($w) . '%')));
        }

        return array_map('intval', $qb->executeQuery()->fetchFirstColumn());
    }

    /**
     * URL keys linked from the content of the stored pages and detail pages of the site (links that are not pages of
     * the tree), with the linking rows – for detail pages of records without incoming link.
     *
     * Like incoming(): links on hidden pages (or pages no longer in the tree) are not visible to anyone and do not count.
     *
     * @return array<string, array<string, true>> url key → source keys
     */
    public function linkedPaths(Site $site): array
    {
        $tree = $this->tree($site);
        $hidden = $this->hidden($site);
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
        $rows = $qb->select('page_default', 'record_key', 'paths')->from(self::TABLE)
            ->where($qb->expr()->eq('site', $qb->createNamedParameter($site->getIdentifier())), $qb->expr()->neq('paths', $qb->createNamedParameter('')))
            ->executeQuery()->fetchAllAssociative();
        $out = [];
        foreach ($rows as $r) {
            $isRecord = (string) $r['record_key'] !== '';
            $pid = (int) $r['page_default'];
            if (!$isRecord && (!isset($tree[$pid]) || isset($hidden[$pid]))) {
                continue;
            }
            $src = $isRecord ? 'r:' . $r['record_key'] : 'p:' . $pid;
            foreach (explode("\n", (string) $r['paths']) as $p) {
                if ($p !== '') {
                    $out[$p][$src] = true;
                }
            }
        }

        return $out;
    }

    public function deleteForPage(int $uid): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE)->delete(self::TABLE, ['page' => $uid, 'record_key' => '']);
    }
}
