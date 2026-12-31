<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

trait PpdsSosaTrait
{
    /**
     * Couleur d'une branche : fixe pour chaque numéro Sosa de 8 à 15,
     * identique sur la carte et dans le nuage de noms.
     */
    private function sosaColor(int $number): string
    {
        return self::SERIES_COLORS[($number - 8) % count(self::SERIES_COLORS)];
    }

    /**
     * Étoile de branche : ★ colorée, ou chaîne vide si pas de branche.
     */
    private function branchStar(string|null $color): string
    {
        return $color === null
            ? ''
            : '<span class="ppds-star" style="color:' . e($color) . '" title="Couleur de la branche (cf. carte de dispersion)">★</span>';
    }

    /**
     * Couleur de branche d'un ancêtre Sosa : la branche est le Sosa 8 à 15
     * dont il descend (4 bits de poids fort de son numéro).
     * Sosa 1 à 7 : pas de branche (null).
     */
    private function sosaBranchColor(int $number): string|null
    {
        if ($number < 8) {
            return null;
        }

        $bits    = strlen(decbin($number));
        $founder = $number >> ($bits - 4);

        return $this->sosaColor($founder);
    }

    /**
     * Lignée directe Sosa de l'arbre : xref => couleur de branche, pour les
     * ancêtres Sosa 8 et au-delà de la racine de l'arbre. Sert à ne mettre
     * l'étoile QUE sur la lignée directe dans les pages de descendants
     * (pas sur les collatéraux).
     *
     * @return array<string,string>
     */
    private function sosaLineColors(Tree $tree, int $generations = 20): array
    {
        static $cache = [];

        $key = $tree->id() . '|' . Auth::accessLevel($tree) . '|' . $generations;

        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $map   = [];
        $root  = $this->resolveRoot($tree)['person'];

        if ($root !== null) {
            $people = $this->sosaAncestors($root, $generations)['people'];

            foreach ($people as $number => $person) {
                // Sosa 1 à 7 : au-dessus du découpage en branches, ils sont
                // à la croisée de TOUTES les branches — étoile rouge sombre
                // (couleur des « Ancêtres Sosa » de la carte), par choix
                // utilisateur. Sosa 8+ : couleur de leur branche.
                $color = $number >= 8
                    ? $this->sosaBranchColor($number)
                    : self::SOSA_COLOR;

                if ($color !== null) {
                    $map[$person->xref()] = $color;
                }
            }
        }

        return $cache[$key] = $map;
    }

    /**
     * Carte xref → numéro Sosa des ancêtres de la racine de l'arbre
     * (cache statique par arbre et niveau d’accès : la barre latérale est rendue sur chaque
     * page de fiche, le calcul ne doit se faire qu'une fois par requête).
     */
    private function sosaNumbersOfRoot(Tree $tree): array
    {
        static $cache = [];

        $cache_key = $tree->id() . '|' . Auth::accessLevel($tree);

        if (isset($cache[$cache_key])) {
            return $cache[$cache_key];
        }

        $root = $this->resolveRoot($tree)['person'] ?? null;

        if ($root === null) {
            return $cache[$cache_key] = [];
        }

        $people = $this->sosaAncestors($root, 30)['people'] ?? [];

        $map = [];
        foreach ($people as $number => $person) {
            $map[$person->xref()] = $number;
        }

        return $cache[$cache_key] = $map;
    }

    /**
     * Les branches principales : un couple d'ancêtres par branche
     * (Sosa 8-9, 10-11, 12-13, 14-15), avec leurs patronymes et l'ancêtre
     * souche (lignée paternelle) qui sert de racine à l'arbre interactif.
     *
     * @return list<array{sosa:int,label:string,surn_m:string,surn_f:string,xref:string,note:string}>
     */
    private function sosaBranches(Tree $tree, int|null $access_level = null): array
    {
        $root = $this->resolveRoot($tree, '', $access_level)['person'];

        if ($root === null) {
            return [];
        }

        $people   = $this->sosaAncestors($root, 4, $access_level)['people'];
        $branches = [];

        for ($number = 8; $number <= 14; $number += 2) {
            $father = $people[$number] ?? null;
            $mother = $people[$number + 1] ?? null;

            if ($father === null && $mother === null) {
                continue;
            }

            $surn_m = $father !== null && $father->canShowName($access_level) ? $this->surnameOf($father, $access_level) : '';
            $surn_f = $mother !== null && $mother->canShowName($access_level) ? $this->surnameOf($mother, $access_level) : '';
            $label  = implode('-', array_filter([$surn_m, $surn_f], static fn (string $x): bool => $x !== ''));

            if ($label === '') {
                continue;
            }

            $anchor = $father ?? $mother;

            $branches[] = [
                'sosa'   => $number,
                'label'  => $label,
                'surn_m' => $surn_m,
                'surn_f' => $surn_f,
                'xref'   => $this->paternalFounder($anchor, $access_level)->xref(),
                'note'   => '',
            ];
        }

        return $branches;
    }

    private function branchMemberships(Tree $tree, int|null $access_level = null): array
    {
        static $cache = [];

        $cache_key = $tree->id() . '|' . ($access_level ?? Auth::accessLevel($tree));

        if (isset($cache[$cache_key])) {
            return $cache[$cache_key];
        }

        $memberships = [];

        foreach ($this->sosaBranches($tree, $access_level) as $branch) {
            $founder = Registry::individualFactory()->make($branch['xref'], $tree);

            if (!$founder instanceof Individual || !$founder->canShow($access_level) || !$founder->canShowName($access_level)) {
                continue;
            }

            $people = $this->descendants($founder, self::MAX_PEOPLE_PER_SERIES, $access_level);
            $people[$founder->xref()] = $founder;

            foreach ($people as $person) {
                $memberships[$person->xref()][] = [
                    'sosa'  => $branch['sosa'],
                    'label' => $branch['label'],
                    'color' => $this->sosaColor($branch['sosa']),
                ];
            }
        }

        return $cache[$cache_key] = $memberships;
    }

    /**
     * Le plus ancien individu portant ce patronyme et ce sexe, selon le niveau d’accès,
     * éventuellement parmi ceux dont le lieu de naissance est renseigné.
     */
    private function earliestAncestor(Tree $tree, string $surname, string $sex, bool $with_place, int|null $access_level = null): ?Individual
    {
        if ($surname === '') {
            return null;
        }

        $rows = DB::table('name AS n')
            ->join('individuals AS i', static function ($join): void {
                $join->on('n.n_file', '=', 'i.i_file')->on('n.n_id', '=', 'i.i_id');
            })
            ->join('dates AS d', static function ($join): void {
                $join->on('d.d_file', '=', 'i.i_file')
                     ->on('d.d_gid', '=', 'i.i_id');
            })
            ->where('n.n_file', '=', $tree->id())
            ->where('n.n_surn', '=', mb_strtoupper($surname))
            ->where('i.i_sex', '=', $sex)
            ->where('d.d_fact', '=', 'BIRT')
            ->where('d.d_julianday1', '>', 0)
            ->orderBy('d.d_julianday1')
            ->limit(300)
            ->select(['i.i_id AS xref', 'd.d_julianday1 AS jd'])
            ->get();

        $checked = [];

        foreach ($rows as $row) {
            $xref = (string) $row->xref;

            if (isset($checked[$xref])) {
                continue;
            }

            $checked[$xref] = true;
            $person         = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow($access_level) || !$person->canShowName($access_level)) {
                continue;
            }

            if ($access_level === null) {
                if (!$person->getBirthDate()->isOK()) {
                    continue;
                }
            } elseif ($this->birthYear($person, $access_level) === '') {
                continue;
            }

            if ($with_place) {
                $birth_place = $access_level === null
                    ? $person->getBirthPlace()->fullName()
                    : $this->birthPlace($person, $access_level);

                if ($birth_place === '') {
                    continue;
                }
            }

            return $person;
        }

        return null;
    }

    /**
     * Ancêtres numérotés Sosa-Stradonitz, par parcours en largeur
     * (efficace même pour 31 générations : seuls les ancêtres existants sont visités).
     *
     * Père = n × 2, mère = n × 2 + 1. Premier couple parental retourné par webtrees.
     *
     * @return array{people: array<int,Individual>, ambiguous: list<string>}
     */
    private function sosaAncestors(Individual $root, int $generations, int|null $access_level = null): array
    {
        if (!$root->canShow($access_level) || !$root->canShowName($access_level)) {
            return ['people' => [], 'ambiguous' => []];
        }

        $generations = max(1, min(31, $generations));
        $limit       = (2 ** $generations) - 1;

        $people    = [1 => $root];
        $ambiguous = [];
        $queue     = [1];
        $cursor    = 0;

        while ($cursor < count($queue) && count($people) < self::MAX_ANCESTORS) {
            $number = $queue[$cursor++];
            $person = $people[$number];

            if ($number * 2 > $limit) {
                continue;
            }

            $first_family = null;
            $family_count = 0;

            foreach ($person->childFamilies($access_level) as $family) {
                if (!$family->canShow($access_level) || !$family->canShowName($access_level)) {
                    continue;
                }

                $family_count++;
                $first_family ??= $family;
            }

            if ($family_count > 1 && $number < 8) {
                $ambiguous[] = 'Sosa ' . $number . ' (' . $person->xref() . ')';
            }

            if ($first_family === null) {
                continue;
            }

            $father = $first_family->husband($access_level);
            $mother = $first_family->wife($access_level);

            if ($father instanceof Individual && $father->canShow($access_level) && $father->canShowName($access_level)) {
                $people[$number * 2] = $father;
                $queue[]             = $number * 2;
            }

            if ($mother instanceof Individual && $mother->canShow($access_level) && $mother->canShowName($access_level)) {
                $people[$number * 2 + 1] = $mother;
                $queue[]                 = $number * 2 + 1;
            }
        }

        return ['people' => $people, 'ambiguous' => $ambiguous];
    }

    /**
     * Ancêtre souche d'une branche : on remonte la lignée paternelle
     * (père, père du père, …) jusqu'à la personne sans père connu.
     */
    private function paternalFounder(Individual $person, int|null $access_level = null): Individual
    {
        $visited = [$person->xref() => true];

        while (count($visited) < self::MAX_ANCESTORS) {
            $father = null;

            foreach ($person->childFamilies($access_level) as $family) {
                if (!$family->canShow($access_level) || !$family->canShowName($access_level)) {
                    continue;
                }

                $husband = $family->husband($access_level);

                if ($husband instanceof Individual && $husband->canShow($access_level) && $husband->canShowName($access_level)) {
                    $father = $husband;
                    break;
                }
            }

            if ($father === null || isset($visited[$father->xref()])) {
                break;
            }

            $visited[$father->xref()] = true;
            $person                   = $father;
        }

        return $person;
    }

    /**
     * Descendants d'un individu (lui-même exclu), parcours en largeur.
     *
     * @return array<string,Individual>
     */
    private function descendants(Individual $root, int $maximum, int|null $access_level = null): array
    {
        if (!$root->canShow($access_level) || !$root->canShowName($access_level)) {
            return [];
        }

        $queue       = [$root];
        $visited     = [$root->xref() => true];
        $descendants = [];

        while ($queue !== [] && count($descendants) < $maximum) {
            /** @var Individual $person */
            $person = array_shift($queue);

            foreach ($person->spouseFamilies($access_level) as $family) {
                if (!$family->canShow($access_level) || !$family->canShowName($access_level)) {
                    continue;
                }

                foreach ($family->children($access_level) as $child) {
                    if (!$child instanceof Individual || !$child->canShow($access_level) || !$child->canShowName($access_level)) {
                        continue;
                    }

                    $xref = $child->xref();

                    if (isset($visited[$xref])) {
                        continue;
                    }

                    $visited[$xref]     = true;
                    $descendants[$xref] = $child;

                    if (count($descendants) >= $maximum) {
                        break 2;
                    }

                    $queue[] = $child;
                }
            }
        }

        return $descendants;
    }
}
