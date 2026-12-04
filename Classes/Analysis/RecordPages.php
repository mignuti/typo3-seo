<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\EndTimeRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\StartTimeRestriction;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Detail pages that one page renders for many records (study programmes, news, events …): a plugin page with a route
 * enhancer, so TYPO3 knows one page record but visitors see hundreds of URLs. Configured per site, list of sources in
 * the site settings (config.yaml "settings:" or settings.yaml):
 *
 *   mignutiRecordPages:
 *     - key: news                       # identifier, a-z0-9_-
 *       label: News
 *       preset: news                    # EXT:news: table, arguments, title/teaser fields
 *       detailPage: 12
 *     - key: courses
 *       label: Studiengänge
 *       source: sitemap                 # URLs from the XML sitemap of the site (robust for routes with several arguments)
 *       sitemap: /sitemap.xml           # optional; default /sitemap.xml, then ?type=1533906435
 *       sitemapFilter: university_courses   # only child sitemaps whose URL contains this
 *       include: /studienfinder/        # optional: URL must contain this (list allowed); exclude: likewise
 *     - key: events
 *       source: records
 *       table: tx_myext_domain_model_event
 *       detailPage: 40
 *       arguments: { 'tx_myext_pi1[event]': '{uid}', 'tx_myext_pi1[city]': '{city}' }
 *       titleField: title
 *       descriptionField: teaser
 *       storagePid: 41
 *
 * Mignuti SEO and Mignuti GEO read the same list ("seo: false" / "geo: false" leaves a source out of one of them);
 * mignutiSeo.recordPages / mignutiGeo.recordPages replace it for one extension. Pro function: switched on and off
 * in one place, Feature::recordPagesEnabled() (licence check follows with WORD-167). Kept in sync with the copy in
 * EXT:mignuti_geo by typo3/tools/sync-record-pages.py – edit this file only.
 */
final class RecordPages
{
    public const EXT = 'mignuti_seo';
    public const CACHE = 'mignuti_seo';
    public const SETTINGS_KEY = 'mignutiSeo';
    public const FLAG = 'seo';
    public const CACHE_TAG = 'mignuti_record_pages';
    private const SITEMAP_TYPE = '1533906435';
    private const MAX_SITEMAPS = 60;
    private const MAX_URLS = 20000;
    private const MAX_BYTES = 20000000;

    public const PRESETS = [
        'news' => [
            'label' => 'News',
            'source' => 'records',
            'table' => 'tx_news_domain_model_news',
            'arguments' => ['tx_news_pi1[action]' => 'detail', 'tx_news_pi1[controller]' => 'News', 'tx_news_pi1[news]' => '{uid}'],
            'titleField' => 'title',
            'descriptionField' => 'teaser',
        ],
    ];

    /**
     * Normalised sources of a site for this extension.
     *
     * @return list<array<string, mixed>>
     */
    public static function sources(Site $site): array
    {
        if (!\Mignuti\Seo\Feature::recordPagesEnabled()) {
            return [];
        }
        $list = self::raw($site);
        $out = [];
        $keys = [];
        foreach ($list as $i => $src) {
            if (!\is_array($src)) {
                continue;
            }
            if (isset($src['preset']) && isset(self::PRESETS[(string) $src['preset']])) {
                $src += self::PRESETS[(string) $src['preset']];
                $src['arguments'] = (array) ($src['arguments'] ?? []) + self::PRESETS[(string) $src['preset']]['arguments'];
            }
            if (isset($src[self::FLAG]) && !self::truthy($src[self::FLAG])) {
                continue;
            }
            $table = (string) ($src['table'] ?? '');
            $type = (string) ($src['source'] ?? ($table !== '' ? 'records' : 'sitemap'));
            if (!\in_array($type, ['records', 'sitemap'], true)) {
                continue;
            }
            $key = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) ($src['key'] ?? ($table !== '' ? $table : 'source' . ($i + 1)))));
            if ($key === '' || isset($keys[$key])) {
                $key .= '-' . ($i + 1);
            }
            $keys[$key] = true;
            $out[] = [
                'key' => $key,
                'label' => trim((string) ($src['label'] ?? '')) !== '' ? trim((string) $src['label']) : $key,
                'source' => $type,
                'detailPage' => (int) ($src['detailPage'] ?? 0),
                'table' => $table,
                'arguments' => array_map(static fn ($v): string => \is_scalar($v) ? (string) $v : '', (array) ($src['arguments'] ?? [])),
                'titleField' => (string) ($src['titleField'] ?? ''),
                'descriptionField' => (string) ($src['descriptionField'] ?? ''),
                'storagePid' => array_values(array_filter(array_map('intval', \is_array($src['storagePid'] ?? null) ? $src['storagePid'] : explode(',', (string) ($src['storagePid'] ?? ''))))),
                'sitemap' => trim((string) ($src['sitemap'] ?? '')),
                'sitemapFilter' => self::stringList($src['sitemapFilter'] ?? ''),
                'include' => self::stringList($src['include'] ?? ''),
                'exclude' => self::stringList($src['exclude'] ?? ''),
                'limit' => max(1, min(self::MAX_URLS, (int) ($src['limit'] ?? 1000))),
            ];
        }

        return $out;
    }

    /**
     * Entries (one per URL) of one source, all languages of the site.
     *
     * @param array<string, mixed> $source from sources()
     * @return list<array{id: string, source: string, label: string, url: string, path: string, language: int, table: string, uid: int, title: string, description: string, modified: int, detailPage: int, state: string}>
     */
    public function entries(Site $site, array $source, bool $useCache = true): array
    {
        $cache = GeneralUtility::makeInstance(CacheManager::class)->getCache(self::CACHE);
        $key = 'rp_' . sha1($site->getIdentifier() . '|' . serialize($source));
        if ($useCache && \is_array($hit = $cache->get($key))) {
            return $hit;
        }
        $entries = $source['source'] === 'records' ? $this->fromRecords($site, $source) : $this->fromSitemap($site, $source);
        $cache->set($key, $entries, [self::CACHE_TAG], $source['source'] === 'records' ? 300 : 3600);

        return $entries;
    }

    /**
     * All entries of all sources of a site (optionally only sources with one of these detail pages; sitemap sources
     * without a detail page belong to the site root). A URL is listed once: the first source that has it wins.
     *
     * @param list<int>|null $pageUids
     * @return list<array<string, mixed>>
     */
    public function allEntries(Site $site, ?array $pageUids = null, bool $useCache = true, int $max = 10000): array
    {
        $out = [];
        $seen = [];
        foreach (self::sources($site) as $source) {
            $page = $source['detailPage'] > 0 ? $source['detailPage'] : $site->getRootPageId();
            // Sources outside the selection are still read: which source "has" a URL must not depend on the selection.
            $wanted = $pageUids === null || \in_array($page, $pageUids, true);
            try {
                foreach ($this->entries($site, $source, $useCache) as $e) {
                    if (isset($seen[$e['url']])) {
                        continue;
                    }
                    $seen[$e['url']] = true;
                    if (!$wanted) {
                        continue;
                    }
                    $out[] = $e;
                    if (\count($out) >= $max) {
                        return $out;
                    }
                }
            } catch (\Throwable) {
                // A broken source (missing table, unreachable sitemap) must not break the module.
            }
        }

        return $out;
    }

    /**
     * The list as configured. TYPO3 13 may hand a YAML list over with its numeric keys in another order – sort them.
     *
     * @return list<array<string, mixed>>
     */
    private static function raw(Site $site): array
    {
        $list = self::rawList($site);
        if (array_filter(array_keys($list), 'is_int') === array_keys($list)) {
            ksort($list);
        }

        return array_values($list);
    }

    /** @return array<int|string, mixed> */
    private static function rawList(Site $site): array
    {
        $settings = (array) ($site->getConfiguration()['settings'] ?? []);
        $own = $settings[self::SETTINGS_KEY]['recordPages'] ?? null;
        if (\is_array($own)) {
            return $own;
        }
        if (\is_array($settings['mignutiRecordPages'] ?? null)) {
            return $settings['mignutiRecordPages'];
        }
        try {
            if (method_exists($site, 'getSettings')) {
                $s = $site->getSettings();
                foreach ([self::SETTINGS_KEY . '.recordPages', 'mignutiRecordPages'] as $id) {
                    if ($s->has($id) && \is_array($v = $s->get($id))) {
                        return $v;
                    }
                }
                if (method_exists($s, 'getAll')) {
                    $all = $s->getAll();
                    $v = $all[self::SETTINGS_KEY]['recordPages'] ?? ($all['mignutiRecordPages'] ?? null);
                    if (\is_array($v)) {
                        return $v;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return [];
    }

    // ---- records

    /** @return list<array<string, mixed>> */
    private function fromRecords(Site $site, array $source): array
    {
        $table = (string) $source['table'];
        $tca = $GLOBALS['TCA'][$table] ?? null;
        if (!\is_array($tca) || $source['detailPage'] <= 0 || $source['arguments'] === []) {
            return [];
        }
        $ctrl = (array) ($tca['ctrl'] ?? []);
        $columns = (array) ($tca['columns'] ?? []);
        $valid = static fn (string $f): bool => $f !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $f) === 1 && ($f === 'uid' || $f === 'pid' || isset($columns[$f]) || \in_array($f, $ctrl, true));
        $langField = (string) ($ctrl['languageField'] ?? '');
        $origField = (string) ($ctrl['transOrigPointerField'] ?? '');
        $tstamp = (string) ($ctrl['tstamp'] ?? '');
        $fields = ['uid', 'pid'];
        foreach ([$langField, $origField, $tstamp, (string) $source['titleField'], (string) $source['descriptionField']] as $f) {
            if ($valid($f)) {
                $fields[] = $f;
            }
        }
        foreach ($source['arguments'] as $value) {
            if (preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $value, $m)) {
                foreach ($m[1] as $f) {
                    if ($f !== '_localizedUid' && $valid($f)) {
                        $fields[] = $f;
                    }
                }
            }
        }
        $fields = array_values(array_unique($fields));

        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $enable = (array) ($ctrl['enablecolumns'] ?? []);
        if (isset($enable['disabled'])) {
            $qb->getRestrictions()->add(GeneralUtility::makeInstance(HiddenRestriction::class));
        }
        if (isset($enable['starttime'])) {
            $qb->getRestrictions()->add(GeneralUtility::makeInstance(StartTimeRestriction::class));
        }
        if (isset($enable['endtime'])) {
            $qb->getRestrictions()->add(GeneralUtility::makeInstance(EndTimeRestriction::class));
        }
        $qb->select(...$fields)->from($table)->setMaxResults((int) $source['limit'] * max(1, \count($site->getLanguages())));
        if (isset($enable['fe_group'])) {
            $g = (string) $enable['fe_group'];
            $qb->andWhere($qb->expr()->or(
                $qb->expr()->eq($g, $qb->createNamedParameter('')),
                $qb->expr()->eq($g, $qb->createNamedParameter('0')),
                $qb->expr()->eq($g, $qb->createNamedParameter('-1')),
                $qb->expr()->isNull($g)
            ));
        }
        if ($ctrl['versioningWS'] ?? false) {
            $qb->andWhere($qb->expr()->eq('t3ver_wsid', 0));
        }
        if ($source['storagePid'] !== []) {
            $qb->andWhere($qb->expr()->in('pid', $qb->createNamedParameter($source['storagePid'], Connection::PARAM_INT_ARRAY)));
        }
        $siteLanguages = [];
        foreach ($site->getLanguages() as $l) {
            $siteLanguages[$l->getLanguageId()] = $l;
        }
        if ($langField !== '') {
            $qb->andWhere($qb->expr()->in($langField, $qb->createNamedParameter(array_merge([-1], array_keys($siteLanguages)), Connection::PARAM_INT_ARRAY)));
            $qb->orderBy($langField);
        }
        $qb->addOrderBy('uid');

        $router = $site->getRouter();
        $out = [];
        $perLanguage = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $lang = $langField !== '' ? max(0, (int) $row[$langField]) : 0;
            if (!isset($siteLanguages[$lang]) || ($perLanguage[$lang] ?? 0) >= $source['limit']) {
                continue;
            }
            $defaultUid = $origField !== '' && (int) ($row[$origField] ?? 0) > 0 ? (int) $row[$origField] : (int) $row['uid'];
            $params = [];
            foreach ($source['arguments'] as $name => $template) {
                $value = (string) preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', static function (array $m) use ($row, $defaultUid): string {
                    return match ($m[1]) {
                        'uid' => (string) $defaultUid,
                        '_localizedUid' => (string) $row['uid'],
                        default => (string) ($row[$m[1]] ?? ''),
                    };
                }, $template);
                $params[] = rawurlencode((string) $name) . '=' . rawurlencode($value);
            }
            parse_str(implode('&', $params), $nested);
            try {
                $url = (string) $router->generateUri($source['detailPage'], ['_language' => $siteLanguages[$lang]] + $nested);
            } catch (\Throwable) {
                continue;
            }
            $url = self::absolute($url, $site, $lang);
            $title = $source['titleField'] !== '' ? trim(strip_tags((string) ($row[$source['titleField']] ?? ''))) : '';
            $desc = $source['descriptionField'] !== '' ? trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($row[$source['descriptionField']] ?? '')))) : '';
            $modified = $tstamp !== '' ? (int) ($row[$tstamp] ?? 0) : 0;
            $out[] = self::entry($site, $source, $url, $lang, (int) $row['uid'], $title, $desc, $modified);
            $perLanguage[$lang] = ($perLanguage[$lang] ?? 0) + 1;
        }

        return $out;
    }

    // ---- sitemap

    /** @return list<array<string, mixed>> */
    private function fromSitemap(Site $site, array $source): array
    {
        $language = $site->getDefaultLanguage();
        $base = rtrim(self::absolute((string) $language->getBase(), $site, 0), '/') . '/';
        $starts = [];
        if ($source['sitemap'] !== '') {
            $starts[] = preg_match('#^https?://#i', $source['sitemap']) ? $source['sitemap'] : self::origin($base) . '/' . ltrim($source['sitemap'], '/');
        } else {
            $starts = [$base . 'sitemap.xml', $base . '?type=' . self::SITEMAP_TYPE];
        }
        $urls = [];
        $seen = [];
        $files = 0;
        foreach ($starts as $start) {
            $queue = [[$start, true]];
            while ($queue !== [] && $files < self::MAX_SITEMAPS && \count($urls) < self::MAX_URLS) {
                [$loc, $isRoot] = array_shift($queue);
                if (isset($seen[$loc])) {
                    continue;
                }
                $seen[$loc] = true;
                $xml = $this->fetch($loc);
                $files++;
                if ($xml === null) {
                    continue;
                }
                $parsed = self::parseSitemap($xml);
                foreach ($parsed['sitemaps'] as $child) {
                    if ($source['sitemapFilter'] === [] || self::containsAny($child, $source['sitemapFilter'])) {
                        $queue[] = [$child, false];
                    }
                }
                // A plain urlset given directly (no index) is used as it is; urlsets reached through an index only when
                // they pass the sitemap filter (checked above).
                foreach ($parsed['urls'] as $u) {
                    $urls[$u['loc']] ??= $u['lastmod'];
                }
            }
            if ($urls !== []) {
                break;
            }
        }
        $languages = [];
        foreach ($site->getLanguages() as $l) {
            $languages[$l->getLanguageId()] = rtrim((string) parse_url(self::absolute((string) $l->getBase(), $site, $l->getLanguageId()), \PHP_URL_PATH), '/') . '/';
        }
        uasort($languages, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        $out = [];
        $count = 0;
        foreach ($urls as $loc => $lastmod) {
            $pathQuery = (string) parse_url($loc, \PHP_URL_PATH) . (($q = parse_url($loc, \PHP_URL_QUERY)) ? '?' . $q : '');
            if ($source['include'] !== [] && !self::containsAny($pathQuery, $source['include'])) {
                continue;
            }
            if ($source['exclude'] !== [] && self::containsAny($pathQuery, $source['exclude'])) {
                continue;
            }
            $lang = 0;
            $path = (string) parse_url($loc, \PHP_URL_PATH);
            foreach ($languages as $id => $langPath) {
                if (str_starts_with(rtrim($path, '/') . '/', $langPath)) {
                    $lang = $id;
                    break;
                }
            }
            $out[] = self::entry($site, $source, $loc, $lang, 0, self::titleFromUrl($loc), '', $lastmod);
            if (++$count >= $source['limit']) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return array{sitemaps: list<string>, urls: list<array{loc: string, lastmod: int}>}
     */
    public static function parseSitemap(string $xml): array
    {
        $out = ['sitemaps' => [], 'urls' => []];
        if (!str_contains($xml, '<')) {
            return $out;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, \LIBXML_NONET | \LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$doc instanceof \SimpleXMLElement) {
            return $out;
        }
        $name = strtolower($doc->getName());
        foreach ($doc->children() as $child) {
            $loc = '';
            $lastmod = '';
            foreach ($child->children() as $field) {
                $n = strtolower($field->getName());
                if ($n === 'loc') {
                    $loc = trim((string) $field);
                } elseif ($n === 'lastmod') {
                    $lastmod = trim((string) $field);
                }
            }
            if ($loc === '' || !preg_match('#^https?://#i', $loc)) {
                continue;
            }
            if ($name === 'sitemapindex') {
                $out['sitemaps'][] = $loc;
            } elseif ($name === 'urlset') {
                $out['urls'][] = ['loc' => $loc, 'lastmod' => $lastmod !== '' ? (int) strtotime($lastmod) : 0];
            }
        }

        return $out;
    }

    private function fetch(string $url): ?string
    {
        $conf = self::extConf();
        $parts = parse_url($url) ?: [];
        $fetchUrl = $url;
        $headers = ['User-Agent' => 'Mignuti/1.0 (TYPO3 backend check, sitemap)', 'Accept' => 'application/xml,text/xml'];
        $base = trim((string) ($conf['frontendBaseUrl'] ?? ''));
        if ($base !== '' && ($b = parse_url($base)) && isset($b['host'])) {
            $fetchUrl = ($b['scheme'] ?? 'http') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '')
                . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            if (isset($parts['host'])) {
                $headers['Host'] = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        } elseif (!isset($parts['host'])) {
            return null;
        }
        $options = [
            'headers' => $headers,
            'timeout' => max(4, (int) ($conf['fetchTimeout'] ?? 8) * 2),
            'connect_timeout' => 4,
            'http_errors' => false,
            'allow_redirects' => ['max' => 3],
            'verify' => (bool) ($conf['verifyTls'] ?? true),
        ];
        $auth = (string) ($conf['httpAuth'] ?? '');
        if ($auth !== '' && str_contains($auth, ':')) {
            $options['auth'] = explode(':', $auth, 2);
        }
        try {
            $response = GeneralUtility::makeInstance(RequestFactory::class)->request($fetchUrl, 'GET', $options);
        } catch (\Throwable) {
            return null;
        }
        if ($response->getStatusCode() !== 200) {
            return null;
        }
        $body = (string) $response->getBody()->read(self::MAX_BYTES);
        if (str_starts_with($body, "\x1f\x8b")) {
            $body = (string) @gzdecode($body);
        }

        return $body;
    }

    // ---- helpers

    /** @return array<string, mixed> */
    private static function entry(Site $site, array $source, string $url, int $lang, int $uid, string $title, string $description, int $modified): array
    {
        return [
            'id' => sha1($site->getIdentifier() . '|' . $source['key'] . '|' . $url),
            'source' => (string) $source['key'],
            'label' => (string) $source['label'],
            'url' => $url,
            'path' => (string) parse_url($url, \PHP_URL_PATH) . (($q = parse_url($url, \PHP_URL_QUERY)) ? '?' . $q : ''),
            'language' => $lang,
            'table' => (string) $source['table'],
            'uid' => $uid,
            'title' => $title,
            'description' => $description,
            'modified' => $modified,
            'detailPage' => (int) $source['detailPage'],
            'state' => sha1($url . '|' . $modified . '|' . $title . '|' . $description),
        ];
    }

    /** Last path segment as a readable title (until the check has read the real one). */
    public static function titleFromUrl(string $url): string
    {
        $path = trim((string) parse_url($url, \PHP_URL_PATH), '/');
        $last = (string) (strrchr('/' . $path, '/') ?: '');
        $last = (string) preg_replace(['/\.html?$/', '/-\d+$/'], '', ltrim($last, '/'));
        $last = trim(str_replace(['-', '_'], ' ', rawurldecode($last)));

        return $last !== '' ? mb_strtoupper(mb_substr($last, 0, 1)) . mb_substr($last, 1) : $url;
    }

    /** Router result without host (site base "/"): host from the language base, frontendBaseUrl or the request. */
    public static function absolute(string $url, Site $site, int $languageId): string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        try {
            $base = $site->getLanguageById($languageId)->getBase();
        } catch (\Throwable) {
            $base = $site->getBase();
        }
        if ($base->getHost() !== '') {
            $origin = ($base->getScheme() !== '' ? $base->getScheme() : 'https') . '://' . $base->getHost() . ($base->getPort() !== null ? ':' . $base->getPort() : '');
        } else {
            $origin = '';
            $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
            if ($request instanceof \Psr\Http\Message\ServerRequestInterface && \is_object($np = $request->getAttribute('normalizedParams')) && method_exists($np, 'getRequestHost')) {
                $origin = rtrim((string) $np->getRequestHost(), '/');
            }
            if ($origin === '') {
                $b = parse_url(trim((string) (self::extConf()['frontendBaseUrl'] ?? '')));
                $origin = isset($b['host']) ? ($b['scheme'] ?? 'http') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '') : '';
            }
        }

        return $origin . '/' . ltrim($url, '/');
    }

    private static function origin(string $url): string
    {
        $p = parse_url($url) ?: [];

        return isset($p['host']) ? ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') : '';
    }

    /** @param list<string> $needles */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            if ($n !== '' && str_contains($haystack, $n)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        $list = \is_array($value) ? $value : [$value];

        return array_values(array_filter(array_map(static fn ($v): string => \is_scalar($v) ? trim((string) $v) : '', $list), static fn (string $v): bool => $v !== ''));
    }

    private static function truthy(mixed $v): bool
    {
        return !\in_array(strtolower(trim((string) (\is_bool($v) ? ($v ? '1' : '0') : $v))), ['0', 'false', 'no', 'off', ''], true);
    }

    /** @return array<string, mixed> */
    private static function extConf(): array
    {
        try {
            $conf = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get(self::EXT);

            return \is_array($conf) ? $conf : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
