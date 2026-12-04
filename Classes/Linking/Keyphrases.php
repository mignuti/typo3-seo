<?php

declare(strict_types=1);

namespace Mignuti\Seo\Linking;

use Mignuti\Seo\Analysis\Analyzer;
use Mignuti\Seo\Analysis\Settings;

/**
 * More keyphrases per page (Pro, WORD-171): besides the focus keyword up to four synonyms or related phrases, each
 * checked in title, description, H1, introduction, URL and text. Plus the most frequent terms of the page
 * („Content Insights“), which also feed the linking suggestions. Pure functions, no TYPO3 API.
 */
final class Keyphrases
{
    public const MAX_EXTRA = 4;

    private const COMMON = ['sind', 'wird', 'werden', 'wurde', 'wurden', 'haben', 'hat', 'hatte', 'eine', 'einer', 'einem', 'einen',
        'eines', 'dass', 'auch', 'nicht', 'oder', 'aber', 'ueber', 'unter', 'nach', 'sich', 'ihre', 'ihren', 'ihrem', 'ihrer',
        'unsere', 'unser', 'unseren', 'unserer', 'sowie', 'mehr', 'kann', 'koennen', 'dieser', 'diese', 'dieses', 'diesem', 'diesen',
        'wenn', 'damit', 'durch', 'alle', 'allen', 'aller', 'noch', 'schon', 'sehr', 'hier', 'dort', 'gibt', 'sein', 'seine', 'seinen',
        'ihnen', 'bitte', 'zwischen', 'waehrend', 'jedes', 'jeder', 'jede', 'andere', 'anderen', 'viele', 'vielen', 'also', 'sowohl',
        'weitere', 'weiteren', 'dann', 'denn', 'doch', 'etwa', 'immer', 'jetzt', 'ohne', 'gegen', 'sowie', 'zudem', 'bereits', 'dabei',
        'dazu', 'davon', 'darauf', 'daher', 'wieder', 'welche', 'welcher', 'welches', 'unsere', 'euch', 'euer', 'eure', 'ihres',
        'einige', 'einigen', 'mehrere', 'beim', 'seit', 'bis', 'nur', 'muss', 'muessen', 'soll', 'sollen', 'will', 'wollen', 'koennte',
        'your', 'with', 'that', 'this', 'from', 'have', 'will', 'more', 'about', 'their', 'they', 'into', 'also', 'only', 'other',
        'than', 'then', 'when', 'which', 'what', 'there', 'these', 'those', 'been', 'were', 'some', 'each', 'here', 'just', 'over',
        'such', 'very', 'most', 'many', 'much', 'would', 'could', 'should', 'after', 'before', 'while', 'where', 'them', 'does'];

    /**
     * Extra keyphrases from the page field (one per line; commas and semicolons separate too), without the focus
     * keyword and duplicates, at most MAX_EXTRA.
     *
     * @return list<string>
     */
    public static function parse(string $raw, string $focus = ''): array
    {
        $seen = [Analyzer::normalize($focus) => true];
        $out = [];
        foreach (preg_split('/[\r\n,;]+/u', $raw) ?: [] as $phrase) {
            $phrase = trim((string) preg_replace('/\s+/u', ' ', $phrase));
            $key = Analyzer::normalize($phrase);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = mb_substr($phrase, 0, 100);
            if (\count($out) >= self::MAX_EXTRA) {
                break;
            }
        }

        return $out;
    }

    /**
     * One check per extra keyphrase (group keyword, weight 1): good = in the text and in title, H1 or introduction;
     * ok = only somewhere (or not at all) – a synonym is a recommendation, never a problem.
     *
     * @param list<string> $phrases
     * @param array{title: string, description: string, slug: string, h1: list<string>, paragraphs: list<string>, text: string, words: int, hasContent: bool} $page
     * @return list<array<string, mixed>>
     */
    public static function checks(array $phrases, array $page, Settings $s): array
    {
        $checks = [];
        $intro = implode(' ', \array_slice(preg_split('/\s+/u', trim(implode(' ', $page['paragraphs']))) ?: [], 0, $s->int('introWords')));
        foreach ($phrases as $phrase) {
            $places = [];
            if (Analyzer::contains($page['title'], $phrase)) {
                $places[] = 'title';
            }
            if (Analyzer::contains($page['description'], $phrase)) {
                $places[] = 'description';
            }
            foreach ($page['h1'] as $h) {
                if (Analyzer::contains((string) $h, $phrase)) {
                    $places[] = 'h1';
                    break;
                }
            }
            if ($page['hasContent'] && Analyzer::contains($intro, $phrase)) {
                $places[] = 'intro';
            }
            $slugWords = str_replace(['/', '-', '_'], ' ', $page['slug']);
            if (Analyzer::contains($slugWords, $phrase)) {
                $places[] = 'slug';
            }
            $hits = $page['hasContent'] ? Analyzer::occurrences($page['text'], $phrase) : 0;
            $inText = $hits > 0 || ($page['hasContent'] && Analyzer::contains($page['text'], $phrase));
            $prominent = array_intersect($places, ['title', 'h1', 'intro']) !== [];
            if (!$page['hasContent']) {
                $status = $prominent || \in_array('description', $places, true) ? 'good' : 'ok';
                $msg = $status === 'good' ? 'snippet' : 'missing';
            } elseif ($inText && $prominent) {
                [$status, $msg] = ['good', 'good'];
            } elseif ($inText) {
                [$status, $msg] = ['ok', 'weak'];
            } else {
                [$status, $msg] = ['ok', 'missing'];
            }
            $checks[] = [
                'id' => 'keyphrase',
                'group' => 'keyword',
                'status' => $status,
                'msg' => $msg,
                'args' => [$phrase, $hits, implode(', ', $places)],
                'weight' => 1,
            ];
        }

        return $checks;
    }

    /**
     * Most frequent content words of the text (at least 4 letters, no stop words), with the spelling used most.
     *
     * @param list<string> $stopwords
     * @return list<array{0: string, 1: int}>
     */
    public static function topTerms(string $text, array $stopwords = [], int $limit = 10): array
    {
        $stop = array_flip(array_map(static fn (string $w): string => Analyzer::normalize($w), $stopwords));
        $common = array_flip(self::COMMON);
        $counts = [];
        $forms = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [] as $word) {
            if (mb_strlen($word) < 4 || preg_match('/^\p{N}+$/u', $word)) {
                continue;
            }
            $key = Analyzer::normalize($word);
            if (isset($stop[$key]) || isset($common[$key])) {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $forms[$key][$word] = ($forms[$key][$word] ?? 0) + 1;
        }
        arsort($counts);
        $out = [];
        foreach ($counts as $key => $n) {
            if ($n < 2 || \count($out) >= $limit) {
                break;
            }
            arsort($forms[$key]);
            $out[] = [(string) array_key_first($forms[$key]), $n];
        }

        return $out;
    }
}
