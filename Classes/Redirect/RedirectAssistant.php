<?php

declare(strict_types=1);

namespace Mignuti\Seo\Redirect;

use Mignuti\Seo\Analysis\LiveRecords;
use Mignuti\Seo\Feature;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Which addresses a page has right now, whether they were publicly reachable, how many internal links point to the
 * page and which target suits a redirect. Redirects themselves are core records (sys_redirect, EXT:redirects) – the
 * assistant only offers them, it never keeps a redirect list of its own.
 */
final class RedirectAssistant
{
    /** Page types with an address of their own (standard, shortcut, link to external URL is not a page address). */
    private const ADDRESS_DOKTYPES = [1, 4];
    /** Subpages of a deleted page that are listed as well (deleting a large tree should not flood the list). */
    public const MAX_SUBPAGES = 200;

    public static function available(): bool
    {
        return Feature::redirectAssistantEnabled() && ExtensionManagementUtility::isLoaded('redirects');
    }

    /**
     * Public addresses of a page (default language uid) right now: one entry per visible language.
     * $onlyLanguage limits it to one language (hiding a translation only affects that language).
     *
     * @return list<array{site: string, page: int, record: int, language: int, title: string, host: string, path: string}>
     */
    public function addresses(int $page, ?int $onlyLanguage = null): array
    {
        $default = $this->page($page);
        if ($default === null || !$this->public($default)) {
            return [];
        }
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($page);
        } catch (\Throwable) {
            return [];
        }
        $records = [0 => $default];
        foreach ($this->translations($page) as $t) {
            if ($this->public($t)) {
                $records[(int) $t['sys_language_uid']] = $t;
            }
        }
        $out = [];
        foreach ($records as $language => $record) {
            if ($onlyLanguage !== null && $language !== $onlyLanguage) {
                continue;
            }
            $address = $this->address($site, $page, $language, (string) $record['slug']);
            if ($address === null) {
                continue;
            }
            $out[] = ['site' => $site->getIdentifier(), 'page' => $page, 'record' => (int) $record['uid'], 'language' => $language,
                'title' => (string) $record['title'], 'host' => $address[0], 'path' => $address[1]];
        }

        return $out;
    }

    /**
     * Host ('*' when the site base has none) and path of a page in one language.
     *
     * @return array{0: string, 1: string}|null
     */
    public function address(Site $site, int $page, int $language, string $slug = ''): ?array
    {
        try {
            $siteLanguage = $site->getLanguageById($language);
        } catch (\Throwable) {
            return null;
        }
        if (method_exists($siteLanguage, 'isEnabled') && !$siteLanguage->isEnabled()) {
            return null;
        }
        $host = self::host($siteLanguage->getBase()) ?: (self::host($site->getBase()) ?: '*');
        try {
            $uri = $site->getRouter()->generateUri($page, ['_language' => $siteLanguage]);
            $path = $uri->getPath();
            if ($uri->getHost() !== '') {
                $host = self::host($uri);
            }
        } catch (\Throwable) {
            // Fallback without the router: language base path + slug (no route enhancers / suffixes known here).
            $path = rtrim($siteLanguage->getBase()->getPath(), '/') . '/' . ltrim($slug, '/');
        }
        if ($path === '' || $path === '/') {
            return null; // the start page of a language: nothing to redirect
        }

        return [$host, $path];
    }

    /** @param array<string, mixed> $record */
    public function public(array $record): bool
    {
        $now = time();

        return \in_array((int) $record['doktype'], self::ADDRESS_DOKTYPES, true)
            && (int) $record['hidden'] === 0
            && ((int) ($record['starttime'] ?? 0) === 0 || (int) $record['starttime'] <= $now)
            && ((int) ($record['endtime'] ?? 0) === 0 || (int) $record['endtime'] > $now);
    }

    /** @return array<string, mixed>|null live page record (also when it is hidden), null if missing or deleted */
    public function page(int $uid): ?array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $qb->select('uid', 'pid', 'title', 'slug', 'doktype', 'hidden', 'starttime', 'endtime', 'sys_language_uid', 'l10n_parent', 'is_siteroot')
            ->from('pages')->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)));
        LiveRecords::add($qb, 'pages');
        $row = $qb->executeQuery()->fetchAssociative();

        return \is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function translations(int $page): array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $qb->select('uid', 'pid', 'title', 'slug', 'doktype', 'hidden', 'starttime', 'endtime', 'sys_language_uid', 'l10n_parent')
            ->from('pages')->where(
                $qb->expr()->eq('l10n_parent', $qb->createNamedParameter($page, Connection::PARAM_INT)),
                $qb->expr()->gt('sys_language_uid', 0)
            );
        LiveRecords::add($qb, 'pages');

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /** @return list<int> default-language subpages (all levels, live, not deleted), at most MAX_SUBPAGES */
    public function subpages(int $page): array
    {
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $out = [];
        $queue = [$page];
        while ($queue !== [] && \count($out) < self::MAX_SUBPAGES) {
            $qb = $pool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
            $qb->select('uid')->from('pages')->where(
                $qb->expr()->in('pid', $qb->createNamedParameter(\array_slice($queue, 0, 500), Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('sys_language_uid', 0)
            )->orderBy('sorting');
            LiveRecords::add($qb, 'pages');
            $queue = \array_slice($queue, 500);
            foreach ($qb->executeQuery()->fetchFirstColumn() as $uid) {
                $out[] = (int) $uid;
                $queue[] = (int) $uid;
            }
        }

        return \array_slice($out, 0, self::MAX_SUBPAGES);
    }

    /**
     * Internal references to the page: links in content (t3://page?uid=…), shortcuts and redirects pointing to it.
     * A rough indicator for the editor („3 internal links point here“), not a full link index.
     */
    public function inboundLinks(int $page): int
    {
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $link = 't3://page?uid=' . $page;
        $count = 0;
        $qb = $pool->getQueryBuilderForTable('tt_content');
        $or = [];
        foreach (['"', '&', '#', ' ', "'"] as $end) {
            $or[] = $qb->expr()->like('bodytext', $qb->createNamedParameter('%' . $qb->escapeLikeWildcards($link . $end) . '%'));
        }
        $or[] = $qb->expr()->eq('header_link', $qb->createNamedParameter($link));
        $or[] = $qb->expr()->like('header_link', $qb->createNamedParameter($qb->escapeLikeWildcards($link) . ' %'));
        $qb->count('uid')->from('tt_content')->where($qb->expr()->or(...$or));
        LiveRecords::add($qb, 'tt_content');
        $count += (int) $qb->executeQuery()->fetchOne();

        $qb = $pool->getQueryBuilderForTable('pages');
        $qb->count('uid')->from('pages')->where(
            $qb->expr()->eq('doktype', 4),
            $qb->expr()->eq('shortcut', $qb->createNamedParameter($page, Connection::PARAM_INT))
        );
        $count += (int) $qb->executeQuery()->fetchOne();

        if (self::redirectsTable()) {
            $qb = $pool->getQueryBuilderForTable('sys_redirect');
            $qb->count('uid')->from('sys_redirect')->where($qb->expr()->or(
                $qb->expr()->eq('target', $qb->createNamedParameter($link)),
                $qb->expr()->like('target', $qb->createNamedParameter($qb->escapeLikeWildcards($link) . '&%'))
            ));
            $count += (int) $qb->executeQuery()->fetchOne();
        }

        return $count;
    }

    /**
     * Suggested target: the nearest visible parent page with an address, otherwise the start page of the site.
     *
     * @return string t3://page?uid=… or ''
     */
    public function suggestedTarget(int $page): string
    {
        $row = $this->page($page);
        $pid = $row !== null ? (int) $row['pid'] : 0;
        for ($i = 0; $pid > 0 && $i < 30; $i++) {
            $parent = $this->page($pid);
            if ($parent === null) {
                break;
            }
            if ((int) $parent['is_siteroot'] === 1 || $this->public($parent)) {
                return 't3://page?uid=' . (int) $parent['uid'];
            }
            $pid = (int) $parent['pid'];
        }
        try {
            return 't3://page?uid=' . GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($page)->getRootPageId();
        } catch (\Throwable) {
            return '';
        }
    }

    /** An active redirect already catches this address (exact path, with or without trailing slash). */
    public function redirectExists(string $host, string $path): bool
    {
        if (!self::redirectsTable()) {
            return false;
        }
        $variants = array_values(array_unique([$path, rtrim($path, '/'), rtrim($path, '/') . '/']));
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_redirect');
        $qb->count('uid')->from('sys_redirect')->where(
            $qb->expr()->in('source_path', $qb->createNamedParameter($variants, Connection::PARAM_STR_ARRAY)),
            $qb->expr()->in('source_host', $qb->createNamedParameter(array_values(array_unique([$host, '*'])), Connection::PARAM_STR_ARRAY))
        );

        return (int) $qb->executeQuery()->fetchOne() > 0;
    }

    /**
     * Host as the core redirect middleware compares it: with the port when it is not the default one
     * (RedirectHandler matches getHost() . ':' . getPort()).
     */
    public static function host(\Psr\Http\Message\UriInterface $uri): string
    {
        $host = strtolower($uri->getHost());

        return $host !== '' && $uri->getPort() !== null ? $host . ':' . $uri->getPort() : $host;
    }

    public static function redirectsTable(): bool
    {
        return isset($GLOBALS['TCA']['sys_redirect']);
    }
}
