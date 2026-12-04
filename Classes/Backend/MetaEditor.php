<?php

declare(strict_types=1);

namespace Mignuti\Seo\Backend;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Meta data of pages edited in the list of the SEO module and by CSV import (WORD-169, Pro): SEO title, description,
 * focus keyword, noindex and – with EXT:seo – Open Graph title / description. Writes only through the DataHandler
 * (permissions, edit lock, history, workspaces, cache flush); checks before that what the user may change, so the
 * list can show read-only fields instead of failing on save.
 */
final class MetaEditor
{
    /** Field → type. Only these fields can be changed here; everything else stays in the page properties. */
    public const FIELDS = [
        'seo_title' => 'text',
        'description' => 'textarea',
        'tx_mignutiseo_keyword' => 'text',
        'no_index' => 'bool',
        'og_title' => 'text',
        'og_description' => 'textarea',
    ];
    /** Upper limit of fields without "max" in the TCA (description, og_description). */
    private const TEXTAREA_MAX = 1000;

    /** @return list<string> fields that exist in this installation (EXT:seo may be missing og_*) */
    public static function availableFields(): array
    {
        return array_values(array_filter(array_keys(self::FIELDS), static fn (string $f): bool => isset($GLOBALS['TCA']['pages']['columns'][$f])));
    }

    public static function maxLength(string $field): int
    {
        $max = (int) ($GLOBALS['TCA']['pages']['columns'][$field]['config']['max'] ?? 0);

        return $max > 0 ? $max : (self::FIELDS[$field] === 'bool' ? 1 : self::TEXTAREA_MAX);
    }

    /**
     * Fields of this page record the current user may change; empty when the page itself is not editable.
     * Translations: fields with l10n_mode "exclude" come from the default language and stay read-only.
     *
     * @param array<string, mixed> $page row with uid, pid, sys_language_uid, l10n_parent (+ editlock)
     * @return list<string>
     */
    public static function editableFields(array $page): array
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication || !$user->check('tables_modify', 'pages')) {
            return [];
        }
        $lang = (int) ($page['sys_language_uid'] ?? 0);
        $default = $lang > 0 ? (int) ($page['l10n_parent'] ?? 0) : (int) ($page['uid'] ?? 0);
        if ($default <= 0 || !$user->checkLanguageAccess($lang)) {
            return [];
        }
        if (!$user->isAdmin()) {
            if (BackendUtility::readPageAccess($default, $user->getPagePermsClause(Permission::PAGE_EDIT)) === false) {
                return [];
            }
            if ((int) ($page['editlock'] ?? 0) === 1) {
                return [];
            }
        }
        $out = [];
        foreach (self::availableFields() as $f) {
            $tca = $GLOBALS['TCA']['pages']['columns'][$f];
            if ($lang > 0 && ($tca['l10n_mode'] ?? '') === 'exclude') {
                continue;
            }
            if (($tca['exclude'] ?? false) && !$user->isAdmin() && !$user->check('non_exclude_fields', 'pages:' . $f)) {
                continue;
            }
            $out[] = $f;
        }

        return $out;
    }

    /**
     * Normalises one submitted value; null = invalid (reason in $error: too_long).
     */
    public static function normalize(string $field, mixed $value, ?string &$error = null): ?string
    {
        $error = null;
        if (self::FIELDS[$field] === 'bool') {
            $v = mb_strtolower(trim((string) (\is_scalar($value) ? $value : '')));

            return \in_array($v, ['1', 'x', 'ja', 'yes', 'true', 'j', 'y', 'on', 'noindex'], true) ? '1' : '0';
        }
        $v = \is_scalar($value) ? (string) $value : '';
        // Line breaks only in the textareas; control characters never.
        $v = self::FIELDS[$field] === 'textarea' ? str_replace("\r\n", "\n", $v) : preg_replace('/\s+/u', ' ', $v);
        $v = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v));
        if (mb_strlen($v) > self::maxLength($field)) {
            $error = 'too_long';

            return null;
        }

        return $v;
    }

    /**
     * Writes field values of several pages through the DataHandler.
     *
     * @param array<int, array<string, string>> $changes uid → field → value (already normalised and permitted)
     * @return list<string> error messages of the DataHandler (empty = all saved)
     */
    public static function save(array $changes): array
    {
        if ($changes === []) {
            return [];
        }
        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start(['pages' => $changes], []);
        $dh->process_datamap();

        return array_values(array_map('strval', $dh->errorLog));
    }

    /**
     * Current values of the meta fields (in a workspace: of the workspace version).
     *
     * @return array<string, string>|null
     */
    public static function current(int $uid): ?array
    {
        $row = BackendUtility::getRecord('pages', $uid);
        if (!\is_array($row)) {
            return null;
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        if ($user instanceof BackendUserAuthentication && (int) $user->workspace > 0) {
            BackendUtility::workspaceOL('pages', $row, (int) $user->workspace);
            if (!\is_array($row)) {
                return null;
            }
        }

        return self::values($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    public static function values(array $row): array
    {
        $out = [];
        foreach (self::availableFields() as $f) {
            $out[$f] = self::FIELDS[$f] === 'bool' ? ((int) ($row[$f] ?? 0) === 1 ? '1' : '0') : (string) ($row[$f] ?? '');
        }

        return $out;
    }

    public static function workspaceId(): int
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? (int) $user->workspace : 0;
    }

    /**
     * Prefix / suffix of the rendered <title> in this site language as the last check found it (" - Site name"),
     * so the width meter of the list counts like the page properties.
     *
     * @return array{0: string, 1: string}
     */
    public static function affixes(?Site $site, int $languageId): array
    {
        if ($site === null) {
            return ['', ''];
        }
        try {
            $known = GeneralUtility::makeInstance(CacheManager::class)->getCache('mignuti_seo')->get('affix_' . sha1($site->getIdentifier() . '|' . $languageId));
            if (\is_array($known)) {
                return [(string) $known[0], (string) $known[1]];
            }
        } catch (\Throwable) {
        }

        return ['', ''];
    }
}
