<?php

declare(strict_types=1);

namespace Mignuti\Seo\Command;

use Mignuti\Seo\Analysis\LiveRecords;
use Mignuti\Seo\Analysis\Messages;
use Mignuti\Seo\Analysis\PageAnalysis;
use Mignuti\Seo\Analysis\RecordAnalysis;
use Mignuti\Seo\Analysis\RecordPages;
use Mignuti\Seo\Analysis\RecordResultRepository;
use Mignuti\Seo\Analysis\ResultRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * mignuti-seo:analyze [site] [--page=<uid>] [--all] [--details] [--no-records]: checks the pages of one or all sites
 * (only changed or never checked pages unless --all) and the detail pages of records (site setting mignutiRecordPages)
 * and stores the traffic lights. Schedulable (e.g. nightly).
 */
final class AnalyzeCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('site', InputArgument::OPTIONAL, 'Site identifier (default: all sites)')
            ->addOption('page', 'p', InputOption::VALUE_REQUIRED, 'Only this page record uid')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Check all pages, not only changed / never checked ones')
            ->addOption('details', 'd', InputOption::VALUE_NONE, 'Print the open points of every page')
            ->addOption('no-records', null, InputOption::VALUE_NONE, 'Do not check detail pages of records (mignutiRecordPages)')
            ->addOption('language', 'l', InputOption::VALUE_REQUIRED, 'Language of the output (de, default)', 'de');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $analysis = GeneralUtility::makeInstance(PageAnalysis::class);
        $repo = GeneralUtility::makeInstance(ResultRepository::class);
        $m = new Messages((string) $input->getOption('language'));
        $uids = [];
        $sites = [];
        if ($input->getOption('page')) {
            $uids = [(int) $input->getOption('page')];
        } else {
            $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
            $sites = $input->getArgument('site') ? [$siteFinder->getSiteByIdentifier((string) $input->getArgument('site'))] : $siteFinder->getAllSites();
            foreach ($sites as $site) {
                $uids = array_merge($uids, $this->tree($site->getRootPageId()));
            }
        }
        $counts = ['good' => 0, 'ok' => 0, 'bad' => 0, 'skip' => 0, 'unchanged' => 0, 'error' => 0];
        $rows = [];
        foreach (array_unique($uids) as $uid) {
            if (!$input->getOption('all') && !$input->getOption('page') && !$analysis->isStale($uid, $repo->get($uid))) {
                $counts['unchanged']++;
                continue;
            }
            $run = $analysis->run($uid, [], true, false);
            if (isset($run['error'])) {
                $counts['error']++;
                continue;
            }
            if ($run['skip']) {
                $counts['skip']++;
                continue;
            }
            $r = $run['result'];
            $counts[$r['status']]++;
            $rows[] = [$uid, $run['language'], $m->status($r['status']), $r['score'], $r['stats']['problems'], $r['stats']['improvements'], $run['source'], $run['url']];
            if ($input->getOption('details')) {
                foreach ($m->checks($r['checks']) as $c) {
                    if ($c['status'] === 'bad' || $c['status'] === 'ok') {
                        $io->writeln(sprintf('  [%d] %s %s: %s', $uid, $c['status'] === 'bad' ? 'X' : '!', $c['title'], $c['text']));
                    }
                }
            }
        }
        if (!$input->getOption('no-records')) {
            $recordAnalysis = GeneralUtility::makeInstance(RecordAnalysis::class);
            $recordRepo = GeneralUtility::makeInstance(RecordResultRepository::class);
            foreach ($sites as $site) {
                $recordRepo->pruneSources($site->getIdentifier(), array_map(static fn (array $src): string => (string) $src['key'], RecordPages::sources($site)));
                $entries = GeneralUtility::makeInstance(RecordPages::class)->allEntries($site, null, false);
                $stored = $recordRepo->forIds(array_map(static fn (array $e): string => (string) $e['id'], $entries));
                $bySource = [];
                foreach ($entries as $e) {
                    $bySource[$e['source']][] = (string) $e['id'];
                }
                foreach ($bySource as $source => $ids) {
                    $recordRepo->prune($site->getIdentifier(), (string) $source, $ids);
                }
                foreach ($entries as $e) {
                    if (!$input->getOption('all') && !RecordAnalysis::isStale($stored[$e['id']] ?? null, $e)) {
                        $counts['unchanged']++;
                        continue;
                    }
                    $run = $recordAnalysis->run($site, $e, true, false);
                    if (isset($run['error'])) {
                        $counts['error']++;
                        $rows[] = [$e['source'], $e['language'], $m->status('error'), '', '', '', (string) $run['fetchError'], $e['url']];
                        continue;
                    }
                    $r = $run['result'];
                    $counts[$r['status']]++;
                    $rows[] = [$e['source'], $e['language'], $m->status($r['status']), $r['score'], $r['stats']['problems'], $r['stats']['improvements'], 'record', $e['url']];
                    if ($input->getOption('details')) {
                        foreach ($m->checks($r['checks']) as $c) {
                            if ($c['status'] === 'bad' || $c['status'] === 'ok') {
                                $io->writeln(sprintf('  [%s] %s %s: %s', $e['url'], $c['status'] === 'bad' ? 'X' : '!', $c['title'], $c['text']));
                            }
                        }
                    }
                }
            }
        }
        if ($rows !== []) {
            $io->table(['uid', 'lang', 'status', 'score', 'problems', 'improvements', 'source', 'url'], $rows);
        }
        $io->writeln(sprintf('good %d · ok %d · bad %d · skipped %d · unchanged %d · errors %d', $counts['good'], $counts['ok'], $counts['bad'], $counts['skip'], $counts['unchanged'], $counts['error']));

        return Command::SUCCESS;
    }

    /** @return list<int> page uids (default language and translations) below and including $root */
    private function tree(int $root): array
    {
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $out = [$root];
        $queue = [$root];
        while ($queue !== []) {
            $qb = $pool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid')->from('pages')->where(
                $qb->expr()->in('pid', $qb->createNamedParameter(\array_slice($queue, 0, 500), Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->eq('sys_language_uid', 0)
            );
            LiveRecords::add($qb, 'pages');
            $children = $qb->executeQuery()->fetchFirstColumn();
            $queue = array_merge(\array_slice($queue, 500), array_map('intval', $children));
            $out = array_merge($out, array_map('intval', $children));
        }
        $translations = [];
        foreach (array_chunk($out, 500) as $chunk) {
            $qb = $pool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid')->from('pages')->where(
                $qb->expr()->in('l10n_parent', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->gt('sys_language_uid', 0),
                $qb->expr()->eq('deleted', 0)
            );
            LiveRecords::add($qb, 'pages');
            $translations = array_merge($translations, array_map('intval', $qb->executeQuery()->fetchFirstColumn()));
        }

        return array_merge($out, $translations);
    }
}
