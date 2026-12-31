<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\I18N;
use Fisharebest\ExtCalendar\GregorianCalendar;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Media;
use Fisharebest\Webtrees\Module\FamilyListModule;
use Fisharebest\Webtrees\Module\IndividualListModule;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

trait PpdsMissingTrait
{
    /**
     * Page « Renseignements manquants » (accès direct, menu).
     */
    public function getMissingAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->missingPage($request, (array) $request->getQueryParams());
    }

    /**
     * Page « Renseignements manquants » (soumission du formulaire de filtres).
     * Le formulaire est en POST : la query de l'action (route=...) est conservée,
     * et le jeton CSRF de webtrees est requis.
     */
    public function postMissingAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->missingPage($request, (array) $request->getParsedBody());
    }

    /**
     * Construction de la page (commune GET/POST).
     *
     * @param array<string,mixed> $params
     */
    private function missingPage(ServerRequestInterface $request, array $params): ResponseInterface
    {
        if (!Auth::check()) {
            $tree = $request->getAttribute('tree');

            return redirect($this->ppdsUrl($tree instanceof Tree ? '/login/' . $tree->name() : '/login'));
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        // NB : ne pas écraser $params par getQueryParams() — c'est lui qui
        // contient les critères (GET : query ; POST : corps du formulaire).

        $criteria = $this->requestedCriteria($params);

        // Portée : tous les individus, ancêtres Sosa de la racine, ou les autres.
        $requested_scope = (string) ($params['scope'] ?? 'all');
        $scope           = in_array($requested_scope, ['all', 'sosa', 'other'], true) ? $requested_scope : 'all';

        // Option : afficher aussi les individus sans aucun manque.
        $show_all = ($params['show_all'] ?? '') === '1';

        $sosa_xrefs = null;

        if ($scope === 'sosa' || $scope === 'other') {
            $sosa_xrefs = $this->sosaXrefs($tree);
        }

        [$rows, $counts, $total_individuals] = $this->scanTree($tree, $criteria, $sosa_xrefs, $scope, $show_all);

        $this->layout = 'layouts/default';

        return $this->viewResponse($this->name() . '::missing', [
            'title'             => I18N::translate('Renseignements manquants'),
            'tree'              => $tree,
            'module'            => $this->name(),
            'action'            => self::ACTION,
            // Le formulaire est en POST : l'URL courante (avec route=...) est
            // conservée telle quelle, la query n'est pas remplacée.
            'form_action'       => (string) $request->getUri(),
            'criteria'          => $criteria,
            'criteria_labels'   => $this->criteriaLabels(),
            'media_labels'      => $this->factMediaLabels(),
            'scope'             => $scope,
            'show_all'          => $show_all,
            'rows'              => $rows,
            'counts'            => $counts,
            'total_individuals' => $total_individuals,
        ]);
    }

    /* ---------------------------------------------------------------------
     * BLOC
     * ------------------------------------------------------------------ */

    /* ---------------------------------------------------------------------
     * REPÉRAGE DES INDIVIDUS DOCUMENTÉS
     * ------------------------------------------------------------------ */

    /**
     * Vrai si au moins une citation SOUR visible est présente sur l'individu
     * ou sur l'un de ses faits/événements.
     * Les notes et médias seuls ne sont pas considérés comme des sources.
     */
    private function hasSourceCitation(Individual $individual): bool
    {
        if ($this->ppdsRecordHasSource($individual)) {
            return true;
        }

        foreach ($individual->spouseFamilies() as $family) {
            if ($this->ppdsRecordHasSource($family)) {
                return true;
            }
        }

        return false;
    }

    /** Petit indicateur placé immédiatement devant le nom de l'individu. */
    private function sourceIndicatorHtml(Individual $individual): string
    {
        if ($this->hasSourceCitation($individual)) {
            return '<span class="ppds-source-indicator ppds-source-indicator-yes" title="Individu sourcé : au moins une citation de source est présente" aria-label="Individu sourcé">●</span>';
        }

        return '<span class="ppds-source-indicator ppds-source-indicator-no" title="Individu non sourcé : aucune citation de source détectée" aria-label="Individu non sourcé">○</span>';
    }

    /** Badge documentaire réutilisable dans les panneaux PPDS. */
    private function sourceStatusHtml(Individual $individual): string
    {
        if ($this->hasSourceCitation($individual)) {
            return '<span class="ppds-source-badge ppds-source-yes" style="display:inline-block;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:bold;color:#176b35;background:#e5f4e9;border:1px solid #9acdaa;" title="Au moins une citation de source est présente dans le GEDCOM">✓ SOURCÉ</span>';
        }

        return '<span class="ppds-source-badge ppds-source-no" style="display:inline-block;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:bold;color:#766b5f;background:#f3eee7;border:1px solid #d8cbb9;" title="Aucune citation de source détectée dans le GEDCOM">○ NON SOURCÉ</span>';
    }

    /**
     * Date complète de la naissance (ou du décès) la plus récente visible
     * de l'arbre. Recherche dans la table des dates, sans lire tous les individus.
     */
    private function latestEventDate(Tree $tree, string $tag): string
    {
        // Confidentialité : pour un visiteur, webtrees masque les personnes
        // vivantes ; la dernière date « visible » ne serait pas la vraie dernière
        // et ne correspondrait pas au nom affiché. Aucune date n'est donc envoyée
        // aux visiteurs.
        if (!Auth::check()) {
            return '';
        }

        $candidates = DB::table('dates')
            ->where('d_file', '=', $tree->id())
            ->where('d_fact', '=', $tag)
            ->orderBy('d_julianday2', 'desc')
            ->limit(60)
            ->pluck('d_gid');

        $checked = [];

        foreach ($candidates as $xref) {
            $xref = (string) $xref;

            if (isset($checked[$xref])) {
                continue;
            }

            $checked[$xref] = true;
            $person         = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            foreach ($person->facts([$tag]) as $fact) {
                if ($fact->canShow() && $fact->date()->isOK()) {
                    return $fact->date()->display();
                }
            }
        }

        return '';
    }

    /**
     * Carte « record vivant » : la personne la plus âgée encore vivante du sexe donné.
     *
     * Le nom, l'âge et le lien ne sont calculés ni envoyés qu'aux membres connectés ;
     * un visiteur ne reçoit que le titre et le message de confidentialité.
     * Contenu seul : la boîte (fond, liseré) est fournie par la cellule .rec-f / .rec-m.
     */
    private function livingRecord(Tree $tree, string $sex): string
    {
        $title = $sex === 'F' ? '👩 La doyenne vivante' : '👴 Record masculin vivant';

        $confidential = '<div class="rec-titre">' . $title . '</div>'
            . '<strong>Cette information est confidentielle et ne peut pas être affichée.</strong>';

        if (!Auth::check()) {
            return $confidential;
        }

        $today  = (new GregorianCalendar())->ymdToJd((int) date('Y'), (int) date('n'), (int) date('j'));
        $cutoff = (int) floor($today - self::MAX_LIVING_AGE * 365.25);

        // Naissances les plus anciennes d'abord, parmi les personnes nées depuis
        // moins de MAX_LIVING_AGE ans ; la première sans décès enregistré est la
        // plus âgée. Seules les personnes et naissances visibles sont affichées.
        for ($offset = 0; $offset < 5000; $offset += 500) {
            $rows = DB::table('dates')
                ->join('individuals', static function ($join): void {
                    $join->on('d_gid', '=', 'i_id')->on('d_file', '=', 'i_file');
                })
                ->where('d_file', '=', $tree->id())
                ->where('d_fact', '=', 'BIRT')
                ->where('i_sex', '=', $sex)
                ->where('d_julianday1', '>=', $cutoff)
                ->where('d_julianday1', '>', 0)
                ->orderBy('d_julianday1')
                ->offset($offset)
                ->limit(500)
                ->select(['i_id AS xref', 'd_julianday1 AS jd'])
                ->get();

            if ($rows->isEmpty()) {
                return '';
            }

            foreach ($rows as $row) {
                $person = Registry::individualFactory()->make((string) $row->xref, $tree);

                if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                    continue;
                }

                $birth_fact = $person->facts(['BIRT'])->first(
                    static fn (Fact $fact): bool => $fact->canShow()
                        && $fact->date()->isOK()
                        && $fact->date()->minimumJulianDay() === (int) $row->jd
                );

                if ($birth_fact === null) {
                    continue;
                }

                if (count($person->facts(['DEAT'], false, Auth::PRIV_HIDE)) > 0) {
                    continue;
                }

                $age = (int) floor(($today - $birth_fact->date()->minimumJulianDay()) / 365.25);

                return '<div class="rec-age">' . $age . ' ans</div>'
                    . '<div class="rec-titre">' . $title . '</div>'
                    . '<strong><a href="' . e($person->url()) . '">' . $person->fullName() . '</a></strong>';
            }
        }

        return '';
    }

    /**
     * Média (acte, photo) rattaché à la naissance la plus ancienne visible de l'arbre.
     */
    private function birthMediaHtml(Tree $tree): string
    {
        $candidates = DB::table('dates')
            ->where('d_file', '=', $tree->id())
            ->where('d_fact', '=', 'BIRT')
            ->where('d_julianday1', '>', 0)
            ->orderBy('d_julianday1')
            ->limit(60)
            ->pluck('d_gid');

        $checked = [];

        foreach ($candidates as $xref) {
            $xref = (string) $xref;

            if (isset($checked[$xref])) {
                continue;
            }

            $checked[$xref] = true;
            $person         = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            // La naissance la plus ancienne visible : on s'arrête sur elle.
            foreach ($person->facts(['BIRT']) as $fact) {
                if (!$fact->canShow()) {
                    continue;
                }

                preg_match_all('/(?:^|\n)2 OBJE @([^@\n]+)@/', $this->ppdsPrivatizeFactGedcom($fact), $matches);

                foreach ($matches[1] ?? [] as $media_xref) {
                    $media = Registry::mediaFactory()->make($media_xref, $tree);

                    if (!$media instanceof Media || !$media->canShow()) {
                        continue;
                    }

                    $file = method_exists($media, 'firstImageFile') ? $media->firstImageFile() : null;

                    if ($file === null) {
                        foreach ($media->mediaFiles() as $candidate) {
                            if (!method_exists($candidate, 'isImage') || $candidate->isImage()) {
                                $file = $candidate;
                                break;
                            }
                        }
                    }

                    if ($file === null) {
                        continue;
                    }

                    $title = trim((string) preg_replace('/\s+/', ' ', strip_tags($media->fullName())));

                    return '<a href="' . e($media->url()) . '" target="_blank" rel="noopener"'
                        . ' title="Voir le média sur la fiche de ' . e(strip_tags($person->fullName())) . '">'
                        . '<img src="' . e($file->imageUrl(520, 400, 'contain')) . '" alt="' . e($title) . '" loading="lazy"'
                        . ' style="max-width:100%; height:auto; max-height:420px; margin-top:16px; border-radius:10px;'
                        . ' border:1px solid #f8bbd0; box-shadow:0 2px 10px rgba(0,0,0,0.10); background:#fff;"></a>'
                        . '<div style="font-size:0.85em; color:#8a7a68; margin-top:6px;">📄 ' . e($title) . '</div>';
                }
            }

            return '';
        }

        return '';
    }

    /**
     * « Aujourd'hui, c'est X génération(s) sur notre arbre qui compte
     * N personne(s) réparties en M famille(s). » — les visiteurs voient
     * uniquement le nombre global de générations ; les membres conservent
     * les compteurs et les liens ; pluriels gérés.
     */
    private function statsLine(Tree $tree): string
    {
        if (!Auth::check()) {
            $generations = $this->treeGenerations($tree, true);

            if ($generations < 1) {
                return '';
            }

            return 'Aujourd’hui, c’est '
                . I18N::plural('%s génération', '%s générations', $generations)
                . ' sur notre arbre.';
        }

        $individuals = count($this->ppdsVisibleRecords($tree, 'individual'));
        $families    = count($this->ppdsVisibleRecords($tree, 'family'));

        if ($individuals < 1) {
            return '';
        }

        $generations = $this->treeGenerations($tree);

        $individuals_url = route(IndividualListModule::class, ['tree' => $tree->name(), 'show_all' => 'yes', 'show_marnm' => '']);
        $families_url    = route(FamilyListModule::class, ['tree' => $tree->name(), 'show_all' => 'yes', 'show_marnm' => '']);

        return 'Aujourd’hui, c’est '
            . I18N::plural('%s génération', '%s générations', $generations)
            . ' sur notre arbre qui compte '
            . '<a href="' . e($individuals_url) . '" title="Voir la liste des personnes (à ce jour)" style="color:#1a5fb4; text-decoration:underline;">'
            . '<strong>' . I18N::plural('%s personne', '%s personnes', $individuals) . '</strong></a>'
            . ' réparties en '
            . '<a href="' . e($families_url) . '" title="Voir la liste des familles (à ce jour)" style="color:#1a5fb4; text-decoration:underline;">'
            . '<strong>' . I18N::plural('%s famille', '%s familles', $families) . '</strong></a>.';
    }

    private function treeGenerations(Tree $tree, bool $all_records = false): int
    {
        $access_level = $all_records ? Auth::PRIV_HIDE : null;
        $individuals  = $this->ppdsVisibleRecords($tree, 'individual', $access_level);
        $children     = array_fill_keys(array_keys($individuals), []);

        foreach ($this->ppdsVisibleRecords($tree, 'family', $access_level) as $family) {
            $family_children = $family->children($access_level);

            foreach ($family->spouses($access_level) as $parent) {
                $parent_xref = $parent->xref();

                if (!isset($individuals[$parent_xref])) {
                    continue;
                }

                foreach ($family_children as $child) {
                    $child_xref = $child->xref();

                    if ($child_xref === $parent_xref || !isset($individuals[$child_xref])) {
                        continue;
                    }

                    $children[$parent_xref][$child_xref] = true;
                }
            }
        }

        $depths   = [];
        $visiting = [];

        $depth = function (string $xref) use (&$depth, &$depths, &$visiting, $children): int {
            if (isset($depths[$xref])) {
                return $depths[$xref];
            }

            if (isset($visiting[$xref])) {
                return 0;
            }

            $visiting[$xref] = true;
            $longest         = 0;

            foreach (array_keys($children[$xref]) as $child_xref) {
                $longest = max($longest, $depth((string) $child_xref));
            }

            unset($visiting[$xref]);

            return $depths[$xref] = $longest + 1;
        };

        $generations = 0;

        foreach (array_keys($individuals) as $xref) {
            $generations = max($generations, $depth((string) $xref));
        }

        return $generations;
    }

    /**
     * « La plus grande ramification » : toutes les familles ex æquo au nombre
     * maximal d'enfants. Les familles en double (même couple) ne comptent
     * qu'une fois.
     */
    private function largestFamiliesLine(Tree $tree): string
    {
        $families = $this->ppdsVisibleRecords($tree, 'family');
        $counts = [];

        foreach ($families as $family) {
            $children = 0;

            foreach ($family->children() as $child) {
                if ($child instanceof Individual && $child->canShow() && $child->canShowName()) {
                    $children++;
                }
            }

            if ($children > 0) {
                $counts[(string) $family->xref()] = $children;
            }
        }

        if ($counts === []) {
            return '';
        }

        $max = max($counts);

        if ($max < 1) {
            return '';
        }

        $lines = [];
        $seen  = [];

        foreach (array_keys(array_filter($counts, static fn (int $n): bool => $n === $max)) as $xref) {
            $family = $families[$xref] ?? null;

            if (!$family instanceof Family || !$family->canShow() || !$family->canShowName()) {
                continue;
            }

            $husband = $family->husband();
            $wife    = $family->wife();
            $couple  = ($husband instanceof Individual || $wife instanceof Individual)
                ? ($husband?->xref() ?? '') . '|' . ($wife?->xref() ?? '')
                : $family->xref();

            if (isset($seen[$couple])) {
                continue;
            }

            $seen[$couple] = true;

            $name = strip_tags((string) preg_replace('/></', '> <', $family->fullName()));
            $name = str_replace('++', '', $name);
            $name = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            $lines[] = '&bull; <a href="' . e($family->url()) . '" style="color:inherit; text-decoration:underline;"><strong>' . e($name) . '</strong></a>';
        }

        if ($lines === []) {
            return '';
        }

        $intro = count($lines) === 1
            ? 'Bravo à la famille :'
            : 'Bravo aux ' . I18N::number(count($lines)) . ' familles :';

        return '🌿 <strong>La plus grande ramification : ' . I18N::number($max) . ' enfants !</strong><br>'
            . $intro . '<br>' . implode('<br>', $lines) . '.';
    }
}
