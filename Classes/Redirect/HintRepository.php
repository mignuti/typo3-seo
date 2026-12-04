<?php

declare(strict_types=1);

namespace Mignuti\Seo\Redirect;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Open redirect suggestions („this address leads nowhere since …“). One row per address; a row disappears when a
 * redirect is created, the editor dismisses it, or the page is reachable again. record_table/record_uid are prepared
 * for detail pages of records (WORD-165): table 'pages' for pages.
 */
final class HintRepository
{
    public const TABLE = 'tx_mignutiseo_redirect_hint';
    public const REASONS = ['deleted', 'hidden', 'moved'];

    /**
     * @param array{site: string, page: int, record?: int, language: int, title: string, host: string, path: string} $address
     * @return bool true when a new suggestion was stored
     */
    public function add(array $address, string $reason, int $links, string $target, string $recordTable = 'pages', int $recordUid = 0): bool
    {
        $conn = $this->connection();
        $exists = $conn->count('uid', self::TABLE, ['source_host' => $address['host'], 'source_path' => $address['path']]);
        if ($exists > 0) {
            return false;
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        $conn->insert(self::TABLE, [
            'crdate' => time(),
            'cruser' => \is_object($user) && \is_array($user->user ?? null) ? (int) $user->user['uid'] : 0,
            'site' => mb_substr($address['site'], 0, 64),
            'page' => $address['page'],
            'sys_language_uid' => $address['language'],
            'record_table' => $recordTable,
            'record_uid' => $recordUid ?: (int) ($address['record'] ?? $address['page']),
            'title' => mb_substr($address['title'], 0, 255),
            'source_host' => mb_substr($address['host'], 0, 255),
            'source_path' => mb_substr($address['path'], 0, 2000),
            'reason' => \in_array($reason, self::REASONS, true) ? $reason : 'deleted',
            'links' => max(0, $links),
            'target' => mb_substr($target, 0, 2000),
        ]);

        return true;
    }

    /** @return list<array<string, mixed>> newest first; $sites = [] for all sites */
    public function forSites(array $sites): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->select('*')->from(self::TABLE)->orderBy('crdate', 'DESC')->addOrderBy('uid', 'DESC')->setMaxResults(500);
        if ($sites !== []) {
            $qb->where($qb->expr()->in('site', $qb->createNamedParameter(array_values($sites), Connection::PARAM_STR_ARRAY)));
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /** @return list<array<string, mixed>> */
    public function forPage(int $page): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->eq('page', $qb->createNamedParameter($page, Connection::PARAM_INT)))
            ->andWhere($qb->expr()->eq('record_table', $qb->createNamedParameter('pages')))
            ->orderBy('sys_language_uid');

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string, mixed>|null */
    public function get(int $uid): ?array
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();

        return \is_array($row) ? $row : null;
    }

    public function remove(int $uid): void
    {
        $this->connection()->delete(self::TABLE, ['uid' => $uid]);
    }

    /**
     * Drops suggestions that are settled: a redirect catches the address now, or the page is reachable again
     * (restored from the recycler, shown again).
     *
     * @param list<array<string, mixed>> $hints
     * @return list<array<string, mixed>> the remaining ones
     */
    public function prune(array $hints, RedirectAssistant $assistant): array
    {
        $out = [];
        foreach ($hints as $h) {
            $settled = $assistant->redirectExists((string) $h['source_host'], (string) $h['source_path']);
            if (!$settled && (string) $h['record_table'] === 'pages' && (string) $h['reason'] !== 'moved') {
                foreach ($assistant->addresses((int) $h['page'], (int) $h['sys_language_uid']) as $a) {
                    $settled = $settled || ($a['host'] === (string) $h['source_host'] && $a['path'] === (string) $h['source_path']);
                }
            }
            if ($settled) {
                $this->remove((int) $h['uid']);
                continue;
            }
            $out[] = $h;
        }

        return $out;
    }

    private function connection(): Connection
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE);
    }
}
