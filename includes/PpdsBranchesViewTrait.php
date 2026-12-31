<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Place;
use Fisharebest\Webtrees\Tree;

trait PpdsBranchesViewTrait
{
    private function surnameOf(Individual $person, int|null $access_level = null): string
    {
        if ($access_level !== null) {
            foreach ($person->facts(['NAME'], false, $access_level, true) as $fact) {
                if (preg_match('/\n2 SURN\s+(.+)/', $fact->gedcom(), $match) === 1) {
                    return mb_strtoupper(trim($match[1]));
                }

                if (preg_match('/\/([^\/]+)\//', $fact->gedcom(), $match) === 1) {
                    return mb_strtoupper(trim($match[1]));
                }
            }

            return '';
        }

        $names   = $person->getAllNames();
        $primary = $person->getPrimaryName();

        return mb_strtoupper(trim((string) ($names[$primary]['surn'] ?? '')));
    }

    /**
     * « 8 | texte » : remerciements de la branche dont le père est Sosa 8 ;
     * une ligne sans numéro prolonge celle d'avant.
     *
     * @return array<int,string>
     */
    private function parseThanks(string $config): array
    {
        $notes   = [];
        $current = null;

        foreach ((array) preg_split('/\r\n|\r|\n/', $config) as $line) {
            $line = (string) $line;

            if (preg_match('/^\s*(\d+)(?:\s*-\s*\d+)?\s*\|\s*(.*)$/u', $line, $m) === 1) {
                $current         = (int) $m[1];
                $notes[$current] = trim($m[2]);
            } elseif ($current !== null && trim($line) !== '') {
                $notes[$current] .= "\n" . trim($line);
            }
        }

        return $notes;
    }

    /**
     * Aide de la configuration : quelle branche correspond à quel numéro.
     */
    private function branchesHelp(Tree $tree): string
    {
        try {
            $items = [];

            foreach ($this->sosaBranches($tree) as $branch) {
                $items[] = $branch['sosa'] . ' = ' . e($branch['label']);
            }

            return $items === [] ? '' : 'Numéros actuels : ' . implode(' ; ', $items) . '.';
        } catch (\Throwable) {
            return '';
        }
    }

    private function birthPlace(Individual $individual, int|null $access_level = null): string
    {
        if ($access_level === null) {
            return $individual->getBirthPlace()->fullName();
        }

        foreach ($individual->facts(Gedcom::BIRTH_EVENTS, false, $access_level) as $fact) {
            if (preg_match('/\n(?:2 PLAC|3 (?:ROMN|FONE|_HEB))\s+(.+)/', $fact->gedcom(), $match) === 1) {
                return (new Place($match[1], $individual->tree()))->fullName();
            }
        }

        return '';
    }

    private function birthYear(Individual $individual, int|null $access_level = null): string
    {
        if ($access_level === null) {
            return $individual->getBirthDate()->minimumDate()->format('%Y');
        }

        foreach ($individual->facts(Gedcom::BIRTH_EVENTS, false, $access_level, true) as $fact) {
            $date = $fact->date();

            if ($date->isOK()) {
                return $date->minimumDate()->format('%Y');
            }
        }

        return '';
    }

    /**
     * « lieu (vers année) », avec lien pour les connectés ; repli sur le lieu connu le plus ancien.
     */
    private function originText(?Individual $individual, ?Individual $fallback, int|null $access_level = null): string
    {
        if ($individual === null) {
            return '… <em>(ancêtre pas encore identifié)</em>';
        }

        $place = $this->birthPlace($individual, $access_level);
        $year  = $this->birthYear($individual, $access_level);

        if ($place !== '') {
            $text = $place;
        } elseif ($fallback !== null) {
            $text = $this->birthPlace($fallback, $access_level)
                . ' <span style="font-size:0.85em; color:#7a6a55;">(vers ' . $this->birthYear($fallback, $access_level)
                . ', lieu de naissance le plus ancien connu de la branche)</span>';
        } else {
            $text = 'lieu inconnu';
        }

        if ($place !== '' && $year !== '') {
            $text .= ' <span style="font-size:0.85em; color:#7a6a55;">(vers ' . $year . ')</span>';
        }

        if ($access_level !== null) {
            return $text;
        }

        return '<a href="' . e($individual->url()) . '">' . $text . '</a>';
    }

    /**
     * « (né(e) le 7 avril 2019) », précédé d'une espace ; vide si pas de date
     * (visiteur) : les parenthèses disparaissent alors aussi.
     */
    private function datePhrase(string $date, string $label): string
    {
        return $date === '' ? '' : ' (' . $label . ' le ' . $date . ')';
    }
}
