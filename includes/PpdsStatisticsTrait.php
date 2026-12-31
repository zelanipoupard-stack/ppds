<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

trait PpdsStatisticsTrait
{
    private function ppdsStatisticsPageEnabled(): bool
    {
        return (string) $this->getPreference(self::PREF_STATS_PAGE_ENABLED, '') === '1';
    }

    private function ppdsStatisticsVisibility(string $key): string
    {
        $default = self::STATISTICS_VISIBILITY_DEFAULTS[$key] ?? 'hidden';
        $value = (string) $this->getPreference(self::PREF_STATS_VISIBILITY_PREFIX . $key, '');

        if ($value === '') {
            $value = (string) $this->getPreference(self::PREF_STATS_VISIBILITY_LEGACY_PREFIX . $key, $default);
        }

        return in_array($value, ['hidden', 'members', 'public'], true) ? $value : $default;
    }

    private function ppdsStatisticsCanView(string $key): bool
    {
        $visibility = $this->ppdsStatisticsVisibility($key);

        return $visibility === 'public' || ($visibility === 'members' && Auth::check());
    }

    private function ppdsStatisticsSettings(): array
    {
        $settings = ['page_enabled' => $this->ppdsStatisticsPageEnabled() ? '1' : ''];

        foreach (self::STATISTICS_VISIBILITY_DEFAULTS as $key => $default) {
            $settings[$key] = $this->ppdsStatisticsVisibility($key);
        }

        return $settings;
    }

    private function ppdsStatisticsSaveSettings(array $body): void
    {
        if (($body['statistics_settings'] ?? '') !== '1') {
            return;
        }

        $this->setPreference(self::PREF_STATS_PAGE_ENABLED, !empty($body['stats_page_enabled']) ? '1' : '');

        foreach (self::STATISTICS_VISIBILITY_DEFAULTS as $key => $default) {
            $name = 'stats_visibility_' . $key;

            if (!array_key_exists($name, $body)) {
                continue;
            }

            $value = (string) $body[$name];

            if (!in_array($value, ['hidden', 'members', 'public'], true)) {
                $value = $default;
            }

            $this->setPreference(self::PREF_STATS_VISIBILITY_PREFIX . $key, $value);
        }
    }

    private function ppdsStatisticsPage(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->ppdsStatisticsPageEnabled()) {
            throw new HttpNotFoundException();
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        if (!$tree instanceof Tree) {
            throw new HttpNotFoundException();
        }

        $this->layout = 'layouts/default';

        return $this->viewResponse($this->name() . '::statistics', [
            'title' => I18N::translate('Statistiques de l’arbre'),
            'tree' => $tree,
            'statistics' => $this->ppdsStatisticsData($tree),
            'settings_url' => Auth::isAdmin()
                ? $this->ppdsUrl(self::PPDS_ROUTE_SETTINGS_URL, ['tree' => $tree->name()])
                : '',
        ]);
    }

    private function ppdsStatisticsData(Tree $tree): array
    {
        $data = [
            'cards' => [],
            'given_names' => [],
            'surnames' => [],
            'calendar' => [],
            'health' => null,
        ];
        $needs_records = false;

        foreach (['individuals', 'families', 'ages', 'names', 'calendar', 'health'] as $key) {
            if ($this->ppdsStatisticsCanView($key)) {
                $needs_records = true;
                break;
            }
        }

        $needs_generations = $this->ppdsStatisticsCanView('generations');

        if (!$needs_records && !$needs_generations) {
            return $data;
        }

        $access_level = Auth::accessLevel($tree);
        $all_generations = $needs_generations && !Auth::check() && $this->ppdsStatisticsVisibility('generations') === 'public';
        $generation_individuals = null;
        $generation_families = null;

        if ($all_generations && !$needs_records) {
            [$individuals, $families] = $this->ppdsStatisticsLoad($tree, Auth::PRIV_HIDE);
            $generation_individuals = $individuals;
            $generation_families = $families;
        } else {
            [$individuals, $families] = $this->ppdsStatisticsLoad($tree, $access_level);

            if ($all_generations) {
                [$generation_individuals, $generation_families] = $this->ppdsStatisticsLoad($tree, Auth::PRIV_HIDE);
            }
        }

        if ($this->ppdsStatisticsCanView('individuals')) {
            $data['cards'][] = [
                'label' => 'Personnes',
                'value' => I18N::number(count($individuals)),
                'detail' => 'Fiches visibles avec vos droits.',
            ];
        }

        if ($this->ppdsStatisticsCanView('families')) {
            $data['cards'][] = [
                'label' => 'Familles',
                'value' => I18N::number(count($families)),
                'detail' => 'Familles visibles avec vos droits.',
            ];
        }

        if ($needs_generations) {
            $data['cards'][] = [
                'label' => 'Générations',
                'value' => I18N::number($this->ppdsStatisticsGenerations($generation_individuals ?? $individuals, $generation_families ?? $families)),
                'detail' => $all_generations ? 'Nombre global agrégé, sans nom de personne.' : 'Profondeur calculée avec vos droits.',
            ];
        }

        if ($this->ppdsStatisticsCanView('ages')) {
            $this->ppdsStatisticsAddAgeCards($data['cards'], $individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('names')) {
            $data['given_names'] = $this->ppdsStatisticsTopNames($individuals, 'given');
            $data['surnames'] = $this->ppdsStatisticsTopNames($individuals, 'surname');
        }

        if ($this->ppdsStatisticsCanView('calendar')) {
            $data['calendar'] = $this->ppdsStatisticsCalendar($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('health')) {
            $data['health'] = $this->ppdsStatisticsHealth($individuals, $families);
        }

        return $data;
    }

    private function ppdsStatisticsLoad(Tree $tree, int $access_level): array
    {
        $individual_rows = $this->ppdsStatisticsRows($tree, 'individual', $access_level);
        $family_rows = $this->ppdsStatisticsRows($tree, 'family', $access_level);

        return [
            $this->ppdsStatisticsIndividuals($individual_rows),
            $this->ppdsStatisticsFamilies($family_rows),
        ];
    }

    private function ppdsStatisticsRows(Tree $tree, string $type, int $access_level): array
    {
        $records = $this->ppdsVisibleRecords($tree, $type, $access_level);
        $rows = [];

        foreach ($records as $record) {
            $gedcom = $access_level === Auth::PRIV_NONE
                ? $record->gedcom()
                : $record->privatizeGedcom($access_level);

            if ($gedcom !== '') {
                $rows[(string) $record->xref()] = $gedcom;
            }
        }

        return $rows;
    }

    private function ppdsStatisticsIndividuals(array $rows): array
    {
        $individuals = [];

        foreach ($rows as $xref => $gedcom) {
            $name = $this->ppdsStatisticsName($gedcom);
            $birth = $this->ppdsStatisticsEvent($gedcom, 'BIRT');
            $death = $this->ppdsStatisticsEvent($gedcom, 'DEAT');

            $individuals[$xref] = [
                'xref' => $xref,
                'name' => $name['full'],
                'given' => $name['given'],
                'surname' => $name['surname'],
                'birth' => $birth['date'],
                'birth_place' => $birth['place'],
                'death' => $death['date'],
                'source' => preg_match('/\n[1-9] SOUR(?:\s|$)/', $gedcom) === 1,
                'family_links' => $this->ppdsStatisticsLinks($gedcom, ['FAMC', 'FAMS']),
            ];
        }

        return $individuals;
    }

    private function ppdsStatisticsFamilies(array $rows): array
    {
        $families = [];

        foreach ($rows as $xref => $gedcom) {
            $marriage = $this->ppdsStatisticsEvent($gedcom, 'MARR');

            $families[$xref] = [
                'xref' => $xref,
                'husband' => $this->ppdsStatisticsLink($gedcom, 'HUSB'),
                'wife' => $this->ppdsStatisticsLink($gedcom, 'WIFE'),
                'children' => $this->ppdsStatisticsLinks($gedcom, ['CHIL']),
                'marriage' => $marriage['date'],
            ];
        }

        return $families;
    }

    private function ppdsStatisticsName(string $gedcom): array
    {
        $full = '';
        $given = '';
        $surname = '';

        if (preg_match('/\n1 NAME\s+([^\r\n]+)/', $gedcom, $match) === 1) {
            $value = trim($match[1]);

            if (preg_match('/^(.*?)\/(.*?)\/(.*)$/u', $value, $parts) === 1) {
                $given = trim($parts[1]);
                $surname = trim($parts[2]);
                $full = trim($given . ' ' . $surname . ' ' . trim($parts[3]));
            } else {
                $full = trim(str_replace('/', '', $value));
                $given = $full;
            }
        }

        return [
            'full' => trim((string) preg_replace('/\s+/u', ' ', $full)),
            'given' => trim((string) preg_replace('/\s+/u', ' ', $given)),
            'surname' => trim((string) preg_replace('/\s+/u', ' ', $surname)),
        ];
    }

    private function ppdsStatisticsEvent(string $gedcom, string $tag): array
    {
        $result = ['date' => null, 'place' => ''];
        $pattern = '/\n1 ' . preg_quote($tag, '/') . '\b(.*?)(?=\n[01] |\z)/ms';

        if (preg_match_all($pattern, $gedcom, $matches, PREG_SET_ORDER) === false) {
            return $result;
        }

        foreach ($matches as $match) {
            $block = $match[1];
            $date = null;
            $place = '';

            if (preg_match('/\n2 DATE\s+([^\r\n]+)/', $block, $date_match) === 1) {
                $date = new Date(trim($date_match[1]));
            }

            if (preg_match('/\n2 PLAC\s+([^\r\n]+)/', $block, $place_match) === 1) {
                $place = trim($place_match[1]);
            }

            if ($date !== null && ($result['date'] === null || (!$result['date']->isOK() && $date->isOK()))) {
                $result['date'] = $date;
            }

            if ($result['place'] === '' && $place !== '') {
                $result['place'] = $place;
            }
        }

        return $result;
    }

    private function ppdsStatisticsLink(string $gedcom, string $tag): ?string
    {
        if (preg_match('/\n1 ' . preg_quote($tag, '/') . '\s+@([^@]+)@/', $gedcom, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function ppdsStatisticsLinks(string $gedcom, array $tags): array
    {
        $links = [];

        foreach ($tags as $tag) {
            if (preg_match_all('/\n1 ' . preg_quote($tag, '/') . '\s+@([^@]+)@/', $gedcom, $matches) !== false) {
                $links = array_merge($links, $matches[1]);
            }
        }

        return array_values(array_unique($links));
    }

    private function ppdsStatisticsGenerations(array $individuals, array $families): int
    {
        $children = array_fill_keys(array_keys($individuals), []);

        foreach ($families as $family) {
            $family_children = $this->ppdsStatisticsFamilyChildren($family, $individuals);

            foreach ($this->ppdsStatisticsFamilySpouses($family, $individuals) as $parent) {
                $parent_xref = $parent['xref'];

                foreach ($family_children as $child) {
                    $child_xref = $child['xref'];

                    if ($child_xref === $parent_xref) {
                        continue;
                    }

                    $children[$parent_xref][$child_xref] = true;
                }
            }
        }

        $depths = [];
        $visiting = [];
        $depth = function (string $xref) use (&$depth, &$depths, &$visiting, $children): int {
            if (isset($depths[$xref])) {
                return $depths[$xref];
            }

            if (isset($visiting[$xref])) {
                return 0;
            }

            $visiting[$xref] = true;
            $longest = 0;

            foreach (array_keys($children[$xref] ?? []) as $child_xref) {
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

    private function ppdsStatisticsAddAgeCards(array &$cards, array $individuals, array $families): void
    {
        $lifespans = [];

        foreach ($individuals as $person) {
            $age = $this->ppdsStatisticsAge($person['birth'], $person['death']);

            if ($age !== null && $age <= 120) {
                $lifespans[] = $age;
            }
        }

        if ($lifespans !== []) {
            $cards[] = [
                'label' => 'Âge moyen au décès',
                'value' => I18N::number(array_sum($lifespans) / count($lifespans), 1) . ' ans',
                'detail' => count($lifespans) . ' personnes avec des dates cohérentes.',
            ];
        }

        if ($families !== []) {
            $children = 0;

            foreach ($families as $family) {
                $children += count($this->ppdsStatisticsFamilyChildren($family, $individuals));
            }

            $cards[] = [
                'label' => 'Enfants moyen par famille',
                'value' => I18N::number($children / count($families), 2),
                'detail' => 'Moyenne calculée sur toutes les familles visibles.',
            ];
        }

        $marriage_ages = $this->ppdsStatisticsMarriageAges($families, $individuals);

        if ($marriage_ages !== []) {
            $cards[] = [
                'label' => 'Âge moyen au mariage',
                'value' => I18N::number(array_sum($marriage_ages) / count($marriage_ages), 1) . ' ans',
                'detail' => count($marriage_ages) . ' âges calculés à partir des dates connues.',
            ];
        }
    }

    private function ppdsStatisticsAge(?Date $birth, ?Date $event): ?float
    {
        if ($birth === null || $event === null || !$birth->isOK() || !$event->isOK()) {
            return null;
        }

        $days = $event->julianDay() - $birth->julianDay();

        return $days < 0 ? null : $days / 365.25;
    }

    private function ppdsStatisticsMarriageAges(array $families, array $individuals): array
    {
        $ages = [];

        foreach ($families as $family) {
            if ($family['marriage'] === null) {
                continue;
            }

            foreach ($this->ppdsStatisticsFamilySpouses($family, $individuals) as $spouse) {
                $age = $this->ppdsStatisticsAge($spouse['birth'], $family['marriage']);

                if ($age !== null && $age <= 100) {
                    $ages[] = $age;
                }
            }
        }

        return $ages;
    }

    private function ppdsStatisticsTopNames(array $individuals, string $field): array
    {
        $counts = [];
        $labels = [];

        foreach ($individuals as $person) {
            $value = trim($person[$field]);

            if ($value === '') {
                continue;
            }

            $key = mb_strtoupper($value);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $labels[$key] ??= $value;
        }

        uasort($counts, static fn (int $a, int $b): int => $b <=> $a);
        $result = [];

        foreach (array_slice($counts, 0, 5, true) as $key => $count) {
            $result[] = ['label' => $labels[$key], 'value' => $count];
        }

        return $result;
    }

    private function ppdsStatisticsCalendar(array $individuals, array $families): array
    {
        $decades = [];
        $add = static function (int $year, string $type) use (&$decades): void {
            $decade = intdiv($year, 10) * 10;
            $decades[$decade][$type] = ($decades[$decade][$type] ?? 0) + 1;
        };

        foreach ($individuals as $person) {
            if ($person['birth'] !== null && $person['birth']->isOK()) {
                $add($person['birth']->gregorianYear(), 'birth');
            }

            if ($person['death'] !== null && $person['death']->isOK()) {
                $add($person['death']->gregorianYear(), 'death');
            }
        }

        foreach ($families as $family) {
            if ($family['marriage'] !== null && $family['marriage']->isOK()) {
                $add($family['marriage']->gregorianYear(), 'marriage');
            }
        }

        ksort($decades);
        $result = [];

        foreach ($decades as $decade => $row) {
            $result[] = [
                'label' => $decade . '–' . ($decade + 9),
                'birth' => $row['birth'] ?? 0,
                'marriage' => $row['marriage'] ?? 0,
                'death' => $row['death'] ?? 0,
            ];
        }

        return $result;
    }

    private function ppdsStatisticsFamilySpouses(array $family, array $individuals): array
    {
        $spouses = [];

        foreach (['husband', 'wife'] as $key) {
            $xref = $family[$key];

            if ($xref !== null && isset($individuals[$xref])) {
                $spouses[] = $individuals[$xref];
            }
        }

        return $spouses;
    }

    private function ppdsStatisticsFamilyChildren(array $family, array $individuals): array
    {
        $children = [];

        foreach ($family['children'] as $xref) {
            if (isset($individuals[$xref])) {
                $children[] = $individuals[$xref];
            }
        }

        return $children;
    }

    private function ppdsStatisticsHealth(array $individuals, array $families): array
    {
        $total = count($individuals);
        $complete = 0;
        $sourced = 0;
        $missing_name = 0;
        $missing_birth_date = 0;
        $missing_birth_place = 0;
        $isolated = 0;
        $death_before_birth = 0;
        $duplicate_keys = [];
        $family_xrefs = array_fill_keys(array_keys($families), true);

        foreach ($individuals as $person) {
            $birth = $person['birth'];
            $death = $person['death'];
            $has_name = $person['name'] !== '' || $person['given'] !== '' || $person['surname'] !== '';

            if (!$has_name) {
                $missing_name++;
            }

            if ($birth === null || !$birth->isOK()) {
                $missing_birth_date++;
            }

            if ($person['birth_place'] === '') {
                $missing_birth_place++;
            }

            if ($has_name && $birth !== null && $birth->isOK() && $person['birth_place'] !== '') {
                $complete++;
            }

            if ($person['source']) {
                $sourced++;
            }

            $linked = false;

            foreach ($person['family_links'] as $family_xref) {
                if (isset($family_xrefs[$family_xref])) {
                    $linked = true;
                    break;
                }
            }

            if (!$linked) {
                $isolated++;
            }

            if ($birth !== null && $birth->isOK() && $death !== null && $death->isOK() && $death->julianDay() < $birth->julianDay()) {
                $death_before_birth++;
            }

            if ($person['name'] !== '' && $birth !== null && $birth->isOK() && $birth->minimumJulianDay() === $birth->maximumJulianDay()) {
                $key = mb_strtoupper($person['name']) . '|' . $birth->julianDay();
                $duplicate_keys[$key] = ($duplicate_keys[$key] ?? 0) + 1;
            }
        }

        $duplicates = 0;

        foreach ($duplicate_keys as $count) {
            if ($count > 1) {
                $duplicates++;
            }
        }

        $marriage_before_birth = 0;
        $parent_after_child = 0;
        $close_births = 0;

        foreach ($families as $family) {
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);
            $children = $this->ppdsStatisticsFamilyChildren($family, $individuals);
            $marriage_anomaly = false;
            $parent_anomaly = false;
            $child_dates = [];

            if ($family['marriage'] !== null && $family['marriage']->isOK()) {
                foreach ($spouses as $spouse) {
                    $birth = $spouse['birth'];

                    if ($birth !== null && $birth->isOK() && $family['marriage']->julianDay() < $birth->julianDay()) {
                        $marriage_anomaly = true;
                    }
                }
            }

            if ($marriage_anomaly) {
                $marriage_before_birth++;
            }

            foreach ($children as $child) {
                $child_birth = $child['birth'];

                if ($child_birth === null || !$child_birth->isOK()) {
                    continue;
                }

                $child_dates[] = $child_birth->julianDay();

                foreach ($spouses as $spouse) {
                    $parent_birth = $spouse['birth'];

                    if ($parent_birth !== null && $parent_birth->isOK() && $parent_birth->julianDay() > $child_birth->julianDay()) {
                        $parent_anomaly = true;
                    }
                }
            }

            if ($parent_anomaly) {
                $parent_after_child++;
            }

            sort($child_dates);

            for ($i = 1, $count = count($child_dates); $i < $count; $i++) {
                $difference = $child_dates[$i] - $child_dates[$i - 1];

                if ($difference > 0 && $difference < 180) {
                    $close_births++;
                }
            }
        }

        return [
            'total' => $total,
            'complete_rate' => $total > 0 ? round(100 * $complete / $total, 1) : 0,
            'source_rate' => $total > 0 ? round(100 * $sourced / $total, 1) : 0,
            'missing_name' => $missing_name,
            'missing_birth_date' => $missing_birth_date,
            'missing_birth_place' => $missing_birth_place,
            'isolated' => $isolated,
            'duplicates' => $duplicates,
            'death_before_birth' => $death_before_birth,
            'marriage_before_birth' => $marriage_before_birth,
            'parent_after_child' => $parent_after_child,
            'close_births' => $close_births,
        ];
    }
}
