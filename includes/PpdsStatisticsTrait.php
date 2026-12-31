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
        $access_level = Auth::accessLevel($tree);
        $individuals = $this->ppdsVisibleRecords($tree, 'individual', $access_level);
        $families = $this->ppdsVisibleRecords($tree, 'family', $access_level);
        $data = [
            'cards' => [],
            'given_names' => [],
            'surnames' => [],
            'calendar' => [],
            'health' => null,
        ];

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

        if ($this->ppdsStatisticsCanView('generations')) {
            $all_records = !Auth::check() && $this->ppdsStatisticsVisibility('generations') === 'public';
            $data['cards'][] = [
                'label' => 'Générations',
                'value' => I18N::number($this->treeGenerations($tree, $all_records)),
                'detail' => $all_records ? 'Nombre global agrégé, sans nom de personne.' : 'Profondeur calculée avec vos droits.',
            ];
        }

        if ($this->ppdsStatisticsCanView('ages')) {
            $this->ppdsStatisticsAddAgeCards($data['cards'], $individuals, $families, $access_level);
        }

        if ($this->ppdsStatisticsCanView('names')) {
            $data['given_names'] = $this->ppdsStatisticsTopNames($individuals, 'givn');
            $data['surnames'] = $this->ppdsStatisticsTopNames($individuals, 'surn');
        }

        if ($this->ppdsStatisticsCanView('calendar')) {
            $data['calendar'] = $this->ppdsStatisticsCalendar($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('health')) {
            $data['health'] = $this->ppdsStatisticsHealth($individuals, $families, $access_level);
        }

        return $data;
    }

    private function ppdsStatisticsAddAgeCards(array &$cards, array $individuals, array $families, int $access_level): void
    {
        $lifespans = [];

        foreach ($individuals as $person) {
            $age = $this->ppdsStatisticsAge($person->getBirthDate(), $person->getDeathDate());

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
                $children += count($family->children($access_level));
            }

            $cards[] = [
                'label' => 'Enfants moyen par famille',
                'value' => I18N::number($children / count($families), 2),
                'detail' => 'Moyenne calculée sur toutes les familles visibles.',
            ];
        }

        $marriage_ages = $this->ppdsStatisticsMarriageAges($families, $access_level);

        if ($marriage_ages !== []) {
            $cards[] = [
                'label' => 'Âge moyen au mariage',
                'value' => I18N::number(array_sum($marriage_ages) / count($marriage_ages), 1) . ' ans',
                'detail' => count($marriage_ages) . ' âges calculés à partir des dates connues.',
            ];
        }
    }

    private function ppdsStatisticsAge(Date $birth, Date $event): ?float
    {
        if (!$birth->isOK() || !$event->isOK()) {
            return null;
        }

        $days = $event->julianDay() - $birth->julianDay();

        return $days < 0 ? null : $days / 365.25;
    }

    private function ppdsStatisticsMarriageAges(array $families, int $access_level): array
    {
        $ages = [];

        foreach ($families as $family) {
            $marriage = $family->getMarriageDate();

            if (!$marriage->isOK()) {
                continue;
            }

            foreach ($family->spouses($access_level) as $spouse) {
                $age = $this->ppdsStatisticsAge($spouse->getBirthDate(), $marriage);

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
            $names = $person->getAllNames();
            $primary = $person->getPrimaryName();
            $value = trim((string) ($names[$primary][$field] ?? ''));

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
            $birth = $person->getBirthDate();
            $death = $person->getDeathDate();

            if ($birth->isOK()) {
                $add($birth->gregorianYear(), 'birth');
            }

            if ($death->isOK()) {
                $add($death->gregorianYear(), 'death');
            }
        }

        foreach ($families as $family) {
            $marriage = $family->getMarriageDate();

            if ($marriage->isOK()) {
                $add($marriage->gregorianYear(), 'marriage');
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

    private function ppdsStatisticsHealth(array $individuals, array $families, int $access_level): array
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

        foreach ($individuals as $person) {
            $names = $person->getAllNames();
            $primary = $person->getPrimaryName();
            $full_name = trim(strip_tags($person->fullName()));
            $given_name = trim((string) ($names[$primary]['givn'] ?? ''));
            $surname = trim((string) ($names[$primary]['surn'] ?? ''));
            $birth = $person->getBirthDate();
            $death = $person->getDeathDate();
            $has_name = $full_name !== '' || $given_name !== '' || $surname !== '';
            $has_birth_place = trim($person->getBirthPlace()->fullName()) !== '';

            if (!$has_name) {
                $missing_name++;
            }

            if (!$birth->isOK()) {
                $missing_birth_date++;
            }

            if (!$has_birth_place) {
                $missing_birth_place++;
            }

            if ($has_name && $birth->isOK() && $has_birth_place) {
                $complete++;
            }

            if ($this->ppdsRecordHasSource($person)) {
                $sourced++;
            }

            if (count($person->childFamilies($access_level)) === 0 && count($person->spouseFamilies($access_level)) === 0) {
                $isolated++;
            }

            if ($birth->isOK() && $death->isOK() && $death->julianDay() < $birth->julianDay()) {
                $death_before_birth++;
            }

            if ($full_name !== '' && $birth->isOK() && $birth->minimumJulianDay() === $birth->maximumJulianDay()) {
                $key = mb_strtoupper($full_name) . '|' . $birth->julianDay();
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
            $marriage = $family->getMarriageDate();
            $spouses = $family->spouses($access_level);
            $children = $family->children($access_level);
            $marriage_anomaly = false;
            $parent_anomaly = false;
            $child_dates = [];

            if ($marriage->isOK()) {
                foreach ($spouses as $spouse) {
                    $birth = $spouse->getBirthDate();

                    if ($birth->isOK() && $marriage->julianDay() < $birth->julianDay()) {
                        $marriage_anomaly = true;
                    }
                }
            }

            if ($marriage_anomaly) {
                $marriage_before_birth++;
            }

            foreach ($children as $child) {
                $child_birth = $child->getBirthDate();

                if (!$child_birth->isOK()) {
                    continue;
                }

                $child_dates[] = $child_birth->julianDay();

                foreach ($spouses as $spouse) {
                    $parent_birth = $spouse->getBirthDate();

                    if ($parent_birth->isOK() && $parent_birth->julianDay() > $child_birth->julianDay()) {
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
