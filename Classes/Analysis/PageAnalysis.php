<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Runs the analysis for one page record (default language or translation): loads the record, merges the values
 * currently typed in the form, fetches the content, finds duplicates within the site, calls the Analyzer and – on
 * request – stores the result.
 */
final class PageAnalysis
{
    /** Part of the page state: a new version of the checks re-checks all pages. */
    public const RULES_VERSION = '1.3.0';
    public const FIELDS = ['title', 'seo_title', 'description', 'slug', 'tx_mignutiseo_keyword', 'no_index', 'no_follow', 'canonical_link', 'og_title', 'og_description', 'tx_mignutiseo_keyphrases' /* WORD-171 */];

    /**
     * @param array<string, mixed> $overrides form values (only keys of FIELDS are used)
     * @return array<string, mixed>
     */
    public function run(int $uid, array $overrides = [], bool $persist = false, bool $useCache = true): array
    {
        $record = BackendUtility::getRecord('pages', $uid);
        if (!\is_array($record)) {
            return ['error' => 'not_found'];
        }
        $languageId = (int) ($record['sys_language_uid'] ?? 0);
        $defaultUid = $languageId > 0 ? (int) ($record['l10n_parent'] ?? 0) : $uid;
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($defaultUid);
        } catch (\Throwable) {
            return ['error' => 'no_site', 'uid' => $uid];
        }
        $settings = Settings::forSite($site);
        $out = ['uid' => $uid, 'defaultUid' => $defaultUid, 'language' => $languageId, 'site' => $site->getIdentifier()];
        $out += $this->snippetContext($site, $defaultUid, $languageId);
        if ((int) ($record['tx_mignutiseo_skip'] ?? 0) === 1 || !\in_array((int) $record['doktype'], $settings->doktypes(), true)) {
            return $out + ['skip' => true, 'reason' => (int) ($record['tx_mignutiseo_skip'] ?? 0) === 1 ? 'skip' : 'doktype'];
        }

        $page = $record;
        foreach (self::FIELDS as $field) {
            if (\array_key_exists($field, $overrides)) {
                $page[$field] = \is_scalar($overrides[$field]) ? (string) $overrides[$field] : '';
            }
        }
        $state = $this->state($record, $defaultUid, $languageId);
        $fetcher = GeneralUtility::makeInstance(ContentFetcher::class);
        $content = $fetcher->fetch($site, $defaultUid, $languageId, (string) $out['url'], $state, $settings, $useCache);

        // Prefix/suffix of the rendered <title> (e.g. " - Site name"), derived from the stored title.
        $prefix = '';
        $suffix = '';
        $stored = trim((string) (($record['seo_title'] ?? '') !== '' ? $record['seo_title'] : $record['title']));
        $rendered = (string) ($content['title'] ?? '');
        if ($rendered !== '' && $stored !== '' && ($pos = mb_strpos($rendered, $stored)) !== false) {
            $prefix = mb_substr($rendered, 0, $pos);
            $suffix = mb_substr($rendered, $pos + mb_strlen($stored));
        }
        // Remember the affixes per site language; use them when only records could be read (Basic Auth, access).
        $affixCache = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Cache\CacheManager::class)->getCache('mignuti_seo');
        $affixKey = 'affix_' . sha1($site->getIdentifier() . '|' . $languageId);
        if (($content['source'] ?? '') === 'frontend' && $rendered !== '') {
            $affixCache->set($affixKey, [$prefix, $suffix], [], 30 * 86400);
        } elseif (($content['source'] ?? '') === 'records' && \is_array($known = $affixCache->get($affixKey))) {
            [$prefix, $suffix] = [(string) $known[0], (string) $known[1]];
        } elseif (($content['source'] ?? '') === 'records' && $out['websiteTitle'] !== '') {
            // Never rendered yet: TYPO3's default <title> is "<websiteTitle>: <page title>" – count the site name too.
            $prefix = $out['websiteTitle'] . ': ';
        }
        $duplicates = $this->duplicates($site, $uid, $languageId, $page, $settings);
        $result = GeneralUtility::makeInstance(Analyzer::class)->analyze($page, $content, $settings, $duplicates, [
            'prefix' => $prefix,
            'suffix' => $suffix,
            'url' => $out['url'],
            'german' => $out['german'],
            'storedDescription' => HtmlExtractor::clean((string) ($record['description'] ?? '')),
        ]);
        if ($persist) {
            GeneralUtility::makeInstance(ResultRepository::class)->save($uid, $defaultUid, $languageId, $result, (string) ($content['source'] ?? ''), $state);
            // WORD-171 (Pro): outgoing internal links and text of the page for orphans / linking suggestions.
            if (\Mignuti\Seo\Feature::linking()) {
                GeneralUtility::makeInstance(\Mignuti\Seo\Linking\LinkGraph::class)->store($site, $uid, $defaultUid, $languageId, $content);
            }
        }

        return $out + [
            'skip' => false,
            'result' => $result,
            'source' => (string) ($content['source'] ?? ''),
            'scopeFound' => (bool) ($content['scopeFound'] ?? false),
            'fetchError' => (string) ($content['fetchError'] ?? ''),
            'prefix' => $prefix,
            'suffix' => $suffix,
            'state' => $state,
            'settings' => $settings->all(),
        ];
    }

    /** Is the stored result older than the page and its content? */
    public function isStale(int $uid, ?array $stored): bool
    {
        if ($stored === null) {
            return true;
        }
        $record = BackendUtility::getRecord('pages', $uid);
        if (!\is_array($record)) {
            return false;
        }
        $languageId = (int) ($record['sys_language_uid'] ?? 0);
        $defaultUid = $languageId > 0 ? (int) ($record['l10n_parent'] ?? 0) : $uid;

        return self::staleByState($stored, $this->state($record, $defaultUid, $languageId));
    }

    /** @param array<string, mixed>|null $stored */
    public static function staleByState(?array $stored, string $state): bool
    {
        return $stored === null || ($stored['state'] ?? '') !== $state || (int) ($stored['analyzed'] ?? 0) < time() - 30 * 86400;
    }

    /**
     * Page states of many page records with one query (module list): same value as state() per record.
     *
     * @param list<array<string, mixed>> $records page rows with uid, tstamp, sys_language_uid, l10n_parent
     * @return array<int, string> uid → state
     */
    public function states(array $records): array
    {
        $pids = [];
        foreach ($records as $r) {
            $pids[(int) $r['sys_language_uid'] > 0 ? (int) $r['l10n_parent'] : (int) $r['uid']] = true;
        }
        $agg = [];
        foreach (array_chunk(array_keys($pids), 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tt_content');
            $qb->getRestrictions()->removeAll();
            $qb->select('pid', 'sys_language_uid')->addSelectLiteral('MAX(tstamp) AS t', 'COUNT(uid) AS n')->from('tt_content')
                ->where(
                    $qb->expr()->in('pid', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                    $qb->expr()->eq('deleted', 0)
                )->groupBy('pid', 'sys_language_uid');
            LiveRecords::add($qb, 'tt_content');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
                $agg[(int) $row['pid']][(int) $row['sys_language_uid']] = [(int) $row['t'], (int) $row['n']];
            }
        }
        $out = [];
        foreach ($records as $r) {
            $lang = (int) $r['sys_language_uid'];
            $pid = $lang > 0 ? (int) $r['l10n_parent'] : (int) $r['uid'];
            $a = $agg[$pid][$lang] ?? [0, 0];
            $b = $agg[$pid][-1] ?? [0, 0];
            $n = $a[1] + $b[1];
            $out[(int) $r['uid']] = self::stateHash((int) ($r['tstamp'] ?? 0), $n > 0 ? max($a[0], $b[0]) : 0, $n);
        }

        return $out;
    }

    private static function stateHash(int $pageTstamp, int $contentTstamp, int $count): string
    {
        return sha1($pageTstamp . '|' . $contentTstamp . '|' . $count . '|' . self::RULES_VERSION);
    }

    /** @return array{url: string, websiteTitle: string, slugBase: string, siteName: string, german: bool} */
    private function snippetContext(Site $site, int $defaultUid, int $languageId): array
    {
        try {
            $language = $site->getLanguageById($languageId);
        } catch (\Throwable) {
            $language = $site->getDefaultLanguage();
        }
        $base = rtrim((string) $language->getBase(), '/');
        try {
            $url = (string) $site->getRouter()->generateUri($defaultUid, ['_language' => $language]);
        } catch (\Throwable) {
            $url = $base . '/?id=' . $defaultUid;
        }
        // Site base without host (base: / or /en/): the router returns a path that already contains the base path;
        // the page lives on the host the backend is called with (CLI: setting frontendBaseUrl, see ContentFetcher).
        if (!preg_match('#^https?://#', $url)) {
            $host = self::requestHost();
            $url = $host . '/' . ltrim($url, '/');
            if (!preg_match('#^https?://#', $base)) {
                $base = $host . $base;
            }
        }
        $locale = method_exists($language, 'getLocale') ? (string) $language->getLocale() : '';
        $name = '';
        if (method_exists($language, 'getWebsiteTitle')) {
            $name = (string) $language->getWebsiteTitle();
        }
        $name = $name !== '' ? $name : (string) ($site->getConfiguration()['websiteTitle'] ?? '');

        return [
            'url' => $url,
            'websiteTitle' => $name,
            'slugBase' => $base,
            'siteName' => $name !== '' ? $name : (string) parse_url($url, \PHP_URL_HOST),
            'german' => $locale === '' || str_starts_with(strtolower($locale), 'de'),
        ];
    }

    private static function requestHost(): string
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($request instanceof \Psr\Http\Message\ServerRequestInterface) {
            $np = $request->getAttribute('normalizedParams');
            if (\is_object($np) && method_exists($np, 'getRequestHost')) {
                return rtrim((string) $np->getRequestHost(), '/');
            }
        }

        return '';
    }

    /** @param array<string, mixed> $record */
    private function state(array $record, int $defaultUid, int $languageId): string
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll();
        $qb->selectLiteral('MAX(tstamp) AS t', 'COUNT(uid) AS n')->from('tt_content')
            ->where(
                $qb->expr()->eq('pid', $qb->createNamedParameter($defaultUid, Connection::PARAM_INT)),
                $qb->expr()->in('sys_language_uid', $qb->createNamedParameter([$languageId, -1], Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('deleted', 0)
            );
        LiveRecords::add($qb, 'tt_content');
        $row = $qb->executeQuery()->fetchAssociative() ?: [];

        return self::stateHash((int) ($record['tstamp'] ?? 0), (int) ($row['t'] ?? 0), (int) ($row['n'] ?? 0));
    }

    /**
     * Other pages of the same site and language with the same title / description / keyword.
     *
     * @param array<string, mixed> $page
     * @return array{title: list<string>, description: list<string>, keyword: list<string>}
     */
    private function duplicates(Site $site, int $uid, int $languageId, array $page, Settings $settings): array
    {
        $title = trim((string) (($page['seo_title'] ?? '') !== '' ? $page['seo_title'] : ($page['title'] ?? '')));
        $out = ['title' => [], 'description' => [], 'keyword' => []];
        $queries = [
            'title' => $title,
            'description' => trim((string) ($page['description'] ?? '')),
            'keyword' => trim((string) ($page['tx_mignutiseo_keyword'] ?? '')),
        ];
        foreach ($queries as $what => $value) {
            if ($value === '') {
                continue;
            }
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid', 'pid', 'title', 'l10n_parent', 'sys_language_uid')->from('pages')
                ->where(
                    $qb->expr()->eq('deleted', 0),
                    $qb->expr()->neq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)),
                    $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($languageId, Connection::PARAM_INT)),
                    $qb->expr()->eq('tx_mignutiseo_skip', 0),
                    // A page that is not indexed does not compete in search results.
                    $qb->expr()->eq('no_index', 0),
                    $qb->expr()->in('doktype', $qb->createNamedParameter($settings->doktypes() ?: [1], Connection::PARAM_INT_ARRAY))
                )->setMaxResults(25);
            LiveRecords::add($qb, 'pages');
            $param = $qb->createNamedParameter($value);
            if ($what === 'title') {
                $qb->andWhere($qb->expr()->or(
                    $qb->expr()->eq('seo_title', $param),
                    $qb->expr()->and($qb->expr()->eq('seo_title', $qb->createNamedParameter('')), $qb->expr()->eq('title', $param))
                ));
            } elseif ($what === 'description') {
                $qb->andWhere($qb->expr()->eq('description', $param));
            } else {
                $qb->andWhere($qb->expr()->eq('tx_mignutiseo_keyword', $param));
            }
            foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
                $default = (int) $row['sys_language_uid'] > 0 ? (int) $row['l10n_parent'] : (int) $row['uid'];
                try {
                    if (GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($default)->getIdentifier() !== $site->getIdentifier()) {
                        continue;
                    }
                } catch (\Throwable) {
                    continue;
                }
                $out[$what][] = $row['title'] . ' [' . $row['uid'] . ']';
            }
        }

        return $out;
    }
}
