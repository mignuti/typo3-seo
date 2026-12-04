<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

/**
 * The checks. Pure function of: page fields (as stored or as currently typed in the form), the extracted page content
 * (rendered frontend, or records as fallback; null for a page that was never saved), the thresholds and the pages
 * that use the same title / description / keyword. No TYPO3 API in here – the same code runs for the live check in
 * the form, the page module, the backend module and the console command.
 *
 * A check: id, group, status (good | ok | bad | info), msg (key below check.<id>.), args (sprintf), weight.
 * Score = weighted share of good (1) and ok (0.5) checks; info checks do not count. Traffic light: by score
 * (scoreGood / scoreOk), but green only without problems and red with three or more problems.
 */
final class Analyzer
{
    public const GROUPS = ['snippet', 'keyword', 'content', 'links', 'technical', 'readability'];
    private const GENERIC_LINK_TEXTS = ['hier', 'mehr', 'weiter', 'weiterlesen', 'mehr erfahren', 'mehr lesen', 'klicken sie hier',
        'hier klicken', 'link', 'details', 'mehr infos', 'zum artikel', 'here', 'more', 'read more', 'click here', 'learn more'];

    /** @var list<array<string, mixed>> */
    private array $checks = [];

    /**
     * @param array<string, mixed> $page fields: title, seo_title, description, slug, tx_mignutiseo_keyword, no_index,
     *                                   no_follow, canonical_link, og_title, og_description, og_image (count)
     * @param array<string, mixed>|null $content HtmlExtractor result
     * @param array{title?: list<string>, description?: list<string>, keyword?: list<string>} $duplicates
     * @param array{prefix?: string, suffix?: string, url?: string, german?: bool, storedDescription?: string, record?: bool} $context
     * @return array{score: int, status: string, checks: list<array<string, mixed>>, stats: array<string, mixed>}
     */
    public function analyze(array $page, ?array $content, Settings $s, array $duplicates = [], array $context = []): array
    {
        $this->checks = [];
        $german = $context['german'] ?? true;
        $seoTitle = trim((string) ($page['seo_title'] ?? ''));
        $pageTitle = trim((string) ($page['title'] ?? ''));
        $title = ($context['prefix'] ?? '') . ($seoTitle !== '' ? $seoTitle : $pageTitle) . ($context['suffix'] ?? '');
        $description = trim((string) ($page['description'] ?? ''));
        $keyword = trim((string) ($page['tx_mignutiseo_keyword'] ?? ''));
        $slug = (string) ($page['slug'] ?? '');

        $record = (bool) ($context['record'] ?? false);

        // ---- Snippet: title and description
        if ($record) {
            // Detail page of a record: the title is the rendered one, there is no SEO title field to fill in.
        } elseif ($seoTitle === '') {
            // Google uses the page title then. Only a point to improve if that title does not fit the length rules –
            // otherwise editors would copy the page title into the SEO field just to get green.
            $pageTitleFits = self::fits(($context['prefix'] ?? '') . $pageTitle . ($context['suffix'] ?? ''), $s, 'title');
            $this->add('title_custom', 'snippet', $pageTitleFits ? 'info' : 'ok', 'missing', [$pageTitle], $pageTitleFits ? 0 : 1);
        } else {
            $this->add('title_custom', 'snippet', 'good', 'set', [], 1);
        }
        $this->lengthCheck('title_length', $title, $s->int('titleMinChars'), $s->int('titleMaxChars'), $s->int('titleMaxPixels'), PixelWidth::TITLE_PX, 3);
        $dupTitles = $duplicates['title'] ?? [];
        $this->add('title_unique', 'snippet', $dupTitles === [] ? 'good' : 'bad', $dupTitles === [] ? 'unique' : 'duplicate', [\count($dupTitles), self::list($dupTitles)], 2);

        $descSource = $description;
        // The rendered page outputs a description although none is entered (TypoScript fallback)? Not when the rendered
        // value is just the stored one that the editor has deleted in the form right now.
        if ($description === '' && $content !== null && ($content['description'] ?? '') !== '' && $content['description'] !== ($context['storedDescription'] ?? null)) {
            $this->add('description_set', 'snippet', 'ok', 'automatic', [self::cut((string) $content['description'], 60)], 1);
            $descSource = (string) $content['description'];
        }
        $this->lengthCheck('description_length', $descSource, $s->int('descriptionMinChars'), $s->int('descriptionMaxChars'), $s->int('descriptionMaxPixels'), PixelWidth::DESCRIPTION_PX, 3);
        if ($description !== '') {
            $dupDesc = $duplicates['description'] ?? [];
            $this->add('description_unique', 'snippet', $dupDesc === [] ? 'good' : 'bad', $dupDesc === [] ? 'unique' : 'duplicate', [\count($dupDesc), self::list($dupDesc)], 2);
        }

        // ---- Text basics
        $blocks = $content['blocks'] ?? [];
        $allText = implode(' ', array_map(static fn (array $b): string => (string) $b['text'], $blocks));
        $words = Readability::words($allText);
        $wordCount = \count($words);
        $paragraphs = array_values(array_map(static fn (array $b): string => (string) $b['text'], array_filter($blocks, static fn (array $b): bool => $b['type'] !== 'h')));
        $h1 = array_values(array_filter((array) ($content['h1'] ?? []), static fn ($t): bool => (string) $t !== ''));

        // ---- Focus keyword
        if ($keyword === '') {
            $required = $s->int('requireKeyword') && !$record;
            $this->add('keyword', 'keyword', $required ? 'bad' : 'info', 'missing', [], $required ? 2 : 0);
        } else {
            $this->add('keyword_title', 'keyword', self::contains($title, $keyword) ? 'good' : 'bad', self::contains($title, $keyword) ? 'found' : 'missing', [$keyword], 2);
            $inDesc = self::contains($descSource, $keyword);
            $this->add('keyword_description', 'keyword', $inDesc ? 'good' : 'ok', $inDesc ? 'found' : 'missing', [$keyword], 1);
            $inSlug = self::containsSlug($slug, $keyword);
            $this->add('keyword_slug', 'keyword', $inSlug ? 'good' : 'ok', $inSlug ? 'found' : 'missing', [$keyword, $slug], 1);
            if ($content !== null) {
                $inH1 = false;
                foreach ($h1 as $t) {
                    $inH1 = $inH1 || self::contains((string) $t, $keyword);
                }
                $this->add('keyword_h1', 'keyword', $inH1 ? 'good' : 'ok', $inH1 ? 'found' : 'missing', [$keyword], 1);
                $intro = implode(' ', \array_slice(Readability::words(implode(' ', $paragraphs)), 0, $s->int('introWords')));
                $inIntro = self::contains($intro, $keyword);
                $this->add('keyword_intro', 'keyword', $inIntro ? 'good' : 'ok', $inIntro ? 'found' : 'missing', [$keyword, $s->int('introWords')], 1);
                if ($wordCount >= 50) {
                    $hits = self::occurrences($allText, $keyword);
                    $density = round($hits * 100 / $wordCount, 2);
                    if ($density < $s->float('keywordDensityMin')) {
                        $this->add('keyword_density', 'keyword', 'ok', 'low', [self::num($density), $hits, self::num($s->float('keywordDensityMin')), self::num($s->float('keywordDensityMax'))], 1);
                    } elseif ($density > $s->float('keywordDensityMax')) {
                        $this->add('keyword_density', 'keyword', 'bad', 'high', [self::num($density), $hits, self::num($s->float('keywordDensityMin')), self::num($s->float('keywordDensityMax'))], 1);
                    } else {
                        $this->add('keyword_density', 'keyword', 'good', 'good', [self::num($density), $hits], 1);
                    }
                }
            }
            $dupKw = $duplicates['keyword'] ?? [];
            $this->add('keyword_unique', 'keyword', $dupKw === [] ? 'good' : 'ok', $dupKw === [] ? 'unique' : 'used', [\count($dupKw), self::list($dupKw)], 1);
        }

        // ---- WORD-171 (Pro): more keyphrases and most frequent terms
        $topTerms = [];
        if (\Mignuti\Seo\Feature::keyphrases()) {
            $extra = \Mignuti\Seo\Linking\Keyphrases::parse((string) ($page['tx_mignutiseo_keyphrases'] ?? ''), $keyword);
            foreach (\Mignuti\Seo\Linking\Keyphrases::checks($extra, ['title' => $title, 'description' => $descSource, 'slug' => $slug,
                'h1' => array_map('strval', $h1), 'paragraphs' => $paragraphs, 'text' => $allText, 'words' => $wordCount, 'hasContent' => $content !== null], $s) as $c) {
                $this->checks[] = $c;
            }
            $topTerms = $content !== null ? \Mignuti\Seo\Linking\Keyphrases::topTerms($allText, $s->stopwords()) : [];
        }
        // ---- WORD-171 end

        // ---- Content and structure (only with content)
        if ($content === null) {
            $this->add('content', 'content', 'info', 'unsaved', [], 0);
        } else {
            if (\count($h1) === 0 && ($content['source'] ?? '') === 'records') {
                // Only the content elements are known: the template may output the page title as H1.
                $this->add('h1', 'content', 'info', 'unknown', [], 0);
            } elseif (\count($h1) === 0) {
                $this->add('h1', 'content', 'bad', 'none', [], 3);
            } elseif (\count($h1) === 1) {
                $this->add('h1', 'content', 'good', 'one', [self::cut((string) $h1[0], 80)], 3);
            } else {
                $this->add('h1', 'content', 'ok', 'many', [\count($h1), self::list(array_map('strval', $h1))], 3);
            }
            $this->headingCheck((array) ($content['headings'] ?? []), $wordCount);
            $min = $s->int('minWords');
            $this->add('text_length', 'content', $wordCount >= $min ? 'good' : ($wordCount >= $min / 2 ? 'ok' : 'bad'), $wordCount >= $min ? 'good' : 'short', [$wordCount, $min], 2);

            // Images
            $images = (array) ($content['images'] ?? []);
            $missing = array_values(array_filter($images, static fn (array $i): bool => ($i['alt'] ?? null) === null || $i['alt'] === ''));
            if ($images === []) {
                $this->add('images', 'links', 'info', 'none', [], 0);
            } elseif ($missing === []) {
                $this->add('images', 'links', 'good', 'good', [\count($images)], 2);
            } else {
                $names = array_map(static fn (array $i): string => basename((string) parse_url((string) ($i['src'] ?? ''), \PHP_URL_PATH)), \array_slice($missing, 0, 3));
                $this->add('images', 'links', \count($missing) === \count($images) ? 'bad' : 'ok', 'missing', [\count($missing), \count($images), implode(', ', array_filter($names))], 2);
            }
            // Links
            $links = (array) ($content['links'] ?? []);
            $internal = \count(array_filter($links, static fn (array $l): bool => (bool) $l['internal']));
            $external = \count($links) - $internal;
            $minInt = $s->int('minInternalLinks');
            $this->add('links_internal', 'links', $internal >= $minInt ? 'good' : 'ok', $internal >= $minInt ? 'good' : 'few', [$internal, $minInt], 1);
            $minExt = $s->int('minExternalLinks');
            if ($minExt > 0) {
                $this->add('links_external', 'links', $external >= $minExt ? 'good' : 'ok', $external >= $minExt ? 'good' : 'few', [$external, $minExt], 1);
            } else {
                $this->add('links_external', 'links', 'info', $external > 0 ? 'good' : 'none', [$external], 0);
            }
            $generic = [];
            foreach ($links as $l) {
                $t = mb_strtolower(trim((string) $l['text'], " \t.:!»›→>"));
                if ($t === '' || \in_array($t, self::GENERIC_LINK_TEXTS, true)) {
                    $generic[] = $t === '' ? '(leer)' : $l['text'];
                }
            }
            if ($links !== []) {
                $this->add('link_texts', 'links', $generic === [] ? 'good' : 'ok', $generic === [] ? 'good' : 'generic', [\count($generic), self::list(array_values(array_unique($generic)))], 1);
            }
        }

        // ---- Technical: URL, robots, canonical, Open Graph
        $this->slugChecks($slug, $s);
        $noindex = (int) ($page['no_index'] ?? 0) === 1;
        $robots = (string) ($content['robots'] ?? '');
        if ($noindex) {
            $this->add('robots', 'technical', 'bad', 'noindex', [], 3);
        } elseif (str_contains($robots, 'noindex')) {
            $this->add('robots', 'technical', 'bad', 'noindex_rendered', [$robots], 3);
        } elseif ((int) ($page['no_follow'] ?? 0) === 1) {
            $this->add('robots', 'technical', 'ok', 'nofollow', [], 1);
        } else {
            $this->add('robots', 'technical', 'good', 'index', [], 1);
        }
        $canonicalField = trim((string) ($page['canonical_link'] ?? ''));
        $canonicalRendered = (string) ($content['canonical'] ?? '');
        $pageUrl = (string) ($context['url'] ?? '');
        if ($canonicalField !== '') {
            $this->add('canonical', 'technical', $noindex ? 'bad' : 'info', $noindex ? 'conflict' : 'other', [$canonicalField], $noindex ? 2 : 0);
        } elseif ($canonicalRendered !== '' && $pageUrl !== '' && self::normUrl($canonicalRendered) !== self::normUrl($pageUrl)) {
            $this->add('canonical', 'technical', 'ok', 'differs', [$canonicalRendered], 1);
        } elseif ($noindex === false) {
            $this->add('canonical', 'technical', 'good', 'self', [], 1);
        }
        $ogImages = (int) ($page['og_image'] ?? 0);
        if ($ogImages === 0 && ($content['ogImage'] ?? '') === '') {
            $this->add('og_image', 'technical', $s->int('requireOgImage') ? 'ok' : 'info', 'missing', [], $s->int('requireOgImage') ? 1 : 0);
        } else {
            $this->add('og_image', 'technical', 'good', $ogImages === 0 ? 'rendered' : 'set', [], $s->int('requireOgImage') ? 1 : 0);
        }
        $ogTitle = trim((string) ($page['og_title'] ?? ''));
        $this->add('og_title', 'technical', 'info', $ogTitle !== '' ? 'set' : 'fallback', [$ogTitle], 0);

        // ---- Readability
        if ($content !== null) {
            $read = Readability::analyze($paragraphs, $german, $s->int('maxSentenceWords'));
            if ($read['words'] < 50) {
                $this->add('readability', 'readability', 'info', 'too_short', [$read['words']], 0);
            } else {
                $f = $read['flesch'];
                $this->add('flesch', 'readability', $f >= $s->int('fleschGood') ? 'good' : ($f >= $s->int('fleschOk') ? 'ok' : 'bad'), self::fleschBand($f), [self::num($f), $s->int('fleschGood')], 2);
                $share = $read['longShare'];
                $max = $s->int('longSentenceShare');
                $this->add('sentence_length', 'readability', $share <= $max ? 'good' : ($share <= $max + 10 ? 'ok' : 'bad'), $share <= $max ? 'good' : 'long', [self::num($share), $s->int('maxSentenceWords'), $max], 1);
                $passive = $read['passiveShare'];
                $maxP = $s->int('passiveShare');
                $this->add('passive', 'readability', $passive <= $maxP ? 'good' : ($passive <= $maxP + 10 ? 'ok' : 'bad'), $passive <= $maxP ? 'good' : 'many', [self::num($passive), $maxP], 1);
            }
            $stats = ['words' => $wordCount, 'flesch' => $read['flesch'], 'sentences' => $read['sentences'], 'avgSentence' => $read['avgSentence']];
        }

        $sum = 0.0;
        $weight = 0;
        $problems = 0;
        $improvements = 0;
        foreach ($this->checks as $c) {
            if ($c['status'] === 'info' || $c['weight'] === 0) {
                continue;
            }
            $weight += $c['weight'];
            $sum += $c['weight'] * ($c['status'] === 'good' ? 1.0 : ($c['status'] === 'ok' ? 0.5 : 0.0));
            $problems += $c['status'] === 'bad' ? 1 : 0;
            $improvements += $c['status'] === 'ok' ? 1 : 0;
        }
        $score = $weight > 0 ? (int) round($sum * 100 / $weight) : 0;
        $status = $score >= $s->int('scoreGood') ? 'good' : ($score >= $s->int('scoreOk') ? 'ok' : 'bad');
        // Green only without problems, red with three or more – regardless of how many easy checks pass.
        if ($problems >= 3) {
            $status = 'bad';
        } elseif ($problems >= 1 && $status === 'good') {
            $status = 'ok';
        }

        return [
            'score' => $score,
            'status' => $status,
            'checks' => $this->checks,
            'stats' => ($stats ?? []) + [
                'title' => $title,
                'titleChars' => mb_strlen($title),
                'titlePx' => PixelWidth::measure($title, PixelWidth::TITLE_PX),
                'description' => $descSource,
                'descriptionChars' => mb_strlen($descSource),
                'descriptionPx' => PixelWidth::measure($descSource, PixelWidth::DESCRIPTION_PX),
                'problems' => $problems,
                'improvements' => $improvements,
                'topTerms' => $topTerms, // WORD-171
            ],
        ];
    }

    private static function fits(string $text, Settings $s, string $what): bool
    {
        $chars = mb_strlen($text);
        $px = PixelWidth::measure($text, $what === 'title' ? PixelWidth::TITLE_PX : PixelWidth::DESCRIPTION_PX);

        return $chars >= $s->int($what . 'MinChars') && $chars <= $s->int($what . 'MaxChars') && $px <= $s->int($what . 'MaxPixels');
    }

    private function lengthCheck(string $id, string $text, int $min, int $max, int $maxPx, int $fontPx, int $weight): void
    {
        $chars = mb_strlen($text);
        $px = PixelWidth::measure($text, $fontPx);
        if ($chars === 0) {
            $this->add($id, 'snippet', 'bad', 'empty', [$min, $max], $weight);
        } elseif ($px > $maxPx) {
            $this->add($id, 'snippet', $px > $maxPx * 1.15 ? 'bad' : 'ok', 'long_px', [$chars, $px, $maxPx], $weight);
        } elseif ($chars > $max) {
            // Google cuts by width, not by characters: a narrow text over the character limit is still shown in full.
            $this->add($id, 'snippet', 'ok', 'long', [$chars, $max], $weight);
        } elseif ($chars < $min) {
            $this->add($id, 'snippet', $chars >= $min * 0.6 ? 'ok' : 'bad', 'short', [$chars, $min], $weight);
        } else {
            $this->add($id, 'snippet', 'good', 'good', [$chars, $px, $maxPx], $weight);
        }
    }

    /** @param list<array{level: int, text: string}> $headings */
    private function headingCheck(array $headings, int $words): void
    {
        $prev = 0;
        $skips = [];
        $empty = 0;
        $hasSub = false;
        foreach ($headings as $h) {
            $level = (int) $h['level'];
            if ($h['text'] === '') {
                $empty++;
            }
            if ($level >= 2) {
                $hasSub = true;
            }
            if ($prev > 0 && $level > $prev + 1) {
                $skips[] = 'H' . $prev . ' → H' . $level . ($h['text'] !== '' ? ' („' . self::cut($h['text'], 40) . '“)' : '');
            }
            $prev = $level;
        }
        if ($skips !== []) {
            $this->add('headings', 'content', 'ok', 'skip', [self::list($skips)], 1);
        } elseif ($empty > 0) {
            $this->add('headings', 'content', 'ok', 'empty', [$empty], 1);
        } elseif (!$hasSub && $words > 300) {
            $this->add('headings', 'content', 'ok', 'no_sub', [$words], 1);
        } else {
            $this->add('headings', 'content', 'good', 'good', [\count($headings)], 1);
        }
    }

    private function slugChecks(string $slug, Settings $s): void
    {
        if ($slug === '' || $slug === '/') {
            $this->add('slug', 'technical', 'good', 'home', [], 1);

            return;
        }
        $len = mb_strlen($slug);
        $issues = [];
        if ($len > $s->int('slugMaxChars')) {
            $issues[] = 'long';
        }
        if (preg_match('/[^a-z0-9\/\-.]/', $slug)) {
            $issues[] = 'chars';
        }
        $last = (string) (array_values(array_filter(explode('/', $slug)))[\count(array_filter(explode('/', $slug))) - 1] ?? '');
        $stop = array_values(array_intersect(explode('-', mb_strtolower($last)), $s->stopwords()));
        if ($issues === [] && $stop === []) {
            $this->add('slug', 'technical', 'good', 'good', [$len], 1);

            return;
        }
        if (\in_array('long', $issues, true)) {
            $this->add('slug', 'technical', 'ok', 'long', [$len, $s->int('slugMaxChars')], 1);
        }
        if (\in_array('chars', $issues, true)) {
            $this->add('slug_chars', 'technical', 'ok', 'chars', [$slug], 1);
        }
        if ($stop !== []) {
            $this->add('slug_stopwords', 'technical', 'ok', 'stopwords', [implode(', ', array_unique($stop))], 1);
        }
    }

    /** @param list<mixed> $args */
    private function add(string $id, string $group, string $status, string $msg, array $args, int $weight): void
    {
        $this->checks[] = ['id' => $id, 'group' => $group, 'status' => $status, 'msg' => $msg, 'args' => array_map(static fn ($a) => \is_scalar($a) ? $a : '', $args), 'weight' => $weight];
    }

    private static function fleschBand(float $f): string
    {
        return match (true) {
            $f >= 70 => 'easy',
            $f >= 50 => 'medium',
            $f >= 30 => 'hard',
            default => 'very_hard',
        };
    }

    /** Lower case, punctuation → space, umlauts and ß folded (Füße = Fuesse = Fusse), so spelling variants match. */
    public static function normalize(string $text): string
    {
        $t = strtr(mb_strtolower($text), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'ẞ' => 'ss']);
        $t = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /**
     * Keyword phrase in text (also as start of a longer word: „Kurs“ finds „Kurse“), or – for a phrase of several
     * words – all of its content words in any order; function words („für“, „und“, „der“) need not appear.
     */
    public static function contains(string $text, string $keyword): bool
    {
        $t = ' ' . self::normalize($text) . ' ';
        $k = self::normalize($keyword);
        if ($k === '') {
            return false;
        }
        if (str_contains($t, ' ' . $k)) {
            return true;
        }
        $words = self::contentWords($k);
        if (\count($words) < 2) {
            return false;
        }
        foreach ($words as $word) {
            if (!str_contains($t, ' ' . $word)) {
                return false;
            }
        }

        return true;
    }

    private const FUNCTION_WORDS = ['der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einer', 'eines', 'einem', 'einen',
        'und', 'oder', 'fuer', 'mit', 'von', 'vom', 'zu', 'zum', 'zur', 'im', 'in', 'am', 'an', 'auf', 'bei', 'aus', 'nach', 'ueber',
        'the', 'a', 'an', 'and', 'or', 'of', 'for', 'to', 'in', 'on', 'with', 'at', 'by'];

    /** @return list<string> */
    private static function contentWords(string $normalized): array
    {
        $words = array_values(array_filter(explode(' ', $normalized), static fn (string $w): bool => $w !== '' && !\in_array($w, self::FUNCTION_WORDS, true)));

        return $words !== [] ? $words : array_values(array_filter(explode(' ', $normalized)));
    }

    public static function occurrences(string $text, string $keyword): int
    {
        $k = self::normalize($keyword);

        return $k === '' ? 0 : (int) preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($k, '/') . '/u', self::normalize($text));
    }

    public static function slugify(string $text): string
    {
        $t = strtr(mb_strtolower($text), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ó' => 'o', 'ô' => 'o', 'ç' => 'c', 'ñ' => 'n']);

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', $t), '-');
    }

    private static function containsSlug(string $slug, string $keyword): bool
    {
        $s = '-' . self::slugify(str_replace('/', '-', $slug)) . '-';
        $k = self::slugify($keyword);
        if ($k === '') {
            return false;
        }
        if (str_contains($s, '-' . $k)) {
            return true;
        }
        // Filler words are usually left out of the URL („fernstudium-pflege“ for „Fernstudium für Pflege“).
        foreach (self::contentWords(str_replace('-', ' ', $k)) as $w) {
            if (!str_contains($s, '-' . $w)) {
                return false;
            }
        }

        return true;
    }

    private static function normUrl(string $url): string
    {
        $p = parse_url($url);

        return strtolower((string) ($p['host'] ?? '')) . rtrim((string) ($p['path'] ?? ''), '/');
    }

    /** @param list<string> $items */
    private static function list(array $items): string
    {
        $items = array_map(static fn (string $i): string => self::cut($i, 60), \array_slice($items, 0, 3));

        return implode('; ', $items);
    }

    private static function cut(string $text, int $len): string
    {
        return mb_strlen($text) > $len ? rtrim(mb_substr($text, 0, $len - 1)) . '…' : $text;
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, ',', ''), '0'), ',');
    }
}
