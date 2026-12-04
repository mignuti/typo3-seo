<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

/**
 * Readability of the running text: Flesch reading ease (German: Amstad 1978, 180 − ASL − 58.5 × ASW; other
 * languages: Flesch 1948), sentence length and a rough passive voice share. Syllables are vowel groups – good enough
 * for a traffic light, not for linguistics.
 */
final class Readability
{
    private const ABBREVIATIONS = ['z. B.', 'z.B.', 'u. a.', 'u.a.', 'd. h.', 'd.h.', 'bzw.', 'ca.', 'Dr.', 'Prof.', 'Nr.',
        'usw.', 'vgl.', 'ggf.', 'inkl.', 'evtl.', 'etc.', 'Str.', 'St.', 'Hr.', 'Fr.', 'e.g.', 'i.e.', 'Mr.', 'Mrs.', 'Jan.',
        'Feb.', 'Okt.', 'Nov.', 'Dez.', 'B.Sc.', 'M.Sc.', 'B.A.', 'M.A.', 'Abs.', 'S.', 'max.', 'min.', 'Mio.', 'Mrd.'];

    /**
     * @param list<string> $paragraphs running text blocks (no headings)
     * @return array{sentences: int, words: int, syllables: int, flesch: float, avgSentence: float, longShare: float, passiveShare: float}
     */
    public static function analyze(array $paragraphs, bool $german, int $maxSentenceWords): array
    {
        $sentences = [];
        foreach ($paragraphs as $text) {
            foreach (self::sentences($text) as $s) {
                $sentences[] = $s;
            }
        }
        $words = 0;
        $syllables = 0;
        $long = 0;
        $passive = 0;
        foreach ($sentences as $sentence) {
            $list = self::words($sentence);
            $n = \count($list);
            $words += $n;
            foreach ($list as $w) {
                $syllables += self::syllables($w, $german);
            }
            if ($n > $maxSentenceWords) {
                $long++;
            }
            if (self::isPassive($sentence, $german)) {
                $passive++;
            }
        }
        $count = \count($sentences);
        if ($count === 0 || $words === 0) {
            return ['sentences' => 0, 'words' => 0, 'syllables' => 0, 'flesch' => 0.0, 'avgSentence' => 0.0, 'longShare' => 0.0, 'passiveShare' => 0.0];
        }
        $asl = $words / $count;
        $asw = $syllables / $words;
        $flesch = $german ? 180 - $asl - 58.5 * $asw : 206.835 - 1.015 * $asl - 84.6 * $asw;

        return [
            'sentences' => $count,
            'words' => $words,
            'syllables' => $syllables,
            'flesch' => round(max(0.0, min(100.0, $flesch)), 1),
            'avgSentence' => round($asl, 1),
            'longShare' => round($long * 100 / $count, 1),
            'passiveShare' => round($passive * 100 / $count, 1),
        ];
    }

    /** @return list<string> */
    public static function sentences(string $text): array
    {
        $protected = str_replace(self::ABBREVIATIONS, array_map(static fn (string $a): string => str_replace('.', "\u{2024}", $a), self::ABBREVIATIONS), $text);
        // Numbers like "3." in dates/ordinals do not end a sentence when a lowercase word or digit follows.
        $parts = preg_split('/(?<=[.!?…])["“”»)]*\s+(?=[\p{Lu}0-9„"«(])/u', $protected) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim(str_replace("\u{2024}", '.', $part));
            if ($part !== '' && self::words($part) !== []) {
                $out[] = $part;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', $text, $m);

        return $m[0];
    }

    public static function syllables(string $word, bool $german = true): int
    {
        $w = mb_strtolower($word);
        if (preg_match('/^\d+$/', $w)) {
            return max(1, (int) ceil(\strlen($w) / 2));
        }
        $n = (int) preg_match_all('/[aeiouyäöü]+/u', $w);
        // English: silent final e ("practical" vs "make"), -es/-ed endings.
        if (!$german && $n > 1 && preg_match('/(?:[^l]e|[^aeiou]es|[^dt]ed)$/', $w)) {
            $n--;
        }

        return max(1, $n);
    }

    /**
     * Rough passive detection: a form of „werden“ plus a past participle in the same sentence („wird geprüft“,
     * „wurde verändert“, „ist organisiert worden“). Infinitives starting with ge- („wird gehen“, „werden gewinnen“ =
     * future tense) do not count; „würde/würden“ only with „worden“-free participles as well.
     */
    public static function isPassive(string $sentence, bool $german): bool
    {
        $s = mb_strtolower($sentence);
        if ($german) {
            if (!preg_match('/\b(wird|werden|wurde|wurden|worden|wirst|werdet|würde|würden)\b/u', $s)) {
                return false;
            }
            if (preg_match('/\bworden\b/u', $s)) {
                return true;
            }
            preg_match_all('/\b\p{L}+\b/u', $s, $m);
            foreach ($m[0] as $w) {
                if (self::isParticiple($w)) {
                    return true;
                }
            }

            return false;
        }

        return (bool) preg_match('/\b(is|are|was|were|been|being|be)\s+(\p{L}+ed|\p{L}+en)\b/u', $s);
    }

    private const GE_INFINITIVES = ['geben', 'gehen', 'gelten', 'gewinnen', 'genießen', 'geschehen', 'gefallen', 'gehören',
        'gelingen', 'genügen', 'gestalten', 'gewähren', 'gewöhnen', 'gebrauchen', 'gedenken', 'gestehen', 'gelangen',
        'genesen', 'geraten', 'gehorchen', 'gerecht', 'gesamt'];

    private const T_ADJECTIVES = ['bereit', 'bereits', 'berühmt', 'beliebt', 'bekannt', 'bestimmt', 'besonnen', 'erst', 'ernst',
        'entfernt', 'vertraut', 'verwandt', 'gerecht', 'gesamt', 'geschickt'];

    private static function isParticiple(string $w): bool
    {
        $len = mb_strlen($w);
        if ($len < 5 || \in_array($w, self::GE_INFINITIVES, true)) {
            return false;
        }
        // ge…t / ge…en (gemacht, gegeben), also with separable prefix (angeboten, eingereicht, zugelassen)
        if (preg_match('/^(ab|an|auf|aus|bei|ein|fest|her|hin|mit|nach|vor|weg|zu|zurück|zusammen)?ge\p{L}{2,}(t|en)$/u', $w)) {
            return true;
        }
        // inseparable prefix: verändert, bearbeitet, erstellt, entwickelt, zerlegt – not adjectives like „bereit“, „berühmt“
        if (preg_match('/^(be|er|ver|zer|ent|emp|miss)\p{L}{3,}t$/u', $w) && !\in_array($w, self::T_ADJECTIVES, true)) {
            return true;
        }

        return (bool) preg_match('/\p{L}{3,}iert$/u', $w);
    }
}
