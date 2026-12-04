<?php

declare(strict_types=1);

namespace Mignuti\Seo\EventListener;

use Mignuti\Seo\Controller\RedirectController;
use Mignuti\Seo\Redirect\HintRepository;
use Mignuti\Seo\Redirect\Labels;
use Mignuti\Seo\Redirect\RedirectAssistant;
use TYPO3\CMS\Backend\Controller\Event\ModifyPageLayoutContentEvent;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Page module of a hidden page (or the parent of a deleted one): „This address leads nowhere since … – create a
 * redirect“, linking to SEO-Ampel → Weiterleitungen. Shown only while a suggestion is open.
 */
final class RedirectHintNotice
{
    public function __invoke(ModifyPageLayoutContentEvent $event): void
    {
        try {
            $html = $this->notice((int) ($event->getRequest()->getQueryParams()['id'] ?? 0));
        } catch (\Throwable) {
            $html = '';
        }
        if ($html !== '') {
            GeneralUtility::makeInstance(PageRenderer::class)->addCssFile('EXT:mignuti_seo/Resources/Public/Css/redirects.css');
            $event->addHeaderContent($html);
        }
    }

    private function notice(int $id): string
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if ($id <= 0 || !RedirectAssistant::available() || !$user instanceof BackendUserAuthentication || !$user->check('modules', 'web_mignutiseo')) {
            return '';
        }
        $repo = GeneralUtility::makeInstance(HintRepository::class);
        $hints = $repo->prune($repo->forPage($id), GeneralUtility::makeInstance(RedirectAssistant::class));
        if ($hints === []) {
            return '';
        }
        $url = (string) GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute(RedirectController::ROUTE, ['id' => $id]);
        $paths = implode(', ', array_map(static fn (array $h): string => (string) $h['source_path'], \array_slice($hints, 0, 3)));
        $text = Labels::get('notice.text', $paths, Labels::get('reason.' . $hints[0]['reason']));

        return '<div class="callout callout-warning mseo-redirect-notice" role="status"><div class="callout-body"><strong>'
            . htmlspecialchars(Labels::get('notice.title')) . '</strong> ' . htmlspecialchars($text)
            . ' <a class="btn btn-default btn-sm" href="' . htmlspecialchars($url) . '">' . htmlspecialchars(Labels::get('notice.action')) . '</a></div></div>';
    }
}
