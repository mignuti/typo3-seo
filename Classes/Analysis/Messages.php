<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Turns stored checks (id, status, msg, args) into text in the language of the backend user (or the given one on
 * the command line). Stored results stay language-neutral.
 */
final class Messages
{
    public const LL = 'LLL:EXT:mignuti_seo/Resources/Private/Language/locallang.xlf:';
    /** WORD-171: texts of the Pro functions in their own file (fallback when a key is not in locallang.xlf). */
    public const LL_PRO = 'LLL:EXT:mignuti_seo/Resources/Private/Language/locallang_pro.xlf:';

    private LanguageService $lang;

    public function __construct(?string $language = null)
    {
        $current = $GLOBALS['LANG'] ?? null;
        if ($language === null && $current instanceof LanguageService) {
            $this->lang = $current;
        } else {
            $this->lang = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create($language ?? 'default');
        }
    }

    public function label(string $key, mixed ...$args): string
    {
        $text = (string) $this->lang->sL(self::LL . $key);
        $text = $text !== '' ? $text : (string) $this->lang->sL(self::LL_PRO . $key); // WORD-171
        if ($text === '') {
            $text = $key;
        }
        if ($args !== []) {
            try {
                $text = vsprintf($text, array_map(static fn ($a): string => (string) $a, $args));
            } catch (\Throwable) {
            }
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $check
     * @return array{id: string, group: string, status: string, title: string, text: string, hint: string}
     */
    public function check(array $check): array
    {
        $id = (string) $check['id'];
        $msg = (string) $check['msg'];
        $args = (array) ($check['args'] ?? []);
        $hint = (string) $this->lang->sL(self::LL . 'check.' . $id . '.' . $msg . '.hint');
        $hint = $hint !== '' ? $hint : (string) $this->lang->sL(self::LL_PRO . 'check.' . $id . '.' . $msg . '.hint'); // WORD-171
        if ($hint !== '') {
            try {
                $hint = vsprintf($hint, array_map(static fn ($a): string => (string) $a, $args));
            } catch (\Throwable) {
            }
        }

        return [
            'id' => $id,
            'group' => (string) $check['group'],
            'status' => (string) $check['status'],
            'title' => $this->label('check.' . $id),
            'text' => $this->label('check.' . $id . '.' . $msg, ...$args),
            'hint' => $check['status'] === 'good' ? '' : $hint,
        ];
    }

    /**
     * Checks sorted for display: problems first, then improvements, then good, then notes.
     *
     * @param list<array<string, mixed>> $checks
     * @return list<array<string, string>>
     */
    public function checks(array $checks): array
    {
        $order = ['bad' => 0, 'ok' => 1, 'good' => 2, 'info' => 3];
        $out = array_map(fn (array $c): array => $this->check($c), $checks);
        usort($out, static fn (array $a, array $b): int => ($order[$a['status']] ?? 9) <=> ($order[$b['status']] ?? 9));

        return $out;
    }

    public function status(string $status): string
    {
        return $this->label('status.' . ($status !== '' ? $status : 'none'));
    }
}
