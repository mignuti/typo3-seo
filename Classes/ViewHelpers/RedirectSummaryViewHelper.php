<?php

declare(strict_types=1);

namespace Mignuti\Seo\ViewHelpers;

use Mignuti\Seo\Controller\RedirectController;
use Mignuti\Seo\Redirect\HintRepository;
use Mignuti\Seo\Redirect\Labels;
use Mignuti\Seo\Redirect\RedirectAssistant;
use Mignuti\Seo\Redirect\RedirectCheck;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Overview (Web → SEO-Ampel): one line about redirects of the site – open suggestions and findings of the redirect
 * check – with a link to SEO-Ampel → Weiterleitungen. Kept out of the module controller on purpose.
 *
 *   {namespace mseo=Mignuti\Seo\ViewHelpers}
 *   <mseo:redirectSummary id="{id}" />
 */
final class RedirectSummaryViewHelper extends AbstractViewHelper
{
    protected $escapeOutput = false;

    public function initializeArguments(): void
    {
        $this->registerArgument('id', 'int', 'Selected page', true);
    }

    public function render(): string
    {
        $id = (int) $this->arguments['id'];
        if ($id <= 0 || !RedirectAssistant::available()) {
            return '';
        }
        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($id);
            $repo = GeneralUtility::makeInstance(HintRepository::class);
            $hints = \count($repo->prune($repo->forSites([$site->getIdentifier()]), GeneralUtility::makeInstance(RedirectAssistant::class)));
            $bad = 0;
            $ok = 0;
            foreach (GeneralUtility::makeInstance(RedirectCheck::class)->forSite($site) as $c) {
                $c['status'] === 'bad' ? $bad++ : $ok++;
            }
        } catch (\Throwable) {
            return '';
        }
        GeneralUtility::makeInstance(\TYPO3\CMS\Core\Page\PageRenderer::class)->addCssFile('EXT:mignuti_seo/Resources/Public/Css/redirects.css');
        $url = (string) GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute(RedirectController::ROUTE, ['id' => $id]);
        $class = $hints > 0 || $bad > 0 ? 'callout-warning' : 'callout-info';
        $text = $hints + $bad + $ok === 0 ? Labels::get('summary.none') : Labels::get('summary.text', $hints, $bad, $ok);

        return '<div class="callout ' . $class . ' mseo-redirect-summary"><div class="callout-body"><strong>' . htmlspecialchars(Labels::get('summary.title'))
            . '</strong> ' . htmlspecialchars($text) . ' <a class="btn btn-default btn-sm" href="' . htmlspecialchars($url) . '">'
            . htmlspecialchars(Labels::get('summary.action')) . '</a></div></div>';
    }
}
