<?php

declare(strict_types=1);

namespace Mignuti\Seo\Linking;

use Mignuti\Seo\Analysis\Analyzer;
use Mignuti\Seo\Analysis\LiveRecords;
use Mignuti\Seo\Analysis\Messages;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Two lists below the overview of the backend module (Pro, WORD-171):
 *  - orphaned pages: rated, visible, indexed pages without an internal link from the content of another page (plugin
 *    pages of detail pages excluded) – and detail pages of records whose URL no checked page links to,
 *  - cannibalisation: pages of the same language that compete for the same search term (same focus keyword, a
 *    keyphrase that is another page's focus keyword, or the same title words).
 */
final class Overview
{
    /**
     * @param list<array<string, mixed>> $rows rows of the module list (ModuleController::rows)
     * @return array<string, mixed>|null
     */
    public function build(array $rows, int $id, Messages $m): ?array
    {
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($id);
        } catch (\Throwable) {
            return null;
        }
        $graph = GeneralUtility::makeInstance(LinkGraph::class);
        $tree = $graph->tree($site);
        $incoming = $graph->incoming($site);
        // Real pages only; detail pages of records (WORD-165) have their own list below.
        $rated = array_values(array_filter($rows, static fn (array $r): bool => empty($r['record']) && $r['status'] !== 'skip' && !$r['hidden'] && !$r['noIndex']));
        // Plugin pages of detail pages are reached through the detail URLs, not linked themselves.
        $pluginPages = [];
        foreach (\Mignuti\Seo\Analysis\RecordPages::sources($site) as $src) {
            if ((int) $src['detailPage'] > 0) {
                $pluginPages[(int) $src['detailPage']] = true;
            }
        }

        $orphans = [];
        foreach ($rated as $r) {
            $uid = (int) $r['uid'];
            if ($r['language'] === 0 && isset($tree[$uid]) && $uid !== $site->getRootPageId() && !isset($pluginPages[$uid]) && ($incoming[$uid] ?? []) === []) {
                $orphans[] = ['uid' => $uid, 'title' => $r['title'], 'slug' => $r['slug'], 'editUrl' => $r['editUrl'], 'keyword' => $r['keyword']];
            }
        }

        // Detail pages of records without a link from any checked page or detail page (only when link data exists).
        $recordOrphans = [];
        $records = array_values(array_filter($rows, static fn (array $r): bool => !empty($r['record']) && ($r['url'] ?? '') !== ''));
        $linked = $records !== [] ? $graph->linkedPaths($site) : [];
        if ($linked !== []) {
            foreach ($records as $r) {
                $sources = $linked[LinkGraph::urlKey((string) $r['url'])] ?? [];
                if ($sources === []) {
                    $recordOrphans[] = ['title' => $r['title'], 'url' => $r['url'], 'slug' => $r['slug'], 'source' => $r['sourceLabel'] ?? '', 'editUrl' => $r['editUrl'], 'languageTitle' => $r['languageTitle']];
                }
            }
        }

        // Keyphrases of the listed pages (not part of the module list query).
        $extra = [];
        $uids = array_map(static fn (array $r): int => (int) $r['uid'], $rated);
        foreach (array_chunk($uids, 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid', 'tx_mignutiseo_keyphrases')->from('pages')->where(
                $qb->expr()->in('uid', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->neq('tx_mignutiseo_keyphrases', $qb->createNamedParameter(''))
            );
            LiveRecords::add($qb, 'pages');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $p) {
                $extra[(int) $p['uid']] = (string) $p['tx_mignutiseo_keyphrases'];
            }
        }

        $byKeyword = [];
        $byTitle = [];
        foreach ($rated as $r) {
            $lang = $r['language'];
            $kw = Analyzer::normalize((string) $r['keyword']);
            if ($kw !== '') {
                $byKeyword[$lang . '|' . $kw][$r['uid']] = ['row' => $r, 'via' => 'keyword'];
            }
            $title = (string) ($r['seoTitle'] !== '' ? $r['seoTitle'] : $r['title']);
            $words = array_values(array_unique(array_filter(explode(' ', Analyzer::normalize($title)), static fn (string $w): bool => mb_strlen($w) > 2)));
            sort($words);
            if (\count($words) >= 2) {
                $byTitle[$lang . '|' . implode(' ', $words)][$r['uid']] = $r;
            }
        }
        // A keyphrase of one page that is the focus keyword of another page.
        foreach ($rated as $r) {
            foreach (Keyphrases::parse($extra[$r['uid']] ?? '', (string) $r['keyword']) as $p) {
                $key = $r['language'] . '|' . Analyzer::normalize($p);
                if (isset($byKeyword[$key]) && !isset($byKeyword[$key][$r['uid']])) {
                    $byKeyword[$key][$r['uid']] = ['row' => $r, 'via' => 'keyphrase'];
                }
            }
        }
        $groups = [];
        foreach ($byKeyword as $key => $list) {
            if (\count($list) < 2) {
                continue;
            }
            $term = '';
            $pages = [];
            foreach ($list as $e) {
                if ($e['via'] === 'keyword' && $term === '') {
                    $term = (string) $e['row']['keyword'];
                }
                $pages[] = self::page($e['row'], $e['via'] === 'keyphrase' ? $m->label('cannibal.viaKeyphrase') : '');
            }
            $groups[] = ['type' => $m->label('cannibal.keyword'), 'term' => $term, 'language' => $pages[0]['languageTitle'], 'pages' => $pages];
        }
        foreach ($byTitle as $list) {
            if (\count($list) < 2) {
                continue;
            }
            $first = reset($list);
            $groups[] = ['type' => $m->label('cannibal.title'), 'term' => (string) ($first['seoTitle'] !== '' ? $first['seoTitle'] : $first['title']),
                'language' => (string) $first['languageTitle'], 'pages' => array_values(array_map(static fn (array $r): array => self::page($r, ''), $list))];
        }

        $checked = 0;
        foreach (array_chunk($uids, 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_mignutiseo_linkgraph');
            $checked += (int) $qb->count('uid')->from('tx_mignutiseo_linkgraph')
                ->where($qb->expr()->in('page', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)), $qb->expr()->eq('record_key', $qb->createNamedParameter('')))
                ->executeQuery()->fetchOne();
        }

        return [
            'orphans' => $orphans,
            'orphanCount' => \count($orphans),
            'recordOrphans' => \array_slice($recordOrphans, 0, 200),
            'recordOrphanCount' => \count($recordOrphans),
            'hasRecords' => $records !== [],
            'recordLinkData' => $linked !== [],
            'groups' => $groups,
            'groupCount' => \count($groups),
            'coverage' => $m->label('linking.coverage', $checked, \count($uids)),
            'l' => [
                'orphans' => $m->label('linking.orphans'),
                'orphansIntro' => $m->label('linking.orphans.intro'),
                'orphansNone' => $m->label('linking.orphans.none'),
                'cannibal' => $m->label('cannibal.title.list'),
                'cannibalIntro' => $m->label('cannibal.intro'),
                'cannibalNone' => $m->label('cannibal.none'),
                'page' => $m->label('module.page'),
                'keyword' => $m->label('module.keyword'),
                'pro' => $m->label('linking.pro'),
                'records' => $m->label('linking.records'),
                'recordsIntro' => $m->label('linking.records.intro'),
                'recordsNone' => $m->label('linking.records.none'),
                'recordsNoData' => $m->label('linking.records.nodata'),
                'more' => $m->label('linking.more'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function page(array $r, string $note): array
    {
        return ['uid' => $r['uid'], 'title' => $r['title'], 'slug' => $r['slug'], 'editUrl' => $r['editUrl'], 'languageTitle' => $r['languageTitle'], 'note' => $note];
    }
}
