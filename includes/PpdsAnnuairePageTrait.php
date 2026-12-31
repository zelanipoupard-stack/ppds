<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Http\Exceptions\HttpAccessDeniedException;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Http\RequestHandlers\LoginPage;
use Fisharebest\Webtrees\Http\RequestHandlers\IndividualPage;
use Fisharebest\ExtCalendar\GregorianCalendar;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Media;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\AncestorsChartModule;
use Fisharebest\Webtrees\Module\DescendantsChartModule;
use Fisharebest\Webtrees\Module\FamilyListModule;
use Fisharebest\Webtrees\Module\IndividualListModule;
use Fisharebest\Webtrees\Module\ModuleBlockInterface;
use Fisharebest\Webtrees\Module\ModuleBlockTrait;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Module\ModuleFooterInterface;
use Fisharebest\Webtrees\Module\ModuleThemeInterface;
use Fisharebest\Webtrees\Module\ModuleFooterTrait;
use Fisharebest\Webtrees\Module\ModuleGlobalInterface;
use Fisharebest\Webtrees\Module\ModuleGlobalTrait;
use Fisharebest\Webtrees\Module\ModuleMenuInterface;
use Fisharebest\Webtrees\Module\ModuleMenuTrait;
use Fisharebest\Webtrees\Module\ModuleSidebarInterface;
use Fisharebest\Webtrees\Module\ModuleTabInterface;
use Fisharebest\Webtrees\Module\ModuleTabTrait;
use Fisharebest\Webtrees\Module\MinimalTheme;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Site;
use Fisharebest\Webtrees\PlaceLocation;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Statistics;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

trait PpdsAnnuairePageTrait
{
    /* ---------------------------------------------------------------------
     * ANNUAIRE (v0.9.0) — coordonnées des personnes vivantes
     * ------------------------------------------------------------------ */

    /**
     * Page « Annuaire » (accès direct, menu).
     */
    public function getAnnuaireAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->annuairePage($request, (array) $request->getQueryParams());
    }

    /**
     * Page « Annuaire » (soumission du formulaire de mode). POST : la query
     * de l'action (route=...) est conservée, jeton CSRF requis.
     *
     * le POST peut aussi porter l'enregistrement des coordonnées
     * d'une fiche (champ ppds_contact_save) — voir saveContact().
     */
    public function postAnnuaireAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->annuairePage($request, (array) $request->getParsedBody());
    }

    /**
     * Construction de la page (commune GET/POST).
     *
     * Modes :
     *  - 'person'  : annuaire, une ligne par personne vivante avec coordonnées ;
     *  - 'couple'  : une ligne par couple (les deux époux vivants et joints) ;
     *  - 'missing' : personnes vivantes SANS coordonnées, à relancer.
     *
     * Les enfants de moins de ANNUAIRE_MIN_AGE ans ne sont jamais listés.
     *
     * @param array<string,mixed> $params
     */
    private function annuairePage(ServerRequestInterface $request, array $params): ResponseInterface
    {
        if (!Auth::check()) {
            $tree = $request->getAttribute('tree');

            return redirect($this->ppdsUrl($tree instanceof Tree ? '/login/' . $tree->name() : '/login'));
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        if (!$tree instanceof Tree) {
            throw new HttpNotFoundException('Arbre introuvable');
        }

        // enregistrement des coordonnées d'une fiche (formulaire
        // d'édition de l'annuaire) — puis retour à la page d'annuaire.
        if (isset($params['ppds_contact_save'])) {
            return $this->saveContact($request, $tree, $params);
        }

        $mode = (string) ($params['mode'] ?? 'person');

        if (!in_array($mode, ['person', 'couple', 'missing'], true)) {
            $mode = 'person';
        }

        [$rows, $total] = $this->buildAnnuaire($tree, $mode);

        $this->layout = 'layouts/default';

        return $this->viewResponse($this->name() . '::annuaire', [
            'title'       => I18N::translate('Annuaire'),
            'tree'        => $tree,
            'module'      => $this->name(),
            'action'      => self::ACTION_ANNUAIRE,
            'form_action' => (string) $request->getUri(),
            'mode'        => $mode,
            'rows'        => $rows,
            'total'       => $total,
            'min_age'     => self::ANNUAIRE_MIN_AGE,
        ]);
    }

    /**
     * Découpe un GEDCOM en blocs de niveau 1 : balise => liste des blocs.
     *
     * @return array<string,list<string>>
     */
    private function level1Blocks(string $gedcom): array
    {
        $out = [];
        $tag = null;
        $buf = [];

        foreach (explode("\n", str_replace("\r", '', $gedcom)) as $line) {
            if (preg_match('/^1 (\w+)/', $line, $m) === 1) {
                if ($tag !== null) {
                    $out[$tag][] = implode("\n", $buf);
                }
                $tag = $m[1];
                $buf = [$line];
            } elseif ($tag !== null) {
                $buf[] = $line;
            }
        }

        if ($tag !== null) {
            $out[$tag][] = implode("\n", $buf);
        }

        return $out;
    }

    private function nameData(Individual $person): array
    {
        $names = $person->getAllNames();
        $primary = $person->getPrimaryName();

        return [
            'full' => $person->fullName(),
            'surn' => (string) ($names[$primary]['surn'] ?? ''),
            'givn' => (string) ($names[$primary]['givn'] ?? ''),
        ];
    }

    private function visibleFactsGedcom(GedcomRecord $record, array $tags): string
    {
        $gedcom = '';

        foreach ($record->facts($tags) as $fact) {
            if ($fact->canShow()) {
                $gedcom .= "\n" . $this->ppdsPrivatizeFactGedcom($fact);
            }
        }

        return $gedcom;
    }

    /**
     * Une personne est-elle vivante ? (pas de décès, ni naissance de plus de
     * MAX_LIVING_AGE ans — même convention que le reste du site.)
     * Retourne aussi son âge approché (-1 si inconnu).
     *
     * @return array{living:bool, age:int}
     */
    private function livingStatus(string $gedcom, int $current_year): array
    {
        $blocks = $this->level1Blocks($gedcom);

        $deat_block = $blocks['DEAT'][0] ?? '';

        if (preg_match('/^1 DEAT Y\b/m', $deat_block) === 1 || str_contains($deat_block, '2 DATE')) {
            return ['living' => false, 'age' => -1];
        }

        $birt_block = $blocks['BIRT'][0] ?? '';
        $age        = -1;

        if ($birt_block !== '' && preg_match('/(\d{4})/', $birt_block, $m) === 1) {
            $age = $current_year - (int) $m[1];

            if ($age > self::MAX_LIVING_AGE) {
                return ['living' => false, 'age' => $age];
            }
        }

        return ['living' => true, 'age' => $age];
    }
}
