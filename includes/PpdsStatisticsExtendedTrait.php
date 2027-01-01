<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\I18N;

trait PpdsStatisticsExtendedTrait
{
    private function ppdsStatisticsExtendedRecords(array $individuals, array $families): array
    {
        if ($individuals === [] && $families === []) {
            return array_fill_keys(['demography', 'family', 'geography', 'calendar', 'names', 'professions', 'curiosities', 'quality'], []);
        }

        return [
            'demography' => $this->ppdsStatisticsExtendedDemography($individuals, $families),
            'family' => $this->ppdsStatisticsExtendedFamily($individuals, $families),
            'geography' => $this->ppdsStatisticsExtendedGeography($individuals, $families),
            'calendar' => $this->ppdsStatisticsExtendedCalendar($individuals, $families),
            'names' => $this->ppdsStatisticsExtendedNames($individuals),
            'professions' => $this->ppdsStatisticsExtendedProfessions($individuals, $families),
            'curiosities' => $this->ppdsStatisticsExtendedCuriosities($individuals, $families),
            'quality' => $this->ppdsStatisticsExtendedQuality(),
        ];
    }

    private function ppdsStatisticsExtendedYear(?Date $date): ?int
    {
        if ($date === null || !$date->isOK()) {
            return null;
        }

        $year = $date->gregorianYear();

        return $year > 0 ? $year : null;
    }

    private function ppdsStatisticsExtendedAge(?Date $birth, ?Date $death): ?float
    {
        $birth_day = $this->ppdsStatisticsExactDay($birth);
        $death_day = $this->ppdsStatisticsExactDay($death);

        if ($birth_day !== null && $death_day !== null) {
            return ($death_day - $birth_day) / 365.25;
        }

        $birth_year = $this->ppdsStatisticsExtendedYear($birth);
        $death_year = $this->ppdsStatisticsExtendedYear($death);

        if ($birth_year !== null && $death_year !== null && $death_year >= $birth_year) {
            return (float) ($death_year - $birth_year);
        }

        return null;
    }

    private function ppdsStatisticsExtendedAverage(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }

    private function ppdsStatisticsExtendedNumber(?float $value, int $decimals = 1): string
    {
        return $value === null ? '—' : I18N::number($value, $decimals);
    }

    private function ppdsStatisticsExtendedMissing(string $label, string $detail): array
    {
        return $this->ppdsStatisticsMetric($label, null, '', $detail);
    }

    private function ppdsStatisticsExtendedDemography(array $individuals, array $families): array
    {
        $by_century = [];
        $age_groups = array_fill(0, 9, 0);
        $deaths = 0;
        $infant = 0;
        $marriage_ages = ['M' => [], 'F' => [], 'U' => [], 'all' => []];
        $early = [];
        $late = [];
        $children_counts = [];
        $intervals = [];
        $multiple_eligible = 0;
        $multiple_families = 0;
        $old_total = 0;
        $old_infant = 0;
        $recent_total = 0;
        $recent_infant = 0;
        $union_counts = [];

        foreach ($individuals as $person) {
            $birth_year = $this->ppdsStatisticsExtendedYear($person['birth'] ?? null);
            $age = $this->ppdsStatisticsExtendedAge($person['birth'] ?? null, $person['death'] ?? null);

            if ($age !== null && $age >= 0 && $age <= 120) {
                $deaths++;

                if ($age < 5) {
                    $infant++;
                }

                $century = $birth_year === null ? 0 : intdiv($birth_year - 1, 100) + 1;
                $sex = in_array($person['sex'] ?? 'U', ['M', 'F'], true) ? $person['sex'] : 'U';
                $by_century[$century]['all'][] = $age;
                $by_century[$century][$sex][] = $age;
                if ($age < 5) {
                    $group = 0;
                } elseif ($age < 15) {
                    $group = 1;
                } elseif ($age < 25) {
                    $group = 2;
                } elseif ($age < 35) {
                    $group = 3;
                } elseif ($age < 45) {
                    $group = 4;
                } elseif ($age < 55) {
                    $group = 5;
                } elseif ($age < 65) {
                    $group = 6;
                } elseif ($age < 75) {
                    $group = 7;
                } else {
                    $group = 8;
                }
                $age_groups[$group]++;
            }

            if ($birth_year !== null && $age !== null && $age >= 0 && $age <= 120) {
                if ($birth_year < 1900) {
                    $old_total++;
                    $old_infant += $age < 5 ? 1 : 0;
                }

                if ($birth_year >= 1950) {
                    $recent_total++;
                    $recent_infant += $age < 5 ? 1 : 0;
                }
            }
        }

        foreach ($families as $family) {
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);
            $marriage_day = $this->ppdsStatisticsExactDay($family['marriage'] ?? null);
            $marriage_year = $this->ppdsStatisticsExtendedYear($family['marriage'] ?? null);

            if ($marriage_day !== null || $marriage_year !== null) {
                foreach ($spouses as $spouse) {
                    $union_counts[$spouse['xref']] = ($union_counts[$spouse['xref']] ?? 0) + 1;
                    $birth_day = $this->ppdsStatisticsExactDay($spouse['birth'] ?? null);
                    $birth_year = $this->ppdsStatisticsExtendedYear($spouse['birth'] ?? null);
                    $age = null;

                    if ($birth_day !== null && $marriage_day !== null) {
                        $age = ($marriage_day - $birth_day) / 365.25;
                    } elseif ($birth_year !== null && $marriage_year !== null) {
                        $age = (float) ($marriage_year - $birth_year);
                    }

                    if ($age === null || $age < 12 || $age > 100) {
                        continue;
                    }

                    $sex = in_array($spouse['sex'] ?? 'U', ['M', 'F'], true) ? $spouse['sex'] : 'U';
                    $marriage_ages[$sex][] = $age;
                    $marriage_ages['all'][] = $age;

                    if ($age < 20) {
                        $early[] = $age;
                    }

                    if ($age > 60) {
                        $late[] = $age;
                    }
                }
            }

            $children = $this->ppdsStatisticsFamilyChildren($family, $individuals);

            if ($children !== []) {
                $children_counts[] = count($children);
            }

            $birth_days = [];

            foreach ($children as $child) {
                $birth_day = $this->ppdsStatisticsExactDay($child['birth'] ?? null);

                if ($birth_day !== null) {
                    $birth_days[] = $birth_day;
                }
            }

            sort($birth_days);

            if (count($birth_days) >= 2) {
                $multiple_eligible++;
                $minimum = null;

                for ($i = 1, $count = count($birth_days); $i < $count; $i++) {
                    $difference = $birth_days[$i] - $birth_days[$i - 1];

                    if ($difference <= 0) {
                        continue;
                    }

                    if ($difference <= 365.25 * 15) {
                        $intervals[] = $difference / 365.25;
                    }

                    if ($minimum === null || $difference < $minimum) {
                        $minimum = $difference;
                    }
                }

                if ($minimum !== null && $minimum <= 7) {
                    $multiple_families++;
                }
            }
        }

        $rows = [];
        krsort($by_century);

        foreach (array_slice($by_century, 0, 4, true) as $century => $sets) {
            if ($century <= 0) {
                continue;
            }

            $rows[] = $this->ppdsStatisticsMetric(
                'Espérance de vie — ' . ($century === 1 ? '1er' : $century . 'e') . ' siècle',
                $this->ppdsStatisticsExtendedAverage($sets['all']),
                'ans',
                'Hommes : ' . $this->ppdsStatisticsExtendedNumber($this->ppdsStatisticsExtendedAverage($sets['M'] ?? [])) . ' · Femmes : ' . $this->ppdsStatisticsExtendedNumber($this->ppdsStatisticsExtendedAverage($sets['F'] ?? [])) . ' · ' . I18N::number(count($sets['all'])) . ' décès'
            );
        }

        if ($rows === []) {
            $rows[] = $this->ppdsStatisticsExtendedMissing('Espérance de vie par siècle et sexe', 'Données de naissance et de décès insuffisantes.');
        }

        $rows[] = $this->ppdsStatisticsMetric('Mortalité infantile avant 5 ans', $deaths === 0 ? null : $this->ppdsStatisticsRate($infant, $deaths), '%', $deaths === 0 ? 'Données insuffisantes' : I18N::number($infant) . ' décès avant 5 ans · ' . I18N::number($deaths) . ' durée(s) de vie');
        $labels = ['0–4 ans', '5–14 ans', '15–24 ans', '25–34 ans', '35–44 ans', '45–54 ans', '55–64 ans', '65–74 ans', '75 ans ou plus'];
        $ranked = $age_groups;
        arsort($ranked);
        $dominant = array_key_first($ranked);
        $details = [];

        foreach (array_slice($ranked, 0, 3, true) as $index => $count) {
            $details[] = $labels[$index] . ' : ' . I18N::number($count);
        }

        $rows[] = $this->ppdsStatisticsMetric('Pyramide des âges — tranche dominante', $deaths === 0 ? null : $labels[$dominant], '', $deaths === 0 ? 'Données insuffisantes' : implode(' · ', $details));
        $rows[] = $this->ppdsStatisticsMetric('Âge moyen au mariage', $this->ppdsStatisticsExtendedAverage($marriage_ages['all']), 'ans', 'Hommes : ' . $this->ppdsStatisticsExtendedNumber($this->ppdsStatisticsExtendedAverage($marriage_ages['M'])) . ' · Femmes : ' . $this->ppdsStatisticsExtendedNumber($this->ppdsStatisticsExtendedAverage($marriage_ages['F'])) . ' · ' . I18N::number(count($marriage_ages['all'])) . ' union(s)');
        $rows[] = $this->ppdsStatisticsMetric('Plus jeune mariage', $early === [] ? null : min($early), 'ans', $early === [] ? 'Données insuffisantes' : I18N::number(count($early)) . ' union(s) avant 20 ans');
        $rows[] = $this->ppdsStatisticsMetric('Mariage le plus tardif après 60 ans', $late === [] ? null : max($late), 'ans', $late === [] ? 'Données insuffisantes' : I18N::number(count($late)) . ' union(s) après 60 ans');
        $rows[] = $this->ppdsStatisticsMetric('Enfants moyens par couple', $this->ppdsStatisticsExtendedAverage($children_counts), 'enfant(s)', $children_counts === [] ? 'Données insuffisantes' : 'Record : ' . I18N::number(max($children_counts)) . ' · ' . I18N::number(count($children_counts)) . ' famille(s)');
        $rows[] = $this->ppdsStatisticsMetric('Intervalle moyen entre deux naissances', $this->ppdsStatisticsExtendedAverage($intervals), 'ans', $this->ppdsStatisticsDetail(count($intervals), 'intervalle(s) entre 0 et 15 ans'));
        $rows[] = $this->ppdsStatisticsMetric('Naissances multiples dans une fratrie', $multiple_eligible === 0 ? null : $this->ppdsStatisticsRate($multiple_families, $multiple_eligible), '%', $multiple_eligible === 0 ? 'Données insuffisantes' : I18N::number($multiple_families) . ' fratrie(s) · ' . I18N::number($multiple_eligible) . ' analysée(s)');

        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $chains = 0;
        $chain_pairs = 0;

        foreach ($relations['children'] as $parent_xref => $children) {
            $parent_day = $this->ppdsStatisticsExactDay($individuals[$parent_xref]['birth'] ?? null);

            if ($parent_day === null) {
                continue;
            }

            foreach (array_keys($relations['parents'][$parent_xref] ?? []) as $grandparent_xref) {
                $grandparent_day = $this->ppdsStatisticsExactDay($individuals[$grandparent_xref]['birth'] ?? null);

                if ($grandparent_day === null) {
                    continue;
                }

                $parent_age = ($parent_day - $grandparent_day) / 365.25;

                if ($parent_age < 15 || $parent_age > 80) {
                    continue;
                }

                foreach ($children as $child_xref) {
                    $child_day = $this->ppdsStatisticsExactDay($individuals[$child_xref]['birth'] ?? null);

                    if ($child_day === null) {
                        continue;
                    }

                    $child_age = ($child_day - $parent_day) / 365.25;

                    if ($child_age < 15 || $child_age > 80) {
                        continue;
                    }

                    $chain_pairs++;

                    if (abs($child_age - $parent_age) <= 2) {
                        $chains++;
                    }
                }
            }
        }

        $rows[] = $this->ppdsStatisticsMetric('Chaînes d’âge entre générations', $chain_pairs === 0 ? null : $chains, 'chaîne(s)', $chain_pairs === 0 ? 'Données insuffisantes' : I18N::number($chain_pairs) . ' triplet(s) analysé(s) · écart maximal de 2 ans', 0);
        $rows[] = $this->ppdsStatisticsExtendedMissing('Générations croisées et paradoxes', 'Calcul croisé à fiabiliser avec des dates exactes et les liens de parenté multiples.');
        $rows[] = $this->ppdsStatisticsExtendedMissing('Âge du chercheur', 'Année de naissance du chercheur à renseigner dans les réglages.');
        $old_rate = $old_total === 0 ? null : $this->ppdsStatisticsRate($old_infant, $old_total);
        $recent_rate = $recent_total === 0 ? null : $this->ppdsStatisticsRate($recent_infant, $recent_total);
        $rows[] = $old_rate === null || $recent_rate === null
            ? $this->ppdsStatisticsExtendedMissing('Vies sauvées — comparaison de cohortes', 'Cohortes avant 1900 et depuis 1950 insuffisantes.')
            : $this->ppdsStatisticsMetric('Vies sauvées — comparaison de cohortes', $old_rate - $recent_rate, 'point(s)', 'Avant 1900 : ' . I18N::number($old_rate) . ' % · depuis 1950 : ' . I18N::number($recent_rate) . ' % · comparaison descriptive, sans effet causal');

        return $rows;
    }

    private function ppdsStatisticsExtendedFamily(array $individuals, array $families): array
    {
        $children_by_family = [];
        $parent_families = [];

        foreach ($families as $family_xref => $family) {
            $children = array_values(array_filter($family['children'], static fn (string $xref): bool => isset($individuals[$xref])));
            $children_by_family[$family_xref] = $children;

            foreach ($children as $child) {
                $parent_families[$child][$family_xref] = true;
            }
        }

        $crossed = 0;

        foreach ($children_by_family as $family_a => $children_a) {
            if (count($children_a) < 2) {
                continue;
            }

            $pairs = [];

            foreach ($children_a as $child_a) {
                foreach ($individuals[$child_a]['spouse_families'] ?? [] as $family_b) {
                    if ($family_b === $family_a || !isset($families[$family_b])) {
                        continue;
                    }

                    foreach ($this->ppdsStatisticsFamilySpouses($families[$family_b], $individuals) as $spouse) {
                        if ($spouse['xref'] !== $child_a && isset($parent_families[$spouse['xref']][$family_b])) {
                            $pairs[$family_b][$child_a][$spouse['xref']] = true;
                        }
                    }
                }
            }

            foreach ($pairs as $family_b => $entries) {
                $spouses_b = [];

                foreach ($entries as $child_a => $spouses) {
                    foreach (array_keys($spouses) as $spouse_xref) {
                        $spouses_b[$spouse_xref] = true;
                    }
                }

                if (count($entries) >= 2 && count($spouses_b) >= 2 && count($children_by_family[$family_b] ?? []) >= 2) {
                    $crossed++;
                }
            }
        }

        $before_total = 0;
        $before_marriage = 0;
        $near_total = 0;
        $near = 0;
        $officer_counts = [];

        foreach ($families as $family) {
            $marriage_day = $this->ppdsStatisticsExactDay($family['marriage'] ?? null);
            $children_days = [];

            foreach ($this->ppdsStatisticsFamilyChildren($family, $individuals) as $child) {
                $child_day = $this->ppdsStatisticsExactDay($child['birth'] ?? null);

                if ($child_day !== null) {
                    $children_days[] = $child_day;
                }
            }

            if ($marriage_day !== null && $children_days !== []) {
                $before_total++;
                $before_marriage += min($children_days) < $marriage_day ? 1 : 0;
            }

            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);

            if (count($spouses) === 2) {
                $places = [];
                $positions = [];

                foreach ($spouses as $spouse) {
                    $parts = $this->ppdsStatisticsPlaceParts($spouse['birth_place'] ?? '');
                    $places[] = $this->ppdsStatisticsNormalizePlace(trim($parts[0] ?? ''));
                    $positions[] = isset($spouse['birth_latitude'], $spouse['birth_longitude']) ? [(float) $spouse['birth_latitude'], (float) $spouse['birth_longitude']] : null;
                }

                if ($places[0] !== '' && $places[1] !== '') {
                    $near_total++;
                    $near += $places[0] === $places[1] ? 1 : 0;
                } elseif ($positions[0] !== null && $positions[1] !== null) {
                    $near_total++;
                    $near += $this->ppdsStatisticsDistance($positions[0][0], $positions[0][1], $positions[1][0], $positions[1][1]) <= 5 ? 1 : 0;
                }
            }

            foreach ($family['officiants'] ?? [] as $officiant) {
                $key = $this->ppdsStatisticsNameKey($officiant);

                if ($key !== '') {
                    $officer_counts[$key] = ($officer_counts[$key] ?? 0) + 1;
                }
            }
        }

        foreach ($individuals as $person) {
            foreach ($person['officiants'] ?? [] as $officiant) {
                $key = $this->ppdsStatisticsNameKey($officiant);

                if ($key !== '') {
                    $officer_counts[$key] = ($officer_counts[$key] ?? 0) + 1;
                }
            }
        }

        $living_surnames = [];
        $all_surnames = [];
        $current_year = (int) date('Y');

        foreach ($individuals as $person) {
            $surname = $this->ppdsStatisticsNormalizeName($person['surname'] ?? '');

            if ($surname === '') {
                continue;
            }

            $all_surnames[$surname] = true;
            $death_year = $this->ppdsStatisticsExtendedYear($person['death'] ?? null);

            if ($death_year === null || $death_year >= $current_year) {
                $living_surnames[$surname] = true;
            }
        }

        $rows = [
            $this->ppdsStatisticsMetric('Mariages croisés — doubles alliances', $crossed === 0 ? null : $crossed, 'groupe(s)', $crossed === 0 ? 'Données insuffisantes' : I18N::number($crossed) . ' groupe(s) de deux fratries alliées', 0),
            $this->ppdsStatisticsMetric('Premier enfant né avant le mariage', $before_total === 0 ? null : $this->ppdsStatisticsRate($before_marriage, $before_total), '%', $before_total === 0 ? 'Données insuffisantes' : I18N::number($before_marriage) . ' famille(s) sur ' . I18N::number($before_total)),
            $this->ppdsStatisticsMetric('Couples voisins ou à moins de 5 km', $near_total === 0 ? null : $this->ppdsStatisticsRate($near, $near_total), '%', $near_total === 0 ? 'Données insuffisantes' : I18N::number($near) . ' couple(s) · commune identique ou GPS à 5 km maximum'),
            $this->ppdsStatisticsMetric('Patronymes sans porteur vivant visible', $all_surnames === [] ? null : count(array_diff_key($all_surnames, $living_surnames)), 'patronyme(s)', $all_surnames === [] ? 'Données insuffisantes' : 'Approximation fondée sur les fiches visibles', 0),
            $this->ppdsStatisticsMetric('Officiers d’état civil les plus actifs', $officer_counts === [] ? null : max($officer_counts), 'cérémonie(s)', $officer_counts === [] ? 'Données insuffisantes' : 'Officier le plus fréquent, sans exposer son identité', 0),
            $this->ppdsStatisticsExtendedMissing('Contrat de mariage et longues fiançailles', 'Dates de contrat, de fiançailles ou de célébration distinctes non normalisées.'),
            $this->ppdsStatisticsExtendedMissing('Cousins célèbres', 'Liste externe de personnages célèbres et de liens de parenté à fournir.'),
            $this->ppdsStatisticsExtendedMissing('Descendants directs d’un vieil ancêtre', 'Estimation à limiter et à tester sur les très grandes lignées.'),
        ];

        return $rows;
    }
    private function ppdsStatisticsExtendedGeography(array $individuals, array $families): array
    {
        $spouse_distances = [];
        $early_distances = [];
        $place_counts = [];
        $shortest = null;
        $longest = null;

        foreach ($families as $family) {
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);

            if (count($spouses) !== 2) {
                continue;
            }

            $positions = [];
            $birth_years = [];

            foreach ($spouses as $spouse) {
                $positions[] = isset($spouse['birth_latitude'], $spouse['birth_longitude']) ? [(float) $spouse['birth_latitude'], (float) $spouse['birth_longitude']] : null;
                $birth_year = $this->ppdsStatisticsExtendedYear($spouse['birth'] ?? null);

                if ($birth_year !== null) {
                    $birth_years[] = $birth_year;
                }
            }

            if ($positions[0] === null || $positions[1] === null) {
                continue;
            }

            $distance = $this->ppdsStatisticsDistance($positions[0][0], $positions[0][1], $positions[1][0], $positions[1][1]);
            $spouse_distances[] = $distance;
            $marriage_year = $this->ppdsStatisticsExtendedYear($family['marriage'] ?? null);

            if (($marriage_year !== null && $marriage_year < 1850) || ($birth_years !== [] && max($birth_years) < 1850)) {
                $early_distances[] = $distance;
            }
        }

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            $parts = $this->ppdsStatisticsPlaceParts($event['place'] ?? '');
            $commune = trim($parts[0] ?? '');

            if ($commune === '') {
                continue;
            }

            $key = $this->ppdsStatisticsNormalizePlace($commune);
            $place_counts[$key] ??= ['label' => $commune, 'count' => 0];
            $place_counts[$key]['count']++;
            $length = mb_strlen($commune);

            if ($shortest === null || $length < $shortest['length'] || ($length === $shortest['length'] && $commune < $shortest['label'])) {
                $shortest = ['label' => $commune, 'length' => $length];
            }

            if ($longest === null || $length > $longest['length'] || ($length === $longest['length'] && $commune > $longest['label'])) {
                $longest = ['label' => $commune, 'length' => $length];
            }
        }

        usort($place_counts, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $same_grandparents = 0;
        $grandparent_eligible = 0;

        foreach ($individuals as $person) {
            $parts = $this->ppdsStatisticsPlaceParts($person['birth_place'] ?? '');
            $commune = $this->ppdsStatisticsNormalizePlace(trim($parts[0] ?? ''));

            if ($commune === '') {
                continue;
            }

            foreach (array_keys($relations['parents'][$person['xref']] ?? []) as $parent_xref) {
                foreach (array_keys($relations['parents'][$parent_xref] ?? []) as $grandparent_xref) {
                    $grandparent_parts = $this->ppdsStatisticsPlaceParts($individuals[$grandparent_xref]['birth_place'] ?? '');
                    $grandparent_commune = $this->ppdsStatisticsNormalizePlace(trim($grandparent_parts[0] ?? ''));

                    if ($grandparent_commune === '') {
                        continue;
                    }

                    $grandparent_eligible++;
                    $same_grandparents += $commune === $grandparent_commune ? 1 : 0;
                }
            }
        }

        $memo = [];
        $visiting = [];
        $chain = function (string $xref) use (&$chain, &$memo, &$visiting, $relations, $individuals): int {
            if (isset($memo[$xref])) {
                return $memo[$xref];
            }

            if (isset($visiting[$xref])) {
                return 1;
            }

            $parts = $this->ppdsStatisticsPlaceParts($individuals[$xref]['birth_place'] ?? '');
            $place = $this->ppdsStatisticsNormalizePlace(trim($parts[0] ?? ''));

            if ($place === '') {
                return $memo[$xref] = 0;
            }

            $visiting[$xref] = true;
            $length = 1;

            foreach (array_keys($relations['parents'][$xref] ?? []) as $parent_xref) {
                $parent_parts = $this->ppdsStatisticsPlaceParts($individuals[$parent_xref]['birth_place'] ?? '');

                if ($place === $this->ppdsStatisticsNormalizePlace(trim($parent_parts[0] ?? ''))) {
                    $length = max($length, 1 + $chain($parent_xref));
                }
            }

            unset($visiting[$xref]);

            return $memo[$xref] = $length;
        };
        $maximum_chain = 0;
        $fidelity_count = 0;

        foreach ($individuals as $person) {
            $length = $chain($person['xref']);
            $maximum_chain = max($maximum_chain, $length);
            $fidelity_count += $length >= 3 ? 1 : 0;
        }

        $sibling_maximum = 0.0;
        $sibling_pairs = 0;

        foreach ($families as $family) {
            $positions = [];

            foreach ($this->ppdsStatisticsFamilyChildren($family, $individuals) as $child) {
                if (isset($child['birth_latitude'], $child['birth_longitude'])) {
                    $positions[] = [(float) $child['birth_latitude'], (float) $child['birth_longitude']];
                }
            }

            for ($i = 0, $count = count($positions); $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $sibling_pairs++;
                    $sibling_maximum = max($sibling_maximum, $this->ppdsStatisticsDistance($positions[$i][0], $positions[$i][1], $positions[$j][0], $positions[$j][1]));
                }
            }
        }

        $minimum_move = null;

        foreach ($individuals as $person) {
            $positions = [];

            foreach (['birth', 'death'] as $type) {
                if (isset($person[$type . '_latitude'], $person[$type . '_longitude'])) {
                    $positions[] = [(float) $person[$type . '_latitude'], (float) $person[$type . '_longitude']];
                }
            }

            if (count($positions) === 2) {
                $distance = $this->ppdsStatisticsDistance($positions[0][0], $positions[0][1], $positions[1][0], $positions[1][1]);

                if ($distance > 0 && ($minimum_move === null || $distance < $minimum_move)) {
                    $minimum_move = $distance;
                }
            }
        }

        $rows = [
            $this->ppdsStatisticsMetric('Plus petit écart de distance entre époux', $spouse_distances === [] ? null : min($spouse_distances), 'km', $this->ppdsStatisticsDetail(count($spouse_distances), 'couple(s) avec positions GPS')),
            $early_distances === []
                ? $this->ppdsStatisticsExtendedMissing('Ancêtre effaceur de distance avant 1850', 'Couples avant 1850 avec coordonnées GPS insuffisantes.')
                : $this->ppdsStatisticsMetric('Plus grand écart de naissance avant 1850', max($early_distances), 'km', $this->ppdsStatisticsDetail(count($early_distances), 'couple(s) avant 1850')),
            $place_counts === []
                ? $this->ppdsStatisticsExtendedMissing('Commune arrivant en tête de tous les événements', 'Lieux d’événements insuffisants.')
                : $this->ppdsStatisticsMetric('Commune arrivant en tête de tous les événements', $place_counts[0]['label'], '', I18N::number($place_counts[0]['count']) . ' événement(s)'),
            $this->ppdsStatisticsMetric('Naissance dans la commune des grands-parents', $grandparent_eligible === 0 ? null : $this->ppdsStatisticsRate($same_grandparents, $grandparent_eligible), '%', $grandparent_eligible === 0 ? 'Données insuffisantes' : I18N::number($same_grandparents) . ' cas sur ' . I18N::number($grandparent_eligible) . ' grand-parent(s) avec lieu'),
            $this->ppdsStatisticsMetric('Fidélité au village sur plusieurs générations', $maximum_chain === 0 ? null : $maximum_chain, 'génération(s)', $maximum_chain === 0 ? 'Données insuffisantes' : I18N::number($fidelity_count) . ' personne(s) avec au moins 3 générations au même lieu', 0),
            $this->ppdsStatisticsMetric('Plus grand écart GPS entre frères et sœurs', $sibling_pairs === 0 ? null : $sibling_maximum, 'km', $this->ppdsStatisticsDetail($sibling_pairs, 'fratrie(s) avec positions GPS')),
            $this->ppdsStatisticsMetric('Plus petit déménagement entre naissance et décès', $minimum_move, 'km', $minimum_move === null ? 'Données insuffisantes' : 'Plus petit déplacement non nul avec positions GPS'),
            $shortest === null || $longest === null
                ? $this->ppdsStatisticsExtendedMissing('Toponymie des communes', 'Noms de communes insuffisants.')
                : $this->ppdsStatisticsMetric('Commune la plus courte et la plus longue', $shortest['label'] . ' / ' . $longest['label'], '', I18N::number($shortest['length']) . ' / ' . I18N::number($longest['length']) . ' caractère(s)'),
            $this->ppdsStatisticsExtendedMissing('Ancêtre proche ou lointain de chez vous', 'Coordonnées de l’utilisateur à renseigner.'),
            $this->ppdsStatisticsExtendedMissing('Contraste rural/urbain entre branches', 'Classification rural/urbain des lieux à fournir.'),
            $this->ppdsStatisticsExtendedMissing('Grande ville voisine sans ancêtre', 'Base externe des grandes villes et de leurs coordonnées à fournir.'),
            $this->ppdsStatisticsExtendedMissing('Distance à pied et ancêtre cosmopolite', 'Moteur de calcul routier et lieux structurés des témoins à fournir.'),
        ];

        return $rows;
    }

    private function ppdsStatisticsExtendedCalendar(array $individuals, array $families): array
    {
        $season_names = ['Hiver', 'Printemps', 'Été', 'Automne'];
        $seasons = [
            'birth' => array_fill_keys($season_names, 0),
            'marriage' => array_fill_keys($season_names, 0),
            'death' => array_fill_keys($season_names, 0),
        ];
        $holidays = ['01-01', '05-01', '05-08', '07-14', '11-11', '12-25'];
        $holiday_counts = ['birth' => 0, 'marriage' => 0, 'death' => 0];
        $year_types = [];
        $birth_days = [];
        $marriage_days = [];
        $logical = 0;
        $friday13 = 0;
        $mirror = 0;

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            $type = $event['type'];
            $date = $event['date'] ?? null;
            $year = $this->ppdsStatisticsExtendedYear($date);

            if ($year !== null) {
                $year_types[$year][$type] = ($year_types[$year][$type] ?? 0) + 1;

                if (strrev((string) $year) === (string) $year) {
                    $mirror++;
                }
            }

            $parts = $this->ppdsStatisticsExactDateParts($date, $event['date_text'] ?? '');

            if ($parts === null) {
                continue;
            }

            $month = $parts[1];
            $day = $parts[2];
            if (in_array($month, [12, 1, 2], true)) {
                $season = 'Hiver';
            } elseif (in_array($month, [3, 4, 5], true)) {
                $season = 'Printemps';
            } elseif (in_array($month, [6, 7, 8], true)) {
                $season = 'Été';
            } else {
                $season = 'Automne';
            }
            $seasons[$type][$season]++;
            $key = sprintf('%02d-%02d', $month, $day);

            if (in_array($key, $holidays, true)) {
                $holiday_counts[$type]++;
            }

            if ($month === $day) {
                $logical++;
            }

            $weekday = (((int) $date->julianDay()) % 7 + 7) % 7;

            if ($weekday === 4 && $day === 13) {
                $friday13++;
            }

            if ($type === 'birth') {
                $birth_days[$key] = ($birth_days[$key] ?? 0) + 1;
            }

            if ($type === 'marriage') {
                $marriage_days[$date->julianDay()] = ($marriage_days[$date->julianDay()] ?? 0) + 1;
            }
        }

        $same_year = 0;

        foreach ($individuals as $person) {
            $birth_year = $this->ppdsStatisticsExtendedYear($person['birth'] ?? null);
            $death_year = $this->ppdsStatisticsExtendedYear($person['death'] ?? null);

            if ($birth_year !== null && $birth_year === $death_year) {
                $same_year++;
            }
        }

        $common_birthdays = 0;
        $common_groups = 0;

        foreach ($birth_days as $count) {
            if ($count > 1) {
                $common_groups++;
                $common_birthdays += $count;
            }
        }

        $shared_marriages = 0;

        foreach ($marriage_days as $count) {
            if ($count > 1) {
                $shared_marriages += $count;
            }
        }

        $maximum_birth_year = null;
        $maximum_birth_count = 0;
        $years_without_marriage = 0;
        $trio_years = 0;
        $multiple_birth_years = 0;

        if ($year_types !== []) {
            foreach ($year_types as $year => $types) {
                $births = $types['birth'] ?? 0;
                $marriages = $types['marriage'] ?? 0;
                $deaths = $types['death'] ?? 0;

                if ($births > $maximum_birth_count || ($births === $maximum_birth_count && ($maximum_birth_year === null || $year < $maximum_birth_year))) {
                    $maximum_birth_year = $year;
                    $maximum_birth_count = $births;
                }

                $multiple_birth_years += $births > 1 ? 1 : 0;
                $trio_years += $births > 0 && $marriages > 0 && $deaths > 0 ? 1 : 0;
            }

            $minimum_year = min(array_keys($year_types));
            $maximum_year = max(array_keys($year_types));

            for ($year = $minimum_year; $year <= $maximum_year; $year++) {
                if (isset($year_types[$year]) && empty($year_types[$year]['marriage'])) {
                    $years_without_marriage++;
                }
            }
        }

        $domino_maximum = 0;

        foreach ($families as $family) {
            $days = [];
            $records = $this->ppdsStatisticsFamilySpouses($family, $individuals);
            $records = array_merge($records, $this->ppdsStatisticsFamilyChildren($family, $individuals));

            foreach ($records as $person) {
                foreach (['birth', 'death'] as $type) {
                    $parts = $this->ppdsStatisticsExactDateParts($person[$type] ?? null, $person[$type . '_date_text'] ?? '');

                    if ($parts !== null) {
                        $days[$parts[2]] = ($days[$parts[2]] ?? 0) + 1;
                    }
                }
            }

            $parts = $this->ppdsStatisticsExactDateParts($family['marriage'] ?? null, $family['marriage_date_text'] ?? '');

            if ($parts !== null) {
                $days[$parts[2]] = ($days[$parts[2]] ?? 0) + 1;
            }

            if ($days !== []) {
                $domino_maximum = max($domino_maximum, max($days));
            }
        }

        $rows = [];

        foreach (['birth' => 'naissances', 'marriage' => 'mariages', 'death' => 'décès'] as $type => $label) {
            $ranked = $seasons[$type];
            arsort($ranked);
            $dominant = array_key_first($ranked);
            $details = [];

            foreach ($season_names as $season) {
                $details[] = $season . ' : ' . I18N::number($seasons[$type][$season]);
            }

            $rows[] = $this->ppdsStatisticsMetric('Saisonnalité — ' . $label, array_sum($seasons[$type]) === 0 ? null : $dominant, '', implode(' · ', $details));
        }

        $rows[] = $this->ppdsStatisticsMetric('Événements un jour férié', array_sum($holiday_counts) === 0 ? null : array_sum($holiday_counts), 'événement(s)', 'Naissances : ' . I18N::number($holiday_counts['birth']) . ' · Mariages : ' . I18N::number($holiday_counts['marriage']) . ' · Décès : ' . I18N::number($holiday_counts['death']), 0);
        $rows[] = $this->ppdsStatisticsMetric('Dates symétriques, logiques et vendredis 13', $logical + $friday13 + $mirror === 0 ? null : $logical + $friday13 + $mirror, 'événement(s)', 'Logiques : ' . I18N::number($logical) . ' · Vendredis 13 : ' . I18N::number($friday13) . ' · Années miroirs : ' . I18N::number($mirror), 0);
        $rows[] = $this->ppdsStatisticsMetric('Naissance et décès la même année civile', $same_year === 0 ? null : $same_year, 'personne(s)', $same_year === 0 ? 'Données insuffisantes' : I18N::number($same_year) . ' fiche(s)', 0);
        $rows[] = $this->ppdsStatisticsMetric('Anniversaires communs', $common_birthdays === 0 ? null : $common_birthdays, 'personne(s)', $common_groups === 0 ? 'Données insuffisantes' : I18N::number($common_groups) . ' date(s) de naissance partagée(s)', 0);
        $rows[] = $this->ppdsStatisticsMetric('Mariages familiaux le même jour', $shared_marriages === 0 ? null : $shared_marriages, 'mariage(s)', $shared_marriages === 0 ? 'Données insuffisantes' : I18N::number($shared_marriages) . ' mariage(s) à date partagée', 0);
        $rows[] = $this->ppdsStatisticsMetric('Année avec le plus de naissances', $maximum_birth_year === null ? null : (string) $maximum_birth_year, '', $maximum_birth_count === 0 ? 'Données insuffisantes' : I18N::number($maximum_birth_count) . ' naissance(s)', 0);
        $rows[] = $this->ppdsStatisticsMetric('Années avec événements mais sans mariage', $year_types === [] ? null : $years_without_marriage, 'année(s)', $year_types === [] ? 'Données insuffisantes' : 'Entre ' . I18N::number(min(array_keys($year_types))) . ' et ' . I18N::number(max(array_keys($year_types))), 0);
        $rows[] = $this->ppdsStatisticsMetric('Trio annuel naissance-mariage-décès', $year_types === [] ? null : $trio_years, 'année(s)', $year_types === [] ? 'Données insuffisantes' : I18N::number($trio_years) . ' année(s) avec les trois types', 0);
        $rows[] = $this->ppdsStatisticsMetric('Années avec plusieurs naissances', $year_types === [] ? null : $multiple_birth_years, 'année(s)', $year_types === [] ? 'Données insuffisantes' : I18N::number($multiple_birth_years) . ' année(s)', 0);
        $rows[] = $this->ppdsStatisticsMetric('Effet domino des quantièmes', $domino_maximum === 0 ? null : $domino_maximum, 'événement(s)', $domino_maximum === 0 ? 'Données insuffisantes' : 'Maximum d’événements d’une même famille un même jour du mois', 0);
        $rows[] = $this->ppdsStatisticsExtendedMissing('Heures des événements', 'Heures normalisées absentes des dates GEDCOM actuelles.');
        $rows[] = $this->ppdsStatisticsExtendedMissing('Fête patronale locale', 'Locale et calendrier des saints patrons à fournir.');
        $rows[] = $this->ppdsStatisticsExtendedMissing('Calendrier républicain', 'Conversion calendaire à implémenter et à tester.');
        $rows[] = $this->ppdsStatisticsExtendedMissing('Mariages civil et religieux', 'Type civil/religieux des mariages non normalisé.');
        $rows[] = $this->ppdsStatisticsExtendedMissing('Événements un soir de pleine lune', 'Données astronomiques ou calcul lunaire à ajouter.');

        return $rows;
    }

    private function ppdsStatisticsExtendedNames(array $individuals): array
    {
        $given_counts = [];
        $full_counts = [];
        $contemporary_counts = [];
        $given_years = [];
        $surname_years = [];
        $maximum_given = 0;
        $shortest = null;
        $hidden = 0;
        $initials = [];
        $maximum_vowels = 0;
        $maximum_consonants = 0;
        $named = 0;

        foreach ($individuals as $person) {
            $given = trim((string) preg_replace('/\s+/u', ' ', $person['given'] ?? ''));
            $surname = trim((string) preg_replace('/\s+/u', ' ', $person['surname'] ?? ''));
            $birth_year = $this->ppdsStatisticsExtendedYear($person['birth'] ?? null);
            $birth_parts = $this->ppdsStatisticsPlaceParts($person['birth_place'] ?? '');
            $birth_commune = $this->ppdsStatisticsNormalizePlace(trim($birth_parts[0] ?? ''));

            if ($given !== '') {
                $named++;
                $given_key = $this->ppdsStatisticsNormalizeName($given);
                $given_counts[$given_key] = ($given_counts[$given_key] ?? 0) + 1;
                $parts = array_values(array_filter(preg_split('/[\s-]+/u', $given) ?: [], static fn (string $part): bool => $part !== ''));
                $maximum_given = max($maximum_given, count($parts));
                $length = mb_strlen($given);

                if ($shortest === null || $length < $shortest['length'] || ($length === $shortest['length'] && $given < $shortest['label'])) {
                    $shortest = ['label' => $given, 'length' => $length];
                }

                $normalized_given = $this->ppdsStatisticsNormalizeName($given);
                $vowels = preg_match_all('/[aeiouy]/u', $normalized_given) ?: 0;
                $consonants = preg_match_all('/[bcdfghjklmnpqrstvwxz]/u', $normalized_given) ?: 0;
                $maximum_vowels = max($maximum_vowels, $vowels);
                $maximum_consonants = max($maximum_consonants, $consonants);
                $initial = mb_strtoupper(mb_substr($given, 0, 1));

                if ($initial !== '') {
                    $initials[$initial] = true;
                }

                if ($birth_year !== null) {
                    $given_years[$given_key] ??= ['label' => $given, 'minimum' => $birth_year, 'maximum' => $birth_year];
                    $given_years[$given_key]['minimum'] = min($given_years[$given_key]['minimum'], $birth_year);
                    $given_years[$given_key]['maximum'] = max($given_years[$given_key]['maximum'], $birth_year);
                }

                if ($surname !== '' && mb_strlen($normalized_given) >= 3 && str_contains($this->ppdsStatisticsNormalizeName($surname), $normalized_given)) {
                    $hidden++;
                }
            }

            if ($surname !== '') {
                $surname_key = $this->ppdsStatisticsNormalizeName($surname);

                if ($birth_year !== null) {
                    $surname_years[$surname_key] ??= ['label' => $surname, 'minimum' => $birth_year, 'maximum' => $birth_year];
                    $surname_years[$surname_key]['minimum'] = min($surname_years[$surname_key]['minimum'], $birth_year);
                    $surname_years[$surname_key]['maximum'] = max($surname_years[$surname_key]['maximum'], $birth_year);
                }
            }

            $full_key = $this->ppdsStatisticsNameKey($person['name'] ?? '');

            if ($full_key !== '') {
                $full_counts[$full_key] = ($full_counts[$full_key] ?? 0) + 1;

                if ($birth_year !== null && $birth_commune !== '') {
                    $contemporary_key = $full_key . '|' . $birth_year . '|' . $birth_commune;
                    $contemporary_counts[$contemporary_key] = ($contemporary_counts[$contemporary_key] ?? 0) + 1;
                }
            }
        }

        $unique = 0;

        foreach ($given_counts as $count) {
            $unique += $count === 1 ? 1 : 0;
        }

        $duplicate_people = 0;
        $duplicate_groups = 0;

        foreach ($full_counts as $count) {
            if ($count > 1) {
                $duplicate_groups++;
                $duplicate_people += $count;
            }
        }

        $contemporary_people = 0;

        foreach ($contemporary_counts as $count) {
            if ($count > 1) {
                $contemporary_people += $count;
            }
        }

        $longest_span = 0;
        $longest_period = '';

        foreach (['Prénom' => $given_years, 'Patronyme' => $surname_years] as $type => $records) {
            foreach ($records as $record) {
                $span = $record['maximum'] - $record['minimum'];

                if ($span > $longest_span) {
                    $longest_span = $span;
                    $longest_period = $type . ' : ' . $record['minimum'] . '–' . $record['maximum'];
                }
            }
        }

        return [
            $this->ppdsStatisticsMetric('Prénoms uniques', $named === 0 ? null : $this->ppdsStatisticsRate($unique, $named), '%', $named === 0 ? 'Données insuffisantes' : I18N::number($unique) . ' prénom(s) porté(s) par une seule fiche sur ' . I18N::number($named)),
            $this->ppdsStatisticsMetric('Homonymes parfaits', $duplicate_people === 0 ? null : $duplicate_people, 'personne(s)', $duplicate_groups === 0 ? 'Données insuffisantes' : I18N::number($duplicate_groups) . ' groupe(s) de nom et prénom identiques', 0),
            $this->ppdsStatisticsMetric('Homonymes contemporains dans la même commune', $contemporary_people === 0 ? null : $contemporary_people, 'personne(s)', $contemporary_people === 0 ? 'Données insuffisantes' : 'Même nom, même année de naissance et même commune', 0),
            $this->ppdsStatisticsMetric('Nombre maximal de prénoms à l’acte', $maximum_given === 0 ? null : $maximum_given, 'prénom(s)', $maximum_given === 0 ? 'Données insuffisantes' : I18N::number($named) . ' prénom(s) analysé(s)', 0),
            $shortest === null
                ? $this->ppdsStatisticsExtendedMissing('Prénom le plus court', 'Prénoms insuffisants.')
                : $this->ppdsStatisticsMetric('Prénom le plus court', $shortest['length'], 'lettre(s)', I18N::number($named) . ' prénom(s) analysé(s)', 0),
            $this->ppdsStatisticsMetric('Prénoms cachés dans les noms de famille', $hidden === 0 ? null : $hidden, 'personne(s)', $hidden === 0 ? 'Données insuffisantes' : I18N::number($hidden) . ' fiche(s)', 0),
            $this->ppdsStatisticsMetric('Alphabet de la famille', $initials === [] ? null : count($initials), 'lettre(s)', $initials === [] ? 'Données insuffisantes' : 'Initiales présentes dans les prénoms', 0),
            $this->ppdsStatisticsMetric('Record de voyelles et consonnes', $maximum_vowels === 0 && $maximum_consonants === 0 ? null : $maximum_vowels, 'voyelle(s)', $maximum_vowels === 0 && $maximum_consonants === 0 ? 'Données insuffisantes' : 'Maximum de consonnes : ' . I18N::number($maximum_consonants), 0),
            $longest_span === 0
                ? $this->ppdsStatisticsExtendedMissing('Longévité d’un prénom ou patronyme', 'Années de naissance insuffisantes pour mesurer la longévité.')
                : $this->ppdsStatisticsMetric('Longévité d’un prénom ou patronyme', $longest_span, 'année(s)', $longest_period, 0),
            $this->ppdsStatisticsExtendedMissing('Transmission aux parrains et marraines', 'Liens structurés avec les parrains et marraines à normaliser.'),
            $this->ppdsStatisticsExtendedMissing('Étymologie et saisonnalité des noms', 'Dictionnaire étymologique externe à fournir.'),
            $this->ppdsStatisticsExtendedMissing('Couples en miroir', 'Dictionnaire des variantes masculine/féminine à ajouter.'),
        ];
    }

    private function ppdsStatisticsExtendedProfessions(array $individuals, array $families): array
    {
        $occupations = function (array $person): array {
            $values = $person['occupations'] ?? [];

            if ($values === [] && !empty($person['occupation'])) {
                $values = [$person['occupation']];
            }

            $result = [];

            foreach ($values as $value) {
                $label = trim((string) preg_replace('/\s+/u', ' ', $value));
                $key = $this->ppdsStatisticsNormalizeName($label);

                if ($key !== '') {
                    $result[$key] = $label;
                }
            }

            return $result;
        };
        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $dynasties = 0;
        $transmission_pairs = 0;

        foreach ($relations['children'] as $parent_xref => $children) {
            $parent_jobs = $occupations($individuals[$parent_xref]);

            foreach ($children as $child_xref) {
                $child_jobs = $occupations($individuals[$child_xref]);

                if ($parent_jobs === [] || $child_jobs === [] || array_intersect_key($parent_jobs, $child_jobs) === []) {
                    continue;
                }

                $transmission_pairs++;
                $parent_sex = $individuals[$parent_xref]['sex'] ?? 'U';
                $child_sex = $individuals[$child_xref]['sex'] ?? 'U';

                if (($parent_sex === 'M' && $child_sex === 'M') || ($parent_sex === 'F' && $child_sex === 'F')) {
                    $dynasties++;
                }
            }
        }

        $maximum_jobs = 0;
        $multiple_jobs = 0;
        $pioneer_year = null;
        $pioneer_label = '';
        $profession_stats = [];
        $couple_total = 0;
        $different_couples = 0;
        $agricultural_pattern = '/agricult|cultivat|ferm|jardin|vigne|labour|bouv|berg|pêch|forêt|forest/u';

        foreach ($individuals as $person) {
            $jobs = $occupations($person);

            if ($jobs === []) {
                continue;
            }

            $maximum_jobs = max($maximum_jobs, count($jobs));
            $multiple_jobs += count($jobs) > 1 ? 1 : 0;
            $birth_year = $this->ppdsStatisticsExtendedYear($person['birth'] ?? null);
            $death_year = $this->ppdsStatisticsExtendedYear($person['death'] ?? null);
            $agricultural = false;

            foreach ($jobs as $key => $label) {
                if (preg_match($agricultural_pattern, $key) === 1) {
                    $agricultural = true;
                }

                $year = $death_year ?? $birth_year;

                if ($year !== null) {
                    $profession_stats[$key] ??= ['label' => $label, 'count' => 0, 'last' => $year];
                    $profession_stats[$key]['count']++;
                    $profession_stats[$key]['last'] = max($profession_stats[$key]['last'], $year);
                }
            }

            if (!$agricultural && $birth_year !== null && ($pioneer_year === null || $birth_year < $pioneer_year)) {
                $pioneer_year = $birth_year;
                $pioneer_label = reset($jobs);
            }
        }

        foreach ($families as $family) {
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);

            if (count($spouses) !== 2) {
                continue;
            }

            $first_jobs = $occupations($spouses[0]);
            $second_jobs = $occupations($spouses[1]);

            if ($first_jobs === [] || $second_jobs === []) {
                continue;
            }

            $couple_total++;
            $different_couples += array_intersect_key($first_jobs, $second_jobs) === [] ? 1 : 0;
        }

        $disappeared = null;

        foreach ($profession_stats as $stats) {
            if ($stats['count'] === 1 && $stats['last'] <= 1900 && ($disappeared === null || $stats['last'] < $disappeared['last'])) {
                $disappeared = $stats;
            }
        }

        return [
            $this->ppdsStatisticsMetric('Dynasties professionnelles père-fils ou mère-fille', $dynasties === 0 ? null : $dynasties, 'transmission(s)', $transmission_pairs === 0 ? 'Données insuffisantes' : I18N::number($dynasties) . ' transmission(s) de même sexe sur ' . I18N::number($transmission_pairs) . ' lien(s) avec métier commun', 0),
            $this->ppdsStatisticsMetric('Ancêtre touche-à-tout', $maximum_jobs === 0 ? null : $maximum_jobs, 'métier(s)', $maximum_jobs === 0 ? 'Données insuffisantes' : I18N::number($multiple_jobs) . ' personne(s) avec plusieurs métiers', 0),
            $pioneer_year === null
                ? $this->ppdsStatisticsExtendedMissing('Premier ancêtre hors secteur agricole', 'Naissances et professions non agriculturales insuffisantes.')
                : $this->ppdsStatisticsMetric('Premier métier non agricole connu', (string) $pioneer_year, '', $pioneer_label),
            $this->ppdsStatisticsMetric('Métiers croisés dans un couple', $couple_total === 0 ? null : $this->ppdsStatisticsRate($different_couples, $couple_total), '%', $couple_total === 0 ? 'Données insuffisantes' : I18N::number($different_couples) . ' couple(s) avec métiers différents sur ' . I18N::number($couple_total)),
            $disappeared === null
                ? $this->ppdsStatisticsExtendedMissing('Métiers disparus ou très rares', 'Professions uniques avant 1900 insuffisantes.')
                : $this->ppdsStatisticsMetric('Profession rare avant 1900', $disappeared['label'], '', '1 occurrence · dernière année connue : ' . I18N::number($disappeared['last'])),
            $this->ppdsStatisticsExtendedMissing('Alphabétisation et signatures', 'Signatures ou croix des actes non normalisées.'),
            $this->ppdsStatisticsExtendedMissing('Propriété et émancipation', 'Actes notariés, biens et dates de départ du foyer à fournir.'),
        ];
    }

    private function ppdsStatisticsExtendedCuriosities(array $individuals, array $families): array
    {
        $periods = [
            'Louis XIV' => [1643, 1715],
            'Révolution française' => [1789, 1799],
        ];
        $period_counts = array_fill_keys(array_keys($periods), 0);
        $crises = [
            'Première Guerre mondiale' => [1914, 1918],
            'Seconde Guerre mondiale' => [1939, 1945],
            'Grand hiver de 1709' => [1709, 1709],
            'Année sans été de 1816' => [1816, 1816],
        ];
        $crisis_counts = array_fill_keys(array_keys($crises), 0);
        $birth_total = 0;
        $between_worlds = 0;
        $total_years = 0.0;
        $total_distance = 0.0;
        $zodiac_signs = ['Capricorne', 'Verseau', 'Poissons', 'Bélier', 'Taureau', 'Gémeaux', 'Cancer', 'Lion', 'Vierge', 'Balance', 'Scorpion', 'Sagittaire'];
        $zodiac_counts = array_fill_keys($zodiac_signs, 0);
        $exact_births = 0;
        $zodiac = static function (int $month, int $day): string {
            $value = $month * 100 + $day;

            if ($value >= 1222 || $value <= 119) {
                return 'Capricorne';
            }

            if ($value <= 218) {
                return 'Verseau';
            }

            if ($value <= 320) {
                return 'Poissons';
            }

            if ($value <= 419) {
                return 'Bélier';
            }

            if ($value <= 520) {
                return 'Taureau';
            }

            if ($value <= 620) {
                return 'Gémeaux';
            }

            if ($value <= 722) {
                return 'Cancer';
            }

            if ($value <= 822) {
                return 'Lion';
            }

            if ($value <= 922) {
                return 'Vierge';
            }

            if ($value <= 1021) {
                return 'Balance';
            }

            if ($value <= 1121) {
                return 'Scorpion';
            }

            if ($value <= 1221) {
                return 'Sagittaire';
            }

            return 'Capricorne';
        };

        foreach ($individuals as $person) {
            $birth_year = $this->ppdsStatisticsExtendedYear($person['birth'] ?? null);
            $death_year = $this->ppdsStatisticsExtendedYear($person['death'] ?? null);

            if ($birth_year !== null) {
                $birth_total++;

                foreach ($periods as $label => [$start, $end]) {
                    if ($birth_year >= $start && $birth_year <= $end) {
                        $period_counts[$label]++;
                    }
                }
            }

            if ($birth_year !== null && $death_year !== null) {
                if (($birth_year < 1825 && $death_year > 1903) || ($birth_year < 1839 && $death_year > 1900)) {
                    $between_worlds++;
                }

                foreach ($crises as $label => [$start, $end]) {
                    if ($death_year >= $start && $death_year <= $end) {
                        $crisis_counts[$label]++;
                    }
                }
            }

            $age = $this->ppdsStatisticsExtendedAge($person['birth'] ?? null, $person['death'] ?? null);

            if ($age !== null && $age >= 0 && $age <= 120) {
                $total_years += $age;
            }

            if (isset($person['birth_latitude'], $person['birth_longitude'], $person['death_latitude'], $person['death_longitude'])) {
                $total_distance += $this->ppdsStatisticsDistance((float) $person['birth_latitude'], (float) $person['birth_longitude'], (float) $person['death_latitude'], (float) $person['death_longitude']);
            }

            $parts = $this->ppdsStatisticsExactDateParts($person['birth'] ?? null, $person['birth_date_text'] ?? '');

            if ($parts !== null) {
                $exact_births++;
                $zodiac_counts[$zodiac($parts[1], $parts[2])]++;
            }
        }

        $years = array_values(array_unique([1850, 1900, $this->ppdsStatisticsSurvivalYear()]));
        sort($years);
        $simultaneous = [];

        foreach ($years as $year) {
            $alive = 0;

            foreach ($individuals as $person) {
                $birth_year = $this->ppdsStatisticsExtendedYear($person['birth'] ?? null);
                $death_year = $this->ppdsStatisticsExtendedYear($person['death'] ?? null);

                if ($birth_year !== null && $birth_year <= $year && ($death_year === null || $death_year >= $year)) {
                    $alive++;
                }
            }

            $simultaneous[$year] = $alive;
        }

        $maximum_simultaneous = $simultaneous === [] ? 0 : max($simultaneous);
        $best_year = $maximum_simultaneous === 0 ? null : array_search($maximum_simultaneous, $simultaneous, true);
        $rows = [];

        foreach ($periods as $label => [$start, $end]) {
            $rows[] = $this->ppdsStatisticsMetric('Contemporains — ' . $label . ' (' . $start . '–' . $end . ')', $birth_total === 0 ? null : $this->ppdsStatisticsRate($period_counts[$label], $birth_total), '%', $birth_total === 0 ? 'Données insuffisantes' : I18N::number($period_counts[$label]) . ' personne(s) née(s) sur ' . I18N::number($birth_total));
        }

        $rows[] = $this->ppdsStatisticsMetric('Ancêtre entre deux mondes', $between_worlds === 0 ? null : $between_worlds, 'personne(s)', $between_worlds === 0 ? 'Données insuffisantes' : 'Né avant le train ou la photo, décédé après la radio ou l’avion', 0);

        foreach ($crises as $label => [$start, $end]) {
            $rows[] = $this->ppdsStatisticsMetric('Décès pendant — ' . $label, $crisis_counts[$label] === 0 ? null : $crisis_counts[$label], 'décès', $start . '–' . $end . ' · comparaison descriptive', 0);
        }

        $rows[] = $this->ppdsStatisticsMetric('Photo de famille simultanée — maximum', $maximum_simultaneous === 0 ? null : $maximum_simultaneous, 'personne(s)', $best_year === null ? 'Données insuffisantes' : 'Année la plus favorable : ' . I18N::number($best_year), 0);
        $rows[] = $this->ppdsStatisticsMetric('Années vécues cumulées', $total_years === 0.0 ? null : $total_years, 'an(s)', $total_years === 0.0 ? 'Données insuffisantes' : 'Environ ' . I18N::number(round($total_years * 365.25 * 24 * 60 * 70), 0) . ' battements de cœur à 70/min');
        $rows[] = $this->ppdsStatisticsMetric('Distance cumulée naissance-décès', $total_distance === 0.0 ? null : $total_distance, 'km', $total_distance === 0.0 ? 'Données insuffisantes' : I18N::number($total_distance / 40030, 2) . ' tour(s) de la Terre');

        foreach ($zodiac_signs as $sign) {
            $rows[] = $this->ppdsStatisticsMetric('Signe astrologique — ' . $sign, $exact_births === 0 ? null : $zodiac_counts[$sign], 'naissance(s)', $exact_births === 0 ? 'Données insuffisantes' : $this->ppdsStatisticsRate($zodiac_counts[$sign], $exact_births) . ' % des naissances exactes', 0);
        }

        $rows[] = $this->ppdsStatisticsExtendedMissing('Jeu du vrai ou faux généalogique', 'Contenu des questions et corrigé à fournir.');

        return $rows;
    }

    private function ppdsStatisticsExtendedQuality(): array
    {
        return [
            $this->ppdsStatisticsExtendedMissing('Sauvegardes et vérification croisée', 'Action externe requise : exporter le GEDCOM, conserver une copie locale et comparer avec un autre arbre.'),
        ];
    }

}
