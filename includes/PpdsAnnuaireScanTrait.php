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

trait PpdsAnnuaireScanTrait
{
    /**
     * XREF de tous les ancêtres Sosa de la racine de l'arbre, y compris la racine.
     *
     * @return array<string,bool>
     */
    private function sosaXrefs(Tree $tree): array
    {
        // Racine : l'individu par défaut de l'arbre (PEDIGREE_ROOT_ID, même
        // convention que la carte, les lignées et l'éventail). Plus AUCUN
        // XREF codé en dur : si la préférence est vide ou invalide,
        // la liste est vide et le message d'erreur renvoie vers les
        // préférences de l'arbre.
        $root = $this->resolveRoot($tree)['person'];

        if ($root === null || !$root->canShow()) {
            return [];
        }

        $seen  = [];
        $queue = [$root];

        while ($queue !== []) {
            $individual = array_pop($queue);

            if (isset($seen[$individual->xref()])) {
                continue;
            }

            $seen[$individual->xref()] = true;

            foreach ($individual->childFamilies() as $family) {
                foreach ([$family->husband(), $family->wife()] as $parent) {
                    if ($parent !== null && $parent->canShow() && !isset($seen[$parent->xref()])) {
                        $queue[] = $parent;
                    }
                }
            }
        }

        return $seen;
    }

    /**
     * Critères demandés (cases à cocher du formulaire).
     * Par défaut (premier affichage) : tous les contrôles actifs.
     *
     * @param array<string,mixed> $params
     *
     * @return array<string,bool>
     */
    private function requestedCriteria(array $params): array
    {
        $defaults = [
            'birt_date'  => true,
            'birt_place' => true,
            'deat_date'  => true,
            'deat_place' => true,
            'marr'       => true,
            'buri'       => true,
            'fact_media' => true,
        ];

        // Premier affichage (formulaire non encore soumis) : tous les contrôles actifs.
        if (!array_key_exists('go', $params)) {
            return $defaults;
        }

        $requested = (array) ($params['criteria'] ?? []);
        $criteria  = [];

        foreach (array_keys($defaults) as $key) {
            $criteria[$key] = in_array($key, $requested, true);
        }

        return $criteria;
    }

    /**
     * Libellés des critères.
     *
     * @return array<string,string>
     */
    private function criteriaLabels(): array
    {
        return [
            'birt_date'  => I18N::translate('Date de naissance'),
            'birt_place' => I18N::translate('Lieu de naissance'),
            'deat_date'  => I18N::translate('Date de décès'),
            'deat_place' => I18N::translate('Lieu de décès'),
            'marr'       => I18N::translate('Mariage (époux avec famille)'),
            'buri'       => I18N::translate('Sépulture'),
            'fact_media' => I18N::translate('Média lié aux événements (actes)'),
        ];
    }

    /**
     * Libellés des sous-manques « média d'acte ».
     *
     * @return array<string,string>
     */
    private function factMediaLabels(): array
    {
        return [
            'birt_media' => I18N::translate('Média de l’acte : naissance'),
            'deat_media' => I18N::translate('Média de l’acte : décès'),
            'marr_media' => I18N::translate('Média de l’acte : mariage'),
            'buri_media' => I18N::translate('Média de l’acte : sépulture'),
        ];
    }

    /**
     * Parcourir l'arbre et construire les lignes du tableau.
     *
     * v0.8.2 : SANS AUCUN OBJET WEBTREES. Même la phase 2 lit uniquement la
     * base (individuals.i_gedcom, families.f_gedcom, link, name) : plus
     * d'instanciation d'Individual, plus de dates Carbon (le point le plus
     * lent), plus de displayImage (recherche de médias). Les dates sont
     * traduites du GEDCOM vers un texte français léger, les lieux sont la
     * valeur PLAC, les photos sont remplacées par une icône. Corrige
     * définitivement « Maximum execution time of 30 seconds exceeded »
     * (Free, PHP 30 s).
     *
     * Confidentialité : la page n'est accessible qu'aux visiteurs connectés,
     * qui sur cet arbre voient toutes les fiches (convention du site) ;
     * aucun contrôle canShow individuel n'est donc nécessaire ici.
     *
     * @param Tree                    $tree
     * @param array<string,bool>      $criteria
     * @param array<string,bool>|null $sosa_xrefs
     *
     * @return array{0: array<int,array<string,mixed>>, 1: array<string,int>, 2: int}
     */
    /* ---------------------------------------------------------------------
     * LECTURES SQL COMMUNES (scanTree + buildAnnuaire) — dédoublonnées v1.1.13
     * ------------------------------------------------------------------ */

    private function scanTree(Tree $tree, array $criteria, ?array $sosa_xrefs, string $scope, bool $show_all): array
    {
        $rows              = [];
        $counts            = array_fill_keys(array_keys($criteria), 0);
        $total_individuals = 0;

        $current_year = (int) date('Y');

        /* ---------------- Lectures SQL (tout en une passe) ---------------- */

        $xrefs_of = DB::table('individuals')->where('i_file', '=', $tree->id())->pluck('i_id');

        $families_of = [];
        foreach (DB::table('link')->where('l_file', '=', $tree->id())->where('l_type', '=', 'FAMS')->get(['l_from', 'l_to']) as $r) {
            $families_of[(string) $r->l_from][] = (string) $r->l_to;
        }

        /* ---------------- Petits utilitaires (chaînes pures) ---------------- */

        // Découpe un GEDCOM en blocs de niveau 1 : la méthode commune
        // level1Blocks() (dédoublonnée v1.1.13, elle existait aussi en closure ici).

        $months = [
            'JAN' => 'janv.', 'FEB' => 'févr.', 'MAR' => 'mars', 'APR' => 'avr.',
            'MAY' => 'mai', 'JUN' => 'juin', 'JUL' => 'juil.', 'AUG' => 'août',
            'SEP' => 'sept.', 'OCT' => 'oct.', 'NOV' => 'nov.', 'DEC' => 'déc.',
        ];

        // « 2 DATE BET 1840 AND 1850 » → « entre 1840 et 1850 » (texte léger,
        // équivalent raisonnable de Date::display() sans passer par Carbon).
        $date_text = static function (string $block) use ($months): string {
            if (preg_match('/^2 DATE (.+)$/m', $block, $m) !== 1) {
                return '';
            }

            $text = trim($m[1]);

            $text = preg_replace_callback('/\b(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\b/', static fn (array $x): string => $months[$x[1]], $text);
            $text = str_replace(
                ['ABT', 'EST', 'CAL', 'AFT', 'BEF', 'BET', 'AND', 'FROM', 'TO'],
                ['vers', 'vers', 'vers', 'après', 'avant', 'entre', 'et', 'de', 'à'],
                $text
            );

            return $text;
        };

        // Valeur du premier « 2 PLAC » du bloc (hiérarchie complète du lieu).
        $place_text = static function (string $block): string {
            return preg_match('/^2 PLAC (.+)$/m', $block, $m) === 1 ? trim($m[1]) : '';
        };

        /* ---------------- Parcours (chaînes pures, très rapide) ---------------- */

        $candidates = [];

        foreach ($xrefs_of as $xref) {
            $xref = (string) $xref;
            // Portée Sosa : ne garder que les ancêtres Sosa, ou au contraire les exclure.
            if ($sosa_xrefs !== null) {
                $is_sosa = isset($sosa_xrefs[$xref]);

                if ($scope === 'sosa' && !$is_sosa) {
                    continue;
                }

                if ($scope === 'other' && $is_sosa) {
                    continue;
                }
            }

            $person = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            $total_individuals++;

            $blocks = $this->level1Blocks($this->visibleFactsGedcom($person, ['BIRT', 'DEAT', 'BURI']));

            $birt_block = $blocks['BIRT'][0] ?? '';
            $deat_block = $blocks['DEAT'][0] ?? '';
            $buri_block = $blocks['BURI'][0] ?? '';

            $birt_date  = $birt_block !== '' && str_contains($birt_block, '2 DATE');
            $birt_place = str_contains($birt_block, '2 PLAC');
            $birt_media = str_contains($birt_block, '2 OBJE');

            $dead       = preg_match('/^1 DEAT Y\b/m', $deat_block) === 1 || str_contains($deat_block, '2 DATE');
            $deat_date  = str_contains($deat_block, '2 DATE');
            $deat_place = str_contains($deat_block, '2 PLAC');
            $deat_media = str_contains($deat_block, '2 OBJE');

            $buri_date  = str_contains($buri_block, '2 DATE');
            $buri_media = str_contains($buri_block, '2 OBJE');

            $birth_year = 0;
            if ($birt_date && preg_match('/(\d{4})/', $birt_block, $m) === 1) {
                $birth_year = (int) $m[1];
            }

            $presumed_dead = $dead || ($birth_year > 0 && $current_year - $birth_year > self::PRESUMED_DEAD_AGE);

            // Mariage : première famille ; date valide = bloc MARR avec 2 DATE.
            // Le média de mariage est celui du PREMIER bloc MARR trouvé
            // (même convention que les versions précédentes).
            $has_family   = false;
            $marr_date_ok = false;
            $marr_media   = false;
            $marriage_txt = '';

            foreach ($families_of[$xref] ?? [] as $f_xref) {
                $family = Registry::familyFactory()->make($f_xref, $tree);

                if (!$family instanceof Family || !$family->canShow()) {
                    continue;
                }

                $has_family = true;
                $mblock = $this->level1Blocks($this->visibleFactsGedcom($family, ['MARR']))['MARR'][0] ?? '';

                if ($mblock === '') {
                    continue;
                }

                if (!$marr_date_ok && !$marr_media) {
                    $marr_media = str_contains($mblock, '2 OBJE');
                }

                if (!$marr_date_ok && str_contains($mblock, '2 DATE')) {
                    $marr_date_ok = true;
                    $marriage_txt = $date_text($mblock);
                }
            }

            $missing = [];

            if ($criteria['birt_date'] && !$birt_date) {
                $missing[] = 'birt_date';
                $counts['birt_date']++;
            }

            if ($criteria['birt_place'] && !$birt_place) {
                $missing[] = 'birt_place';
                $counts['birt_place']++;
            }

            if ($criteria['deat_date'] && $presumed_dead && !$deat_date) {
                $missing[] = 'deat_date';
                $counts['deat_date']++;
            }

            if ($criteria['deat_place'] && $presumed_dead && !$deat_place) {
                $missing[] = 'deat_place';
                $counts['deat_place']++;
            }

            if ($criteria['marr'] && $has_family && !$marr_date_ok) {
                $missing[] = 'marr';
                $counts['marr']++;
            }

            if ($criteria['buri'] && $presumed_dead && !$buri_date) {
                $missing[] = 'buri';
                $counts['buri']++;
            }

            // Média d'acte : l'événement existe mais n'est pas documenté par un média.
            if ($criteria['fact_media']) {
                if ($birt_date && !$birt_media) {
                    $missing[] = 'birt_media';
                    $counts['fact_media']++;
                }

                if ($deat_date && !$deat_media) {
                    $missing[] = 'deat_media';
                    $counts['fact_media']++;
                }

                if ($marr_date_ok && !$marr_media) {
                    $missing[] = 'marr_media';
                    $counts['fact_media']++;
                }

                if ($buri_date && !$buri_media) {
                    $missing[] = 'buri_media';
                    $counts['fact_media']++;
                }
            }

            if ($missing === [] && !$show_all) {
                continue;
            }

            $nm = $this->nameData($person);

            $candidates[$xref] = [
                'full'    => $nm['full'] !== '' ? $nm['full'] : e($xref),
                'surn'    => $nm['surn'],
                'givn'    => $nm['givn'],
                'missing' => $missing,
                'fm'      => ['birt' => $birt_media, 'deat' => $deat_media, 'marr' => $marr_media, 'buri' => $buri_media],
                'bd'      => $date_text($birt_block),
                'bp'      => $place_text($birt_block),
                'dd'      => $date_text($deat_block),
                'dp'      => $place_text($deat_block),
                'bu'      => $date_text($buri_block),
                'mg'      => $marriage_txt,
            ];
        }

        // Tri par nom (surn puis givn), comme l'affichage.
        uasort($candidates, static function (array $a, array $b): int {
            $cmp = strcasecmp($a['surn'], $b['surn']);

            return $cmp !== 0 ? $cmp : strcasecmp($a['givn'], $b['givn']);
        });

        /* ---------------- Construction des lignes affichées ---------------- */

        $individual_url = $this->frontControllerPrefix() . '%2Ftree%2F' . rawurlencode($tree->name()) . '%2Findividual%2F';

        foreach ($candidates as $xref => $c) {
            $rows[] = [
                'xref'        => $xref,
                'url'         => $individual_url . rawurlencode($xref),
                'givn'        => $c['givn'],
                'surn'        => $c['surn'],
                // n_full contient déjà le HTML webtrees (spans NAME/SURN) :
                // sortie brute, comme getAllNames()['full'] auparavant.
                'full_name'   => $c['full'],
                // Colonne photo supprimée (v0.8.3) : la recherche du portrait
                // (displayImage + médias) était trop lente sur Free.
                'birth_date'  => $c['bd'],
                'birth_place' => $c['bp'],
                'death_date'  => $c['dd'],
                'death_place' => $c['dp'],
                'marriage'    => $c['mg'],
                'burial'      => $c['bu'],
                'fact_media'  => $c['fm'],
                'missing'     => $c['missing'],
            ];
        }

        return [$rows, $counts, $total_individuals];
    }
}
