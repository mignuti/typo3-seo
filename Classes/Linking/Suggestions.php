<?php

declare(strict_types=1);

namespace Mignuti\Seo\Linking;

use Mignuti\Seo\Analysis\Analyzer;
use Mignuti\Seo\Analysis\LiveRecords;
use Mignuti\Seo\Analysis\Messages;
use Mignuti\Seo\Analysis\Settings;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Linking box in the SEO tab (Pro, WORD-171), rule based – no AI, no external request:
 *  - incoming links of the page (0 = orphaned page),
 *  - „link from here“: other pages whose focus keyword / keyphrases appear in the text of this page, or that share
 *    several frequent terms with it, and that this page does not link yet,
 *  - „link to here“: pages whose text mentions the keyphrases of this page but that do not link to it yet.
 */
final class Suggestions
{
    private const MAX = 5;

    /**
     * @param array<string, mixed> $overrides form values (focus keyword / keyphrases currently typed)
     * @return array<string, mixed>|null
     */
    public function forPage(int $uid, array $overrides, Messages $m): ?array
    {
        $record = BackendUtility::getRecord('pages', $uid);
        if (!\is_array($record)) {
            return null;
        }
        $lang = (int) ($record['sys_language_uid'] ?? 0);
        $default = $lang > 0 ? (int) $record['l10n_parent'] : $uid;
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($default);
        } catch (\Throwable) {
            return null;
        }
        $settings = Settings::forSite($site);
        $graph = GeneralUtility::makeInstance(LinkGraph::class);
        $tree = $graph->tree($site);
        $keyword = trim((string) ($overrides['tx_mignutiseo_keyword'] ?? $record['tx_mignutiseo_keyword'] ?? ''));
        $phrases = array_values(array_filter(array_merge([$keyword], Keyphrases::parse((string) ($overrides['tx_mignutiseo_keyphrases'] ?? $record['tx_mignutiseo_keyphrases'] ?? ''), $keyword))));

        $own = $graph->row($uid);
        $body = (string) ($own['body'] ?? '');
        $ownTerms = array_filter(explode(',', (string) ($own['terms'] ?? '')));
        $linked = array_fill_keys(LinkGraph::ints((string) ($own['targets'] ?? '')), true);
        $linked += $graph->contentTargets([$default], $tree)[$default] ?? [];
        $incoming = $graph->incoming($site)[$default] ?? [];

        $candidates = $this->candidates(array_keys($tree), $lang, $default, $settings);
        $termsByPage = [];
        foreach ($graph->rows($site->getIdentifier(), $lang) as $r) {
            $termsByPage[(int) $r['page_default']] = array_filter(explode(',', (string) $r['terms']));
        }

        // Link from here
        $out = [];
        foreach ($candidates as $def => $c) {
            if (isset($linked[$def])) {
                continue;
            }
            $score = 0;
            $reason = '';
            if ($body !== '') {
                foreach ($c['phrases'] as $p) {
                    if (Analyzer::contains($body, $p)) {
                        $score = 10 + Analyzer::occurrences($body, $p) + str_word_count($p);
                        $reason = $m->label('link.reason.phrase', $p);
                        break;
                    }
                }
            }
            if ($score === 0 && $ownTerms !== [] && ($termsByPage[$def] ?? []) !== []) {
                $shared = array_values(array_intersect($ownTerms, $termsByPage[$def]));
                if (\count($shared) >= 3) {
                    $score = \count($shared);
                    $reason = $m->label('link.reason.terms', implode(', ', \array_slice($shared, 0, 4)));
                }
            }
            if ($score > 0) {
                $out[] = ['score' => $score] + $this->item($c, $reason);
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        // Link to here
        $in = [];
        foreach ($phrases as $p) {
            foreach ($graph->pagesMentioning($site->getIdentifier(), $lang, $p) as $def) {
                if ($def === $default || isset($incoming[$def]) || isset($in[$def]) || !isset($candidates[$def]) || \count($in) >= self::MAX) {
                    continue;
                }
                $in[$def] = $this->item($candidates[$def], $m->label('link.reason.mentions', $p));
            }
        }

        return [
            'incoming' => \count($incoming),
            'orphan' => $incoming === [] && $default !== $site->getRootPageId(),
            'analyzed' => $own !== null,
            'hasPhrase' => $phrases !== [],
            'outgoing' => array_map(static function (array $i): array {
                unset($i['score']);

                return $i;
            }, \array_slice($out, 0, self::MAX)),
            'toHere' => array_values($in),
            'l' => [
                'title' => $m->label('link.title'),
                'incoming' => $m->label('link.incoming', \count($incoming)),
                'orphan' => $m->label('link.orphan'),
                'orphanHint' => $m->label('link.orphan.hint'),
                'outgoing' => $m->label('link.outgoing'),
                'toHere' => $m->label('link.toHere'),
                'none' => $m->label('link.none'),
                'noPhrase' => $m->label('link.noPhrase'),
                'notAnalyzed' => $m->label('link.notAnalyzed'),
                'terms' => $m->label('link.terms'),
                'copy' => $m->label('link.copy'),
                'edit' => $m->label('link.edit'),
            ],
        ];
    }

    /**
     * Pages of the same site and language that can be linked: rated (not skipped, indexed, visible, page doktype).
     *
     * @param list<int> $siteUids
     * @return array<int, array<string, mixed>> default uid → page
     */
    private function candidates(array $siteUids, int $lang, int $self, Settings $settings): array
    {
        $out = [];
        foreach (array_chunk($siteUids, 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid', 'l10n_parent', 'title', 'seo_title', 'slug', 'tx_mignutiseo_keyword', 'tx_mignutiseo_keyphrases')->from('pages')->where(
                $qb->expr()->in($lang > 0 ? 'l10n_parent' : 'uid', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($lang, Connection::PARAM_INT)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->eq('hidden', 0),
                $qb->expr()->eq('no_index', 0),
                $qb->expr()->eq('tx_mignutiseo_skip', 0),
                $qb->expr()->in('doktype', $qb->createNamedParameter($settings->doktypes() ?: [1], Connection::PARAM_INT_ARRAY))
            );
            LiveRecords::add($qb, 'pages');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $r) {
                $def = $lang > 0 ? (int) $r['l10n_parent'] : (int) $r['uid'];
                if ($def === $self) {
                    continue;
                }
                $kw = trim((string) $r['tx_mignutiseo_keyword']);
                $r['phrases'] = array_values(array_filter(array_merge([$kw], Keyphrases::parse((string) $r['tx_mignutiseo_keyphrases'], $kw))));
                $r['default'] = $def;
                $out[$def] = $r;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private function item(array $page, string $reason): array
    {
        $title = trim((string) $page['title']);

        return [
            'uid' => (int) $page['default'],
            'title' => $title !== '' ? $title : '[' . $page['uid'] . ']',
            'slug' => (string) $page['slug'],
            'reason' => $reason,
            'link' => 't3://page?uid=' . (int) $page['default'],
            'editUrl' => (string) GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute('record_edit', ['edit' => ['pages' => [(int) $page['uid'] => 'edit']]]),
        ];
    }
}
