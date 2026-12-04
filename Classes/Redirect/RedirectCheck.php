<?php

declare(strict_types=1);

namespace Mignuti\Seo\Redirect;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Checks the core redirects of a site without any request: chains (a redirect points to the source of another
 * one), loops, and targets that lead nowhere (deleted or hidden page, path without page). Regular-expression
 * redirects and external targets are not followed.
 */
final class RedirectCheck
{
    private const MAX_REDIRECTS = 5000;
    private const MAX_HOPS = 10;

    /**
     * @return list<array{uid: int, type: string, status: string, source: string, target: string, hops: int, text: string}>
     */
    public function forSite(Site $site): array
    {
        if (!RedirectAssistant::redirectsTable()) {
            return [];
        }
        $hosts = $this->hosts($site);
        $redirects = $this->redirects($hosts);
        $bySource = [];
        foreach ($redirects as $r) {
            if ((int) $r['is_regexp'] === 1) {
                continue;
            }
            $bySource[self::key((string) $r['source_host'], (string) $r['source_path'])] = $r;
        }
        $slugs = $this->slugs();
        $issues = [];
        foreach ($redirects as $r) {
            if ((int) $r['is_regexp'] === 1) {
                continue;
            }
            $issue = $this->check($r, $bySource, $hosts, $site, $slugs);
            if ($issue !== null) {
                $issues[] = $issue;
            }
        }
        $order = ['bad' => 0, 'ok' => 1];
        usort($issues, static fn (array $a, array $b): int => [$order[$a['status']], $a['source']] <=> [$order[$b['status']], $b['source']]);

        return $issues;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, array<string, mixed>> $bySource
     * @param list<string> $hosts
     * @param array<int, array<string, true>> $slugs
     * @return array{uid: int, type: string, status: string, source: string, target: string, hops: int, text: string}|null
     */
    private function check(array $r, array $bySource, array $hosts, Site $site, array $slugs): ?array
    {
        $source = ((string) $r['source_host'] !== '*' ? (string) $r['source_host'] : '') . (string) $r['source_path'];
        $target = trim((string) $r['target']);
        $make = static fn (string $type, string $status, int $hops = 0, mixed ...$args): array => [
            'uid' => (int) $r['uid'], 'type' => $type, 'status' => $status, 'source' => $source, 'target' => $target, 'hops' => $hops,
            'text' => Labels::get('check.' . $type, ...$args),
        ];
        $visited = [(int) $r['uid'] => true];
        $hops = 0;
        $current = $r;
        while (true) {
            $t = trim((string) $current['target']);
            if (str_starts_with($t, 't3://page')) {
                $state = $this->pageState($t);
                if ($state === 'deleted') {
                    return $make('pageDeleted', 'bad', $hops);
                }
                if ($state === 'hidden') {
                    return $make('pageHidden', 'bad', $hops);
                }

                return $hops > 0 ? $make('chain', 'ok', $hops, $hops + 1) : null;
            }
            $path = $this->localPath($t, $hosts);
            if ($path === null) {
                return $hops > 0 ? $make('chain', 'ok', $hops, $hops + 1) : null; // external or t3://file etc.
            }
            $host = (string) $current['source_host'];
            $next = $bySource[self::key($host, $path)] ?? $bySource[self::key('*', $path)] ?? null;
            if ($next === null) {
                if ($hops > 0) {
                    return $make('chain', 'ok', $hops, $hops + 1);
                }

                return $this->pathExists($path, $site, $slugs) ? null : $make('target404', 'bad', 0, $path);
            }
            if (isset($visited[(int) $next['uid']])) {
                return $make('loop', 'bad', $hops + 1);
            }
            if (++$hops >= self::MAX_HOPS) {
                return $make('loop', 'bad', $hops);
            }
            $visited[(int) $next['uid']] = true;
            $current = $next;
        }
    }

    /** 'ok', 'hidden' or 'deleted' for a t3://page?uid=… target */
    private function pageState(string $target): string
    {
        if (!preg_match('/[?&]uid=(\d+)/', $target, $m)) {
            return 'ok';
        }
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('deleted', 'hidden', 'starttime', 'endtime')->from('pages')
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter((int) $m[1], Connection::PARAM_INT)))->executeQuery()->fetchAssociative();
        if (!\is_array($row) || (int) $row['deleted'] === 1) {
            return 'deleted';
        }
        $now = time();
        if ((int) $row['hidden'] === 1 || ((int) $row['endtime'] > 0 && (int) $row['endtime'] <= $now) || (int) $row['starttime'] > $now) {
            return 'hidden';
        }

        return 'ok';
    }

    /** Path of a target on one of the site's hosts, null for external or non-path targets */
    private function localPath(string $target, array $hosts): ?string
    {
        if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return self::normalize((string) parse_url($target, \PHP_URL_PATH));
        }
        if (preg_match('#^https?://#i', $target)) {
            $port = parse_url($target, \PHP_URL_PORT);
            $host = strtolower((string) parse_url($target, \PHP_URL_HOST)) . ($port ? ':' . $port : '');
            if (\in_array($host, $hosts, true)) {
                return self::normalize((string) (parse_url($target, \PHP_URL_PATH) ?: '/'));
            }
        }

        return null;
    }

    /**
     * Is there a page (or a file) at this path? Language base paths are stripped; when a page slug is a prefix of
     * the path (detail pages of route enhancers), the path counts as existing – it cannot be checked without a request.
     *
     * @param array<int, array<string, true>> $slugs
     */
    private function pathExists(string $path, Site $site, array $slugs): bool
    {
        if ($path === '/' || is_file(Environment::getPublicPath() . '/' . ltrim(rawurldecode($path), '/'))) {
            return true;
        }
        foreach ($site->getAllLanguages() as $language) {
            $base = self::normalize($language->getBase()->getPath() ?: '/');
            if ($base !== '/' && $path !== $base && !str_starts_with($path, $base . '/')) {
                continue;
            }
            $slug = $base === '/' ? $path : (substr($path, \strlen($base)) ?: '/');
            $slug = self::normalize(preg_replace('#\.html?$#', '', $slug) ?? $slug);
            $set = $slugs[$language->getLanguageId()] ?? [];
            if ($slug === '/' || isset($set[$slug])) {
                return true;
            }
            for ($p = \dirname($slug); $p !== '/' && $p !== '.' && $p !== ''; $p = \dirname($p)) {
                if (isset($set[$p])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> active redirects of the hosts (and '*') */
    private function redirects(array $hosts): array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_redirect');
        $qb->select('uid', 'source_host', 'source_path', 'is_regexp', 'target')->from('sys_redirect')
            ->where($qb->expr()->in('source_host', $qb->createNamedParameter(array_merge($hosts, ['*']), Connection::PARAM_STR_ARRAY)))
            ->orderBy('uid')->setMaxResults(self::MAX_REDIRECTS);
        $rows = $qb->executeQuery()->fetchAllAssociative();
        foreach ($rows as &$r) {
            $r['source_path'] = self::normalize((string) $r['source_path']);
        }

        return $rows;
    }

    /** @return array<int, array<string, true>> slugs of visible pages per language (all sites: a cheap, tolerant check) */
    private function slugs(): array
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $qb->select('slug', 'sys_language_uid')->from('pages')->where(
            $qb->expr()->eq('hidden', 0),
            $qb->expr()->notIn('doktype', [199, 254, 255])
        );
        if ($GLOBALS['TCA']['pages']['ctrl']['versioningWS'] ?? false) {
            $qb->andWhere($qb->expr()->eq('t3ver_wsid', 0));
        }
        $out = [];
        foreach ($qb->executeQuery()->iterateAssociative() as $row) {
            $out[(int) $row['sys_language_uid']][self::normalize((string) $row['slug'])] = true;
        }

        return $out;
    }

    /** @return list<string> */
    private function hosts(Site $site): array
    {
        $hosts = [];
        foreach ($site->getAllLanguages() as $language) {
            $h = RedirectAssistant::host($language->getBase());
            if ($h !== '') {
                $hosts[$h] = true;
            }
        }
        $h = RedirectAssistant::host($site->getBase());
        if ($h !== '') {
            $hosts[$h] = true;
        }

        return array_keys($hosts);
    }

    private static function normalize(string $path): string
    {
        $path = '/' . ltrim($path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private static function key(string $host, string $path): string
    {
        return strtolower($host) . '|' . self::normalize($path);
    }
}
