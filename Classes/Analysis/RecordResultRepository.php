<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Stored traffic light per detail page of a record (one row per URL, key = RecordPages entry id).
 */
final class RecordResultRepository
{
    private const TABLE = 'tx_mignutiseo_record';

    /**
     * @param array<string, mixed> $entry RecordPages entry
     * @param array<string, mixed> $result Analyzer result (empty for a fetch error)
     */
    public function save(string $site, array $entry, array $result, string $source, string $state, string $title, string $seoTitle, string $description, string $fetchError = ''): void
    {
        $row = [
            'record_key' => (string) $entry['id'],
            'site' => $site,
            'record_source' => (string) $entry['source'],
            'record_table' => (string) $entry['table'],
            'record_uid' => (int) $entry['uid'],
            'detail_page' => (int) $entry['detailPage'],
            'sys_language_uid' => (int) $entry['language'],
            'url' => mb_substr((string) $entry['url'], 0, 2048),
            'title' => mb_substr($title, 0, 255),
            'seo_title' => mb_substr($seoTitle, 0, 255),
            'description' => $description,
            'score' => (int) ($result['score'] ?? 0),
            'status' => (string) ($result['status'] ?? 'error'),
            'problems' => (int) ($result['stats']['problems'] ?? 0),
            'improvements' => (int) ($result['stats']['improvements'] ?? 0),
            'source' => $source,
            'state' => $state,
            'fetch_error' => mb_substr($fetchError, 0, 32),
            'checks' => (string) json_encode(['checks' => $result['checks'] ?? [], 'stats' => $result['stats'] ?? []], \JSON_UNESCAPED_UNICODE),
            'analyzed' => time(),
        ];
        $conn = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        if ($conn->count('uid', self::TABLE, ['record_key' => $row['record_key']]) > 0) {
            $conn->update(self::TABLE, $row, ['record_key' => $row['record_key']]);
        } else {
            $conn->insert(self::TABLE, $row);
        }
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>> entry id → row
     */
    public function forIds(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
            $rows = $qb->select('*')->from(self::TABLE)
                ->where($qb->expr()->in('record_key', $qb->createNamedParameter($chunk, Connection::PARAM_STR_ARRAY)))
                ->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $out[(string) $row['record_key']] = self::decode($row);
            }
        }

        return $out;
    }

    /**
     * Other detail pages of the site and language with the same rendered title / description.
     *
     * @return list<string>
     */
    public function duplicates(string $site, int $languageId, string $field, string $value, string $exceptId, string $exceptUrl = ''): array
    {
        if ($value === '' || !\in_array($field, ['seo_title', 'description'], true)) {
            return [];
        }
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
        $qb->select('title', 'url')->from(self::TABLE)->where(
            $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($languageId, Connection::PARAM_INT)),
            $qb->expr()->neq('record_key', $qb->createNamedParameter($exceptId)),
            $qb->expr()->neq('url', $qb->createNamedParameter($exceptUrl)),
            $qb->expr()->eq($field, $qb->createNamedParameter($value))
        )->setMaxResults(25);

        return array_map(static fn (array $r): string => ($r['title'] !== '' ? $r['title'] : $r['url']) . ' [' . parse_url((string) $r['url'], \PHP_URL_PATH) . ']', $qb->executeQuery()->fetchAllAssociative());
    }

    /** Rows of entries that no longer exist (record deleted, URL gone from the sitemap). */
    public function prune(string $site, string $source, array $keepIds): int
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
        $qb->delete(self::TABLE)->where(
            $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            $qb->expr()->eq('record_source', $qb->createNamedParameter($source))
        );
        if ($keepIds !== []) {
            $qb->andWhere($qb->expr()->notIn('record_key', $qb->createNamedParameter(array_values($keepIds), Connection::PARAM_STR_ARRAY)));
        }

        return (int) $qb->executeStatement();
    }

    /** Rows of sources that are no longer configured. @param list<string> $sourceKeys */
    public function pruneSources(string $site, array $sourceKeys): int
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
        $qb->delete(self::TABLE)->where($qb->expr()->eq('site', $qb->createNamedParameter($site)));
        if ($sourceKeys !== []) {
            $qb->andWhere($qb->expr()->notIn('record_source', $qb->createNamedParameter(array_values($sourceKeys), Connection::PARAM_STR_ARRAY)));
        }

        return (int) $qb->executeStatement();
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
