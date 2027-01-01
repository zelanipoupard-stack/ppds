<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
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
        $query_params = $request->getQueryParams();
        $active_theme = $query_params['theme'] ?? 'overview';

        return $this->viewResponse($this->name() . '::statistics', [
            'title' => I18N::translate('Statistiques de l’arbre'),
            'tree' => $tree,
            'statistics' => $this->ppdsStatisticsData($tree),
            'statistics_url' => $this->ppdsUrl(self::ROUTE_STATISTICS_URL, ['tree' => $tree->name()]),
            'active_theme' => is_string($active_theme) ? $active_theme : 'overview',
            'settings_url' => Auth::isAdmin()
                ? $this->ppdsUrl(self::PPDS_ROUTE_SETTINGS_URL, ['tree' => $tree->name()])
                : '',
        ]);
    }

    private function ppdsStatisticsData(Tree $tree): array
    {
        if (!is_callable([Registry::class, 'cache']) || !class_exists(DB::class)) {
            return $this->ppdsStatisticsDataUncached($tree);
        }

        return Registry::cache()->file()->remember(
            $this->ppdsStatisticsCacheKey($tree),
            fn (): array => $this->ppdsStatisticsDataUncached($tree),
            300
        );
    }

    private function ppdsStatisticsCacheKey(Tree $tree): string
    {
        $settings = $this->ppdsStatisticsSettings();
        $version = $this->ppdsStatisticsChangeVersion($tree);
        $root = trim((string) $tree->getPreference('PEDIGREE_ROOT_ID'));

        return 'ppds-statistics|' . $tree->id() . '|' . Auth::accessLevel($tree) . '|' . (Auth::check() ? 'member' : 'visitor') . '|' . I18N::languageTag() . '|' . md5(serialize($settings)) . '|' . md5($root) . '|' . $version . '|' . date('Y') . '|' . (int) filemtime(__FILE__);
    }

    private function ppdsStatisticsChangeVersion(Tree $tree): string
    {
        $row = DB::table('change')
            ->where('gedcom_id', $tree->id())
            ->selectRaw('MAX(change_id) AS max_id, COUNT(*) AS total, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS pending', ['pending'])
            ->first();

        return ($row->max_id ?? 0) . '-' . ($row->total ?? 0) . '-' . ($row->pending ?? 0);
    }

    private function ppdsStatisticsDataUncached(Tree $tree): array
    {
        $data = [
            'hero' => [],
            'cards' => [],
            'given_names' => [],
            'surnames' => [],
            'calendar' => [],
            'places' => null,
            'durable_marriages' => null,
            'health' => null,
            'quality' => null,
            'sources_detail' => null,
            'branches_detail' => null,
            'same_name_marriages' => null,
            'names_by_century' => null,
            'local_names' => null,
            'spouse_counts' => null,
            'grandparent_ages' => null,
            'childless' => null,
            'parental_ages' => null,
            'sources_by_century' => null,
            'completeness_matrix' => null,
            'birth_calendar' => null,
            'lifespan_distribution' => null,
            'generation_table' => null,
        ];
        $needs_records = false;

        foreach (array_keys(self::STATISTICS_VISIBILITY_DEFAULTS) as $key) {
            if ($key !== 'generations' && $this->ppdsStatisticsCanView($key)) {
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
            [$generation_individuals, $generation_families] = $this->ppdsStatisticsLoad($tree, Auth::PRIV_HIDE);
            [$individuals, $families] = $this->ppdsStatisticsLoad($tree, $access_level);
        } else {
            [$individuals, $families] = $this->ppdsStatisticsLoad($tree, $access_level);

            if ($all_generations) {
                [$generation_individuals, $generation_families] = $this->ppdsStatisticsLoad($tree, Auth::PRIV_HIDE);
            }
        }

        if ($this->ppdsStatisticsCanView('ages')) {
            $this->ppdsStatisticsAddAgeCards($data['cards'], $individuals, $families);
            $data['parental_ages'] = $this->ppdsStatisticsParentalAges($individuals, $families);
            $data['lifespan_distribution'] = $this->ppdsStatisticsLifespanDistribution($individuals);
        }

        if ($this->ppdsStatisticsCanView('names')) {
            $data['given_names'] = $this->ppdsStatisticsTopNames($individuals, 'given');
            $data['surnames'] = $this->ppdsStatisticsTopNames($individuals, 'surname');
        }

        if ($this->ppdsStatisticsCanView('calendar')) {
            $data['calendar'] = $this->ppdsStatisticsCalendar($individuals, $families);
            $data['birth_calendar'] = $this->ppdsStatisticsBirthCalendar($individuals);
        }

        if ($this->ppdsStatisticsCanView('places')) {
            $data['places'] = $this->ppdsStatisticsPlaces($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('marriages')) {
            $data['durable_marriages'] = $this->ppdsStatisticsDurableMarriages($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('health')) {
            $data['health'] = $this->ppdsStatisticsHealth($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('quality')) {
            $data['quality'] = $this->ppdsStatisticsQuality($individuals, $families);
            $data['completeness_matrix'] = $this->ppdsStatisticsCompletenessMatrix($individuals, $families, $this->ppdsStatisticsCanView('sources'));
        }

        if ($this->ppdsStatisticsCanView('sources')) {
            $data['sources_detail'] = $this->ppdsStatisticsSources($individuals, $families);
            $data['sources_by_century'] = $this->ppdsStatisticsSourcesByCentury($individuals);
        }

        if ($this->ppdsStatisticsCanView('branches')) {
            $data['branches_detail'] = $this->ppdsStatisticsBranches($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('same_name')) {
            $data['same_name_marriages'] = $this->ppdsStatisticsSameNameMarriages($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('names_sex')) {
            $data['names_by_century'] = $this->ppdsStatisticsNamesByCentury($individuals);
        }

        if ($this->ppdsStatisticsCanView('local')) {
            $data['local_names'] = $this->ppdsStatisticsLocalNames($individuals);
        }

        if ($this->ppdsStatisticsCanView('spouses')) {
            $data['spouse_counts'] = $this->ppdsStatisticsSpouseCounts($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('grand_age')) {
            $data['grandparent_ages'] = $this->ppdsStatisticsGrandparentAges($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('childless')) {
            $data['childless'] = $this->ppdsStatisticsChildless($individuals, $families);
        }

        $hero = [];

        if ($this->ppdsStatisticsCanView('individuals')) {
            $demographics = $this->ppdsStatisticsDemographics($individuals);
            $hero[] = [
                'label' => 'Personnes',
                'value' => I18N::number(count($individuals)),
                'detail' => 'Fiches visibles avec vos droits.',
            ];
            $hero[] = [
                'label' => 'Vivants / décédés',
                'value' => I18N::number($demographics['living']) . ' / ' . I18N::number($demographics['deceased']),
                'detail' => 'Hommes : ' . I18N::number($demographics['sex']['M']) . ' · Femmes : ' . I18N::number($demographics['sex']['F']) . ' · Inconnu : ' . I18N::number($demographics['sex']['U']),
            ];
        }

        if ($this->ppdsStatisticsCanView('families')) {
            $hero[] = [
                'label' => 'Familles',
                'value' => I18N::number(count($families)),
                'detail' => 'Familles visibles avec vos droits.',
            ];
        }

        if ($needs_generations) {
            $data['generation_table'] = $this->ppdsStatisticsGenerationTable($tree, $individuals, $families);
            $hero[] = [
                'label' => 'Générations',
                'value' => I18N::number($this->ppdsStatisticsGenerations($generation_individuals ?? $individuals, $generation_families ?? $families)),
                'detail' => $all_generations ? 'Nombre global agrégé, sans nom de personne.' : 'Profondeur calculée avec vos droits.',
            ];
        }

        if ($this->ppdsStatisticsCanView('sources') && isset($data['sources_detail'])) {
            $sources = $data['sources_detail'];
            $hero[] = [
                'label' => 'Fiches sourcées',
                'value' => I18N::number($sources['individual_sourced']) . ' / ' . I18N::number($sources['individual_total']),
                'detail' => $sources['individual_rate'] . ' % avec au moins une source.',
            ];
        }

        $data['hero'] = $hero;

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
            $burial = $this->ppdsStatisticsEvent($gedcom, 'BURI');
            $cremation = $this->ppdsStatisticsEvent($gedcom, 'CREM');
            $source_count = $this->ppdsStatisticsSourceCount($gedcom);
            $parent_families = $this->ppdsStatisticsLinks($gedcom, ['FAMC']);
            $spouse_families = $this->ppdsStatisticsLinks($gedcom, ['FAMS']);

            $individuals[$xref] = [
                'xref' => $xref,
                'name' => $name['full'],
                'given' => $name['given'],
                'surname' => $name['surname'],
                'sex' => $this->ppdsStatisticsSex($gedcom),
                'birth' => $birth['date'],
                'birth_date_text' => $birth['date_text'],
                'birth_place' => $birth['place'],
                'birth_source' => $birth['source'],
                'birth_gps' => $birth['gps'],
                'birth_events' => $birth['events'],
                'death' => $death['date'],
                'death_date_text' => $death['date_text'],
                'death_place' => $death['place'],
                'death_source' => $death['source'],
                'death_gps' => $death['gps'],
                'death_events' => $death['events'],
                'burial' => $burial['date'],
                'burial_events' => $burial['events'],
                'cremation' => $cremation['date'],
                'cremation_events' => $cremation['events'],
                'occupation' => $this->ppdsStatisticsOccupation($gedcom),
                'source' => $source_count > 0,
                'source_count' => $source_count,
                'parent_families' => $parent_families,
                'spouse_families' => $spouse_families,
                'family_links' => array_values(array_unique(array_merge($parent_families, $spouse_families))),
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
                'marriage_date_text' => $marriage['date_text'],
                'marriage_place' => $marriage['place'],
                'marriage_source' => $marriage['source'],
                'marriage_gps' => $marriage['gps'],
                'marriage_events' => $marriage['events'],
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

    private function ppdsStatisticsOccupation(string $gedcom): string
    {
        if (preg_match('/\n1 OCCU\s+([^\r\n]+)/', $gedcom, $match) === 1) {
            return trim($match[1]);
        }

        return '';
    }

    private function ppdsStatisticsSex(string $gedcom): string
    {
        if (preg_match('/\n1 SEX\s+([MFU])/i', $gedcom, $match) === 1) {
            return strtoupper($match[1]);
        }

        return 'U';
    }

    private function ppdsStatisticsSourceCount(string $gedcom): int
    {
        return preg_match_all('/^[1-9] SOUR(?:\s|$)/m', $gedcom, $matches) ?: 0;
    }

    private function ppdsStatisticsEvent(string $gedcom, string $tag): array
    {
        $result = ['date' => null, 'date_text' => '', 'place' => '', 'source' => false, 'gps' => false, 'events' => []];
        $pattern = '/\n1 ' . preg_quote($tag, '/') . '\b(.*?)(?=\n[01] |\z)/ms';

        if (preg_match_all($pattern, $gedcom, $matches, PREG_SET_ORDER) === false) {
            return $result;
        }

        foreach ($matches as $match) {
            $block = $match[1];
            $event = [
                'date' => null,
                'date_text' => '',
                'place' => '',
                'source' => preg_match('/^[2-9] SOUR(?:\s|$)/m', $block) === 1,
                'gps' => preg_match('/^[2-9] LATI\s+\S+/m', $block) === 1 && preg_match('/^[2-9] LONG\s+\S+/m', $block) === 1,
            ];

            if (preg_match('/\n2 DATE\s+([^\r\n]+)/', $block, $date_match) === 1) {
                $event['date_text'] = trim($date_match[1]);
                $event['date'] = new Date($event['date_text']);
            }

            if (preg_match('/\n2 PLAC\s+([^\r\n]+)/', $block, $place_match) === 1) {
                $event['place'] = trim($place_match[1]);
            }

            $result['events'][] = $event;

            if ($event['date'] !== null && ($result['date'] === null || (!$result['date']->isOK() && $event['date']->isOK()))) {
                $result['date'] = $event['date'];
                $result['date_text'] = $event['date_text'];
            }

            if ($result['place'] === '' && $event['place'] !== '') {
                $result['place'] = $event['place'];
            }

            $result['source'] = $result['source'] || $event['source'];
            $result['gps'] = $result['gps'] || $event['gps'];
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

    private function ppdsStatisticsGenerationTable(Tree $tree, array $individuals, array $families): array
    {
        $requested = trim((string) $tree->getPreference('PEDIGREE_ROOT_ID'));

        if ($requested === '') {
            return ['rows' => [], 'error' => 'missing_root', 'limited' => false];
        }

        $root_xref = $requested;

        if (!isset($individuals[$root_xref])) {
            $root_xref = $this->resolveIndividualXref($tree, $requested);
        }

        if ($root_xref === null || !isset($individuals[$root_xref])) {
            return ['rows' => [], 'error' => 'root_unavailable', 'limited' => false];
        }

        $family_children = [];

        foreach ($families as $family_xref => $family) {
            foreach ($family['children'] as $child_xref) {
                $family_children[(string) $child_xref][] = (string) $family_xref;
            }
        }

        $current = [(string) $root_xref];
        $visited = [(string) $root_xref => true];
        $rows = [];
        $cumulative_actual = 0;
        $cumulative_theoretical = 0;
        $limited = false;

        for ($generation = 0; $generation < 31 && $current !== []; $generation++) {
            $theoretical = 2 ** $generation;
            $years = [];

            foreach ($current as $xref) {
                $birth = $individuals[$xref]['birth'] ?? null;

                if ($birth !== null && $birth->isOK()) {
                    $year = $birth->gregorianYear();

                    if ($year > 0) {
                        $years[] = $year;
                    }
                }
            }

            $actual = count($current);
            $cumulative_actual += $actual;
            $cumulative_theoretical += $theoretical;

            $rows[] = [
                'generation' => $generation,
                'actual' => $actual,
                'theoretical' => $theoretical,
                'cumulative_actual' => $cumulative_actual,
                'cumulative_theoretical' => $cumulative_theoretical,
                'year' => $years === [] ? null : (int) round(array_sum($years) / count($years)),
                'year_count' => count($years),
                'label' => $this->ppdsStatisticsGenerationLabel($generation),
            ];

            if ($generation === 30) {
                break;
            }

            $next = [];

            foreach ($current as $xref) {
                $family_xrefs = $individuals[$xref]['parent_families'] ?? ($family_children[$xref] ?? []);

                foreach ($family_xrefs as $family_xref) {
                    if (!isset($families[$family_xref])) {
                        continue;
                    }

                    $family = $families[$family_xref];

                    foreach (['husband', 'wife'] as $parent_key) {
                        $parent_xref = $family[$parent_key];

                        if ($parent_xref === null) {
                            continue;
                        }

                        $parent_xref = (string) $parent_xref;

                        if (!isset($individuals[$parent_xref]) || isset($visited[$parent_xref])) {
                            continue;
                        }

                        if (count($visited) >= self::MAX_ANCESTORS) {
                            $limited = true;
                            continue;
                        }

                        $visited[$parent_xref] = true;
                        $next[] = $parent_xref;
                    }

                    break;
                }
            }

            $current = $next;
        }

        return ['rows' => $rows, 'error' => null, 'limited' => $limited];
    }

    private function ppdsStatisticsGenerationLabel(int $generation): string
    {
        if ($generation === 0) {
            return 'Individu racine';
        }

        if ($generation === 1) {
            return 'Parents';
        }

        if ($generation === 2) {
            return 'Grands-parents';
        }

        if ($generation === 3) {
            return 'Arrière-grands-parents';
        }

        return 'Arrière×' . ($generation - 2) . ' grands-parents';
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

    private function ppdsStatisticsIsLiving(array $person): bool
    {
        foreach (['death_events', 'burial_events', 'cremation_events'] as $key) {
            if (!empty($person[$key])) {
                return false;
            }
        }

        foreach (['death', 'burial', 'cremation'] as $key) {
            if (($person[$key] ?? null) !== null) {
                return false;
            }
        }

        $birth = $person['birth'] ?? null;

        if ($birth === null || !$birth->isOK()) {
            return true;
        }

        $birth_year = $birth->gregorianYear();

        if ($birth_year <= 0) {
            return true;
        }

        $maximum_age = defined(self::class . '::MAX_LIVING_AGE') ? (int) constant(self::class . '::MAX_LIVING_AGE') : 110;

        return ((int) date('Y') - $birth_year) <= $maximum_age;
    }

    private function ppdsStatisticsDemographics(array $individuals): array
    {
        $sex = ['M' => 0, 'F' => 0, 'U' => 0];
        $living = 0;
        $deceased = 0;

        foreach ($individuals as $person) {
            $sex_key = $person['sex'] ?? 'U';

            if (!isset($sex[$sex_key])) {
                $sex_key = 'U';
            }

            $sex[$sex_key]++;

            if ($this->ppdsStatisticsIsLiving($person)) {
                $living++;
            } else {
                $deceased++;
            }
        }

        return ['sex' => $sex, 'living' => $living, 'deceased' => $deceased, 'total' => count($individuals)];
    }

    private function ppdsStatisticsLifespanDistribution(array $individuals): array
    {
        $bands = [
            ['label' => '0–4 ans', 'min' => 0, 'max' => 5],
            ['label' => '5–17 ans', 'min' => 5, 'max' => 18],
            ['label' => '18–39 ans', 'min' => 18, 'max' => 40],
            ['label' => '40–59 ans', 'min' => 40, 'max' => 60],
            ['label' => '60–79 ans', 'min' => 60, 'max' => 80],
            ['label' => '80 ans ou plus', 'min' => 80, 'max' => 121],
        ];
        $counts = array_fill(0, count($bands), 0);
        $total = 0;

        foreach ($individuals as $person) {
            $age = $this->ppdsStatisticsAge($person['birth'] ?? null, $person['death'] ?? null);

            if ($age === null || $age < 0 || $age > 120) {
                continue;
            }

            $total++;

            foreach ($bands as $index => $band) {
                if ($age >= $band['min'] && $age < $band['max']) {
                    $counts[$index]++;
                    break;
                }
            }
        }

        $rows = [];

        foreach ($bands as $index => $band) {
            $rows[] = ['label' => $band['label'], 'value' => $counts[$index]];
        }

        return ['rows' => $rows, 'total' => $total, 'sufficient' => $total >= 5];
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

    private function ppdsStatisticsBirthCalendar(array $individuals): array
    {
        $months = ['Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Dec'];
        $groups = [];

        foreach ($individuals as $person) {
            $birth = $person['birth'] ?? null;

            if ($birth === null || !$birth->isOK()) {
                continue;
            }

            $year = $birth->gregorianYear();

            if ($year <= 0) {
                continue;
            }

            $century = intdiv($year - 1, 100) + 1;

            if (!isset($groups[$century])) {
                $groups[$century] = [
                    'label' => $century === 1 ? '1er siècle' : $century . 'e siècle',
                    'cells' => array_fill(0, 12, 0),
                    'unknown' => 0,
                    'total' => 0,
                ];
            }

            $groups[$century]['total']++;
            $date_text = (string) ($person['birth_date_text'] ?? '');

            if ($date_text === '' && !empty($person['birth_events'])) {
                $date_text = (string) ($person['birth_events'][0]['date_text'] ?? '');
            }

            $month = $this->ppdsStatisticsMonth($date_text);

            if ($month === null) {
                $groups[$century]['unknown']++;
            } else {
                $groups[$century]['cells'][$month - 1]++;
            }
        }

        ksort($groups);
        $maximum = 1;

        foreach ($groups as $group) {
            foreach ($group['cells'] as $value) {
                $maximum = max($maximum, $value);
            }
        }

        $rows = [];

        foreach ($groups as $group) {
            $cells = [];

            foreach ($group['cells'] as $value) {
                $cells[] = [
                    'value' => $value,
                    'level' => $value === 0 ? 0 : max(1, (int) ceil(4 * $value / $maximum)),
                ];
            }

            $rows[] = [
                'label' => $group['label'],
                'cells' => $cells,
                'unknown' => $group['unknown'],
                'total' => $group['total'],
            ];
        }

        return ['months' => $months, 'rows' => $rows];
    }

    private function ppdsStatisticsMonth(string $text): ?int
    {
        $text = mb_strtoupper($text);
        $months = [
            'JANV' => 1,
            'JAN' => 1,
            'FEV' => 2,
            'FEB' => 2,
            'MAR' => 3,
            'AVR' => 4,
            'APR' => 4,
            'MAI' => 5,
            'MAY' => 5,
            'JUN' => 6,
            'JUL' => 7,
            'AOU' => 8,
            'AUG' => 8,
            'SEP' => 9,
            'OCT' => 10,
            'NOV' => 11,
            'DEC' => 12,
        ];

        foreach ($months as $abbreviation => $month) {
            if (preg_match('/\b' . $abbreviation . '\b/u', $text) === 1) {
                return $month;
            }
        }

        return null;
    }

    private function ppdsStatisticsQuality(array $individuals, array $families): array
    {
        $dates = [
            'birth' => ['label' => 'Naissances', 'total' => 0, 'exact' => 0, 'year' => 0, 'approximate' => 0, 'missing' => 0],
            'marriage' => ['label' => 'Mariages', 'total' => 0, 'exact' => 0, 'year' => 0, 'approximate' => 0, 'missing' => 0],
            'death' => ['label' => 'Décès', 'total' => 0, 'exact' => 0, 'year' => 0, 'approximate' => 0, 'missing' => 0],
        ];
        $places = [
            'birth' => ['label' => 'Naissances', 'total' => 0, 'without_place' => 0, 'located' => 0, 'without_gps' => 0],
            'marriage' => ['label' => 'Mariages', 'total' => 0, 'without_place' => 0, 'located' => 0, 'without_gps' => 0],
            'death' => ['label' => 'Décès', 'total' => 0, 'without_place' => 0, 'located' => 0, 'without_gps' => 0],
        ];
        $variants = [];

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            $type = $event['type'];
            $quality = $this->ppdsStatisticsDateQuality($event['date'] ?? null, (string) ($event['date_text'] ?? ''));
            $dates[$type]['total']++;
            $dates[$type][$quality]++;

            $place = trim((string) ($event['place'] ?? ''));
            $places[$type]['total']++;

            if ($place === '') {
                $places[$type]['without_place']++;
                continue;
            }

            $places[$type]['located']++;

            if (empty($event['gps'])) {
                $places[$type]['without_gps']++;
            }

            $parts = $this->ppdsStatisticsPlaceParts($place);
            $commune = trim($parts[0] ?? '');
            $key = $this->ppdsStatisticsNormalizePlace($commune);

            if ($key === '') {
                continue;
            }

            if (!isset($variants[$key])) {
                $variants[$key] = ['label' => $commune, 'labels' => [], 'events' => 0];
            }

            $variants[$key]['events']++;
            $variants[$key]['labels'][$commune] = ($variants[$key]['labels'][$commune] ?? 0) + 1;
        }

        foreach ($dates as &$row) {
            foreach (['exact', 'year', 'approximate', 'missing'] as $quality) {
                $row[$quality . '_rate'] = $this->ppdsStatisticsRate($row[$quality], $row['total']);
            }
        }
        unset($row);

        foreach ($places as &$row) {
            $row['without_place_rate'] = $this->ppdsStatisticsRate($row['without_place'], $row['total']);
            $row['without_gps_rate'] = $this->ppdsStatisticsRate($row['without_gps'], $row['located']);
        }
        unset($row);

        $variant_rows = [];

        foreach ($variants as $row) {
            if (count($row['labels']) < 2) {
                continue;
            }

            $labels = [];

            foreach ($row['labels'] as $label => $count) {
                $labels[] = ['label' => $label, 'value' => $count];
            }

            usort($labels, static fn (array $a, array $b): int => $b['value'] <=> $a['value'] ?: strcmp($a['label'], $b['label']));
            $variant_rows[] = [
                'label' => $labels[0]['label'],
                'variants' => array_slice($labels, 0, 5),
                'events' => $row['events'],
            ];
        }

        usort($variant_rows, static fn (array $a, array $b): int => $b['events'] <=> $a['events']);

        return [
            'dates' => array_values($dates),
            'places' => array_values($places),
            'variants' => array_slice($variant_rows, 0, 5),
        ];
    }

    private function ppdsStatisticsCompletenessMatrix(array $individuals, array $families, bool $include_sources = true): array
    {
        $rows = [
            'birth' => ['label' => 'Naissances', 'total' => 0, 'date' => 0, 'place' => 0, 'source' => 0],
            'marriage' => ['label' => 'Mariages', 'total' => 0, 'date' => 0, 'place' => 0, 'source' => 0],
            'death' => ['label' => 'Décès', 'total' => 0, 'date' => 0, 'place' => 0, 'source' => 0],
        ];

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            $type = $event['type'];
            $rows[$type]['total']++;

            if (($event['date'] ?? null) !== null && $event['date']->isOK()) {
                $rows[$type]['date']++;
            }

            if (trim((string) ($event['place'] ?? '')) !== '') {
                $rows[$type]['place']++;
            }

            if ($include_sources && !empty($event['source'])) {
                $rows[$type]['source']++;
            }
        }

        foreach ($rows as &$row) {
            foreach (['date', 'place'] as $field) {
                $row[$field . '_rate'] = $this->ppdsStatisticsRate($row[$field], $row['total']);
            }

            $row['source_rate'] = $include_sources ? $this->ppdsStatisticsRate($row['source'], $row['total']) : null;

            if (!$include_sources) {
                $row['source'] = null;
            }
        }
        unset($row);

        return array_values($rows);
    }

    private function ppdsStatisticsSources(array $individuals, array $families): array
    {
        $events = [
            'birth' => ['label' => 'Naissances', 'total' => 0, 'sourced' => 0],
            'marriage' => ['label' => 'Mariages', 'total' => 0, 'sourced' => 0],
            'death' => ['label' => 'Décès', 'total' => 0, 'sourced' => 0],
        ];
        $individual_sourced = 0;
        $source_count = 0;

        foreach ($individuals as $person) {
            $count = (int) ($person['source_count'] ?? 0);

            if ($count === 0 && !empty($person['source'])) {
                $count = 1;
            }

            $source_count += $count;

            if ($count > 0 || !empty($person['source'])) {
                $individual_sourced++;
            }
        }

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            $type = $event['type'];
            $events[$type]['total']++;

            if (!empty($event['source'])) {
                $events[$type]['sourced']++;
            }
        }

        foreach ($events as &$row) {
            $row['rate'] = $this->ppdsStatisticsRate($row['sourced'], $row['total']);
        }
        unset($row);

        $total = count($individuals);

        return [
            'events' => array_values($events),
            'individual_total' => $total,
            'individual_sourced' => $individual_sourced,
            'individual_rate' => $this->ppdsStatisticsRate($individual_sourced, $total),
            'average_sources' => $total > 0 ? round($source_count / $total, 2) : 0.0,
        ];
    }

    private function ppdsStatisticsSourcesByCentury(array $individuals): array
    {
        $groups = [];

        foreach ($individuals as $person) {
            $birth = $person['birth'] ?? null;

            if ($birth === null || !$birth->isOK()) {
                continue;
            }

            $year = $birth->gregorianYear();

            if ($year <= 0) {
                continue;
            }

            $century = intdiv($year - 1, 100) + 1;
            $groups[$century]['total'] = ($groups[$century]['total'] ?? 0) + 1;

            if (!empty($person['source']) || (int) ($person['source_count'] ?? 0) > 0) {
                $groups[$century]['sourced'] = ($groups[$century]['sourced'] ?? 0) + 1;
            }
        }

        ksort($groups);
        $rows = [];

        foreach ($groups as $century => $group) {
            $total = $group['total'];
            $sourced = $group['sourced'] ?? 0;
            $rows[] = [
                'label' => $century === 1 ? '1er siècle' : $century . 'e siècle',
                'total' => $total,
                'sourced' => $sourced,
                'rate' => $this->ppdsStatisticsRate($sourced, $total),
                'sufficient' => $total >= 5,
            ];
        }

        return $rows;
    }

    private function ppdsStatisticsPlaces(array $individuals, array $families): array
    {
        $usage = [];
        $add = function (string $place, array $person, ?string $family_xref = null) use (&$usage): void {
            $place = trim($place);

            if ($place === '') {
                return;
            }

            $key = mb_strtoupper($place);

            if (!isset($usage[$key])) {
                $parts = $this->ppdsStatisticsPlaceParts($place);
                $usage[$key] = [
                    'label' => $place,
                    'commune' => $parts[0] ?? '',
                    'region' => $this->ppdsStatisticsPlaceRegion($parts),
                    'events' => 0,
                    'families' => [],
                ];
            }

            $usage[$key]['events']++;

            foreach ($person['family_links'] as $person_family_xref) {
                $usage[$key]['families'][$person_family_xref] = true;
            }

            if ($family_xref !== null) {
                $usage[$key]['families'][$family_xref] = true;
            }
        };

        foreach ($individuals as $person) {
            $add($person['birth_place'], $person);
            $add($person['death_place'], $person);
        }

        foreach ($families as $family) {
            $add($family['marriage_place'], ['family_links' => []], $family['xref']);
        }

        $commune_counts = [];
        $region_counts = [];
        $shared = [];

        foreach ($usage as $row) {
            if ($row['commune'] !== '') {
                $commune_counts[$row['commune']] = ($commune_counts[$row['commune']] ?? 0) + $row['events'];
            }

            if ($row['region'] !== '') {
                $region_counts[$row['region']] = ($region_counts[$row['region']] ?? 0) + $row['events'];
            }

            if (count($row['families']) > 1) {
                $shared[] = ['label' => $row['label'], 'value' => count($row['families'])];
            }
        }

        usort($shared, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return [
            'communes' => $this->ppdsStatisticsTopLabels($commune_counts),
            'regions' => $this->ppdsStatisticsTopLabels($region_counts),
            'shared' => array_slice($shared, 0, 5),
        ];
    }

    private function ppdsStatisticsPlaceParts(string $place): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $place)),
            static fn (string $part): bool => $part !== ''
        ));
    }

    private function ppdsStatisticsPlaceRegion(array $parts): string
    {
        $count = count($parts);

        if ($count >= 3) {
            return $parts[$count - 2];
        }

        return $count === 2 ? $parts[1] : '';
    }

    private function ppdsStatisticsTopLabels(array $counts): array
    {
        uasort($counts, static fn (int $a, int $b): int => $b <=> $a);
        $result = [];

        foreach (array_slice($counts, 0, 5, true) as $label => $count) {
            $result[] = ['label' => $label, 'value' => $count];
        }

        return $result;
    }

    private function ppdsStatisticsAllEvents(array $individuals, array $families): array
    {
        $events = [];

        foreach ($individuals as $person) {
            foreach (['birth', 'death'] as $type) {
                foreach ($this->ppdsStatisticsPersonEvents($person, $type) as $event) {
                    $event['type'] = $type;
                    $events[] = $event;
                }
            }
        }

        foreach ($families as $family) {
            foreach ($this->ppdsStatisticsFamilyEvents($family) as $event) {
                $event['type'] = 'marriage';
                $events[] = $event;
            }
        }

        return $events;
    }

    private function ppdsStatisticsPersonEvents(array $person, string $type): array
    {
        $key = $type . '_events';

        if (!empty($person[$key]) && is_array($person[$key])) {
            return $person[$key];
        }

        $date = $person[$type] ?? null;
        $place = $person[$type . '_place'] ?? '';

        if ($date === null && $place === '') {
            return [];
        }

        return [[
            'date' => $date,
            'date_text' => $person[$type . '_date_text'] ?? '',
            'place' => $place,
            'source' => (bool) ($person[$type . '_source'] ?? false),
            'gps' => (bool) ($person[$type . '_gps'] ?? false),
        ]];
    }

    private function ppdsStatisticsFamilyEvents(array $family): array
    {
        if (!empty($family['marriage_events']) && is_array($family['marriage_events'])) {
            return $family['marriage_events'];
        }

        $date = $family['marriage'] ?? null;
        $place = $family['marriage_place'] ?? '';

        if ($date === null && $place === '') {
            return [];
        }

        return [[
            'date' => $date,
            'date_text' => $family['marriage_date_text'] ?? '',
            'place' => $place,
            'source' => (bool) ($family['marriage_source'] ?? false),
            'gps' => (bool) ($family['marriage_gps'] ?? false),
        ]];
    }

    private function ppdsStatisticsDateQuality(?Date $date, string $text): string
    {
        if ($date === null || !$date->isOK()) {
            return 'missing';
        }

        $text = mb_strtoupper(trim($text));

        if (preg_match('/^\d{1,2}\s+[A-Z]{3}\s+\d{4}$/', $text) === 1 && $date->minimumJulianDay() === $date->maximumJulianDay()) {
            return 'exact';
        }

        if (preg_match('/^\d{4}$/', $text) === 1) {
            return 'year';
        }

        return 'approximate';
    }

    private function ppdsStatisticsRate(int $value, int $total): float
    {
        return $total > 0 ? round(100 * $value / $total, 1) : 0.0;
    }

    private function ppdsStatisticsNormalizePlace(string $place): string
    {
        $place = mb_strtolower(trim($place));
        $place = str_replace(
            ['à', 'â', 'ä', 'á', 'ã', 'å', 'ç', 'è', 'é', 'ê', 'ë', 'ì', 'í', 'î', 'ï', 'ñ', 'ò', 'ó', 'ô', 'ö', 'õ', 'ù', 'ú', 'û', 'ü', 'ý', 'ÿ', 'œ', 'æ'],
            ['a', 'a', 'a', 'a', 'a', 'a', 'c', 'e', 'e', 'e', 'e', 'i', 'i', 'i', 'i', 'n', 'o', 'o', 'o', 'o', 'o', 'u', 'u', 'u', 'u', 'y', 'y', 'oe', 'ae'],
            $place
        );
        $place = preg_replace('/[^a-z0-9]+/u', ' ', $place) ?? $place;
        $place = preg_replace('/\bst\b/u', 'saint', $place) ?? $place;
        $place = preg_replace('/\bste\b/u', 'sainte', $place) ?? $place;

        return trim((string) preg_replace('/\s+/u', ' ', $place));
    }

    private function ppdsStatisticsRelations(array $individuals, array $families): array
    {
        $parents = array_fill_keys(array_keys($individuals), []);
        $children = array_fill_keys(array_keys($individuals), []);

        foreach ($families as $family) {
            $spouses = array_unique(array_filter(
                [$family['husband'], $family['wife']],
                static fn (?string $xref): bool => $xref !== null && isset($individuals[$xref])
            ));
            $family_children = array_filter(
                $family['children'],
                static fn (string $xref): bool => isset($individuals[$xref])
            );

            foreach ($family_children as $child) {
                foreach ($spouses as $parent) {
                    if ($child === $parent) {
                        continue;
                    }

                    $parents[$child][$parent] = true;
                    $children[$parent][$child] = true;
                }
            }
        }

        return ['parents' => $parents, 'children' => $children];
    }

    private function ppdsStatisticsExactDay(?Date $date): ?int
    {
        if ($date === null || !$date->isOK() || $date->minimumJulianDay() !== $date->maximumJulianDay()) {
            return null;
        }

        return $date->julianDay();
    }

    private function ppdsStatisticsGenerationMap(array $individuals, array $families): array
    {
        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $parents = $relations['parents'];
        $generations = [];
        $visiting = [];

        $resolve = function (string $xref) use (&$resolve, &$generations, &$visiting, $parents): int {
            if (isset($generations[$xref])) {
                return $generations[$xref];
            }

            if (isset($visiting[$xref])) {
                return 1;
            }

            $visiting[$xref] = true;
            $level = 0;

            foreach (array_keys($parents[$xref] ?? []) as $parent) {
                $level = max($level, $resolve((string) $parent));
            }

            unset($visiting[$xref]);

            return $generations[$xref] = $level + 1;
        };

        foreach (array_keys($individuals) as $xref) {
            $resolve((string) $xref);
        }

        return $generations;
    }

    private function ppdsStatisticsParentalAges(array $individuals, array $families): array
    {
        $generations = $this->ppdsStatisticsGenerationMap($individuals, $families);
        $ages = [];
        $seen = [];

        foreach ($families as $family) {
            $children = $this->ppdsStatisticsFamilyChildren($family, $individuals);

            foreach ($children as $child) {
                $child_day = $this->ppdsStatisticsExactDay($child['birth'] ?? null);

                if ($child_day === null) {
                    continue;
                }

                foreach ($this->ppdsStatisticsFamilySpouses($family, $individuals) as $parent) {
                    $key = $parent['xref'] . '|' . $child['xref'];

                    if (isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;
                    $parent_day = $this->ppdsStatisticsExactDay($parent['birth'] ?? null);

                    if ($parent_day === null) {
                        continue;
                    }

                    $age = ($child_day - $parent_day) / 365.25;

                    if ($age < 15 || $age > 70) {
                        continue;
                    }

                    $generation = $generations[$parent['xref']] ?? 1;
                    $ages[$generation][] = $age;
                }
            }
        }

        ksort($ages);
        $rows = [];

        foreach ($ages as $generation => $values) {
            $rows[] = [
                'label' => 'Génération ' . $generation,
                'total' => count($values),
                'average' => round(array_sum($values) / count($values), 1),
                'sufficient' => count($values) >= 5,
            ];
        }

        return $rows;
    }

    private function ppdsStatisticsDurableMarriages(array $individuals, array $families): array
    {
        $durations = [];

        foreach ($families as $family) {
            $marriage = $family['marriage'];

            if ($marriage === null || !$marriage->isOK()) {
                continue;
            }

            $deaths = [];

            foreach ($this->ppdsStatisticsFamilySpouses($family, $individuals) as $spouse) {
                $death = $spouse['death'];

                if ($death !== null && $death->isOK()) {
                    $deaths[] = $death->julianDay();
                }
            }

            if ($deaths === []) {
                continue;
            }

            $days = min($deaths) - $marriage->julianDay();

            if ($days >= 0) {
                $durations[] = $days / 365.25;
            }
        }

        $total = count($durations);
        $forty = 0;
        $fifty = 0;
        $sixty = 0;

        foreach ($durations as $duration) {
            if ($duration >= 40) {
                $forty++;
            }

            if ($duration >= 50) {
                $fifty++;
            }

            if ($duration >= 60) {
                $sixty++;
            }
        }

        return [
            'total' => $total,
            'forty' => $forty,
            'fifty' => $fifty,
            'sixty' => $sixty,
            'forty_rate' => $total > 0 ? round(100 * $forty / $total, 1) : 0,
            'fifty_rate' => $total > 0 ? round(100 * $fifty / $total, 1) : 0,
            'sixty_rate' => $total > 0 ? round(100 * $sixty / $total, 1) : 0,
        ];
    }

    private function ppdsStatisticsBranches(array $individuals, array $families): array
    {
        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $roots = [];

        foreach ($individuals as $person) {
            $xref = $person['xref'];

            if (($relations['parents'][$xref] ?? []) === [] && ($relations['children'][$xref] ?? []) !== []) {
                $roots[] = $xref;
            }
        }

        sort($roots);
        $rows = [];
        $limited = false;
        $total_visited = 0;

        foreach ($roots as $root) {
            if (count($rows) >= 50 || $total_visited >= 100000) {
                $limited = true;
                break;
            }

            $visited = [$root => true];
            $queue = [$root];
            $members = [$root];
            $too_large = false;

            for ($i = 0; $i < count($queue); $i++) {
                $current = $queue[$i];

                foreach (array_keys($relations['children'][$current] ?? []) as $child) {
                    if (isset($visited[$child])) {
                        continue;
                    }

                    $visited[$child] = true;
                    $queue[] = $child;
                    $members[] = $child;

                    if (count($visited) > 10000) {
                        $too_large = true;
                        break 2;
                    }
                }
            }

            $total_visited += count($visited);

            if ($total_visited > 100000) {
                $limited = true;
                break;
            }

            if ($too_large) {
                $limited = true;
                continue;
            }

            $sourced = 0;

            foreach ($members as $xref) {
                $person = $individuals[$xref];

                if (!empty($person['source']) || (int) ($person['source_count'] ?? 0) > 0) {
                    $sourced++;
                }
            }

            $total = count($members);
            $rows[] = [
                'label' => 'Branche ' . (count($rows) + 1),
                'total' => $total,
                'sourced' => $sourced,
                'source_rate' => $this->ppdsStatisticsRate($sourced, $total),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $rate = $b['source_rate'] <=> $a['source_rate'];

            return $rate !== 0 ? $rate : $b['total'] <=> $a['total'];
        });

        return ['rows' => array_slice($rows, 0, 5), 'limited' => $limited];
    }

    private function ppdsStatisticsSameNameMarriages(array $individuals, array $families): array
    {
        $total = 0;
        $same = 0;

        foreach ($families as $family) {
            $husband = $family['husband'] !== null ? ($individuals[$family['husband']] ?? null) : null;
            $wife = $family['wife'] !== null ? ($individuals[$family['wife']] ?? null) : null;

            if ($husband === null || $wife === null) {
                continue;
            }

            $total++;
            $husband_name = $this->ppdsStatisticsNormalizeName($husband['surname']);
            $wife_name = $this->ppdsStatisticsNormalizeName($wife['surname']);

            if ($husband_name !== '' && $husband_name === $wife_name) {
                $same++;
            }
        }

        return ['total' => $total, 'same' => $same, 'rate' => $this->ppdsStatisticsRate($same, $total)];
    }

    private function ppdsStatisticsNormalizeName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtoupper(trim($name))));
    }

    private function ppdsStatisticsNamesByCentury(array $individuals): array
    {
        $groups = [];

        foreach ($individuals as $person) {
            $sex = $person['sex'] ?? 'U';
            $birth = $person['birth'] ?? null;

            if (!in_array($sex, ['M', 'F'], true) || $birth === null || !$birth->isOK()) {
                continue;
            }

            $year = $birth->gregorianYear();

            if ($year <= 0) {
                continue;
            }

            $century = intdiv($year - 1, 100) + 1;
            $groups[$century][$sex][] = $person;
        }

        ksort($groups);
        $rows = [];

        foreach ($groups as $century => $by_sex) {
            $rows[] = [
                'label' => $century === 1 ? '1er siècle' : $century . 'e siècle',
                'male' => $this->ppdsStatisticsTopNames($by_sex['M'] ?? [], 'given'),
                'female' => $this->ppdsStatisticsTopNames($by_sex['F'] ?? [], 'given'),
            ];
        }

        return $rows;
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

    private function ppdsStatisticsLocalNames(array $individuals): array
    {
        $communes = [];

        foreach ($individuals as $person) {
            $given = trim($person['given'] ?? '');
            $place = trim($person['birth_place'] ?? '');

            if ($given === '' || $place === '') {
                continue;
            }

            $parts = $this->ppdsStatisticsPlaceParts($place);
            $commune = trim($parts[0] ?? '');
            $key = $this->ppdsStatisticsNormalizePlace($commune);
            $name_key = $this->ppdsStatisticsNormalizeName($given);

            if ($key === '' || $name_key === '') {
                continue;
            }

            if (!isset($communes[$key])) {
                $communes[$key] = ['label' => $commune, 'total' => 0, 'names' => []];
            }

            $communes[$key]['total']++;

            if (!isset($communes[$key]['names'][$name_key])) {
                $communes[$key]['names'][$name_key] = ['label' => $given, 'value' => 0];
            }

            $communes[$key]['names'][$name_key]['value']++;
        }

        foreach ($communes as &$row) {
            $names = array_values($row['names']);
            usort($names, static function (array $a, array $b): int {
                $value = $b['value'] <=> $a['value'];

                return $value !== 0 ? $value : strcmp($a['label'], $b['label']);
            });
            $row['names'] = array_slice($names, 0, 3);
        }
        unset($row);

        usort($communes, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return array_slice(array_values($communes), 0, 5);
    }

    private function ppdsStatisticsSpouseCounts(array $individuals, array $families): array
    {
        $counts = array_fill_keys(array_keys($individuals), 0);

        foreach ($families as $family) {
            $seen = [];

            foreach (['husband', 'wife'] as $key) {
                $xref = $family[$key];

                if ($xref === null || !isset($individuals[$xref]) || isset($seen[$xref])) {
                    continue;
                }

                $seen[$xref] = true;
                $counts[$xref]++;
            }
        }

        $without = 0;
        $one = 0;
        $two = 0;
        $three_plus = 0;
        $sum = 0;

        foreach ($counts as $count) {
            $sum += $count;

            if ($count === 0) {
                $without++;
            } elseif ($count === 1) {
                $one++;
            } elseif ($count === 2) {
                $two++;
            } else {
                $three_plus++;
            }
        }

        $total = count($individuals);
        $with_spouse = $total - $without;

        return [
            'total' => $total,
            'without' => $without,
            'one' => $one,
            'two' => $two,
            'three_plus' => $three_plus,
            'average' => $with_spouse > 0 ? round($sum / $with_spouse, 2) : 0.0,
        ];
    }

    private function ppdsStatisticsGrandparentAges(array $individuals, array $families): array
    {
        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $ages = [];
        $seen = [];

        foreach ($individuals as $child) {
            $child_day = $this->ppdsStatisticsExactDay($child['birth'] ?? null);

            if ($child_day === null) {
                continue;
            }

            foreach (array_keys($relations['parents'][$child['xref']] ?? []) as $parent_xref) {
                foreach (array_keys($relations['parents'][$parent_xref] ?? []) as $grandparent_xref) {
                    if ($grandparent_xref === $child['xref']) {
                        continue;
                    }

                    $key = $child['xref'] . '|' . $parent_xref . '|' . $grandparent_xref;

                    if (isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;
                    $grandparent_day = $this->ppdsStatisticsExactDay($individuals[$grandparent_xref]['birth'] ?? null);

                    if ($grandparent_day === null) {
                        continue;
                    }

                    $age = ($child_day - $grandparent_day) / 365.25;

                    if ($age >= 30 && $age <= 110) {
                        $ages[] = $age;
                    }
                }
            }
        }

        $total = count($ages);

        return [
            'total' => $total,
            'average' => $total > 0 ? round(array_sum($ages) / $total, 1) : 0.0,
            'minimum' => $total > 0 ? round(min($ages), 1) : 0.0,
            'maximum' => $total > 0 ? round(max($ages), 1) : 0.0,
        ];
    }

    private function ppdsStatisticsChildless(array $individuals, array $families): array
    {
        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $without = 0;

        foreach ($individuals as $person) {
            if (($relations['children'][$person['xref']] ?? []) === []) {
                $without++;
            }
        }

        $total = count($individuals);

        return [
            'total' => $total,
            'without' => $without,
            'rate' => $this->ppdsStatisticsRate($without, $total),
        ];
    }

    private function ppdsStatisticsHealth(array $individuals, array $families): array
    {
        $total = count($individuals);
        $complete = 0;
        $sourced = 0;
        $unknown = 0;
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
            $exact_birth = $birth !== null && $birth->isOK() && $birth->minimumJulianDay() === $birth->maximumJulianDay();
            $known_death = $death !== null && $death->isOK();

            if (!$exact_birth && !$known_death && $person['occupation'] === '') {
                $unknown++;
            }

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

            if ($person['name'] !== '' && $exact_birth) {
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
            'unknown' => $unknown,
            'unknown_rate' => $total > 0 ? round(100 * $unknown / $total, 1) : 0,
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
