<?php

declare(strict_types=1);

namespace Mignuti\Seo\Controller;

use Mignuti\Seo\Backend\Brand;
use Mignuti\Seo\Feature;
use Mignuti\Seo\Redirect\HintRepository;
use Mignuti\Seo\Redirect\Labels;
use Mignuti\Seo\Redirect\RedirectAssistant;
use Mignuti\Seo\Redirect\RedirectCheck;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\FormProtection\AbstractFormProtection;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * SEO-Ampel → Weiterleitungen: open redirect suggestions (deleted, hidden or moved pages) with a target choice that
 * creates a core redirect (sys_redirect, 301 by default), and the redirect check of the site (chains, loops,
 * targets that lead nowhere). Editing and managing redirects stays in the core module „Redirects“.
 */
final class RedirectController
{
    public const ROUTE = 'mignuti_seo_redirects';
    private const STATUS_CODES = [301, 302, 307, 308];

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), \is_array($request->getParsedBody()) ? $request->getParsedBody() : []);
        $id = (int) ($params['id'] ?? 0);
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication || !$user->check('modules', ModuleController::ROUTE)) {
            return new HtmlResponse('Access denied', 403);
        }
        $protection = $this->formProtection($request);
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        $self = (string) $uriBuilder->buildUriFromRoute(self::ROUTE, ['id' => $id]);
        $sites = $this->sites($id);
        $available = RedirectAssistant::available();
        $mayCreate = RedirectAssistant::redirectsTable() && ($user->isAdmin() || $user->check('tables_modify', 'sys_redirect'));
        // target_statuscode is an exclude field of sys_redirect: without it the DataHandler drops the chosen code and the
        // core default (307) applies – then offer no choice instead of silently storing something else.
        $mayChooseCode = $user->isAdmin() || $user->check('non_exclude_fields', 'sys_redirect:target_statuscode');
        $repo = GeneralUtility::makeInstance(HintRepository::class);
        $assistant = GeneralUtility::makeInstance(RedirectAssistant::class);

        if ($request->getMethod() === 'POST' && $available) {
            if (!$protection->validateToken((string) ($params['formToken'] ?? ''), 'mignuti_seo', 'redirect')) {
                return new HtmlResponse('Invalid form token', 403);
            }
            $hint = $repo->get((int) ($params['hint'] ?? 0));
            $siteIds = array_map(static fn (Site $s): string => $s->getIdentifier(), $sites);
            if ($hint !== null && ($siteIds === [] || \in_array((string) $hint['site'], $siteIds, true))) {
                if (($params['action'] ?? '') === 'dismiss') {
                    $repo->remove((int) $hint['uid']);
                    $this->flash(Labels::get('flash.dismissed', $hint['source_path']), ContextualFeedbackSeverity::OK);
                } elseif (($params['action'] ?? '') === 'create' && $mayCreate) {
                    $this->create($hint, $params, $repo, $mayChooseCode);
                }
            }
            if (method_exists($protection, 'persistSessionToken')) {
                $protection->persistSessionToken();
            }

            return new RedirectResponse($self, 303);
        }

        $hints = [];
        $checks = [];
        if ($available) {
            $siteIds = array_map(static fn (Site $s): string => $s->getIdentifier(), $sites);
            foreach ($repo->prune($repo->forSites($id > 0 ? $siteIds : []), $assistant) as $h) {
                $hints[] = $this->hintView($h, $sites);
            }
            if ($id > 0) {
                foreach ($sites as $site) {
                    foreach (GeneralUtility::makeInstance(RedirectCheck::class)->forSite($site) as $c) {
                        $c['editUrl'] = (string) $uriBuilder->buildUriFromRoute('record_edit', ['edit' => ['sys_redirect' => [$c['uid'] => 'edit']], 'returnUrl' => $self]);
                        $c['icon'] = $c['status'] === 'bad' ? '✕' : '!';
                        $checks[] = $c;
                    }
                }
            }
        }
        $vars = [
            'id' => $id,
            'self' => $self,
            'overviewUrl' => (string) $uriBuilder->buildUriFromRoute(ModuleController::ROUTE, ['id' => $id]),
            'redirectsModuleUrl' => $this->redirectsModuleUrl($uriBuilder),
            'available' => $available,
            'pro' => Feature::redirectAssistantEnabled(),
            'mayCreate' => $mayCreate,
            'mayChooseCode' => $mayChooseCode,
            'hints' => $hints,
            'checks' => $checks,
            'checked' => $id > 0,
            'token' => $protection->generateToken('mignuti_seo', 'redirect'),
            'codes' => self::STATUS_CODES,
            'l' => $this->labels(),
        ];
        if (method_exists($protection, 'persistSessionToken')) {
            $protection->persistSessionToken();
        }

        return $this->render($request, $vars);
    }

    /**
     * @param array<string, mixed> $hint
     * @param array<string, mixed> $params
     */
    private function create(array $hint, array $params, HintRepository $repo, bool $mayChooseCode = true): void
    {
        $choice = (string) ($params['choice'] ?? 'suggested');
        $target = match ($choice) {
            'suggested' => (string) $hint['target'],
            'page' => (int) ($params['targetPage'] ?? 0) > 0 ? 't3://page?uid=' . (int) $params['targetPage'] : '',
            'url' => trim((string) ($params['targetUrl'] ?? '')),
            default => '',
        };
        if ($choice === 'page') {
            $page = BackendUtility::readPageAccess((int) ($params['targetPage'] ?? 0), $GLOBALS['BE_USER']->getPagePermsClause(Permission::PAGE_SHOW));
            if ($page === false) {
                $target = '';
            }
        }
        if ($choice === 'url' && !preg_match('#^(https?://[^\s]+|/[^\s]*)$#i', $target)) {
            $target = '';
        }
        if ($target === '') {
            $this->flash(Labels::get('flash.noTarget'), ContextualFeedbackSeverity::ERROR);

            return;
        }
        $code = (int) ($params['code'] ?? 301);
        $row = [
            'pid' => 0,
            'source_host' => (string) $hint['source_host'],
            'source_path' => (string) $hint['source_path'],
            'target' => $target,
            'target_statuscode' => \in_array($code, self::STATUS_CODES, true) ? $code : 301,
            'is_regexp' => 0,
            'respect_query_parameters' => 0,
            'keep_query_parameters' => 0,
        ];
        if (!$mayChooseCode) {
            unset($row['target_statuscode']);
        }
        $columns = $GLOBALS['TCA']['sys_redirect']['columns'] ?? [];
        if (isset($columns['description'])) {
            $row['description'] = mb_substr(Labels::get('redirect.description', (string) $hint['title'], Labels::get('reason.' . $hint['reason'])), 0, 255);
        }
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['sys_redirect' => ['NEW1' => $row]], []);
        $dataHandler->process_datamap();
        $uid = (int) ($dataHandler->substNEWwithIDs['NEW1'] ?? 0);
        if ($uid <= 0 || $dataHandler->errorLog !== []) {
            $this->flash(Labels::get('flash.failed', implode(' ', $dataHandler->errorLog)), ContextualFeedbackSeverity::ERROR);

            return;
        }
        $repo->remove((int) $hint['uid']);
        $stored = BackendUtility::getRecord('sys_redirect', $uid, 'target_statuscode');
        $code = \is_array($stored) ? (int) $stored['target_statuscode'] : (int) ($row['target_statuscode'] ?? 0);
        $this->flash(Labels::get('flash.created', (string) $hint['source_path'], $target, $code), ContextualFeedbackSeverity::OK);
    }

    /**
     * @param array<string, mixed> $h
     * @param list<Site> $sites
     * @return array<string, mixed>
     */
    private function hintView(array $h, array $sites): array
    {
        $languageTitle = '';
        foreach ($sites as $site) {
            if ($site->getIdentifier() === (string) $h['site']) {
                try {
                    $languageTitle = $site->getLanguageById((int) $h['sys_language_uid'])->getTitle();
                } catch (\Throwable) {
                }
            }
        }
        $target = (string) $h['target'];
        $targetTitle = '';
        if (preg_match('/^t3:\/\/page\?uid=(\d+)/', $target, $m)) {
            $record = BackendUtility::getRecord('pages', (int) $m[1], 'title');
            $targetTitle = \is_array($record) ? (string) $record['title'] . ' [' . (int) $m[1] . ']' : '';
        }

        return [
            'uid' => (int) $h['uid'],
            'title' => (string) $h['title'],
            'page' => (int) $h['page'],
            'source' => ((string) $h['source_host'] !== '*' ? (string) $h['source_host'] : '') . (string) $h['source_path'],
            'reason' => Labels::get('reason.' . $h['reason']),
            'when' => BackendUtility::datetime((int) $h['crdate']),
            'language' => $languageTitle,
            'links' => (int) $h['links'],
            'hasSuggestion' => $target !== '',
            'suggestion' => $targetTitle !== '' ? $targetTitle : $target,
        ];
    }

    /** @return list<Site> the site of the selected page, or all sites the user can see when no page is selected */
    private function sites(int $id): array
    {
        $finder = GeneralUtility::makeInstance(SiteFinder::class);
        $perms = $GLOBALS['BE_USER']->getPagePermsClause(Permission::PAGE_SHOW);
        if ($id > 0) {
            if (BackendUtility::readPageAccess($id, $perms) === false) {
                return [];
            }
            try {
                return [$finder->getSiteByPageId($id)];
            } catch (\Throwable) {
                return [];
            }
        }
        $out = [];
        foreach ($finder->getAllSites() as $site) {
            if (BackendUtility::readPageAccess($site->getRootPageId(), $perms) !== false) {
                $out[] = $site;
            }
        }

        return $out;
    }

    private function redirectsModuleUrl(UriBuilder $uriBuilder): string
    {
        foreach (['site_redirects', 'redirects'] as $route) {
            try {
                return (string) $uriBuilder->buildUriFromRoute($route);
            } catch (\Throwable) {
            }
        }

        return '';
    }

    private function flash(string $text, ContextualFeedbackSeverity $severity): void
    {
        GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier()
            ->enqueue(GeneralUtility::makeInstance(FlashMessage::class, $text, '', $severity, true));
    }

    /** @param array<string, mixed> $vars */
    private function render(ServerRequestInterface $request, array $vars): ResponseInterface
    {
        $container = GeneralUtility::getContainer();
        $factory = $container->has(ModuleTemplateFactory::class) ? $container->get(ModuleTemplateFactory::class) : GeneralUtility::makeInstance(ModuleTemplateFactory::class);
        $moduleTemplate = $factory->create($request);
        $moduleTemplate->setTitle(Labels::get('title'));
        if ($vars['id'] > 0) {
            $pageInfo = BackendUtility::readPageAccess($vars['id'], $GLOBALS['BE_USER']->getPagePermsClause(Permission::PAGE_SHOW));
            if (\is_array($pageInfo)) {
                $moduleTemplate->getDocHeaderComponent()->setMetaInformation($pageInfo);
            }
        }
        $renderer = GeneralUtility::makeInstance(PageRenderer::class);
        $renderer->addCssFile('EXT:mignuti_seo/Resources/Public/Css/seo.css');
        $renderer->addCssFile('EXT:mignuti_seo/Resources/Public/Css/redirects.css');
        $vars['brand'] = Brand::vars();
        $moduleTemplate->assignMultiple($vars);

        return $moduleTemplate->renderResponse('Redirect/Index');
    }

    /** @return array<string, string> */
    private function labels(): array
    {
        $out = [];
        foreach (['title', 'intro', 'back', 'coreModule', 'unavailable', 'noRedirectsExt', 'pro', 'hints', 'hintsEmpty', 'address', 'page', 'reason', 'language',
            'links', 'when', 'target', 'choiceSuggested', 'choicePage', 'choiceUrl', 'pageUid', 'url', 'code', 'codeDefault', 'create', 'dismiss', 'noPermission',
            'checks', 'checksEmpty', 'checksSelectPage', 'source', 'problem', 'edit', 'noSuggestion'] as $k) {
            $out[$k] = Labels::get('module.' . $k);
        }

        return $out;
    }

    private function formProtection(ServerRequestInterface $request): AbstractFormProtection
    {
        if (method_exists(FormProtectionFactory::class, 'createFromRequest')) {
            return GeneralUtility::getContainer()->get(FormProtectionFactory::class)->createFromRequest($request);
        }

        return FormProtectionFactory::get();
    }
}
