<?php

declare(strict_types=1);

namespace Mignuti\Seo\Controller;

use Mignuti\Seo\Analysis\LiveRecords;
use Mignuti\Seo\Analysis\Messages;
use Mignuti\Seo\Analysis\PageAnalysis;
use Mignuti\Seo\Analysis\RecordAnalysis;
use Mignuti\Seo\Analysis\RecordPages;
use Mignuti\Seo\Analysis\RecordResultRepository;
use Mignuti\Seo\Analysis\ResultRepository;
use Mignuti\Seo\Analysis\Settings;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryHelper;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\FormProtection\AbstractFormProtection;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Web → SEO-Ampel: all pages below the page selected in the page tree (with translations) and their traffic light,
 * filterable by status, language and text; checks pages that were never checked or changed since (in steps of
 * ~20 s); CSV export. Pages the user may not see are not listed. Below: detail pages of records (RecordPages) whose
 * plugin page is in the list (all of them at the site root).
 */
final class ModuleController
{
    public const ROUTE = 'web_mignutiseo';
    private const MAX_PAGES = 3000;
    private const STEP_SECONDS = 20.0;
    private const STATUSES = ['bad', 'ok', 'good', 'none', 'skip'];

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), \is_array($request->getParsedBody()) ? $request->getParsedBody() : []);
        $id = (int) ($params['id'] ?? 0);
        $filter = [
            'status' => \in_array((string) ($params['status'] ?? ''), self::STATUSES, true) ? (string) $params['status'] : '',
            'lang' => (string) ($params['lang'] ?? '') === '' ? '' : (string) (int) $params['lang'],
            'q' => mb_substr(trim((string) ($params['q'] ?? '')), 0, 100),
        ];
        $m = new Messages();
        $protection = $this->formProtection($request);
        $moduleUrl = (string) GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute(self::ROUTE);
        $pages = $id > 0 ? $this->pages($id) : [];
        $site = $pages !== [] ? self::siteOf($id) : null;
        $records = $site !== null ? GeneralUtility::makeInstance(RecordPages::class)->allEntries($site, array_map(static fn (array $p): int => (int) $p['uid'], $pages)) : [];

        $action = (string) ($params['action'] ?? '');
        // WORD-167: licence key form (own token, system maintainers only).
        if ($action === \Mignuti\Seo\License\LicensePanel::ACTION && $request->getMethod() === 'POST') {
            $code = (string) \Mignuti\Seo\License\LicensePanel::handle($params, $protection);
            if (method_exists($protection, 'persistSessionToken')) {
                $protection->persistSessionToken();
            }

            return new RedirectResponse($this->url($moduleUrl, ['id' => $id, 'lic' => $code]) . '#mig-license', 303);
        }
        if ($action !== '' && $request->getMethod() === 'POST') {
            $tokenAction = $action === 'export' ? 'export' : (str_starts_with($action, 'import') ? 'import' : 'analyze');
            if (!$protection->validateToken((string) ($params['formToken'] ?? ''), 'mignuti_seo', $tokenAction)) {
                return new HtmlResponse('Invalid form token', 403);
            }
            // mig-word169:start – CSV import of meta data
            if ($tokenAction === 'import') {
                if (method_exists($protection, 'persistSessionToken')) {
                    $protection->persistSessionToken();
                }

                return $this->importAction($request, $action, $id, $pages, $site, $m, $moduleUrl);
            }
            // mig-word169:end
            if ($action === 'export') {
                return $this->csv(self::filter(array_merge($this->rows($pages, $m), $this->recordRows($records, $m, $site)), $filter), $m);
            }
            if (method_exists($protection, 'persistSessionToken')) {
                $protection->persistSessionToken();
            }
            // "All again": everything checked before the first click (since), over several steps.
            $since = (int) ($params['since'] ?? 0) ?: time();
            [$done, $left] = $this->analyzeStep($pages, $action === 'all' ? $since : 0, $site, $records);
            $done += (int) ($params['doneBefore'] ?? 0);

            return new RedirectResponse($this->url($moduleUrl, ['id' => $id] + array_filter($filter, static fn ($v) => $v !== '') + ['done' => $done, 'left' => $left, 'mode' => $action, 'since' => $since]), 303);
        }

        $recordAll = $this->recordRows($records, $m, $site);
        $pageRows = $this->rows($pages, $m);
        $all = array_merge($pageRows, $recordAll);
        $rows = self::filter($pageRows, $filter);
        $recordGroups = [];
        foreach (self::filter($recordAll, $filter) as $r) {
            $recordGroups[$r['sourceKey']] ??= ['label' => $r['sourceLabel'], 'rows' => [], 'count' => 0];
            $recordGroups[$r['sourceKey']]['rows'][] = $r;
            $recordGroups[$r['sourceKey']]['count']++;
        }
        $counts = array_fill_keys(self::STATUSES, 0);
        $pending = 0;
        foreach ($all as $r) {
            $counts[$r['status']]++;
            $pending += $r['status'] === 'none' || $r['stale'] ? 1 : 0;
        }
        $cards = [];
        foreach (self::STATUSES as $s) {
            $cards[] = ['status' => $s, 'label' => $m->status($s), 'count' => $counts[$s], 'icon' => self::icon($s)];
        }
        $languages = [];
        $settings = null;
        if ($id > 0) {
            try {
                $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($id);
                $settings = Settings::forSite($site);
                foreach ($site->getLanguages() as $l) {
                    $languages[] = ['id' => (string) $l->getLanguageId(), 'title' => $l->getTitle(), 'selected' => $filter['lang'] === (string) $l->getLanguageId()];
                }
            } catch (\Throwable) {
            }
        }
        $statusOptions = [];
        foreach (self::STATUSES as $s) {
            $statusOptions[] = ['value' => $s, 'label' => $m->status($s), 'selected' => $filter['status'] === $s];
        }
        $vars = [
            'id' => $id,
            'moduleUrl' => $moduleUrl,
            'moduleParams' => self::queryParams($moduleUrl),
            'rows' => $rows,
            'recordGroups' => array_values($recordGroups),
            'recordTotal' => \count($recordAll),
            'cards' => $cards,
            'filter' => $filter,
            'languages' => $languages,
            'statusOptions' => $statusOptions,
            'total' => \count($pages),
            'truncated' => \count($pages) >= self::MAX_PAGES,
            'tokenAnalyze' => $protection->generateToken('mignuti_seo', 'analyze'),
            'tokenExport' => $protection->generateToken('mignuti_seo', 'export'),
            'hasDone' => isset($params['done']),
            'done' => (int) ($params['done'] ?? 0),
            'left' => (int) ($params['left'] ?? 0),
            'lastMode' => (string) ($params['mode'] ?? 'stale') === 'all' ? 'all' : 'stale',
            'since' => (int) ($params['since'] ?? 0),
            'pending' => $pending,
            'thresholds' => $settings?->all() ?? Settings::DEFAULTS,
            'l' => $this->labels($m),
            // WORD-171 (Pro): orphaned pages and cannibalisation below the list.
            'linking' => \Mignuti\Seo\Feature::linking() && $id > 0 ? GeneralUtility::makeInstance(\Mignuti\Seo\Linking\Overview::class)->build($all, $id, $m) : null,
        ];
        // WORD-167: licence card + note on the Pro functions.
        $vars['lic'] = \Mignuti\Seo\License\LicensePanel::vars($protection, (string) ($params['lic'] ?? ''));
        // mig-word169:start – list editing + CSV import
        $vars += $this->listEditVars($request, $protection, $site, $languages, $m, $id, $params);
        // mig-word169:end
        if (method_exists($protection, 'persistSessionToken')) {
            $protection->persistSessionToken();
        }

        return $this->render($request, $vars, $m);
    }

    /**
     * Page records (default language + translations) below $id that the user may see.
     *
     * @return list<array<string, mixed>>
     */
    private function pages(int $id): array
    {
        $user = $GLOBALS['BE_USER'];
        if (!$user instanceof BackendUserAuthentication) {
            return [];
        }
        $perms = $user->getPagePermsClause(Permission::PAGE_SHOW);
        // The selected page must be inside the user's web mounts (the permission clause alone does not check that).
        if (BackendUtility::readPageAccess($id, $perms) === false) {
            return [];
        }
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $fields = ['uid', 'pid', 'title', 'seo_title', 'description', 'slug', 'doktype', 'hidden', 'no_index', 'sys_language_uid', 'l10n_parent', 'tx_mignutiseo_keyword', 'tx_mignutiseo_skip', 'tstamp'];
        // mig-word169:start – meta fields for list editing (og_* only with EXT:seo), edit lock
        $fields = array_values(array_unique(array_merge($fields, \Mignuti\Seo\Backend\MetaEditor::availableFields(), isset($GLOBALS['TCA']['pages']['columns']['editlock']) ? ['editlock'] : [])));
        // mig-word169:end
        $out = [];
        $queue = [$id];
        $first = true;
        while ($queue !== [] && \count($out) < self::MAX_PAGES) {
            $qb = $pool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
            $qb->select(...$fields)->from('pages')
                ->where(
                    $qb->expr()->in($first ? 'uid' : 'pid', $qb->createNamedParameter(\array_slice($queue, 0, 500), Connection::PARAM_INT_ARRAY)),
                    $qb->expr()->eq('sys_language_uid', 0),
                    QueryHelper::stripLogicalOperatorPrefix($perms)
                )->orderBy('pid')->addOrderBy('sorting');
            LiveRecords::add($qb, 'pages');
            $queue = \array_slice($queue, 500);
            $first = false;
            foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
                $row['_depth'] = 0;
                $out[(int) $row['uid']] = $row;
                $queue[] = (int) $row['uid'];
            }
        }
        if ($out === []) {
            return [];
        }
        $list = [];
        $translations = [];
        foreach (array_chunk(array_keys($out), 500) as $chunk) {
            $qb = $pool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
            $qb->select(...$fields)->from('pages')->where(
                $qb->expr()->in('l10n_parent', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->gt('sys_language_uid', 0)
            );
            LiveRecords::add($qb, 'pages');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $t) {
                if ($user instanceof BackendUserAuthentication && !$user->checkLanguageAccess((int) $t['sys_language_uid'])) {
                    continue;
                }
                $translations[(int) $t['l10n_parent']][] = $t;
            }
        }
        foreach ($out as $uid => $row) {
            $list[] = $row;
            foreach ($translations[$uid] ?? [] as $t) {
                $list[] = $t;
            }
        }

        return \array_slice($list, 0, self::MAX_PAGES);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{status: string, lang: string, q: string} $filter
     * @return list<array<string, mixed>>
     */
    private static function filter(array $rows, array $filter): array
    {
        return array_values(array_filter($rows, static function (array $r) use ($filter): bool {
            if ($filter['status'] !== '' && $filter['status'] !== $r['status'] && !($filter['status'] === 'none' && $r['stale'])) {
                return false;
            }
            if ($filter['lang'] !== '' && (int) $filter['lang'] !== $r['language']) {
                return false;
            }

            return $filter['q'] === '' || mb_stripos($r['title'] . ' ' . $r['seoTitle'] . ' ' . $r['slug'] . ' ' . $r['keyword'] . ' ' . $r['uid'], $filter['q']) !== false;
        }));
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @return list<array<string, mixed>>
     */
    private function rows(array $pages, Messages $m): array
    {
        $results = GeneralUtility::makeInstance(ResultRepository::class)->forPages(array_map(static fn (array $p): int => (int) $p['uid'], $pages));
        $states = GeneralUtility::makeInstance(PageAnalysis::class)->states($pages);
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        $returnUrls = [];
        $settingsCache = [];
        $langTitles = [];
        $rows = [];
        foreach ($pages as $p) {
            $uid = (int) $p['uid'];
            $lang = (int) $p['sys_language_uid'];
            $default = $lang > 0 ? (int) $p['l10n_parent'] : $uid;
            if (!isset($settingsCache[$default])) {
                try {
                    $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($default);
                    $settingsCache[$default] = Settings::forSite($site);
                    foreach ($site->getLanguages() as $l) {
                        $langTitles[$site->getIdentifier()][$l->getLanguageId()] = $l->getTitle();
                    }
                    $siteId = $site->getIdentifier();
                } catch (\Throwable) {
                    $settingsCache[$default] = Settings::fromArray([]);
                    $siteId = '';
                }
            }
            $settings = $settingsCache[$default];
            $res = $results[$uid] ?? null;
            if ((int) $p['tx_mignutiseo_skip'] === 1 || !\in_array((int) $p['doktype'], $settings->doktypes(), true)) {
                $status = 'skip';
            } elseif ($res === null) {
                $status = 'none';
            } else {
                $status = (string) $res['status'];
            }
            $stale = $res !== null && $status !== 'skip' && PageAnalysis::staleByState($res, $states[$uid] ?? '');
            $issues = [];
            if ($res !== null && $status !== 'skip') {
                foreach ($m->checks($res['checks']) as $c) {
                    if ($c['status'] === 'bad' || $c['status'] === 'ok') {
                        $issues[] = ['status' => $c['status'], 'icon' => self::icon($c['status']), 'statusLabel' => $m->label('icon.' . $c['status']), 'text' => $c['title'] . ': ' . $c['text']];
                    }
                }
            }
            $rows[] = [
                'uid' => $uid,
                'title' => (string) $p['title'],
                'seoTitle' => (string) $p['seo_title'],
                'slug' => (string) $p['slug'],
                'hidden' => (int) $p['hidden'] === 1,
                'noIndex' => (int) $p['no_index'] === 1,
                'language' => $lang,
                'languageTitle' => $langTitles[$siteId ?? ''][$lang] ?? (string) $lang,
                'keyword' => (string) $p['tx_mignutiseo_keyword'],
                'status' => $status,
                'statusLabel' => $m->status($status),
                'icon' => self::icon($status),
                'score' => $res !== null && $status !== 'skip' ? (int) $res['score'] : null,
                'problems' => (int) ($res['problems'] ?? 0),
                'improvements' => (int) ($res['improvements'] ?? 0),
                'issues' => \array_slice($issues, 0, 3),
                'moreIssues' => max(0, \count($issues) - 3),
                'allIssues' => $issues,
                'hasScore' => $res !== null && $status !== 'skip',
                'hasStats' => isset($res['stats']['words']),
                'words' => $res['stats']['words'] ?? null,
                'flesch' => $res['stats']['flesch'] ?? null,
                'titleChars' => $res['stats']['titleChars'] ?? null,
                'descriptionChars' => $res['stats']['descriptionChars'] ?? null,
                'analyzed' => $res !== null ? BackendUtility::datetime((int) $res['analyzed']) : '',
                'stale' => $stale,
                'editUrl' => (string) $uriBuilder->buildUriFromRoute('record_edit', ['edit' => ['pages' => [$uid => 'edit']], 'returnUrl' => $returnUrls[$default] ??= (string) $uriBuilder->buildUriFromRoute(self::ROUTE, ['id' => $default])]),
            ] + $this->metaRow($p);
        }

        return $rows;
    }

    /**
     * Rows of detail pages of records, same keys as rows() (filter, CSV) plus source, URL and links.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function recordRows(array $entries, Messages $m, ?Site $site): array
    {
        if ($entries === [] || $site === null) {
            return [];
        }
        $results = GeneralUtility::makeInstance(RecordResultRepository::class)->forIds(array_map(static fn (array $e): string => (string) $e['id'], $entries));
        $langTitles = [];
        foreach ($site->getLanguages() as $l) {
            $langTitles[$l->getLanguageId()] = $l->getTitle();
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        $rows = [];
        foreach ($entries as $e) {
            $res = $results[$e['id']] ?? null;
            $status = $res === null ? 'none' : (string) $res['status'];
            $stale = $res !== null && RecordAnalysis::isStale($res, $e);
            $issues = [];
            if ($res !== null && $status === 'error') {
                $issues[] = ['status' => 'bad', 'icon' => self::icon('bad'), 'statusLabel' => $m->label('icon.bad'), 'text' => $m->label('status.error') . ((string) $res['fetch_error'] !== '' ? ' (' . $res['fetch_error'] . ')' : '')];
            } elseif ($res !== null) {
                foreach ($m->checks($res['checks']) as $c) {
                    if ($c['status'] === 'bad' || $c['status'] === 'ok') {
                        $issues[] = ['status' => $c['status'], 'icon' => self::icon($c['status']), 'statusLabel' => $m->label('icon.' . $c['status']), 'text' => $c['title'] . ': ' . $c['text']];
                    }
                }
            }
            $editUrl = '';
            if ($e['table'] !== '' && $e['uid'] > 0 && $user instanceof BackendUserAuthentication && $user->check('tables_modify', $e['table'])) {
                $editUrl = (string) $uriBuilder->buildUriFromRoute('record_edit', ['edit' => [$e['table'] => [$e['uid'] => 'edit']], 'returnUrl' => (string) $uriBuilder->buildUriFromRoute(self::ROUTE, ['id' => $e['detailPage'] ?: $site->getRootPageId()])]);
            }
            $title = $res !== null && (string) $res['title'] !== '' ? (string) $res['title'] : (string) $e['title'];
            $rows[] = [
                'record' => true,
                'sourceKey' => $e['source'],
                'sourceLabel' => $e['label'],
                'uid' => $e['table'] !== '' && $e['uid'] > 0 ? $e['table'] . ':' . $e['uid'] : $e['source'],
                'title' => $title,
                'seoTitle' => $res !== null ? (string) $res['seo_title'] : '',
                'slug' => $e['path'],
                'url' => $e['url'],
                'hidden' => false,
                'noIndex' => false,
                'language' => (int) $e['language'],
                'languageTitle' => $langTitles[(int) $e['language']] ?? (string) $e['language'],
                'keyword' => '',
                'status' => $status === 'error' ? 'bad' : $status,
                'statusLabel' => $m->status($status),
                'icon' => self::icon($status === 'error' ? 'bad' : $status),
                'score' => $res !== null && $status !== 'error' ? (int) $res['score'] : null,
                'problems' => (int) ($res['problems'] ?? 0),
                'improvements' => (int) ($res['improvements'] ?? 0),
                'issues' => \array_slice($issues, 0, 3),
                'moreIssues' => max(0, \count($issues) - 3),
                'allIssues' => $issues,
                'hasScore' => $res !== null && $status !== 'error',
                'hasStats' => isset($res['stats']['words']),
                'words' => $res['stats']['words'] ?? null,
                'flesch' => $res['stats']['flesch'] ?? null,
                'titleChars' => $res['stats']['titleChars'] ?? null,
                'descriptionChars' => $res['stats']['descriptionChars'] ?? null,
                'analyzed' => $res !== null ? BackendUtility::datetime((int) $res['analyzed']) : '',
                'stale' => $stale,
                'editUrl' => $editUrl,
            ];
        }

        return $rows;
    }

    private static function siteOf(int $pageId): ?Site
    {
        try {
            return GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($pageId);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @param int $allSince 0 = only new/changed pages, otherwise all pages checked before this time
     * @param list<array<string, mixed>> $records detail pages of records (RecordPages entries), checked after the pages
     * @return array{0: int, 1: int} checked now, still open
     */
    private function analyzeStep(array $pages, int $allSince, ?Site $site = null, array $records = []): array
    {
        $start = microtime(true);
        $repo = GeneralUtility::makeInstance(ResultRepository::class);
        $analysis = GeneralUtility::makeInstance(PageAnalysis::class);
        $results = $repo->forPages(array_map(static fn (array $p): int => (int) $p['uid'], $pages));
        $states = $analysis->states($pages);
        $todo = [];
        foreach ($pages as $p) {
            $uid = (int) $p['uid'];
            if ((int) $p['tx_mignutiseo_skip'] === 1) {
                continue;
            }
            if ($allSince > 0 ? (int) ($results[$uid]['analyzed'] ?? 0) < $allSince : PageAnalysis::staleByState($results[$uid] ?? null, $states[$uid] ?? '')) {
                $todo[] = $uid;
            }
        }
        $recordTodo = [];
        if ($site !== null && $records !== []) {
            $this->prune($site, $records);
            $stored = GeneralUtility::makeInstance(RecordResultRepository::class)->forIds(array_map(static fn (array $e): string => (string) $e['id'], $records));
            foreach ($records as $e) {
                $res = $stored[$e['id']] ?? null;
                if ($allSince > 0 ? (int) ($res['analyzed'] ?? 0) < $allSince : RecordAnalysis::isStale($res, $e)) {
                    $recordTodo[] = $e;
                }
            }
        }
        $total = \count($todo) + \count($recordTodo);
        $done = 0;
        $i = 0;
        foreach ($todo as $uid) {
            if (microtime(true) - $start > self::STEP_SECONDS) {
                return [$done, $total - $i];
            }
            $run = $analysis->run($uid, [], true, false);
            $done += isset($run['result']) ? 1 : 0;
            $i++;
        }
        $recordAnalysis = GeneralUtility::makeInstance(RecordAnalysis::class);
        foreach ($recordTodo as $e) {
            if (microtime(true) - $start > self::STEP_SECONDS) {
                return [$done, $total - $i];
            }
            $recordAnalysis->run($site, $e, true, false);
            // A detail page that cannot be fetched is checked too (stored as error), so the loop always ends.
            $done++;
            $i++;
        }

        return [$done, 0];
    }

    /**
     * Forget results of detail pages whose record or sitemap entry is gone (only for sources that still deliver
     * entries – an unreachable sitemap must not wipe the results).
     *
     * @param list<array<string, mixed>> $records
     */
    private function prune(Site $site, array $records): void
    {
        $bySource = [];
        foreach ($records as $e) {
            $bySource[$e['source']][] = (string) $e['id'];
        }
        $repo = GeneralUtility::makeInstance(RecordResultRepository::class);
        foreach ($bySource as $source => $ids) {
            $repo->prune($site->getIdentifier(), (string) $source, $ids);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function csv(array $rows, Messages $m): ResponseInterface
    {
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, "\xEF\xBB\xBF");
        $head = ['uid', 'language', 'title', 'slug', 'status', 'score', 'problems', 'improvements', 'focus_keyword', 'title_chars', 'description_chars', 'words', 'flesch', 'issues', 'analyzed'];
        // mig-word169:start – meta columns at the end: export → edit → import (MetaCsv)
        $metaCols = self::metaColumns();
        $head = array_merge($head, array_keys($metaCols));
        // mig-word169:end
        fputcsv($fh, array_map(static fn (string $h): string => $m->label('csv.' . $h), $head), ';', '"', '\\');
        foreach ($rows as $r) {
            $line = [$r['uid'], $r['languageTitle'], $r['title'], $r['slug'], $r['statusLabel'], $r['score'] ?? '', $r['problems'], $r['improvements'], $r['keyword'],
                $r['titleChars'] ?? '', $r['descriptionChars'] ?? '', $r['words'] ?? '', $r['flesch'] ?? '',
                implode(' | ', array_map(static fn (array $i): string => $i['statusLabel'] . ': ' . $i['text'], $r['allIssues'])), $r['analyzed']];
            foreach ($metaCols as $field) {
                $line[] = empty($r['record']) ? (string) ($r['metaValues'][$field] ?? '') : ($field === 'seo_title' ? (string) $r['seoTitle'] : '');
            }
            // No formulas in spreadsheet programs.
            $line = array_map(static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v, $line);
            fputcsv($fh, $line, ';', '"', '\\');
        }
        rewind($fh);
        $body = new Stream('php://temp', 'w+');
        $body->write((string) stream_get_contents($fh));
        fclose($fh);

        return (new Response())->withBody($body)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="seo-ampel-' . date('Y-m-d') . '.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed> $vars */
    private function render(ServerRequestInterface $request, array $vars, Messages $m): ResponseInterface
    {
        $container = GeneralUtility::getContainer();
        $factory = $container->has(ModuleTemplateFactory::class) ? $container->get(ModuleTemplateFactory::class) : GeneralUtility::makeInstance(ModuleTemplateFactory::class);
        $moduleTemplate = $factory->create($request);
        $moduleTemplate->setTitle($m->label('module.title'));
        if ($vars['id'] > 0) {
            $pageInfo = BackendUtility::readPageAccess($vars['id'], $GLOBALS['BE_USER']->getPagePermsClause(Permission::PAGE_SHOW));
            if (\is_array($pageInfo)) {
                $moduleTemplate->getDocHeaderComponent()->setMetaInformation($pageInfo);
            }
        }
        GeneralUtility::makeInstance(PageRenderer::class)->addCssFile('EXT:mignuti_seo/Resources/Public/Css/seo.css');
        // mig-word169:start
        if (!empty($vars['listEdit'])) {
            GeneralUtility::makeInstance(PageRenderer::class)->loadJavaScriptModule('@mignuti/seo/list-edit.js');
        }
        // mig-word169:end
        $vars['brand'] = \Mignuti\Seo\Backend\Brand::vars();
        $moduleTemplate->assignMultiple($vars);

        return $moduleTemplate->renderResponse('Module/Index');
    }

    /** @return array<string, string> */
    private function labels(Messages $m): array
    {
        $keys = ['module.title', 'module.intro', 'module.selectPage', 'module.filter', 'module.status', 'module.language', 'module.all', 'module.search',
            'module.apply', 'module.reset', 'module.analyzeStale', 'module.analyzeAll', 'module.export', 'module.page', 'module.score', 'module.issues',
            'module.keyword', 'module.analyzed', 'module.stale', 'module.edit', 'module.empty', 'module.hidden', 'module.noindex', 'module.truncated',
            'module.more', 'module.thresholds', 'module.continue', 'module.done', 'module.words', 'module.flesch', 'module.records', 'module.recordsIntro',
            'module.recordsEmpty', 'module.view', 'module.editRecord', 'module.newtab'];
        $out = [];
        foreach ($keys as $k) {
            $out[str_replace('module.', '', $k)] = $m->label($k);
        }

        return $out;
    }

    /** @return list<array{name: string, value: string}> query parameters of the module URL (hidden fields of GET forms) */
    private static function queryParams(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $q);
        $out = [];
        foreach ($q as $k => $v) {
            if (\is_scalar($v)) {
                $out[] = ['name' => (string) $k, 'value' => (string) $v];
            }
        }

        return $out;
    }

    private static function icon(string $status): string
    {
        return ['good' => '✓', 'ok' => '!', 'bad' => '✕', 'info' => 'i', 'none' => '–', 'skip' => '–'][$status] ?? '';
    }

    /** @param array<string, mixed> $params */
    private function url(string $base, array $params): string
    {
        return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($params);
    }

    private function formProtection(ServerRequestInterface $request): AbstractFormProtection
    {
        if (method_exists(FormProtectionFactory::class, 'createFromRequest')) {
            return GeneralUtility::getContainer()->get(FormProtectionFactory::class)->createFromRequest($request);
        }

        return FormProtectionFactory::get();
    }
    // mig-word169:start – list editing of meta data + CSV import (Pro, Feature::listEditingEnabled)
    private const IMPORT_SESSION = 'mignuti_seo_import';
    private const IMPORT_LAST = 'mignuti_seo_import_last';

    /** @return array<string, string> CSV column key → page field of the meta columns at the end of the export */
    private static function metaColumns(): array
    {
        $out = [];
        foreach (\Mignuti\Seo\Backend\MetaCsv::COLUMNS as $col => $field) {
            if ($col !== 'focus_keyword' && \in_array($field, \Mignuti\Seo\Backend\MetaEditor::availableFields(), true)) {
                $out[$col] = $field;
            }
        }

        return $out;
    }

    /**
     * Meta values of a page row for the list editor (in a workspace: of the workspace version) and the fields the
     * user may change.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function metaRow(array $p): array
    {
        $row = $p;
        $ws = \Mignuti\Seo\Backend\MetaEditor::workspaceId();
        if ($ws > 0) {
            BackendUtility::workspaceOL('pages', $row, $ws);
            $row = \is_array($row) ? $row : $p;
        }
        $values = \Mignuti\Seo\Backend\MetaEditor::values($row);
        $editable = \Mignuti\Seo\Feature::listEditingEnabled() ? \Mignuti\Seo\Backend\MetaEditor::editableFields($p) : [];

        return [
            'metaValues' => $values,
            'canEdit' => $editable !== [],
            'metaJson' => (string) json_encode(['values' => $values, 'editable' => $editable, 'title' => (string) $row['title'], 'language' => (int) $p['sys_language_uid']], \JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * @param list<array{id: string, title: string, selected: bool}> $languages
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function listEditVars(ServerRequestInterface $request, AbstractFormProtection $protection, ?Site $site, array $languages, Messages $m, int $id, array $params): array
    {
        if (!\Mignuti\Seo\Feature::listEditingEnabled() || $id <= 0) {
            return ['listEdit' => false];
        }
        $settings = Settings::forSite($site);
        $affixes = [];
        foreach ($languages !== [] ? $languages : [['id' => '0']] as $l) {
            $affixes[$l['id']] = \Mignuti\Seo\Backend\MetaEditor::affixes($site, (int) $l['id']);
        }
        $fieldLabels = [];
        foreach (\Mignuti\Seo\Backend\MetaEditor::availableFields() as $f) {
            $fieldLabels[$f] = $m->label('field.' . $f);
        }
        $jsLabels = [];
        foreach (['edit.open', 'edit.close', 'edit.save', 'edit.cancel', 'edit.saving', 'edit.readonly', 'edit.readonlyL10n', 'edit.region', 'edit.fallbackTitle',
            'edit.noindexHint', 'edit.error.network', 'ui.titleMeter', 'ui.descriptionMeter', 'edit.chars', 'edit.over', 'edit.under', 'edit.more', 'icon.good', 'icon.ok', 'icon.bad'] as $k) {
            $jsLabels[$k] = $m->label($k);
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        $session = $user instanceof BackendUserAuthentication ? $user->getSessionData(self::IMPORT_SESSION) : null;
        $last = $user instanceof BackendUserAuthentication ? $user->getSessionData(self::IMPORT_LAST) : null;
        $importView = (string) ($params['import'] ?? '');
        $plan = null;
        if ($importView === 'preview' && \is_array($session) && (int) ($session['id'] ?? 0) === $id) {
            $plan = $this->planView($session['plan'], $session['titles'] ?? [], $m);
        }
        $done = null;
        if ($importView === 'done' && \is_array($last) && (int) ($last['id'] ?? 0) === $id) {
            $done = [
                'pages' => \count($last['applied'] ?? []),
                'fields' => array_sum(array_map('count', $last['applied'] ?? [])),
                'problems' => $last['problems'] ?? [],
                'undone' => !empty($last['undone']),
                'canUndo' => empty($last['undone']) && ($last['applied'] ?? []) !== [],
            ];
        }

        return [
            'listEdit' => true,
            'leUrl' => (string) GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute('ajax_mignuti_seo_meta'),
            'leToken' => $protection->generateToken('mignuti_seo', 'list_edit'),
            'leConfig' => (string) json_encode([
                'fields' => $fieldLabels,
                'max' => array_map(static fn (string $f): int => \Mignuti\Seo\Backend\MetaEditor::maxLength($f), array_combine(array_keys($fieldLabels), array_keys($fieldLabels))),
                'labels' => $jsLabels,
                'widths' => \Mignuti\Seo\Analysis\PixelWidth::table(),
                'settings' => [
                    'titleMinChars' => $settings->int('titleMinChars'), 'titleMaxChars' => $settings->int('titleMaxChars'), 'titleMaxPixels' => $settings->int('titleMaxPixels'),
                    'descriptionMinChars' => $settings->int('descriptionMinChars'), 'descriptionMaxChars' => $settings->int('descriptionMaxChars'), 'descriptionMaxPixels' => $settings->int('descriptionMaxPixels'),
                ],
                'affixes' => $affixes,
            ], \JSON_UNESCAPED_UNICODE),
            'tokenImport' => $protection->generateToken('mignuti_seo', 'import'),
            'importMaxMb' => (string) (\Mignuti\Seo\Backend\MetaCsv::MAX_BYTES / 1024 / 1024),
            'importPlan' => $plan,
            'importDone' => $done,
            'importOpen' => $plan !== null || $done !== null,
            'workspace' => \Mignuti\Seo\Backend\MetaEditor::workspaceId() > 0,
            'le' => $this->listEditLabels($m),
        ];
    }

    /** @return array<string, string> */
    private function listEditLabels(Messages $m): array
    {
        $out = [];
        foreach (['edit.column', 'edit.open', 'edit.workspace', 'import.title', 'import.intro', 'import.file', 'import.preview', 'import.apply', 'import.cancel',
            'import.summary', 'import.none', 'import.problems', 'import.line', 'import.field', 'import.old', 'import.new', 'import.page', 'import.done',
            'import.backup', 'import.undo', 'import.undone', 'import.empty', 'import.skipped', 'import.hint'] as $k) {
            $out[str_replace('.', '_', $k)] = $m->label($k);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<int, array{title: string, language: string}> $titles
     * @return array<string, mixed>
     */
    private function planView(array $plan, array $titles, Messages $m): array
    {
        $rows = [];
        foreach ($plan['changes'] ?? [] as $uid => $fields) {
            $list = [];
            foreach ($fields as $field => $ch) {
                $list[] = ['label' => $m->label('field.' . $field), 'old' => $field === 'no_index' ? $m->label('import.bool.' . $ch['old']) : $ch['old'], 'new' => $field === 'no_index' ? $m->label('import.bool.' . $ch['new']) : $ch['new']];
            }
            $rows[] = ['uid' => (int) $uid, 'title' => $titles[$uid]['title'] ?? '', 'language' => $titles[$uid]['language'] ?? '', 'fields' => $list, 'count' => \count($list)];
        }

        return [
            'rows' => $rows,
            'pages' => \count($rows),
            'fields' => array_sum(array_map(static fn (array $r): int => $r['count'], $rows)),
            'unchanged' => (int) ($plan['unchanged'] ?? 0),
            'skipped' => (int) ($plan['skipped'] ?? 0),
            'total' => (int) ($plan['rows'] ?? 0),
            'problems' => $plan['problems'] ?? [],
            'columns' => implode(', ', array_map(static fn (string $f): string => $m->label('field.' . $f), $plan['fields'] ?? [])),
        ];
    }

    /**
     * import (upload → plan in the session → preview), importApply, importUndo, importBackup (CSV of the values
     * before the last import), importCancel.
     *
     * @param list<array<string, mixed>> $pages
     */
    private function importAction(ServerRequestInterface $request, string $action, int $id, array $pages, ?Site $site, Messages $m, string $moduleUrl): ResponseInterface
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication || !\Mignuti\Seo\Feature::listEditingEnabled()) {
            return new HtmlResponse('Forbidden', 403);
        }
        $byUid = [];
        foreach ($pages as $p) {
            $byUid[(int) $p['uid']] = $p;
        }
        $back = fn (array $extra): ResponseInterface => new RedirectResponse($this->url($moduleUrl, ['id' => $id] + $extra) . '#mseo-import', 303);
        $languageTitles = [];
        if ($site !== null) {
            foreach ($site->getLanguages() as $l) {
                $languageTitles[$l->getLanguageId()] = $l->getTitle();
            }
        }

        if ($action === 'import') {
            $file = $request->getUploadedFiles()['csv'] ?? null;
            if (!$file instanceof \Psr\Http\Message\UploadedFileInterface || $file->getError() !== \UPLOAD_ERR_OK) {
                $error = $file instanceof \Psr\Http\Message\UploadedFileInterface && \in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) ? 'import.error.size' : 'import.error.upload';
                $user->setAndSaveSessionData(self::IMPORT_SESSION, ['id' => $id, 'plan' => ['problems' => [['line' => 0, 'uid' => '', 'text' => $m->label($error, $this->mb())]]], 'titles' => []]);

                return $back(['import' => 'preview']);
            }
            if ((int) $file->getSize() > \Mignuti\Seo\Backend\MetaCsv::MAX_BYTES) {
                $plan = ['error' => 'import.error.size', 'errorArgs' => [$this->mb()]];
            } else {
                $plan = \Mignuti\Seo\Backend\MetaCsv::plan((string) $file->getStream()->getContents(), $byUid, $languageTitles, $m);
            }
            if (isset($plan['error'])) {
                $plan = ['problems' => [['line' => 0, 'uid' => '', 'text' => $m->label($plan['error'], ...($plan['errorArgs'] ?? []))]]];
            }
            $titles = [];
            foreach (array_keys($plan['changes'] ?? []) as $uid) {
                $titles[$uid] = ['title' => (string) ($byUid[$uid]['title'] ?? ''), 'language' => $languageTitles[(int) ($byUid[$uid]['sys_language_uid'] ?? 0)] ?? ''];
            }
            $user->setAndSaveSessionData(self::IMPORT_SESSION, ['id' => $id, 'plan' => $plan, 'titles' => $titles, 'created' => time()]);

            return $back(['import' => 'preview']);
        }
        if ($action === 'importCancel') {
            $user->setAndSaveSessionData(self::IMPORT_SESSION, null);

            return $back([]);
        }
        if ($action === 'importApply') {
            $session = $user->getSessionData(self::IMPORT_SESSION);
            if (!\is_array($session) || (int) ($session['id'] ?? 0) !== $id || ($session['plan']['changes'] ?? []) === []) {
                return $back([]);
            }
            [$applied, $problems] = $this->applyChanges($session['plan']['changes'], $byUid, $m);
            $user->setAndSaveSessionData(self::IMPORT_SESSION, null);
            $user->setAndSaveSessionData(self::IMPORT_LAST, ['id' => $id, 'applied' => $applied, 'problems' => $problems, 'time' => time(), 'titles' => $session['titles'] ?? []]);

            return $back(['import' => 'done']);
        }
        $last = $user->getSessionData(self::IMPORT_LAST);
        if (!\is_array($last) || (int) ($last['id'] ?? 0) !== $id) {
            return $back([]);
        }
        if ($action === 'importUndo' && empty($last['undone'])) {
            $reverse = [];
            foreach ($last['applied'] ?? [] as $uid => $fields) {
                foreach ($fields as $field => $ch) {
                    $reverse[$uid][$field] = ['old' => $ch['new'], 'new' => $ch['old']];
                }
            }
            [, $problems] = $this->applyChanges($reverse, $byUid, $m);
            $last['undone'] = true;
            $last['problems'] = $problems;
            $user->setAndSaveSessionData(self::IMPORT_LAST, $last);

            return $back(['import' => 'done']);
        }
        if ($action === 'importBackup') {
            return $this->backupCsv($last, $languageTitles, $byUid, $m);
        }

        return $back([]);
    }

    private function mb(): string
    {
        return (string) (\Mignuti\Seo\Backend\MetaCsv::MAX_BYTES / 1024 / 1024);
    }

    /**
     * Writes a plan: only pages of the current list, only permitted fields, only where the value is still the one the
     * preview showed (no overwriting of changes made in between). DataHandler in chunks.
     *
     * @param array<int, array<string, array{old: string, new: string}>> $changes
     * @param array<int, array<string, mixed>> $byUid
     * @return array{0: array<int, array<string, array{old: string, new: string}>>, 1: list<array{line: int, uid: string, text: string}>}
     */
    private function applyChanges(array $changes, array $byUid, Messages $m): array
    {
        $applied = [];
        $problems = [];
        $datamap = [];
        foreach ($changes as $uid => $fields) {
            $uid = (int) $uid;
            if (!isset($byUid[$uid])) {
                $problems[] = ['line' => 0, 'uid' => (string) $uid, 'text' => $m->label('import.problem.scope')];
                continue;
            }
            $editable = \Mignuti\Seo\Backend\MetaEditor::editableFields($byUid[$uid]);
            $current = \Mignuti\Seo\Backend\MetaEditor::current($uid) ?? [];
            foreach ($fields as $field => $ch) {
                if (!\in_array($field, $editable, true)) {
                    $problems[] = ['line' => 0, 'uid' => (string) $uid, 'text' => $m->label('import.problem.readonly', $m->label('field.' . $field))];
                    continue;
                }
                $now = \Mignuti\Seo\Backend\MetaEditor::normalize($field, $current[$field] ?? '') ?? '';
                $was = \Mignuti\Seo\Backend\MetaEditor::normalize($field, $ch['old']) ?? '';
                if ($now !== $was) {
                    $problems[] = ['line' => 0, 'uid' => (string) $uid, 'text' => $m->label('import.problem.changed', $m->label('field.' . $field))];
                    continue;
                }
                $datamap[$uid][$field] = $ch['new'];
                $applied[$uid][$field] = $ch;
            }
        }
        foreach (array_chunk($datamap, 100, true) as $chunk) {
            foreach (\Mignuti\Seo\Backend\MetaEditor::save($chunk) as $error) {
                $problems[] = ['line' => 0, 'uid' => '', 'text' => $error];
            }
        }

        return [$applied, $problems];
    }

    /**
     * CSV with the values before the last import, same columns as the export – importing it again restores them.
     *
     * @param array<string, mixed> $last
     * @param array<int, string> $languageTitles
     * @param array<int, array<string, mixed>> $byUid
     */
    private function backupCsv(array $last, array $languageTitles, array $byUid, Messages $m): ResponseInterface
    {
        $fields = [];
        foreach ($last['applied'] ?? [] as $changes) {
            foreach (array_keys($changes) as $f) {
                $fields[$f] = true;
            }
        }
        $cols = array_values(array_filter(array_keys(\Mignuti\Seo\Backend\MetaCsv::COLUMNS), static fn (string $c): bool => isset($fields[\Mignuti\Seo\Backend\MetaCsv::COLUMNS[$c]])));
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_map(static fn (string $h): string => $m->label('csv.' . $h), array_merge(['uid', 'language', 'title'], $cols)), ';', '"', '\\');
        foreach ($last['applied'] ?? [] as $uid => $changes) {
            $p = $byUid[(int) $uid] ?? [];
            $line = [(string) $uid, $languageTitles[(int) ($p['sys_language_uid'] ?? 0)] ?? '', (string) ($p['title'] ?? '')];
            foreach ($cols as $c) {
                $f = \Mignuti\Seo\Backend\MetaCsv::COLUMNS[$c];
                // Unchanged fields of this page: current value, so the backup row restores exactly the old state.
                $line[] = isset($changes[$f]) ? (string) $changes[$f]['old'] : (string) (\Mignuti\Seo\Backend\MetaEditor::current((int) $uid)[$f] ?? '');
            }
            fputcsv($fh, array_map(static fn (string $v): string => \Mignuti\Seo\Backend\MetaCsv::escape($v), $line), ';', '"', '\\');
        }
        rewind($fh);
        $body = new Stream('php://temp', 'w+');
        $body->write((string) stream_get_contents($fh));
        fclose($fh);

        return (new Response())->withBody($body)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="seo-meta-sicherung-' . date('Y-m-d-His', (int) ($last['time'] ?? time())) . '.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }
    // mig-word169:end
}
