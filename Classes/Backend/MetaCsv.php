<?php

declare(strict_types=1);

namespace Mignuti\Seo\Backend;

use Mignuti\Seo\Analysis\Messages;

/**
 * CSV import of meta data (WORD-169, Pro): reads the CSV export of the SEO module (or any CSV with a page uid column
 * and some of the meta columns), compares it with the pages in the module list and produces a plan (old → new per
 * field) that the user confirms before anything is written. Header names: the export labels in English or German or
 * the raw keys (uid, language, seo_title, description, focus_keyword, no_index, og_title, og_description).
 */
final class MetaCsv
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS = 5000;
    /** CSV column key → page field. */
    public const COLUMNS = [
        'seo_title' => 'seo_title',
        'description' => 'description',
        'focus_keyword' => 'tx_mignutiseo_keyword',
        'no_index' => 'no_index',
        'og_title' => 'og_title',
        'og_description' => 'og_description',
    ];
    /** Export columns that identify a row (uid) or are only informative (the rest of the export is ignored). */
    private const KEYS = ['uid', 'language', 'title', 'slug'];

    /**
     * @param array<int, array<string, mixed>> $pages module list rows by uid (uid, sys_language_uid, l10n_parent, editlock, meta fields)
     * @param array<int, string> $languageTitles language id → title of the site
     * @return array{error?: string, errorArgs?: list<string>, changes?: array<int, array<string, array{old: string, new: string}>>, problems?: list<array{line: int, uid: string, text: string}>, rows?: int, unchanged?: int, skipped?: int, fields?: list<string>}
     */
    public static function plan(string $content, array $pages, array $languageTitles, Messages $m): array
    {
        if (\strlen($content) > self::MAX_BYTES) {
            return ['error' => 'import.error.size', 'errorArgs' => [(string) (self::MAX_BYTES / 1024 / 1024)]];
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = (string) mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        if (trim($content) === '') {
            return ['error' => 'import.error.empty'];
        }
        $delimiter = self::delimiter((string) strtok($content, "\n"));
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, $content);
        rewind($fh);
        $head = fgetcsv($fh, null, $delimiter, '"', '\\');
        $map = self::headerMap(\is_array($head) ? $head : []);
        if (!isset($map['uid'])) {
            fclose($fh);

            return ['error' => 'import.error.noUid'];
        }
        $available = MetaEditor::availableFields();
        $fieldCols = [];
        foreach (self::COLUMNS as $col => $field) {
            if (isset($map[$col]) && \in_array($field, $available, true)) {
                $fieldCols[$field] = $map[$col];
            }
        }
        if ($fieldCols === []) {
            fclose($fh);

            return ['error' => 'import.error.noFields'];
        }
        $langIds = [];
        foreach ($languageTitles as $id => $title) {
            $langIds[mb_strtolower(trim($title))] = (int) $id;
        }
        $changes = [];
        $problems = [];
        $seen = [];
        $rows = 0;
        $unchanged = 0;
        $skipped = 0;
        $line = 1;
        while (($cells = fgetcsv($fh, null, $delimiter, '"', '\\')) !== false) {
            $line++;
            if ($cells === [null] || $cells === []) {
                continue;
            }
            if (++$rows > self::MAX_ROWS) {
                fclose($fh);

                return ['error' => 'import.error.rows', 'errorArgs' => [(string) self::MAX_ROWS]];
            }
            $uidRaw = trim(self::unescape((string) ($cells[$map['uid']] ?? '')));
            if (str_contains($uidRaw, ':') || ($uidRaw !== '' && !ctype_digit($uidRaw) && !isset($pages[(int) $uidRaw]))) {
                // Detail pages of records (table:uid or source key) are maintained in the record.
                $skipped++;
                continue;
            }
            $uid = (int) $uidRaw;
            if ($uid <= 0) {
                $problems[] = ['line' => $line, 'uid' => $uidRaw, 'text' => $m->label('import.problem.uid')];
                continue;
            }
            if (isset($seen[$uid])) {
                $problems[] = ['line' => $line, 'uid' => (string) $uid, 'text' => $m->label('import.problem.duplicate', $seen[$uid])];
                continue;
            }
            $seen[$uid] = $line;
            $page = $pages[$uid] ?? null;
            if ($page === null) {
                $problems[] = ['line' => $line, 'uid' => (string) $uid, 'text' => $m->label('import.problem.scope')];
                continue;
            }
            if (isset($map['language'])) {
                $lang = mb_strtolower(trim(self::unescape((string) ($cells[$map['language']] ?? ''))));
                $pageLang = (int) $page['sys_language_uid'];
                if ($lang !== '' && !((ctype_digit($lang) && (int) $lang === $pageLang) || ($langIds[$lang] ?? null) === $pageLang)) {
                    $problems[] = ['line' => $line, 'uid' => (string) $uid, 'text' => $m->label('import.problem.language', $languageTitles[$pageLang] ?? (string) $pageLang)];
                    continue;
                }
            }
            $editable = MetaEditor::editableFields($page);
            $current = MetaEditor::values($page);
            $rowChanges = [];
            $rowProblem = false;
            foreach ($fieldCols as $field => $col) {
                $error = null;
                $new = MetaEditor::normalize($field, self::unescape((string) ($cells[$col] ?? '')), $error);
                if ($new === null) {
                    $problems[] = ['line' => $line, 'uid' => (string) $uid, 'text' => $m->label('import.problem.tooLong', $m->label('field.' . $field), (string) MetaEditor::maxLength($field))];
                    $rowProblem = true;
                    continue;
                }
                $old = (string) ($current[$field] ?? '');
                $compareOld = MetaEditor::FIELDS[$field] === 'textarea' ? str_replace("\r\n", "\n", $old) : $old;
                if ($new === trim($compareOld)) {
                    continue;
                }
                if (!\in_array($field, $editable, true)) {
                    $problems[] = ['line' => $line, 'uid' => (string) $uid, 'text' => $m->label('import.problem.readonly', $m->label('field.' . $field))];
                    $rowProblem = true;
                    continue;
                }
                $rowChanges[$field] = ['old' => $old, 'new' => $new];
            }
            if ($rowChanges !== []) {
                $changes[$uid] = $rowChanges;
            } elseif (!$rowProblem) {
                $unchanged++;
            }
        }
        fclose($fh);

        return [
            'changes' => $changes,
            'problems' => $problems,
            'rows' => min($rows, self::MAX_ROWS),
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'fields' => array_keys($fieldCols),
        ];
    }

    /**
     * Column keys of the CSV header (export labels in English/German, raw keys, case and spaces ignored).
     *
     * @param list<string|null> $head
     * @return array<string, int> key → column index
     */
    public static function headerMap(array $head): array
    {
        $names = [];
        foreach (['default', 'de'] as $lang) {
            $m = new Messages($lang);
            foreach (array_merge(self::KEYS, array_keys(self::COLUMNS)) as $key) {
                $names[self::norm($m->label('csv.' . $key))] ??= $key;
            }
        }
        foreach (array_merge(self::KEYS, array_keys(self::COLUMNS)) as $key) {
            $names[self::norm($key)] = $key;
        }
        $names[self::norm('tx_mignutiseo_keyword')] = 'focus_keyword';
        $names[self::norm('noindex')] = 'no_index';
        $out = [];
        foreach ($head as $i => $h) {
            $key = $names[self::norm((string) $h)] ?? null;
            if ($key !== null && !isset($out[$key])) {
                $out[$key] = (int) $i;
            }
        }

        return $out;
    }

    /** The export prefixes values that a spreadsheet would run as a formula with ' – undo that. */
    public static function unescape(string $v): string
    {
        return preg_match("/^'[=+\\-@\\t\\r]/", $v) ? substr($v, 1) : $v;
    }

    /** Value as the export writes it (no formulas in spreadsheet programs). */
    public static function escape(string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
    }

    private static function delimiter(string $firstLine): string
    {
        $best = ';';
        $count = -1;
        foreach ([';', ',', "\t"] as $d) {
            $n = substr_count($firstLine, $d);
            if ($n > $count) {
                [$best, $count] = [$d, $n];
            }
        }

        return $best;
    }

    private static function norm(string $s): string
    {
        $s = str_replace("\xEF\xBB\xBF", '', $s);

        return (string) preg_replace('/[\s_\-]+/u', '', mb_strtolower(trim($s)));
    }
}
