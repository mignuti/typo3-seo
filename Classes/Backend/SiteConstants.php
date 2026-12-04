<?php

declare(strict_types=1);

namespace Mignuti\Seo\Backend;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\RootlineUtility;

/**
 * Effective TypoScript constants below plugin.tx_mignutiseo of the root page of a site, computed in the backend
 * or on the command line the way the frontend does it: sys_template records of the rootline, static templates /
 * TypoScript sets, @import and <INCLUDE_TYPOSCRIPT> (e.g. a constants file of a site package) and conditions for the
 * current application context. Without HTTP – works behind Basic Auth.
 *
 * TYPO3 12–14: include tree (SysTemplateRepository + SysTemplateTreeBuilder + condition matcher + AST builder),
 * TYPO3 11: TemplateService::runThroughTemplates() + TypoScriptParser with the frontend condition matcher.
 */
final class SiteConstants
{
    private const PREFIX = 'plugin.tx_mignutiseo.';

    /** @var array<string, array<string, string>|null> */
    private static array $cache = [];

    /**
     * @return array<string, string>|null name below plugin.tx_mignutiseo → value; null = could not be computed
     */
    public static function forSite(Site $site): ?array
    {
        $id = $site->getIdentifier();
        if (\array_key_exists($id, self::$cache)) {
            return self::$cache[$id];
        }
        try {
            $flat = (new Typo3Version())->getMajorVersion() >= 12 ? self::modern($site) : self::legacy($site);
        } catch (\Throwable $e) {
            $flat = null;
        }
        $out = null;
        if ($flat !== null) {
            $out = [];
            foreach ($flat as $key => $value) {
                $key = (string) preg_replace('/\.{2,}/', '.', (string) $key);
                if (str_starts_with($key, self::PREFIX) && \is_scalar($value)) {
                    $out[substr($key, \strlen(self::PREFIX))] = (string) $value;
                }
            }
        }

        return self::$cache[$id] = $out;
    }

    /** Forget computed values (after writing settings). */
    public static function reset(): void
    {
        self::$cache = [];
    }

    /** @return array<string, mixed> */
    private static function modern(Site $site): array
    {
        $rootId = $site->getRootPageId();
        $rootline = GeneralUtility::makeInstance(RootlineUtility::class, $rootId)->get();
        $request = self::request($site);
        $repository = self::service(\TYPO3\CMS\Core\TypoScript\IncludeTree\SysTemplateRepository::class);
        // Like a visitor: hidden template records do not count (in the backend the context would include them – 13+).
        $rows = (new \ReflectionMethod($repository, 'getSysTemplateRowsByRootline'))->getNumberOfParameters() >= 3
            ? $repository->getSysTemplateRowsByRootline($rootline, $request, new \TYPO3\CMS\Core\Context\VisibilityAspect())
            : self::withoutHidden(static fn (): array => $repository->getSysTemplateRowsByRootline($rootline, $request));
        $tree = self::service(\TYPO3\CMS\Core\TypoScript\IncludeTree\SysTemplateTreeBuilder::class)
            ->getTreeBySysTemplateRowsAndSite('constants', $rows, new \TYPO3\CMS\Core\TypoScript\Tokenizer\LossyTokenizer(), $site);
        $page = \TYPO3\CMS\Backend\Utility\BackendUtility::getRecord('pages', $rootId) ?? ['uid' => $rootId];
        $topDown = array_reverse($rootline);
        $matcher = GeneralUtility::makeInstance(\TYPO3\CMS\Core\TypoScript\IncludeTree\Visitor\IncludeTreeConditionMatcherVisitor::class);
        $matcher->initializeExpressionMatcherWithVariables([
            'request' => $request,
            'pageId' => $rootId,
            'page' => $page,
            'fullRootLine' => $topDown,
            'localRootLine' => $topDown,
            'site' => $site,
            'siteLanguage' => $site->getDefaultLanguage(),
            'tsfe' => null,
        ]);
        $ast = GeneralUtility::makeInstance(\TYPO3\CMS\Core\TypoScript\IncludeTree\Visitor\IncludeTreeAstBuilderVisitor::class);
        // Like the frontend: does not walk into conditions that do not match.
        GeneralUtility::makeInstance(\TYPO3\CMS\Core\TypoScript\IncludeTree\Traverser\ConditionVerdictAwareIncludeTreeTraverser::class)
            ->traverse($tree, [$matcher, $ast]);

        return $ast->getAst()->flatten();
    }

    /** @return array<string, mixed> */
    private static function legacy(Site $site): array
    {
        $rootId = $site->getRootPageId();
        $rootline = GeneralUtility::makeInstance(RootlineUtility::class, $rootId)->get();
        $topDown = array_reverse($rootline);
        $tmpl = GeneralUtility::makeInstance(\TYPO3\CMS\Core\TypoScript\TemplateService::class);
        $tmpl->tt_track = false;
        $tmpl->runThroughTemplates($topDown);
        $parser = GeneralUtility::makeInstance(\TYPO3\CMS\Core\TypoScript\Parser\TypoScriptParser::class);
        $matcher = GeneralUtility::makeInstance(\TYPO3\CMS\Frontend\Configuration\TypoScript\ConditionMatching\ConditionMatcher::class, null, $rootId, $topDown, $topDown);
        foreach ($tmpl->constants as $text) {
            $parser->parse((string) $text, $matcher);
        }

        return ArrayUtility::flatten($parser->setup);
    }

    /**
     * TYPO3 12: the repository reads the visibility aspect of the context – run without hidden records.
     *
     * @param callable(): array<mixed> $fn
     * @return array<mixed>
     */
    private static function withoutHidden(callable $fn): array
    {
        $context = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Context\Context::class);
        $old = $context->hasAspect('visibility') ? $context->getAspect('visibility') : null;
        $context->setAspect('visibility', new \TYPO3\CMS\Core\Context\VisibilityAspect());
        try {
            return $fn();
        } finally {
            if ($old !== null) {
                $context->setAspect('visibility', $old);
            }
        }
    }

    private static function request(Site $site): ServerRequestInterface
    {
        $request = (new ServerRequest((string) $site->getBase(), 'GET'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage());
        if (class_exists(\TYPO3\CMS\Core\Core\SystemEnvironmentBuilder::class)) {
            $request = $request->withAttribute('applicationType', \TYPO3\CMS\Core\Core\SystemEnvironmentBuilder::REQUESTTYPE_FE);
        }
        $normalized = \TYPO3\CMS\Core\Http\NormalizedParams::class;
        if (method_exists($normalized, 'createFromRequest')) {
            $request = $request->withAttribute('normalizedParams', $normalized::createFromRequest($request));
        }

        return $request;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function service(string $class): object
    {
        $container = GeneralUtility::getContainer();

        return $container->has($class) ? $container->get($class) : GeneralUtility::makeInstance($class);
    }
}
