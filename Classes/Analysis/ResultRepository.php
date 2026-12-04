<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Stored traffic light per page record (default language or translation): one row per page uid.
 */
final class ResultRepository
{
    private const TABLE = 'tx_mignutiseo_result';

    /** @param array<string, mixed> $result */
    public function save(int $uid, int $defaultUid, int $languageId, array $result, string $source, string $state): void
    {
        $row = [
            'page' => $uid,
            'page_default' => $defaultUid,
            'sys_language_uid' => $languageId,
            'score' => (int) ($result['score'] ?? 0),
            'status' => (string) ($result['status'] ?? ''),
            'problems' => (int) ($result['stats']['problems'] ?? 0),
            'improvements' => (int) ($result['stats']['improvements'] ?? 0),
            'source' => $source,
            'state' => $state,
            'checks' => (string) json_encode(['checks' => $result['checks'] ?? [], 'stats' => $result['stats'] ?? []], \JSON_UNESCAPED_UNICODE),
            'analyzed' => time(),
        ];
        $conn = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $exists = $conn->count('uid', self::TABLE, ['page' => $uid]);
        if ($exists > 0) {
            $conn->update(self::TABLE, $row, ['page' => $uid]);
        } else {
            $conn->insert(self::TABLE, $row);
        }
    }

    /** @return array<string, mixed>|null */
    public function get(int $uid): ?array
    {
        $row = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->select(['*'], self::TABLE, ['page' => $uid])->fetchAssociative();

        return \is_array($row) ? self::decode($row) : null;
    }

    /**
     * @param list<int> $uids
     * @return array<int, array<string, mixed>> page uid → row
     */
    public function forPages(array $uids): array
    {
        $out = [];
        foreach (array_chunk($uids, 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
            $rows = $qb->select('*')->from(self::TABLE)
                ->where($qb->expr()->in('page', $qb->createNamedParameter($chunk, Connection::PARAM_INT_ARRAY)))
                ->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $out[(int) $row['page']] = self::decode($row);
            }
        }

        return $out;
    }

    public function delete(int $uid): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE)->delete(self::TABLE, ['page' => $uid]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $data = json_decode((string) ($row['checks'] ?? ''), true);
        $row['checks'] = \is_array($data['checks'] ?? null) ? $data['checks'] : [];
        $row['stats'] = \is_array($data['stats'] ?? null) ? $data['stats'] : [];

        return $row;
    }
}
