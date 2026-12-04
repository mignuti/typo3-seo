<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use TYPO3\CMS\Core\Database\Query\QueryBuilder;

/**
 * Queries without the default restrictions (hidden pages and content count for the check) must still skip workspace
 * versions: otherwise a page with a draft version „duplicates“ its own title and draft content counts twice.
 */
final class LiveRecords
{
    public static function add(QueryBuilder $qb, string $table, string $alias = ''): void
    {
        if (!($GLOBALS['TCA'][$table]['ctrl']['versioningWS'] ?? false)) {
            return;
        }
        $qb->andWhere($qb->expr()->eq(($alias !== '' ? $alias . '.' : '') . 't3ver_wsid', 0));
    }
}
