<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tree;

trait PpdsBranchesViewTrait
{
    private function surnameOf(Individual $person): string
    {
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

    /**
     * « lieu (vers année) » avec lien vers la fiche ; repli sur le lieu connu le plus ancien.
     */
    private function originText(?Individual $individual, ?Individual $fallback): string
    {
        if ($individual === null) {
            return '… <em>(ancêtre pas encore identifié)</em>';
        }

        $place = $individual->getBirthPlace()->fullName();
        $year  = $individual->getBirthDate()->minimumDate()->format('%Y');

        if ($place !== '') {
            $text = $place;
        } elseif ($fallback !== null) {
            $text = $fallback->getBirthPlace()->fullName()
                . ' <span style="font-size:0.85em; color:#7a6a55;">(vers ' . $fallback->getBirthDate()->minimumDate()->format('%Y')
                . ', lieu de naissance le plus ancien connu de la branche)</span>';
        } else {
            $text = 'lieu inconnu';
        }

        if ($place !== '' && $year !== '') {
            $text .= ' <span style="font-size:0.85em; color:#7a6a55;">(vers ' . $year . ')</span>';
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
