<?php

declare(strict_types=1);

namespace Mignuti\Seo\Controller;

use Mignuti\Seo\Analysis\Messages;
use Mignuti\Seo\Analysis\PageAnalysis;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Backend AJAX (route token = CSRF protection): analysis of one page with the values currently typed in the form.
 * Only for backend users who may see the page. persist=1 (sent once after loading the form) stores the result.
 */
final class AjaxController
{
    public function analyzeAction(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody();
        if (!\is_array($body) || $body === []) {
            $body = json_decode((string) $request->getBody(), true);
        }
        $body = \is_array($body) ? $body : [];
        // CSRF: token of the backend user session, handed to the form element (header X-Mignuti-Seo-Token).
        if (!self::formProtection($request)->validateToken($request->getHeaderLine('X-Mignuti-Seo-Token'), 'mignuti_seo', 'analyze_ajax')) {
            return new JsonResponse(['error' => 'token'], 403);
        }
        $uid = (int) ($body['uid'] ?? 0);
        $fields = \is_array($body['fields'] ?? null) ? $body['fields'] : [];
        if ($uid <= 0 || !self::mayRead($uid)) {
            return new JsonResponse(['error' => 'access'], 403);
        }
        $analysis = GeneralUtility::makeInstance(PageAnalysis::class)->run($uid, $fields, !empty($body['persist']), empty($body['refresh']));
        $m = new Messages();
        $out = self::present($analysis, $m);
        // WORD-171 (Pro): linking box (incoming links, suggestions).
        if (\Mignuti\Seo\Feature::linking() && !isset($analysis['error']) && empty($analysis['skip'])) {
            $out['linking'] = GeneralUtility::makeInstance(\Mignuti\Seo\Linking\Suggestions::class)->forPage($uid, $fields, $m);
        }

        return new JsonResponse($out);
    }

    /** Page module: renews the result of one page and returns the new box (see PageModuleHeader). */
    public function boxAction(ServerRequestInterface $request): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true);
        $body = \is_array($body) ? $body : [];
        if (!self::formProtection($request)->validateToken($request->getHeaderLine('X-Mignuti-Seo-Token'), 'mignuti_seo', 'analyze_ajax')) {
            return new JsonResponse(['error' => 'token'], 403);
        }
        $uid = (int) ($body['uid'] ?? 0);
        $id = (int) ($body['id'] ?? 0);
        if ($uid <= 0 || $id <= 0 || !self::mayRead($uid)) {
            return new JsonResponse(['error' => 'access'], 403);
        }
        $run = GeneralUtility::makeInstance(PageAnalysis::class)->run($uid, [], true, false);
        if (!empty($run['skip']) || isset($run['error'])) {
            return new JsonResponse(['html' => '']);
        }
        $returnUrl = GeneralUtility::sanitizeLocalUrl((string) ($body['returnUrl'] ?? ''));
        $stored = GeneralUtility::makeInstance(\Mignuti\Seo\Analysis\ResultRepository::class)->get($uid);

        return new JsonResponse(['html' => \Mignuti\Seo\EventListener\PageModuleHeader::render($uid, $id, $stored, $returnUrl)]);
    }

    // mig-word169:start – list editing of meta data (SEO module)
    /**
     * SEO module, list editing (Pro): saves the meta fields of one page through the DataHandler and returns the new
     * values and traffic light. In a workspace the DataHandler writes the workspace version; the traffic light is then
     * a preview with the new values (not stored, the stored result stays the one of the live page).
     */
    public function metaAction(ServerRequestInterface $request): ResponseInterface
    {
        $m = new Messages();
        $body = json_decode((string) $request->getBody(), true);
        $body = \is_array($body) ? $body : [];
        if (!self::formProtection($request)->validateToken($request->getHeaderLine('X-Mignuti-Seo-Token'), 'mignuti_seo', 'list_edit')) {
            return new JsonResponse(['error' => 'token', 'message' => $m->label('edit.error.token')], 403);
        }
        if (!\Mignuti\Seo\Feature::listEditingEnabled()) {
            return new JsonResponse(['error' => 'feature', 'message' => $m->label('edit.error.feature')], 403);
        }
        $uid = (int) ($body['uid'] ?? 0);
        $values = \is_array($body['values'] ?? null) ? $body['values'] : [];
        $page = $uid > 0 ? BackendUtility::getRecord('pages', $uid) : null;
        if (!\is_array($page) || !self::mayRead($uid)) {
            return new JsonResponse(['error' => 'access', 'message' => $m->label('error.access')], 403);
        }
        $editable = \Mignuti\Seo\Backend\MetaEditor::editableFields($page);
        $current = \Mignuti\Seo\Backend\MetaEditor::current($uid) ?? [];
        $changes = [];
        $errors = [];
        foreach ($values as $field => $value) {
            $field = (string) $field;
            if (!\array_key_exists($field, \Mignuti\Seo\Backend\MetaEditor::FIELDS) || !\in_array($field, \Mignuti\Seo\Backend\MetaEditor::availableFields(), true)) {
                continue;
            }
            $error = null;
            $new = \Mignuti\Seo\Backend\MetaEditor::normalize($field, $value, $error);
            if ($new === null) {
                $errors[$field] = $m->label('import.problem.tooLong', $m->label('field.' . $field), (string) \Mignuti\Seo\Backend\MetaEditor::maxLength($field));
                continue;
            }
            if ($new === (\Mignuti\Seo\Backend\MetaEditor::normalize($field, $current[$field] ?? '') ?? ($current[$field] ?? ''))) {
                continue;
            }
            if (!\in_array($field, $editable, true)) {
                $errors[$field] = $m->label('import.problem.readonly', $m->label('field.' . $field));
                continue;
            }
            $changes[$field] = $new;
        }
        if ($errors !== []) {
            return new JsonResponse(['error' => 'invalid', 'fields' => $errors, 'message' => implode(' ', $errors)], 422);
        }
        if ($changes !== []) {
            $log = \Mignuti\Seo\Backend\MetaEditor::save([$uid => $changes]);
            if ($log !== []) {
                return new JsonResponse(['error' => 'datahandler', 'message' => $m->label('edit.error.save') . ' ' . implode(' ', $log)], 422);
            }
        }
        $saved = \Mignuti\Seo\Backend\MetaEditor::current($uid) ?? [];
        $workspace = \Mignuti\Seo\Backend\MetaEditor::workspaceId() > 0;
        $run = GeneralUtility::makeInstance(PageAnalysis::class)->run($uid, $workspace ? $saved : [], !$workspace, true);
        $out = ['ok' => true, 'changed' => array_keys($changes), 'values' => $saved, 'workspace' => $workspace];
        if (!empty($run['skip'])) {
            $out += ['status' => 'skip', 'statusLabel' => $m->status('skip'), 'score' => null, 'issues' => [], 'moreIssues' => 0];
        } elseif (isset($run['result'])) {
            $issues = [];
            foreach ($m->checks($run['result']['checks']) as $c) {
                if ($c['status'] === 'bad' || $c['status'] === 'ok') {
                    $issues[] = ['status' => $c['status'], 'statusLabel' => $m->label('icon.' . $c['status']), 'text' => $c['title'] . ': ' . $c['text']];
                }
            }
            $out += [
                'status' => (string) $run['result']['status'],
                'statusLabel' => $m->status((string) $run['result']['status']),
                'score' => (int) $run['result']['score'],
                'issues' => \array_slice($issues, 0, 3),
                'moreIssues' => max(0, \count($issues) - 3),
                'analyzed' => $workspace ? '' : BackendUtility::datetime(time()),
            ];
        }
        $out['message'] = $changes === [] ? $m->label('edit.unchanged') : $m->label($workspace ? 'edit.savedWorkspace' : 'edit.saved', $out['statusLabel'] ?? '', isset($out['score']) ? (string) $out['score'] : '–');

        return new JsonResponse($out);
    }
    // mig-word169:end

    public static function formProtection(ServerRequestInterface $request): \TYPO3\CMS\Core\FormProtection\AbstractFormProtection
    {
        if (method_exists(\TYPO3\CMS\Core\FormProtection\FormProtectionFactory::class, 'createFromRequest')) {
            return GeneralUtility::getContainer()->get(\TYPO3\CMS\Core\FormProtection\FormProtectionFactory::class)->createFromRequest($request);
        }

        return \TYPO3\CMS\Core\FormProtection\FormProtectionFactory::get();
    }

    public static function mayRead(int $uid): bool
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication) {
            return false;
        }
        $record = BackendUtility::getRecord('pages', $uid, 'uid,pid,sys_language_uid,l10n_parent');
        if (!\is_array($record)) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        $default = (int) $record['sys_language_uid'] > 0 ? (int) $record['l10n_parent'] : $uid;

        return $user->check('tables_select', 'pages')
            && BackendUtility::readPageAccess($default, $user->getPagePermsClause(Permission::PAGE_SHOW)) !== false
            && $user->checkLanguageAccess((int) $record['sys_language_uid']);
    }

    /**
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    public static function present(array $analysis, Messages $m): array
    {
        if (isset($analysis['error'])) {
            return ['error' => $analysis['error'], 'message' => $m->label('error.' . $analysis['error'])];
        }
        $out = [
            'uid' => $analysis['uid'],
            'url' => $analysis['url'],
            'slugBase' => $analysis['slugBase'],
            'siteName' => $analysis['siteName'],
            'skip' => (bool) $analysis['skip'],
        ];
        if ($analysis['skip']) {
            return $out + ['status' => 'skip', 'statusLabel' => $m->label('status.skip'), 'note' => $m->label('note.skip.' . $analysis['reason'])];
        }
        $r = $analysis['result'];
        $groups = [];
        foreach ($m->checks($r['checks']) as $c) {
            $groups[$c['group']][] = $c;
        }
        $orderedGroups = [];
        foreach (\Mignuti\Seo\Analysis\Analyzer::GROUPS as $g) {
            if (isset($groups[$g])) {
                $orderedGroups[] = ['id' => $g, 'title' => $m->label('group.' . $g), 'checks' => $groups[$g]];
            }
        }
        $notes = [];
        if ($analysis['source'] === 'records') {
            $notes[] = $m->label('note.records', $analysis['fetchError']);
        } elseif ($analysis['source'] === 'frontend' && !$analysis['scopeFound']) {
            $notes[] = $m->label('note.scope', (string) ($analysis['settings']['contentSelector'] ?? 'main'));
        }

        return $out + [
            'status' => $r['status'],
            'statusLabel' => $m->status($r['status']),
            'score' => $r['score'],
            'summary' => $m->label('summary', $r['stats']['problems'], $r['stats']['improvements']),
            'groups' => $orderedGroups,
            'stats' => $r['stats'],
            'prefix' => $analysis['prefix'],
            'suffix' => $analysis['suffix'],
            'source' => $analysis['source'],
            'notes' => $notes,
        ];
    }
}
